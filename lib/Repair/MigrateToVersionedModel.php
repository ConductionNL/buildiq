<?php

/**
 * Buildiq MigrateToVersionedModel Repair Step
 *
 * @destructive
 *
 * SAFETY: This step deletes every pre-migration `Application` row and its
 * per-app register (`buildiq-{slug}`). ADR-002 records the explicit
 * decision to accept this data loss: existing Buildiq installs hold
 * only test data, and the new versioned model re-seeds Hello World at
 * install time via the creation-wizard capability. If a deployment is
 * known to hold real user data, that data MUST be exported before this
 * step ships.
 *
 * The step is idempotent — re-running on an already-migrated install is
 * a no-op via the short-circuit guard (spec REQ-OBGFM-002).
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Repair
 * @package  OCA\Buildiq\Repair
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-26
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-27
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-28
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-29
 */

declare(strict_types=1);

namespace OCA\Buildiq\Repair;

use OCA\Buildiq\Kernel\AppIdentity;
use OCA\Buildiq\Kernel\Contracts\ApplicationVersionServiceInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Service\RegisterService;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Destructive, idempotent green-field migration to the versioned-app model.
 */
class MigrateToVersionedModel implements IRepairStep {
	/**
	 * Schema slug introduced by the versioned-app model (post-migration).
	 */
	private const VERSIONED_SCHEMA = 'applicationVersion';

	/**
	 * IAppConfig key persisting the migration outcome so a finished (or
	 * permanently blocked) migration is never re-attempted on every
	 * repair run. Re-arm manually via
	 * `occ config:app:delete buildiq repair_migrate_versioned_model`.
	 */
	private const STATE_KEY = 'repair_migrate_versioned_model';

	/**
	 * Terminal state: every pre-migration row was migrated (or none existed).
	 * `run()` short-circuits immediately once this is persisted.
	 */
	private const STATE_DONE = 'done';

	/**
	 * Terminal state: a row still failed to migrate while running WITH
	 * system-context elevation active — an operator-facing problem, not
	 * an RBAC gap. `run()` stops retrying; re-arm via the occ command above.
	 */
	private const STATE_FAILED = 'failed';

	/**
	 * Per-row outcome: failed with elevation active, or unresolvable data
	 * (missing slug/uuid) — always operator-facing (see STATE_FAILED).
	 */
	private const ROW_FAILED = ApplicationDropper::ROW_FAILED;

	/**
	 * Reads every row of the schema being migrated.
	 *
	 * @var SchemaRowReader
	 */
	private readonly SchemaRowReader $rows;

	/**
	 * Drops one Application's per-app register and row.
	 *
	 * @var ApplicationDropper
	 */
	private readonly ApplicationDropper $dropper;

	/**
	 * Constructor.
	 *
	 * @param LoggerInterface $logger PSR logger for diagnostics
	 * @param ObjectServiceInterface $objectService OpenRegister object service
	 * @param RegisterService $registerService OpenRegister register service
	 * @param RegisterMapper $registerMapper Resolves register slugs
	 * @param SchemaMapper $schemaMapper Resolves schema slugs
	 * @param IAppConfig $appConfig Persists the migration state marker
	 *
	 * @return void
	 */
	public function __construct(
		private readonly LoggerInterface $logger,
		private readonly ObjectServiceInterface $objectService,
		private readonly RegisterService $registerService,
		private readonly RegisterMapper $registerMapper,
		private readonly SchemaMapper $schemaMapper,
		private readonly IAppConfig $appConfig,
	) {
		$this->rows    = new SchemaRowReader(objectService: $objectService);
		$this->dropper = new ApplicationDropper(
			logger: $logger,
			objectService: $objectService,
			registerService: $registerService,
			registerMapper: $registerMapper
		);
	}//end __construct()

	/**
	 * Get the human-readable name of this repair step.
	 *
	 * @return string
	 */
	#[\Override]
	public function getName(): string {
		return 'Migrate Buildiq to versioned app model (DESTRUCTIVE)';
	}//end getName()

