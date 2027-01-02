<?php

/**
 * Buildiq Application Deletion Service
 *
 * Tears down a virtual Application and everything it owns: its
 * ApplicationVersions, each version's per-version OpenRegister register, the
 * BuiltAppRoute slug-index entries, and finally the Application object itself.
 *
 * Best-effort: a per-resource failure is logged and collected into the returned
 * `orphaned` list rather than aborting the whole teardown (mirrors the wizard's
 * rollback semantics so a partial create can still be cleaned up).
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

use OCA\Buildiq\Kernel\Contracts\ApplicationDeletionServiceInterface;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Imperative teardown of an Application and its owned resources.
 */
class ApplicationDeletionService implements ApplicationDeletionServiceInterface {
	/**
	 * OR object surface (find + delete)
	 *
	 * @var ObjectServiceInterface
	 */
	private readonly ObjectServiceInterface $objectService;

	/**
	 * Drains a register's objects before the register is deleted.
	 *
	 * @var RegisterObjectPurger
	 */
	private readonly RegisterObjectPurger $purger;

	/**
	 * Constructor.
	 *
	 * @param RegisterStore $store OpenRegister's object service, register and schema mappers and audit trail.
	 * @param VersionRegisterTeardown $teardown Removes a version's register and the schemas nothing else holds.
	 * @param VersionSchemaLocator $schemaLocator Finds version schemas no register lists
	 * @param LoggerInterface $logger PSR logger
	 *
	 * @return void
	 */
	public function __construct(
		RegisterStore $store,
		private readonly VersionRegisterTeardown $teardown,
		private readonly VersionSchemaLocator $schemaLocator,
		private readonly LoggerInterface $logger,
	) {
		$this->objectService = $store->objectService;
		$this->purger = new RegisterObjectPurger(objectService: $store->objectService, logger: $logger);
	}//end __construct()

	/**
	 * Delete an Application plus its versions and routes, and keep the data.
	 *
	 * The underlying registers and the data inside them are PRESERVED: the app
	 * wrapper is removed but the user's data survives in OpenRegister. Use
	 * deleteApplicationAndData() to wipe the data too.
	 *
	 * @param string $appUuid The Application UUID.
	 * @param string $appSlug The Application slug (for log context).
	 *
	 * @return array<int,string> The resources this call TRIED to remove and
	 *                           could not, empty when everything attempted was
	 *                           removed. Preserved data was never attempted and
	 *                           is never listed here, so an empty array does not
	 *                           mean nothing survives the delete.
	 *
	 * @spec openspec/specs/application-detail-ui/spec.md
	 */
	#[\Override]
	public function deleteApplication(string $appUuid, string $appSlug): array {
		return $this->tearDown(appUuid: $appUuid, appSlug: $appSlug, deleteData: false);
	}//end deleteApplication()

	/**
	 * Delete an Application plus its versions and routes, its per-version
	 * registers, every object stored in them, and the schema definitions those
	 * registers owned.
	 *
	 * @param string $appUuid The Application UUID.
	 * @param string $appSlug The Application slug (for log context).
	 *
	 * @return array<int,string> The resources this call TRIED to remove and
	 *                           could not, empty when everything was removed.
	 *
	 * @spec openspec/specs/application-detail-ui/spec.md
	 */
	#[\Override]
	public function deleteApplicationAndData(string $appUuid, string $appSlug): array {
		return $this->tearDown(appUuid: $appUuid, appSlug: $appSlug, deleteData: true);
	}//end deleteApplicationAndData()

