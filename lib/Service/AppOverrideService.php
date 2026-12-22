<?php

/**
 * Buildiq AppOverrideService
 *
 * Store-and-serve for a fleet app's manifest customization. Since
 * unify-apps-with-app-type the customization is persisted in the UNIFIED app
 * model — a HYBRID `Application` (`appType: "hybrid"`, `slug` = the fleet
 * appId, `baseRef.id` = the fleet appId) plus a delta-only `ApplicationVersion`
 * (`manifest: {}`, `baseRef.kind: "fleet-app"`, `manifestDelta` = the keyed
 * structural delta) — NOT in the retired standalone `AppOverride` schema. The
 * service keeps its name and method shapes so the `/api/app-overrides/{appId}`
 * compatibility shim (AppOverrideController) and its tests are unchanged; only
 * the backing storage moved.
 *
 * It does NOT merge the delta — the merge runs client-side in the fleet app's
 * loader over its own bundled base, because Buildiq does not hold fleet apps'
 * bundled manifests. The same delta-only ApplicationVersion is what the unified
 * Apps list renders as a hybrid app, so the in-app builder and the fleet-app
 * shim read and write one shared record.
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
 * @spec openspec/specs/app-override-persistence/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Kernel\Contracts\AppOverrideServiceInterface;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\App\IAppManager;
use Psr\Log\LoggerInterface;
use RuntimeException;
use OCA\OpenRegister\Exception\NotAuthorizedException;
use Throwable;
use OCA\Buildiq\Support\SlugSearch;

/**
 * OR-backed store for fleet-app manifest overrides, on the unified app model.
 *
 * One hybrid Application per fleet `appId` (per-instance shared); the stored
 * delta is served back raw for a client-side merge; the write path validates
 * the delta shape and refuses an app-blanking delta (design D4).
 *
 * @spec openspec/specs/app-override-persistence/spec.md
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) SlugSearch is a call adapter over
 *   OpenRegister's slug search (one published method, two signatures), not a
 *   collaborator of its own; it took this class from 12 to 13.
 */
class AppOverrideService implements AppOverrideServiceInterface {

	/**
	 * The fixed version slug used for a hybrid app's single production version.
	 */
	private const HYBRID_VERSION_SLUG = 'production';

	/**
	 * Constructor.
	 *
	 * @param ObjectServiceInterface $objectService OpenRegister object service (hard dep via info.xml).
	 * @param LoggerInterface $logger PSR logger for diagnostics.
	 * @param IAppManager $appManager Resolves a fleet app's human-readable display name.
	 * @param AppOverrideDeltaValidator $deltaValidator Stateless delta shape + blank-detection validator.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ObjectServiceInterface $objectService,
		private readonly LoggerInterface $logger,
		private readonly IAppManager $appManager,
		private readonly AppOverrideDeltaValidator $deltaValidator = new AppOverrideDeltaValidator(),
	) {
	}//end __construct()

	/**
	 * Find the delta record for a fleet app, if any, from the unified model.
	 *
	 * Resolves the hybrid Application for the appId, then its production
	 * version, and returns a normalised record carrying the version's
	 * `manifestDelta` under the same `manifestDelta` key the shim expects.
	 *
	 * @param string $appId The kebab-case Nextcloud app id (natural key).
	 *
	 * @return array<string, mixed>|null The record with a `manifestDelta` key, or null when none exists.
	 *
	 * @spec openspec/specs/app-override-persistence/spec.md
	 */
	#[\Override]
	public function findByAppId(string $appId): ?array {
		$version = $this->findHybridProductionVersion(appId: $appId);
		if ($version === null) {
			return null;
		}

		$delta = ($version['manifestDelta'] ?? []);
		if (is_array($delta) === false) {
			$delta = [];
		}

		return [
			'appId' => $appId,
			'manifestDelta' => $delta,
		];

	}//end findByAppId()

