<?php

/**
 * App Test Suite Service
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Runs the test suite of one version of a built app and answers a report: one
 * entry per check with its kind, name, outcome (passed, failed or skipped) and
 * a message (lifecycle-release-test-gate D1).
 *
 * - Structure: every page's register and schema exist, every index column and
 *   detail field names a property the page's schema has, and every menu item
 *   leads to a page of the version.
 * - Rule sets: the stored test cases of every rule set whose owner app is this
 *   app, through RuleSetVersioningService::runTestGate().
 * - Record tests: the app's record tests, each run through OpenRegister's
 *   validate-only call (`ObjectServiceInterface::validateObject()`, change
 *   records-validate-without-saving) against the version's register, so
 *   nothing is saved. An OpenRegister without that call reports each test
 *   skipped with the reason, never passed.
 *
 * A schema that cannot be read fails its checks rather than passing them: a
 * check that silently did not run looks exactly like one that passed.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/app-release-test-gate/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Kernel\Contracts\RuleEngineServiceInterface;
use Throwable;

/**
 * Builds the report of an app version's test suite.
 *
 * @spec openspec/specs/app-release-test-gate/spec.md
 */
class AppTestSuiteService {

	public const KIND_STRUCTURE = 'structure';
	public const KIND_RULE_SET = 'rule-set';
	public const KIND_RECORD = 'record';

	public const PASSED = 'passed';
	public const FAILED = 'failed';
	public const SKIPPED = 'skipped';

	/**
	 * The schema slug of a record test.
	 */
	public const RECORD_TEST_SCHEMA = 'app-record-test';

	/**
	 * Why a record test does not run (REQ-BQRT-003).
	 */
	public const RECORD_TEST_SKIP_REASON = RecordTestRunner::SKIP_REASON;

	/**
	 * Why a record test fails when its version names no register.
	 */
	public const RECORD_TEST_NO_REGISTER = RecordTestRunner::NO_REGISTER;

	/**
	 * Property lists already read in this run, by "register/schema"; null when
	 * the register holds no such schema.
	 *
	 * @var array<string, array<int, string>|null>
	 */
	private array $properties = [];

	/**
	 * Constructor.
	 *
	 * @param RegistrationFormTargetSchemaReader $schemas    Reads a schema of a register.
	 * @param RuleObjectReader                   $objects    Reads rule sets, their test cases and record tests.
	 * @param RuleSetVersioningService           $versioning Runs a rule set's test cases.
	 * @param RecordTestRunner                   $runner     Checks one record test without saving it.
	 */
	public function __construct(
		private readonly RegistrationFormTargetSchemaReader $schemas,
		private readonly RuleObjectReader $objects,
		private readonly RuleSetVersioningService $versioning,
		private readonly RecordTestRunner $runner=new RecordTestRunner(),
	) {
	}//end __construct()

	/**
	 * Run the suite of one version of an app.
	 *
	 * @param array<string, mixed> $application The built app (slug, uuid or id).
	 * @param array<string, mixed> $version     The version, with its manifest.
	 *
	 * @return array{passed: int, failed: int, skipped: int, checks: list<array{kind: string, name: string, outcome: string, message: string}>}
	 *
	 * @spec openspec/specs/app-release-test-gate/spec.md#requirement-the-suite-checks-the-apps-structure-req-bqrt-001
	 */
	public function run(array $application, array $version): array {
		$this->properties = [];
		$manifest = $version['manifest'] ?? [];
		if (is_array($manifest) === false) {
			$manifest = [];
		}

		$checks = array_merge(
			$this->structureChecks(manifest: $manifest),
			$this->ruleSetChecks(appSlug: (string)($application['slug'] ?? '')),
			$this->recordChecks(appId: self::idOf(object: $application), register: (string)($version['register'] ?? ''))
		);

		$counts = array_count_values(array_column($checks, 'outcome'));

		return [
			'passed' => (int)($counts[self::PASSED] ?? 0),
			'failed' => (int)($counts[self::FAILED] ?? 0),
			'skipped' => (int)($counts[self::SKIPPED] ?? 0),
			'checks' => $checks,
		];
	}//end run()

