<?php

/**
 * Buildiq ManifestResolverService
 *
 * Encapsulates the two-step slug resolution (Application by slug →
 * ApplicationVersion by application + slug) and the RBAC gate for
 * version-aware manifest endpoint access (spec `buildiq-version-routing`
 * REQ-OBVR-002 / REQ-OBVR-003).
 *
 * Design decisions:
 *   - Default (no versionSlug): returns productionVersion's manifest —
 *     accessible to every authenticated caller, no RBAC check (Decision 2).
 *   - Non-production version: caller MUST appear in permissions.owners or
 *     permissions.editors on the Application. NC admins are NOT auto-granted
 *     (Decision 7 + REQ-OBVR-003).
 *   - Unknown slug OR unauthorised caller: both return null with the same
 *     404-mapped null to prevent version-slug enumeration (Decision 8).
 *
 * Per ADR-031 §Exceptions: two-step cross-object lookup + RBAC branch +
 * security-shaped 404-for-auth are all imperative — see design.md
 * Declarative-vs-Imperative table.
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
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-70
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-71
 * @spec openspec/specs/openbuild-runtime/spec.md#requirement-menu-items-and-pages-must-be-filterable-by-permission
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Exception\InvalidServedManifestException;
use OCA\Buildiq\Kernel\Contracts\ManifestResolverServiceInterface;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCP\IUser;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Resolves application slug + optional version slug to a manifest payload,
 * enforcing RBAC for non-production versions.
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-70
 */
class ManifestResolverService implements ManifestResolverServiceInterface {
	/**
	 * Finds the version a request names.
	 *
	 * @var ManifestVersionLookup
	 */
	private readonly ManifestVersionLookup $versions;

	/**
	 * Decides what of a manifest the caller may see.
	 *
	 * @var ManifestCallerAccess
	 */
	private readonly ManifestCallerAccess $callerAccess;

	/**
	 * Constructor.
	 *
	 * @param ObjectServiceInterface $objectService OpenRegister object service (ADR-022)
	 * @param RegisterMapper $registerMapper Register slug-to-ID resolver
	 * @param SchemaMapper $schemaMapper Schema slug-to-ID resolver
	 * @param LoggerInterface $logger PSR logger for diagnostics
	 * @param PermissionResolver $permissionResolver Shared principal-grammar resolver (H1/H2 fix)
	 * @param ManifestWidgetRoleFilter $widgetRoleFilter Removes page widgets by `roles`
	 * @param AppOrganisationGuard|null $organisationGuard Hides another organisation's scoped app; without it a scoped app is hidden from everyone.
	 * @param ManifestBaseResolver|null $baseResolver Merges a version's `manifestDelta` over its `baseRef`;
	 *                                                without it every version serves its stored blob.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/app-delta-override/tasks.md#task-4.1
	 */
	public function __construct(
		private readonly ObjectServiceInterface $objectService,
		private readonly RegisterMapper $registerMapper,
		private readonly SchemaMapper $schemaMapper,
		private readonly LoggerInterface $logger,
		PermissionResolver $permissionResolver,
		ManifestWidgetRoleFilter $widgetRoleFilter,
		private readonly ?AppOrganisationGuard $organisationGuard = null,
		private readonly ?ManifestBaseResolver $baseResolver = null,
	) {
		$this->versions = new ManifestVersionLookup(
			objectService: $objectService,
			registerMapper: $registerMapper,
			schemaMapper: $schemaMapper,
			logger: $logger
		);
		$this->callerAccess = new ManifestCallerAccess(permissionResolver: $permissionResolver, widgetRoleFilter: $widgetRoleFilter);
	}//end __construct()

