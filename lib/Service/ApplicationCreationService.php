<?php

/**
 * Buildiq ApplicationCreationService
 *
 * Owns the atomic creation flow for the `POST /api/applications/wizard`
 * endpoint (spec `buildiq-app-creation-wizard`, REQ-OBWIZ-007 through
 * REQ-OBWIZ-010).
 *
 * Flow per Decision 7 of the design:
 *   1. Validate the whole payload (slugs, chain, app-slug uniqueness).
 *   2. Create the Application record (caller becomes sole owner).
 *   3. For each version in chain order:
 *      a. Create the ApplicationVersion record.
 *      b. Provision the per-version OR register.
 *   4. Wire the `promotesTo` chain on non-terminal versions.
 *   5. Set Application.productionVersion to the terminal version.
 *
 * On any failure at any step: roll back in reverse creation order —
 * registers first, then ApplicationVersion rows, then Application row.
 * Rollback is best-effort; failures during rollback are logged and
 * accumulated in the WizardCreationException's orphanedResources list.
 *
 * All persistence flows through OpenRegister abstractions (ADR-022).
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-9
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-10
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-11
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-12
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-13
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-14
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-15
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Exception\WizardCreationException;
use OCA\Buildiq\Kernel\Contracts\ApplicationCreationServiceInterface;
use OCA\Buildiq\Service\Creation\CreationPayloadValidator;
use OCA\Buildiq\Service\Creation\CreationPublication;
use OCA\Buildiq\Service\Creation\CreationRollback;
use OCA\Buildiq\Service\Creation\VersionManifestContext;
use OCA\Buildiq\Service\Creation\VersionRegisterProvisioner;
use OCA\Buildiq\Service\Creation\WizardFixtures;
use OCA\Buildiq\Support\ApplicationStories;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Kernel\Contracts\Value\LockRequest;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\UnlockRequest;
use OCA\OpenRegister\Service\RegisterService;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Atomic creation orchestrator for the app-creation wizard.
 *
 * This is an ADR-031 §Exceptions(3) imperative surface — the OR layer has
 * no transaction that spans Application, N ApplicationVersion rows, and
 * N register provisions simultaneously, so we implement a careful-sequencing
 * + reverse-delete rollback strategy.
 */
class ApplicationCreationService implements ApplicationCreationServiceInterface {
	/**
	 * Default semver for every wizard-provisioned ApplicationVersion.
	 */
	private const INITIAL_SEMVER = '0.1.0';

	/**
	 * The refusal of a taken slug. It names neither the slug's app nor its
	 * organisation, so a slug held by another organisation's scoped app tells
	 * the maker nothing about who holds it (REQ-BQOS-004).
	 *
	 * @var string
	 */
	public const SLUG_TAKEN = 'This slug is taken. Choose another.';

	/**
	 * The wizard's default manifest and schema fixtures.
	 *
	 * @var WizardFixtures
	 */
	private readonly WizardFixtures $fixtures;

	/**
	 * Validates the payload and resolves its version chain.
	 *
	 * @var CreationPayloadValidator
	 */
	private readonly CreationPayloadValidator $validator;

	/**
	 * Writes each version's register and schema context into its manifest.
	 *
	 * @var VersionManifestContext
	 */
	private readonly VersionManifestContext $manifestContext;

	/**
	 * Creates and removes the per-version registers.
	 *
	 * @var VersionRegisterProvisioner
	 */
	private readonly VersionRegisterProvisioner $registers;

	/**
	 * Tears a failed creation down.
	 *
	 * @var CreationRollback
	 */
	private readonly CreationRollback $rollback;

	/**
	 * Chains the versions and publishes the route.
	 *
	 * @var CreationPublication
	 */
	private readonly CreationPublication $publication;

