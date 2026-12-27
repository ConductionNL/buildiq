<?php

/**
 * Buildiq ApplicationVersionsController
 *
 * REST surface for the versioned-app model (ADR-002 / spec
 * `application-versions`). Exposes CRUD over ApplicationVersion rows
 * scoped to a parent Application slug, plus the strategy-aware delete
 * endpoint defined in spec REQ-OBV-108.
 *
 * Endpoints (registered in appinfo/routes.php):
 *
 *   - GET    /api/applications/{slug}/versions
 *   - GET    /api/applications/{slug}/versions/{versionSlug}
 *   - POST   /api/applications/{slug}/versions
 *   - PUT    /api/applications/{slug}/versions/{versionSlug}
 *   - DELETE /api/applications/{slug}/versions/{versionSlug}?strategy=...
 *
 * All endpoints carry `#[NoAdminRequired]` per spec REQ-OBV-107 — the
 * parent Application's `permissions` RBAC block (owners/editors for
 * write, viewers for read) is enforced server-side here.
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
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-24
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-25
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-47
 */

declare(strict_types=1);

namespace OCA\Buildiq\Controller;

use DateTimeImmutable;
use DateTimeInterface;
use OCA\Buildiq\Exception\ReleaseOverrideRefusedException;
use OCA\Buildiq\Exception\ReleaseTestsFailedException;
use OCA\Buildiq\Kernel\AppIdentity;
use OCA\Buildiq\Kernel\Contracts\ApplicationVersionServiceInterface;
use OCA\Buildiq\Kernel\Contracts\VersionMergeRunnerInterface;
use OCA\Buildiq\Service\Branch\VersionBranchRefused;
use OCA\Buildiq\Service\LiveVersionWriteGuard;
use OCA\Buildiq\Service\PageCodeGuard;
use OCA\Buildiq\Service\ProductionVersion;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\Buildiq\Support\ReleaseOverride;
use OCA\Buildiq\Support\ReleaseRequest;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\AuditTrail\ObjectAuditEvent;
use OCA\OpenRegister\Db\AuditTrailMapper;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Kernel\Contracts\Value\LockRequest;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\UnlockRequest;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Controller serving the ApplicationVersion CRUD + strategy-delete surface.
 */
class ApplicationVersionsController extends Controller {
	/**
	 * Nextcloud admin group identifier used as the RBAC bypass anchor.
	 */
	private const ADMIN_GROUP = 'admin';

	/**
	 * WF2: explicit allowlist of fields the caller may mutate via PUT.
	 *
	 * Any key sent by the client that is NOT in this list is silently
	 * dropped before the array_merge, preventing future schema additions
	 * (e.g. `lifecycleOverride`) from becoming unintended write channels.
	 * Immutable fields (`application`, `id`, `uuid`, `@self`) are
	 * enforced separately below the merge.
	 *
	 * @var array<int,string>
	 */
	private const MUTABLE_FIELDS = [
		'name',
		'slug',
		'manifest',
		'register',
		'semver',
		'status',
		'promotesTo',
	];

	/**
	 * Roles that grant write access to ApplicationVersion rows.
	 *
	 * @var array<int,string>
	 */
	private const WRITE_ROLES = ['owners', 'editors'];

	/**
	 * Roles that grant read access to ApplicationVersion rows.
	 *
	 * @var array<int,string>
	 */
	private const READ_ROLES = ['owners', 'editors', 'viewers'];

	/**
	 * Audit-event identifier emitted to the OR audit trail when an admin
	 * bypasses the per-Application permissions check (REQ-OBRBAC-006).
	 */
	private const EVENT_ADMIN_BYPASS = 'rbac.admin_bypass';

	/**
	 * Constructor.
	 *
	 * @param IRequest $request The current HTTP request
	 * @param LoggerInterface $logger PSR logger for diagnostics
	 * @param ObjectServiceInterface $objectService OpenRegister object service
	 * @param RegisterMapper $registerMapper Resolves register slugs
	 * @param SchemaMapper $schemaMapper Resolves schema slugs
	 * @param IUserSession $userSession Current Nextcloud user session
	 * @param IGroupManager $groupManager Group membership resolver
	 * @param ApplicationVersionServiceInterface $versionService Owner of the imperative logic
	 * @param AuditTrailMapper|null $auditTrailMapper Optional OR audit-trail writer (null until OR loaded)
	 * @param VersionMergeRunnerInterface|null $merges Starts a branch, previews and applies a merge (lifecycle-git-branches)
	 * @param IAppConfig|null $appConfig Reads the instance setting "Allow code on pages"; without it code stays refused
	 * @param PageCodeGuard $codeGuard Finds the code-bearing keys of a manifest (pages-custom-code D6)
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private readonly LoggerInterface $logger,
		private readonly ObjectServiceInterface $objectService,
		private readonly RegisterMapper $registerMapper,
		private readonly SchemaMapper $schemaMapper,
		private readonly IUserSession $userSession,
		private readonly IGroupManager $groupManager,
		private readonly ApplicationVersionServiceInterface $versionService,
		private readonly ?AuditTrailMapper $auditTrailMapper = null,
		private readonly ?VersionMergeRunnerInterface $merges = null,
		private readonly ?IAppConfig $appConfig = null,
		private readonly PageCodeGuard $codeGuard = new PageCodeGuard(),
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * List ApplicationVersions for the named Application (spec REQ-OBV-107).
	 *
	 * @param string $appSlug Parent Application slug
	 *
	 * @return JSONResponse Versions array on 200, error envelope on miss
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-24
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	#[NoAdminRequired]
	public function index(string $appSlug): JSONResponse {
		$authError = $this->requireRole(slug: $appSlug, roles: self::READ_ROLES);
		if ($authError !== null) {
			return $authError;
		}

		try {
			$application = $this->loadApplication(slug: $appSlug);
			if ($application === null) {
				return $this->errorResponse(code: 'not_found', detail: 'Application ' . $appSlug . ' not found', status: Http::STATUS_NOT_FOUND);
			}

			$versions = $this->versionRowsOf(application: $application);
			if ($versions === null) {
				return $this->errorResponse(code: 'not_found', detail: 'Application ' . $appSlug . ' not found', status: Http::STATUS_NOT_FOUND);
			}

			return new JSONResponse(data: $versions, statusCode: Http::STATUS_OK);
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: ApplicationVersionsController::index failed for slug ' . $appSlug . ': ' . $e->getMessage(),
				['exception' => $e]
			);
			return $this->errorResponse(code: 'internal_error', detail: 'Failed to load versions');
		}//end try
	}//end index()

	/**
	 * Fetch a single ApplicationVersion by version slug (spec REQ-OBV-107).
	 *
	 * @param string $appSlug Parent Application slug
	 * @param string $versionSlug ApplicationVersion slug
	 *
	 * @return JSONResponse The version on 200, error envelope on miss
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-24
	 */
	#[NoAdminRequired]
	public function show(string $appSlug, string $versionSlug): JSONResponse {
		$authError = $this->requireRole(slug: $appSlug, roles: self::READ_ROLES);
		if ($authError !== null) {
			return $authError;
		}

		$version = $this->findVersionForApplication(slug: $appSlug, versionSlug: $versionSlug);
		if ($version === null) {
			return $this->errorResponse(code: 'not_found', detail: $versionSlug, status: Http::STATUS_NOT_FOUND);
		}

		return new JSONResponse(data: $version, statusCode: Http::STATUS_OK);
	}//end show()