	/**
	 * Whether the caller may see the Application at all, by its organisation scope.
	 *
	 * A shared app passes without a guard; a scoped one needs the guard to admit
	 * the caller, so a missing guard fails closed.
	 *
	 * @param array<string, mixed> $application The Application.
	 * @param IUser|null           $caller      The caller.
	 *
	 * @return bool True when the app is visible to the caller.
	 *
	 * @spec openspec/changes/archive/2026-12-05-operate-organisation-scoped-apps/specs/organisation-scoped-apps/spec.md#requirement-a-scoped-app-is-invisible-to-other-organisations-req-bqos-002
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) AppOrganisationGuard::isShared is a pure check of the application array with no collaborators.
	 */
	private function visibleToCaller(array $application, ?IUser $caller): bool {
		if (AppOrganisationGuard::isShared(application: $application) === true) {
			return true;
		}

		return $this->organisationGuard?->canSee(application: $application, user: $caller) === true;
	}//end visibleToCaller()

	/**
	 * Find the Application by slug, as long as the caller may see it.
	 *
	 * Organisation scope comes before any role: another organisation's scoped app
	 * answers exactly as an unknown slug does (REQ-BQOS-002).
	 *
	 * @param string     $appSlug The virtual-app slug.
	 * @param IUser|null $caller  The caller.
	 *
	 * @return array<string, mixed>|null The Application, or null when it is unknown or not visible.
	 *
	 * @spec openspec/changes/archive/2026-12-05-operate-organisation-scoped-apps/specs/organisation-scoped-apps/spec.md#requirement-a-scoped-app-is-invisible-to-other-organisations-req-bqos-002
	 */
	private function findVisibleApplication(string $appSlug, ?IUser $caller): ?array {
		$application = $this->findApplicationBySlug(appSlug: $appSlug);
		if ($application === null) {
			$this->logger->debug(
				'ManifestResolverService: Application not found for slug={slug}',
				['slug' => $appSlug]
			);
			return null;
		}

		if ($this->visibleToCaller(application: $application, caller: $caller) === false) {
			return null;
		}

		return $application;
	}//end findVisibleApplication()

	/**
	 * Resolve an application slug (+ optional version slug) to the manifest payload.
	 *
	 * Step 1  : look up the Application by slug via ObjectService.
	 * Step 2a : (no versionSlug) return productionVersion's manifest — no RBAC check.
	 * Step 2b : (with versionSlug) look up the ApplicationVersion whose `application`
	 *           relation matches + slug matches. Return null if not found.
	 * Step 3  : RBAC gate for non-production versions. Production version skips gate.
	 *           Unknown or unauthorised both return null (same response — no existence leak).
	 * Step 4  : return the resolved ApplicationVersion's `manifest` payload.
	 *
	 * NOTE on `_version` parameter name: the underscore-prefix form (`_version`) is
	 * Buildiq's system-reserved namespace marker for query parameters. This prevents
	 * collision with user-defined `?version=` params that citizen developers may add
	 * to their virtual apps' routes. Callers of this service pass the string value
	 * of `_version`; the underscore prefix is stripped at the HTTP layer.
	 *
	 * @param string $appSlug The virtual-app slug from the URL.
	 * @param string|null $versionSlug Optional version slug (`?_version=<value>` from the request).
	 * @param IUser|null $caller The authenticated user, or null for unauthenticated.
	 *
	 * @return array<string, mixed>|null The manifest payload, or null → caller maps to 404.
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-70
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-71
	 * @spec openspec/changes/app-delta-override/tasks.md#task-4.1
	 */
	#[\Override]
	public function resolve(string $appSlug, ?string $versionSlug, ?IUser $caller): ?array {
		return $this->resolveWith(
			appSlug: $appSlug,
			versionSlug: $versionSlug,
			caller: $caller,
			serve: fn (array $version): mixed => $this->servedManifest(version: $version, caller: $caller)
		);
	}//end resolve()