	/**
	 * Resolve the layered manifest delta for a calling user (layered-versioned-app-deltas).
	 *
	 * Returns `base ⊕ admin-delta ⊕ user-delta` collapsed into a single keyed
	 * delta the client loader applies over the fleet app's bundled base (the
	 * "pre-merged chain" — the loader contract is unchanged). The caller's own
	 * user delta is layered ONLY when the parent Application's
	 * `allowUserOverrides` is true AND a `scope: user` row owned by the caller
	 * exists; otherwise the result is exactly today's admin delta. A user can
	 * never see another user's delta — the uid is the session caller's, never a
	 * request parameter (no-admin-idor).
	 *
	 * @param string $appId The kebab-case Nextcloud app id (natural key).
	 * @param string|null $uid The calling user's UID, or null for an anonymous caller (admin layer only).
	 *
	 * @return array<string, mixed>|null The record with a merged `manifestDelta` key, or null when no hybrid app exists.
	 *
	 * @spec openspec/specs/layered-app-deltas/spec.md
	 */
	#[\Override]
	public function resolveLayeredDelta(string $appId, ?string $uid): ?array {
		$application = $this->findHybridApplication(appId: $appId);
		if ($application === null) {
			return null;
		}

		$adminDelta = $this->deltaOf(version: $this->findHybridProductionVersion(appId: $appId, application: $application));
		$resolved   = $adminDelta;

		// Layer the caller's own user delta on top, gated by the per-app flag.
		$userDelta = $this->callerDeltaOf(application: $application, uid: $uid);
		if ($userDelta !== []) {
			$resolved = $this->deepMergeDelta(base: $adminDelta, overlay: $userDelta);
		}

		return [
			'appId' => $appId,
			'manifestDelta' => $resolved,
		];

	}//end resolveLayeredDelta()

	/**
	 * The `manifestDelta` of a delta version.
	 *
	 * @param array<string,mixed>|null $version The version, or null when there is none.
	 *
	 * @return array<string,mixed> The delta, empty when the version is missing or carries no array.
	 */
	private function deltaOf(?array $version): array {
		$delta = ($version['manifestDelta'] ?? []);
		if (is_array($delta) === false) {
			return [];
		}

		return $delta;
	}//end deltaOf()

	/**
	 * The caller's own user delta for an app that allows user overrides.
	 *
	 * @param array<string,mixed> $application The parent Application.
	 * @param string|null         $uid         The calling user's UID, or null for an anonymous caller.
	 *
	 * @return array<string,mixed> The user delta, empty when there is none to layer.
	 */
	private function callerDeltaOf(array $application, ?string $uid): array {
		if ($uid === null || $uid === '' || $this->appAllowsUserOverrides(application: $application) === false) {
			return [];
		}

		return $this->deltaOf(version: $this->findUserDeltaForApp(application: $application, uid: $uid));
	}//end callerDeltaOf()

	/**
	 * Read the caller's own user-scoped delta record for a fleet app, for editing.
	 *
	 * Always owner-scoped to the passed UID — a caller can only ever read their
	 * own user delta (the UID is the session caller's, not a request param).
	 *
	 * @param string $appId The kebab-case Nextcloud app id (natural key).
	 * @param string $uid The calling user's UID.
	 *
	 * @return array<string, mixed> A summary: `allowed` (app permits user overrides),
	 *                              `exists` (the caller has a user delta), `manifestDelta`,
	 *                              `versionUuid` (the OR row uuid for version history / rollback).
	 *
	 * @spec openspec/specs/layered-app-deltas/spec.md
	 */
	#[\Override]
	public function getUserDelta(string $appId, string $uid): array {
		$application = $this->findHybridApplication(appId: $appId);
		if ($application === null) {
			return ['allowed' => false, 'exists' => false, 'manifestDelta' => [], 'versionUuid' => null];
		}

		$allowed = $this->appAllowsUserOverrides(application: $application);
		$version = null;
		if ($uid !== '') {
			$version = $this->findUserDeltaForApp(application: $application, uid: $uid);
		}

		if ($version === null) {
			return ['allowed' => $allowed, 'exists' => false, 'manifestDelta' => [], 'versionUuid' => null];
		}

		$delta = ($version['manifestDelta'] ?? []);
		if (is_array($delta) === false) {
			$delta = [];
		}

		return [
			'allowed' => $allowed,
			'exists' => true,
			'manifestDelta' => $delta,
			'versionUuid' => $this->extractUuid(object: $version),
		];

	}//end getUserDelta()

