<?php

/**
 * Buildiq MigrateAppOverridesToHybrid Repair Step
 *
 * One-time, idempotent migration from the retired standalone `AppOverride`
 * schema to the unified app model (unify-apps-with-app-type). Each pre-existing
 * `AppOverride` row is converted into a HYBRID `Application` (`appType:hybrid`,
 * `slug = appId`, `baseRef.id = appId`) plus a delta-only `ApplicationVersion`
 * (`manifest:{}`, `manifestDelta` = the override delta), with the Application's
 * `productionVersion` pointed at that version. After each row is copied and
 * verified, the source `AppOverride` row is DELETED (clean break, D-RETIRE).
 * Once every row is migrated the now-empty `app-override` schema is dropped from
 * the `buildiq` register so the unified model is the single source of truth.
 *
 * Idempotent: on a fresh install (no `app-override` schema) the step is a
 * no-op; on a re-run after migration it finds no rows and exits cleanly; a row
 * whose hybrid Application already exists updates that app's version delta in
 * place rather than creating a duplicate (delegated to AppOverrideService).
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
 * @spec openspec/specs/unified-app-model/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Repair;

use OCA\Buildiq\Kernel\Contracts\AppOverrideServiceInterface;
use OCA\Buildiq\Kernel\Values\OverrideWriteContext;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Idempotent migration of AppOverride rows into hybrid Applications.
 *
 * @spec openspec/specs/unified-app-model/spec.md
 */
class MigrateAppOverridesToHybrid implements IRepairStep {
	/**
	 * The retired schema slug being migrated away from.
	 */
	private const LEGACY_SCHEMA_SLUG = 'app-override';

	/**
	 * Reads every row of the schema being migrated.
	 *
	 * @var SchemaRowReader
	 */
	private readonly SchemaRowReader $rows;

	/**
	 * Constructor.
	 *
	 * @param LoggerInterface $logger PSR logger for diagnostics.
	 * @param ObjectServiceInterface $objectService OpenRegister object service.
	 * @param RegisterMapper $registerMapper Resolves the buildiq register id.
	 * @param SchemaMapper $schemaMapper Resolves + drops the app-override schema.
	 * @param AppOverrideServiceInterface $appOverrideService Unified hybrid-app store (create/update path).
	 *
	 * @return void
	 */
	public function __construct(
		private readonly LoggerInterface $logger,
		private readonly ObjectServiceInterface $objectService,
		private readonly RegisterMapper $registerMapper,
		private readonly SchemaMapper $schemaMapper,
		private readonly AppOverrideServiceInterface $appOverrideService,
	) {
		$this->rows = new SchemaRowReader(objectService: $objectService);
	}//end __construct()

	/**
	 * Get the human-readable name of this repair step.
	 *
	 * @return string
	 *
	 * @spec openspec/specs/unified-app-model/spec.md
	 */
	#[\Override]
	public function getName(): string {
		return 'Migrate Buildiq AppOverride records to hybrid Applications';
	}//end getName()

	/**
	 * Execute the migration.
	 *
	 * @param IOutput $output The output channel for progress reporting.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/unified-app-model/spec.md
	 */
	#[\Override]
	public function run(IOutput $output): void {
		$schemaId = $this->resolveLegacySchemaId();
		if ($schemaId === null) {
			$output->info('Migrate-app-overrides-to-hybrid: no app-override schema present, nothing to migrate.');
			return;
		}

		$failed = $this->migrateRows(rows: $this->enumerateLegacyOverrides(schemaId: $schemaId), output: $output);

		// Clean break: drop the legacy schema so the unified model is the single
		// source of truth (D-RETIRE) — but ONLY when EVERY row migrated. Dropping
		// the schema cascade-deletes any rows still under it, so a partial failure
		// must retain the schema (and its un-migrated rows) for the next run to
		// retry; otherwise un-migrated overrides would be silently destroyed.
		if ($failed === 0) {
			$this->dropLegacySchema(schemaId: $schemaId, output: $output);
			return;
		}

		$this->reportRetainedSchema(failed: $failed, output: $output);

	}//end run()