	/**
	 * Resolve the manifest the manifest endpoint serves, as {@see resolve()} does,
	 * refusing a delta-mode manifest that lacks a part the renderer needs.
	 *
	 * @param string      $appSlug     The virtual-app slug from the URL.
	 * @param string|null $versionSlug Optional version slug.
	 * @param IUser|null  $caller      The authenticated user, or null.
	 *
	 * @return array<string, mixed>|null The manifest payload, or null → caller maps to 404.
	 *
	 * @throws InvalidServedManifestException When a delta-mode manifest cannot render.
	 *
	 * @spec openspec/changes/app-delta-override/tasks.md#task-4.3
	 */
	#[\Override]
	public function resolveServed(string $appSlug, ?string $versionSlug, ?IUser $caller): ?array {
		return $this->resolveWith(
			appSlug: $appSlug,
			versionSlug: $versionSlug,
			caller: $caller,
			serve: fn (array $version): mixed => $this->checkedServedManifest(version: $version, caller: $caller)
		);
	}//end resolveServed()

	/**
	 * The body of {@see resolve()}; `$serve` reads the manifest a found version serves.
	 *
	 * @param string      $appSlug     The virtual-app slug.
	 * @param string|null $versionSlug Optional version slug.
	 * @param IUser|null  $caller      The caller.
	 * @param callable    $serve       Reads the manifest a version serves.
	 *
	 * @return array<string, mixed>|null
	 *
	 * @spec openspec/changes/app-delta-override/tasks.md#task-4.3
	 */
	private function resolveWith(string $appSlug, ?string $versionSlug, ?IUser $caller, callable $serve): ?array {
		// Step 1 — resolve Application by slug, within the caller's organisation scope.
		$application = $this->findVisibleApplication(appSlug: $appSlug, caller: $caller);
		if ($application === null) {
			return null;
		}

		// Step 2a — no versionSlug: return production manifest (accessible to all).
		if ($versionSlug === null) {
			return $this->resolveProductionManifest(application: $application, appSlug: $appSlug, serve: $serve);
		}

		if ($versionSlug === '') {
			return $this->resolveProductionManifest(application: $application, appSlug: $appSlug, serve: $serve);
		}

		// Step 2b — named versionSlug: look up the ApplicationVersion.
		$version = $this->versions->findVersionBySlug(application: $application, versionSlug: $versionSlug);
		if ($version === null) {
			// No existence leak — return null (caller maps to 404).
			return null;
		}

		// Step 3 — RBAC gate for non-production access (delegates to checkNonProductionAccess).
		$denied = $this->checkNonProductionAccess(
			application: $application,
			version: $version,
			caller: $caller,
			slugs: ['appSlug' => $appSlug, 'versionSlug' => $versionSlug]
		);
		if ($denied === true) {
			return null;
		}

		// Step 4 — return the resolved ApplicationVersion's manifest payload:
		// its blob, or its manifestDelta merged over its baseRef (app-delta-override D4).
		$manifest = $serve($version);
		if (is_array($manifest) === false) {
			$this->logger->warning(
				'ManifestResolverService: ApplicationVersion has no manifest for app={appSlug} version={versionSlug}',
				['appSlug' => $appSlug, 'versionSlug' => $versionSlug]
			);
			return null;
		}

		return $manifest;
	}//end resolveWith()

	/**
	 * The manifest one ApplicationVersion serves: its blob, or its delta merged over its base.
	 *
	 * @param array<string, mixed> $version The ApplicationVersion.
	 * @param IUser|null           $caller  The caller, whose organisation scope limits the apps a base may name.
	 *
	 * @return mixed The manifest; null when the version has none.
	 *
	 * @spec openspec/changes/app-delta-override/tasks.md#task-4.2
	 */
	#[\Override]
	public function servedManifest(array $version, ?IUser $caller): mixed {
		return ($this->baseResolver?->manifestOf(
			version: $version,
			visible: fn (array $base): bool => $this->visibleToCaller(application: $base, caller: $caller)
		) ?? ($version['manifest'] ?? null));
	}//end servedManifest()