	/**
	 * Execute the migration.
	 *
	 * Logic:
	 *   0. Short-circuit when a previous run already persisted a terminal
	 *      outcome (`done` or `failed`) — see the STATE_* constants. This is
	 *      what makes the step converge: without it, a repair step that runs
	 *      on every app-upgrade cycle re-attempts the identical doomed
	 *      operation forever, flooding the log with the same error.
	 *   1. Short-circuit when the schema is already in versioned shape.
	 *   2. Enumerate every Application row.
	 *   3. For each row: drop the per-app register (elevated via
	 *      `ObjectService::runAsSystem()` — repair steps run
	 *      without a user session, so RBAC otherwise denies every write as
	 *      "Anonymous"); on success delete the Application row; emit one
	 *      info-line; on failure log and skip the Application row.
	 *   4. Persist the aggregate outcome so the next invocation short-circuits
	 *      instead of re-attempting rows that are known done/blocked/failed.
	 *
	 * @param IOutput $output The output channel for progress reporting
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-26
	 */
	#[\Override]
	public function run(IOutput $output): void {
		if ($this->skipForRecordedState(output: $output) === true) {
			return;
		}

		if ($this->stopsEarly(output: $output) === true) {
			return;
		}

		$applications = $this->enumerateApplications();
		if ($applications === []) {
			$output->info('Migrated-to-versioned-model: no pre-migration Application rows found.');
			$this->appConfig->setValueString(AppIdentity::APP_ID, self::STATE_KEY, self::STATE_DONE);
			return;
		}

		$state = $this->migrateAll(applications: $applications, output: $output);
		$this->appConfig->setValueString(AppIdentity::APP_ID, self::STATE_KEY, $state);
	}//end run()

	/**
	 * Whether the schema is already versioned or its state cannot be read, so nothing is migrated.
	 *
	 * @param IOutput $output Output channel for progress.
	 *
	 * @return bool True when the run stops here.
	 */
	private function stopsEarly(IOutput $output): bool {
		try {
			if ($this->isAlreadyVersioned() === true) {
				$output->info('Migrated-to-versioned-model: schema already in versioned shape, skipping');
				$this->appConfig->setValueString(AppIdentity::APP_ID, self::STATE_KEY, self::STATE_DONE);
				return true;
			}
		} catch (Throwable $e) {
			// If we cannot even read the schema state we cannot safely
			// continue — assume the worst and skip rather than blow away
			// data that we may not own. Not persisted: a transient read
			// failure (e.g. DB hiccup) should not become a permanent skip.
			$this->reportUnreadableState(output: $output, error: $e);
			return true;
		}

		return false;
	}//end stopsEarly()

	/**
	 * Report that the schema state could not be read, so the run skips for safety.
	 *
	 * @param IOutput $output Output channel for progress.
	 * @param Throwable $error What the state read threw.
	 *
	 * @return void
	 */
	private function reportUnreadableState(IOutput $output, Throwable $error): void {
		$output->warning(
			'Migrated-to-versioned-model: could not determine schema state (' . $error->getMessage() . '); skipping for safety.'
		);
		$this->logger->error(
			'Buildiq: MigrateToVersionedModel short-circuit detection failed',
			['exception' => $error]
		);
	}//end reportUnreadableState()

	/**
	 * Whether a recorded done or failed state means this run is skipped (reported on the output).
	 *
	 * @param IOutput $output The repair output.
	 *
	 * @return bool
	 */
	private function skipForRecordedState(IOutput $output): bool {
		$state = $this->appConfig->getValueString(AppIdentity::APP_ID, self::STATE_KEY, '');
		if ($state === self::STATE_DONE) {
			$this->logger->debug('Buildiq: MigrateToVersionedModel already completed; skipping.');
			$output->info('Migrated-to-versioned-model: previously completed, skipping.');
			return true;
		}

		if ($state === self::STATE_FAILED) {
			$this->logger->debug('Buildiq: MigrateToVersionedModel previously failed under system context; skipping until re-armed.');
			$output->info(
				'Migrated-to-versioned-model: previously failed and needs operator attention;'
				. ' skipping (re-arm via `occ config:app:delete buildiq ' . self::STATE_KEY . '`).'
			);
			return true;
		}

		return false;
	}//end skipForRecordedState()