	/**
	 * Migrate every legacy row and report how many moved.
	 *
	 * @param iterable<array<string,mixed>> $rows The legacy AppOverride rows.
	 * @param IOutput $output Output channel for progress.
	 *
	 * @return int The number of rows that failed to migrate.
	 */
	private function migrateRows(iterable $rows, IOutput $output): int {
		$migrated = 0;
		$failed = 0;
		foreach ($rows as $row) {
			if ($this->migrateOne(row: $row, output: $output) === true) {
				$migrated++;
				continue;
			}

			$failed++;
		}

		$output->info('Migrate-app-overrides-to-hybrid: migrated ' . $migrated . ' override(s) to hybrid apps.');

		return $failed;
	}//end migrateRows()

	/**
	 * Report that the legacy schema was kept because some rows did not migrate.
	 *
	 * @param int $failed The number of rows that failed to migrate.
	 * @param IOutput $output Output channel for progress.
	 *
	 * @return void
	 */
	private function reportRetainedSchema(int $failed, IOutput $output): void {
		$output->warning(
			'Migrate-app-overrides-to-hybrid: ' . $failed . ' override(s) failed to migrate; '
			. 'retaining the app-override schema and its rows for retry (schema NOT dropped).'
		);
		$this->logger->warning(
			'Buildiq: MigrateAppOverridesToHybrid: schema retained — ' . $failed . ' override(s) un-migrated'
		);
	}//end reportRetainedSchema()

	/**
	 * Resolve the numeric id of the legacy `app-override` schema, if present.
	 *
	 * @return int|null The schema id, or null when the schema does not exist.
	 */
	private function resolveLegacySchemaId(): ?int {
		try {
			return $this->schemaMapper->find(self::LEGACY_SCHEMA_SLUG, _multitenancy: false)->getId();
		} catch (Throwable $e) {
			$this->logger->debug(
				'Buildiq: MigrateAppOverridesToHybrid: no app-override schema (' . $e->getMessage() . ').'
			);
			return null;
		}

	}//end resolveLegacySchemaId()

	/**
	 * Fetch every legacy AppOverride row in the buildiq register.
	 *
	 * @param int $schemaId The resolved app-override schema id.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function enumerateLegacyOverrides(int $schemaId): array {
		try {
			$registerId = $this->registerMapper->find(
				AppOverrideServiceInterface::REGISTER_SLUG,
				_multitenancy: false
			)->getId();
		} catch (Throwable $e) {
			$this->logger->debug(
				'Buildiq: MigrateAppOverridesToHybrid: buildiq register not found (' . $e->getMessage() . ').'
			);
			return [];
		}

		return $this->rows->rows(registerId: $registerId, schemaId: $schemaId);
	}//end enumerateLegacyOverrides()

	/**
	 * Migrate one legacy override row into the unified hybrid-app model.
	 *
	 * Delegates the create-or-update to AppOverrideService::upsert (idempotent
	 * find-by-appId), then deletes the source row once the copy succeeded.
	 *
	 * @param array<string, mixed> $row The legacy AppOverride row.
	 * @param IOutput $output Output channel for progress.
	 *
	 * @return bool True when the row was migrated (or already migrated) and removed.
	 */
	private function migrateOne(array $row, IOutput $output): bool {
		$appId = (string)($row['appId'] ?? '');
		if ($appId === '') {
			$this->logger->warning(
				'Buildiq: MigrateAppOverridesToHybrid skipped a row without appId',
				['row' => $row]
			);
			return false;
		}

		if ($this->upsertOverride(row: $row, output: $output) === false) {
			return false;
		}

		$this->deleteSource(row: $row, appId: $appId);

		$output->info('Migrate-app-overrides-to-hybrid: migrated override \'' . $appId . '\' to a hybrid app.');
		return true;
	}//end migrateOne()