	/**
	 * Constructor.
	 *
	 * @param LoggerInterface $logger PSR logger for diagnostics
	 * @param RegisterStore $store OpenRegister's object service, register and schema mappers and audit trail.
	 * @param RegisterService $registerService OpenRegister register-level service
	 * @param IUserSession $userSession Current Nextcloud user session
	 * @param SlugValidator $slugValidator Slug validation helper
	 * @param AppStartSources|null $sources The starting points beside the default app: a connected database or a spreadsheet.
	 * @param AppOrganisationGuard|null $organisationGuard Gives a new app its default organisation scope; null leaves it absent.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly LoggerInterface $logger,
		private readonly RegisterStore $store,
		private readonly RegisterService $registerService,
		private readonly IUserSession $userSession,
		private readonly SlugValidator $slugValidator,
		private readonly ?AppStartSources $sources = null,
		private readonly ?AppOrganisationGuard $organisationGuard = null,
	) {
		$this->fixtures = new WizardFixtures();
		$this->validator = new CreationPayloadValidator(store: $store, slugValidator: $slugValidator, fixtures: $this->fixtures, sources: $sources);
		$this->manifestContext = new VersionManifestContext();
		$this->registers = new VersionRegisterProvisioner(store: $store, registerService: $registerService, logger: $logger);
		$this->rollback = new CreationRollback(logger: $logger, store: $store, registers: $this->registers, sources: $sources);
		$this->publication = new CreationPublication(logger: $logger, store: $store, rollback: $this->rollback);
	}//end __construct()

	/**
	 * Execute the full atomic creation flow for the wizard payload.
	 *
	 * @param array<string,mixed> $payload The wizard POST payload (validated internally)
	 *
	 * @return string The newly-created Application's UUID
	 *
	 * @throws WizardCreationException On validation failure (failedAtStep=validate)
	 *                                 or on any mid-flight creation failure (with rollback)
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-12
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-13
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-14
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-15
	 */
	#[\Override]
	public function createApplication(array $payload): string {
		// M2: Acquire a per-slug advisory lock before the slug-uniqueness check so
		// the check and the saveObject are atomic with respect to concurrent callers
		// for the same slug (issue #163 — TOCTOU).  The lock key is intentionally
		// NOT an object UUID (no application exists yet) so we prefix with "slug:"
		// to avoid colliding with real object locks in the OR lock table.
		$appSlug = (string)($payload['slug'] ?? '');
		$lockKey = 'createApp:' . $appSlug;
		$locked = $this->acquireSlugLock(appSlug: $appSlug, lockKey: $lockKey);

		try {
			return $this->runCreation(payload: $payload);
		} finally {
			// M2: Release the per-slug advisory lock regardless of outcome.
			if ($locked === true) {
				try {
					$this->store->objectService->unlockObject(new UnlockRequest(identifier: $lockKey, advisory: true));
				} catch (Throwable $unlockError) {
					$this->logger->warning(
						'Buildiq: failed to release slug lock ' . $lockKey,
						['exception' => $unlockError->getMessage()]
					);
				}
			}
		}//end try

	}//end createApplication()

	/**
	 * Take the per-slug advisory lock; a lock held by another request is a slug conflict.
	 *
	 * @param string $appSlug The requested Application slug ('' takes no lock)
	 * @param string $lockKey The lock identifier
	 *
	 * @return bool Whether a lock was taken
	 *
	 * @throws WizardCreationException When another request holds the lock
	 */
	private function acquireSlugLock(string $appSlug, string $lockKey): bool {
		if ($appSlug === '') {
			return false;
		}

		$request = self::slugLockRequest(lockKey: $lockKey, advisorySupported: property_exists(LockRequest::class, 'advisory'));
		try {
			$this->store->objectService->lockObject($request);
		} catch (Throwable $lockError) {
			throw new WizardCreationException(
				errorCode: 'app_slug_conflict',
				failedAtStep: 'validate',
				message: sprintf(
					'An Application with slug "%s" is being created by another request.',
					$appSlug
				),
				rollbackStatus: 'none',
				previous: $lockError
			);
		}

		return true;
	}//end acquireSlugLock()

	/**
	 * The advisory lock request for a slug.
	 *
	 * An OpenRegister whose LockRequest has no advisory field still takes the advisory
	 * lock, after finding no stored object under the key.
	 *
	 * @param string $lockKey           The lock identifier
	 * @param bool   $advisorySupported Whether OpenRegister's LockRequest carries `advisory`
	 *
	 * @return LockRequest The request, advisory where OpenRegister supports it
	 */
	private static function slugLockRequest(string $lockKey, bool $advisorySupported): LockRequest {
		if ($advisorySupported === true) {
			return new LockRequest(identifier: $lockKey, process: 'buildiq.createApplication', duration: 10, advisory: true);
		}

		return new LockRequest(identifier: $lockKey, process: 'buildiq.createApplication', duration: 10);
	}//end slugLockRequest()