	/**
	 * Create an ApplicationVersion under the named Application (spec REQ-OBV-107 / REQ-OBV-102).
	 *
	 * @param string $appSlug Parent Application slug
	 *
	 * @return JSONResponse 201 with the created version, or error envelope
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-24
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	public function create(string $appSlug): JSONResponse {
		$authError = $this->requireRole(slug: $appSlug, roles: self::WRITE_ROLES);
		if ($authError !== null) {
			return $authError;
		}

		try {
			$application = $this->loadApplication(slug: $appSlug);
			if ($application === null) {
				return $this->errorResponse(code: 'not_found', detail: 'Application ' . $appSlug . ' not found', status: Http::STATUS_NOT_FOUND);
			}

			$payload = $this->preparedCreatePayload(application: $application, appSlug: $appSlug);
			if ($payload instanceof JSONResponse) {
				return $payload;
			}

			return $this->savedVersionResponse(payload: $payload);
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: ApplicationVersionsController::create failed for slug ' . $appSlug . ': ' . $e->getMessage(),
				['exception' => $e]
			);
			return $this->errorResponse(
				code: 'create_failed',
				detail: $e->getMessage(),
				status: Http::STATUS_UNPROCESSABLE_ENTITY
			);
		}//end try
	}//end create()

	/**
	 * Save a prepared ApplicationVersion payload and answer 201 with the stored row.
	 *
	 * @param array<string,mixed> $payload The prepared create payload.
	 *
	 * @return JSONResponse 201 with the created version
	 *
	 * @throws Throwable When the save fails; create() turns it into the error envelope.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function savedVersionResponse(array $payload): JSONResponse {
		$created = $this->objectService->saveObject(
			object: $payload,
			options: new ObjectSaveOptions(target: new ObjectFindTarget(
					register: ApplicationVersionServiceInterface::REGISTER_SLUG,
					schema: ApplicationVersionServiceInterface::APPLICATION_VERSION_SCHEMA
				))
		);

		return new JSONResponse(
			data: ObjectRecord::toArray(object: $created),
			statusCode: Http::STATUS_CREATED
		);
	}//end savedVersionResponse()

	/**
	 * The version payload a create saves, or the refusal that stops it.
	 *
	 * @param array<string,mixed> $application The Application object.
	 * @param string              $appSlug     Parent Application slug.
	 *
	 * @return array<string,mixed>|JSONResponse The payload, or a 409 / 422 refusal
	 */
	private function preparedCreatePayload(array $application, string $appSlug): array|JSONResponse {
		$payload = $this->collectPayload();

		// A version slug addresses one version of the app (branch, diff, merge, delete):
		// a second version under a slug the app already has would make those ambiguous.
		$taken = $this->slugTaken(application: $application, slug: (string)($payload['slug'] ?? ''));
		if ($taken !== null) {
			return $taken;
		}

		// Strip any client-supplied UUID — OR mints its own on create.
		unset($payload['id'], $payload['uuid'], $payload['@self']);
		// Honour the back-reference even if the client forgot to send it.
		$payload['application'] = (string)($application['id'] ?? $application['uuid'] ?? '');

		// Manifest-only versioning (REQ-OBV-107, design Decision 2): when no
		// `register` is supplied, inherit the current production version's
		// register so the new version SHARES production's data — no
		// per-version register is minted. An explicitly-supplied register is
		// honoured unchanged (the wizard / promotion paths keep that option).
		$payload = $this->withInheritedRegister(payload: $payload, application: $application, appSlug: $appSlug);
		if ($payload instanceof JSONResponse) {
			return $payload;
		}

		return $this->finalizedCreatePayload(payload: $payload);
	}//end preparedCreatePayload()

	/**
	 * Run the save hook over a new version and refuse a promotion the caller may not make.
	 *
	 * @param array<string,mixed> $payload The new version payload.
	 *
	 * @return array<string,mixed> The payload after the save hook
	 */
	private function finalizedCreatePayload(array $payload): array {
		$payload = $this->versionService->onSave(current: null, next: $payload);
		$this->guardCreatePromotesTo(payload: $payload);

		return $payload;
	}//end finalizedCreatePayload()

	/**
	 * The 409 answer when the app already has a version with this slug, else null.
	 *
	 * @param array<string,mixed> $application The parent Application.
	 * @param string              $slug        The slug the new version asks for.
	 *
	 * @return JSONResponse|null
	 */
	private function slugTaken(array $application, string $slug): ?JSONResponse {
		if ($slug === '' || $this->findVersionRowBySlug(application: $application, versionSlug: $slug) === null) {
			return null;
		}

		return $this->errorResponse(
			code: 'slug_taken',
			detail: 'This app already has a version called ' . $slug . '; pick another slug.',
			status: Http::STATUS_CONFLICT
		);
	}//end slugTaken()

