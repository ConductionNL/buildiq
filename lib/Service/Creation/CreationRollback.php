<?php

/**
 * Buildiq CreationRollback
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
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-12
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service\Creation;

use OCA\Buildiq\Exception\WizardCreationException;
use OCA\Buildiq\Service\AppStartSources;
use OCA\Buildiq\Service\RegisterStore;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Tears down what a failed wizard creation already made, in reverse order, and reports what could not be removed.
 *
 * @spec openspec/specs/application-creation-wizard/spec.md
 */
class CreationRollback {

	/**
	 * @param LoggerInterface             $logger    Logger.
	 * @param RegisterStore               $store     The object service and schema mapper.
	 * @param VersionRegisterProvisioner  $registers Deletes a per-version register.
	 * @param AppStartSources|null        $sources   Undoes a spreadsheet import; absent leaves the import alone.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly LoggerInterface $logger,
		private readonly RegisterStore $store,
		private readonly VersionRegisterProvisioner $registers,
		private readonly ?AppStartSources $sources = null,
	) {
	}//end __construct()

	/**
	 * Roll back all created state, then throw a wizard_rollback exception.
	 *
	 * Collapses the repeated "best-effort rollback → derive partial/complete
	 * status → throw WizardCreationException" boilerplate shared by every
	 * mid-flight creation failure in {@see createApplication()}.
	 *
	 * @param array<string,mixed> $state Creation state tracker
	 * @param string $failedAtStep The step identifier for the exception
	 * @param string|Throwable $cause The underlying failure, or a literal message string
	 *
	 * @return never
	 *
	 * @throws WizardCreationException Always — with the rollback status derived from orphaned resources
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-12
	 */
	public function rollbackAndThrow(array $state, string $failedAtStep, string|Throwable $cause): never {
		$orphaned = [];
		$this->rollback(state: $state, orphaned: $orphaned);
		$status = 'complete';
		if ($orphaned !== []) {
			$status = 'partial';
		}

		$message = $cause;
		$previous = null;
		if (is_string($cause) === false) {
			$message = $cause->getMessage();
			$previous = $cause;
		}

		throw new WizardCreationException(
			errorCode: 'wizard_rollback',
			failedAtStep: $failedAtStep,
			message: $message,
			rollbackStatus: $status,
			orphanedResources: $orphaned,
			previous: $previous
		);
	}//end rollbackAndThrow()

	/**
	 * Roll back everything created so far, in reverse creation order.
	 *
	 * Reverse order: registers (last created first), then ApplicationVersion
	 * rows, then the Application row.
	 *
	 * Each rollback step is wrapped in try/catch; failures are logged and
	 * appended to `$orphaned` (passed by reference) rather than aborting
	 * the remaining rollback.
	 *
	 * @param array<string,mixed> $state Creation state tracker
	 * @param array<int,string> $orphaned Accumulates resources that could not be cleaned (by ref)
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-12
	 */
	private function rollback(array $state, array &$orphaned): void {
		// 0. BuiltAppRoute objects first (last created, first torn down).
		$this->rollbackObjects(
			uuids: (array)($state['routeUuids'] ?? []),
			label: 'BuiltAppRoute',
			prefix: 'route:',
			orphaned: $orphaned
		);

		// 0b. Records an import wrote, then the schemas a spreadsheet made.
		$this->rollbackFile(state: $state, orphaned: $orphaned);

		// 1. Delete registers (reverse order of creation).
		$registerSlugs = array_reverse(array_values((array)($state['registerSlugs'] ?? [])));
		foreach ($registerSlugs as $registerSlug) {
			if ($this->registers->deleteRegister(registerSlug: (string)$registerSlug) === false) {
				$orphaned[] = (string)$registerSlug;
			}
		}

		// 2. Delete ApplicationVersion rows (reverse order of creation).
		$this->rollbackObjects(
			uuids: (array)($state['versionUuids'] ?? []),
			label: 'ApplicationVersion',
			prefix: 'version:',
			orphaned: $orphaned
		);

		// 3. Delete Application row.
		$this->rollbackObjects(
			uuids: [(string)($state['applicationUuid'] ?? '')],
			label: 'Application',
			prefix: 'application:',
			orphaned: $orphaned
		);
	}//end rollback()

	/**
	 * Undo a spreadsheet import and delete the schemas its header row made.
	 *
	 * A schema that was never created is skipped; one that cannot be deleted is orphaned.
	 *
	 * @param array<string,mixed> $state    Creation state tracker
	 * @param array<int,string>   $orphaned Accumulates resources that could not be cleaned (by ref)
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/data-import-wizard/spec.md#requirement-a-maker-creates-a-new-app-from-an-uploaded-spreadsheet-req-bqcv-001
	 */
	private function rollbackFile(array $state, array &$orphaned): void {
		$jobId = ($state['importJobId'] ?? null);
		$spreadsheets = $this->sources?->spreadsheets;
		if (is_string($jobId) === true && $jobId !== '' && $spreadsheets !== null
			&& $spreadsheets->undo(importJobId: $jobId) === false
		) {
			$orphaned[] = 'import:' . $jobId;
		}

		foreach (array_reverse((array)($state['fileSchemas'] ?? [])) as $slug) {
			try {
				$schema = $this->store->schemaMapper->find((string)$slug, _multitenancy: false);
			} catch (Throwable $e) {
				continue;
			}

			try {
				$this->store->schemaMapper->delete($schema);
			} catch (Throwable $e) {
				$this->logger->error('Buildiq: wizard rollback failed to delete schema ' . $slug . ': ' . $e->getMessage());
				$orphaned[] = 'schema:' . $slug;
			}
		}
	}//end rollbackFile()

	/**
	 * Best-effort delete a list of OR objects by UUID as part of rollback.
	 *
	 * Iterates in reverse creation order, skipping empty UUIDs. Each failure is
	 * logged and the UUID (prefixed) appended to $orphaned rather than aborting
	 * the remaining deletes.
	 *
	 * @param array<int|string,mixed> $uuids UUIDs to delete (creation order; reversed here)
	 * @param string $label Human label for log lines (e.g. "BuiltAppRoute")
	 * @param string $prefix Orphan-list prefix (e.g. "route:")
	 * @param array<int,string> $orphaned Accumulates un-deletable UUIDs (by ref)
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-12
	 */
	private function rollbackObjects(array $uuids, string $label, string $prefix, array &$orphaned): void {
		$ordered = array_reverse(array_values($uuids));
		foreach ($ordered as $candidate) {
			$uuid = (string)$candidate;
			if ($uuid === '') {
				continue;
			}

			try {
				$this->store->objectService->deleteObject(new ObjectDeletion(uuid: $uuid));
			} catch (Throwable $e) {
				$this->logger->error(
					'Buildiq: wizard rollback failed to delete ' . $label . ' ' . $uuid . ': ' . $e->getMessage(),
					['exception' => $e]
				);
				$orphaned[] = $prefix . $uuid;
			}
		}
	}//end rollbackObjects()
}//end class
