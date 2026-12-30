<?php

/**
 * Buildiq Creation Payload Validator
 *
 * Validates a wizard creation payload before anything is written: the name and
 * slug, the version chain, the starting file or connected database, and that the
 * application slug is still free.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service\Creation
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-14
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service\Creation;

use OCA\Buildiq\Exception\WizardCreationException;
use OCA\Buildiq\Service\AppStartSources;
use OCA\Buildiq\Service\ApplicationCreationService;
use OCA\Buildiq\Service\ApplicationVersionService;
use OCA\Buildiq\Service\RegisterStore;
use OCA\Buildiq\Service\SlugValidator;
use OCA\Buildiq\Service\SpreadsheetAppSource;
use InvalidArgumentException;
use Throwable;

/**
 * Validates a wizard creation payload and resolves its version chain.
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-14
 */
final class CreationPayloadValidator {
	/**
	 * Four canonical presets and their hardcoded version chains.
	 * Each entry is [name => string, slug => string] in chain order
	 * (upstream → downstream).
	 *
	 * @var array<string,array<int,array<string,string>>>
	 */
	private const PRESET_CHAINS = [
		'single' => [
			['name' => 'Production', 'slug' => 'production'],
		],
		'dev-prod' => [
			['name' => 'Development', 'slug' => 'development'],
			['name' => 'Production',  'slug' => 'production'],
		],
		'dev-staging-prod' => [
			['name' => 'Development', 'slug' => 'development'],
			['name' => 'Staging',     'slug' => 'staging'],
			['name' => 'Production',  'slug' => 'production'],
		],
	];

	/**
	 * Constructor.
	 *
	 * @param RegisterStore $store OpenRegister's object service and mappers, for the slug check.
	 * @param SlugValidator $slugValidator Slug validation helper.
	 * @param WizardFixtures $fixtures The wizard's default fixtures.
	 * @param AppStartSources|null $sources The starting points beside the default app.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly RegisterStore $store,
		private readonly SlugValidator $slugValidator,
		private readonly WizardFixtures $fixtures,
		private readonly ?AppStartSources $sources = null,
	) {
	}//end __construct()

	/**
	 * Validate the wizard payload before any persistence.
	 *
	 * @param array<string,mixed> $payload The wizard POST payload
	 *
	 * @return array{register: string, label: string, writable: bool, schemas: list<array<string, mixed>>}|null
	 *         The connected database to build from (`fromDatabase`), or null for the default path
	 *
	 * @throws WizardCreationException With failedAtStep=validate on any failure
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-10
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-11
	 * @spec openspec/changes/archive/2026-11-20-data-external-database-sources/specs/external-database-sources/spec.md#requirement-generate-an-app-from-a-connected-database-req-bqdb-003
	 */
	public function validate(array $payload): ?array {
		$appSlug = $this->assertNameAndSlug(payload: $payload);

		// Validate preset or custom versions.
		$versions = $this->resolveVersionChain(payload: $payload);

		if ($versions === []) {
			throw self::validationFailure(message: 'At least one version is required.');
		}

		// Validate each version slug.
		foreach ($versions as $versionDef) {
			$this->validateVersionDef(versionDef: $versionDef);
		}

		// Validate no duplicate version slugs in chain.
		$this->validateChainSlugs(versions: $versions);

		// Check app slug uniqueness across existing Applications.
		$this->assertAppSlugFree(appSlug: $appSlug);

		return $this->validateDatabase(payload: $payload);
	}//end validate()

	/**
	 * Check the wizard payload's name and slug and answer the slug.
	 *
	 * @param array<string,mixed> $payload The wizard POST payload
	 *
	 * @return string The application slug
	 *
	 * @throws WizardCreationException With failedAtStep=validate when the name is empty or the slug is invalid
	 */
	private function assertNameAndSlug(array $payload): string {
		$appSlug = (string)($payload['slug'] ?? '');
		if ((string)($payload['name'] ?? '') === '') {
			throw self::validationFailure(message: 'Application name must not be empty.');
		}

		$slugError = $this->slugValidator->validateAppSlug(slug: $appSlug);
		if ($slugError !== []) {
			throw self::validationFailure(message: (string)($slugError['message'] ?? 'Invalid application slug.'));
		}

		return $appSlug;
	}//end assertNameAndSlug()

	/**
	 * The validation failure of the wizard's validate step.
	 *
	 * @param string $message The reason shown to the caller
	 *
	 * @return WizardCreationException
	 */
	private static function validationFailure(string $message): WizardCreationException {
		return new WizardCreationException(
			errorCode: 'validation_error',
			failedAtStep: 'validate',
			message: $message,
			rollbackStatus: 'none'
		);
	}//end validationFailure()

