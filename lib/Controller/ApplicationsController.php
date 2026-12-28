<?php

/**
 * Buildiq Applications Controller
 *
 * Serves the per-virtual-app manifest endpoint, the RBAC-filtered list
 * endpoint used by the editor (REQ-OBRBAC-002 / REQ-OBR-007), the
 * manifest-diff endpoint (buildiq-versioning REQ-OBV-005) and the
 * clone-from-template action (buildiq-templates-marketplace
 * REQ-OBTC-004 / REQ-OBTC-005). Per design.md Decision 6 this is the
 * single app-local HTTP surface; `listMine` exists because OR's
 * schema-level read rule is a coarse group-ACL (not a row-level filter on
 * the Application's `permissions` block) so the list MUST be filtered
 * server-side here, and `createFromTemplate` is the thin-glue clone action
 * (ADR-032) that provisions a per-app `buildiq-{slug}` register and
 * deep-copies the template's companion schemas into it (hybrid register
 * model).
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Controller
 * @package  OCA\Buildiq\Controller
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-45
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-46
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-47
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-48
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-49
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-50
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-51
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-55
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-56
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-58
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-69
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-70
 * @spec openspec/specs/openbuild-runtime/spec.md#requirement-the-runtime-must-inject-the-current-user-s-group-context
 * @spec openspec/specs/openbuild-runtime/spec.md#requirement-menu-items-and-pages-must-be-filterable-by-permission
 */

declare(strict_types=1);

namespace OCA\Buildiq\Controller;

use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use OCA\Buildiq\Kernel\AppIdentity;
use OCA\Buildiq\Kernel\Contracts\AppChannelApplierInterface;
use OCA\Buildiq\Kernel\Contracts\ApplicationVersionServiceInterface;
use OCA\Buildiq\Kernel\Contracts\ManifestResolverServiceInterface;
use OCA\Buildiq\Kernel\Contracts\PermissionResolverInterface;
use OCA\Buildiq\Kernel\Contracts\TemplateInstallSeamInterface;
use OCA\Buildiq\Kernel\Contracts\SettingsServiceInterface;
use OCA\Buildiq\Service\Icon\SvgRasteriser;
use OCA\Buildiq\Service\Offline\OfflineWorkerScript;
use OCA\Buildiq\Service\AppOrganisationGuard;
use OCA\Buildiq\Service\CallerContext;
use OCA\Buildiq\Service\HelperFactory;
use OCA\Buildiq\Kernel\Values\LocalApplicationRef;
use OCA\Buildiq\Service\LiveVersionWriteGuard;
use OCA\Buildiq\Service\PageCodeGuard;
use OCA\Buildiq\Service\RegisterStore;
use OCA\Buildiq\Service\SchemaExportFlag;
use OCA\Buildiq\Kernel\Values\RepoSource;
use OCA\Buildiq\Service\TemplateInstall;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\Buildiq\Support\PageRegisterBinding;
use OCA\OpenRegister\Contract\ObjectEntityInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\AuditTrail\ObjectAuditEvent;
use OCA\OpenRegister\Db\AuditTrailMapper;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Controller for the Buildiq manifest, list, diff and clone-from-template endpoints.
 */
class ApplicationsController extends Controller implements TemplateInstallSeamInterface {
	/**
	 * Nextcloud admin group identifier used as the bypass anchor and the
	 * fallback owner per design.md Decision 5 of buildiq-rbac.
	 */
	private const ADMIN_GROUP = 'admin';

	/**
	 * Audit-event identifier emitted to the OR audit trail when an admin
	 * bypasses the per-Application permissions check (REQ-OBRBAC-006).
	 */
	private const EVENT_ADMIN_BYPASS = 'rbac.admin_bypass';

	/**
	 * OpenRegister object service (hard dep via info.xml)
	 *
	 * @var ObjectServiceInterface
	 */
	private readonly ObjectServiceInterface $objectService;

	/**
	 * Resolves slugs/UUIDs to numeric register IDs
	 *
	 * @var RegisterMapper
	 */
	private readonly RegisterMapper $registerMapper;

	/**
	 * Resolves slugs/UUIDs to numeric schema IDs
	 *
	 * @var SchemaMapper
	 */
	private readonly SchemaMapper $schemaMapper;

	/**
	 * Optional OR audit-trail writer (null until OR loaded)
	 *
	 * @var AuditTrailMapper|null
	 */
	private readonly ?AuditTrailMapper $auditTrailMapper;

	/**
	 * Current Nextcloud user session
	 *
	 * @var IUserSession
	 */
	private readonly IUserSession $userSession;

	/**
	 * Group membership resolver
	 *
	 * @var IGroupManager
	 */
	private readonly IGroupManager $groupManager;

	/**
	 * Shared permission-grammar resolver (H1/H2 fix)
	 *
	 * @var PermissionResolverInterface
	 */
	private readonly PermissionResolverInterface $permissionResolver;

	/**
	 * Organisation scope guard; null hides every scoped app.
	 *
	 * @var AppOrganisationGuard|null
	 */
	private readonly ?AppOrganisationGuard $organisationGuard;

	/**
	 * Constructor.
	 *
	 * @param IRequest $request The current HTTP request
	 * @param LoggerInterface $logger PSR logger for diagnostics
	 * @param RegisterStore $store OpenRegister's object service, register and schema mappers and audit trail.
	 * @param CallerContext $caller The caller's session, group memberships and the shared permission matcher.
	 * @param ManifestResolverServiceInterface $manifestResolver Version-aware manifest resolver (REQ-OBVR-002)
	 * @param AppChannelApplierInterface $channelApplier Applies the v2 repo channels (apply-v2-channels)
	 * @param IAppConfig|null $appConfig Reads the instance setting "Allow code on pages"; without it code stays refused
	 * @param PageCodeGuard $codeGuard Finds the code-bearing keys of a manifest (pages-custom-code D6)
	 * @param SvgRasteriser $rasteriser Whether a PNG touch icon can be offered (pages-installable-offline-and-mobile T02)
	 * @param SettingsServiceInterface|null $settings Whether the instance lets apps work offline (T05)
	 * @param OfflineWorkerScript $workerScript The built offline worker (T05)
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private readonly LoggerInterface $logger,
		RegisterStore $store,
		CallerContext $caller,
		private readonly ManifestResolverServiceInterface $manifestResolver,
		private readonly AppChannelApplierInterface $channelApplier,
		private readonly ?IAppConfig $appConfig = null,
		private readonly PageCodeGuard $codeGuard = new PageCodeGuard(),
		private readonly SvgRasteriser $rasteriser=new SvgRasteriser(),
		private readonly ?SettingsServiceInterface $settings=null,
		private readonly OfflineWorkerScript $workerScript=new OfflineWorkerScript(),
	) {
		$this->objectService = $store->objectService;
		$this->registerMapper = $store->registerMapper;
		$this->schemaMapper = $store->schemaMapper;
		$this->auditTrailMapper = $store->auditTrailMapper;
		$this->userSession = $caller->userSession;
		$this->groupManager = $caller->groupManager;
		$this->permissionResolver = $caller->permissionResolver;
		$this->organisationGuard = $caller->organisationGuard;
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * Return the stored manifest JSON blob for a given virtual-app slug.
	 *
	 * Lookup path: slug → BuiltAppRoute → applicationUuid → Application →
	 * manifest. The manifest is returned UNWRAPPED (no OR envelope) so
	 * useAppManifest in @conduction/nextcloud-vue consumes it directly.
	 *
	 * Version routing (spec `buildiq-version-routing` REQ-OBVR-001):
	 * ---------------------------------------------------------------
	 * An optional `?_version=<versionSlug>` query parameter selects a specific
	 * ApplicationVersion. The underscore-prefix form (`_version`, not `version`)
	 * is Buildiq's system-reserved namespace marker — it prevents collision
	 * with user-defined `?version=` params that citizen developers may add to
	 * their virtual apps' routes.
	 *
	 * When `?_version=` is present, the request is routed through
	 * ManifestResolverService which enforces RBAC: viewers and non-members
	 * receive 404 (not 403) for non-production versions; unknown version slugs
	 * also 404 (same response — no existence leak, REQ-OBVR-003 / Decision 8).
	 *
	 * When `?_version=` is absent the endpoint behaves exactly as before,
	 * returning the production manifest to any authenticated caller with any
	 * role on the Application (the existing requirePermission check).
	 *
	 * Visibility model
	 * ----------------
	 * `#[NoAdminRequired]` is intentional: the hello-world seed app (and any
	 * future "always-on" virtual app) is publicly mountable as soon as a route
	 * exists. RBAC lives inside ManifestResolverService (for versioned access)
	 * and requirePermission (for the production path).
	 *
	 * Owner signal (admin-settings-owner-gating): before the `permissions`
	 * block is stripped, {@see injectOwnerSignal()} projects a read-only
	 * `runtime.user.isOwner` boolean onto the returned manifest, computed via
	 * `PermissionResolver::matchesCaller(...['owners'])` with no NC
	 * super-admin fallback — see design.md Decision D3.
	 *
	 * @param string $slug The virtual-app slug from the URL
	 *
	 * @return JSONResponse The manifest blob (carrying `runtime.user.isOwner`), or a 404 envelope when not found
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-50
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-51
	 * @spec openspec/changes/archive/2026-11-25-openbuild-admin-settings-abstraction/tasks.md#task-4.1
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getManifest(string $slug): JSONResponse {
		try {
			$versionSlug = $this->requestedVersionSlug();

			// When `?_version=` is present, delegate to ManifestResolverService which
			// performs the two-step lookup (Application → ApplicationVersion) and RBAC
			// gate (REQ-OBVR-002 / REQ-OBVR-003). Both "unknown version" and
			// "unauthorised caller" return identical 404 to prevent slug enumeration.
			if ($versionSlug !== null) {
				return $this->resolveVersionedManifestResponse(slug: $slug, versionSlug: $versionSlug);
			}

			// No `?_version=` param: original production-manifest path (backwards-compat).
			// RBAC enforcement per REQ-OBRBAC-002 / REQ-OBR-006 — deny-by-default
			// before any branch that would emit the manifest payload.
			$resolved = $this->resolvePermittedApplication(slug: $slug);
			if ($resolved instanceof JSONResponse) {
				return $resolved;
			}

			return $this->productionManifestResponse(slug: $slug, resolved: $resolved);
		} catch (Throwable $e) {
			// Generate a correlation ID so the client and server logs share an
			// identifier — operators can grep `correlationId=<id>` in app.log
			// without needing the request timestamp. Per MWest review on PR #2.
			$correlationId = bin2hex(random_bytes(8));
			$this->logger->error(
				'Buildiq: getManifest failed for slug ' . $slug . ': ' . $e->getMessage(),
				['exception' => $e, 'correlationId' => $correlationId, 'slug' => $slug]
			);
			return new JSONResponse(
				data: [
					'error' => 'internal_error',
					'message' => 'Failed to resolve manifest',
					'correlationId' => $correlationId,
				],
				statusCode: Http::STATUS_INTERNAL_SERVER_ERROR
			);
		}//end try
	}//end getManifest()

	/**
	 * The web app manifest of a virtual app, for its installable runtime at `/run/{slug}/`.
	 *
	 * Signed-in only, and only to a user who may open the app: the same rule as
	 * {@see getManifest()}. Any refusal answers 404, so the route does not tell
	 * a stranger which slugs exist. Every URL is relative to this manifest's
	 * own address, `/run/{slug}/manifest.webmanifest`, so `start_url` and
	 * `scope` are the run path whatever the instance's front controller.
	 *
	 * @param string $slug The virtual app slug.
	 *
	 * @return JSONResponse `application/manifest+json`.
	 *
	 * @spec openspec/specs/installable-offline-apps/spec.md#requirement-a-maker-makes-an-app-installable-req-bqom-001
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function webManifest(string $slug): JSONResponse {
		try {
			$resolved = $this->resolvePermittedApplication(slug: $slug);
		} catch (Throwable $e) {
			$this->logger->error('Buildiq: web manifest failed for slug ' . $slug . ': ' . $e->getMessage(), ['exception' => $e]);
			$resolved = new JSONResponse([], Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		if ($resolved instanceof JSONResponse) {
			return new JSONResponse(['error' => 'not_found'], Http::STATUS_NOT_FOUND);
		}

		$response = new JSONResponse($this->webManifestBody(application: $resolved[1], slug: $slug));
		$response->addHeader('Content-Type', 'application/manifest+json; charset=utf-8');

		return $response;
	}//end webManifest()

	/**
	 * The web app manifest of one app: its names, icons and theme colour.
	 *
	 * @param array<string, mixed> $application The application object.
	 * @param string               $slug        The virtual app slug.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/specs/installable-offline-apps/spec.md#requirement-a-maker-makes-an-app-installable-req-bqom-001
	 */
	private function webManifestBody(array $application, string $slug): array {
		$name      = self::textOr(value: $application['name'] ?? '', fallback: $slug);
		$shortName = self::textOr(value: $application['shortName'] ?? '', fallback: $name);

		$manifest = [
			'id' => './',
			'name' => $name,
			'short_name' => $shortName,
			'start_url' => './',
			'scope' => './',
			'display' => 'standalone',
			'icons' => $this->webManifestIcons(slug: $slug),
		];
		$themeColor = (string)($application['themeColor'] ?? '');
		if (preg_match('/^#[0-9a-fA-F]{6}$/', $themeColor) === 1) {
			$manifest['theme_color'] = $themeColor;
		}

		return $manifest;
	}//end webManifestBody()

	/**
	 * The trimmed text of a value, or the fallback when that is empty.
	 *
	 * @param mixed  $value    The value.
	 * @param string $fallback The fallback.
	 *
	 * @return string
	 */
	private static function textOr(mixed $value, string $fallback): string {
		$text = trim((string)$value);
		if ($text === '') {
			return $fallback;
		}

		return $text;
	}//end textOr()

	/**
	 * The web app manifest icons: the SVG, plus a PNG for platforms that ignore
	 * SVG icons, only when the server can make one (pages-installable-offline-and-mobile T02).
	 *
	 * @param string $slug The virtual app slug.
	 *
	 * @return array<int, array<string, string>>
	 *
	 * @spec openspec/specs/installable-offline-apps/spec.md#requirement-a-maker-makes-an-app-installable-req-bqom-001
	 */
	private function webManifestIcons(string $slug): array {
		$icons = [['src' => '../../icons/' . $slug . '.svg', 'type' => 'image/svg+xml', 'sizes' => 'any', 'purpose' => 'any']];
		if ($this->rasteriser->available() === true) {
			$size    = SvgRasteriser::TOUCH_ICON_SIZE;
			$icons[] = ['src' => '../../icons/' . $slug . '-touch.png', 'type' => 'image/png', 'sizes' => $size . 'x' . $size, 'purpose' => 'any'];
		}

		return $icons;
	}//end webManifestIcons()

	/**
	 * Serve the app's offline worker, scoped to its run path.
	 *
	 * Answered only when the instance lets apps work offline, the caller may
	 * open the app, and the app's production manifest declares an `offline`
	 * block; every other case is 404, the same as an app that does not exist.
	 * `Service-Worker-Allowed: ./` caps the scope at `/run/{slug}/`: this app's
	 * runtime and nothing else (design D1).
	 *
	 * @param string $slug The virtual app slug.
	 *
	 * @return DataDisplayResponse|JSONResponse The script, or 404.
	 *
	 * @spec openspec/specs/installable-offline-apps/spec.md#requirement-a-maker-declares-what-goes-offline-req-bqom-003
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function offlineWorker(string $slug): DataDisplayResponse|JSONResponse {
		$notFound = new JSONResponse(['error' => 'not_found'], Http::STATUS_NOT_FOUND);
		try {
			$script = $this->offlineWorkerScript(slug: $slug);
		} catch (Throwable $e) {
			$this->logger->error('Buildiq: offline worker failed for slug ' . $slug . ': ' . $e->getMessage(), ['exception' => $e]);
			return $notFound;
		}

		if ($script === null) {
			return $notFound;
		}

		$response = new DataDisplayResponse($script, Http::STATUS_OK, ['Content-Type' => 'text/javascript; charset=utf-8']);
		$response->addHeader('Service-Worker-Allowed', './');
		$response->addHeader('Cache-Control', 'no-cache');

		return $response;
	}//end offlineWorker()

	/**
	 * The offline worker script of one app, or null when offline does not apply:
	 * the instance does not allow it, the caller may not open the app, or its
	 * production manifest declares no `offline` block.
	 *
	 * @param string $slug The virtual app slug.
	 *
	 * @return string|null
	 *
	 * @spec openspec/specs/installable-offline-apps/spec.md#requirement-a-maker-declares-what-goes-offline-req-bqom-003
	 */
	private function offlineWorkerScript(string $slug): ?string {
		if ($this->settings?->offlineAppsAllowed() !== true) {
			return null;
		}

		if ($this->resolvePermittedApplication(slug: $slug) instanceof JSONResponse) {
			return null;
		}

		if ($this->declaresOffline(slug: $slug) === true) {
			return $this->workerScript->script();
		}

		return null;
	}//end offlineWorkerScript()