	/**
	 * The create payload with production's register when none is supplied, or
	 * the 422 response when there is no production register to inherit.
	 *
	 * @param array<string,mixed> $payload     The create payload.
	 * @param array<string,mixed> $application The parent Application.
	 * @param string              $appSlug     The Application slug.
	 *
	 * @return array<string,mixed>|JSONResponse
	 */
	private function withInheritedRegister(array $payload, array $application, string $appSlug): array|JSONResponse {
		$suppliedRegister = (string)($payload['register'] ?? '');
		if ($suppliedRegister === '') {
			$inheritedRegister = $this->resolveProductionRegister(application: $application);
			if ($inheritedRegister === null) {
				return $this->errorResponse(
					code: 'no_register_to_inherit',
					detail: 'Application ' . $appSlug . ' has no production version to inherit a register from; supply an explicit `register`.',
					status: Http::STATUS_UNPROCESSABLE_ENTITY
				);
			}

			$payload['register'] = $inheritedRegister;
		}

		return $payload;
	}//end withInheritedRegister()

	/**
	 * Refuse a new version whose promotesTo target closes a promotion cycle.
	 *
	 * @param array<string,mixed> $payload The create payload.
	 *
	 * @return void
	 *
	 * @throws \RuntimeException When the target closes a cycle.
	 */
	private function guardCreatePromotesTo(array $payload): void {
		$promotesTo = (string)($payload['promotesTo'] ?? '');
		if ($promotesTo !== '') {
			// Cycle guard requires a uuid; for a brand-new row use a stable
			// placeholder string that cannot occur in OR's actual UUID space.
			$this->versionService->guardNoCycle(
				currentUuid: '__pending_create__',
				proposedTargetUuid: $promotesTo
			);
		}
	}//end guardCreatePromotesTo()

	/**
	 * Start a branch from a version: a new draft version with its own copy of
	 * the source's manifest and schemas (lifecycle-git-branches, REQ-BQGB-001).
	 *
	 * @param string $appSlug     Parent Application slug
	 * @param string $versionSlug The version branched from
	 *
	 * @return JSONResponse 201 with the new version, or an error envelope
	 *
	 * @spec openspec/changes/archive/2026-11-24-lifecycle-git-branches/specs/app-version-branches/spec.md#requirement-a-maker-starts-a-branch-from-a-version-req-bqgb-001
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 10, period: 60)]
	public function branch(string $appSlug, string $versionSlug): JSONResponse {
		$authError = $this->requireRole(slug: $appSlug, roles: self::WRITE_ROLES);
		if ($authError !== null || $this->merges === null) {
			return $authError ?? $this->errorResponse(code: 'unavailable', status: Http::STATUS_SERVICE_UNAVAILABLE);
		}

		$application = $this->loadApplication(slug: $appSlug);
		$source      = $this->findVersionRowBySlug(application: (array)$application, versionSlug: $versionSlug);
		if ($application === null || $source === null) {
			return $this->errorResponse(code: 'not_found', detail: $versionSlug, status: Http::STATUS_NOT_FOUND);
		}

		$name = trim((string)$this->request->getParam('name', ''));
		if ($this->findVersionRowBySlug(application: $application, versionSlug: $name) !== null) {
			return $this->errorResponse(code: 'name_taken', detail: 'A version named "' . $name . '" already exists.', status: Http::STATUS_CONFLICT);
		}

		return $this->branchRun(
			run: fn (): array => $this->merges->startBranch(application: $application, source: $source, name: $name),
			status: Http::STATUS_CREATED
		);
	}//end branch()

	/**
	 * Preview or apply the merge of one version into a draft version
	 * (lifecycle-git-branches, REQ-BQGB-003 / REQ-BQGB-004). `preview: true`
	 * writes nothing; an apply sends `choices`, the previewed `targetHash` and,
	 * for a breaking schema change, `acknowledgeBreaking`.
	 *
	 * @param string $appSlug Parent Application slug
	 * @param string $source  The version merged in
	 * @param string $target  The version merged into
	 *
	 * @return JSONResponse 200 with the preview or the saved target, 409/422 when refused
	 *
	 * @spec openspec/changes/archive/2026-11-24-lifecycle-git-branches/specs/app-version-branches/spec.md#requirement-a-merge-only-writes-a-draft-that-has-not-moved-req-bqgb-004
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	public function merge(string $appSlug, string $source, string $target): JSONResponse {
		$authError = $this->requireRole(slug: $appSlug, roles: self::WRITE_ROLES);
		if ($authError !== null || $this->merges === null) {
			return $authError ?? $this->errorResponse(code: 'unavailable', status: Http::STATUS_SERVICE_UNAVAILABLE);
		}

		$application = $this->loadApplication(slug: $appSlug);
		$versions    = $this->mergeVersions(application: (array)$application, source: $source, target: $target);
		if ($application === null || $versions === null) {
			return $this->errorResponse(code: 'not_found', detail: $source . ' / ' . $target, status: Http::STATUS_NOT_FOUND);
		}

		if ($this->request->getParam('preview') === true || $this->request->getParam('preview') === 'true') {
			return $this->branchRun(
				run: fn (): array => $this->merges->previewMerge(application: $application, source: $versions['source'], target: $versions['target']),
				status: Http::STATUS_OK
			);
		}

		// A merge writes the source's code into the target: the code-write rule of a save applies (REQ-BQCC-005).
		$codeRefusal = $this->refuseCodeChange(
			application: $application,
			before: $this->manifestOf(version: $versions['target']),
			after: ($this->manifestOf(version: $versions['source']) ?? [])
		);

		return $codeRefusal ?? $this->branchRun(
			run: fn (): array => $this->merges->applyMerge(
				application: $application,
				source: $versions['source'],
				target: $versions['target'],
				resolution: [
					'choices' => $this->request->getParam('choices', []),
					'targetHash' => $this->request->getParam('targetHash', ''),
					'acknowledgeBreaking' => $this->request->getParam('acknowledgeBreaking'),
				]
			),
			status: Http::STATUS_OK
		);
	}//end merge()

	/**
	 * The two versions of the Application to merge, or null when either is missing.
	 *
	 * @param array<string,mixed> $application The Application.
	 * @param string              $source      The source version slug.
	 * @param string              $target      The target version slug.
	 *
	 * @return array{source: array<string,mixed>, target: array<string,mixed>}|null
	 */
	private function mergeVersions(array $application, string $source, string $target): ?array {
		$from = $this->findVersionRowBySlug(application: $application, versionSlug: $source);
		$into = $this->findVersionRowBySlug(application: $application, versionSlug: $target);
		if ($from === null || $into === null || $source === $target) {
			return null;
		}

		return ['source' => $from, 'target' => $into];
	}//end mergeVersions()