	/**
	 * Create or update the caller's own user-scoped delta for a fleet app.
	 *
	 * Gated on the parent Application's `allowUserOverrides`. Writes a
	 * `scope: user`, `owner: <uid>` ApplicationVersion whose `baseRef` points at
	 * the admin delta version (`kind: application-version`) so resolution walks
	 * user → admin → base. The per-version promotion fields (semver/status/
	 * promotesTo) are inert on a user row. The write deliberately runs in system
	 * context (`_rbac: false`): a non-admin user cannot satisfy the
	 * ApplicationVersion schema's `create: [admin]` ACL, so authorization for
	 * the user layer is enforced HERE (the flag + the session-derived owner),
	 * not by OR's admin-only schema ACL — a caller can only ever write a row
	 * they own (the uid is the session caller's, never a request param).
	 *
	 * @param string $appId The kebab-case Nextcloud app id (natural key).
	 * @param array<string, mixed> $delta The keyed manifest delta (already shape-validated by the caller).
	 * @param string $uid The calling user's UID (the owner).
	 *
	 * @return array<string, mixed> A summary: `appId`, `owner`, `updatedAt`, `versionUuid`.
	 *
	 * @throws \RuntimeException When the app does not exist or does not allow user overrides.
	 *
	 * @spec openspec/specs/layered-app-deltas/spec.md
	 * @spec openspec/changes/openbuild-inline-edit-persistence/specs/app-override-persistence/spec.md#requirement-write-endpoint-upserts-the-delta-and-records-who-saved
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	#[\Override]
	public function upsertUserDelta(string $appId, array $delta, string $uid): array {
		if ($uid === '') {
			throw new RuntimeException('A user delta requires an authenticated owner.');
		}

		$application = $this->findHybridApplication(appId: $appId);
		if ($application === null) {
			throw new RuntimeException('No hybrid app exists for ' . $appId . '.');
		}

		if ($this->appAllowsUserOverrides(application: $application) === false) {
			throw new RuntimeException('This app does not allow per-user overrides.');
		}

		$now = date(DATE_ATOM);
		$appUuid = $this->extractUuid(object: $application);
		$adminVersion = $this->findHybridProductionVersion(appId: $appId, application: $application);
		$adminUuid = '';
		if ($adminVersion !== null) {
			$adminUuid = $this->extractUuid(object: $adminVersion);
		}

		$existing = $this->findUserDeltaForApp(application: $application, uid: $uid);

		$userBaseRef = ['kind' => 'application-version', 'id' => $adminUuid];

		// NOT converted to a guard/extraction: AppOverrideService already sits
		// at its ExcessiveClassLength and TooManyMethods thresholds, and both
		// arms write, so neither an initialise-then-override nor a helper is
		// available without tipping those rules. Clearing this else needs the
		// class split into a collaborator — a separate change
		// (ConductionNL/.github#155).
		if ($existing !== null) {
			$versionUuid = $this->extractUuid(object: $existing);
			$existing['manifestDelta'] = $delta;
			$existing['manifest'] = (object)($existing['manifest'] ?? []);
			$existing['scope'] = 'user';
			$existing['owner'] = $uid;
			$existing['baseRef'] = $userBaseRef;
			unset($existing['@self']);

			$saved = $this->objectService->saveObject(
				object: $existing,
				options: new ObjectSaveOptions(
					target: new ObjectFindTarget(
							register: self::REGISTER_SLUG,
							schema: self::APPLICATION_VERSION_SCHEMA
						),
					uuid: $versionUuid
				),
				_rbac: false,
				_multitenancy: false
			);
		} else {
			$saved = $this->objectService->saveObject(
				object: [
					'name' => 'Mijn weergave',
					'slug' => $this->userVersionSlug(uid: $uid),
					'scope' => 'user',
					'owner' => $uid,
					'manifest' => (object)[],
					'manifestDelta' => $delta,
					'baseRef' => $userBaseRef,
					// Per-version register — NOT this app's register slug. See
					// ApplicationVersionService::VERSION_REGISTER_PREFIX.
					'register' => ApplicationVersionService::VERSION_REGISTER_PREFIX . $appId,
					'semver' => '0.1.0',
					'status' => 'draft',
					'application' => $appUuid,
				],
				options: new ObjectSaveOptions(target: new ObjectFindTarget(
						register: self::REGISTER_SLUG,
						schema: self::APPLICATION_VERSION_SCHEMA
					)),
				_rbac: false,
				_multitenancy: false
			);
		}//end if

		$savedData = ObjectRecord::toArray(object: $saved);

		return [
			'appId' => $appId,
			'owner' => $uid,
			'updatedAt' => $now,
			'versionUuid' => $this->extractUuid(object: $savedData),
		];

	}//end upsertUserDelta()

	/**
	 * Delete the caller's own user-scoped delta for a fleet app (idempotent).
	 *
	 * Owner-scoped to the passed UID — a caller can only ever delete their own
	 * user delta. A missing record is a no-op.
	 *
	 * @param string $appId The kebab-case Nextcloud app id (natural key).
	 * @param string $uid The calling user's UID (the owner).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/layered-app-deltas/spec.md
	 */
	#[\Override]
	public function deleteUserDelta(string $appId, string $uid): void {
		if ($uid === '') {
			return;
		}

		$application = $this->findHybridApplication(appId: $appId);
		if ($application === null) {
			return;
		}

		$version = $this->findUserDeltaForApp(application: $application, uid: $uid);
		if ($version === null) {
			return;
		}

		$versionUuid = $this->extractUuid(object: $version);
		if ($versionUuid !== '') {
			$this->deleteObjectSafely(uuid: $versionUuid, context: 'user delta for ' . $appId . ' / ' . $uid);
		}

	}//end deleteUserDelta()