	/**
	 * Whether the app's production manifest, as the caller sees it, declares an `offline` block.
	 *
	 * @param string $slug The virtual app slug.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/installable-offline-apps/spec.md#requirement-a-maker-declares-what-goes-offline-req-bqom-003
	 */
	private function declaresOffline(string $slug): bool {
		$manifest = $this->manifestResolver->resolve(
			appSlug: $slug,
			versionSlug: null,
			caller: $this->userSession->getUser()
		);

		return is_array($manifest) === true && is_array($manifest['offline'] ?? null) === true;
	}//end declaresOffline()

	/**
	 * The `?_version=` query parameter, or null when it is absent or empty.
	 *
	 * @return string|null
	 *
	 * @spec openspec/specs/version-routing/spec.md
	 */
	private function requestedVersionSlug(): string|null {
		// REQ-OBVR-001: read the `?_version=` query parameter.
		// The param name uses a leading underscore to avoid colliding with any
		// user-defined `?version=` params in citizen-developer apps. Null when absent.
		$versionSlugRaw = $this->request->getParam('_version');
		$versionSlug = null;
		if ($versionSlugRaw !== null && $versionSlugRaw !== '') {
			$versionSlug = $versionSlugRaw;
		}

		return $versionSlug;
	}//end requestedVersionSlug()

	/**
	 * The production manifest response of a permitted Application.
	 *
	 * @param string                                             $slug     The app slug from the URL.
	 * @param array{0: mixed, 1: array<string,mixed>, 2: string} $resolved The permitted Application.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/openbuild-runtime/spec.md
	 * @spec openspec/changes/app-delta-override/tasks.md#task-4.3
	 */
	private function productionManifestResponse(string $slug, array $resolved): JSONResponse {
		[, $applicationArray, $applicationUuid] = $resolved;

		// Resolve the production manifest from the application's
		// productionVersion. The versioned model (ADR-002) stores the
		// manifest on the ApplicationVersion, not on the Application, so
		// reading `applicationArray['manifest']` directly returns null for
		// every app. ManifestResolverService resolves productionVersion →
		// version.manifest and itself falls back to a legacy
		// application-level `manifest` field; the direct read is kept as a
		// last-resort fallback for safety.
		$manifest = $this->manifestResolver->resolveServed(
			appSlug: $slug,
			versionSlug: null,
			caller: $this->userSession->getUser()
		);
		if ($manifest === null) {
			$manifest = ($applicationArray['manifest'] ?? null);
		}

		if ($manifest === null) {
			$this->logger->warning('Buildiq: Application ' . $applicationUuid . ' has no resolvable manifest');
			return new JSONResponse(
				data: ['error' => 'no_manifest', 'message' => 'Application has no manifest'],
				statusCode: Http::STATUS_NOT_FOUND
			);
		}

		// Strip the `permissions` block (and any other owning-user PII) from
		// the public manifest response (issue #165). The caller's own role was
		// already verified by requirePermission above; they do not need the
		// full owners/editors/viewers roster to render the app. Before the
		// block is stripped, project a read-only `runtime.user.isOwner`
		// signal (admin-settings-owner-gating) computed from that same
		// `permissions` block, so the frontend can gate the admin-settings
		// surface without ever seeing the raw owners/editors/viewers roster.
		if (is_array($manifest) === true) {
			$manifest = $this->projectManifestForCaller(manifest: $manifest, applicationArray: $applicationArray);
		}

		// Return the manifest UNWRAPPED — useAppManifest expects the bare object.
		return new JSONResponse(data: $manifest, statusCode: Http::STATUS_OK);
	}//end productionManifestResponse()

	/**
	 * The manifest as the caller may see it: owner and permission signals added,
	 * the Application's display name projected, entries the caller may not reach
	 * filtered out, and the permissions roster removed.
	 *
	 * @param array<string,mixed> $manifest         The resolved manifest.
	 * @param array<string,mixed> $applicationArray The Application.
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/specs/openbuild-runtime/spec.md
	 */
	private function projectManifestForCaller(array $manifest, array $applicationArray): array {
			$manifest = $this->injectOwnerSignal(
				manifest: $manifest,
				applicationArray: $applicationArray,
				caller: $this->userSession->getUser()
			);
			// Project the Application's authoritative display `name` onto the
			// manifest so the /builder/{slug} runtime top-bar always shows the
			// cased name, not the raw slug. The stored manifest blob's own
			// `name` can be absent or stale (it is not re-synced when the
			// Application is renamed), so the Application entity's `name` is the
			// single source of truth. Additive projection, same pattern as
			// injectOwnerSignal above; only overwrite when the Application
			// actually carries a non-empty name.
			$authoritativeName = (string)($applicationArray['name'] ?? '');
			if ($authoritativeName !== '') {
				$manifest['name'] = $authoritativeName;
			}

			// Group-scoped runtime access (spec runtime-group-scoped-access
			// REQ-2): strip menu/page entries the caller's `permission` set
			// does not satisfy BEFORE the response leaves the server — the
			// authoritative server-side gate, not just client-side hiding.
			// MUST run before `permissions` is stripped below: the filter
			// reads `applicationArray['permissions']` for the owner/editor
			// write-role bypass.
			$manifest = $this->manifestResolver->filterManifestForCaller(
				manifest: $manifest,
				application: $applicationArray,
				caller: $this->userSession->getUser()
			);
			// Client-side mirror (design.md Decision 4, defense in depth):
			// hand the runtime host the same permission set the server
			// just enforced, ready to forward to CnAppRoot's `permissions`
			// prop — no client-side group/role derivation needed.
			$manifest = $this->injectPermissionsSignal(
				manifest: $manifest,
				applicationArray: $applicationArray,
				caller: $this->userSession->getUser()
			);
			unset($manifest['permissions']);

		return $manifest;
	}//end projectManifestForCaller()

	/**
	 * Persist an in-app manifest edit (pages / menu / settings / sidebar / actions).
	 *
	 * Symmetric write counterpart to {@see getManifest}: the standalone runtime's
	 * Buildiq edit shell (ADR-041) PUTs the full edited manifest here on Save.
	 * Resolves the app by slug, enforces owner/editor RBAC (viewers are read-only;
	 * NC admins get an audited bypass), then surgically writes the `manifest` field
	 * onto the production ApplicationVersion (versioned model, ADR-002), falling
	 * back to the Application object for legacy un-versioned apps. The caller-
	 * supplied `permissions` block is stripped so a non-owner cannot escalate.
	 *
	 * @param string $slug The virtual-app slug from the URL.
	 *
	 * @return JSONResponse 200 on save, 400 on bad body, 403 without write role.
	 *
	 * @spec openspec/specs/openbuild-rbac/spec.md
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	#[NoAdminRequired]
	public function saveManifest(string $slug): JSONResponse {
		try {
			$resolved = $this->resolveApplicationBySlug(slug: $slug);
			if ($resolved instanceof JSONResponse) {
				return $resolved;
			}

			[$application, $applicationArray] = $resolved;

			$denied = ($this->authorizeManifestWrite(slug: $slug, resolved: $resolved)
				?? $this->refuseLiveManifestWrite(applicationArray: $applicationArray));
			if ($denied !== null) {
				return $denied;
			}

			$manifest = $this->readManifestBody();
			if ($manifest instanceof JSONResponse) {
				return $manifest;
			}

			// Never let a manifest body inject/overwrite the permissions roster.
			unset($manifest['permissions']);

			// A save that adds, changes or removes code is refused unless the code-write rule allows it.
			return $this->refuseCodeSave(slug: $slug, applicationArray: $applicationArray, manifest: $manifest)
				?? $this->writeManifest(applicationArray: $applicationArray, manifest: $manifest);
		} catch (Throwable $e) {
			$correlationId = bin2hex(random_bytes(8));
			$this->logger->error(
				'Buildiq: saveManifest failed for slug ' . $slug . ': ' . $e->getMessage(),
				['exception' => $e, 'correlationId' => $correlationId, 'slug' => $slug]
			);
			return new JSONResponse(
				data: ['error' => 'internal_error', 'message' => 'Failed to save manifest', 'correlationId' => $correlationId],
				statusCode: Http::STATUS_INTERNAL_SERVER_ERROR
			);
		}//end try
	}//end saveManifest()

	/**
	 * Refuse a non-owner's save onto a versioned app's production version.
	 *
	 * This endpoint writes the version the app's users see (the production
	 * ApplicationVersion, or the version embedded on the Application). Only an
	 * owner changes that; an editor, and an administrator who is not an owner,
	 * make their changes on a draft version, which an owner releases
	 * (REQ-BQCV-027). A legacy app without versions keeps its one manifest.
	 *
	 * @param array<string,mixed> $applicationArray The resolved Application.
	 *
	 * @return JSONResponse|null The 403, or null when the write may proceed.
	 *
	 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/version-lifecycle-ui/spec.md#requirement-a-change-goes-live-only-when-an-owner-releases-it-req-bqcv-027
	 */
	private function refuseLiveManifestWrite(array $applicationArray): JSONResponse|null {
		$productionVersion = ($applicationArray['productionVersion'] ?? null);
		$versioned         = ($this->isVersionReference(productionVersion: $productionVersion) === true || is_array($productionVersion) === true);
		if ($versioned === false || $this->callerOwns(applicationArray: $applicationArray) === true) {
			return null;
		}

		return new JSONResponse(
			data: ['error' => 'forbidden', 'code' => LiveVersionWriteGuard::CODE, 'message' => LiveVersionWriteGuard::MESSAGE],
			statusCode: Http::STATUS_FORBIDDEN
		);
	}//end refuseLiveManifestWrite()

	/**
	 * Whether the signed-in caller is an owner of the Application, by name or group. No admin bypass.
	 *
	 * @param array<string,mixed> $applicationArray The resolved Application.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/version-lifecycle-ui/spec.md#requirement-a-change-goes-live-only-when-an-owner-releases-it-req-bqcv-027
	 */
	private function callerOwns(array $applicationArray): bool {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return false;
		}