	/**
	 * Tear the Application down, wiping its registers and data only when asked.
	 *
	 * @param string $appUuid    The Application UUID.
	 * @param string $appSlug    The Application slug (for log context).
	 * @param bool   $deleteData Whether the per-version registers, objects and schemas go too.
	 *
	 * @return array<int,string> The resources that could not be removed.
	 */
	private function tearDown(string $appUuid, string $appSlug, bool $deleteData): array {
		$run = new ApplicationDeletionRun(appSlug: $appSlug, deleteData: $deleteData);

		// 1. Versions + (optionally) their per-version registers.
		$this->deleteVersions(appUuid: $appUuid, run: $run);

		// Schema cleanup runs once, after every register this app owned is
		// already gone: scanning per-version would repeat the same full-table
		// register scan, and would still see this app's own not-yet-deleted
		// registers as claiming their own schemas.
		if ($run->ownedSchemaIds !== []) {
			$this->teardown->deleteUnreferencedSchemas(schemaIds: array_values(array_unique($run->ownedSchemaIds)), run: $run);
		}

		// 2. BuiltAppRoute slug-index entries pointing at this app.
		$this->deleteRoutes(appUuid: $appUuid, run: $run);

		// 3. The Application object itself.
		$this->deleteObject(uuid: $appUuid, label: 'application', orphaned: $run->orphaned);

		$this->reportOrphans(run: $run);
		return $run->orphaned;
	}//end tearDown()

	/**
	 * Delete the Application's versions, and first their registers when the data goes too.
	 *
	 * @param string                 $appUuid The Application UUID.
	 * @param ApplicationDeletionRun $run     The teardown in progress.
	 *
	 * @return void
	 */
	private function deleteVersions(string $appUuid, ApplicationDeletionRun $run): void {
		$versions = $this->findChildren(
			schema: ApplicationVersionService::APPLICATION_VERSION_SCHEMA,
			field: 'application',
			value: $appUuid
		);
		if ($run->deleteData === true) {
			$this->deleteVersionRegisters(versions: $versions, run: $run);
		}

		$this->deleteVersionObjects(versions: $versions, run: $run);
	}//end deleteVersions()

	/**
	 * Delete the version objects themselves.
	 *
	 * @param array<int,array<string,mixed>> $versions The app's version rows.
	 * @param ApplicationDeletionRun         $run      The teardown in progress.
	 *
	 * @return void
	 */
	private function deleteVersionObjects(array $versions, ApplicationDeletionRun $run): void {
		foreach ($versions as $version) {
			$versionUuid = $this->childUuid(child: $version);
			if ($versionUuid !== '') {
				$this->deleteObject(uuid: $versionUuid, label: 'version', orphaned: $run->orphaned);
			}
		}
	}//end deleteVersionObjects()

	/**
	 * Delete the BuiltAppRoute slug-index entries pointing at the Application.
	 *
	 * @param string                 $appUuid The Application UUID.
	 * @param ApplicationDeletionRun $run     The teardown in progress.
	 *
	 * @return void
	 */
	private function deleteRoutes(string $appUuid, ApplicationDeletionRun $run): void {
		foreach ($this->findChildren(schema: 'built-app-route', field: 'applicationUuid', value: $appUuid) as $route) {
			$routeUuid = $this->childUuid(child: $route);
			if ($routeUuid !== '') {
				$this->deleteObject(uuid: $routeUuid, label: 'route', orphaned: $run->orphaned);
			}
		}
	}//end deleteRoutes()

	/**
	 * A child object's id, '' when it carries none.
	 *
	 * @param array<string,mixed> $child The child object.
	 *
	 * @return string
	 */
	private function childUuid(array $child): string {
		return (string)($child['id'] ?? ($child['@self']['id'] ?? ''));
	}//end childUuid()

	/**
	 * Log what the teardown could not remove.
	 *
	 * @param ApplicationDeletionRun $run The finished teardown.
	 *
	 * @return void
	 */
	private function reportOrphans(ApplicationDeletionRun $run): void {
		if ($run->orphaned !== []) {
			$this->logger->warning(
				'Buildiq: deleteApplication({slug}) left orphaned resources: {orphaned}',
				['slug' => $run->appSlug, 'orphaned' => implode(', ', $run->orphaned)]
			);
		}
	}//end reportOrphans()

	/**
	 * Delete every version's register, with its data.
	 *
	 * @param array<int,array<string,mixed>> $versions The app's version rows.
	 * @param ApplicationDeletionRun         $run      The teardown in progress; collects the
	 *                                                 schema ids/slugs the deleted registers owned.
	 *
	 * @return void
	 */
	private function deleteVersionRegisters(array $versions, ApplicationDeletionRun $run): void {
		// Looked up before the first register goes.
		$detached = $this->schemaLocator->findDetachedSchemaIds(appSlug: $run->appSlug, versions: $versions);
		foreach ($versions as $version) {
			$target = $this->versionRegister(version: $version, detached: $detached);
			if ($target !== null) {
				$this->deleteRegister(target: $target, run: $run);
			}
		}
	}//end deleteVersionRegisters()