	/**
	 * Validate the payload, then create the Application, its versions, the
	 * promotion chain, the production pointer and the route, in that order.
	 *
	 * @param array<string,mixed> $payload The wizard POST payload
	 *
	 * @return string The newly-created Application's UUID
	 *
	 * @throws WizardCreationException On validation failure or on any creation failure (with rollback)
	 */
	private function runCreation(array $payload): string {
		// ---- Step 1: Validate -----------------------------------------------
		$plan = $this->creationPlan(payload: $payload);

		// ---- State tracker for rollback -------------------------------------
		$state = self::emptyCreationState();

		// ---- Step 2: Create Application -------------------------------------
		$state['applicationUuid'] = $this->createApplicationRecord(plan: $plan);
		if ($state['applicationUuid'] === '') {
			$this->rollback->rollbackAndThrow(
				state: $state,
				failedAtStep: 'create-application',
				cause: 'Application record was not assigned a UUID by OR.'
			);
		}

		$this->createVersions(plan: $plan, state: $state);
		$this->importFile(plan: $plan, state: $state);
		$this->publication->wirePromotionChain(plan: $plan, state: $state);
		$this->publication->setProductionVersion(applicationPayload: $this->applicationPayload(plan: $plan), plan: $plan, state: $state);
		$this->publication->publishRoute(plan: $plan, state: $state);

		$versionCount = count($plan['versions']);
		$this->logger->info(
			'Buildiq: wizard successfully created Application ' . $plan['slug']
			. ' (uuid: ' . $state['applicationUuid'] . ') with ' . $versionCount . ' version(s).'
		);

		return $state['applicationUuid'];
	}//end runCreation()

	/**
	 * Validate the payload and gather what the creation steps read from it.
	 *
	 * @param array<string,mixed> $payload The wizard POST payload
	 *
	 * @return array<string,mixed> The plan: slug, database, file, name, description, versions and stories
	 *
	 * @throws WizardCreationException On validation failure
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ApplicationStories is a pure transformation with no collaborators.
	 */
	private function creationPlan(array $payload): array {
		$database = $this->validator->validate(payload: $payload);
		$plan = [
			'slug' => (string)($payload['slug'] ?? ''),
			'database' => $database,
			'file' => $this->validator->validateFile(payload: $payload, database: $database),
			'name' => (string)($payload['name'] ?? ''),
			'description' => (string)($payload['description'] ?? ''),
			'versions' => $this->validator->resolveVersionChain(payload: $payload),
			'stories' => ApplicationStories::sanitise(stories: ($payload['stories'] ?? [])),
		];

		return $plan;
	}//end creationPlan()

	/**
	 * The rollback state before any step ran: what each step created, so a
	 * later failure can undo it. Versions, registers, payloads, routes and file
	 * schemas are indexed by version slug.
	 *
	 * @return array<string,mixed>
	 */
	private static function emptyCreationState(): array {
		return [
			'applicationUuid' => null,
			'versionUuids' => [],
			'registerSlugs' => [],
			'versionPayloads' => [],
			'routeUuids' => [],
			'fileSchemas' => [],
			'importJobId' => null,
		];
	}//end emptyCreationState()

	/**
	 * The Application payload with the plan's stories, when the plan has any;
	 * a plan without stories leaves the payload as it is.
	 *
	 * @param array<string, mixed> $payload The Application payload.
	 * @param array<string, mixed> $plan    The resolved creation plan.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/specs/ai-copilot/spec.md#requirement-the-created-app-keeps-its-stories-req-bqch-007
	 */
	private function withStories(array $payload, array $plan): array {
		if (($plan['stories'] ?? []) !== []) {
			$payload['stories'] = $plan['stories'];
		}

		return $payload;
	}//end withStories()

	/**
	 * The Application as the wizard stores it: the caller as sole owner, the
	 * stories, the bound database and the organisation scope. Each full save of
	 * the record starts from it, so a later save keeps what the first one wrote.
	 *
	 * @param array<string,mixed> $plan The validated slug, name, description and versions
	 *
	 * @return array<string,mixed> The Application payload
	 */
	private function applicationPayload(array $plan): array {
		$applicationPayload = [
			'slug' => $plan['slug'],
			'name' => $plan['name'],
			'description' => $plan['description'],
			'permissions' => [
				'owners' => ['user:' . $this->resolveCallerUid()],
				'editors' => [],
				'viewers' => [],
			],
		];
		$applicationPayload = $this->withStories(payload: $applicationPayload, plan: $plan);

		if (($plan['database'] ?? null) !== null) {
			// REQ-BQDB-003: the database is bound as a data register; whether it
			// takes writes is read from OpenRegister each time, never stored here.
			$applicationPayload['dataRegisters'] = [
				['register' => $plan['database']['register'], 'label' => $plan['database']['label']],
			];
		}

		// A new app starts as "This organisation only" while multitenancy is on;
		// OpenRegister holds it in the creator's active organisation (REQ-BQOS-001).
		if ($this->organisationGuard !== null) {
			$applicationPayload['organisationScope'] = $this->organisationGuard->defaultScope();
		}

		return $applicationPayload;
	}//end applicationPayload()

