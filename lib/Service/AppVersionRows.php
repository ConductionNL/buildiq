<?php

/**
 * Buildiq App Version Rows
 *
 * The OpenRegister reads of the application versions controller: the
 * Application by slug, its version rows, one version by slug, the
 * Application entity and the register a version points at.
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

use OCA\Buildiq\Kernel\Contracts\ApplicationVersionServiceInterface;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Reads Applications and their versions for the versions controller.
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-14
 */
final class AppVersionRows {
	/**
	 * Constructor.
	 *
	 * @param ObjectServiceInterface $objectService OR object reads.
	 * @param RegisterSchemaIds $ids Resolves register and schema ids.
	 * @param LoggerInterface $logger PSR logger for diagnostics.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ObjectServiceInterface $objectService,
		private readonly RegisterSchemaIds $ids,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Resolve the Buildiq register + one of its schemas to the numeric IDs
	 * OR's `searchObjects` expects in `@self`.
	 *
	 * Both mapper find() calls THROW DoesNotExistException when absent — they do
	 * not return null, so uncaught they turn a #[NoAdminRequired] endpoint into a
	 * framework 500. Translated in ONE place so the four call sites cannot drift.
	 *
	 * @param string $schemaSlug Schema slug to resolve alongside the register.
	 *
	 * @return array{0:int,1:int}|null `[registerId, schemaId]`, null when absent.
	 */
	private function resolveRegisterAndSchema(string $schemaSlug): ?array {
		try {
			return [
				$this->ids->registerId(ApplicationVersionServiceInterface::REGISTER_SLUG),
				$this->ids->schemaId($schemaSlug),
			];
		} catch (Throwable $e) {
			$this->logger->warning(
				'Buildiq: could not resolve register/schema {schema}: {message}',
				['schema' => $schemaSlug, 'message' => $e->getMessage(), 'exception' => $e]
			);
			return null;
		}//end try
	}//end resolveRegisterAndSchema()

	/**
	 * Find a version row by slug, scoped to the parent Application (robust).
	 *
	 * Mirrors {@see index()}'s client-side filter (OR relation-equality filters
	 * are unreliable on some installs), so release resolves the version reliably.
	 *
	 * @param array<string,mixed> $application Normalised Application data
	 * @param string $versionSlug The version slug to find
	 *
	 * @return array<string,mixed>|null The version row, or null on miss
	 */
	public function findVersionRowBySlug(array $application, string $versionSlug): ?array {
		foreach (($this->versionRowsOf(application: $application) ?? []) as $version) {
			if ((string)($version['slug'] ?? '') === $versionSlug) {
				return $version;
			}
		}

		return null;
	}//end findVersionRowBySlug()

	/**
	 * Every ApplicationVersion row of an Application, normalised, in stored order.
	 *
	 * OR's searchObjects doesn't reliably filter by relation-string equality on
	 * the `application` field (the value is stored both inline AND in the
	 * `@self.relations` block, and the matcher matches neither shape
	 * consistently). Fetch every ApplicationVersion row and filter client-side
	 * by the parent Application UUID. Cheap — we expect ~3 rows per app.
	 *
	 * @param array<string,mixed> $application Normalised Application data
	 *
	 * @return array<int,array<string,mixed>>|null The rows, or null when the version schema cannot be resolved
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	public function versionRowsOf(array $application): ?array {
		$ids = $this->resolveRegisterAndSchema(schemaSlug: ApplicationVersionServiceInterface::APPLICATION_VERSION_SCHEMA);
		if ($ids === null) {
			return null;
		}

		$applicationUuid = (string)($application['id'] ?? $application['uuid'] ?? '');
		$rows = $this->objectService->searchObjects(query: ['@self' => ['register' => $ids[0], 'schema' => $ids[1]]]);
		if (is_array($rows) === false) {
			$rows = [];
		}

		$mine = [];
		foreach ($rows as $row) {
			$version = ObjectRecord::toArray(object: $row);
			if ((string)($version['application'] ?? '') === $applicationUuid) {
				$mine[] = $version;
			}
		}

		return $mine;
	}//end versionRowsOf()

	/**
	 * The first object of a schema in buildiq's register matching the filters.
	 *
	 * @param string $schemaSlug The schema to search.
	 * @param array<string,string> $filters Property filters, added after the `@self` scope.
	 *
	 * @return array<string,mixed>|null The normalised object, or null on a miss
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	public function findFirst(string $schemaSlug, array $filters): ?array {
		$ids = $this->resolveRegisterAndSchema(schemaSlug: $schemaSlug);
		if ($ids === null) {
			return null;
		}

		[$registerId, $schemaId] = $ids;

		$rows = $this->objectService->searchObjects(
			query: ['@self' => ['register' => $registerId, 'schema' => $schemaId]] + $filters
		);

		if (is_array($rows) === false || $rows === []) {
			return null;
		}

		return ObjectRecord::toArray(object: $rows[0]);
	}//end findFirst()

	/**
	 * Resolve the parent Application by slug, returning a normalised array.
	 *
	 * @param string $slug Parent Application slug
	 *
	 * @return array<string,mixed>|null Application record or null when missing
	 */
	public function loadApplication(string $slug): ?array {
		return $this->findFirst(schemaSlug: ApplicationVersionServiceInterface::APPLICATION_SCHEMA, filters: ['slug' => $slug]);
	}//end loadApplication()

