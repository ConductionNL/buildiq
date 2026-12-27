<?php

/**
 * Which register and schema a live form writes to, and what it computes there.
 *
 * A built app's form page (`type: form`) posts to an OpenRegister objects
 * endpoint. When its fields carry `calculate` or the page carries a blocking
 * `eligibility` check, the server must evaluate them again before the record
 * is stored (REQ-BQLV-005). The save listener cannot afford to read every
 * app's manifest on every object write, so this index keeps, per app
 * version, the forms that have something to recompute, keyed by the register
 * and schema they write to. It is rebuilt whenever an app version is saved.
 *
 * Stored in app config as one JSON value: `{versionId: [binding, ...]}`, a
 * binding being `{register, schema, calculate: [...], eligibility: ?array}`.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git-id>
 *
 * @link https://buildiq.nl
 *
 * @spec openspec/changes/archive/2026-11-24-forms-live-values-and-checks/specs/form-live-values/spec.md#requirement-the-server-recomputes-before-a-save-req-bqlv-005
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Kernel\AppIdentity;
use OCA\Buildiq\Kernel\Contracts\FormLiveBindingIndexInterface;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;

/**
 * The live-form bindings of every app version, by register and schema.
 *
 * @psalm-import-type LiveCalc from FormLiveBindingIndexInterface
 * @psalm-import-type LiveBinding from FormLiveBindingIndexInterface
 * @phpstan-import-type LiveCalc from FormLiveBindingIndexInterface
 * @phpstan-import-type LiveBinding from FormLiveBindingIndexInterface
 */
class FormLiveBindingIndex implements FormLiveBindingIndexInterface {

	/**
	 * The app config key holding the index.
	 *
	 * @var string
	 */
	public const CONFIG_KEY = 'form_live_bindings';

	/**
	 * The OpenRegister objects endpoint a form posts to: `{register}/{schema}`.
	 *
	 * @var string
	 */
	private const OBJECTS_ENDPOINT = '#^/(?:index\.php/)?(?:apps/openregister/)?api/objects/([^/]+)/([^/]+)/?$#';

	/**
	 * The token a manifest carries for the version's own register.
	 *
	 * @var string
	 */
	private const REGISTER_TOKEN = '{registerSlug}';