	/**
	 * List ALL users' user-scoped deltas for a hybrid app (maintainer view).
	 *
	 * Unlike {@see getUserDelta()} this is NOT owner-scoped — it returns every
	 * `scope: user` ApplicationVersion for the app, so a maintainer can see who
	 * has a personal override. The caller's authorization (owner/editor of the
	 * parent Application, or an NC admin) is enforced by the controller; the
	 * service just aggregates. Each entry is a small summary, NOT the delta body
	 * (a maintainer manages presence, not other users' private customizations).
	 *
	 * @param string $appId The kebab-case Nextcloud app id (natural key).
	 *
	 * @return array<int, array<string, mixed>> List of `{ owner, versionUuid, semver, status, updatedAt }`.
	 *
	 * @spec openspec/specs/application-delta-layers-ui/spec.md
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	#[\Override]
	public function listUserDeltas(string $appId): array {
		$application = $this->findHybridApplication(appId: $appId);
		if ($application === null) {
			return [];
		}

		$appUuid = $this->extractUuid(object: $application);
		if ($appUuid === '') {
			return [];
		}

		try {
			$results = (new SlugSearch(register: self::REGISTER_SLUG, schema: self::APPLICATION_VERSION_SCHEMA))->run(
				objectService: $this->objectService,
				filters: ['scope' => 'user']
			);
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: user delta list failed for ' . $appId . ': ' . $e->getMessage(),
				['exception' => $e]
			);
			return [];
		}

		if (is_array($results) === false) {
			return [];
		}

		$deltas = [];
		foreach ($results as $result) {
			$row = ObjectRecord::toArray(object: $result);
			if ((string)($row['application'] ?? '') !== $appUuid) {
				continue;
			}

			$owner = (string)($row['owner'] ?? '');
			if ($owner === '') {
				continue;
			}

			$self = ($row['@self'] ?? []);
			$updatedAt = null;
			if (is_array($self) === true) {
				$updatedAt = ($self['updated'] ?? null);
			}

			$deltas[] = [
				'owner' => $owner,
				'versionUuid' => $this->extractUuid(object: $row),
				'semver' => ($row['semver'] ?? null),
				'status' => ($row['status'] ?? null),
				'updatedAt' => $updatedAt,
			];
		}//end foreach

		return $deltas;
	}//end listUserDeltas()

	/**
	 * Create or update the hybrid app + delta-only version for a fleet app.
	 *
	 * Find-then-create-or-update keyed by `appId`: when a hybrid Application
	 * already exists its production version's `manifestDelta` is updated in
	 * place; otherwise a new hybrid Application + delta-only version are created
	 * and linked via `productionVersion`.
	 *
	 * @param array{appId: string, delta: array<string, mixed>, baseRef?: string|null} $override The override to write: the kebab-case
	 * Nextcloud app id (natural key), the keyed manifest delta (already shape-validated by the caller) and an
	 * optional JSON-encoded provenance note of the diffed-against base.
	 * @param string $updatedBy The UID of the saving user (provenance).
	 * @param bool $systemContext When true, write with OR RBAC + multitenancy bypassed — used by the
	 *                            migration repair step which runs as the Anonymous system user and so
	 *                            cannot satisfy the Application schema's create:[admin] guard. The HTTP
	 *                            shim leaves this false so the session user's RBAC applies.
	 *
	 * @return array<string, mixed> A normalised summary: appId, updatedBy, updatedAt, applicationUuid.
	 *
	 * @spec openspec/specs/app-override-persistence/spec.md
	 * @spec openspec/changes/openbuild-inline-edit-persistence/specs/app-override-persistence/spec.md#requirement-write-endpoint-upserts-the-delta-and-records-who-saved
	 */
	#[\Override]
	public function upsert(array $override, string $updatedBy, bool $systemContext = false): array {
		$appId = $override['appId'];
		$delta = $override['delta'];
		$baseRef = $override['baseRef'] ?? null;
		$now = date(DATE_ATOM);
		$application = $this->findHybridApplication(appId: $appId);

		// Both paths write, so exactly one must run — an early return replaces
		// the else branch without extracting a helper (AppOverrideService is
		// already at its ExcessiveClassLength / TooManyMethods thresholds).
		if ($application === null) {
			$applicationUuid = $this->createHybridApp(
				appId: $appId,
				delta: $delta,
				baseRef: $baseRef,
				systemContext: $systemContext
			);

			return [
				'appId' => $appId,
				'updatedBy' => $updatedBy,
				'updatedAt' => $now,
				'applicationUuid' => $applicationUuid,
			];
		}

		$applicationUuid = $this->updateHybridVersionDelta(
			application: $application,
			delta: $delta,
			baseRef: $baseRef,
			systemContext: $systemContext
		);

		return [
			'appId' => $appId,
			'updatedBy' => $updatedBy,
			'updatedAt' => $now,
			'applicationUuid' => $applicationUuid,
		];

	}//end upsert()