	/**
	 * The register a version row names, with its detached schemas.
	 *
	 * @param array<string,mixed>           $version  One version row.
	 * @param array<string,array<int,mixed>> $detached Detached schema ids keyed by version slug.
	 *
	 * @return VersionRegister|null Null when the version names no register.
	 */
	private function versionRegister(array $version, array $detached): ?VersionRegister {
		$registerSlug = (string)($version['register'] ?? '');
		if ($registerSlug === '') {
			return null;
		}

		return new VersionRegister(slug: $registerSlug, extraSchemaIds: ($detached[(string)($version['slug'] ?? '')] ?? []));
	}//end versionRegister()

	/**
	 * Find child objects of the application by a filter field.
	 *
	 * @param string $schema The schema slug to query.
	 * @param string $field The filter field name.
	 * @param string $value The filter value (the app UUID).
	 *
	 * @return array<int,array<string,mixed>> Normalised child object arrays.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function findChildren(string $schema, string $field, string $value): array {
		try {
			$results = $this->objectService->findAll(
				config: [
					'filters' => [
						'register' => ApplicationVersionService::REGISTER_SLUG,
						'schema' => $schema,
						$field => $value,
					],
					'limit' => 1000,
				]
			);
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: deleteApplication failed to query {schema}: {message}',
				['schema' => $schema, 'message' => $e->getMessage()]
			);
			return [];
		}

		$out = [];
		foreach ($results as $item) {
			$normalised = ObjectRecord::arrayOrNull(object: $item);
			if ($normalised !== null) {
				$out[] = $normalised;
			}
		}

		return $out;
	}//end findChildren()

	/**
	 * Delete a per-version register by slug (best-effort).
	 *
	 * The schema ids/slugs a deleted register owned are collected on the run;
	 * the caller cleans these up once every register has been deleted.
	 *
	 * @param VersionRegister        $target The register and its detached schemas.
	 * @param ApplicationDeletionRun $run    The teardown in progress.
	 *
	 * @return void
	 */
	private function deleteRegister(VersionRegister $target, ApplicationDeletionRun $run): void {
		$register = $this->teardown->findVersionRegister(slug: $target->slug);
		if ($register === null) {
			return;
		}

		// Read the schema set BEFORE the register goes: it is the only record of
		// which schemas this app owned.
		$schemaIds = array_values(array_unique(array_merge(($register->getSchemas() ?? []), $target->extraSchemaIds)));

		// RegisterMapper::delete() refuses to remove a register that still has
		// objects attached. Drain it first: otherwise the register — and its
		// unique organisation+slug row — survives the teardown, and a later
		// re-create with the same slug fails with a duplicate-key rollback
		// (wizard_rollback at register-provision-*).
		$this->purger->purgeRegisterObjects(schemaIds: $schemaIds, registerSlug: $target->slug, orphaned: $run->orphaned);

		if ($this->teardown->removeRegister(register: $register, slug: $target->slug) === false) {
			$run->orphaned[] = 'register:' . $target->slug;
			return;
		}

		foreach ($schemaIds as $schemaId) {
			$run->ownedSchemaIds[] = $schemaId;
		}
	}//end deleteRegister()

	/**
	 * Delete an object by UUID (best-effort).
	 *
	 * @param string $uuid The object UUID.
	 * @param string $label A short label for the orphaned list.
	 * @param array<int,string> $orphaned Collector for failures.
	 *
	 * @return void
	 */
	private function deleteObject(string $uuid, string $label, array &$orphaned): void {
		try {
			$this->objectService->deleteObject(new ObjectDeletion(uuid: $uuid));
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: deleteApplication failed to delete {label} {uuid}: {message}',
				['label' => $label, 'uuid' => $uuid, 'message' => $e->getMessage()]
			);
			$orphaned[] = $label . ':' . $uuid;
		}
	}//end deleteObject()
}//end class