	/**
	 * Run a branch or merge step, answering a refusal with its own code and status.
	 *
	 * @param callable(): array<string,mixed> $run    The step.
	 * @param int                             $status The status of a success.
	 *
	 * @return JSONResponse
	 */
	private function branchRun(callable $run, int $status): JSONResponse {
		try {
			return new JSONResponse(data: $run(), statusCode: $status);
		} catch (VersionBranchRefused $e) {
			return $this->errorResponse(code: $e->errorCode, detail: $e->getMessage(), status: $e->status);
		} catch (Throwable $e) {
			$this->logger->error('Buildiq: version branch or merge failed: ' . $e->getMessage(), ['exception' => $e]);
			return $this->errorResponse(
				code: 'branch_failed',
				detail: 'The branch or merge could not be completed.',
				status: Http::STATUS_UNPROCESSABLE_ENTITY
			);
		}
	}//end branchRun()

	/**
	 * Update an ApplicationVersion (spec REQ-OBV-103 / REQ-OBV-104 / REQ-OBV-107).
	 *
	 * @param string $appSlug Parent Application slug
	 * @param string $versionSlug ApplicationVersion slug
	 *
	 * @return JSONResponse 200 with the updated version, or error envelope
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-24
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	public function update(string $appSlug, string $versionSlug): JSONResponse {
		$authError = $this->requireRole(slug: $appSlug, roles: self::WRITE_ROLES);
		if ($authError !== null) {
			return $authError;
		}

		try {
			$current = $this->findVersionForApplication(slug: $appSlug, versionSlug: $versionSlug);
			if ($current === null) {
				return $this->errorResponse(code: 'not_found', detail: $versionSlug, status: Http::STATUS_NOT_FOUND);
			}

			$currentUuid = (string)($current['id'] ?? $current['uuid'] ?? '');
			$payload = $this->buildUpdatePayload(current: $current, currentUuid: $currentUuid);

			$application = (array)$this->loadApplication(slug: $appSlug);

			// Acquire an optimistic lock before the read-modify-write to prevent
			// concurrent UI / MCP writes silently losing each other's changes (issue #159).
			// A refused live or code change returns before any lock is taken.
			$locked = ($this->refuseUpdate(application: $application, versions: ['current' => $current, 'payload' => $payload])
				?? $this->lockForUpdate(currentUuid: $currentUuid, versionSlug: $versionSlug));
			if ($locked instanceof JSONResponse) {
				return $locked;
			}

			$updated = $this->saveReleasingLock(payload: $payload, held: ['uuid' => $currentUuid, 'locked' => $locked]);

			return new JSONResponse(
				data: ObjectRecord::toArray(object: $updated),
				statusCode: Http::STATUS_OK
			);
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: ApplicationVersionsController::update failed for slug ' . $appSlug . '/' . $versionSlug . ': ' . $e->getMessage(),
				['exception' => $e]
			);
			return $this->errorResponse(
				code: 'update_failed',
				detail: $e->getMessage(),
				status: Http::STATUS_UNPROCESSABLE_ENTITY
			);
		}//end try
	}//end update()

	/**
	 * The refusal for an update that may not proceed, or null when it may.
	 *
	 * Only an owner changes what is live (REQ-BQCV-027): an editor saves onto a draft.
	 * An editor may save a version, but not add, change or remove its code (REQ-BQCC-005).
	 *
	 * @param array<string,mixed> $application The Application object.
	 * @param array<string,mixed> $versions    `current` (stored version) and `payload` (the update).
	 *
	 * @return JSONResponse|null The refusal, or null
	 */
	private function refuseUpdate(array $application, array $versions): ?JSONResponse {
		$current = $versions['current'];
		$payload = $versions['payload'];
		$liveRefusal = $this->refuseLiveChange(application: $application, current: $current, payload: $payload);
		if ($liveRefusal !== null) {
			return $liveRefusal;
		}

		return $this->refuseCodeChange(
			application: $application,
			before: $this->manifestOf(version: $current),
			after: ($this->manifestOf(version: $payload) ?? [])
		);
	}//end refuseUpdate()

	/**
	 * Save the update payload and release the lock whether or not the save succeeds.
	 *
	 * @param array<string,mixed> $payload The version payload.
	 * @param array<string,mixed> $held    `uuid` (the version) and `locked` (the lock lockForUpdate returned).
	 *
	 * @return mixed The saved object
	 *
	 * @throws \Throwable When OpenRegister refuses or fails the write; the lock is released first and the calling action answers it.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function saveReleasingLock(array $payload, array $held): mixed {
		try {
			return $this->objectService->saveObject(
				object: $payload,
				options: new ObjectSaveOptions(
					target: new ObjectFindTarget(register: ApplicationVersionServiceInterface::REGISTER_SLUG,
						schema: ApplicationVersionServiceInterface::APPLICATION_VERSION_SCHEMA),
					uuid: $held['uuid']
				)
			);
		} finally {
			$this->releaseUpdateLock(currentUuid: $held['uuid'], locked: $held['locked']);
		}
	}//end saveReleasingLock()

	/**
	 * The version payload of an update: the caller's mutable fields merged onto
	 * the current version, its immutable fields kept, the promotion cycle guarded
	 * and the save hook applied.
	 *
	 * @param array<string,mixed> $current     The current version.
	 * @param string              $currentUuid The current version uuid.
	 *
	 * @return array<string,mixed>
	 *
	 * @throws \RuntimeException When the proposed promotion target closes a cycle.
	 */
	private function buildUpdatePayload(array $current, string $currentUuid): array {
		// WF2: strip caller input to the explicit MUTABLE_FIELDS allowlist
		// before merging, so new schema properties added in future cannot
		// become unintended write channels via implicit array_merge.
		$clientInput = array_intersect_key($this->collectPayload(), array_flip(self::MUTABLE_FIELDS));
		$payload = array_merge($current, $clientInput);
		unset($payload['@self']);

		// Preserve immutable fields.
		$payload['application'] = $current['application'] ?? null;
		$payload['id'] = $currentUuid;

		// Cycle guard on cross-row.
		$this->guardPromotesTo(currentUuid: $currentUuid, proposedPromotesTo: ($payload['promotesTo'] ?? null));

		return $this->versionService->onSave(current: $current, next: $payload);
	}//end buildUpdatePayload()