	/**
	 * Create the Application record with the caller as sole owner.
	 *
	 * @param array<string,mixed> $plan The validated slug, name, description and versions
	 *
	 * @return string The UUID OpenRegister assigned ('' when none)
	 *
	 * @throws WizardCreationException On a slug conflict or any other save failure
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function createApplicationRecord(array $plan): string {
		$applicationPayload = $this->applicationPayload(plan: $plan);

		try {
			$created = $this->store->objectService->saveObject(
				object: $applicationPayload,
				options: new ObjectSaveOptions(target: new ObjectFindTarget(
						register: ApplicationVersionService::REGISTER_SLUG,
						schema: ApplicationVersionService::APPLICATION_SCHEMA
					))
			);
			$appData = ObjectRecord::toArray(object: $created);
			return (string)($appData['id'] ?? $appData['uuid'] ?? '');
		} catch (Throwable $e) {
			// Detect TOCTOU duplicate-slug races: two concurrent createApp calls both
			// passed appSlugExists() then both tried saveObject — the second one will
			// receive a unique-constraint violation (issue #163).
			$errorMsg = $e->getMessage();
			if (self::isSlugConflict(errorMsg: $errorMsg) === true) {
				throw new WizardCreationException(
					errorCode: 'app_slug_conflict',
					failedAtStep: 'validate',
					message: self::SLUG_TAKEN,
					rollbackStatus: 'none',
					previous: $e
				);
			}

			$this->logger->error(
				'Buildiq: wizard create-application failed for slug ' . $plan['slug'] . ': ' . $errorMsg,
				['exception' => $e]
			);
			throw new WizardCreationException(
				errorCode: 'wizard_rollback',
				failedAtStep: 'create-application',
				message: $errorMsg,
				rollbackStatus: 'complete',
				previous: $e
			);
		}//end try
	}//end createApplicationRecord()

	/**
	 * Whether a save failure is a unique-constraint violation on the slug.
	 *
	 * @param string $errorMsg The message of the save failure.
	 *
	 * @return bool True for a duplicate-slug race.
	 */
	private static function isSlugConflict(string $errorMsg): bool {
		return str_contains($errorMsg, 'Duplicate')
			|| str_contains($errorMsg, 'duplicate')
			|| str_contains($errorMsg, 'unique constraint')
			|| str_contains($errorMsg, 'UNIQUE');
	}//end isSlugConflict()

	/**
	 * Step 3: create each ApplicationVersion and provision its register, in chain order.
	 *
	 * @param array<string,mixed> $plan The validated slug, name, description and versions
	 * @param array<string,mixed> $state Creation state tracker (by ref)
	 *
	 * @return void
	 *
	 * @throws WizardCreationException On any failure (with rollback)
	 */
	private function createVersions(array $plan, array &$state): void {
		$defaultManifest = $this->versionManifest(plan: $plan, state: $state);
		$defaultSchemas = $this->fixtures->load(fixture: ['name' => 'schemas', 'shape' => 'array']);
		$dataRegisters = [];
		if ($plan['database'] !== null) {
			$dataRegisters[] = $plan['database']['register'];
		}

		if (($plan['file'] ?? null) !== null) {
			$defaultSchemas[] = $plan['file']['schema'];
		}

		foreach ($plan['versions'] as $versionDef) {
			$versionSlug = (string)($versionDef['slug'] ?? '');
			$version = [
				'appSlug' => $plan['slug'],
				'slug' => $versionSlug,
				'name' => (string)($versionDef['name'] ?? ''),
				// Prefix from the constant, never typed: see
				// ApplicationVersionService::VERSION_REGISTER_PREFIX.
				'registerSlug' => ApplicationVersionService::VERSION_REGISTER_PREFIX . $plan['slug'] . '-' . $versionSlug,
				'manifest' => $defaultManifest,
				'schemas' => $defaultSchemas,
				'dataRegisters' => $dataRegisters,
			];

			$this->createVersionRecord(version: $version, state: $state);
			if (($plan['file'] ?? null) !== null) {
				$state['fileSchemas'][] = $plan['slug'] . '-' . $versionSlug . '-' . $plan['file']['schema']['slug'];
			}

			$this->provisionVersionRegister(version: $version, state: $state);
		}
	}//end createVersions()