	/**
	 * Remove the hybrid override for a fleet app (idempotent).
	 *
	 * Deletes the hybrid Application and its production version so the fleet app
	 * reverts to its bundled manifest on the next manifest load. A missing
	 * record is a no-op (no error).
	 *
	 * @param string $appId The kebab-case Nextcloud app id (natural key).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-override-persistence/spec.md
	 */
	#[\Override]
	public function delete(string $appId): void {
		$application = $this->findHybridApplication(appId: $appId);
		if ($application === null) {
			return;
		}

		$appUuid = $this->extractUuid(object: $application);

		// Delete the production version first (if resolvable), then the app.
		$version = $this->findHybridProductionVersion(appId: $appId, application: $application);
		if ($version !== null) {
			$versionUuid = $this->extractUuid(object: $version);
			if ($versionUuid !== '') {
				$this->deleteObjectSafely(uuid: $versionUuid, context: 'hybrid version for ' . $appId);
			}
		}

		if ($appUuid !== '') {
			$this->deleteObjectSafely(uuid: $appUuid, context: 'hybrid application for ' . $appId);
		}

	}//end delete()

	/**
	 * Validate that a body is a well-formed keyed manifest delta.
	 *
	 * @param array<array-key, mixed> $delta The candidate delta body (may arrive list-shaped from a bad PUT).
	 *
	 * @return array<int, string> A list of violations; empty when the delta is valid.
	 *
	 * @spec openspec/specs/app-override-persistence/spec.md
	 */
	#[\Override]
	public function validateDeltaShape(array $delta): array {
		return $this->deltaValidator->validateDeltaShape(delta: $delta);
	}//end validateDeltaShape()

	/**
	 * Detect a delta that resolves (over an empty base) to no renderable
	 * pages/menu (an "app-blanking" delta).
	 *
	 * @param array<string, mixed> $delta The candidate delta body.
	 *
	 * @return bool True when the delta resolves (over an empty base) to no pages/menu.
	 *
	 * @spec openspec/specs/app-override-persistence/spec.md
	 */
	#[\Override]
	public function wouldBlankApp(array $delta): bool {
		return $this->deltaValidator->wouldBlankApp(delta: $delta);
	}//end wouldBlankApp()

