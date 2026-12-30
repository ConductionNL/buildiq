<?php

/**
 * Buildiq App Sync Records
 *
 * The OpenRegister reads and writes of the GitHub round-trip: the Application by
 * slug, the version a push serialises, the draft version a pull creates, and the
 * commit and linkage stamps written after a push or pull.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service\GitHub
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service\GitHub;

use OCA\Buildiq\Kernel\Contracts\GitHubAppSyncServiceInterface;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\Buildiq\Service\RegisterStore;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Loads and stamps the Application and ApplicationVersion objects of a GitHub sync.
 *
 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
 */
final class AppSyncRecords {
	/**
	 * The shared Buildiq register slug.
	 */
	private const REGISTER_SLUG = 'buildiq';

	/**
	 * The Application schema slug.
	 */
	private const APPLICATION_SCHEMA = 'built-app';

	/**
	 * The ApplicationVersion schema slug.
	 */
	private const VERSION_SCHEMA = 'applicationVersion';

	/**
	 * Constructor.
	 *
	 * @param RegisterStore   $store  OR object CRUD and the register and schema mappers that resolve the Buildiq ids.
	 * @param LoggerInterface $logger PSR logger (secret-free diagnostics only).
	 *
	 * @return void
	 */
	public function __construct(
		private readonly RegisterStore $store,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Load an Application object by slug (org-wide; RBAC gating is the caller's job).
	 *
	 * @param string $slug The Application slug.
	 *
	 * @return array<string,mixed>|null The Application object, or null when absent.
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	public function applicationBySlug(string $slug): ?array {
		try {
			$results = $this->searchSchema(schema: self::APPLICATION_SCHEMA, filters: ['slug' => $slug]);
		} catch (Throwable $e) {
			$this->logger->warning('Buildiq GitHub sync: application lookup failed: ' . $e->getMessage());
			return null;
		}

		foreach ((array)$results as $result) {
			$data = ObjectRecord::serialised(object: $result);
			if ((string)($data['slug'] ?? '') === $slug) {
				return $data;
			}
		}

		return null;
	}//end applicationBySlug()

	/**
	 * Save the draft version object and return its uuid.
	 *
	 * @param array<string,mixed> $payload   The version object.
	 * @param string|null         $commitSha The resolved commit, kept off the object when unknown.
	 *
	 * @return string The saved version's uuid.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 */
	public function saveDraftVersion(array $payload, ?string $commitSha): string
	{
		if ($commitSha !== null) {
			$payload['commitSha'] = $commitSha;
		}

		$created = $this->store->objectService->saveObject(
			object: $payload,
			options: new ObjectSaveOptions(target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::VERSION_SCHEMA))
		);

		return $this->uuidOf(object: ObjectRecord::serialised(object: $created));
	}//end saveDraftVersion()

	/**
	 * Resolve the version to push (by slug, else the production version, else first).
	 *
	 * @param array<string,mixed> $application The Application object.
	 * @param string|null $versionSlug Optional version slug.
	 *
	 * @return array<string,mixed>|null The version object, or null when none resolvable.
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 */
	public function resolveVersion(array $application, ?string $versionSlug): ?array {
		$versions = $this->versionsOfApplication(appUuid: $this->uuidOf(object: $application));
		if ($versions === []) {
			return null;
		}

		if ($versionSlug !== null && $versionSlug !== '') {
			return $this->firstVersionWhere(
				versions: $versions,
				match: static fn (array $version): bool => (string)($version['slug'] ?? '') === $versionSlug
			);
		}

		return $this->productionOrFirstVersion(application: $application, versions: $versions);
	}//end resolveVersion()

	/**
	 * The version the application's `productionVersion` points at, else the first version.
	 *
	 * @param array<string,mixed>            $application The Application object.
	 * @param array<int,array<string,mixed>> $versions    Its versions, not empty.
	 *
	 * @return array<string,mixed>
	 */
	private function productionOrFirstVersion(array $application, array $versions): array {
		$production = (string)($application['productionVersion'] ?? '');
		if ($production !== '') {
			$found = $this->firstVersionWhere(
				versions: $versions,
				match: fn (array $version): bool => $this->uuidOf(object: $version) === $production
			);
			if ($found !== null) {
				return $found;
			}
		}

		return $versions[0];
	}//end productionOrFirstVersion()

	/**
	 * The version rows of one Application, serialised.
	 *
	 * @param string $appUuid The parent Application UUID.
	 *
	 * @return array<int,array<string,mixed>> The versions, empty when none or when the lookup failed.
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function versionsOfApplication(string $appUuid): array {
		try {
			// OR's searchObjects does not reliably filter by relation-string
			// equality on `application` (stored inline AND in @self.relations),
			// so fetch every version row for the register+schema and filter
			// client-side by the parent Application UUID — the proven pattern
			// in ApplicationVersionsController::index. Cheap (~few rows/app).
			$results = $this->searchSchema(schema: self::VERSION_SCHEMA, filters: []);
		} catch (Throwable $e) {
			$this->logger->warning('Buildiq GitHub sync: version lookup failed: ' . $e->getMessage());
			return [];
		}//end try

		$versions = [];
		foreach ((array)$results as $result) {
			$normalisedRow = ObjectRecord::serialised(object: $result);
			if ((string)($normalisedRow['application'] ?? '') === $appUuid) {
				$versions[] = $normalisedRow;
			}
		}

		return $versions;
	}//end versionsOfApplication()

	/**
	 * Search one schema of the Buildiq register, org-wide for the register and schema lookup.
	 *
	 * @param string              $schema  The schema slug.
	 * @param array<string,mixed> $filters Equality filters on object fields.
	 *
	 * @return mixed The search results.
	 *
	 * @throws Throwable When the register or schema cannot be resolved or the search fails.
	 */
	private function searchSchema(string $schema, array $filters): mixed {
		$scope = [
			'register' => $this->store->registerMapper->find(self::REGISTER_SLUG, _multitenancy: false)->getId(),
			'schema' => $this->store->schemaMapper->find($schema, _multitenancy: false)->getId(),
		];

		return $this->store->objectService->searchObjects(query: ['@self' => $scope] + $filters);
	}//end searchSchema()

	/**
	 * The first version a predicate accepts.
	 *
	 * @param array<int,array<string,mixed>>      $versions The versions.
	 * @param callable(array<string,mixed>): bool $match    The predicate.
	 *
	 * @return array<string,mixed>|null The first match, or null when none.
	 */
	private function firstVersionWhere(array $versions, callable $match): ?array {
		foreach ($versions as $version) {
			if ($match($version) === true) {
				return $version;
			}
		}

		return null;
	}//end firstVersionWhere()

	/**
	 * Persist a `commitSha` (+ optional `sourceRef`) onto a version without
	 * touching its manifest (so the content auto-bump does not fire).
	 *
	 * @param array<string,mixed> $version The version object.
	 * @param string $commitSha The commit SHA to stamp.
	 * @param string|null $sourceRef Optional source ref to stamp.
	 *
	 * @return void
	 */
	private function stampVersionProvenance(array $version, string $commitSha, ?string $sourceRef): void {
		$version['commitSha'] = $commitSha;
		if ($sourceRef !== null) {
			$version['sourceRef'] = $sourceRef;
		}

		try {
			$this->store->objectService->saveObject(
				object: $version,
				options: new ObjectSaveOptions(target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::VERSION_SCHEMA))
			);
		} catch (Throwable $e) {
			$this->logger->warning('Buildiq GitHub sync: could not stamp commitSha: ' . $e->getMessage());
		}
	}//end stampVersionProvenance()