	/**
	 * The structure checks of a manifest: pages first, in manifest order, then the menu.
	 *
	 * @param array<string, mixed> $manifest The version's manifest.
	 *
	 * @return list<array{kind: string, name: string, outcome: string, message: string}>
	 *
	 * @spec openspec/specs/app-release-test-gate/spec.md#requirement-the-suite-checks-the-apps-structure-req-bqrt-001
	 */
	public function structureChecks(array $manifest): array {
		$checks = [];
		$pageIds = [];
		foreach ((array)($manifest['pages'] ?? []) as $page) {
			if (is_array($page) === false) {
				continue;
			}

			$pageIds[] = (string)($page['id'] ?? '');
			$checks = array_merge($checks, $this->pageChecks(page: $page));
		}

		foreach ($this->menuRoutes(items: (array)($manifest['menu'] ?? [])) as [$label, $route]) {
			$name = 'Menu item ' . $label;
			if (in_array($route, $pageIds, true) === true) {
				$checks[] = self::check(kind: self::KIND_STRUCTURE, name: $name, outcome: self::PASSED, message: '');
				continue;
			}

			$message = 'Leads to "' . $route . '", which is no page of this version.';
			$checks[] = self::check(kind: self::KIND_STRUCTURE, name: $name, outcome: self::FAILED, message: $message);
		}

		return $checks;
	}//end structureChecks()

	/**
	 * The checks of one page: its schema, then each column or field.
	 *
	 * @param array<string, mixed> $page The page.
	 *
	 * @return list<array{kind: string, name: string, outcome: string, message: string}>
	 */
	private function pageChecks(array $page): array {
		$config = (array)($page['config'] ?? []);
		$register = trim((string)($config['register'] ?? ''));
		$schema = trim((string)($config['schema'] ?? ''));
		if ($register === '' || $schema === '') {
			return [];
		}

		$pageName = 'Page ' . (string)($page['id'] ?? '');
		$properties = $this->propertiesOf(register: $register, schema: $schema);
		if (is_string($properties) === true) {
			return [self::check(kind: self::KIND_STRUCTURE, name: $pageName, outcome: self::FAILED, message: $properties)];
		}

		return array_merge(
			[self::check(kind: self::KIND_STRUCTURE, name: $pageName, outcome: self::PASSED, message: '')],
			$this->boundKeyChecks(page: $page, properties: $properties)
		);
	}//end pageChecks()

	/**
	 * One check per property key a page binds to, failed when the schema has no such property.
	 *
	 * @param array<string, mixed> $page The manifest page.
	 * @param array<int, string> $properties The property names of the page's schema.
	 *
	 * @return list<array{kind: string, name: string, outcome: string, message: string}>
	 */
	private function boundKeyChecks(array $page, array $properties): array {
		$schema = trim((string)(((array)($page['config'] ?? []))['schema'] ?? ''));
		$checks = [];
		foreach (self::boundKeys(page: $page) as [$what, $key]) {
			$failure = 'No such property on ' . $schema . '.';
			if (in_array($key, $properties, true) === true) {
				$failure = '';
			}

			$checks[] = self::outcomeCheck(name: 'Page ' . (string)($page['id'] ?? '') . ', ' . $what . ' ' . $key, failure: $failure);
		}

		return $checks;
	}//end boundKeyChecks()

	/**
	 * A structure check that passed, or failed with the given message.
	 *
	 * @param string $name The check name.
	 * @param string $failure The failure message; empty when the check passed.
	 *
	 * @return array{kind: string, name: string, outcome: string, message: string}
	 */
	private static function outcomeCheck(string $name, string $failure): array {
		if ($failure === '') {
			return self::check(kind: self::KIND_STRUCTURE, name: $name, outcome: self::PASSED, message: '');
		}

		return self::check(kind: self::KIND_STRUCTURE, name: $name, outcome: self::FAILED, message: $failure);
	}//end outcomeCheck()