	/**
	 * Refuse a non-owner's change to the manifest of the app's production
	 * version: editors make their changes on a draft version, which an owner
	 * releases (REQ-BQCV-027). No admin bypass, as for promoting onto
	 * production. A save that leaves the manifest as it was passes.
	 *
	 * @param array<string,mixed> $application The parent Application.
	 * @param array<string,mixed> $current     The stored version.
	 * @param array<string,mixed> $payload     The version being written.
	 *
	 * @return JSONResponse|null The 403, or null when the write may proceed.
	 *
	 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/version-lifecycle-ui/spec.md#requirement-a-change-goes-live-only-when-an-owner-releases-it-req-bqcv-027
	 * @SuppressWarnings(PHPMD.StaticAccess) ProductionVersion::isProduction() is pure.
	 */
	private function refuseLiveChange(array $application, array $current, array $payload): JSONResponse|null {
		if (ProductionVersion::isProduction(application: $application, version: ($current['id'] ?? $current['uuid'] ?? null)) === false) {
			return null;
		}

		$before = $this->versionService->hashManifest(manifest: ($this->manifestOf(version: $current) ?? []));
		$after  = $this->versionService->hashManifest(manifest: ($this->manifestOf(version: $payload) ?? []));
		if ($before === $after || $this->isOwner(application: $application, user: $this->userSession->getUser()) === true) {
			return null;
		}

		return $this->errorResponse(
			code: LiveVersionWriteGuard::CODE,
			detail: LiveVersionWriteGuard::MESSAGE,
			status: Http::STATUS_FORBIDDEN
		);
	}//end refuseLiveChange()

	/**
	 * The manifest of a version row, or null when it holds none.
	 *
	 * @param array<string,mixed> $version The version row.
	 *
	 * @return array<mixed>|null
	 */
	private function manifestOf(array $version): ?array {
		$manifest = ($version['manifest'] ?? null);
		if (is_array($manifest) === true) {
			return $manifest;
		}

		return null;
	}//end manifestOf()

	/**
	 * Refuse a write that adds, changes or removes code unless an app owner
	 * makes it and the instance allows code on pages (pages-custom-code D6).
	 *
	 * A write that leaves every code-bearing key as it was passes. There is no
	 * admin bypass: a Nextcloud administrator who is not an owner of the app
	 * cannot write code into it, the same rule as the manifest save.
	 *
	 * @param array<string,mixed> $application The parent Application.
	 * @param array<mixed>|null   $before      The stored manifest, or null when there is none.
	 * @param array<mixed>        $after       The manifest being written.
	 *
	 * @return JSONResponse|null The 403, or null when the write may proceed.
	 *
	 * @spec openspec/changes/archive/2026-11-24-pages-custom-code/specs/page-custom-code/spec.md#requirement-only-owners-write-code-and-only-when-allowed-req-bqcc-005
	 */
	private function refuseCodeChange(array $application, array|null $before, array $after): JSONResponse|null {
		if ($this->codeGuard->changesCode(before: $before, after: $after) === false) {
			return null;
		}

		if ($this->appConfig?->getValueBool(AppIdentity::APP_ID, PageCodeGuard::SETTING, false) !== true) {
			return new JSONResponse(
				data: ['error' => 'forbidden', 'code' => 'buildiq.code.disabled', 'message' => 'Code on pages is switched off for this instance.'],
				statusCode: Http::STATUS_FORBIDDEN
			);
		}

		if ($this->isOwner(application: $application, user: $this->userSession->getUser()) === true) {
			return null;
		}

		return new JSONResponse(
			data: ['error' => 'forbidden', 'code' => 'buildiq.code.owners_only', 'message' => 'Only app owners can add code to a page.'],
			statusCode: Http::STATUS_FORBIDDEN
		);
	}//end refuseCodeChange()

	/**
	 * Whether the user is an owner of the Application, by name or by group. No admin bypass.
	 *
	 * @param array<string,mixed> $application The parent Application.
	 * @param IUser|null          $user        The caller, or null when nobody is signed in.
	 *
	 * @return bool True for an owner.
	 */
	private function isOwner(array $application, IUser|null $user): bool {
		if ($user === null) {
			return false;
		}

		$owners = $this->collectAuthorisedPrincipals(application: $application, roles: ['owners']);

		return in_array($user->getUID(), $owners['users'], true) === true
			|| count(array_intersect($this->getUserGroupIds(user: $user), $owners['groups'])) > 0;
	}//end isOwner()

	/**
	 * Refuse a promotesTo target that would close a promotion cycle.
	 *
	 * @param string $currentUuid        The current version uuid.
	 * @param mixed  $proposedPromotesTo The proposed promotesTo value.
	 *
	 * @return void
	 *
	 * @throws \RuntimeException When the target closes a cycle.
	 */
	private function guardPromotesTo(string $currentUuid, mixed $proposedPromotesTo): void {
		if (is_string($proposedPromotesTo) === false) {
			return;
		}

		$cycleTarget = $proposedPromotesTo;
		if ($cycleTarget === '') {
			$cycleTarget = null;
		}

		$this->versionService->guardNoCycle(
			currentUuid: $currentUuid,
			proposedTargetUuid: $cycleTarget
		);
	}//end guardPromotesTo()

	/**
	 * Take the update lock on a version.
	 *
	 * `lockObject()` is declared on ObjectServiceInterface, so no
	 * method_exists() probe guards it.
	 *
	 * @param string $currentUuid The version uuid; empty skips the lock.
	 * @param string $versionSlug The version slug, for the conflict message.
	 *
	 * @return bool|JSONResponse Whether a lock was taken, or the 409 response.
	 */
	private function lockForUpdate(string $currentUuid, string $versionSlug): bool|JSONResponse {
		if ($currentUuid === '') {
			return false;
		}

		try {
			$this->objectService->lockObject(
				new LockRequest(identifier: $currentUuid, process: 'buildiq.controller-update', duration: 15)
			);
		} catch (Throwable $lockError) {
			return $this->errorResponse(
				code: 'version_locked',
				detail: 'Version ' . $versionSlug . ' is currently locked by another writer. Retry after a moment.',
				status: Http::STATUS_CONFLICT
			);
		}

		return true;
	}//end lockForUpdate()