	/**
	 * Resolve an ApplicationVersion by version slug, scoped to the parent Application.
	 *
	 * Returns null when either the Application or the version is missing,
	 * or when the version's `application` relation does not back-reference
	 * this Application (IDOR-safe).
	 *
	 * @param string $slug Parent Application slug
	 * @param string $versionSlug ApplicationVersion slug
	 *
	 * @return array<string,mixed>|null Version record or null on miss
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-24
	 */
	public function findVersionForApplication(string $slug, string $versionSlug): ?array {
		$application = $this->loadApplication(slug: $slug);
		if ($application === null) {
			return null;
		}

		$applicationUuid = (string)($application['id'] ?? $application['uuid'] ?? '');

		return $this->findFirst(
			schemaSlug: ApplicationVersionServiceInterface::APPLICATION_VERSION_SCHEMA,
			filters: ['slug' => $versionSlug, 'application' => $applicationUuid]
		);
	}//end findVersionForApplication()

	/**
	 * The Application entity with this slug, for the admin-bypass audit key.
	 *
	 * A lookup failure yields null: it must not abort the bypass audit.
	 *
	 * @param string $slug The Application slug
	 *
	 * @return ObjectEntity|null The entity, or null when absent or unreadable
	 */
	public function findApplicationEntity(string $slug): ?ObjectEntity {
		try {
			$registerId = $this->ids->registerId(ApplicationVersionServiceInterface::REGISTER_SLUG);
			$schemaId = $this->ids->schemaId(ApplicationVersionServiceInterface::APPLICATION_SCHEMA);
			$rows = $this->objectService->searchObjects(query: ['@self' => ['register' => $registerId, 'schema' => $schemaId], 'slug' => $slug]);
		} catch (Throwable $_e) {
			return null;
		}

		if (is_array($rows) === true && ($rows[0] ?? null) instanceof ObjectEntity) {
			return $rows[0];
		}

		return null;
	}//end findApplicationEntity()

	/**
	 * The register slug an ApplicationVersion object carries.
	 *
	 * @param string $versionUuid The ApplicationVersion UUID
	 *
	 * @return string|null The register slug, or null when the version is unreadable or has none
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	public function registerOfVersion(string $versionUuid): ?string {
		$options = new ObjectFindOptions(
			register: ApplicationVersionServiceInterface::REGISTER_SLUG,
			schema: ApplicationVersionServiceInterface::APPLICATION_VERSION_SCHEMA
		);
		try {
			// A missing version reads as an empty array, so it has no register either.
			$register = (string)(ObjectRecord::toArray(object: $this->objectService->find(id: $versionUuid, options: $options))['register'] ?? '');
		} catch (Throwable $e) {
			return null;
		}

		if ($register === '') {
			return null;
		}

		return $register;
	}//end registerOfVersion()
}//end class