	/**
	 * The manifest a version serves; a delta merged over a base must pass {@see ServedManifestShape}.
	 *
	 * @param array<string, mixed> $version The ApplicationVersion.
	 * @param IUser|null           $caller  The caller.
	 *
	 * @return mixed The manifest; null when the version has none. A stored blob is served as stored.
	 *
	 * @throws InvalidServedManifestException When a merged manifest lacks a part the renderer needs.
	 *
	 * @spec openspec/changes/app-delta-override/tasks.md#task-4.3
	 */
	private function checkedServedManifest(array $version, ?IUser $caller): mixed {
		$resolved = $this->baseResolver?->resolveVersion(
			version: $version,
			visible: fn (array $base): bool => $this->visibleToCaller(application: $base, caller: $caller)
		);
		$manifest = ($resolved['manifest'] ?? ($version['manifest'] ?? null));
		if (($resolved['merged'] ?? false) === true && is_array($manifest) === true) {
			(new ServedManifestShape())->assertServable(manifest: $manifest);
		}

		return $manifest;
	}//end checkedServedManifest()

	/**
	 * Apply the RBAC gate for non-production version access.
	 *
	 * Returns true when access is denied (caller maps to 404), false when access
	 * is allowed (either it is the production version, or the caller is authorised).
	 *
	 * NOTE: Nextcloud admins are NOT auto-granted — this is intentional.
	 * See design.md Decision 7 / REQ-OBVR-003.
	 *
	 * @param array<string, mixed> $application The normalised Application data.
	 * @param array<string, mixed> $version The normalised ApplicationVersion data.
	 * @param IUser|null $caller The authenticated user.
	 * @param array{appSlug: string, versionSlug: string} $slugs The app and version slugs (for logging).
	 *
	 * @return bool True when access is denied; false when access is allowed.
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-71
	 */
	private function checkNonProductionAccess(
		array $application,
		array $version,
		?IUser $caller,
		array $slugs,
	): bool {
		$prodUuid = $this->versions->extractProductionVersionUuid(application: $application);
		$resolvedUuid = (string)($version['uuid'] ?? $version['id'] ?? '');
		$isProdVersion = $prodUuid !== '' && $resolvedUuid === $prodUuid;

		if ($isProdVersion === true) {
			return false;
		}

		$allowed = $this->callerAccess->isCallerAuthorised(application: $application, caller: $caller);
		if ($allowed === true) {
			return false;
		}

		$callerUid = 'unauthenticated';
		if ($caller !== null) {
			$callerUid = $caller->getUID();
		}

		// Server-side debug log only — MUST NOT be exposed in the HTTP response
		// (security-shaped 404 per Decision 8 / REQ-OBVR-003).
		$this->logger->debug(
			'ManifestResolverService: version_access_denied for caller={callerUid} on app={appSlug} version={versionSlug}',
			[
				'event' => 'version_access_denied',
				'callerUid' => $callerUid,
				'appSlug' => $slugs['appSlug'],
				'versionSlug' => $slugs['versionSlug'],
			]
		);
		return true;
	}//end checkNonProductionAccess()

	/**
	 * The Application with this slug, or null.
	 *
	 * @param string $appSlug The virtual-app slug.
	 *
	 * @return array<string, mixed>|null The Application, normalised.
	 *
	 * @spec openspec/changes/forms-are-valid-against-their-destination/specs/form-destination-authoring/spec.md#requirement-a-draft-form-saves-with-its-findings
	 */
	#[\Override]
	public function findApplication(string $appSlug): ?array {
		return $this->findApplicationBySlug(appSlug: $appSlug);
	}//end findApplication()