	/**
	 * Release the update lock when one was taken; a failed release is logged.
	 *
	 * @param string $currentUuid The version uuid.
	 * @param bool   $locked      Whether the lock was taken.
	 *
	 * @return void
	 */
	private function releaseUpdateLock(string $currentUuid, bool $locked): void {
		if ($locked === false) {
			return;
		}

		try {
			$this->objectService->unlockObject(new UnlockRequest(identifier: $currentUuid));
		} catch (Throwable $unlockErr) {
			$this->logger->warning(
				'Buildiq: failed to release update lock on ' . $currentUuid . ': ' . $unlockErr->getMessage()
			);
		}
	}//end releaseUpdateLock()

	/**
	 * Delete an ApplicationVersion using the requested strategy (spec REQ-OBV-108).
	 *
	 * Accepts the `strategy` query parameter (`delete-now |
	 * orphan-grace | keep-register`). Missing/unknown values yield 400.
	 * Attempts to delete the parent Application's production version
	 * yield 422.
	 *
	 * @param string $appSlug Parent Application slug
	 * @param string $versionSlug ApplicationVersion slug
	 *
	 * @return JSONResponse 204 on success, error envelope otherwise
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-25
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 10, period: 60)]
	public function destroy(string $appSlug, string $versionSlug): JSONResponse {
		$authError = $this->requireRole(slug: $appSlug, roles: self::WRITE_ROLES);
		if ($authError !== null) {
			return $authError;
		}

		$strategy = (string)$this->request->getParam('strategy', '');
		if ($strategy === '') {
			return $this->errorResponse(
				code: 'missing_strategy',
				detail: 'Query parameter `strategy` is required (delete-now | orphan-grace | keep-register).',
				status: Http::STATUS_BAD_REQUEST
			);
		}

		try {
			$current = $this->findVersionForApplication(slug: $appSlug, versionSlug: $versionSlug);
			if ($current === null) {
				return $this->errorResponse(code: 'not_found', detail: $versionSlug, status: Http::STATUS_NOT_FOUND);
			}

			$currentUuid = (string)($current['id'] ?? $current['uuid'] ?? '');

			$this->versionService->deleteVersion(versionUuid: $currentUuid, strategy: $strategy);

			return new JSONResponse(data: [], statusCode: Http::STATUS_NO_CONTENT);
		} catch (Throwable $e) {
			$this->logger->info(
				'Buildiq: ApplicationVersionsController::destroy refused for slug ' . $appSlug . '/' . $versionSlug . ': ' . $e->getMessage()
			);

			$message = $e->getMessage();
			$status = Http::STATUS_UNPROCESSABLE_ENTITY;
			$code = 'delete_failed';
			if (str_contains($message, 'Unknown deletion strategy') === true) {
				$status = Http::STATUS_BAD_REQUEST;
				$code = 'invalid_strategy';
			}

			return $this->errorResponse(code: $code, detail: $message, status: $status);
		}//end try
	}//end destroy()

	/**
	 * Release a version: set-as-production + publish + demote previous production.
	 *
	 * Owner-only with NO admin bypass (REQ-OBV-110 scenario 4): a Nextcloud admin
	 * who is not an owner of this Application cannot release. Delegates the
	 * cross-row mutation (publish chosen + move productionVersion pointer + archive
	 * previous production) to {@see ApplicationVersionService::releaseVersion()}.
	 *
	 * @param string $appSlug Parent Application slug
	 * @param string $versionSlug ApplicationVersion slug to release
	 *
	 * @return JSONResponse 200 with the release result, or an error envelope
	 *
	 * @spec openspec/specs/application-versions/spec.md
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ReleaseOverride::fromRequest() is a pure value-object factory.
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 10, period: 60)]
	public function release(string $appSlug, string $versionSlug): JSONResponse {
		$auth = $this->authorizeRelease(appSlug: $appSlug);
		if ($auth instanceof JSONResponse) {
			return $auth;
		}

		try {
			return $this->releaseVersionOf(auth: $auth, versionSlug: $versionSlug);
		} catch (Throwable $e) {
			return $this->releaseFailure(error: $e, slug: $appSlug . '/' . $versionSlug);
		}
	}//end release()

	/**
	 * Resolve the signed-in owner and the Application a release is for.
	 *
	 * @param string $appSlug Parent Application slug
	 *
	 * @return array{user: IUser, application: array<string,mixed>}|JSONResponse The caller and Application, or the refusal
	 */
	private function authorizeRelease(string $appSlug): array|JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return $this->errorResponse(code: 'unauthenticated', status: Http::STATUS_UNAUTHORIZED);
		}

		$application = $this->loadApplication(slug: $appSlug);
		if ($application === null) {
			return $this->errorResponse(code: 'not_found', detail: 'Application ' . $appSlug . ' not found', status: Http::STATUS_NOT_FOUND);
		}

		if ($this->isOwnerStrict(application: $application, user: $user) === false) {
			return $this->errorResponse(code: 'buildiq.rbac.not_owner', status: Http::STATUS_FORBIDDEN);
		}

		return ['user' => $user, 'application' => $application];
	}//end authorizeRelease()

	/**
	 * Release one version of the authorised Application.
	 *
	 * @param array{user: IUser, application: array<string,mixed>} $auth The authorizeRelease() result.
	 * @param string $versionSlug ApplicationVersion slug to release
	 *
	 * @return JSONResponse 200 with the release result, or 404 for an unknown version
	 */
	private function releaseVersionOf(array $auth, string $versionSlug): JSONResponse {
		$application = $auth['application'];
		$version = $this->findVersionRowBySlug(application: $application, versionSlug: $versionSlug);
		if ($version === null) {
			return $this->errorResponse(code: 'not_found', detail: $versionSlug, status: Http::STATUS_NOT_FOUND);
		}

		// The caller is an owner (checked in authorizeRelease), so an override is theirs to give.
		$result = $this->versionService->releaseVersion(
			applicationUuid: (string)($application['id'] ?? $application['uuid'] ?? ''),
			versionUuid: (string)($version['id'] ?? $version['uuid'] ?? ''),
			request: $this->releaseRequest(user: $auth['user'])
		);

		return new JSONResponse(data: $result, statusCode: Http::STATUS_OK);
	}//end releaseVersionOf()

	/**
	 * The release override the request asks for, given by an owner.
	 *
	 * @param string $userId The owner's user id.
	 *
	 * @return ReleaseOverride|null Null when the request carries no override
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ReleaseOverride::fromRequest() is a pure value-object factory.
	 */
	private function ownerOverride(string $userId): ?ReleaseOverride {
		return ReleaseOverride::fromRequest(param: $this->request->getParam('override'), userId: $userId, byOwner: true);
	}//end ownerOverride()

	/**
	 * The error response for a refused or failed release.
	 *
	 * @param Throwable $error The thrown refusal.
	 * @param string    $slug  `<application>/<version>` for the log line.
	 *
	 * @return JSONResponse
	 */
	private function releaseFailure(Throwable $error, string $slug): JSONResponse {
		if ($error instanceof ReleaseTestsFailedException) {
			return new JSONResponse(
				data: ['error' => $error->getErrorCode(), 'detail' => $error->getMessage(), 'testRun' => $error->getRun()],
				statusCode: Http::STATUS_UNPROCESSABLE_ENTITY
			);
		}

		if ($error instanceof ReleaseOverrideRefusedException) {
			return $this->errorResponse(code: $error->getErrorCode(), detail: $error->getMessage(), status: $error->getStatus());
		}

		$this->logger->info('Buildiq: ApplicationVersionsController::release refused for slug ' . $slug . ': ' . $error->getMessage());

		return $this->errorResponse(code: 'release_failed', detail: $error->getMessage(), status: Http::STATUS_UNPROCESSABLE_ENTITY);
	}//end releaseFailure()

	/**
	 * The release as the caller asked for it: who, their notes and their override.
	 *
	 * The caller is an owner (release() checks it first), so an override is theirs to give.
	 *
	 * @param IUser $user The releasing owner.
	 *
	 * @return ReleaseRequest
	 *
	 * @spec openspec/specs/openbuild-runtime/spec.md#requirement-versionhistoryvue-lists-snapshots-for-an-application
	 * @SuppressWarnings(PHPMD.StaticAccess) ReleaseOverride::fromRequest() is a pure value-object factory.
	 */
	private function releaseRequest(IUser $user): ReleaseRequest {
		return new ReleaseRequest(
			publishedBy: $user->getUID(),
			notes: $this->releaseNotes(),
			override: $this->ownerOverride(userId: $user->getUID())
		);
	}//end releaseRequest()

	/**
	 * The release notes the caller sent with a release, or null.
	 *
	 * @return string|null The notes as a string, or null when none (or not a string) were sent
	 *
	 * @spec openspec/specs/openbuild-runtime/spec.md#requirement-versionhistoryvue-lists-snapshots-for-an-application
	 */
	private function releaseNotes(): ?string {
		$notes = $this->request->getParam('notes');
		if (is_string($notes) === false) {
			return null;
		}

		return $notes;
	}//end releaseNotes()

	/**
	 * Resolve the register of the Application's current production version.
	 *
	 * Handles both the UUID-string and the inline-embedded-object shapes of
	 * `Application.productionVersion`. Returns null when there is no production
	 * version or it carries no register — the caller turns that into a 422.
	 *
	 * @param array<string,mixed> $application Normalised Application data
	 *
	 * @return string|null The production version's register slug, or null
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function resolveProductionRegister(array $application): ?string {
		$productionVersion = ($application['productionVersion'] ?? null);

		if (is_array($productionVersion) === true) {
			$register = (string)($productionVersion['register'] ?? '');
			if ($register !== '') {
				return $register;
			}

			return null;
		}

		$versionUuid = (string)($productionVersion ?? '');
		if ($versionUuid === '') {
			return null;
		}

		return $this->registerOfVersion(versionUuid: $versionUuid);
	}//end resolveProductionRegister()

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
				$this->registerMapper->find(
					ApplicationVersionServiceInterface::REGISTER_SLUG,
					_multitenancy: false
				)->getId(),
				$this->schemaMapper->find($schemaSlug, _multitenancy: false)->getId(),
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
	private function findVersionRowBySlug(array $application, string $versionSlug): ?array {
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
	private function versionRowsOf(array $application): ?array {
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
	 * Owner-only check with NO admin bypass (REQ-OBV-110).
	 *
	 * Unlike {@see requireRole()} (which grants an audited admin bypass), the
	 * release operation requires an explicit `owners` grant — Nextcloud admin
	 * power does not auto-authorise it.
	 *
	 * @param array<string,mixed> $application Normalised Application data
	 * @param IUser $user The calling user
	 *
	 * @return bool True only when the caller is an owner principal
	 */
	private function isOwnerStrict(array $application, IUser $user): bool {
		return $this->holdsAnyRole(authorised: $this->collectAuthorisedPrincipals(application: $application, roles: ['owners']), user: $user);
	}//end isOwnerStrict()

	/**
	 * Resolve the parent Application by slug, returning a normalised array.
	 *
	 * @param string $slug Parent Application slug
	 *
	 * @return array<string,mixed>|null Application record or null when missing
	 */
	private function loadApplication(string $slug): ?array {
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
	private function findVersionForApplication(string $slug, string $versionSlug): ?array {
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
	 * The first object of a schema in buildiq's register matching the filters.
	 *
	 * @param string $schemaSlug The schema to search.
	 * @param array<string,string> $filters Property filters, added after the `@self` scope.
	 *
	 * @return array<string,mixed>|null The normalised object, or null on a miss
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function findFirst(string $schemaSlug, array $filters): ?array {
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
	 * Verify the current user has any of the named roles on the parent Application.
	 *
	 * Admin callers pass via an audited bypass that writes both to the OR
	 * per-object audit trail (REQ-OBRBAC-006, issue #162) and to the PSR log
	 * so the permission-history panel shows version-level admin operations.
	 *
	 * @param string $slug Parent Application slug
	 * @param array<int,string> $roles List of role names (`owners`, `editors`, `viewers`)
	 *
	 * @return JSONResponse|null Null on allow, 401/403/404 envelope on deny
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-47
	 */
	private function requireRole(string $slug, array $roles): ?JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return $this->errorResponse(code: 'unauthenticated', status: Http::STATUS_UNAUTHORIZED);
		}

		$application = $this->loadApplication(slug: $slug);
		if ($application === null) {
			return $this->errorResponse(
				code: 'not_found',
				detail: 'Application ' . $slug . ' not found',
				status: Http::STATUS_NOT_FOUND
			);
		}

		if ($this->groupManager->isInGroup($user->getUID(), self::ADMIN_GROUP) === true) {
			$this->recordAdminBypass(slug: $slug, actor: $user->getUID());
			return null;
		}

		if ($this->holdsAnyRole(authorised: $this->collectAuthorisedPrincipals(application: $application, roles: $roles), user: $user) === true) {
			return null;
		}

		return $this->errorResponse(
			code: 'buildiq.rbac.no_role',
			status: Http::STATUS_FORBIDDEN
		);
	}//end requireRole()

	/**
	 * Record an admin-bypass event in the OR audit trail and the PSR log.
	 *
	 * Mirrors ApplicationsController::recordAdminBypass so that version-level
	 * admin bypasses surface in the permission-history panel (REQ-OBRBAC-006,
	 * issue #162). Falls back to PSR-only when the audit mapper is unavailable.
	 *
	 * @param string $slug The slug used in the audit envelope
	 * @param string $actor The bypassing user's UID
	 *
	 * @return void
	 */
	private function recordAdminBypass(string $slug, string $actor): void {
		$timestamp = (new DateTimeImmutable())->format(DateTimeInterface::ATOM);
		$context = [
			'event' => self::EVENT_ADMIN_BYPASS,
			'actor' => $actor,
			'slug' => $slug,
			'timestamp' => $timestamp,
			'surface' => 'ApplicationVersionsController',
		];

		if ($this->auditTrailMapper !== null) {
			try {
				// Attempt to find the Application entity for the audit-trail key.
				$appEntity = $this->findApplicationEntity(slug: $slug);
				if ($appEntity instanceof ObjectEntity) {
					$this->auditTrailMapper->recordObjectEvent(
						event: new ObjectAuditEvent(object: $appEntity, action: self::EVENT_ADMIN_BYPASS, context: $context)
					);
					$this->logger->info('Buildiq: rbac.admin_bypass exercised', $context);
					return;
				}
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

		$this->logger->info('Buildiq: rbac.admin_bypass exercised', $context);
	}//end recordAdminBypass()

	/**
	 * Flatten the named role buckets into user / group principal lists.
	 *
	 * Mirrors ApplicationsController::collectAuthorisedGroups but accepts
	 * a role filter so read endpoints can include viewers while write
	 * endpoints exclude them.
	 *
	 * @param array<string,mixed> $application The Application data
	 * @param array<int,string> $roles Role names to include
	 *
	 * @return array{users: array<int,string>, groups: array<int,string>}
	 */
	private function collectAuthorisedPrincipals(array $application, array $roles): array {
		$permissions = ($application['permissions'] ?? []);
		if (is_array($permissions) === false) {
			return ['users' => [], 'groups' => []];
		}

		$userSet = [];
		$groupSet = [];
		foreach ($roles as $role) {
			$bucket = ($permissions[$role] ?? []);
			if (is_array($bucket) === false) {
				continue;
			}

			$this->absorbPrincipalBucket(bucket: $bucket, userSet: $userSet, groupSet: $groupSet);
		}

		return [
			'users' => array_keys($userSet),
			'groups' => array_keys($groupSet),
		];
	}//end collectAuthorisedPrincipals()

	/**
	 * Classify a permission-role bucket into user-UID and group-GID sets.
	 *
	 * @param array<int,mixed> $bucket The raw bucket (owners/editors/viewers entries)
	 * @param array<string,bool> $userSet Accumulating UID set (passed by reference)
	 * @param array<string,bool> $groupSet Accumulating GID set (passed by reference)
	 *
	 * @return void
	 */
	private function absorbPrincipalBucket(array $bucket, array &$userSet, array &$groupSet): void {
		foreach ($bucket as $principal) {
			if (is_string($principal) === false || $principal === '') {
				continue;
			}

			if (str_starts_with($principal, 'user:') === true) {
				$uid = substr($principal, 5);
				if ($uid !== '') {
					$userSet[$uid] = true;
				}

				continue;
			}

			$gid = $principal;
			if (str_starts_with($principal, 'group:') === true) {
				$gid = substr($principal, 6);
			}

			if ($gid !== '') {
				$groupSet[$gid] = true;
			}
		}//end foreach
	}//end absorbPrincipalBucket()

	/**
	 * Read the current user's group GIDs.
	 *
	 * @param IUser $user The Nextcloud user
	 *
	 * @return array<int,string>
	 */
	private function getUserGroupIds(IUser $user): array {
		$groups = $this->groupManager->getUserGroups($user);
		$ids = [];
		foreach ($groups as $group) {
			$ids[] = $group->getGID();
		}

		return $ids;
	}//end getUserGroupIds()

	/**
	 * Read the JSON / form payload from the current request.
	 *
	 * @return array<string,mixed>
	 */
	private function collectPayload(): array {
		$params = $this->request->getParams();
		unset($params['_route']);
		return $params;
	}//end collectPayload()

	/**
	 * Build a uniform error envelope.
	 *
	 * @param string $code Error code
	 * @param string|null $detail Optional detail message
	 * @param int $status HTTP status code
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
	 * The Application entity with this slug, for the admin-bypass audit key.
	 *
	 * A lookup failure yields null: it must not abort the bypass audit.
	 *
	 * @param string $slug The Application slug
	 *
	 * @return ObjectEntity|null The entity, or null when absent or unreadable
	 */
	private function findApplicationEntity(string $slug): ?ObjectEntity {
		try {
			$registerId = $this->registerMapper->find(ApplicationVersionServiceInterface::REGISTER_SLUG, _multitenancy: false)->getId();
			$schemaId = $this->schemaMapper->find(ApplicationVersionServiceInterface::APPLICATION_SCHEMA, _multitenancy: false)->getId();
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
	private function registerOfVersion(string $versionUuid): ?string {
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

	/**
	 * Whether the user, directly or through a group, holds one of the roles.
	 *
	 * @param array{users: array<int,string>, groups: array<int,string>} $authorised The principals in the accepted roles
	 * @param IUser                                                       $user       The calling user
	 *
	 * @return bool True when the user or one of their groups is in a role bucket
	 */
	private function holdsAnyRole(array $authorised, IUser $user): bool {
		if (in_array($user->getUID(), $authorised['users'], true) === true) {
			return true;
		}

		return (count(array_intersect($this->getUserGroupIds(user: $user), $authorised['groups'])) > 0);
	}//end holdsAnyRole()
}//end class