	/**
	 * The property names of a schema, or why they cannot be had.
	 *
	 * @param string $register The register slug.
	 * @param string $schema   The schema slug.
	 *
	 * @return array<int, string>|string The property names, or the failure message.
	 */
	private function propertiesOf(string $register, string $schema): array|string {
		$key = $register . '/' . $schema;
		if (array_key_exists($key, $this->properties) === false) {
			try {
				$found = $this->schemas->schemaOf(registerSlug: $register, schemaSlug: $schema);
			} catch (Throwable $e) {
				return 'The register ' . $register . ' or its schema ' . $schema . ' could not be read.';
			}

			$this->properties[$key] = null;
			if ($found !== null) {
				$this->properties[$key] = array_keys((array)($found->getProperties() ?? []));
			}
		}

		if ($this->properties[$key] === null) {
			return 'The register ' . $register . ' has no schema ' . $schema . '.';
		}

		return $this->properties[$key];
	}//end propertiesOf()

	/**
	 * The schema properties a page binds: an index page's columns, a detail
	 * page's fields and field widgets. Metadata (`@self.*`) is not a property.
	 *
	 * @param array<string, mixed> $page The page.
	 *
	 * @return list<array{0: string, 1: string}> What binds it (column or field) and the key.
	 */
	private static function boundKeys(array $page): array {
		$keys = [];
		foreach (self::boundLists(page: $page) as $what => $items) {
			foreach ($items as $item) {
				$key = self::itemKey(item: $item);
				if ($key !== '' && str_starts_with($key, '@') === false) {
					$keys[] = [$what, $key];
				}
			}
		}

		return $keys;
	}//end boundKeys()

	/**
	 * The lists a page binds properties through: an index page's columns, a
	 * detail page's fields followed by its field widgets.
	 *
	 * @param array<string, mixed> $page The page.
	 *
	 * @return array<string, array<int|string, mixed>> column or field => items.
	 */
	private static function boundLists(array $page): array {
		$config = (array)($page['config'] ?? []);
		$type   = ($page['type'] ?? '');
		if ($type === 'index') {
			return ['column' => (array)($config['columns'] ?? [])];
		}

		if ($type !== 'detail') {
			return [];
		}

		$fields = (array)($config['fields'] ?? []);
		foreach ((array)($config['fieldWidgets'] ?? []) as $widget) {
			$fields[] = ['key' => (string)(((array)$widget)['id'] ?? '')];
		}

		return ['field' => $fields];
	}//end boundLists()

	/**
	 * The trimmed key of a column or field: the item itself, or its `key`.
	 *
	 * @param mixed $item The column or field.
	 *
	 * @return string
	 */
	private static function itemKey(mixed $item): string {
		if (is_array($item) === true) {
			$item = ($item['key'] ?? '');
		}

		return trim((string)$item);
	}//end itemKey()

	/**
	 * The menu items that name a route, with their children, as label and route.
	 *
	 * @param array<int|string, mixed> $items The menu items.
	 *
	 * @return list<array{0: string, 1: string}>
	 */
	private function menuRoutes(array $items): array {
		$routes = [];
		foreach ($items as $item) {
			if (is_array($item) === false) {
				continue;
			}

			$route = trim((string)($item['route'] ?? ''));
			if ($route !== '') {
				$routes[] = [(string)($item['label'] ?? ($item['id'] ?? $route)), $route];
			}

			$routes = array_merge($routes, $this->menuRoutes(items: (array)($item['children'] ?? [])));
		}

		return $routes;
	}//end menuRoutes()

	/**
	 * The test cases of the rule sets the app owns, each passed or failed.
	 * Rule sets of other apps are not read.
	 *
	 * @param string $appSlug The app's slug.
	 *
	 * @return list<array{kind: string, name: string, outcome: string, message: string}>
	 *
	 * @spec openspec/specs/app-release-test-gate/spec.md#requirement-the-suite-runs-the-apps-rule-set-tests-req-bqrt-002
	 */
	public function ruleSetChecks(string $appSlug): array {
		if ($appSlug === '') {
			return [];
		}

		$checks = [];
		foreach ($this->objects->findScoped(schema: RuleEngineServiceInterface::RULE_SET_SCHEMA, filters: ['ownerApp' => $appSlug]) as $ruleSet) {
			if ((string)($ruleSet['ownerApp'] ?? '') === $appSlug) {
				array_push($checks, ...$this->ruleSetCaseChecks(slug: (string)($ruleSet['slug'] ?? '')));
			}
		}

		return $checks;
	}//end ruleSetChecks()