		return $this->permissionResolver->matchesCaller(
			permissions: ($applicationArray['permissions'] ?? []),
			caller: $user,
			userGroups: $this->permissionResolver->resolveUserGroups($user),
			allowAdminBypass: false,
			roles: ['owners']
		);
	}//end callerOwns()

	/**
	 * Refuse a manifest write without owner/editor role; NC admins get an audited bypass.
	 *
	 * @param string            $slug     The virtual-app slug.
	 * @param array{0: mixed, 1: array<string,mixed>} $resolved The resolved Application entity and its array.
	 *
	 * @return JSONResponse|null The 403 response, or null when the write may proceed.
	 *
	 * @spec openspec/specs/openbuild-rbac/spec.md
	 */
	private function authorizeManifestWrite(string $slug, array $resolved): JSONResponse|null {
		[$application, $applicationArray] = $resolved;
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(
				data: ['error' => 'forbidden', 'code' => 'buildiq.rbac.no_role'],
				statusCode: Http::STATUS_FORBIDDEN
			);
		}

		// Write requires owner/editor (NOT viewer). NC admins get an audited bypass.
		$hasWrite = $this->callerCanEditManifest(applicationArray: $applicationArray, user: $user);
		if ($hasWrite === false && $this->groupManager->isInGroup($user->getUID(), self::ADMIN_GROUP) === false) {
			return new JSONResponse(
				data: ['error' => 'forbidden', 'code' => 'buildiq.rbac.no_role'],
				statusCode: Http::STATUS_FORBIDDEN
			);
		}

		if ($hasWrite === false) {
			$this->recordManifestBypass(application: $application, slug: $slug, actor: $user->getUID());
		}

		return null;
	}//end authorizeManifestWrite()

	/**
	 * The stored manifest, read the way the manifest endpoint serves it, so a
	 * save of what an editor loaded changes no code key (pages-custom-code D6).
	 *
	 * @param string              $slug             The virtual-app slug.
	 * @param array<string,mixed> $applicationArray The resolved Application.
	 *
	 * @return array<mixed>|null The stored manifest, or null when there is none.
	 *
	 * @spec openspec/changes/archive/2026-11-24-pages-custom-code/specs/page-custom-code/spec.md#requirement-only-owners-write-code-and-only-when-allowed-req-bqcc-005
	 */
	private function storedManifest(string $slug, array $applicationArray): ?array {
		$stored = $this->manifestResolver->resolve(appSlug: $slug, versionSlug: null, caller: $this->userSession->getUser());
		if ($stored === null && is_array($applicationArray['manifest'] ?? null) === true) {
			$stored = $applicationArray['manifest'];
		}

		return $stored;
	}//end storedManifest()

	/**
	 * The refusal of a manifest save that changes code against the stored
	 * manifest, or null when it changes none or the code-write rule allows it.
	 *
	 * @param string              $slug             The virtual-app slug.
	 * @param array<string,mixed> $applicationArray The resolved Application.
	 * @param array<mixed>        $manifest         The manifest being saved.
	 *
	 * @return JSONResponse|null The 403, or null when the save may proceed.
	 *
	 * @spec openspec/changes/archive/2026-11-24-pages-custom-code/specs/page-custom-code/spec.md#requirement-only-owners-write-code-and-only-when-allowed-req-bqcc-005
	 */
	private function refuseCodeSave(string $slug, array $applicationArray, array $manifest): JSONResponse|null {
		$storedManifest = $this->storedManifest(slug: $slug, applicationArray: $applicationArray);
		if ($this->codeGuard->changesCode(before: $storedManifest, after: $manifest) === false) {
			return null;
		}

		return $this->refuseCodeChange(applicationArray: $applicationArray);
	}//end refuseCodeSave()

	/**
	 * Refuse a save that adds, changes or removes code unless an app owner makes
	 * it and the instance allows code on pages (pages-custom-code D6).
	 *
	 * Called only for a save that changes code. There is no admin bypass: a
	 * Nextcloud administrator who is not an owner of the app cannot write code
	 * into it.
	 *
	 * @param array<string,mixed> $applicationArray The resolved Application.
	 *
	 * @return JSONResponse|null The 403, or null when the save may proceed.
	 *
	 * @spec openspec/changes/archive/2026-11-24-pages-custom-code/specs/page-custom-code/spec.md#requirement-only-owners-write-code-and-only-when-allowed-req-bqcc-005
	 */
	private function refuseCodeChange(array $applicationArray): JSONResponse|null {
		if ($this->appConfig?->getValueBool(AppIdentity::APP_ID, PageCodeGuard::SETTING, false) !== true) {
			return new JSONResponse(
				data: ['error' => 'forbidden', 'code' => 'buildiq.code.disabled', 'message' => 'Code on pages is switched off for this instance.'],
				statusCode: Http::STATUS_FORBIDDEN
			);
		}

		if ($this->callerOwns(applicationArray: $applicationArray) === false) {
			return new JSONResponse(
				data: ['error' => 'forbidden', 'code' => 'buildiq.code.owners_only', 'message' => 'Only app owners can add code to a page.'],
				statusCode: Http::STATUS_FORBIDDEN
			);
		}

		return null;
	}//end refuseCodeChange()

	/**
	 * Whether the caller is an owner or editor of the Application.
	 *
	 * @param array<string,mixed> $applicationArray The resolved Application as an array.
	 * @param IUser               $user             The caller.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/openbuild-rbac/spec.md
	 */
	private function callerCanEditManifest(array $applicationArray, IUser $user): bool {
		return $this->permissionResolver->matchesCaller(
			permissions: ($applicationArray['permissions'] ?? []),
			caller: $user,
			userGroups: $this->permissionResolver->resolveUserGroups($user),
			allowAdminBypass: false,
			roles: ['owners', 'editors']
		);
	}//end callerCanEditManifest()

	/**
	 * Record the audited admin bypass of a manifest write.
	 *
	 * @param mixed  $application The resolved Application entity.
	 * @param string $slug        The virtual-app slug.
	 * @param string $actor       The admin's user id.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/openbuild-rbac/spec.md
	 */
	private function recordManifestBypass(mixed $application, string $slug, string $actor): void {
		$bypassApplication = null;
		if ($application instanceof ObjectEntity) {
			$bypassApplication = $application;
		}

		$this->recordAdminBypass(
			application: $bypassApplication,
			slug: $slug,
			actor: $actor
		);
	}//end recordManifestBypass()

	/**
	 * Read the manifest from the request and refuse one the runtime cannot render.
	 *
	 * @return array<string,mixed>|JSONResponse The manifest, or the 400 response.
	 *
	 * @spec openspec/specs/openbuild-page-designer/spec.md
	 */
	private function readManifestBody(): array|JSONResponse {
		$manifest = $this->request->getParam('manifest');
		if (is_array($manifest) === false) {
			return new JSONResponse(
				data: ['error' => 'bad_request', 'message' => 'Missing or invalid manifest'],
				statusCode: Http::STATUS_BAD_REQUEST
			);
		}

		// A manifest the runtime cannot render must not be persisted.
		//
		// The Design tab already refuses to save one (REQ-OBPD-009 puts the
		// guarantee in the client: the Save button is disabled and a tooltip
		// states why), but the guarantee stopped at the browser — an API
		// caller could PUT `{version, menu}` with no `pages` and get a 200,
		// leaving the app with a manifest that renders nothing. Nothing on
		// the read path repairs that.
		//
		// These are the SAME two rules the GitHub-import path has always
		// enforced in AppRepoParser::validateManifest() — a string `version`
		// and an array `pages`. Applying them here makes one endpoint agree
		// with the other rather than inventing a new contract.
		$manifestError = $this->manifestShapeError(manifest: $manifest);
		if ($manifestError !== null) {
			return new JSONResponse(
				data: ['error' => 'manifest_invalid', 'message' => $manifestError],
				statusCode: Http::STATUS_BAD_REQUEST
			);
		}

		return $manifest;
	}//end readManifestBody()

	/**
	 * Write the manifest where the read path reads it: the production version,
	 * the embedded version, or the legacy Application.
	 *
	 * @param array<string,mixed> $applicationArray The resolved Application as an array.
	 * @param array<string,mixed> $manifest         The manifest to persist.
	 *
	 * @return JSONResponse The 200 response naming the write target.
	 *
	 * @throws \Throwable When OpenRegister refuses or fails the write; saveManifest() answers it with a 500 and a correlation id.
	 *
	 * @spec openspec/specs/openbuild-rbac/spec.md
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function writeManifest(array $applicationArray, array $manifest): JSONResponse {
		// The saveManifest() method has already decided who may write (owner/editor roles,
		// the owner-only production rule, the audited admin bypass). The
		// register's own authorization reserves these schemas for Nextcloud
		// admins, so the writes run without OpenRegister RBAC; otherwise an app
		// owner who is not an admin could never save (500 from OR's 403).
		// Versioned model: write onto the production ApplicationVersion when one
		// is resolvable; fall back to the Application object for legacy apps.
		// Mirror ManifestResolverService::resolveProductionManifest's read
		// shape EXACTLY so the write target matches the read target:
		// productionVersion is either a UUID string (→ the ApplicationVersion
		// object), an inline embedded object (→ its nested manifest on the
		// Application), or absent (→ legacy application-level manifest).
		$productionVersion = ($applicationArray['productionVersion'] ?? null);

		// Case 1: UUID reference — write onto that ApplicationVersion. The
		// uuid comes from the already-RBAC'd Application, so no cross-app check
		// is needed (and the version's app-link field is `application`, not
		// `applicationUuid`).
		if ($this->isVersionReference(productionVersion: $productionVersion) === true) {
			$written = $this->writeVersionManifest(versionUuid: $productionVersion, manifest: $manifest);
			if ($written !== null) {
				return $written;
			}
		}

		// Case 2: inline embedded version object — update its nested manifest
		// and persist the Application (the embedded version travels with it).
		if (is_array($productionVersion) === true) {
			$applicationArray['productionVersion']['manifest'] = $manifest;
			$this->objectService->saveObject(
				object: $applicationArray,
				options: new ObjectSaveOptions(target: new ObjectFindTarget(register: 'buildiq', schema: 'built-app')),
				_rbac: false
			);
			return new JSONResponse(data: ['status' => 'ok', 'target' => 'embedded'], statusCode: Http::STATUS_OK);
		}

		// Case 3: legacy un-versioned app — application-level manifest.
		$applicationArray['manifest'] = $manifest;
		$this->objectService->saveObject(
			object: $applicationArray,
			options: new ObjectSaveOptions(target: new ObjectFindTarget(register: 'buildiq', schema: 'built-app')),
			_rbac: false
		);
		return new JSONResponse(data: ['status' => 'ok', 'target' => 'application'], statusCode: Http::STATUS_OK);
	}//end writeManifest()

	/**
	 * Whether a productionVersion value references an ApplicationVersion by uuid.
	 *
	 * @param mixed $productionVersion The Application's productionVersion value.
	 *
	 * @return bool
	 *
	 * @phpstan-assert-if-true string $productionVersion
	 * @psalm-assert-if-true string $productionVersion
	 *
	 * @spec openspec/specs/openbuild-rbac/spec.md
	 */
	private function isVersionReference(mixed $productionVersion): bool {
		return is_string($productionVersion) === true && $productionVersion !== '' && $productionVersion !== 'draft';
	}//end isVersionReference()

	/**
	 * Write the manifest onto the referenced ApplicationVersion.
	 *
	 * @param string              $versionUuid The ApplicationVersion uuid.
	 * @param array<string,mixed> $manifest    The manifest to persist.
	 *
	 * @return JSONResponse|null The 200 response, or null when the version is not found.
	 *
	 * @throws \Throwable When OpenRegister refuses or fails the write; saveManifest() answers it with a 500 and a correlation id.
	 *
	 * @spec openspec/specs/openbuild-rbac/spec.md
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function writeVersionManifest(string $versionUuid, array $manifest): ?JSONResponse {
		$versionEntity = $this->objectService->find(
			id: $versionUuid,
			options: new ObjectFindOptions(
				register: 'buildiq',
				schema: ApplicationVersionServiceInterface::APPLICATION_VERSION_SCHEMA
			),
			_rbac: false
		);
		if ($versionEntity !== null) {
			$versionArray = ObjectRecord::toArray(object: $versionEntity);
			$versionArray['manifest'] = $manifest;
			$this->objectService->saveObject(
				object: $versionArray,
				options: new ObjectSaveOptions(target: new ObjectFindTarget(
						register: 'buildiq',
						schema: ApplicationVersionServiceInterface::APPLICATION_VERSION_SCHEMA
					)),
				_rbac: false
			);
			return new JSONResponse(data: ['status' => 'ok', 'target' => 'version'], statusCode: Http::STATUS_OK);
		}

		return null;
	}//end writeVersionManifest()

	/**
	 * Return why a manifest cannot be rendered, or null when its shape is sound.
	 *
	 * Deliberately the SAME two rules AppRepoParser::validateManifest() applies
	 * to an imported manifest.json — a string `version` and an array `pages`.
	 * Structural only: it says nothing about whether an individual page is
	 * well-formed, which is the renderer's business.
	 *
	 * @param array<string,mixed> $manifest The decoded manifest body.
	 *
	 * @return string|null Reason the manifest is unusable, or null when it is fine.
	 *
	 * @spec openspec/specs/openbuild-page-designer/spec.md
	 */
	private function manifestShapeError(array $manifest): ?string {
		if ($manifest === []) {
			return 'The manifest is an empty object; a virtual app manifest must declare version + pages.';
		}

		if (is_string($manifest['version'] ?? null) === false) {
			return 'The manifest is missing a string `version` property.';
		}

		if (is_array($manifest['pages'] ?? null) === false) {
			return 'The manifest is missing a `pages` array.';
		}

		return null;
	}//end manifestShapeError()

	/**
	 * Delegate to ManifestResolverService for versioned-manifest access.
	 *
	 * Performs the two-step lookup (Application → ApplicationVersion) and RBAC
	 * gate (REQ-OBVR-002 / REQ-OBVR-003). Both "unknown version" and
	 * "unauthorised caller" return identical 404 to prevent slug enumeration.
	 *
	 * @param string $slug The virtual-app slug from the URL.
	 * @param string $versionSlug The version slug from `?_version=`.
	 *
	 * @return JSONResponse 200 with manifest, or 404 when not found / not authorised.
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-69
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-70
	 * @spec openspec/changes/app-delta-override/tasks.md#task-4.3
	 */
	private function resolveVersionedManifestResponse(string $slug, string $versionSlug): JSONResponse {
		$caller = $this->userSession->getUser();
		$manifest = $this->manifestResolver->resolveServed(
			appSlug: $slug,
			versionSlug: $versionSlug,
			caller: $caller
		);

		if ($manifest === null) {
			return new JSONResponse(
				data: ['status' => Http::STATUS_NOT_FOUND, 'message' => 'Version not found'],
				statusCode: Http::STATUS_NOT_FOUND
			);
		}

		// Group-scoped runtime access (spec runtime-group-scoped-access REQ-2):
		// same server-side filter as the production path. Non-production
		// access already required an owner/editor role (checkNonProductionAccess
		// in ManifestResolverService::resolve()), so this is a no-op for the
		// only callers who can reach this branch today — kept for symmetry and
		// so a future loosening of the version-access gate does not silently
		// skip permission filtering.
		$resolved = $this->resolveApplicationBySlug(slug: $slug);
		if (is_array($resolved) === true) {
			[, $applicationArray] = $resolved;
			// Same name projection as the production path: without it a
			// `?_version=` preview titled its browser tab with the raw slug.
			$authoritativeName = (string)($applicationArray['name'] ?? '');
			if ($authoritativeName !== '') {
				$manifest['name'] = $authoritativeName;
			}

			$manifest = $this->manifestResolver->filterManifestForCaller(
				manifest: $manifest,
				application: $applicationArray,
				caller: $caller
			);
			$manifest = $this->injectPermissionsSignal(
				manifest: $manifest,
				applicationArray: $applicationArray,
				caller: $caller
			);
		}

		return new JSONResponse(data: $manifest, statusCode: Http::STATUS_OK);
	}//end resolveVersionedManifestResponse()

	/**
	 * Return two manifest blobs side-by-side so the client diff component
	 * can render without a second round-trip (REQ-OBV-005, chain spec #6).
	 *
	 * Resolves `{slug}` to an Application via the BuiltAppRoute index,
	 * accepts the literal string `draft` for either `from`/`to` to mean
	 * "the current draft manifest on the Application", otherwise looks
	 * up both referenced ApplicationVersion rows. Returns a shape of
	 * `{ from: { manifest, version, publishedAt }, to: { manifest,
	 * version, publishedAt } }`. Per ADR-032 this is thin glue
	 * (~30 LOC of logic); no service class.
	 *
	 * @param string $slug The virtual-app slug from the URL
	 * @param string $from ApplicationVersion UUID or the literal `draft`
	 * @param string $to ApplicationVersion UUID or the literal `draft`
	 *
	 * @return JSONResponse Both blobs on 200, or a 404 envelope on miss
	 *
	 * IDOR-safe: slug → BuiltAppRoute lookup enforces org scope via OR's
	 * standard multitenancy (RegisterMapper::find + ObjectService::searchObjects),
	 * and the resolveVersionBlob() check on `applicationUuid` rejects snapshots
	 * that do not belong to this Application. Mirrors getManifest()'s pattern.
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-58
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function diffVersions(string $slug, string $from, string $to): JSONResponse {
		if ($this->userSession->getUser() === null) {
			return $this->errorResponse(code: 'unauthenticated', status: Http::STATUS_UNAUTHORIZED);
		}

		try {
			// Same lookup as getManifest(), including the fallback for apps
			// without a route index entry. This used to repeat the route-only
			// lookup, so the Diff tab 404'd for every app without one.
			// RBAC enforcement (C5 / REQ-OBRBAC-002): the same gate as getManifest().
			// Both `from` and `to` blobs come from this Application, so a single
			// gate on the resolved Application is sufficient.
			$resolved = $this->resolvePermittedApplication(slug: $slug);
			if ($resolved instanceof JSONResponse) {
				return $resolved;
			}

			[, $applicationArray, $applicationUuid] = $resolved;

			$fromBlob = $this->resolveVersionBlob(token: $from, application: $applicationArray, applicationUuid: $applicationUuid);
			if ($fromBlob === null) {
				return new JSONResponse(
					data: ['error' => 'not_found', 'message' => 'from version not found: ' . $from],
					statusCode: Http::STATUS_NOT_FOUND
				);
			}

			$toBlob = $this->resolveVersionBlob(token: $to, application: $applicationArray, applicationUuid: $applicationUuid);
			if ($toBlob === null) {
				return new JSONResponse(
					data: ['error' => 'not_found', 'message' => 'to version not found: ' . $to],
					statusCode: Http::STATUS_NOT_FOUND
				);
			}

			return new JSONResponse(
				data: ['from' => $fromBlob, 'to' => $toBlob],
				statusCode: Http::STATUS_OK
			);
		} catch (\Throwable $e) {
			$this->logger->error('Buildiq: diffVersions failed for slug ' . $slug . ': ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse(
				data: ['error' => 'internal_error', 'message' => 'Failed to resolve diff'],
				statusCode: Http::STATUS_INTERNAL_SERVER_ERROR
			);
		}//end try
	}//end diffVersions()

	/**
	 * Resolve a slug to its Application and run the role gate on it.
	 *
	 * Deny-by-default before any manifest data leaves the server (ADR-005,
	 * ADR-022 §Exceptions(1)): the 404 of an unknown slug, or the fixed 403
	 * envelope when the caller has no role intersection and is not exercising
	 * the audited admin bypass declared in REQ-OBRBAC-006.
	 *
	 * @param string $slug The virtual-app slug from the URL
	 *
	 * @return JSONResponse|array{0: mixed, 1: array<string, mixed>, 2: string} The refusal, or the resolved tuple
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-45
	 */
	private function resolvePermittedApplication(string $slug): JSONResponse|array {
		$resolved = $this->resolveApplicationBySlug(slug: $slug);
		if ($resolved instanceof JSONResponse) {
			return $resolved;
		}

		[$application, $applicationArray] = $resolved;
		$applicationEntity = null;
		if ($application instanceof ObjectEntity) {
			$applicationEntity = $application;
		}

		$denial = $this->requirePermission(application: $applicationEntity, applicationArray: $applicationArray, slug: $slug);
		return ($denial ?? $resolved);
	}//end resolvePermittedApplication()

	/**
	 * Resolve a `from`/`to` token to a `{ manifest, version, publishedAt }` blob.
	 *
	 * The literal string `draft` returns the Application's current draft
	 * fields. Any other value is treated as an ApplicationVersion UUID
	 * and looked up via OR's ObjectService. Returns null on miss so the
	 * caller can surface 404.
	 *
	 * @param string $token Token (`draft` or UUID).
	 * @param array<string, mixed> $application Normalised Application data.
	 * @param string $applicationUuid Parent Application UUID for scoping.
	 *
	 * @return array<string, mixed>|null Blob or null if the version is missing.
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-58
	 * @spec openspec/changes/app-delta-override/tasks.md#task-4.2
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function resolveVersionBlob(string $token, array $application, string $applicationUuid): ?array {
		if ($token === 'draft') {
			return $this->draftBlob(application: $application, applicationUuid: $applicationUuid);
		}

		// AN EMPTY TOKEN IS A MISS, NOT A LOOKUP.
		//
		// `GET .../versions/diff?from=&to=` arrives here with `''`. Asking the
		// object store to find the object whose id is the empty string is not a
		// question with an answer; it just throws further down. Answer it here,
		// where it is still a 404 about a version the caller named badly.
		if ($token === '') {
			return null;
		}

		$versionArray = $this->ownedVersion(token: $token, applicationUuid: $applicationUuid);
		if ($versionArray === null) {
			return null;
		}

		return $this->versionBlob(versionArray: $versionArray);
	}//end resolveVersionBlob()

	/**
	 * The ApplicationVersion a non-empty token names, when it belongs to this Application.
	 *
	 * @param string $token           The version UUID.
	 * @param string $applicationUuid Parent Application UUID for scoping.
	 *
	 * @return array<string, mixed>|null The version, or null when it is missing or another Application's.
	 *
	 * @spec openspec/changes/app-delta-override/tasks.md#task-4.2
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function ownedVersion(string $token, string $applicationUuid): ?array {
		$version = $this->resolvedVersion(token: $token, applicationUuid: $applicationUuid);

		if ($version === null) {
			return null;
		}

		$versionArray = ObjectRecord::toArray(object: $version);

		// Scope enforcement: a version of another Application is a miss. The
		// old check read `applicationUuid`, a field no ApplicationVersion has,
		// so every real version was a miss.
		if ($this->versionParentUuid(version: $versionArray) !== $applicationUuid) {
			return null;
		}

		return $versionArray;
	}//end ownedVersion()

	/**
	 * The ApplicationVersion a token resolves to, or null when the lookup fails (logged).
	 *
	 * @param string $token           The version UUID.
	 * @param string $applicationUuid Parent Application UUID for scoping.
	 *
	 * @return mixed The version, or null.
	 *
	 * @spec openspec/changes/app-delta-override/tasks.md#task-4.2
	 */
	private function resolvedVersion(string $token, string $applicationUuid): mixed {
		// `ObjectService::find()` THROWS when the object is absent — it does not
		// return null. This method's own docblock says "Returns null on miss so
		// the caller can surface 404", and diffVersions() duly has two
		// `if (...Blob === null) return 404` branches — and NEITHER COULD EVER
		// BE TAKEN. The throw went straight past them into diffVersions()'s
		// outer `catch (Throwable)`, which answers 500 `internal_error` and logs
		// "Buildiq: diffVersions failed for slug hello-world: Object not found
		// in magic table".
		//
		// This is the eighth instance of the family PR #159 fixed ("seven 404
		// branches were unreachable — the lookup threw first"). It was not among
		// those seven because gate-49 only flags an untranslated lookup OUTSIDE
		// a try/catch, and this one sits inside diffVersions()'s. Being inside a
		// catch does not make it correct: it converts a precise 404 naming the
		// missing version into an opaque 500, on a #[NoAdminRequired] endpoint.
		//
		// Translated at the lookup, with the cause logged, so the null the
		// signature has always promised is actually reachable.
		try {
			$version = $this->lookupVersionForDiff(token: $token, applicationUuid: $applicationUuid);
		} catch (\Throwable $e) {
			$this->logger->debug(
				'Buildiq: diff token {token} did not resolve to an ApplicationVersion: {message}',
				['token' => $token, 'message' => $e->getMessage(), 'exception' => $e]
			);
			return null;
		}//end try

		return $version;
	}//end resolvedVersion()

	/**
	 * One stored version as a diff side.
	 *
	 * @param array<string, mixed> $versionArray The ApplicationVersion.
	 *
	 * @return array<string, mixed> The blob.
	 *
	 * @spec openspec/changes/app-delta-override/tasks.md#task-4.2
	 */
	private function versionBlob(array $versionArray): array {
		// A delta-mode version is diffed as the manifest it serves, merged over
		// its base; its baseRef and manifestDelta never leave the server.
		$semver = ($versionArray['semver'] ?? ($versionArray['version'] ?? null));
		return [
			'manifest' => ($this->manifestResolver->servedManifest(version: $versionArray, caller: $this->userSession->getUser())
				?? ($versionArray['manifest'] ?? null)),
			'version' => $semver,
			'semver' => $semver,
			'name' => ($versionArray['name'] ?? ($versionArray['slug'] ?? null)),
			'publishedAt' => ($versionArray['publishedAt'] ?? null),
		];
	}//end versionBlob()

	/**
	 * The `draft` diff side: the legacy application-level manifest, or else
	 * the production version's manifest (the manifest lives on the version).
	 *
	 * @param array<string, mixed> $application Normalised Application data.
	 * @param string $applicationUuid Parent Application UUID for scoping.
	 *
	 * @return array<string, mixed> The blob.
	 *
	 * @spec openspec/specs/openbuild-version-snapshots/spec.md
	 */
	private function draftBlob(array $application, string $applicationUuid): array {
		$manifest = ($application['manifest'] ?? null);
		$productionUuid = ($application['productionVersion'] ?? '');
		if ($manifest === null && is_string($productionUuid) === true && $productionUuid !== '' && $productionUuid !== 'draft') {
			$production = $this->resolveVersionBlob(token: $productionUuid, application: $application, applicationUuid: $applicationUuid);
			$manifest = ($production['manifest'] ?? null);
		}

		return [
			'manifest' => $manifest,
			'version' => ($application['version'] ?? null),
			'publishedAt' => null,
		];
	}//end draftBlob()

	/**
	 * Look a diff ref up: by object id first, then as a version slug.
	 *
	 * @param string $token The ref.
	 * @param string $applicationUuid Parent Application UUID.
	 *
	 * @return mixed The version object, or null.
	 *
	 * @throws \OCP\DB\Exception When the slug search itself fails.
	 *
	 * @spec openspec/specs/openbuild-version-snapshots/spec.md
	 */
	private function lookupVersionForDiff(string $token, string $applicationUuid): mixed {
		try {
			$version = $this->objectService->find(
				id: $token,
				options: new ObjectFindOptions(
					register: 'buildiq',
					schema: ApplicationVersionServiceInterface::APPLICATION_VERSION_SCHEMA
				)
			);
		} catch (Throwable $e) {
			$version = null;
		}

		if ($version !== null) {
			return $version;
		}

		// The spec's canonical ref is the version slug (`development`).
		return $this->findVersionBySlugForDiff(slug: $token, applicationUuid: $applicationUuid);
	}//end lookupVersionForDiff()

	/**
	 * The parent Application UUID of a version (its `application` relation).
	 *
	 * @param array<string, mixed> $version Normalised version data.
	 *
	 * @return mixed The UUID, or null.
	 *
	 * @spec openspec/specs/openbuild-version-snapshots/spec.md
	 */
	private function versionParentUuid(array $version): mixed {
		$parent = ($version['application'] ?? ($version['applicationUuid'] ?? null));
		if (is_array($parent) === true) {
			return ($parent['id'] ?? ($parent['uuid'] ?? null));
		}

		return $parent;
	}//end versionParentUuid()

	/**
	 * Find one of this Application's versions by its slug.
	 *
	 * @param string $slug The version slug (for example `development`)
	 * @param string $applicationUuid The parent Application UUID
	 *
	 * @return mixed The version object, or null when the app has no such version
	 *
	 * @throws \OCP\DB\Exception When the register, schema or object search fails.
	 *
	 * @spec openspec/specs/openbuild-version-snapshots/spec.md
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function findVersionBySlugForDiff(string $slug, string $applicationUuid): mixed {
		$registerId = $this->registerMapper->find(ApplicationVersionServiceInterface::REGISTER_SLUG, _multitenancy: false)->getId();
		$schemaId = $this->schemaMapper->find(ApplicationVersionServiceInterface::APPLICATION_VERSION_SCHEMA, _multitenancy: false)->getId();

		$results = $this->objectService->searchObjects(
			query: [
				'@self' => [
					'register' => $registerId,
					'schema' => $schemaId,
				],
				'application' => $applicationUuid,
				'slug' => $slug,
			]
		);

		foreach ((array)$results as $result) {
			if ((ObjectRecord::toArray(object: $result)['slug'] ?? null) === $slug) {
				return $result;
			}
		}

		return null;
	}//end findVersionBySlugForDiff()

	/**
	 * Resolve a virtual-app slug to the Application object + array form + uuid.
	 *
	 * Returns either a `JSONResponse` (404 / 500) when resolution fails, or a
	 * tuple `[ObjectEntityInterface|array, array, string]` of (raw entity,
	 * normalised data, applicationUuid) for the happy path. Splitting this out
	 * keeps `getManifest` below PHPMD's 100-line method-length budget.
	 *
	 * Element 0 is whatever `ObjectServiceInterface::find()` returns, i.e. an
	 * `ObjectEntityInterface` (ADR-084). The callers that need the concrete
	 * `ObjectEntity` for an audit-trail write still narrow with `instanceof`.
	 *
	 * @param string $slug The virtual-app slug from the URL
	 *
	 * @return JSONResponse|array{0: ObjectEntityInterface|array<string, mixed>, 1: array<string, mixed>, 2: string}
	 *
	 * @throws \Throwable When OpenRegister fails the register or Application lookup; it propagates to the calling action.
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-50
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function resolveApplicationBySlug(string $slug): JSONResponse|array {
		$ids = $this->routeLookupIds();
		if ($ids instanceof JSONResponse) {
			return $ids;
		}

		// Step 1 — resolve slug → applicationUuid via the BuiltAppRoute index,
		// or the Application itself when the app has no index entry.
		$route = $this->findRouteForSlug(slug: $slug, registerId: $ids['registerId'], routeSchema: $ids['routeSchema']);
		if ($route instanceof JSONResponse) {
			return $route;
		}

		$applicationUuid = ($route['applicationUuid'] ?? null);
		if ($applicationUuid === null) {
			$this->logger->warning('Buildiq: BuiltAppRoute for slug ' . $slug . ' is missing applicationUuid');
			return $this->inconsistentState(message: 'Route exists but has no applicationUuid');
		}

		// Step 2 — load the Application object.
		$application = $this->objectService->find(
			id: $applicationUuid,
			options: new ObjectFindOptions(register: 'buildiq', schema: 'built-app')
		);
		if ($application === null) {
			$this->logger->warning('Buildiq: Application ' . $applicationUuid . ' (for slug ' . $slug . ') not found');
			return $this->inconsistentState(message: 'Route points to an Application that does not exist');
		}

		$applicationArray = ObjectRecord::toArray(object: $application);

		// Organisation scope before any role: another organisation's scoped app
		// answers exactly as an unknown slug does (REQ-BQOS-002).
		if ($this->visibleToOrganisation(application: $applicationArray) === false) {
			return new JSONResponse(
				data: ['error' => 'not_found', 'message' => 'No virtual app found for slug ' . $slug],
				statusCode: Http::STATUS_NOT_FOUND
			);
		}

		return [$application, $applicationArray, (string)$applicationUuid];
	}//end resolveApplicationBySlug()

	/**
	 * The numeric register and route-schema ids a BuiltAppRoute lookup needs.
	 *
	 * OR's searchObjects expects numeric IDs in @self; the slug-resolution shortcut isn't
	 * applied at this layer. _multitenancy=false bypasses the org filter on the LOOKUP
	 * only; object-level multitenancy is still enforced via searchObjects.
	 *
	 * Both find() calls THROW DoesNotExistException when the register or schema is
	 * absent. getManifest is #[NoAdminRequired], so an unprovisioned OpenRegister would
	 * otherwise answer with a framework 500 and a stack trace; translated here, cause logged.
	 *
	 * @return array{registerId: int, routeSchema: int}|JSONResponse The ids, or the 500
	 */
	private function routeLookupIds(): array|JSONResponse {
		try {
			return [
				'registerId' => $this->registerMapper->find(ApplicationVersionServiceInterface::REGISTER_SLUG, _multitenancy: false)->getId(),
				'routeSchema' => $this->schemaMapper->find('built-app-route', _multitenancy: false)->getId(),
			];
		} catch (Throwable $e) {
			return $this->registerUnavailable(error: $e);
		}
	}//end routeLookupIds()

	/**
	 * The 500 answer for a Buildiq register or schema that cannot be resolved; the cause is logged.
	 *
	 * @param Throwable $error The lookup failure.
	 *
	 * @return JSONResponse
	 */
	private function registerUnavailable(Throwable $error): JSONResponse {
		$this->logger->error(
			'Buildiq: could not resolve the buildiq register / built-app-route schema: {message}',
			['message' => $error->getMessage(), 'exception' => $error]
		);

		return new JSONResponse(
			data: ['error' => 'internal_error', 'message' => 'The Buildiq register is not available.'],
			statusCode: Http::STATUS_INTERNAL_SERVER_ERROR
		);
	}//end registerUnavailable()

	/**
	 * The 500 answer for a route index that disagrees with the Applications.
	 *
	 * @param string $message What is inconsistent.
	 *
	 * @return JSONResponse
	 */
	private function inconsistentState(string $message): JSONResponse {
		return new JSONResponse(
			data: ['error' => 'inconsistent_state', 'message' => $message],
			statusCode: Http::STATUS_INTERNAL_SERVER_ERROR
		);
	}//end inconsistentState()

	/**
	 * The organisation scope an installed app starts with, as a payload fragment.
	 *
	 * The same default as an app made in the wizard: "This organisation only"
	 * while multitenancy is on, held by the installer's active organisation,
	 * which OpenRegister stamps on save (REQ-BQOS-005). Without the guard the
	 * scope stays absent, which means all organisations.
	 *
	 * @return array<string, string> `['organisationScope' => ...]`, or [] without a guard.
	 *
	 * @spec openspec/changes/archive/2026-12-05-operate-organisation-scoped-apps/specs/organisation-scoped-apps/spec.md#requirement-installs-land-in-the-installer-s-organisation-req-bqos-005
	 */
	private function newAppScope(): array {
		if ($this->organisationGuard === null) {
			return [];
		}

		return ['organisationScope' => $this->organisationGuard->defaultScope()];
	}//end newAppScope()

	/**
	 * Whether the caller may see the Application at all, by its organisation scope.
	 *
	 * A shared app passes without a lookup; a scoped one needs the guard to admit
	 * the caller, and a missing guard fails closed.
	 *
	 * @param array<string, mixed> $application The Application.
	 *
	 * @return bool True when the app is visible to the caller.
	 *
	 * @spec openspec/changes/archive/2026-12-05-operate-organisation-scoped-apps/specs/organisation-scoped-apps/spec.md#requirement-a-scoped-app-is-invisible-to-other-organisations-req-bqos-002
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) AppOrganisationGuard::isShared() is a pure scope check with no collaborators.
	 */
	private function visibleToOrganisation(array $application): bool {
		if (AppOrganisationGuard::isShared(application: $application) === true) {
			return true;
		}

		return $this->organisationGuard?->canSee(application: $application, user: $this->userSession->getUser()) === true;
	}//end visibleToOrganisation()

	/**
	 * The BuiltAppRoute entry for a slug, or a stand-in built from the Application.
	 *
	 * Apps installed by the seed, a template or GitHub do not always get a
	 * route index entry, and the Manifest and Diff tabs 404'd for every such
	 * app (Hello World included). The Application itself carries the slug, so
	 * it is looked up there. RBAC still applies in the callers.
	 *
	 * @param string $slug The virtual-app slug
	 * @param mixed $registerId The buildiq register id
	 * @param mixed $routeSchema The built-app-route schema id
	 *
	 * @return array<string, mixed>|JSONResponse The route data, or a 404
	 *
	 * @spec openspec/specs/openbuild-runtime/spec.md
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function findRouteForSlug(string $slug, mixed $registerId, mixed $routeSchema): array|JSONResponse {
		$routeResults = $this->objectService->searchObjects(
			query: [
				'@self' => [
					'register' => $registerId,
					'schema' => $routeSchema,
				],
				'slug' => $slug,
			]
		);

		if (empty($routeResults) === false) {
			// FindAll renders entities; result entries may be ObjectEntity or arrays.
			$routes = array_map(static fn (mixed $route): array => ObjectRecord::toArray(object: $route), array_values($routeResults));
			if (count($routes) === 1) {
				return $routes[0];
			}

			// More than one route for the slug: an app with this slug was removed
			// without its route (its Application deleted in OpenRegister directly)
			// and a new one took the slug. The Application that carries the slug
			// now decides; the first route alone pointed at the removed app and
			// every manifest read answered 500.
			$liveUuid = $this->findApplicationUuidBySlug(slug: $slug, registerId: $registerId);
			foreach ($routes as $route) {
				if ($liveUuid !== null && ($route['applicationUuid'] ?? null) === $liveUuid) {
					return $route;
				}
			}

			if ($liveUuid !== null) {
				return ['applicationUuid' => $liveUuid];
			}

			return $routes[0];
		}

		$applicationUuid = $this->findApplicationUuidBySlug(slug: $slug, registerId: $registerId);
		if ($applicationUuid === null) {
			$this->logger->debug('Buildiq: no BuiltAppRoute or Application found for slug=' . $slug);
			return new JSONResponse(
				data: ['error' => 'not_found', 'message' => 'No virtual app found for slug ' . $slug],
				statusCode: Http::STATUS_NOT_FOUND
			);
		}

		return ['applicationUuid' => $applicationUuid];
	}//end findRouteForSlug()

	/**
	 * Find an Application's UUID by its slug, without the route index.
	 *
	 * @param string $slug The virtual-app slug
	 * @param mixed $registerId The buildiq register id
	 *
	 * @return string|null The Application UUID, or null when no Application has this slug
	 *
	 * @spec openspec/specs/openbuild-runtime/spec.md
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function findApplicationUuidBySlug(string $slug, mixed $registerId): ?string {
		try {
			$appSchema = $this->schemaMapper->find(ApplicationVersionServiceInterface::APPLICATION_SCHEMA, _multitenancy: false)->getId();
		} catch (Throwable $e) {
			return null;
		}

		$results = $this->objectService->searchObjects(
			query: [
				'@self' => [
					'register' => $registerId,
					'schema' => $appSchema,
				],
				'slug' => $slug,
			]
		);

		foreach ((array)$results as $result) {
			$application = ObjectRecord::toArray(object: $result);
			if (($application['slug'] ?? null) !== $slug) {
				continue;
			}

			$uuid = ($application['id'] ?? $application['uuid'] ?? $application['@self']['id'] ?? null);
			if (is_string($uuid) === true && $uuid !== '') {
				return $uuid;
			}
		}

		return null;
	}//end findApplicationUuidBySlug()

	/**
	 * Every built-app Application in the buildiq register; the per-Application role filter is the authorization boundary.
	 *
	 * OR's multitenancy + RBAC still applies to the search itself.
	 *
	 * @return array<int|string,mixed> The raw search results, empty when the search returns no list.
	 *
	 * @throws \Throwable When the register, schema or object search fails; it propagates to the calling action.
	 */
	private function searchAllApplications(): array {
		$registerId = $this->registerMapper->find(ApplicationVersionServiceInterface::REGISTER_SLUG, _multitenancy: false)->getId();
		$appSchema = $this->schemaMapper->find('built-app', _multitenancy: false)->getId();

		$results = $this->objectService->searchObjects(query: ['@self' => ['register' => $registerId, 'schema' => $appSchema]]);

		if (is_array($results) === false) {
			return [];
		}

		return $results;
	}//end searchAllApplications()

	/**
	 * Record that the admin bypass shaped an Application list.
	 *
	 * @param string $actor The admin's UID.
	 * @param int    $count How many Applications the list returned.
	 *
	 * @return void
	 */
	private function logAdminBypassOnList(string $actor, int $count): void {
		$this->logger->info(
			'Buildiq: rbac.admin_bypass exercised on Application list',
			[
				'actor' => $actor,
				'event' => self::EVENT_ADMIN_BYPASS . '.list',
				'count' => $count,
				'timestamp' => (new DateTimeImmutable())->format(DateTimeInterface::ATOM),
			]
		);
	}//end logAdminBypassOnList()

	/**
	 * Return the list of Applications the caller has any role on.
	 *
	 * Closes the list-endpoint IDOR (REQ-OBRBAC-002 / REQ-OBR-007). OR's
	 * schema-level read rule is a coarse group ACL — not a row-level
	 * predicate on `permissions.owners ∪ editors ∪ viewers` — so the
	 * frontend cannot rely on OR's REST list endpoint without leaking
	 * every Application's permissions block and manifest to every
	 * authenticated user. This action fetches all Applications via OR
	 * and filters them server-side using the same role-derivation rule
	 * as `requirePermission`. Admin callers receive the full unfiltered
	 * list and a single audit event is recorded (REQ-OBRBAC-006).
	 *
	 * Output shape mirrors what `ApplicationEditor.vue` previously
	 * received from OR REST: a flat array of Application objects with
	 * `uuid`, `id`, `slug`, `name`, `status`, `version`, `manifest`,
	 * `permissions` — no OR envelope, no pagination metadata.
	 *
	 * @return JSONResponse The filtered Application list
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-46
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-47
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-48
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function listMine(): JSONResponse {
		try {
			$user = $this->userSession->getUser();
			if ($user === null) {
				return new JSONResponse(
					data: ['error' => 'forbidden', 'code' => 'buildiq.rbac.no_role'],
					statusCode: Http::STATUS_FORBIDDEN
				);
			}

			$results = $this->searchAllApplications();

			$userGroups = $this->permissionResolver->resolveUserGroups($user);
			$isAdmin = $this->groupManager->isInGroup($user->getUID(), self::ADMIN_GROUP);

			[$filtered, $adminBypassUsed] = $this->filterApplicationsByRole(
				results: $results,
				userGroups: $userGroups,
				isAdmin: $isAdmin
			);

			if ($adminBypassUsed === true) {
				$this->logAdminBypassOnList(actor: $user->getUID(), count: count($filtered));
			}

			$filtered = $this->attachProductionVersionDetail(applications: $filtered);

			return new JSONResponse(data: $filtered, statusCode: Http::STATUS_OK);
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: listMine failed: ' . $e->getMessage(),
				['exception' => $e]
			);
			return new JSONResponse(
				data: ['error' => 'internal_error', 'message' => 'Failed to load applications'],
				statusCode: Http::STATUS_INTERNAL_SERVER_ERROR
			);
		}//end try
	}//end listMine()

	/**
	 * Filter a raw OR result set to Applications the caller is authorised to see.
	 *
	 * Returns a two-element tuple: [filteredApps, adminBypassUsed].
	 *
	 * @param array<mixed> $results Raw OR search result entries.
	 * @param array<string> $userGroups Caller's group IDs.
	 * @param bool $isAdmin Whether the caller is in the Nextcloud admin group.
	 *
	 * @return array{0: array<array<string,mixed>>, 1: bool} [filtered list, adminBypassUsed].
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-48
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function filterApplicationsByRole(
		array $results,
		array $userGroups,
		bool $isAdmin,
	): array {
		$filtered = [];
		$adminBypassUsed = false;

		$caller = $this->userSession->getUser();
		if ($caller === null) {
			return [[], false];
		}

		foreach ($results as $entry) {
			$app = ObjectRecord::toArray(object: $entry);
			if ($app === []) {
				continue;
			}

			// Organisation scope before any role, admins included (REQ-BQOS-002).
			if ($this->visibleToOrganisation(application: $app) === false) {
				continue;
			}

			$access = $this->listAccess(app: $app, caller: ['user' => $caller, 'groups' => $userGroups]);
			if ($access !== null) {
				// L1: strip the internal permissions roster for callers who are
				// viewers-only (not owner/editor). Owners and editors need the
				// permissions block to manage the app; viewers do not.
				if ($access === 'read') {
					unset($app['permissions']);
				}

				$filtered[] = $app;
				continue;
			}

			if ($isAdmin === true) {
				$filtered[] = $app;
				$adminBypassUsed = true;
			}
		}//end foreach

		return [$filtered, $adminBypassUsed];
	}//end filterApplicationsByRole()

	/**
	 * How the caller may see an Application in the list: `write` (owner or editor), `read` (viewer) or null.
	 *
	 * @param array<string,mixed> $app    The Application object.
	 * @param array<string,mixed> $caller `user` (the session user) and `groups` (their group ids).
	 *
	 * @return string|null `write`, `read`, or null when no role matches
	 */
	private function listAccess(array $app, array $caller): ?string {
		if ($this->holdsRole(app: $app, caller: $caller + ['roles' => ['owners', 'editors']]) === true) {
			return 'write';
		}

		if ($this->holdsRole(app: $app, caller: $caller + ['roles' => ['viewers']]) === true) {
			return 'read';
		}

		return null;
	}//end listAccess()

	/**
	 * Whether the caller holds any of the roles on the Application, without the admin bypass.
	 *
	 * @param array<string,mixed> $app    The Application object.
	 * @param array<string,mixed> $caller `user` (the session user), `groups` (their group ids) and `roles` (buckets to match, such as owners).
	 *
	 * @return bool
	 */
	private function holdsRole(array $app, array $caller): bool {
		return $this->permissionResolver->matchesCaller(
			permissions: ($app['permissions'] ?? []),
			caller: $caller['user'],
			userGroups: $caller['groups'],
			allowAdminBypass: false,
			roles: $caller['roles']
		);
	}//end holdsRole()

	/**
	 * Attach the resolved production ApplicationVersion to each listed Application.
	 *
	 * WHY THIS EXISTS
	 * ---------------
	 * `productionVersion` on an Application is a UUID *string* (the versioned
	 * model, ADR-002). Every detail-side consumer treats it that way and looks
	 * the UUID up in a separately-fetched versions list —
	 * `ApplicationDetailHeader.productionVersionUuid`,
	 * `ApplicationDetailDashboard`, `ApplicationVersionsTab`,
	 * `promoteVersionDefaults`, `useApplicationVersion`.
	 *
	 * The LIST view has no such list to resolve against, and `ApplicationCard.vue`
	 * bailed unless `productionVersion` was already an object. It never is on this
	 * endpoint, so `statusKey` fell through to `'draft'` and `productionSemver` to
	 * `'—'` for EVERY card, whatever the app's real state — measured on the e2e
	 * instance, where `hello-world` renders "Draft / Version —" while its
	 * production ApplicationVersion is `{status: 'published', semver: '1.0.0'}`.
	 * That made REQ-OBR-007b ("newly published Application shows published badge")
	 * unsatisfiable from the list.
	 *
	 * `productionVersion` is deliberately LEFT ALONE — changing it to an object
	 * would break every string consumer named above. The resolved record is added
	 * alongside it as `productionVersionDetail`, and only the fields a card needs
	 * are projected: the full version row carries the whole manifest blob, which
	 * would bloat a list response enormously for data no card reads.
	 *
	 * One extra query total, not one per row: every ApplicationVersion is fetched
	 * once and indexed by UUID. This mirrors
	 * {@see ApplicationVersionsController::index()}, which fetches all rows and
	 * filters client-side for the same reason (OR's `searchObjects` does not
	 * reliably filter by relation-string equality on the `application` field).
	 *
	 * @param array<array<string,mixed>> $applications Applications the caller may see.
	 *
	 * @return array<array<string,mixed>> The same list, each entry gaining
	 *                                    `productionVersionDetail` when its
	 *                                    production version resolves.
	 *
	 * @spec openspec/specs/openbuild-runtime/spec.md#req-obr-007b
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function attachProductionVersionDetail(array $applications): array {
		// Nothing to resolve — skip the query entirely.
		$wanted = $this->wantedProductionVersions(applications: $applications);
		if ($wanted === []) {
			return $applications;
		}

		$rows = $this->allVersionRows();
		if ($rows === null) {
			return $applications;
		}

		return $this->withVersionDetail(
			applications: $applications,
			byUuid: $this->indexVersionCards(rows: $rows, wanted: $wanted)
		);
	}//end attachProductionVersionDetail()

	/**
	 * The production version uuids the Applications reference, as a set.
	 *
	 * @param array<array<string,mixed>> $applications The Applications.
	 *
	 * @return array<string,true>
	 *
	 * @spec openspec/specs/openbuild-runtime/spec.md#req-obr-007b
	 */
	private function wantedProductionVersions(array $applications): array {
		$wanted = [];
		foreach ($applications as $app) {
			$uuid = ($app['productionVersion'] ?? null);
			if (is_string($uuid) === true && $uuid !== '' && $uuid !== 'draft') {
				$wanted[$uuid] = true;
			}
		}

		return $wanted;
	}//end wantedProductionVersions()

	/**
	 * Every ApplicationVersion row, or null when they cannot be read (logged).
	 *
	 * @return array<mixed>|null
	 *
	 * @spec openspec/specs/openbuild-runtime/spec.md#req-obr-007b
	 */
	private function allVersionRows(): array|null {
		try {
			$registerId = $this->registerMapper->find(
				ApplicationVersionServiceInterface::REGISTER_SLUG,
				_multitenancy: false
			)->getId();
			$schemaId = $this->schemaMapper->find(
				ApplicationVersionServiceInterface::APPLICATION_VERSION_SCHEMA,
				_multitenancy: false
			)->getId();

			$rows = $this->objectService->searchObjects(
				query: [
					'@self' => [
						'register' => $registerId,
						'schema' => $schemaId,
					],
				]
			);
		} catch (Throwable $e) {
			// Fail SOFT and SAY SO: the list is still perfectly usable without
			// the badge detail, but a silent catch here would recreate exactly
			// the defect this method fixes — a card quietly showing "Draft"
			// because the data never arrived.
			$this->logger->warning(
				'Buildiq: could not resolve productionVersion detail for the application list; '
				. 'cards will fall back to their placeholder status/version: ' . $e->getMessage(),
				['exception' => $e]
			);
			return null;
		}//end try

		if (is_array($rows) === false) {
			return null;
		}

		return $rows;
	}//end allVersionRows()

	/**
	 * The card fields of the wanted versions, by uuid.
	 *
	 * @param array<mixed>       $rows   The ApplicationVersion rows.
	 * @param array<string,true> $wanted The wanted version uuids.
	 *
	 * @return array<string,array<string,mixed>>
	 *
	 * @spec openspec/specs/openbuild-runtime/spec.md#req-obr-007b
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function indexVersionCards(array $rows, array $wanted): array {
		$byUuid = [];
		foreach ($rows as $row) {
			$version = ObjectRecord::toArray(object: $row);
			if ($version === []) {
				continue;
			}

			$uuid = (string)($version['id'] ?? $version['uuid'] ?? '');
			if ($uuid === '' || isset($wanted[$uuid]) === false) {
				continue;
			}

			$byUuid[$uuid] = [
				'uuid' => $uuid,
				'slug' => ($version['slug'] ?? null),
				'name' => ($version['name'] ?? null),
				'semver' => ($version['semver'] ?? null),
				'status' => ($version['status'] ?? null),
			];
		}

		return $byUuid;
	}//end indexVersionCards()

	/**
	 * Add `productionVersionDetail` to each Application whose production version resolved.
	 *
	 * @param array<array<string,mixed>>        $applications The Applications.
	 * @param array<string,array<string,mixed>> $byUuid       The version cards by uuid.
	 *
	 * @return array<array<string,mixed>>
	 *
	 * @spec openspec/specs/openbuild-runtime/spec.md#req-obr-007b
	 */
	private function withVersionDetail(array $applications, array $byUuid): array {
		foreach ($applications as $index => $app) {
			$uuid = ($app['productionVersion'] ?? null);
			if (is_string($uuid) === true && isset($byUuid[$uuid]) === true) {
				$applications[$index]['productionVersionDetail'] = $byUuid[$uuid];
			}
		}

		return $applications;
	}//end withVersionDetail()

	/**
	 * Project a read-only owner flag onto the manifest's `runtime.user` context.
	 *
	 * Computes `runtime.user.isOwner` via {@see PermissionResolver::matchesCaller()}
	 * against the Application's `permissions.owners` bucket ONLY — the same
	 * grammar and bucket used elsewhere in this controller, no new permission
	 * model. `allowAdminBypass` is deliberately `false`: per design.md
	 * Decision D3 there is NO Nextcloud super-admin fallback for the
	 * admin-settings gate — super-admin and app-owner are different sets, and
	 * a caller who reached this method via the existing admin-bypass RBAC
	 * read-gate (see {@see requirePermission()}) must still resolve to
	 * `isOwner = false` unless they are also literally in `permissions.owners`.
	 *
	 * Additive-only: any existing `runtime`/`runtime.user` fields on the
	 * manifest are preserved untouched; only the `isOwner` key is set/overwritten.
	 * Degrades to `isOwner = false` (never fatals) when the caller is null or
	 * the Application context / its `permissions` block is absent or malformed —
	 * e.g. the legacy un-versioned fallback path that has no Application record.
	 *
	 * @param array<string, mixed> $manifest The resolved manifest payload (mutated copy is returned).
	 * @param array<string, mixed>|null $applicationArray The normalised Application data (source of
	 *                                                    `permissions`), or null when no Application
	 *                                                    context is available.
	 * @param IUser|null $caller The authenticated caller, or null for an
	 *                           unauthenticated request.
	 *
	 * @return array<string, mixed> The manifest with `runtime.user.isOwner` set (boolean).
	 *
	 * @spec openspec/changes/archive/2026-11-25-openbuild-admin-settings-abstraction/tasks.md#task-4.1
	 */
	private function injectOwnerSignal(array $manifest, ?array $applicationArray, ?IUser $caller): array {
		$isOwner = false;

		if ($caller !== null && $applicationArray !== null) {
			$permissions = ($applicationArray['permissions'] ?? []);
			if (is_array($permissions) === true) {
				$isOwner = $this->permissionResolver->matchesCaller(
					permissions: $permissions,
					caller: $caller,
					userGroups: $this->permissionResolver->resolveUserGroups($caller),
					allowAdminBypass: false,
					roles: ['owners']
				);
			}
		}

		return $this->withRuntimeUser(manifest: $manifest, fields: ['isOwner' => $isOwner]);
	}//end injectOwnerSignal()

	/**
	 * Project the caller's `permissions` array onto `runtime.user.permissions`
	 * (spec `runtime-group-scoped-access` REQ-1) — the ready-to-use set the
	 * runtime host forwards to `CnAppRoot`'s `permissions` prop.
	 *
	 * Additive-only, same pattern as {@see injectOwnerSignal()}: any existing
	 * `runtime`/`runtime.user` fields (including the `isOwner` just set) are
	 * preserved; only `permissions` is set/overwritten. Delegates the actual
	 * computation to {@see ManifestResolverService::resolveCallerPermissionsForDisplay()}
	 * so the client-mirror set and the server's own authoritative filter
	 * ({@see \OCA\Buildiq\Service\ManifestResolverService::filterManifestForCaller()})
	 * are derived from the exact same admin/write-role/group logic — they
	 * cannot drift apart into two different permission grammars.
	 *
	 * @param array<string, mixed> $manifest The manifest payload (mutated copy is returned).
	 * @param array<string, mixed> $applicationArray The normalised Application data.
	 * @param IUser|null $caller The authenticated caller, or null.
	 *
	 * @return array<string, mixed> The manifest with `runtime.user.permissions` set.
	 *
	 * @spec openspec/specs/openbuild-runtime/spec.md#requirement-the-runtime-must-inject-the-current-user-s-group-context
	 */
	private function injectPermissionsSignal(array $manifest, array $applicationArray, ?IUser $caller): array {
		$permissions = $this->manifestResolver->resolveCallerPermissionsForDisplay(
			application: $applicationArray,
			caller: $caller
		);

		return $this->withRuntimeUser(manifest: $manifest, fields: ['permissions' => $permissions]);
	}//end injectPermissionsSignal()

	/**
	 * Set fields on the manifest's `runtime.user` block, keeping everything else.
	 *
	 * Additive-only: a missing or non-array `runtime` / `runtime.user` starts
	 * empty, every other key stays where it is, and each field is overwritten
	 * in place or appended when new.
	 *
	 * @param array<string, mixed> $manifest The manifest payload (mutated copy is returned).
	 * @param array<string, mixed> $fields The `runtime.user` fields to set.
	 *
	 * @return array<string, mixed> The manifest with the fields set.
	 *
	 * @spec openspec/specs/openbuild-runtime/spec.md#requirement-the-runtime-must-inject-the-current-user-s-group-context
	 */
	private function withRuntimeUser(array $manifest, array $fields): array {
		$runtime = ($manifest['runtime'] ?? []);
		if (is_array($runtime) === false) {
			$runtime = [];
		}

		$runtimeUser = ($runtime['user'] ?? []);
		if (is_array($runtimeUser) === false) {
			$runtimeUser = [];
		}

		foreach ($fields as $key => $value) {
			$runtimeUser[$key] = $value;
		}

		$runtime['user'] = $runtimeUser;
		$manifest['runtime'] = $runtime;
		return $manifest;
	}//end withRuntimeUser()

	/**
	 * Enforce the per-Application RBAC permissions block.
	 *
	 * Computes the caller's group set and intersects with the Application's
	 * `permissions.owners ∪ permissions.editors ∪ permissions.viewers`.
	 * Returns null when the caller has any role, or a `JSONResponse` 403
	 * with the fixed `buildiq.rbac.no_role` error envelope otherwise.
	 *
	 * Admin bypass per design.md Decision 5: a caller in the Nextcloud
	 * `admin` group always passes; the bypass is recorded as a
	 * `rbac.admin_bypass` event in OR's per-object audit trail
	 * (REQ-OBRBAC-006) so it surfaces in REQ-OBRBAC-007's permission
	 * history panel. The bypass MUST stay narrow — controller-only,
	 * audited — to avoid becoming a hidden parallel auth pathway.
	 *
	 * @param ObjectEntity|null $application The Application entity (for audit-trail write)
	 * @param array<string, mixed> $applicationArray The Application data (for permission inspection)
	 * @param string $slug The slug used in the audit envelope
	 *
	 * @return JSONResponse|null Null on allow, 403 JSONResponse on deny
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-45
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-47
	 */
	private function requirePermission(
		?ObjectEntity $application,
		array $applicationArray,
		string $slug,
	): ?JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			// Unauthenticated callers should not reach a #[NoAdminRequired]
			// route — Nextcloud's framework rejects them earlier. Treat as
			// forbidden defensively (ADR-005 deny-by-default).
			return new JSONResponse(
				data: ['error' => 'forbidden', 'code' => 'buildiq.rbac.no_role'],
				statusCode: Http::STATUS_FORBIDDEN
			);
		}

		$userGroups = $this->permissionResolver->resolveUserGroups($user);
		$permissions = ($applicationArray['permissions'] ?? []);

		// Check all three roles (any role grants read access to the manifest).
		$hasRole = $this->permissionResolver->matchesCaller(
			permissions: $permissions,
			caller: $user,
			userGroups: $userGroups,
			allowAdminBypass: false,
			roles: ['owners', 'editors', 'viewers']
		);

		if ($hasRole === true) {
			return null;
		}

		if ($this->groupManager->isInGroup($user->getUID(), self::ADMIN_GROUP) === true) {
			$this->recordAdminBypass(application: $application, slug: $slug, actor: $user->getUID());
			return null;
		}

		return new JSONResponse(
			data: ['error' => 'forbidden', 'code' => 'buildiq.rbac.no_role'],
			statusCode: Http::STATUS_FORBIDDEN
		);
	}//end requirePermission()

	/**
	 * Record an admin-bypass event in OR's audit trail (REQ-OBRBAC-006).
	 *
	 * Writes a structured entry to OpenRegister's per-object audit trail
	 * via AuditTrailMapper so the bypass surfaces in REQ-OBRBAC-007's
	 * Permission history panel rather than being buried in the Nextcloud
	 * log. Falls back to the PSR logger when OR's audit mapper is
	 * unavailable (e.g. OR not loaded in a unit-test harness) so the
	 * controller never silently drops an audit event.
	 *
	 * @param ObjectEntity|null $application The Application entity bypassed
	 * @param string $slug The slug used in the audit envelope
	 * @param string $actor The bypassing user's UID
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-49
	 */
	private function recordAdminBypass(?ObjectEntity $application, string $slug, string $actor): void {
		$timestamp = (new DateTimeImmutable())->format(DateTimeInterface::ATOM);
		$context = [
			'event' => self::EVENT_ADMIN_BYPASS,
			'actor' => $actor,
			'slug' => $slug,
			'timestamp' => $timestamp,
		];

		if ($this->auditTrailMapper !== null && $application !== null) {
			try {
				$this->auditTrailMapper->recordObjectEvent(
					event: new ObjectAuditEvent(object: $application, action: self::EVENT_ADMIN_BYPASS, context: $context)
				);
				// Mirror to the PSR logger at info level so the bypass is
				// discoverable in operator-facing log streams as well — the
				// audit trail is the system of record, the PSR log is the
				// operational tap.
				$this->logger->info(
					'Buildiq: rbac.admin_bypass exercised',
					$context
				);
				return;
			} catch (Throwable $e) {
				// WF3: audit-trail write failure is a COMPLIANCE gap, not a
				// routine warning. Emit at CRITICAL so ops alerting picks it up.
				// Per REQ-OBRBAC-007 the OR audit trail is the system of record
				// for admin-bypass events; silent fallback defeats forensic review.
				$this->logger->critical(
					'Buildiq: failed to record admin bypass in OR audit trail — COMPLIANCE GAP; bypass event lost from system of record',
					array_merge($context, ['exception' => $e->getMessage()])
				);
			}//end try
		}//end if

		// Fallback path — audit mapper unavailable or no Application
		// entity (defensive). Emit to PSR logger at info level so the
		// event still surfaces somewhere reviewable.
		$this->logger->info(
			'Buildiq: rbac.admin_bypass exercised',
			$context
		);
	}//end recordAdminBypass()

	/**
	 * Clone an Application from a template.
	 *
	 * Reads the ApplicationTemplate identified by $templateSlug, creates a
	 * per-app `buildiq-{newSlug}` register, deep-copies its companion JSON
	 * schemas into that per-app register (REQ-OBTC-005 / hybrid register
	 * model), rewrites manifest schema refs to the new slug, and creates a
	 * new Application record in the shared `buildiq` register, tagged
	 * with the caller's UID (multi-user isolation).
	 *
	 * @param string $templateSlug The source template slug
	 *
	 * @return JSONResponse The new application's uuid + slug, or an error envelope
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-55
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-56
	 * @spec openspec/specs/template-catalogue-ui/spec.md
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 10, period: 3600)]
	public function createFromTemplate(string $templateSlug): JSONResponse {
		// 1. Auth + request validation.
		$admitted = $this->admitClone(refusal: 'Cloning an app from a template requires Nextcloud admin privileges.');
		if ($admitted instanceof JSONResponse) {
			return $admitted;
		}

		[$user, $name, $newSlug] = $admitted;
		$ownerUid = $user->getUID();

		// 2. Resolve shared register + schemas.
		$ctx = $this->resolveSharedContext();
		if ($ctx === null) {
			return $this->errorResponse(
				code: 'not_configured',
				detail: 'Buildiq register/schemas not initialised',
				status: Http::STATUS_SERVICE_UNAVAILABLE
			);
		}

		// 3. Lookup the local template, then delegate the clone to the shared
		// seam (also reused by the remote-template store install path).
		$template = $this->lookupOne(
			registerId: $ctx['register'],
			schemaId: $ctx['templateSchema'],
			slug: $templateSlug
		);
		if ($template === null) {
			return $this->errorResponse(
				code: 'template_not_found',
				detail: $templateSlug,
				status: Http::STATUS_NOT_FOUND
			);
		}

		// An optional description typed in the Use this template dialog
		// replaces the template's own; left empty, the new app keeps the
		// template's description (see persistApplication()).
		$description = trim((string)($this->request->getParams()['description'] ?? ''));
		if ($description !== '') {
			$template['description'] = $description;
		}

		$result = $this->installFromTemplateArray(
			install: new TemplateInstall(template: $template, name: $name, newSlug: $newSlug),
			ownerUid: $ownerUid
		);

		return new JSONResponse(data: $result['data'], statusCode: $result['status']);
	}//end createFromTemplate()

	/**
	 * Copy an app into a new one, owned by the caller (REQ-BQCP-001).
	 *
	 * The copy goes through the template seam without touching the template
	 * catalogue: the source's companion schemas and current manifest are
	 * captured in memory, de-namespaced exactly as "Save as template" does
	 * ({@see AppTemplateCapture}), and installed by installFromTemplateArray().
	 * So the copy gets its own register, its own namespaced schemas and
	 * rewritten references, and no records.
	 *
	 * Gates (REQ-BQCP-002), the same as cloning a template: a signed-in
	 * Nextcloud administrator (copying provisions a register), the
	 * from-template rate limit, and on top an owner or editor of the source
	 * app; a viewer is refused even when they are an administrator. A taken
	 * slug is the seam's 409.
	 *
	 * @param string $sourceSlug The source app's slug. Not `slug`: the JSON body's `slug` (the copy's) would override it.
	 *
	 * @return JSONResponse 201 with the new app; 400, 401, 403, 404 or 409 otherwise
	 *
	 * @spec openspec/changes/archive/2026-11-24-apps-copy-app-and-page/specs/copy-app-page-and-form/spec.md#requirement-a-maker-copies-an-app-req-bqcp-001
	 * @spec openspec/changes/archive/2026-11-24-apps-copy-app-and-page/specs/copy-app-page-and-form/spec.md#requirement-copying-an-app-has-the-gates-of-cloning-a-template-req-bqcp-002
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 10, period: 3600)]
	public function copy(string $sourceSlug): JSONResponse {
		$admitted = $this->admitClone(refusal: 'Copying an app requires Nextcloud admin privileges.');
		if ($admitted instanceof JSONResponse) {
			return $admitted;
		}

		[$user, $name, $newSlug] = $admitted;

		$resolved = $this->resolveApplicationBySlug(slug: $sourceSlug);
		if ($resolved instanceof JSONResponse) {
			return $resolved;
		}

		$application = $resolved[1];
		$canEdit = $this->permissionResolver->matchesCaller(
			permissions: ($application['permissions'] ?? []),
			caller: $user,
			userGroups: $this->permissionResolver->resolveUserGroups($user),
			allowAdminBypass: false,
			roles: ['owners', 'editors']
		);
		if ($canEdit === false) {
			return new JSONResponse(
				data: ['error' => 'forbidden', 'code' => 'buildiq.rbac.no_role'],
				statusCode: Http::STATUS_FORBIDDEN
			);
		}

		try {
			$template = $this->captureForCopy(application: $application);
		} catch (InvalidArgumentException $e) {
			return $this->errorResponse(code: 'copy_ambiguous_schemas', detail: $e->getMessage(), status: Http::STATUS_CONFLICT);
		}

		$result = $this->installFromTemplateArray(
			install: new TemplateInstall(template: $template, name: $name, newSlug: $newSlug),
			ownerUid: $user->getUID()
		);

		return new JSONResponse(data: $result['data'], statusCode: $result['status']);
	}//end copy()

	/**
	 * Capture an app's current version as a template array, in memory.
	 *
	 * @param array<string,mixed> $application The source Application
	 *
	 * @return array<string,mixed> The template array for installFromTemplateArray()
	 *
	 * @throws InvalidArgumentException When two schemas de-namespace to one slug.
	 *
	 * @spec openspec/changes/archive/2026-11-24-apps-copy-app-and-page/specs/copy-app-page-and-form/spec.md#requirement-a-maker-copies-an-app-req-bqcp-001
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function captureForCopy(array $application): array {
		$version = [];
		$versionId = ($application['productionVersion'] ?? null);
		if (is_string($versionId) === true && $versionId !== '' && $versionId !== 'draft') {
			$version = ObjectRecord::toArray(
				object: $this->objectService->find(
					id: $versionId,
					options: new ObjectFindOptions(
						register: 'buildiq',
						schema: ApplicationVersionServiceInterface::APPLICATION_VERSION_SCHEMA
					)
				)
			);
		}

		$manifest = ($version['manifest'] ?? ($application['manifest'] ?? []));
		$appSlug = (string)($application['slug'] ?? '');
		$collector = (new HelperFactory())->companionSchemaCollector(
			registerMapper: $this->registerMapper,
			schemaMapper: $this->schemaMapper,
			logger: $this->logger
		);
		$schemas = $collector->collect(slug: $appSlug, versionRegister: trim((string)($version['register'] ?? '')));

		return (new HelperFactory())->appTemplateCapture()->capture(
			application: $application,
			schemas: array_values($schemas),
			manifest: (array)$manifest
		);
	}//end captureForCopy()

	/**
	 * Clone a template ARRAY into a new local Application (shared install seam).
	 *
	 * This is the reusable clone body extracted from createFromTemplate so the
	 * remote-template store (buildiq-remote-template-store) can install a
	 * template fetched from a remote catalogue through the exact same path —
	 * companion-schema namespacing, manifest rewrite, per-app register
	 * provisioning, owner-tagged persist. The only difference between the local
	 * and remote callers is WHERE the `$template` array comes from.
	 *
	 * Returns a plain `{status, data}` result (NOT a Response) so both thin
	 * controller actions — the local createFromTemplate and the remote
	 * StoreController::install — own their own JSONResponse; this also keeps it
	 * out of the route-reachability surface (ADR-029: a Response-returning
	 * public controller method without a route is a latent unrouted action; a
	 * result-computer returning an array is not).
	 *
	 * @param TemplateInstall $install The template record (local or remote payload) and the new app's name and slug.
	 * @param string $ownerUid The owner UID (becomes the app owner).
	 * @param RepoSource|null $source GitHub repo the template was fetched from and the broker credential
	 *                                used for that fetch, when applicable: forwarded to the skills channel
	 *                                so a private-repo Hermiq bundle fetch can authenticate.
	 *
	 * @return array{status:int,data:array<string,mixed>} 201 + app on success; 409/500/503 on failure.
	 *
	 * @spec openspec/specs/openbuild-remote-template-store/spec.md
	 */
	#[\Override]
	public function installFromTemplateArray(
		TemplateInstall $install,
		string $ownerUid,
		?RepoSource $source = null,
	): array {
		$template = $install->template;
		$newSlug  = $install->newSlug;
		$ctx      = $this->resolveSharedContext();
		if ($ctx === null) {
			return [
				'status' => Http::STATUS_SERVICE_UNAVAILABLE,
				'data' => ['error' => 'not_configured', 'detail' => 'Buildiq register/schemas not initialised'],
			];
		}

		$collision = $this->slugCollision(ctx: $ctx, newSlug: $newSlug);
		if ($collision !== null) {
			return $collision;
		}

		// Clone the template into a live, manifest-resolvable Application:
		// companion-schema namespacing, per-app register provisioning, the
		// owner-tagged Application record, and its production ApplicationVersion.
		$built = $this->materialiseApplication(
			install: $install,
			ownerUid: $ownerUid,
			ctx: $ctx
		);
		if (isset($built['error']) === true) {
			return ['status' => $built['status'], 'data' => $built['error']];
		}

		// Apply the app-repo-format-v2 channels. Until this call existed, the four
		// channels were parsed and then dropped, so an installed app arrived with
		// its manifest and nothing that makes it run — and reported success.
		//
		// owner/repo/credentialId are forwarded (both null for the local-template
		// and remote-registry callers) because the skills channel delegates to
		// Hermiq's own bundle installer, which does an INDEPENDENT GitHub fetch —
		// it does not reuse the file map already fetched for `$template`. Without
		// these, that fetch runs anonymous and 404s on any private source repo,
		// which is indistinguishable from "this repo has no skill bundle" and was
		// being reported as a clean `skipped` rather than a credential gap.
		$channels = $this->channelApplier->apply(
			template: $template,
			source: new RepoSource(owner: (string)$source?->owner, repo: (string)$source?->repo, ref: null, credentialId: $source?->credentialId),
			actingUserId: $ownerUid,
			local: new LocalApplicationRef(uuid: (string)($built['uuid'] ?? ''), slug: $newSlug)
		);

		return self::installedResult(built: array_merge($built, ['slug' => $newSlug]), channels: $channels);
	}//end installFromTemplateArray()

	/**
	 * The 409 result when the slug is already taken, org-wide (no owner filter, to prevent squatting), or null.
	 *
	 * @param array{register:int,templateSchema:int,applicationSchema:int} $ctx     The shared context (register and application schema).
	 * @param string              $newSlug The slug the new app asks for.
	 *
	 * @return array{status:int,data:array<string,mixed>}|null The refusal, or null when the slug is free.
	 */
	private function slugCollision(array $ctx, string $newSlug): ?array {
		$existing = $this->lookupOne(
			registerId: $ctx['register'],
			schemaId: $ctx['applicationSchema'],
			slug: $newSlug
		);
		if ($existing === null) {
			return null;
		}

		return [
			'status' => Http::STATUS_CONFLICT,
			'data' => ['error' => 'slug_collision', 'detail' => $newSlug],
		];
	}//end slugCollision()

	/**
	 * The 201 result of a template install.
	 *
	 * @param array<string,mixed> $built    What materialiseApplication() built (uuid, registerSlug, schemaIds) and the new app's slug.
	 * @param array<string,mixed> $channels What the channel applier reported.
	 *
	 * @return array{status:int,data:array<string,mixed>}
	 */
	private static function installedResult(array $built, array $channels): array {
		return [
			'status' => Http::STATUS_CREATED,
			'data' => [
				'uuid' => $built['uuid'],
				'slug' => $built['slug'],
				'register' => $built['registerSlug'],
				'companionSchemas' => $built['schemaIds'],
				'channels' => $channels,
				// Copied onto the top level so a caller does not have to know
				// to look inside `channels.<name>.reason` to find an
				// actionable degradation — e.g. a credential missing the
				// scope the skills channel's hermiq delegation needs.
				'warnings' => ($channels['warnings'] ?? []),
			],
		];
	}//end installedResult()

	/**
	 * Clone a template into a persisted, manifest-resolvable Application.
	 *
	 * The whole "turn a template array into live artefacts" half of
	 * {@see installFromTemplateArray()}: companion-schema namespacing, manifest
	 * rewrite, per-app register provisioning, the owner-tagged Application
	 * record, and the ApplicationVersion its manifest actually lives on. The
	 * caller keeps the parts that are about the REQUEST — validating it,
	 * applying the app-repo channels, and shaping the response.
	 *
	 * @param TemplateInstall $install The template, and the new app's name and slug.
	 * @param string $ownerUid The owner UID (becomes the app owner).
	 * @param array{register:int,templateSchema:int,applicationSchema:int} $ctx Shared context.
	 *
	 * @return array{uuid:string|null,registerSlug:string,schemaIds:array<int,int>}|array{error:array<string,mixed>,status:int}
	 *
	 * @spec openspec/specs/openbuild-template-catalogue/spec.md
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) PageRegisterBinding is a pure rule with no collaborators.
	 */
	private function materialiseApplication(TemplateInstall $install, string $ownerUid, array $ctx): array {
		$template = $install->template;
		$newSlug = $install->newSlug;
		// Prepare manifest + companion-schema clone map.
		$companionInput = $this->extractCompanionSchemas(template: $template);
		$rewriteMap = $this->buildRewriteMap(companions: $companionInput, newSlug: $newSlug);
		$manifest = $this->buildClonedManifest(template: $template, rewriteMap: $rewriteMap);

		// Provision per-app register + clone companion schemas into it.
		$cloneResult = $this->provisionPerAppArtifacts(
			newSlug: $newSlug,
			ownerUid: $ownerUid,
			companions: $companionInput,
			rewriteMap: $rewriteMap
		);
		if (isset($cloneResult['error']) === true) {
			return ['status' => $cloneResult['status'], 'error' => $cloneResult['error']];
		}

		// Persist the Application record (shared register), tagged with owner.
		$persistResult = $this->persistApplication(
			install: $install,
			ownerUid: $ownerUid,
			manifest: $manifest,
			ctx: $ctx
		);
		if (isset($persistResult['error']) === true) {
			return ['status' => $persistResult['status'], 'error' => $persistResult['error']];
		}

		// Create the ApplicationVersion the manifest actually lives on and wire
		// productionVersion to it. `persistApplication()` above stores a
		// `manifest` key directly on the Application object, but the `application`
		// schema does not declare that property — OpenRegister silently drops it
		// on save (confirmed live: a freshly cloned Application has NO `manifest`
		// key at all). `getManifest()` resolves via `productionVersion` →
		// ApplicationVersion.manifest (ADR-002); its application-level fallback
		// can therefore never fire. Without this step every template-installed
		// app (local, remote-registry, or GitHub-shop) publishes successfully
		// but its manifest/builder endpoints permanently 404 `no_manifest` —
		// live-verified on a fresh instance for both spectr and hydra-console
		// before this fix.
		$newAppUuid = (string)($persistResult['uuid'] ?? '');
		if ($newAppUuid !== '') {
			$registerSlug = $cloneResult['register']->getSlug();
			$this->linkProductionVersion(
				application: ($persistResult['application'] ?? []),
				appUuid: $newAppUuid,
				// The template's pages name `{{register}}` or no register at
				// all; both mean this app's own register.
				manifest: PageRegisterBinding::forManifest(manifest: $manifest, registerSlug: $registerSlug),
				registerSlug: $registerSlug
			);
		}

		return [
			'uuid' => $persistResult['uuid'],
			'registerSlug' => $cloneResult['register']->getSlug(),
			'schemaIds' => $cloneResult['schemaIds'],
		];
	}//end materialiseApplication()

	/**
	 * Build a uniform error response.
	 *
	 * @param string $code The error code
	 * @param string|null $detail Optional detail message
	 * @param int $status The HTTP status code
	 *
	 * @return JSONResponse
	 */
	private function errorResponse(string $code, ?string $detail = null, int $status = Http::STATUS_BAD_REQUEST): JSONResponse {
		$body = ['error' => $code];
		if ($detail !== null) {
			$body['detail'] = $detail;
		}

		return new JSONResponse(data: $body, statusCode: $status);
	}//end errorResponse()

	/**
	 * Resolve the shared register + schema IDs (template, application).
	 *
	 * @return array{register:int,templateSchema:int,applicationSchema:int}|null
	 */
	private function resolveSharedContext(): ?array {
		try {
			return [
				'register' => $this->registerMapper->find(ApplicationVersionServiceInterface::REGISTER_SLUG, _multitenancy: false)->getId(),
				'templateSchema' => $this->schemaMapper->find('application-template', _multitenancy: false)->getId(),
				'applicationSchema' => $this->schemaMapper->find('built-app', _multitenancy: false)->getId(),
			];
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: register/schema resolution failed',
				['exception' => $e->getMessage()]
			);
			return null;
		}
	}//end resolveSharedContext()

	/**
	 * Build the cloned manifest (apply rewrite map to template manifest).
	 *
	 * @param array<string,mixed> $template The template record
	 * @param array<string,string> $rewriteMap Source-slug → prefixed-slug map
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-56
	 */
	private function buildClonedManifest(array $template, array $rewriteMap): array {
		$manifestRaw = ($template['manifest'] ?? null);
		$manifest = [];
		if (is_array($manifestRaw) === true) {
			$manifest = $manifestRaw;
		}

		$rewritten = $this->rewriteSchemaRefs(node: $manifest, map: $rewriteMap);
		if (is_array($rewritten) === true) {
			return $rewritten;
		}

		return [];
	}//end buildClonedManifest()

	/**
	 * Provision per-app register + clone companion schemas.
	 *
	 * @param string $newSlug The new application slug
	 * @param string $ownerUid The owner UID
	 * @param array<int,array<string,mixed>> $companions The companion schema blobs
	 * @param array<string,string> $rewriteMap Source-slug → prefixed-slug map
	 *
	 * @return array{register:\OCA\OpenRegister\Db\Register,schemaIds:array<int,int>}|array{error:array<string,mixed>,status:int}
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-56
	 */
	private function provisionPerAppArtifacts(
		string $newSlug,
		string $ownerUid,
		array $companions,
		array $rewriteMap,
	): array {
		try {
			$register = $this->provisionPerAppRegister(newSlug: $newSlug, ownerUid: $ownerUid);
			$schemaIds = $this->cloneCompanionSchemas(
				companions: $companions,
				rewriteMap: $rewriteMap,
				perAppRegister: $register
			);

			return ['register' => $register, 'schemaIds' => $schemaIds];
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: companion-schema clone failed',
				['exception' => $e->getMessage()]
			);
			return [
				'error' => ['error' => 'clone_failed', 'detail' => 'Failed to provision per-app register/schemas'],
				'status' => Http::STATUS_INTERNAL_SERVER_ERROR,
			];
		}
	}//end provisionPerAppArtifacts()

	/**
	 * Persist the cloned Application record.
	 *
	 * @param TemplateInstall $install The source template record, and the new app's name and slug
	 * @param string $ownerUid The owner UID (multi-user isolation)
	 * @param array<string,mixed> $manifest The cloned manifest
	 * @param array{register:int,templateSchema:int,applicationSchema:int} $ctx Shared context
	 *
	 * @return array{uuid:string|null,application:array<string,mixed>}|array{error:array<string,mixed>,status:int}
	 *
	 * Exception contract: the save is wrapped in `catch (Throwable)`, which
	 * deliberately covers OpenRegister's ValidationException and
	 * DoesNotExistException as well as anything else the write path raises — all
	 * of them are translated into the `clone_failed` envelope rather than leaking
	 * out of the controller.
	 *
	 * @throws Throwable From ObjectRecord::toArray() AFTER a successful save. Deliberately
	 *                   NOT folded into the envelope: by then the Application record
	 *                   already exists, so returning `clone_failed` would tell the
	 *                   caller nothing was created when something was.
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-55
	 * @spec openspec/specs/template-catalogue-ui/spec.md
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function persistApplication(
		TemplateInstall $install,
		string $ownerUid,
		array $manifest,
		array $ctx,
	): array {
		$template = $install->template;
		try {
			$created = $this->objectService->saveObject(
				object: [
					'name' => $install->name,
					'slug' => $install->newSlug,
					// The template's description, or the one the user typed
					// (createFromTemplate() puts that on the template array).
					'description' => (string)($template['description'] ?? ''),
					'status' => 'draft',
					'version' => '0.1.0',
					'owner' => $ownerUid,
					'manifest' => $manifest,
					'templateOrigin' => [
						'slug' => (string)($template['slug'] ?? $install->newSlug),
						'version' => (string)($template['version'] ?? ''),
					],
					// Grant the creating user full ownership so PermissionResolver
					// grants them access to read/edit/delete their own clone
					// (REQ-OBP-008). Without this block, matchesCaller returns false
					// on empty permissions and the user is immediately 403'd.
					'permissions' => [
						'owners' => ['user:' . $ownerUid],
						'editors' => [],
						'viewers' => [],
					],
				] + $this->newAppScope(),
				options: new ObjectSaveOptions(target: new ObjectFindTarget(register: $ctx['register'], schema: $ctx['applicationSchema']))
			);
		} catch (Throwable $e) {
			$this->logger->error('Buildiq: application save failed', ['exception' => $e->getMessage()]);
			return [
				'error' => ['error' => 'clone_failed', 'detail' => $e->getMessage()],
				'status' => Http::STATUS_INTERNAL_SERVER_ERROR,
			];
		}//end try

		$createdArray = ObjectRecord::toArray(object: $created);
		return [
			'uuid' => ($createdArray['uuid'] ?? $createdArray['id'] ?? null),
			// The STORED payload, handed back so a follow-up write can patch one
			// field without dropping the rest — OpenRegister's saveObject() is
			// PUT, not PATCH (see linkProductionVersion()).
			'application' => $createdArray,
		];
	}//end persistApplication()

	/**
	 * Create the single ApplicationVersion a template-installed app's manifest
	 * actually lives on, and point the Application's `productionVersion` at it.
	 *
	 * Best-effort + never-throw: a failure here leaves the app installed and
	 * published but unreachable by slug (the pre-existing behaviour), logged
	 * for follow-up rather than failing the whole install over a step that
	 * only affects manifest resolution, not data/connectors/skills.
	 *
	 * @param array<string,mixed> $application The Application payload as persistApplication() stored it.
	 * @param string $appUuid The just-created Application's UUID.
	 * @param array<string,mixed> $manifest The cloned manifest.
	 * @param string $registerSlug The per-app register slug already provisioned for this install.
	 *
	 * @return void
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function linkProductionVersion(
		array $application,
		string $appUuid,
		array $manifest,
		string $registerSlug,
	): void {
		$appSlug = (string)($application['slug'] ?? '');
		try {
			$versionUuid = $this->saveProductionVersion(
				payload: $this->productionVersionPayload(
					install: ['appUuid' => $appUuid, 'manifest' => $manifest, 'registerSlug' => $registerSlug]
				)
			);
			if ($versionUuid === '') {
				return;
			}

			// Re-save the WHOLE stored Application with productionVersion patched
			// in — never a hand-built subset. OpenRegister's saveObject() is PUT,
			// not PATCH: on the update path `SaveObject::prepareObjectForUpdate()`
			// calls `fillMissingSchemaPropertiesWithNull()`, which NULLs every
			// schema property absent from the payload, then `setObject()` replaces
			// the stored data outright — there is no merge with the existing
			// object anywhere in that path. A four-field payload here therefore
			// wiped `owner`, `status`, `version` and `templateOrigin` off the
			// record persistApplication() had just written, one statement earlier.
			// Mirrors ApplicationPublishController::setStatus(): take the stored
			// object, drop the OR-managed envelope, patch the one field.
			unset($application['@self']);
			$application['productionVersion'] = $versionUuid;
			$this->saveApplicationLink(application: $application, appUuid: $appUuid);
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: linkProductionVersion failed for ' . $appSlug . ': ' . $e->getMessage(),
				['exception' => $e]
			);
		}//end try
	}//end linkProductionVersion()

	/**
	 * The payload of the single production version a template-installed app starts with.
	 *
	 * @param array<string,mixed> $install `appUuid`, `manifest` and `registerSlug` of the install.
	 *
	 * @return array<string,mixed>
	 */
	private function productionVersionPayload(array $install): array {
		return [
			'name' => 'Production',
			'slug' => 'production',
			'manifest' => $install['manifest'],
			'register' => $install['registerSlug'],
			'semver' => '1.0.0',
			// A draft, like every other new version. Installing a template or
			// a repository copies someone else's work into your instance for
			// you to change: nothing has been published yet, and the store
			// says so in as many words ("an editable draft app"). Arriving as
			// `published` also skipped the draft → published transition that
			// VersionPromotionService owns, so the detail page reported a
			// state no one had reached and the Application record beside it
			// still read `draft`.
			'status' => 'draft',
			'application' => $install['appUuid'],
		];
	}//end productionVersionPayload()

	/**
	 * Save the production version and return its uuid ('' when OR returned none).
	 *
	 * @param array<string,mixed> $payload The production version payload.
	 *
	 * @return string The saved version's uuid
	 *
	 * @throws \Throwable When OpenRegister refuses or fails the write; linkProductionVersion() catches and logs it.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function saveProductionVersion(array $payload): string {
		$created = $this->objectService->saveObject(
			object: $payload,
			options: new ObjectSaveOptions(target: new ObjectFindTarget(
					register: ApplicationVersionServiceInterface::REGISTER_SLUG,
					schema: ApplicationVersionServiceInterface::APPLICATION_VERSION_SCHEMA
				))
		);
		$versionData = ObjectRecord::toArray(object: $created);

		return (string)($versionData['uuid'] ?? $versionData['id'] ?? '');
	}//end saveProductionVersion()

	/**
	 * Save the Application with its productionVersion pointer set.
	 *
	 * @param array<string,mixed> $application The whole stored Application, patched.
	 * @param string              $appUuid     The Application's UUID.
	 *
	 * @return void
	 *
	 * @throws \Throwable When OpenRegister refuses or fails the write; linkProductionVersion() catches and logs it.
	 */
	private function saveApplicationLink(array $application, string $appUuid): void {
		$this->objectService->saveObject(
			object: $application,
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(
						register: ApplicationVersionServiceInterface::REGISTER_SLUG,
						schema: ApplicationVersionServiceInterface::APPLICATION_SCHEMA
					),
				uuid: $appUuid
			)
		);
	}//end saveApplicationLink()

	/**
	 * Validate the clone-from-template request body.
	 *
	 * @param array<string,mixed> $body The request params
	 *
	 * @return array{0:string,1:string}|array{error:array<string,mixed>,status:int}
	 *                                                                              Either [name, slug] on success, or an error+status envelope.
	 */
	private function validateCloneRequest(array $body): array {
		$name = (string)($body['name'] ?? '');
		$slug = (string)($body['slug'] ?? '');

		if ($name === '' || $slug === '' || preg_match('/^[a-z0-9][a-z0-9-]*[a-z0-9]$/', $slug) !== 1) {
			return [
				'error' => ['error' => 'invalid_request', 'detail' => 'name and kebab-case slug required'],
				'status' => Http::STATUS_BAD_REQUEST,
			];
		}

		if (strlen($slug) > 32) {
			return [
				'error' => ['error' => 'slug_too_long', 'detail' => 'slug must be <= 32 chars'],
				'status' => Http::STATUS_BAD_REQUEST,
			];
		}

		return [$name, $slug];
	}//end validateCloneRequest()

	/**
	 * Admit a clone request: a signed-in admin with a valid name and slug.
	 *
	 * Parity with ApplicationCreationController::wizard: cloning an app
	 * provisions an OpenRegister register (an admin-only operation in OR,
	 * issue #157), so this fan-out is admin-gated too. Without the gate a
	 * non-admin fails opaquely deep in provisioning; with it they get a
	 * clear 403, and the endpoint cannot be used as an unthrottled
	 * register/schema-sprawl amplifier (paired with the rate limit).
	 *
	 * @param string $refusal The 403 detail naming what the caller tried to do.
	 *
	 * @return JSONResponse|array{0: IUser, 1: string, 2: string} The refusal, or the caller, name and new slug.
	 */
	private function admitClone(string $refusal): JSONResponse|array {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return $this->errorResponse(code: 'unauthenticated', status: Http::STATUS_UNAUTHORIZED);
		}

		if ($this->groupManager->isInGroup($user->getUID(), self::ADMIN_GROUP) === false) {
			return $this->errorResponse(code: 'forbidden', detail: $refusal, status: Http::STATUS_FORBIDDEN);
		}

		$validation = $this->validateCloneRequest(body: $this->request->getParams());
		if (isset($validation['error']) === true) {
			return new JSONResponse(data: $validation['error'], statusCode: $validation['status']);
		}

		return [$user, $validation[0], $validation[1]];
	}//end admitClone()

	/**
	 * Extract companionSchemas array from a template record.
	 *
	 * @param array<string,mixed> $template The template record
	 *
	 * @return array<int,array<string,mixed>>
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-56
	 */
	private function extractCompanionSchemas(array $template): array {
		$companionRaw = ($template['companionSchemas'] ?? null);
		if (is_array($companionRaw) === false) {
			return [];
		}

		return array_values(
			array_filter(
				$companionRaw,
				static fn ($entry): bool => is_array($entry) === true && isset($entry['slug']) === true
			)
		);
	}//end extractCompanionSchemas()

	/**
	 * Build the source-slug → prefixed-slug rewrite map.
	 *
	 * @param array<int,array<string,mixed>> $companions The companion schema blobs
	 * @param string $newSlug The new app slug used as prefix
	 *
	 * @return array<string,string>
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-56
	 */
	private function buildRewriteMap(array $companions, string $newSlug): array {
		$map = [];
		foreach ($companions as $companion) {
			$sourceSlug = (string)$companion['slug'];
			$map[$sourceSlug] = $newSlug . '-' . $sourceSlug;
		}

		return $map;
	}//end buildRewriteMap()

	/**
	 * Provision (or fetch existing) the per-app register `buildiq-{newSlug}`.
	 *
	 * Per the hybrid register model, each cloned app gets its own register so
	 * companion schemas don't collide across apps.
	 *
	 * @param string $newSlug The new app slug
	 * @param string $ownerUid The Nextcloud UID of the owner
	 *
	 * @return \OCA\OpenRegister\Db\Register
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-56
	 */
	private function provisionPerAppRegister(string $newSlug, string $ownerUid): \OCA\OpenRegister\Db\Register {
		// Cross-user collision guard (#77): OR's register slugs are
		// organisation-wide unique, so two callers wanting the same
		// template+slug would otherwise share a register. The first
		// attempt at scoping always namespaced by owner, but that
		// breaks every existing single-tenant install (their existing
		// registers are still at `buildiq-{slug}`). So we keep the
		// legacy un-namespaced slug AS LONG AS the existing register
		// belongs to the caller; otherwise fall back to the
		// owner-namespaced form.
		// Prefix from the constant, never typed: see
		// ApplicationVersionServiceInterface::VERSION_REGISTER_PREFIX.
		$legacyRegisterSlug = ApplicationVersionServiceInterface::VERSION_REGISTER_PREFIX . $newSlug;

		try {
			$existing = $this->registerMapper->find($legacyRegisterSlug, _multitenancy: false);

			$existingOwner = $this->extractRegisterOwner(register: $existing);
			if ($existingOwner === '' || $existingOwner === $ownerUid) {
				return $existing;
			}

			// Different user owns the org-wide slug — namespace ours.
			return $this->findOrCreateRegister(
				slug: ApplicationVersionServiceInterface::VERSION_REGISTER_PREFIX . $ownerUid . '-' . $newSlug,
				appSlug: $newSlug,
				ownerUid: $ownerUid,
			);
		} catch (Throwable) {
			// Legacy slug not taken — claim it for this user.
		}

		return $this->findOrCreateRegister(
			slug: $legacyRegisterSlug,
			appSlug: $newSlug,
			ownerUid: $ownerUid,
		);
	}//end provisionPerAppRegister()

	/**
	 * Find or create a per-app register at an exact slug.
	 *
	 * @param string $slug The register slug to find/create
	 * @param string $appSlug The application slug (for the title)
	 * @param string $ownerUid The owner UID (for the description audit trail)
	 *
	 * @return \OCA\OpenRegister\Db\Register
	 */
	private function findOrCreateRegister(
		string $slug,
		string $appSlug,
		string $ownerUid,
	): \OCA\OpenRegister\Db\Register {
		try {
			return $this->registerMapper->find($slug, _multitenancy: false);
		} catch (Throwable) {
			// Not found — create it.
		}

		return $this->registerMapper->createFromArray(
			[
				'slug' => $slug,
				'title' => 'Buildiq — ' . $appSlug,
				'description' => 'Per-app schema namespace for Buildiq app `' . $appSlug . '` (owner: ' . $ownerUid . ').',
				'version' => '0.1.0',
				'schemas' => [],
			]
		);
	}//end findOrCreateRegister()

	/**
	 * Extract the owner UID from a Register entity, tolerating either an
	 * `owner` field on the entity itself or one inside an `@self` block.
	 *
	 * @param mixed $register The Register entity (or non-Register junk).
	 *
	 * @return string The owner UID, or empty string when not determinable.
	 */
	private function extractRegisterOwner(mixed $register): string {
		if (is_object($register) === true && method_exists($register, 'getOwner') === true) {
			$owner = $register->getOwner();
			if (is_string($owner) === true) {
				return $owner;
			}
		}

		if (is_object($register) === true && method_exists($register, 'jsonSerialize') === true) {
			$data = $register->jsonSerialize();
			if (is_array($data) === true) {
				$owner = ($data['owner'] ?? ($data['@self']['owner'] ?? null));
				if (is_string($owner) === true) {
					return $owner;
				}
			}
		}

		return '';
	}//end extractRegisterOwner()

	/**
	 * Clone companion schemas into the per-app register.
	 *
	 * Critical fix: companion schemas are CREATED AS SCHEMAS via SchemaMapper
	 * (NOT saved as Application objects, which was the bug at the previous
	 * line 168). The per-app register's `schemas` array is updated to include
	 * the new schema IDs.
	 *
	 * @param array<int,array<string,mixed>> $companions The companion schema blobs from the template
	 * @param array<string,string> $rewriteMap Source-slug → prefixed-slug map
	 * @param \OCA\OpenRegister\Db\Register $perAppRegister The target per-app register
	 *
	 * @return array<int,int> List of created schema IDs
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-56
	 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/openbuild-page-designer/spec.md#requirement-a-list-page-exports-its-records-to-csv-or-excel-req-bqcv-004
	 * @SuppressWarnings(PHPMD.StaticAccess) SchemaExportFlag is a pure coercion with no collaborators.
	 */
	private function cloneCompanionSchemas(
		array $companions,
		array $rewriteMap,
		\OCA\OpenRegister\Db\Register $perAppRegister,
	): array {
		$createdIds = [];

		foreach ($companions as $companion) {
			$sourceSlug = (string)$companion['slug'];
			if (isset($rewriteMap[$sourceSlug]) === false) {
				continue;
			}

			$schemaPayload = $companion;
			$schemaPayload['slug'] = $rewriteMap[$sourceSlug];
			// Ensure a stable version (templates ship with their own; default to 0.1.0).
			if (isset($schemaPayload['version']) === false) {
				$schemaPayload['version'] = '0.1.0';
			}

			$schema = $this->schemaMapper->createFromArray(object: SchemaExportFlag::mark(blob: $schemaPayload));
			$createdIds[] = $schema->getId();
		}

		if ($createdIds !== []) {
			$existing = $perAppRegister->getSchemas();
			$perAppRegister->setSchemas(array_values(array_unique(array_merge($existing, $createdIds))));
			$this->registerMapper->update($perAppRegister);
		}

		return $createdIds;
	}//end cloneCompanionSchemas()

	/**
	 * Recursively rewrite manifest page-config schema references.
	 *
	 * @param mixed $node The manifest node
	 * @param array<string,string> $map Map of source-slug => prefixed-slug
	 *
	 * @return mixed The rewritten node
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-56
	 */
	private function rewriteSchemaRefs(mixed $node, array $map): mixed {
		if (is_array($node) === false) {
			return $node;
		}

		foreach ($node as $key => $value) {
			if (($key === 'schema' || $key === 'relatedSchema')
				&& is_string($value) === true
				&& isset($map[$value]) === true
			) {
				$node[$key] = $map[$value];
				continue;
			}

			if (is_array($value) === true) {
				$node[$key] = $this->rewriteSchemaRefs(node: $value, map: $map);
			}
		}

		return $node;
	}//end rewriteSchemaRefs()

	/**
	 * Look up a single object by slug (optionally scoped by owner).
	 *
	 * @param int|string $registerId The register ID
	 * @param int|string $schemaId The schema ID
	 * @param string $slug The slug to look up
	 * @param string|null $owner Optional owner UID (multi-user isolation scope)
	 *
	 * @return array<string,mixed>|null
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function lookupOne(
		int|string $registerId,
		int|string $schemaId,
		string $slug,
		?string $owner = null,
	): ?array {
		try {
			$query = [
				'@self' => [
					'register' => $registerId,
					'schema' => $schemaId,
				],
				'slug' => $slug,
			];

			if ($owner !== null) {
				// OR records ownership under `@self.owner`, not at the
				// top level. Placing the filter on the top-level `owner`
				// field made every owner-scoped lookup miss (#51) — the
				// slug-collision check then fell through and the org-wide
				// register-slug unique constraint raised `clone_failed`
				// instead of the documented `slug_collision`.
				$query['@self']['owner'] = $owner;
			}

			$results = $this->objectService->searchObjects(query: $query);

			if (is_array($results) === false || count($results) === 0) {
				return null;
			}

			return ObjectRecord::toArray(object: $results[0]);
		} catch (Throwable $e) {
			$this->logger->warning('Buildiq: lookup failed', ['exception' => $e->getMessage()]);
			return null;
		}//end try
	}//end lookupOne()
}//end class