	/**
	 * Find the hybrid Application for a fleet appId, if any.
	 *
	 * The migration and the wizard both set a hybrid app's `slug` to the fleet
	 * appId, so the natural key lookup filters on `slug` + `appType: hybrid`.
	 *
	 * @param string $appId The kebab-case Nextcloud app id (natural key).
	 *
	 * @return array<string, mixed>|null The normalised Application, or null when none exists.
	 *
	 * @spec openspec/specs/app-override-persistence/spec.md
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	#[\Override]
	public function findHybridApplication(string $appId): ?array {
		try {
			$results = (new SlugSearch(register: self::REGISTER_SLUG, schema: self::APPLICATION_SCHEMA))->run(
				objectService: $this->objectService,
				filters: [
					'slug' => $appId,
					'appType' => 'hybrid',
				]
			);
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: hybrid Application lookup failed for appId ' . $appId . ': ' . $e->getMessage(),
				['exception' => $e]
			);
			return null;
		}

		if (is_array($results) === false || count($results) === 0) {
			return null;
		}

		return ObjectRecord::toArray(object: $results[0]);
	}//end findHybridApplication()

	/**
	 * Resolve the production ApplicationVersion of the hybrid app for an appId.
	 *
	 * @param string $appId The fleet app id (natural key).
	 * @param array<string, mixed>|null $application Optional already-resolved Application (avoids a re-lookup).
	 *
	 * @return array<string, mixed>|null The normalised production version, or null when unresolvable.
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function findHybridProductionVersion(string $appId, ?array $application = null): ?array {
		if ($application === null) {
			$application = $this->findHybridApplication(appId: $appId);
		}

		if ($application === null) {
			return null;
		}

		$versionUuid = (string)($application['productionVersion'] ?? '');
		if ($versionUuid === '') {
			return null;
		}

		try {
			$entity = $this->objectService->find(
				id: $versionUuid,
				options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::APPLICATION_VERSION_SCHEMA)
			);
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: hybrid production version lookup failed for appId ' . $appId . ': ' . $e->getMessage(),
				['exception' => $e]
			);
			return null;
		}

		if ($entity === null) {
			return null;
		}

		return ObjectRecord::toArray(object: $entity);
	}//end findHybridProductionVersion()

	/**
	 * Create a fresh hybrid Application + delta-only production version.
	 *
	 * @param string $appId The fleet app id (natural key).
	 * @param array<string, mixed> $delta The keyed manifest delta.
	 * @param string|null $baseRef Optional JSON-encoded provenance note.
	 * @param bool $systemContext Bypass OR RBAC + multitenancy (migration/system writes).
	 *
	 * @return string The created Application's uuid (empty string when unresolved).
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function createHybridApp(string $appId, array $delta, ?string $baseRef, bool $systemContext = false): string {
		$baseRefObject = $this->buildBaseRef(appId: $appId, baseRef: $baseRef);
		$rbac = ($systemContext === false);

		$application = $this->objectService->saveObject(
			object: [
				'slug' => $appId,
				'name' => $this->resolveAppName(appId: $appId),
				'appType' => 'hybrid',
				'baseRef' => $baseRefObject,
			],
			options: new ObjectSaveOptions(target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::APPLICATION_SCHEMA)),
			_rbac: $rbac,
			_multitenancy: $rbac
		);

		$applicationData = ObjectRecord::toArray(object: $application);
		$applicationUuid = $this->extractUuid(object: $applicationData);

		$version = $this->objectService->saveObject(
			object: [
				'name' => 'Production',
				'slug' => self::HYBRID_VERSION_SLUG,
				'manifest' => (object)[],
				'manifestDelta' => $delta,
				'baseRef' => $baseRefObject,
				// Per-version register — see VERSION_REGISTER_PREFIX.
				'register' => ApplicationVersionService::VERSION_REGISTER_PREFIX . $appId,
				'semver' => '0.1.0',
				'status' => 'published',
				'application' => $applicationUuid,
			],
			options: new ObjectSaveOptions(target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::APPLICATION_VERSION_SCHEMA)),
			_rbac: $rbac,
			_multitenancy: $rbac
		);

		$versionData = ObjectRecord::toArray(object: $version);
		$versionUuid = $this->extractUuid(object: $versionData);

		// Point the Application's productionVersion at the new version. Use an
		// explicit assignment (NOT the `+` array-union, which keeps the existing
		// null productionVersion key and silently drops the link) and strip the
		// OR envelope so saveObject treats it as the object payload.
		if ($applicationUuid !== '' && $versionUuid !== '') {
			unset($applicationData['@self']);
			$applicationData['productionVersion'] = $versionUuid;
			$this->objectService->saveObject(
				object: $applicationData,
				options: new ObjectSaveOptions(
					target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::APPLICATION_SCHEMA),
					uuid: $applicationUuid
				),
				_rbac: $rbac,
				_multitenancy: $rbac
			);
		}

		return $applicationUuid;
	}//end createHybridApp()

	/**
	 * Update the production version's delta of an existing hybrid app in place.
	 *
	 * @param array<string, mixed> $application The resolved hybrid Application.
	 * @param array<string, mixed> $delta The new keyed manifest delta.
	 * @param string|null $baseRef Optional JSON-encoded provenance note.
	 * @param bool $systemContext Bypass OR RBAC + multitenancy (migration/system writes).
	 *
	 * @return string The hybrid Application's uuid (empty string when unresolved).
	 */
	private function updateHybridVersionDelta(array $application, array $delta, ?string $baseRef, bool $systemContext = false): string {
		$appId = (string)($application['slug'] ?? '');
		$version = $this->findHybridProductionVersion(appId: $appId, application: $application);

		// No version yet (a half-created app) — create the version branch.
		if ($version === null) {
			return $this->createHybridApp(
				appId: $appId,
				delta: $delta,
				baseRef: $baseRef,
				systemContext: $systemContext
			);
		}

		$versionUuid = $this->extractUuid(object: $version);
		if ($versionUuid !== '') {
			$rbac = ($systemContext === false);

			$version['manifestDelta'] = $delta;
			$version['manifest'] = (object)($version['manifest'] ?? []);
			$version['baseRef'] = $this->buildBaseRef(appId: $appId, baseRef: $baseRef);

			// Strip the OR envelope so saveObject treats it as the object payload.
			unset($version['@self']);

			$this->objectService->saveObject(
				object: $version,
				options: new ObjectSaveOptions(
					target: new ObjectFindTarget(
							register: self::REGISTER_SLUG,
							schema: self::APPLICATION_VERSION_SCHEMA
						),
					uuid: $versionUuid
				),
				_rbac: $rbac,
				_multitenancy: $rbac
			);
		}

		return $this->extractUuid(object: $application);
	}//end updateHybridVersionDelta()