	/**
	 * Stamp a finished push: the commit on the version, and the sha with its
	 * linkage on the Application.
	 *
	 * @param array<string,mixed> $application The Application object.
	 * @param array{version:array<string,mixed>,repo:array{owner:string,name:string,branch:string},sha:string} $pushed The version, its
	 *        repo and the commit sha.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/github-app-sync/spec.md#scenario-status-reports-the-linked-repo-and-provenance
	 */
	public function stampPushed(array $application, array $pushed): void {
		$this->stampVersionProvenance(version: $pushed['version'], commitSha: $pushed['sha'], sourceRef: null);
		$this->stampSyncSha(
			application: $application,
			stamp: ['repo' => $pushed['repo'], 'field' => 'lastPushedSha', 'sha' => $pushed['sha']]
		);
	}//end stampPushed()

	/**
	 * Record on the Application the sha a push or pull left it at, with the
	 * linkage that sha belongs to (a push to a new repo has just changed it).
	 * Nothing is stored without a sha.
	 *
	 * @param array<string,mixed> $application The Application object.
	 * @param array{repo:array{owner:string,name:string,branch:string},field:string,sha:string|null} $stamp The repo,
	 *        `lastPushedSha` or `lastPulledSha`, and the commit sha.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/github-app-sync/spec.md#scenario-status-reports-the-linked-repo-and-provenance
	 */
	public function stampSyncSha(array $application, array $stamp): void {
		if ($stamp['sha'] === null || $stamp['sha'] === '') {
			return;
		}

		$application['githubRepo'] = ['owner' => $stamp['repo']['owner'], 'name' => $stamp['repo']['name']];
		$application['githubDefaultBranch'] = $stamp['repo']['branch'];
		$application[$stamp['field']] = $stamp['sha'];
		$this->saveApplication(application: $application);
	}//end stampSyncSha()

	/**
	 * Persist the Application object (linkage write).
	 *
	 * @param array<string,mixed> $application The Application object.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 */
	public function saveApplication(array $application): void {
		try {
			$this->store->objectService->saveObject(
				object: $application,
				options: new ObjectSaveOptions(target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::APPLICATION_SCHEMA))
			);
		} catch (Throwable $e) {
			$this->logger->warning('Buildiq GitHub sync: could not persist linkage: ' . $e->getMessage());
		}
	}//end saveApplication()

	/**
	 * Extract the UUID/id from an object array.
	 *
	 * @param array<string,mixed> $object The object array.
	 *
	 * @return string
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion helper with no collaborators.
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 */
	public function uuidOf(array $object): string {
		return ObjectRecord::idOf(record: $object);
	}//end uuidOf()

	/**
	 * The repo the application is linked to, or the not-linked outcome.
	 *
	 * @param array<string,mixed> $application The Application object.
	 *
	 * @return array{owner:string,name:string,branch:string}|array{outcome:string}
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 */
	public function linkedRepo(array $application): array {
		$linked = ($application['githubRepo'] ?? null);
		if (is_array($linked) === false
			|| (string)($linked['owner'] ?? '') === '' || (string)($linked['name'] ?? '') === ''
		) {
			return ['outcome' => GitHubAppSyncServiceInterface::OUTCOME_NOT_LINKED];
		}

		return [
			'owner' => (string)$linked['owner'],
			'name' => (string)$linked['name'],
			'branch' => $this->branchOf(application: $application),
		];
	}//end linkedRepo()

	/**
	 * The app's stored default branch, defaulting to `main`.
	 *
	 * @param array<string,mixed> $application The Application object.
	 *
	 * @return string
	 */
	private function branchOf(array $application): string {
		$branch = trim((string)($application['githubDefaultBranch'] ?? ''));
		if ($branch === '') {
			return 'main';
		}

		return $branch;
	}//end branchOf()
}//end class