	/**
	 * The manifest every version starts from: the database's pages for "Start
	 * from a database", else the default manifest.
	 *
	 * @param array<string,mixed> $plan The validated plan (`database` is null or the read database).
	 * @param array<string,mixed> $state Creation state tracker, for the rollback when the build fails
	 *
	 * @return array<string,mixed> The manifest
	 *
	 * @throws WizardCreationException When the database's pages cannot be built (with rollback)
	 *
	 * @spec openspec/changes/archive/2026-11-20-data-external-database-sources/specs/external-database-sources/spec.md#requirement-generate-an-app-from-a-connected-database-req-bqdb-003
	 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/data-import-wizard/spec.md#requirement-a-maker-creates-a-new-app-from-an-uploaded-spreadsheet-req-bqcv-001
	 */
	private function versionManifest(array $plan, array $state): array {
		if (($plan['file'] ?? null) !== null) {
			return $this->fileManifest(plan: $plan, state: $state);
		}

		if ($plan['database'] === null) {
			return $this->fixtures->load(fixture: ['name' => 'manifest', 'shape' => 'object']);
		}

		$builder = ($this->sources ?? new AppStartSources())->manifests();
		try {
			return $builder->build(
				register: $plan['database']['register'],
				schemas: $plan['database']['schemas'],
				writable: $plan['database']['writable']
			);
		} catch (Throwable $e) {
			$this->rollback->rollbackAndThrow(state: $state, failedAtStep: 'build-database-manifest', cause: $e);
		}
	}//end versionManifest()

	/**
	 * The manifest of an app started from a spreadsheet: a list page (first, so the
	 * app opens on it) and a detail page bound to the schema the header row made.
	 *
	 * @param array<string,mixed> $plan  The validated plan (`file` is the read spreadsheet).
	 * @param array<string,mixed> $state Creation state tracker, for the rollback when the build fails
	 *
	 * @return array<string,mixed> The manifest; `{registerSlug}` and the schema prefix are filled in per version.
	 *
	 * @throws WizardCreationException When the pages cannot be built (with rollback)
	 *
	 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/data-import-wizard/spec.md#requirement-a-maker-creates-a-new-app-from-an-uploaded-spreadsheet-req-bqcv-001
	 */
	private function fileManifest(array $plan, array $state): array {
		$builder = ($this->sources ?? new AppStartSources())->manifests();
		try {
			return $builder->build(register: '{registerSlug}', schemas: [$plan['file']['schema']], writable: true);
		} catch (Throwable $e) {
			$this->rollback->rollbackAndThrow(state: $state, failedAtStep: 'build-file-manifest', cause: $e);
		}
	}//end fileManifest()

	/**
	 * Load the spreadsheet's rows into the first version's register, as records of
	 * the schema its header row made. Any import error rolls the whole app back.
	 *
	 * @param array<string,mixed> $plan  The validated plan.
	 * @param array<string,mixed> $state Creation state tracker (by ref; keeps the import job for the rollback)
	 *
	 * @return void
	 *
	 * @throws WizardCreationException With failedAtStep=import-file when the import fails (with rollback)
	 *
	 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/data-import-wizard/spec.md#requirement-a-maker-creates-a-new-app-from-an-uploaded-spreadsheet-req-bqcv-001
	 */
	private function importFile(array $plan, array &$state): void {
		$spreadsheets = $this->sources?->spreadsheets;
		if (($plan['file'] ?? null) === null || $spreadsheets === null) {
			return;
		}

		$firstSlug = (string)($plan['versions'][0]['slug'] ?? '');
		try {
			$register = $this->store->registerMapper->find($state['registerSlugs'][$firstSlug], _multitenancy: false);
			$schema = $this->store->schemaMapper->find($state['fileSchemas'][0], _multitenancy: false);
			$summary = $spreadsheets->import(
				file: $plan['file'],
				register: $register,
				schema: $schema,
				user: $this->userSession->getUser()
			);
		} catch (Throwable $e) {
			$this->rollback->rollbackAndThrow(state: $state, failedAtStep: 'import-file', cause: 'The file could not be imported: ' . $e->getMessage());
		}

		$state['importJobId'] = $summary['importJobId'];
		if ($summary['errors'] !== []) {
			$cause = sprintf('The file could not be imported: %d row(s) were refused.', count($summary['errors']));
			$this->rollback->rollbackAndThrow(
				state: $state,
				failedAtStep: 'import-file',
				cause: trim($cause . ' ' . self::firstError(errors: $summary['errors']))
			);
		}
	}//end importFile()