	/**
	 * Constructor.
	 *
	 * @param IAppConfig $appConfig Where the index is kept
	 * @param LoggerInterface $logger PSR logger
	 *
	 * @return void
	 */
	public function __construct(
		private readonly IAppConfig $appConfig,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Rebuild the entry of one app version from its manifest.
	 *
	 * @param string $versionId The ApplicationVersion uuid (or slug when new)
	 * @param array<string,mixed> $version The ApplicationVersion object data
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-forms-live-values-and-checks/specs/form-live-values/spec.md#requirement-the-server-recomputes-before-a-save-req-bqlv-005
	 */
	#[\Override]
	public function reindexVersion(string $versionId, array $version): void {
		$all = $this->read();
		$bindings = $this->extract(
			manifest: (array)($version['manifest'] ?? []),
			versionRegister: (string)($version['register'] ?? '')
		);

		if ($bindings === [] && array_key_exists($versionId, $all) === false) {
			return;
		}

		unset($all[$versionId]);
		if ($bindings !== []) {
			$all[$versionId] = $bindings;
		}

		$this->write(index: $all);
	}//end reindexVersion()

	/**
	 * The bindings for an object in a register and schema.
	 *
	 * Both lists hold every name the register or schema goes by (its id and
	 * its slug), since a manifest may name either.
	 *
	 * @param array<int,string> $registerKeys The register's id and slug
	 * @param array<int,string> $schemaKeys The schema's id and slug
	 *
	 * @return list<LiveBinding>
	 *
	 * @spec openspec/changes/archive/2026-11-24-forms-live-values-and-checks/specs/form-live-values/spec.md#requirement-the-server-recomputes-before-a-save-req-bqlv-005
	 */
	#[\Override]
	public function bindingsFor(array $registerKeys, array $schemaKeys): array {
		$registerKeys = array_values(array_filter($registerKeys, static fn ($key): bool => $key !== ''));
		$schemaKeys = array_values(array_filter($schemaKeys, static fn ($key): bool => $key !== ''));
		$found = [];
		foreach ($this->read() as $bindings) {
			foreach ($bindings as $binding) {
				if (in_array($binding['register'], $registerKeys, true) === true
					&& in_array($binding['schema'], $schemaKeys, true) === true
				) {
					$found[] = $binding;
				}
			}
		}

		return $found;
	}//end bindingsFor()

	/**
	 * Whether no app version has a live form, so a save has nothing to do.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-11-24-forms-live-values-and-checks/specs/form-live-values/spec.md#requirement-the-server-recomputes-before-a-save-req-bqlv-005
	 */
	#[\Override]
	public function isEmpty(): bool {
		return $this->read() === [];
	}//end isEmpty()

	/**
	 * The live bindings of a manifest's form pages.
	 *
	 * @param array<string,mixed> $manifest The app manifest
	 * @param string $versionRegister The version's register slug
	 *
	 * @return list<LiveBinding>
	 */
	private function extract(array $manifest, string $versionRegister): array {
		$bindings = [];
		foreach ((array)($manifest['pages'] ?? []) as $page) {
			if ($this->isFormPage(page: $page) === false) {
				continue;
			}

			$binding = $this->bindingOfPage(page: $page, versionRegister: $versionRegister);
			if ($binding !== null) {
				$bindings[] = $binding;
			}
		}

		return $bindings;
	}//end extract()

	/**
	 * Whether a manifest page entry is a form page.
	 *
	 * @param mixed $page One entry of the manifest's pages
	 *
	 * @return bool True for a form page
	 */
	private function isFormPage(mixed $page): bool {
		return is_array($page) === true && ($page['type'] ?? '') === 'form';
	}//end isFormPage()

	/**
	 * The live binding of one form page, or null when it submits outside the
	 * version's register or has nothing live (no calculation, eligibility or format).
	 *
	 * @param array<string,mixed> $page            One form page
	 * @param string              $versionRegister The version's register slug
	 *
	 * @return LiveBinding|null
	 */
	private function bindingOfPage(array $page, string $versionRegister): ?array {
		$config = (array)($page['config'] ?? []);
		$target = $this->target(endpoint: (string)($config['submitEndpoint'] ?? ''), versionRegister: $versionRegister);
		if ($target === null) {
			return null;
		}

		$live = $this->liveParts(config: $config);
		if ($live === null) {
			return null;
		}

		return ['register' => $target[0], 'schema' => $target[1]] + $live;
	}//end bindingOfPage()

	/**
	 * A form's calculations, eligibility check and formats; null when it has none of them.
	 *
	 * @param array<array-key,mixed> $config The form page's config
	 *
	 * @return array{calculate: list<LiveCalc>, eligibility: array<string,mixed>|null, formats: array<string,string>}|null
	 */
	private function liveParts(array $config): ?array {
		$fields = (array)($config['fields'] ?? []);
		$live   = [
			'calculate' => $this->calculations(fields: $fields),
			'eligibility' => $this->blockingCheck(check: ($config['eligibility'] ?? null)),
			'formats' => self::formats(fields: $fields),
		];
		if ($live['calculate'] === [] && $live['eligibility'] === null && $live['formats'] === []) {
			return null;
		}

		return $live;
	}//end liveParts()

	/**
	 * The register and schema a submit endpoint writes to.
	 *
	 * @param string $endpoint The page's submitEndpoint
	 * @param string $versionRegister The version's register slug
	 *
	 * @return array{0:string,1:string}|null
	 */
	private function target(string $endpoint, string $versionRegister): ?array {
		if (preg_match(self::OBJECTS_ENDPOINT, $endpoint, $match) !== 1) {
			return null;
		}

		$register = $match[1];
		if ($register === self::REGISTER_TOKEN) {
			$register = $versionRegister;
		}

		if ($register === '') {
			return null;
		}

		return [$register, $match[2]];
	}//end target()

	/**
	 * The fields of a form that carry a `format`, by field key (form-dutch-field-formats T04).
	 *
	 * Every named format is kept; the listener checks only the ones
	 * DutchFormatValidator knows.
	 *
	 * @param array<int,mixed> $fields The form's fields
	 *
	 * @return array<string,string> The format per field key.
	 *
	 * @spec openspec/changes/archive/2026-11-24-form-dutch-field-formats/specs/form-dutch-field-formats/spec.md#requirement-buildiqs-own-forms-check-the-dutch-formats-on-save-req-bqdf-002
	 */
	private static function formats(array $fields): array {
		$out = [];
		foreach ($fields as $field) {
			if (is_array($field) === false || is_string($field['key'] ?? null) === false || $field['key'] === '') {
				continue;
			}

			$format = trim((string)($field['format'] ?? ''));
			if ($format !== '') {
				$out[$field['key']] = $format;
			}
		}

		return $out;
	}//end formats()

	/**
	 * The calculated fields of a form.
	 *
	 * @param array<int,mixed> $fields The form's fields
	 *
	 * @return list<LiveCalc>
	 */
	private function calculations(array $fields): array {
		$out = [];
		foreach ($fields as $field) {
			if (is_array($field) === false) {
				continue;
			}

			$calc = ($field['calculate'] ?? null);
			if (is_array($calc) === false
				|| is_string($field['key'] ?? null) === false
				|| (string)($calc['ruleSet'] ?? '') === ''
				|| (string)($calc['output'] ?? '') === ''
			) {
				continue;
			}

			$inputs = array_values(array_filter((array)($calc['inputs'] ?? []), 'is_string'));
			$out[] = [
				'field' => $field['key'],
				'ruleSet' => (string)$calc['ruleSet'],
				'output' => (string)$calc['output'],
				'inputs' => $inputs,
			];
		}

		return $out;
	}//end calculations()

	/**
	 * The eligibility check, when it blocks submit; a check that only informs
	 * is not the server's to enforce.
	 *
	 * @param mixed $check The page's eligibility config
	 *
	 * @return array{ruleSet:string,passWhen:array{output:string,equals:string},explainWith:string}|null
	 */
	private function blockingCheck(mixed $check): ?array {
		if (is_array($check) === false
			|| ($check['blockSubmit'] ?? false) !== true
			|| (string)($check['ruleSet'] ?? '') === ''
		) {
			return null;
		}

		$passWhen = (array)($check['passWhen'] ?? []);
		return [
			'ruleSet' => (string)$check['ruleSet'],
			'passWhen' => [
				'output' => (string)($passWhen['output'] ?? ''),
				'equals' => (string)($passWhen['equals'] ?? ''),
			],
			'explainWith' => (string)($check['explainWith'] ?? ''),
		];
	}//end blockingCheck()

	/**
	 * Read the whole index.
	 *
	 * @return array<string,list<LiveBinding>>
	 */
	private function read(): array {
		$raw = $this->appConfig->getValueString(AppIdentity::APP_ID, self::CONFIG_KEY, '');
		if ($raw === '') {
			return [];
		}

		$decoded = json_decode($raw, true);
		if (is_array($decoded) === false) {
			$this->logger->warning('Buildiq: the live form index is not valid JSON and is ignored.');
			return [];
		}

		/*
		 * @var array<string,list<LiveBinding>> $decoded
		 */
		return $decoded;
	}//end read()

	/**
	 * Write the whole index.
	 *
	 * @param array<string,mixed> $index The index
	 *
	 * @return void
	 */
	private function write(array $index): void {
		$this->appConfig->setValueString(
			AppIdentity::APP_ID,
			self::CONFIG_KEY,
			(string)json_encode($index, JSON_UNESCAPED_SLASHES)
		);
	}//end write()
}//end class