	/**
	 * Migrate every pre-migration Application row; the state to record is
	 * failed when any row failed, done otherwise.
	 *
	 * @param array<int, array<string, mixed>> $applications The pre-migration rows.
	 * @param IOutput                          $output       The repair output.
	 *
	 * @return string
	 */
	private function migrateAll(array $applications, IOutput $output): string {
		$sawFailed = false;

		foreach ($applications as $application) {
			$rowOutcome = $this->dropper->drop(
				application: $application,
				output: $output
			);

			if ($rowOutcome === self::ROW_FAILED) {
				$sawFailed = true;
			}
		}

		// Failed beats done. Initialising to the default and keeping a single
		// `if` drops the bare `else` without adding a path to run()'s
		// already-flagged NPath complexity.
		$state = self::STATE_DONE;
		if ($sawFailed === true) {
			$state = self::STATE_FAILED;
		}

		return $state;
	}//end migrateAll()

	/**
	 * Detect whether the schema is already in versioned shape.
	 *
	 * Short-circuit fires when EITHER:
	 *   - The `applicationVersion` schema exists in the `buildiq`
	 *     register; OR
	 *   - No pre-migration Application row carries a `currentVersion`
	 *     field (all surviving rows already match the new shape).
	 *
	 * @return bool True when the schema is already versioned
	 *
	 * @throws Throwable Propagated by callers — the caller decides whether
	 *                   to abort or continue
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-27
	 */
	private function isAlreadyVersioned(): bool {
		// The previous check was "does the versioned schema exist?" — but
		// InitializeSettings imports the schema register BEFORE this step
		// runs, so the `applicationVersion` schema is always present by
		// the time we reach here. That made the short-circuit always fire
		// and the migration always skip (issue #69).
		//
		// Correct check: examine the Application rows themselves. If any
		// row carries a legacy top-level `manifest` / `version` / `status`
		// / `currentVersion` field (the pre-spec-C shape), the install
		// still has pre-migration data. If no Application rows exist OR
		// all surviving rows already match the post-C shape, we're
		// versioned.
		try {
			$applications = $this->enumerateApplications();
		} catch (Throwable) {
			// No buildiq register or no Application schema — fresh
			// install. Nothing to migrate.
			return true;
		}

		return self::anyPreVersionedRow(applications: $applications) === false;
	}//end isAlreadyVersioned()

	/**
	 * Whether one of the Application rows still carries a pre-spec-C key.
	 *
	 * @param array<int,array<string,mixed>> $applications The Application rows.
	 *
	 * @return bool
	 */
	private static function anyPreVersionedRow(array $applications): bool {
		foreach ($applications as $row) {
			// Pre-C shape keys we need to migrate away from.
			if (array_intersect_key($row, array_flip(['currentVersion', 'manifest', 'version', 'status'])) !== []) {
				return true;
			}
		}

		return false;
	}//end anyPreVersionedRow()

	/**
	 * Fetch every Application row in the `buildiq` register.
	 *
	 * @return array<int,array<string,mixed>>
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-26
	 */
	private function enumerateApplications(): array {
		try {
			$registerId = $this->registerMapper->find(
				ApplicationVersionServiceInterface::REGISTER_SLUG,
				_multitenancy: false
			)->getId();
			$schemaId = $this->schemaMapper->find(
				ApplicationVersionServiceInterface::APPLICATION_SCHEMA,
				_multitenancy: false
			)->getId();
		} catch (Throwable $e) {
			$this->logger->debug(
				'Buildiq: MigrateToVersionedModel enumeration found no register/schema: ' . $e->getMessage()
			);
			return [];
		}

		return $this->rows->rows(registerId: $registerId, schemaId: $schemaId);
	}//end enumerateApplications()
}//end class