	/**
	 * One check per test case of one rule set; one failed check when its cases
	 * could not be run.
	 *
	 * @param string $slug The rule set slug.
	 *
	 * @return list<array{kind: string, name: string, outcome: string, message: string}>
	 */
	private function ruleSetCaseChecks(string $slug): array {
		$cases = $this->objects->findScoped(schema: 'rule-test-case', filters: ['ruleSetId' => $slug]);
		try {
			$failures = $this->versioning->runTestGate($slug, $cases);
		} catch (Throwable $e) {
			return [self::check(kind: self::KIND_RULE_SET, name: $slug, outcome: self::FAILED, message: 'The test cases could not be run.')];
		}

		$checks = [];
		foreach ($cases as $case) {
			$caseName = (string)($case['name'] ?? 'unnamed');
			$checks[] = self::caseCheck(name: $slug . ': ' . $caseName, failed: in_array($caseName, $failures, true));
		}

		return $checks;
	}//end ruleSetCaseChecks()

	/**
	 * The check of one rule-set test case.
	 *
	 * @param string $name   The rule set slug and the case name.
	 * @param bool   $failed Whether the case failed.
	 *
	 * @return array{kind: string, name: string, outcome: string, message: string}
	 */
	private static function caseCheck(string $name, bool $failed): array {
		if ($failed === true) {
			return self::check(kind: self::KIND_RULE_SET, name: $name, outcome: self::FAILED, message: 'The rule set does not give the expected result.');
		}

		return self::check(kind: self::KIND_RULE_SET, name: $name, outcome: self::PASSED, message: '');
	}//end caseCheck()

	/**
	 * The record tests of an app, each checked against the version's register without saving.
	 *
	 * Each test runs through RecordTestRunner, which says when it passes.
	 *
	 * @param string $appId    The app's uuid.
	 * @param string $register The version's register (id, uuid or slug).
	 *
	 * @return list<array{kind: string, name: string, outcome: string, message: string}>
	 *
	 * @spec openspec/specs/app-release-test-gate/spec.md#requirement-a-maker-writes-record-tests-req-bqrt-003
	 */
	public function recordChecks(string $appId, string $register=''): array {
		if ($appId === '') {
			return [];
		}

		$checks = [];
		foreach ($this->objects->findScoped(schema: self::RECORD_TEST_SCHEMA, filters: ['application' => $appId]) as $test) {
			$name = (string)($test['schema'] ?? '') . ': ' . (string)($test['name'] ?? 'unnamed');
			$result   = $this->runner->run(test: $test, register: $register);
			$checks[] = self::check(kind: self::KIND_RECORD, name: $name, outcome: $result['outcome'], message: $result['message']);
		}

		return $checks;
	}//end recordChecks()


	/**
	 * The uuid of an object array: `id`, else `uuid`, else `@self.id`.
	 *
	 * @param array<string, mixed> $object The object.
	 *
	 * @return string
	 */
	private static function idOf(array $object): string {
		$self = (array)($object['@self'] ?? []);

		return trim((string)($object['id'] ?? ($object['uuid'] ?? ($self['id'] ?? ''))));
	}//end idOf()

	/**
	 * One report entry.
	 *
	 * @param string $kind    structure, rule-set or record.
	 * @param string $name    What was checked.
	 * @param string $outcome passed, failed or skipped.
	 * @param string $message Why, when it did not pass.
	 *
	 * @return array{kind: string, name: string, outcome: string, message: string}
	 */
	private static function check(string $kind, string $name, string $outcome, string $message): array {
		return ['kind' => $kind, 'name' => $name, 'outcome' => $outcome, 'message' => $message];
	}//end check()
}//end class
