<?php

/**
 * Buildiq Version Register Teardown
 *
 * Removes a version's register and the schemas no other register still holds,
 * for the application deletion.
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
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Service\RegisterService;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The register and schema removal of an application deletion.
 *
 * @spec openspec/specs/application-rename-and-delete/spec.md
 */
class VersionRegisterTeardown {
	/**
	 * Constructor.
	 *
	 * @param RegisterMapper $registerMapper Finds a version's register.
	 * @param SchemaMapper $schemaMapper Finds and deletes schemas.
	 * @param RegisterService $registerService Deletes a register.
	 * @param SchemaReferenceResolver $schemaReferences Tells which schemas other registers still hold.
	 * @param LoggerInterface $logger PSR logger.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly RegisterMapper $registerMapper,
		private readonly SchemaMapper $schemaMapper,
		private readonly RegisterService $registerService,
		private readonly SchemaReferenceResolver $schemaReferences,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Find a per-version register, null when it is already gone.
	 *
	 * @param string $slug The register slug.
	 *
	 * @return Register|null
	 *
	 * @spec openspec/specs/application-rename-and-delete/spec.md
	 */
	public function findVersionRegister(string $slug): ?Register {
		try {
			return $this->registerMapper->find($slug, _multitenancy: false);
		} catch (Throwable $e) {
			// The register is already gone (or was never provisioned) — nothing
			// to tear down, and nothing to orphan.
			$this->logger->info(
				'Buildiq: deleteApplication register {slug} not found, skipping: {message}',
				['slug' => $slug, 'message' => $e->getMessage()]
			);
			return null;
		}
	}//end findVersionRegister()

	/**
	 * Delete a drained register.
	 *
	 * @param Register $register The register.
	 * @param string   $slug     The register slug (for log context).
	 *
	 * @return bool False (after logging) when the register refused to go.
	 *
	 * @spec openspec/specs/application-rename-and-delete/spec.md
	 */
	public function removeRegister(Register $register, string $slug): bool {
		try {
			$this->registerService->delete(register: $register);
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: deleteApplication failed to delete register {slug}: {message}',
				['slug' => $slug, 'message' => $e->getMessage()]
			);
			return false;
		}

		return true;
	}//end removeRegister()

	/**
	 * Delete the schema DEFINITIONS the just-removed register owned.
	 *
	 * Draining a register removes the rows stored under each of its schemas, and
	 * deleting the register removes the namespace — but the schemas the wizard
	 * cloned into that namespace (`{app}-{version}-{name}`) outlive both. They
	 * are invisible to every list scoped by register, yet a schema search still
	 * finds them, so "Also permanently delete all data" left a growing pile of
	 * unowned definitions behind on every delete.
	 *
	 * A schema is only removed when no OTHER register still lists it: OR models
	 * `register.schemas` as a reference list, so the same definition can legally
	 * be shared, and deleting a shared one would break the register that kept it.
	 * Comparison is by string, never by (int) cast — `register.schemas` may
	 * legally hold a non-numeric slug (see {@see Register::addSchema()}), and
	 * casting one to int collapses it to 0, making it look unclaimed.
	 *
	 * The delete itself still goes through {@see SchemaMapper::delete()}, which
	 * runs its own RBAC + organisation checks regardless of the widened find()
	 * below — a schema visible only because of that widened lookup simply fails
	 * to delete here and is reported as orphaned rather than removed.
	 *
	 * @param array<int,mixed>       $schemaIds Schema ids/slugs the deleted registers owned.
	 * @param ApplicationDeletionRun $run       The teardown in progress.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-rename-and-delete/spec.md
	 */
	public function deleteUnreferencedSchemas(array $schemaIds, ApplicationDeletionRun $run): void {
		if ($schemaIds === []) {
			return;
		}

		$referenced = $this->schemaReferencesOrOrphan(schemaIds: $schemaIds, run: $run);
		if ($referenced === null) {
			return;
		}

		foreach ($schemaIds as $schemaId) {
			if ($this->schemaReferences->isReferenced(schemaId: $schemaId, referenced: $referenced) === false) {
				$this->deleteSchema(schemaId: $schemaId, run: $run);
			}
		}
	}//end deleteUnreferencedSchemas()

	/**
	 * The schemas other registers still hold; null when the scan fails.
	 *
	 * A scan we cannot trust must not authorise a delete: the cleanup is
	 * skipped and the schemas are orphaned rather than risk removing one
	 * another register still holds.
	 *
	 * @param array<int,mixed>       $schemaIds Schema ids/slugs the deleted registers owned.
	 * @param ApplicationDeletionRun $run       The teardown in progress.
	 *
	 * @return array<int,string>|null The ids and slugs other registers hold, or null after orphaning every schema.
	 */
	private function schemaReferencesOrOrphan(array $schemaIds, ApplicationDeletionRun $run): ?array {
		try {
			return $this->schemaReferences->heldByOtherRegisters();
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: deleteApplication({slug}) could not scan registers for schema references: {message}',
				['slug' => $run->appSlug, 'message' => $e->getMessage()]
			);
			foreach ($schemaIds as $schemaId) {
				$run->orphaned[] = 'schema:' . (string)$schemaId;
			}

			return null;
		}
	}//end schemaReferencesOrOrphan()

	/**
	 * Delete one schema definition no other register holds.
	 *
	 * @param mixed                  $schemaId The schema id or slug.
	 * @param ApplicationDeletionRun $run      The teardown in progress.
	 *
	 * @return void
	 */
	private function deleteSchema(mixed $schemaId, ApplicationDeletionRun $run): void {
		try {
			$schema = $this->schemaMapper->find(id: $schemaId, _rbac: false, _multitenancy: false);
			$this->schemaMapper->delete(entity: $schema);
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: deleteApplication({slug}) failed to delete schema {schema}: {message}',
				['slug' => $run->appSlug, 'schema' => (string)$schemaId, 'message' => $e->getMessage()]
			);
			$run->orphaned[] = 'schema:' . (string)$schemaId;
		}
	}//end deleteSchema()
}//end class