	/**
	 * Create or update the hybrid app for one legacy override row.
	 *
	 * @param array<string, mixed> $row The legacy AppOverride row.
	 * @param IOutput $output Output channel for progress.
	 *
	 * @return bool True when the upsert succeeded; false (source row kept) when it threw.
	 */
	private function upsertOverride(array $row, IOutput $output): bool {
		$appId = (string)($row['appId'] ?? '');
		try {
			// Repair steps run as the Anonymous system user, which cannot
			// satisfy the Application schema's create:[admin] guard — write in
			// system context so OR RBAC + multitenancy are bypassed.
			$override = ['appId' => $appId, 'delta' => $this->deltaOf(row: $row), 'baseRef' => $this->encodedBaseRef(row: $row)];
			$this->appOverrideService->upsert(override: $override, updatedBy: (string)($row['updatedBy'] ?? ''), context: OverrideWriteContext::System);

			return true;
		} catch (Throwable $e) {
			$this->reportUpsertFailure(output: $output, failure: ['appId' => $appId, 'message' => $e->getMessage()]);
			return false;
		}//end try
	}//end upsertOverride()

	/**
	 * Report a failed upsert: the source row stays so the next run retries it.
	 *
	 * @param IOutput $output Output channel for progress.
	 * @param array{appId: string, message: string} $failure The override and why it failed.
	 *
	 * @return void
	 */
	private function reportUpsertFailure(IOutput $output, array $failure): void {
		$output->warning(
			'Migrate-app-overrides-to-hybrid: FAILED to migrate override \'' . $failure['appId'] . '\' (' . $failure['message'] . '); source row preserved.'
		);
		$this->logger->error(
			'Buildiq: MigrateAppOverridesToHybrid: upsert failed; preserving source row',
			['appId' => $failure['appId'], 'exception' => $failure['message']]
		);
	}//end reportUpsertFailure()

	/**
	 * The manifest delta of an override row, [] when it is not an array.
	 *
	 * @param array<string,mixed> $row The AppOverride row.
	 *
	 * @return array<string,mixed> The delta.
	 */
	private function deltaOf(array $row): array {
		$delta = ($row['manifestDelta'] ?? []);
		if (is_array($delta) === false) {
			return [];
		}

		return $delta;
	}//end deltaOf()

	/**
	 * The row's base ref as a JSON string, null when it has none.
	 *
	 * @param array<string,mixed> $row The AppOverride row.
	 *
	 * @return string|null The encoded base ref.
	 */
	private function encodedBaseRef(array $row): ?string {
		if (isset($row['baseRef']) === false || is_array($row['baseRef']) === false) {
			return null;
		}

		$encoded = json_encode($row['baseRef']);
		if (is_string($encoded) === false) {
			return null;
		}

		return $encoded;
	}//end encodedBaseRef()

	/**
	 * Delete the source AppOverride row once its copy is verified (clean break).
	 *
	 * @param array<string,mixed> $row   The AppOverride row.
	 * @param string              $appId The override's app id, for the log.
	 *
	 * @return void
	 */
	private function deleteSource(array $row, string $appId): void {
		$uuid = (string)($row['id'] ?? ($row['uuid'] ?? ($row['@self']['id'] ?? '')));
		if ($uuid === '') {
			return;
		}

		try {
			// System-context delete — Anonymous cannot satisfy the
			// app-override delete:[admin] guard during a repair run.
			$this->objectService->deleteObject(new ObjectDeletion(uuid: $uuid), _rbac: false, _multitenancy: false);
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: MigrateAppOverridesToHybrid: migrated but failed to delete source row',
				['appId' => $appId, 'exception' => $e->getMessage()]
			);
		}
	}//end deleteSource()

	/**
	 * Drop the now-empty legacy `app-override` schema (best-effort).
	 *
	 * @param int $schemaId The schema id resolved at the start of the run.
	 * @param IOutput $output Output channel for progress.
	 *
	 * @return void
	 */
	private function dropLegacySchema(int $schemaId, IOutput $output): void {
		try {
			$schema = $this->schemaMapper->find($schemaId, _multitenancy: false);
			$this->schemaMapper->delete($schema);
			$output->info('Migrate-app-overrides-to-hybrid: dropped the retired app-override schema.');
		} catch (Throwable $e) {
			$output->warning(
				'Migrate-app-overrides-to-hybrid: could not drop the app-override schema (' . $e->getMessage() . '); it is empty and harmless.'
			);
			$this->logger->warning(
				'Buildiq: MigrateAppOverridesToHybrid: schema drop failed',
				['exception' => $e->getMessage()]
			);
		}

	}//end dropLegacySchema()
}//end class