	/**
	 * The first import error as one line for the wizard.
	 *
	 * @param list<mixed> $errors The import's errors.
	 *
	 * @return string
	 */
	private static function firstError(array $errors): string {
		$first = $errors[0] ?? '';
		if (is_array($first) === true) {
			$first = ($first['error'] ?? $first['message'] ?? json_encode($first));
		}

		return trim((string)$first);
	}//end firstError()

	/**
	 * 3a: create one ApplicationVersion and track it for rollback and chain wiring.
	 *
	 * @param array<string,mixed> $version The app slug, version slug, name, register slug, manifest and schemas
	 * @param array<string,mixed> $state Creation state tracker (by ref)
	 *
	 * @return void
	 *
	 * @throws WizardCreationException On failure (with rollback)
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function createVersionRecord(array $version, array &$state): void {
		$versionSlug = $version['slug'];
		$registerSlug = $version['registerSlug'];
		$versionManifest = $this->manifestContext->substituteVersionContext(
			manifest: $version['manifest'],
			registerSlug: $registerSlug,
			schemaSlugPrefix: $version['appSlug'] . '-' . $versionSlug . '-',
			dataRegisters: ($version['dataRegisters'] ?? [])
		);

		$versionPayload = [
			'name' => $version['name'],
			'slug' => $versionSlug,
			'manifest' => $versionManifest,
			'register' => $registerSlug,
			'semver' => self::INITIAL_SEMVER,
			'status' => 'draft',
			'application' => $state['applicationUuid'],
		];

		try {
			$createdVersion = $this->store->objectService->saveObject(
				object: $versionPayload,
				options: new ObjectSaveOptions(target: new ObjectFindTarget(
						register: ApplicationVersionService::REGISTER_SLUG,
						schema: ApplicationVersionService::APPLICATION_VERSION_SCHEMA
					))
			);
			$versionData = ObjectRecord::toArray(object: $createdVersion);
			$versionUuid = (string)($versionData['id'] ?? $versionData['uuid'] ?? '');
			$state['versionUuids'][$versionSlug] = $versionUuid;
			$state['registerSlugs'][$versionSlug] = $registerSlug;
			// Keep the full payload so we can do the chain-wiring patch
			// below without OR rejecting a partial payload against the
			// schema's `required[]` validator (issue #71).
			$state['versionPayloads'][$versionSlug] = $versionPayload;
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: wizard create-version failed for ' . $versionSlug . ': ' . $e->getMessage(),
				['exception' => $e]
			);
			$this->rollback->rollbackAndThrow(state: $state, failedAtStep: 'create-version-' . $versionSlug, cause: $e);
		}//end try
	}//end createVersionRecord()

	/**
	 * 3b: provision the per-version register.
	 *
	 * @param array<string,mixed> $version The app slug, version slug, name, register slug, manifest and schemas
	 * @param array<string,mixed> $state Creation state tracker
	 *
	 * @return void
	 *
	 * @throws WizardCreationException On failure (with rollback)
	 */
	private function provisionVersionRegister(array $version, array $state): void {
		$registerSlug = $version['registerSlug'];
		try {
			$this->registers->provisionRegister(version: $version);
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: wizard register-provision failed for ' . $registerSlug . ': ' . $e->getMessage(),
				['exception' => $e]
			);
			$this->rollback->rollbackAndThrow(state: $state, failedAtStep: 'register-provision-' . $version['slug'], cause: $e);
		}//end try
	}//end provisionVersionRegister()









	/**
	 * Get the UID of the currently authenticated user.
	 *
	 * @return string The user UID, or 'unknown' when no session is active
	 */
	private function resolveCallerUid(): string {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return 'unknown';
		}

		return $user->getUID();
	}//end resolveCallerUid()
}//end class