	/**
	 * Build the `baseRef` object for a hybrid app/version.
	 *
	 * Prefers a caller-supplied JSON-encoded provenance note; falls back to the
	 * canonical `{ kind: fleet-app, id: appId }` link.
	 *
	 * @param string $appId The fleet app id.
	 * @param string|null $baseRef Optional JSON-encoded provenance note.
	 *
	 * @return array<string, mixed> The baseRef object.
	 */
	private function buildBaseRef(string $appId, ?string $baseRef): array {
		$decoded = json_decode((string)$baseRef, true);
		if (is_array($decoded) === true && is_string($decoded['id'] ?? null) === true && trim($decoded['id']) !== '') {
			$decoded['kind'] = ($decoded['kind'] ?? 'fleet-app');
			return $decoded;
		}

		return ['kind' => 'fleet-app', 'id' => $appId];
	}//end buildBaseRef()

	/**
	 * Resolve a fleet app's human-readable display name, with a safe fallback.
	 *
	 * @param string $appId The fleet app id.
	 *
	 * @return string The display name, or a humanised fallback when unknown.
	 */
	private function resolveAppName(string $appId): string {
		try {
			$name = $this->appManager->getAppInfo($appId)['name'] ?? null;
			if (is_string($name) === true && $name !== '') {
				return $name;
			}
		} catch (Throwable) {
			// Fall through to the humanised fallback.
		}

		return ucfirst(str_replace('-', ' ', $appId));
	}//end resolveAppName()