	/**
	 * Check a `fromFile` block (`{name, mime?, content}`) before anything is created.
	 *
	 * @param array<string,mixed>       $payload  The wizard POST payload
	 * @param array<string,mixed>|null  $database The checked `fromDatabase` choice, if any
	 *
	 * @return array<string,mixed>|null The read spreadsheet (see SpreadsheetAppSource::read()), or null without one
	 *
	 * @throws WizardCreationException With failedAtStep=validate when the file cannot be used
	 *
	 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/data-import-wizard/spec.md#requirement-a-maker-creates-a-new-app-from-an-uploaded-spreadsheet-req-bqcv-001
	 */
	public function validateFile(array $payload, ?array $database): ?array {
		if (($payload['fromFile'] ?? null) === null) {
			return null;
		}

		$spreadsheets = $this->sources?->spreadsheets;
		try {
			if ($database !== null) {
				throw new InvalidArgumentException('Start from a database or from a spreadsheet, not both.');
			}

			if ($spreadsheets === null) {
				throw new InvalidArgumentException('Spreadsheets cannot be imported on this instance.');
			}

			$reserved = array_values(array_filter(array_map(
				static fn ($schema): string => (string)($schema['slug'] ?? ''),
				$this->fixtures->load(fixture: ['name' => 'schemas', 'shape' => 'array'])
			)));
			return $spreadsheets->read(block: $payload['fromFile'], reservedSlugs: $reserved);
		} catch (InvalidArgumentException $e) {
			throw new WizardCreationException(
				errorCode: 'validation_error',
				failedAtStep: 'validate',
				message: $e->getMessage(),
				rollbackStatus: 'none',
				previous: $e
			);
		}
	}//end validateFile()

	/**
	 * Check a `fromDatabase` block (`{register, schemas[]}`) against the live register.
	 *
	 * @param array<string,mixed> $payload The wizard POST payload
	 *
	 * @return array{register: string, label: string, writable: bool, schemas: list<array<string, mixed>>}|null
	 *         The database to build from, or null for the default path
	 *
	 * @throws WizardCreationException With failedAtStep=validate when the block is malformed, or the
	 *                                 register is not a connected database the caller can read
	 *
	 * @spec openspec/changes/archive/2026-11-20-data-external-database-sources/specs/external-database-sources/spec.md#requirement-generate-an-app-from-a-connected-database-req-bqdb-003
	 */
	private function validateDatabase(array $payload): ?array {
		if (array_key_exists('fromDatabase', $payload) === false || $payload['fromDatabase'] === null) {
			return null;
		}

		$block = $payload['fromDatabase'];
		$tables = self::databaseTables(block: $block);

		$databases = $this->sources?->databases;
		if ($databases === null) {
			throw new WizardCreationException(
				errorCode: 'validation_error',
				failedAtStep: 'validate',
				message: 'Connected databases cannot be read on this instance.',
				rollbackStatus: 'none'
			);
		}

		try {
			return $databases->read(register: $block['register'], tables: array_values(array_filter($tables, 'is_string')));
		} catch (InvalidArgumentException $e) {
			throw new WizardCreationException(
				errorCode: 'validation_error',
				failedAtStep: 'validate',
				message: $e->getMessage(),
				rollbackStatus: 'none',
				previous: $e
			);
		}
	}//end validateDatabase()

	/**
	 * The ticked tables of a `fromDatabase` block, once its shape is checked.
	 *
	 * @param mixed $block The `fromDatabase` block.
	 *
	 * @return array<mixed> The block's `schemas` list.
	 *
	 * @throws WizardCreationException With failedAtStep=validate when the block has no register or no list of tables
	 *
	 * @spec openspec/changes/archive/2026-11-20-data-external-database-sources/specs/external-database-sources/spec.md#requirement-generate-an-app-from-a-connected-database-req-bqdb-003
	 */
	private static function databaseTables(mixed $block): array {
		$tables = null;
		if (is_array($block) === true && is_string($block['register'] ?? null) === true) {
			$tables = ($block['schemas'] ?? null);
		}

		if (is_array($tables) === false) {
			throw new WizardCreationException(
				errorCode: 'validation_error',
				failedAtStep: 'validate',
				message: 'fromDatabase needs a register and a list of tables.',
				rollbackStatus: 'none'
			);
		}

		return $tables;
	}//end databaseTables()

	/**
	 * Refuse an app slug that an existing Application already uses.
	 *
	 * @param string $appSlug The app slug.
	 *
	 * @return void
	 *
	 * @throws WizardCreationException With failedAtStep=validate on a conflict
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-11
	 */
	private function assertAppSlugFree(string $appSlug): void {
		if ($this->appSlugExists(slug: $appSlug) === true) {
			throw new WizardCreationException(
				errorCode: 'app_slug_conflict',
				failedAtStep: 'validate',
				message: ApplicationCreationService::SLUG_TAKEN,
				rollbackStatus: 'none'
			);
		}
	}//end assertAppSlugFree()

	/**
	 * Validate one version definition: a name, and a valid version slug.
	 *
	 * @param array<string,mixed> $versionDef The version definition.
	 *
	 * @return void
	 *
	 * @throws WizardCreationException With failedAtStep=validate on any failure
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-10
	 */
	private function validateVersionDef(array $versionDef): void {
		$versionSlug = (string)($versionDef['slug'] ?? '');
		$versionName = (string)($versionDef['name'] ?? '');

		if ($versionName === '') {
			throw new WizardCreationException(
				errorCode: 'validation_error',
				failedAtStep: 'validate',
				message: 'Version name must not be empty.',
				rollbackStatus: 'none'
			);
		}

		$slugError = $this->slugValidator->validateVersionSlug(slug: $versionSlug);
		if ($slugError !== []) {
			throw new WizardCreationException(
				errorCode: (string)($slugError['code'] ?? 'validation_error'),
				failedAtStep: 'validate',
				message: (string)($slugError['message'] ?? 'Invalid version slug.'),
				rollbackStatus: 'none'
			);
		}
	}//end validateVersionDef()