	/**
	 * The application and version a signed-in caller runs, by the manifest endpoint's rule.
	 *
	 * No version slug means the production version, which every caller of the
	 * runtime may open; a named version needs the caller to be authorised for it.
	 *
	 * @param string $appSlug The application slug.
	 * @param string|null $versionSlug The version slug, null or empty for production.
	 * @param IUser|null $caller The caller; null is refused.
	 *
	 * @return array{applicationUuid: string, versionUuid: string}|null Null for an unknown app or version, or a caller
	 *                                                                  who may not open it.
	 *
	 * @spec openspec/changes/archive/2026-11-24-operate-debug-log-and-monitoring/specs/built-app-health-monitoring/spec.md#requirement-the-server-scopes-and-bounds-samples-req-bqdm-005
	 */
	#[\Override]
	public function resolveVersionForCaller(string $appSlug, ?string $versionSlug, ?IUser $caller): ?array {
		if ($caller === null) {
			return null;
		}

		$application = $this->findVisibleApplication(appSlug: $appSlug, caller: $caller);
		if ($application === null) {
			return null;
		}

		if ($versionSlug === null || $versionSlug === '') {
			return $this->productionVersionRef(application: $application);
		}

		return $this->namedVersionRef(application: $application, ask: ['appSlug' => $appSlug, 'versionSlug' => $versionSlug, 'caller' => $caller]);
	}//end resolveVersionForCaller()

	/**
	 * Reference the production version of an application.
	 *
	 * @param array<string,mixed> $application The visible application.
	 *
	 * @return array{applicationUuid: string, versionUuid: string}|null Null when either uuid is missing.
	 */
	private function productionVersionRef(array $application): ?array {
		$applicationUuid = (string)($application['uuid'] ?? $application['id'] ?? '');
		$versionUuid     = $this->versions->extractProductionVersionUuid(application: $application);
		if ($applicationUuid === '' || $versionUuid === '') {
			return null;
		}

		return ['applicationUuid' => $applicationUuid, 'versionUuid' => $versionUuid];
	}//end productionVersionRef()

	/**
	 * Reference a named version of an application when the caller may open it.
	 *
	 * @param array<string,mixed> $application The visible application.
	 * @param array{appSlug: string, versionSlug: string, caller: IUser} $ask The application and version slugs, and the caller.
	 *
	 * @return array{applicationUuid: string, versionUuid: string}|null Null for an unknown version or a refused caller.
	 */
	private function namedVersionRef(array $application, array $ask): ?array {
		$version = $this->versions->findVersionBySlug(application: $application, versionSlug: $ask['versionSlug']);
		if ($version === null) {
			return null;
		}

		$slugs = ['appSlug' => $ask['appSlug'], 'versionSlug' => $ask['versionSlug']];
		if ($this->checkNonProductionAccess(application: $application, version: $version, caller: $ask['caller'], slugs: $slugs) === true) {
			return null;
		}

		return [
			'applicationUuid' => (string)($application['uuid'] ?? $application['id'] ?? ''),
			'versionUuid'     => (string)($version['uuid'] ?? $version['id'] ?? ''),
		];
	}//end namedVersionRef()