	/**
	 * Delete an OR object by uuid, swallowing + logging failures (idempotent).
	 *
	 * @param string $uuid The object uuid.
	 * @param string $context A short human context for diagnostics.
	 *
	 * @return void
	 */
	private function deleteObjectSafely(string $uuid, string $context): void {
		try {
			$this->objectService->deleteObject(new ObjectDeletion(uuid: $uuid));
		} catch (NotAuthorizedException $e) {
			// OpenRegister refused the delete for this caller's role: nothing was removed, so the caller must hear it.
			throw $e;
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: failed to delete ' . $context . ': ' . $e->getMessage(),
				['exception' => $e]
			);
		}

	}//end deleteObjectSafely()

	/**
	 * Find the caller's own `scope: user` ApplicationVersion for a hybrid app.
	 *
	 * Searches user-scoped versions owned by the UID, then filters to the rows
	 * belonging to this Application (the `application` relation is matched in PHP
	 * because it is a relation, not a plain searchable property). Returns the
	 * first match, or null when the caller has no user delta on this app.
	 *
	 * @param array<string, mixed> $application The resolved hybrid Application.
	 * @param string $uid The owning user UID.
	 *
	 * @return array<string, mixed>|null The normalised user-scoped version, or null when none exists.
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function findUserDeltaForApp(array $application, string $uid): ?array {
		if ($uid === '') {
			return null;
		}

		$appUuid = $this->extractUuid(object: $application);
		if ($appUuid === '') {
			return null;
		}

		try {
			$results = (new SlugSearch(register: self::REGISTER_SLUG, schema: self::APPLICATION_VERSION_SCHEMA))->run(
				objectService: $this->objectService,
				filters: [
					'scope' => 'user',
					'owner' => $uid,
				]
			);
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: user delta lookup failed for ' . $uid . ': ' . $e->getMessage(),
				['exception' => $e]
			);
			return null;
		}

		if (is_array($results) === false) {
			return null;
		}

		return self::deltaOwnedFor(results: $results, uid: $uid, appUuid: $appUuid);
	}//end findUserDeltaForApp()

	/**
	 * Whether an Application permits per-user manifest overrides.
	 *
	 * Reads the declarative `allowUserOverrides` flag; absent reads as false
	 * (default-secure).
	 *
	 * @param array<string, mixed> $application The normalised Application.
	 *
	 * @return bool True when the app allows users to layer their own delta.
	 */
	private function appAllowsUserOverrides(array $application): bool {
		return (bool)($application['allowUserOverrides'] ?? false);
	}//end appAllowsUserOverrides()

	/**
	 * Deep-merge two keyed manifest deltas (`overlay` wins).
	 *
	 * Collapses `admin ⊕ user` into one keyed delta the client applies over the
	 * base. Associative sub-objects merge recursively; lists and scalars from the
	 * overlay replace the base value. The `{ "$op": "remove" }` deletion marker
	 * and `__order` reorder key pass through unchanged — both deltas use the same
	 * keyed-delta contract, so a sequential apply (base → admin → user) is
	 * equivalent to applying the deep-merged delta once.
	 *
	 * @param array<string, mixed> $base The admin (lower) delta.
	 * @param array<string, mixed> $overlay The user (higher) delta.
	 *
	 * @return array<string, mixed> The merged delta.
	 */
	private function deepMergeDelta(array $base, array $overlay): array {
		$result = $base;
		foreach ($overlay as $key => $value) {
			// Only two associative arrays recurse; everything else — including a
			// list on either side — is a plain overwrite. `is_array($baseValue)`
			// subsumes the former `isset($result[$key])` test, since a null base
			// can never be an array.
			$baseValue = ($result[$key] ?? null);
			if (is_array($value) === true
				&& is_array($baseValue) === true
				&& array_is_list($value) === false
				&& array_is_list($baseValue) === false
			) {
				$result[$key] = $this->deepMergeDelta(base: $baseValue, overlay: $value);
				continue;
			}

			$result[$key] = $value;
		}

		return $result;
	}//end deepMergeDelta()

	/**
	 * Build a URL-safe per-user version slug (`user-<sanitised-uid>`).
	 *
	 * @param string $uid The owning user UID.
	 *
	 * @return string The kebab-case slug.
	 */
	private function userVersionSlug(string $uid): string {
		$safe = strtolower((string)preg_replace('/[^a-z0-9]+/i', '-', $uid));
		$safe = trim($safe, '-');
		if ($safe === '') {
			$safe = 'me';
		}

		return 'user-' . $safe;
	}//end userVersionSlug()

	/**
	 * Read the canonical uuid from a normalised object payload.
	 *
	 * @param array<string, mixed> $object The normalised object.
	 *
	 * @return string The uuid, or an empty string when absent.
	 */
	private function extractUuid(array $object): string {
		$uuid = ($object['id'] ?? ($object['uuid'] ?? ($object['@self']['id'] ?? null)));
		if (is_string($uuid) === true) {
			return $uuid;
		}

		return '';
	}//end extractUuid()

	/**
	 * The user-scope delta among search results that this user owns for this app.
	 *
	 * The owner is re-checked here as defence in depth.
	 *
	 * @param array<mixed> $results The user-scope search results.
	 * @param string $uid The owning user.
	 * @param string $appUuid The parent application UUID.
	 *
	 * @return array<string,mixed>|null The delta, or null when none matches.
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private static function deltaOwnedFor(array $results, string $uid, string $appUuid): ?array {
		foreach ($results as $result) {
			$normalised = ObjectRecord::toArray(object: $result);
			if ((string)($normalised['owner'] ?? '') !== $uid) {
				continue;
			}

			if ((string)($normalised['application'] ?? '') === $appUuid) {
				return $normalised;
			}
		}

		return null;
	}//end deltaOwnedFor()
}//end class