	/**
	 * Refuse a version chain that repeats a slug.
	 *
	 * @param array<int,array<string,mixed>> $versions The version chain.
	 *
	 * @return void
	 *
	 * @throws WizardCreationException With failedAtStep=validate on a duplicate
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-10
	 */
	private function validateChainSlugs(array $versions): void {
		$slugList = array_column($versions, 'slug');
		$chainError = $this->slugValidator->validateChainSlugs(slugs: $slugList);
		if ($chainError !== []) {
			throw new WizardCreationException(
				errorCode: 'duplicate_version_slug',
				failedAtStep: 'validate',
				message: sprintf(
					'Duplicate version slug "%s" at rows [%s].',
					$chainError['slug'] ?? '',
					implode(', ', (array)($chainError['rows'] ?? []))
				),
				rollbackStatus: 'none'
			);
		}
	}//end validateChainSlugs()

	/**
	 * Resolve the version chain from the payload.
	 *
	 * For canned presets, returns the hardcoded chain; for `custom` returns
	 * the versions array from the payload.
	 *
	 * @param array<string,mixed> $payload The wizard POST payload
	 *
	 * @return array<int,array<string,string>> Version definitions [{name, slug}, ...]
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-9
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-11
	 */
	public function resolveVersionChain(array $payload): array {
		$preset = (string)($payload['preset'] ?? '');

		if (isset(self::PRESET_CHAINS[$preset]) === true) {
			return self::PRESET_CHAINS[$preset];
		}

		// Custom preset — use the versions array.
		$versions = $payload['versions'] ?? [];
		if (is_array($versions) === false) {
			return [];
		}

		$result = [];
		foreach ($versions as $v) {
			if (is_array($v) === false) {
				continue;
			}

			$result[] = [
				'name' => (string)($v['name'] ?? ''),
				'slug' => (string)($v['slug'] ?? ''),
			];
		}

		return $result;
	}//end resolveVersionChain()

	/**
	 * Check whether an Application with the given slug already exists.
	 *
	 * @param string $slug The slug to check
	 *
	 * @return bool True when a conflicting row exists
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-10
	 */
	public function appSlugExists(string $slug): bool {
		try {
			// Pin _multitenancy: false throughout so all three calls operate in
			// the same scope and a slug taken in one org cannot appear free to
			// another (issue #163 — cross-org multitenancy flag mismatch).
			$registerId = $this->store->registerMapper->find(
				ApplicationVersionService::REGISTER_SLUG,
				_multitenancy: false
			)->getId();
			$schemaId = $this->store->schemaMapper->find(
				ApplicationVersionService::APPLICATION_SCHEMA,
				_multitenancy: false
			)->getId();

			// `_rbac` and `_multitenancy` are NAMED PARAMETERS of searchObjects
			// (`searchObjects(array $query, bool $_rbac = true, bool $_multitenancy = true, ...)`),
			// not query keys. `_multitenancy` used to be passed inside `@self`,
			// which failed twice over: the real parameter kept its `true`
			// default, AND `@self._multitenancy` became a filter condition on a
			// field that does not exist, so the search matched nothing. The
			// check therefore reported every slug as free and the wizard
			// answered 201 Created for an already-taken slug instead of 422
			// app_slug_conflict — which is what littered this instance with
			// duplicate `hello-world` Applications and made OpenRegister's
			// find-by-slug 500 on the ambiguous result.
			//
			// `_rbac: false` matters just as much here: application slugs are a
			// GLOBAL namespace (OR resolves objects by slug without an owner
			// scope), but the seeded `hello-world` is owned by `__system__`, so
			// an RBAC-filtered search run as `admin` would not see it and would
			// again report the slug as free. A uniqueness check must see every
			// row, exactly as AppNavigationService does when it enumerates apps.
			$rows = $this->store->objectService->searchObjects(
				query: [
					'@self' => [
						'register' => $registerId,
						'schema' => $schemaId,
					],
					'slug' => $slug,
				],
				_rbac: false,
				_multitenancy: false
			);

			return is_array($rows) === true && $rows !== [];
		} catch (Throwable $e) {
			// M3: Re-throw on driver error so a failing uniqueness check does NOT
			// silently fall open.  A broken OR/DB connection must never be treated as
			// "no conflict" — callers must get a clear error rather than a potential
			// duplicate-creation.
			throw new WizardCreationException(
				errorCode: 'slug_check_failed',
				failedAtStep: 'validate',
				message: 'Could not verify slug uniqueness: ' . $e->getMessage(),
				rollbackStatus: 'none',
				previous: $e
			);
		}//end try
	}//end appSlugExists()
}//end class