	/**
	 * Look up the Application object by slug via OR's ObjectService.
	 *
	 * Uses searchObjects with register=openbuild, schema=application, slug={appSlug}.
	 * Returns the first normalised result or null on miss.
	 *
	 * @param string $appSlug The application slug.
	 *
	 * @return array<string, mixed>|null
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-70
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function findApplicationBySlug(string $appSlug): ?array {
		try {
			// Register and schema are read globally. The Application keeps OpenRegister's
			// organisation filter, so a `holder` app stays inside its organisation; its
			// versions are then read past that filter (REQ-BQOS-001, T10).
			$registerId = $this->registerMapper->find(ApplicationVersionService::REGISTER_SLUG, _multitenancy: false)->getId();
			$schemaId = $this->schemaMapper->find('built-app', _multitenancy: false)->getId();

			$results = $this->objectService->searchObjects(
				query: [
					'@self' => [
						'register' => $registerId,
						'schema' => $schemaId,
					],
					'slug' => $appSlug,
				]
			);

			if (empty($results) === true) {
				return null;
			}

			return ObjectRecord::toArray(object: $results[0]);
		} catch (Throwable $e) {
			$this->logger->error(
				'ManifestResolverService: findApplicationBySlug failed for slug={slug}: {message}',
				['slug' => $appSlug, 'message' => $e->getMessage()]
			);
			return null;
		}//end try
	}//end findApplicationBySlug()

	/**
	 * Resolve the production version manifest from Application.productionVersion.
	 *
	 * When productionVersion is a UUID string, fetch the ApplicationVersion by UUID.
	 * When productionVersion is an inline embedded object, use it directly.
	 * Falls back to Application.manifest when no productionVersion is set
	 * (backwards-compat for apps created before spec C landed).
	 *
	 * @param array<string, mixed> $application The normalised Application data.
	 * @param string $appSlug The app slug (for logging).
	 * @param callable $serve Reads the manifest a version serves, in the caller's organisation scope.
	 *
	 * @return array<string, mixed>|null
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-70
	 * @spec openspec/changes/app-delta-override/tasks.md#task-4.1
	 * @spec openspec/changes/app-delta-override/tasks.md#task-4.3
	 */
	private function resolveProductionManifest(array $application, string $appSlug, callable $serve): ?array {
		$productionVersion = ($application['productionVersion'] ?? null);

		// ProductionVersion is a UUID or embedded object.
		if (is_string($productionVersion) === true && $productionVersion !== '') {
			// UUID reference — fetch the ApplicationVersion.
			$productionVersion = $this->versions->findVersionByUuid(uuid: $productionVersion);
		}

		// Inline embedded object (or the fetched version) — use its manifest, merged over its base when it has one.
		if (is_array($productionVersion) === true) {
			$manifest = $serve($productionVersion);
			if (is_array($manifest) === true) {
				return $manifest;
			}
		}

		return $this->applicationLevelManifest(application: $application, appSlug: $appSlug);
	}//end resolveProductionManifest()

	/**
	 * Backwards-compat fallback: the application-level manifest field, or null (logged) without one.
	 *
	 * @param array<string, mixed> $application The normalised Application data.
	 * @param string               $appSlug     The app slug (for logging).
	 *
	 * @return array<string, mixed>|null
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-70
	 */
	private function applicationLevelManifest(array $application, string $appSlug): ?array {
		$manifest = ($application['manifest'] ?? null);
		if (is_array($manifest) === true) {
			$this->logger->debug(
				'ManifestResolverService: falling back to Application.manifest for slug={slug} (no productionVersion)',
				['slug' => $appSlug]
			);
			return $manifest;
		}

		$this->logger->warning(
			'ManifestResolverService: no manifest found for application slug={slug}',
			['slug' => $appSlug]
		);
		return null;
	}//end applicationLevelManifest()

	/**
	 * Filter a manifest's menu, pages and widgets down to what the caller may see.
	 *
	 * @param array<string, mixed> $manifest The manifest to filter.
	 * @param array<string, mixed> $application The normalised Application data.
	 * @param IUser|null $caller The authenticated caller, or null.
	 *
	 * @return array<string, mixed> The filtered manifest.
	 *
	 * @spec openspec/specs/openbuild-runtime/spec.md#requirement-menu-items-and-pages-must-be-filterable-by-permission
	 */
	#[\Override]
	public function filterManifestForCaller(array $manifest, array $application, ?IUser $caller): array {
		return $this->callerAccess->filterManifestForCaller(manifest: $manifest, application: $application, caller: $caller);
	}//end filterManifestForCaller()

	/**
	 * The caller's permission strings for display in the runtime.
	 *
	 * @param array<string, mixed> $application The normalised Application data.
	 * @param IUser|null $caller The authenticated caller, or null.
	 *
	 * @return array<int, string> Permission strings for the `permissions` prop.
	 *
	 * @spec openspec/specs/openbuild-runtime/spec.md#requirement-the-runtime-must-inject-the-current-user-s-group-context
	 */
	#[\Override]
	public function resolveCallerPermissionsForDisplay(array $application, ?IUser $caller): array {
		return $this->callerAccess->resolveCallerPermissionsForDisplay(application: $application, caller: $caller);
	}//end resolveCallerPermissionsForDisplay()
}//end class
