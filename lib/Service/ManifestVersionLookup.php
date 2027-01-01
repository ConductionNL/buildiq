<?php

/**
 * Buildiq Manifest Version Lookup
 *
 * Finds the ApplicationVersion a manifest request names: by slug among the
 * application's own versions, by UUID, or the application's production version.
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

use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Looks up an application's versions for the manifest resolver.
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-14
 */
final class ManifestVersionLookup {
	/**
	 * Constructor.
	 *
	 * @param ObjectServiceInterface $objectService OR object reads.
	 * @param RegisterMapper $registerMapper Resolves the Buildiq register id.
	 * @param SchemaMapper $schemaMapper Resolves the version schema id.
	 * @param LoggerInterface $logger PSR logger for diagnostics.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ObjectServiceInterface $objectService,
		private readonly RegisterMapper $registerMapper,
		private readonly SchemaMapper $schemaMapper,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Look up an ApplicationVersion whose application relation matches the given
	 * Application AND whose slug matches versionSlug.
	 *
	 * Two-step lookup: uses the Application's UUID to filter versions by the
	 * `application` relation + the `slug` field.
	 *
	 * @param array<string, mixed> $application The normalised Application data.
	 * @param string $versionSlug The requested version slug.
	 *
	 * @return array<string, mixed>|null
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-70
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	public function findVersionBySlug(array $application, string $versionSlug): ?array {
		try {
			$applicationUuid = (string)($application['uuid'] ?? $application['id'] ?? '');
			if ($applicationUuid === '') {
				return null;
			}

			$registerId = $this->registerMapper->find(ApplicationVersionService::REGISTER_SLUG, _multitenancy: false)->getId();
			$schemaId = $this->schemaMapper->find(ApplicationVersionService::APPLICATION_VERSION_SCHEMA, _multitenancy: false)->getId();

			// Two-step: filter ApplicationVersions by parent application UUID + slug.
			// OR compound-filter note: OR's searchObjects supports direct property
			// equality. For the application relation we filter by UUID equality on
			// the `application` field. For installations where OR stores the relation
			// as a nested object, we fall back to PHP-side filtering after fetchAll.
			$results = $this->objectService->searchObjects(
				query: [
					'@self' => [
						'register' => $registerId,
						'schema' => $schemaId,
					],
					'slug' => $versionSlug,
					'application' => $applicationUuid,
				],
				_multitenancy: false
			);

			$found = $this->ownedVersions(entries: array_slice($results, 0, 1), applicationUuid: $applicationUuid);
			if ($found !== []) {
				return $found[0];
			}

			// Fallback: fetch this app's versions and match the slug in PHP, for when
			// OR's compound filter on a relation UUID is unstable here.
			return $this->findVersionBySlugFallback(applicationUuid: $applicationUuid, versionSlug: $versionSlug);
		} catch (Throwable $e) {
			$this->logger->error(
				'ManifestResolverService: findVersionBySlug failed: {message}',
				['message' => $e->getMessage()]
			);
			return null;
		}//end try
	}//end findVersionBySlug()

	/**
	 * PHP-side fallback for version-by-slug lookup when OR compound filters
	 * on a relation UUID are not reliable on this installation.
	 *
	 * Fetches all ApplicationVersions for the given application UUID and
	 * returns the first one whose `slug` matches.
	 *
	 * @param string $applicationUuid Parent Application UUID.
	 * @param string $versionSlug The requested version slug.
	 *
	 * @return array<string, mixed>|null
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function findVersionBySlugFallback(string $applicationUuid, string $versionSlug): ?array {
		try {
			$registerId = $this->registerMapper->find(ApplicationVersionService::REGISTER_SLUG, _multitenancy: false)->getId();
			$schemaId = $this->schemaMapper->find(ApplicationVersionService::APPLICATION_VERSION_SCHEMA, _multitenancy: false)->getId();

			$allVersions = $this->objectService->searchObjects(
				query: [
					'@self' => [
						'register' => $registerId,
						'schema' => $schemaId,
					],
					'application' => $applicationUuid,
				],
				_multitenancy: false
			);

			foreach ($this->ownedVersions(entries: $allVersions, applicationUuid: $applicationUuid) as $version) {
				if (($version['slug'] ?? '') === $versionSlug) {
					return $version;
				}
			}

			return null;
		} catch (Throwable $e) {
			$this->logger->error(
				'ManifestResolverService: findVersionBySlugFallback failed: {message}',
				['message' => $e->getMessage()]
			);
			return null;
		}//end try
	}//end findVersionBySlugFallback()

	/**
	 * The entries that belong to the Application, as arrays (IDOR guard on the application relation).
	 *
	 * @param array<int, mixed> $entries Version rows OpenRegister returned.
	 * @param string $applicationUuid Parent Application UUID.
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-70
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function ownedVersions(array $entries, string $applicationUuid): array {
		$owned = [];
		foreach ($entries as $entry) {
			$version = ObjectRecord::toArray(object: $entry);
			if ($this->versionBelongsToApplication(version: $version, applicationUuid: $applicationUuid) === true) {
				$owned[] = $version;
			}
		}

		return $owned;
	}//end ownedVersions()

	/**
	 * Fetch an ApplicationVersion by its UUID.
	 *
	 * @param string $uuid The ApplicationVersion UUID.
	 *
	 * @return array<string, mixed>|null
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	public function findVersionByUuid(string $uuid): ?array {
		try {
			$version = $this->objectService->find(
				id: $uuid,
				options: new ObjectFindOptions(
					register: 'buildiq',
					schema: ApplicationVersionService::APPLICATION_VERSION_SCHEMA
				),
				_multitenancy: false
			);

			if ($version === null) {
				return null;
			}

			return ObjectRecord::toArray(object: $version);
		} catch (Throwable $e) {
			$this->logger->debug(
				'ManifestResolverService: findVersionByUuid failed for uuid={uuid}: {message}',
				['uuid' => $uuid, 'message' => $e->getMessage()]
			);
			return null;
		}//end try
	}//end findVersionByUuid()

	/**
	 * Verify that an ApplicationVersion's `application` relation points back at
	 * the expected Application UUID (IDOR guard).
	 *
	 * @param array<string, mixed> $version The normalised ApplicationVersion data.
	 * @param string $applicationUuid The expected parent Application UUID.
	 *
	 * @return bool
	 */
	private function versionBelongsToApplication(array $version, string $applicationUuid): bool {
		$appRelation = ($version['application'] ?? null);

		if (is_string($appRelation) === true) {
			return $appRelation === $applicationUuid;
		}

		if (is_array($appRelation) === true) {
			$relUuid = (string)($appRelation['uuid'] ?? $appRelation['id'] ?? '');
			return $relUuid === $applicationUuid;
		}

		return false;
	}//end versionBelongsToApplication()

	/**
	 * Extract the productionVersion UUID from an Application record.
	 *
	 * Handles both string UUID and inline embedded object shapes.
	 *
	 * @param array<string, mixed> $application The normalised Application data.
	 *
	 * @return string The UUID, or empty string if not determinable.
	 */
	public function extractProductionVersionUuid(array $application): string {
		$productionVersion = ($application['productionVersion'] ?? null);

		if (is_string($productionVersion) === true) {
			return $productionVersion;
		}

		if (is_array($productionVersion) === true) {
			return (string)($productionVersion['uuid'] ?? $productionVersion['id'] ?? '');
		}

		return '';
	}//end extractProductionVersionUuid()
}//end class
