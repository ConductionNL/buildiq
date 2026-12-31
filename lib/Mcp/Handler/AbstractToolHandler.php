<?php

/**
 * Abstract base class for Buildiq MCP tool handlers.
 *
 * Provides the shared utilities (slug validation, auth check, error envelope,
 * toArray/extractUuid coercion, deep-link builder, per-Application RBAC) that
 * every concrete handler needs, eliminating duplication across the handler family.
 *
 * @category Service
 * @package  OCA\Buildiq\Mcp\Handler
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Mcp\Handler;

use OCA\Buildiq\Kernel\Contracts\PermissionResolverInterface;
use OCA\Buildiq\Service\AdminBypass;
use OCA\Buildiq\Service\PageCodeGuard;
use OCA\Buildiq\Service\AppOrganisationGuard;
use OCA\Buildiq\Service\LiveVersionWriteGuard;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\AuditTrail\ObjectAuditEvent;
use OCA\OpenRegister\Db\AuditTrailMapper;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\LockRequest;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\UnlockRequest;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use OCA\Buildiq\Support\SlugSearch;

/**
 * Abstract base for all Buildiq MCP tool handler classes.
 *
 * Concrete handlers extend this and implement handle(array $args): array.
 */
abstract class AbstractToolHandler {

	protected const REGISTER_SLUG = 'buildiq';

	/**
	 * Roles that grant write access to an Application.
	 *
	 * @var array<int, string>
	 */
	private const WRITE_ROLES = ['owners', 'editors'];

	/**
	 * Constructor.
	 *
	 * @param IUserSession $userSession User session used to resolve the current authenticated user.
	 * @param ContainerInterface $container DI container used to resolve OpenRegister services lazily.
	 * @param LoggerInterface $logger PSR logger used for non-fatal warnings and error logging.
	 * @param IGroupManager $groupManager Group manager used for admin and group membership checks.
	 * @param ObjectServiceInterface $objectService OpenRegister's published object contract (ADR-084) — the ONE way a handler reaches OR data.
	 * @param PermissionResolverInterface $permissionResolver Shared permission-grammar resolver (H1 fix).
	 * @param AuditTrailMapper|null $auditTrailMapper Optional OR audit-trail writer for admin-bypass parity (L2).
	 */
	public function __construct(
		protected readonly IUserSession $userSession,
		protected readonly ContainerInterface $container,
		protected readonly LoggerInterface $logger,
		protected readonly IGroupManager $groupManager,
		// PROTECTED, not private: subclasses used to resolve the very same
		// service out of the container by string name (ADR-083 rule 1
		// violation — the dependency was declared nowhere a reader or a gate
		// could see it) while this constructor-injected contract sat unused
		// beside them. One injected dependency, one way in.
		protected readonly ObjectServiceInterface $objectService,
		protected readonly ?PermissionResolverInterface $permissionResolver = null,
		protected readonly ?AuditTrailMapper $auditTrailMapper = null,
	) {
	}//end __construct()

	/**
	 * Execute the tool logic for the given arguments.
	 *
	 * @param array<string, mixed> $args Raw MCP tool arguments.
	 *
	 * @return array<string, mixed>
	 */
	abstract public function handle(array $args): array;

	/**
	 * Build a uniform MCP error envelope.
	 *
	 * @param string $error Machine-readable error code.
	 * @param string $message Human-readable, end-user-safe error message.
	 *
	 * @return array{isError: true, error: string, message: string}
	 */
	protected function errorResult(string $error, string $message): array {
		return ['isError' => true, 'error' => $error, 'message' => $message];
	}//end errorResult()

	/**
	 * Return the authenticated user's UID, or null if there is no session user.
	 *
	 * @return string|null
	 */
	protected function requireAuthenticatedUser(): ?string {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return null;
		}

		$uid = $user->getUID();
		if ($uid === '') {
			return null;
		}

		return $uid;
	}//end requireAuthenticatedUser()

	/**
	 * Check whether the current user is an NC admin.
	 *
	 * Returns a forbidden error envelope when the user is not signed in or is not
	 * an admin. Returns null on success.
	 *
	 * @return array{isError: true, error: string, message: string}|null Null on allow.
	 */
	protected function requireAdminUser(): ?array {
		$uid = $this->requireAuthenticatedUser();
		if ($uid === null) {
			return $this->errorResult(error: 'forbidden', message: 'You must be signed in.');
		}

		if ($this->groupManager->isAdmin($uid) === false) {
			return $this->errorResult(
				error: 'forbidden',
				message: 'This operation requires Nextcloud admin privileges.'
			);
		}

		return null;
	}//end requireAdminUser()

	/**
	 * Verify the current user holds an owners or editors role on the Application
	 * identified by $appSlug.
	 *
	 * When $adminBypass is Allowed (the default) NC admins pass without needing
	 * an explicit role entry. Set it to false for promotion (spec REQ-OBVP-007).
	 *
	 * Returns a forbidden/not_found error envelope on denial, null on allow.
	 *
	 * @param string $appSlug Slug of the target Application.
	 * @param AdminBypass $adminBypass Whether NC admin group membership grants access.
	 *
	 * @return array{isError: true, error: string, message: string}|null Null on allow.
	 */
	protected function requireWriteRole(string $appSlug, AdminBypass $adminBypass = AdminBypass::Allowed): ?array {
		$uid = $this->requireAuthenticatedUser();
		if ($uid === null) {
			return $this->errorResult(error: 'forbidden', message: 'You must be signed in.');
		}

		$app = $this->findVisibleAppBySlug(appSlug: $appSlug);
		if ($app === null) {
			return $this->errorResult(error: 'not_found', message: "No virtual app found for slug '{$appSlug}'.");
		}

		if ($this->callerHasWriteRole(app: $app, uid: $uid, adminBypass: $adminBypass) === true) {
			// Record only a *genuine* admin bypass: an admin who would NOT pass
			// without admin-group membership (no owner/editor role on this app).
			// An admin who also holds a real role is exercising a legitimate grant,
			// not a bypass — auditing it would produce false compliance records
			// (harden-rules-authz-and-audit-parity, L2 / #5).
			$genuineBypass = $adminBypass === AdminBypass::Allowed
				&& $this->groupManager->isAdmin($uid) === true
				&& $this->callerHasWriteRole(app: $app, uid: $uid, adminBypass: AdminBypass::Denied) === false;
			if ($genuineBypass === true) {
				// Re-resolve the app as an ObjectEntity for the audit write.
				// searchObjectsBySlug returns rendered arrays (not ObjectEntity)
				// when the schema has property-level authorization or _extend/
				// _fields are in play, which would otherwise skip the audit; find()
				// returns a hydrated ObjectEntity regardless, at parity with the
				// Copilot path (harden-rules-authz-and-audit-parity, L2 / #3).
				$this->recordAdminBypass(appEntity: $this->appEntityOf(app: $app), appSlug: $appSlug, uid: $uid);
			}

			return null;
		}//end if

		return $this->errorResult(
			error: 'forbidden',
			message: "You do not have owner or editor access to application '{$appSlug}'."
		);

	}//end requireWriteRole()

	/**
	 * Find the Application by slug, as long as the caller's organisation may see it.
	 *
	 * Openbuild is a system-wide register (not org-scoped), so the organisation
	 * filter is bypassed and MCP callers in any org can resolve apps; the
	 * organisation scope is then checked before any role, admins included
	 * (REQ-BQOS-002).
	 *
	 * @param string $appSlug Slug of the target Application.
	 *
	 * @return array<string, mixed>|null The Application, or null when it is unknown or not visible.
	 *
	 * @spec openspec/changes/archive/2026-12-05-operate-organisation-scoped-apps/specs/organisation-scoped-apps/spec.md#requirement-a-scoped-app-is-invisible-to-other-organisations-req-bqos-002
	 */
	private function findVisibleAppBySlug(string $appSlug): ?array {
		$apps = self::appsWithSlug(objectService: $this->objectService, appSlug: $appSlug);
		if (is_array($apps) === false || $apps === []) {
			return null;
		}

		$app = $this->toArray(item: $apps[0]);
		if ($this->visibleToOrganisation(app: $app, caller: $this->userSession->getUser()) === false) {
			return null;
		}

		return $app;
	}//end findVisibleAppBySlug()

	/**
	 * Record an MCP admin-bypass to the OpenRegister per-object audit trail, at
	 * parity with the HTTP path (REQ-OBRBAC-007). Falls back to a PSR info log
	 * when the audit mapper or the app ObjectEntity is unavailable; an
	 * audit-write failure is logged at critical (a compliance gap) but never
	 * aborts the bypassed operation (harden-rules-authz-and-audit-parity, L2).
	 *
	 * @param mixed $appEntity The resolved Application (an ObjectEntity when available).
	 * @param string $appSlug The app slug.
	 * @param string $uid The admin actor UID.
	 *
	 * @return void
	 */
	protected function recordAdminBypass(mixed $appEntity, string $appSlug, string $uid): void {
		$context = [
			'event' => 'rbac.admin_bypass',
			'actor' => $uid,
			'appSlug' => $appSlug,
			'channel' => 'mcp',
		];

		if ($this->auditTrailMapper !== null && $appEntity instanceof ObjectEntity) {
			try {
				$this->auditTrailMapper->recordObjectEvent(
					event: new ObjectAuditEvent(object: $appEntity, action: 'rbac.admin_bypass', context: $context)
				);
				// Mirror to PSR at info so the bypass is also visible in log streams.
				$this->logger->info('Buildiq MCP: rbac.admin_bypass', $context);
				return;
			} catch (\Throwable $e) {
				// Audit-trail write failure is a compliance gap (system of record),
				// not a routine warning — emit at critical for ops alerting.
				$this->logger->critical(
					'Buildiq MCP: rbac.admin_bypass audit-trail write failed',
					array_merge($context, ['exception' => $e->getMessage()])
				);
				return;
			}
		}

		// No audit mapper / entity available — best-effort PSR log only.
		$this->logger->info('Buildiq MCP: rbac.admin_bypass', $context);

	}//end recordAdminBypass()

	/**
	 * Verify the current user holds ANY role (owner, editor, or viewer) on the Application.
	 *
	 * Used for read-level MCP tools (C1/C2 fix). NC admin bypass is NOT applied here
	 * — read access still requires an explicit role entry.
	 *
	 * Returns null on allow; forbidden/not_found error envelope on denial.
	 *
	 * @param array<string, mixed> $app Application data array.
	 *
	 * @return array{isError: true, error: string, message: string}|null Null on allow.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) LiveVersionWriteGuard::permissionsOf is a pure read of the permissions block.
	 */
	protected function requireAnyRoleOnApp(array $app): ?array {
		$uid = $this->requireAuthenticatedUser();
		$caller = $this->userSession->getUser();
		if ($uid === null || $caller === null) {
			return $this->errorResult(error: 'forbidden', message: 'You must be signed in.');
		}

		// Organisation scope before any role (REQ-BQOS-002): another
		// organisation's scoped app answers as an app that does not exist.
		if ($this->visibleToOrganisation(app: $app, caller: $caller) === false) {
			return $this->errorResult(error: 'not_found', message: "No published virtual app found for slug '" . (string)($app['slug'] ?? '') . "'.");
		}

		$permissions = LiveVersionWriteGuard::permissionsOf(application: $app);
		if ($this->hasAnyRole(app: $app, permissions: $permissions, caller: $caller, uid: $uid) === true) {
			return null;
		}

		return $this->errorResult(error: 'forbidden', message: 'You do not have access to this application.');

	}//end requireAnyRoleOnApp()

	/**
	 * Whether the caller may see the Application at all, by its organisation scope.
	 *
	 * A shared app passes without a lookup; a scoped one needs the guard, resolved
	 * lazily, to admit the caller, and an unresolvable guard fails closed.
	 *
	 * @param array<string, mixed> $app    The Application.
	 * @param IUser|null           $caller The caller.
	 *
	 * @return bool True when the app is visible to the caller.
	 *
	 * @spec openspec/changes/archive/2026-12-05-operate-organisation-scoped-apps/specs/organisation-scoped-apps/spec.md#requirement-a-scoped-app-is-invisible-to-other-organisations-req-bqos-002
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) AppOrganisationGuard::isShared() is a pure scope check with no collaborators.
	 */
	protected function visibleToOrganisation(array $app, ?IUser $caller): bool {
		if (AppOrganisationGuard::isShared(application: $app) === true) {
			return true;
		}

		try {
			$guard = $this->container->get(AppOrganisationGuard::class);
		} catch (\Throwable $e) {
			$this->logger->warning('Buildiq MCP: organisation guard unavailable; the scoped app is treated as not visible');
			return false;
		}

		return ($guard instanceof AppOrganisationGuard) === true && $guard->canSee(application: $app, user: $caller) === true;
	}//end visibleToOrganisation()

	/**
	 * Whether the caller holds ANY role on the Application.
	 *
	 * Extracted from {@see self::requireAnyRoleOnApp()}: the resolver-backed
	 * and legacy paths both yield a bool, so an early return expresses the
	 * choice without an else branch. Deny-by-default is preserved — every path
	 * still returns an explicit bool from a real check.
	 *
	 * @param array<string, mixed> $app Application data array.
	 * @param array<string, mixed> $permissions The Application's permissions block.
	 * @param IUser $caller The authenticated caller.
	 * @param string $uid The caller's UID.
	 *
	 * @return bool True when the caller holds owner, editor or viewer.
	 */
	private function hasAnyRole(array $app, array $permissions, IUser $caller, string $uid): bool {
		if ($this->permissionResolver === null) {
			return $this->callerHasWriteRole(app: $app, uid: $uid, adminBypass: AdminBypass::Allowed);
		}

		$userGroups = $this->permissionResolver->resolveUserGroups($caller);

		return $this->permissionResolver->matchesCaller(
			permissions: $permissions,
			caller: $caller,
			userGroups: $userGroups,
			allowAdminBypass: true,
			roles: ['owners', 'editors', 'viewers']
		);

	}//end hasAnyRole()

	/**
	 * Check whether the session caller holds any WRITE_ROLES entry on the Application.
	 *
	 * Delegates to PermissionResolver when available (H1 fix — unified grammar);
	 * falls back to the inline implementation for backward-compatibility in tests
	 * that construct handlers without the resolver.
	 *
	 * @param array<string, mixed> $app Application data.
	 * @param string $uid Caller's user ID.
	 * @param AdminBypass $adminBypass Whether NC admin bypass applies.
	 *
	 * @return bool
	 */
	private function callerHasWriteRole(array $app, string $uid, AdminBypass $adminBypass = AdminBypass::Allowed): bool {
		$caller = $this->userSession->getUser();
		if ($caller === null) {
			return false;
		}

		$permissions = ($app['permissions'] ?? []);
		if (is_array($permissions) === false) {
			return false;
		}

		if ($this->permissionResolver !== null) {
			$userGroups = $this->permissionResolver->resolveUserGroups($caller);
			return $this->permissionResolver->matchesCaller(
				permissions: $permissions,
				caller: $caller,
				userGroups: $userGroups,
				allowAdminBypass: $adminBypass === AdminBypass::Allowed,
				roles: self::WRITE_ROLES
			);
		}

		// Inline fallback (no resolver injected — used by tests that pre-date
		// the resolver injection).
		return $this->fallbackHasWriteRole(permissions: $permissions, uid: $uid, adminBypass: $adminBypass, caller: $caller);
	}//end callerHasWriteRole()

	/**
	 * The write-role check without a PermissionResolver.
	 *
	 * @param array<string, mixed> $permissions      The Application's permissions block.
	 * @param string               $uid              Caller's user ID.
	 * @param AdminBypass          $adminBypass      Whether NC admin bypass applies.
	 * @param IUser                $caller           The session caller.
	 *
	 * @return bool
	 */
	private function fallbackHasWriteRole(array $permissions, string $uid, AdminBypass $adminBypass, IUser $caller): bool {
		[$userSet, $groupSet] = $this->writePrincipals(permissions: $permissions);

		if (isset($userSet[$uid]) === true) {
			return true;
		}

		if ($adminBypass === AdminBypass::Allowed && $this->groupManager->isAdmin($uid) === true) {
			return true;
		}

		return $this->callerInGroupSet(caller: $caller, groupSet: $groupSet);
	}//end fallbackHasWriteRole()

	/**
	 * The users and groups named in the WRITE_ROLES buckets of a permissions block.
	 *
	 * @param array<string, mixed> $permissions The Application's permissions block.
	 *
	 * @return array{0: array<string, true>, 1: array<string, true>} The user set and the group set.
	 */
	private function writePrincipals(array $permissions): array {
		$sets = ['u' => [], 'g' => []];

		foreach (self::WRITE_ROLES as $role) {
			$bucket = ($permissions[$role] ?? []);
			if (is_array($bucket) === false) {
				continue;
			}

			foreach ($bucket as $principal) {
				$key = $this->classifyPrincipal(principal: $principal);
				if ($key !== []) {
					$sets[$key[0]][$key[1]] = true;
				}
			}
		}

		return [$sets['u'], $sets['g']];
	}//end writePrincipals()

	/**
	 * Classify one principal: `user:<uid>` is a user, `group:<gid>` or a bare id is a group.
	 *
	 * @param mixed $principal The principal entry.
	 *
	 * @return array{}|array{0: string, 1: string} ['u'|'g', id], or [] for an empty or non-string entry.
	 */
	private function classifyPrincipal(mixed $principal): array {
		if (is_string($principal) === false || $principal === '') {
			return [];
		}

		if (str_starts_with($principal, 'user:') === true) {
			return $this->keyedPrincipal(kind: 'u', id: substr($principal, 5));
		}

		if (str_starts_with($principal, 'group:') === true) {
			return $this->keyedPrincipal(kind: 'g', id: substr($principal, 6));
		}

		return $this->keyedPrincipal(kind: 'g', id: $principal);
	}//end classifyPrincipal()

	/**
	 * A classified principal, or [] when its id is empty.
	 *
	 * @param string $kind 'u' or 'g'.
	 * @param string $id   The user or group id.
	 *
	 * @return array{}|array{0: string, 1: string}
	 */
	private function keyedPrincipal(string $kind, string $id): array {
		if ($id === '') {
			return [];
		}

		return [$kind, $id];
	}//end keyedPrincipal()

	/**
	 * Whether the caller is in one of the groups.
	 *
	 * @param IUser               $caller   The caller.
	 * @param array<string, true> $groupSet The group ids.
	 *
	 * @return bool
	 */
	private function callerInGroupSet(IUser $caller, array $groupSet): bool {
		$userGroups = $this->groupManager->getUserGroups($caller);
		foreach ($userGroups as $group) {
			if ($group instanceof IUser === false && isset($groupSet[$group->getGID()]) === true) {
				return true;
			}
		}

		return false;
	}//end callerInGroupSet()

	/**
	 * Validate that a candidate string matches the Buildiq slug shape.
	 *
	 * @param string $candidate Candidate slug to validate.
	 *
	 * @return bool
	 */
	protected function isValidSlug(string $candidate): bool {
		if (strlen($candidate) < 2 || strlen($candidate) > 48) {
			return false;
		}

		return (bool)preg_match('/^[a-z0-9][a-z0-9-]*[a-z0-9]$/', $candidate);
	}//end isValidSlug()

	/**
	 * The first refusal for the app slug or a missing required argument, checked in the order given.
	 *
	 * @param string                $appSlug  The `appSlug` argument.
	 * @param array<string, string> $required The required arguments by name, in the order they are checked.
	 *
	 * @return string|null The refusal, or null when the slug is valid and every required argument is set.
	 */
	protected function firstArgumentRefusal(string $appSlug, array $required): ?string {
		if ($appSlug === '' || $this->isValidSlug(candidate: $appSlug) === false) {
			return "Invalid appSlug '{$appSlug}'.";
		}

		foreach ($required as $name => $value) {
			if ($value === '') {
				return $name . ' is required.';
			}
		}

		return null;
	}//end firstArgumentRefusal()

	/**
	 * Check manifest-size growth caps before a write.
	 *
	 * Enforces H4 caps:
	 *   - max 256 KB total manifest JSON size
	 *   - max 100 pages per manifest
	 *   - max 30 menu items per manifest
	 *   - max 50 widgets per page (pass $pageIdx for page-scoped check)
	 *
	 * Returns an `invalid_arguments` error envelope when a cap would be exceeded;
	 * null when all caps are satisfied.
	 *
	 * @param array<string, mixed> $manifest The NEW manifest after the proposed write.
	 * @param int|null $pageIdx Index of the page being written to (widgets cap).
	 *
	 * @return array{isError: true, error: string, message: string}|null Null on pass.
	 */
	protected function checkManifestCaps(array $manifest, ?int $pageIdx = null): ?array {
		$message = self::manifestCapMessage(manifest: $manifest, pageIdx: $pageIdx);
		if ($message === null) {
			return null;
		}

		return $this->errorResult(error: 'invalid_arguments', message: $message);
	}//end checkManifestCaps()

	/**
	 * Build a Nextcloud deep link into the Buildiq builder for the given application slug.
	 *
	 * @param string $slug Application slug (empty falls back to the app root).
	 *
	 * @return string
	 */
	protected function buildDeepLink(string $slug): string {
		if ($slug === '') {
			return '/apps/buildiq';
		}

		return "/apps/buildiq/builder/{$slug}";
	}//end buildDeepLink()

	/**
	 * Resolve the version a manifest edit writes to, together with its manifest.
	 *
	 * @param string $appSlug Application slug to resolve.
	 * @param string $versionSlug ApplicationVersion slug to resolve.
	 *
	 * @return array<string, mixed> The loadVersion() result plus `manifest`, or the error envelope.
	 */
	protected function loadManifestForEdit(string $appSlug, string $versionSlug): array {
		// ADR-083 rule 1 / ADR-084: use the constructor-injected contract
		// rather than reaching into the container by string name.
		$loaded = $this->loadVersion(objectService: $this->objectService, appSlug: $appSlug, versionSlug: $versionSlug);
		if (isset($loaded['error']) === true) {
			return $this->errorResult(error: $loaded['error'], message: $loaded['message']);
		}

		$loaded['manifest'] = (array)($loaded['version']['manifest'] ?? []);
		return $loaded;
	}//end loadManifestForEdit()

	/**
	 * Apply the manifest caps to an upsert that appended an entry.
	 *
	 * The caps only apply to an append, so an update of an existing entry
	 * always passes, even on a manifest that is already over a cap.
	 *
	 * @param array<string, mixed> $manifest The manifest after the upsert.
	 * @param bool $replaced True when an existing entry was replaced.
	 *
	 * @return array{isError: true, error: string, message: string}|null Null on pass.
	 */
	protected function appendCapError(array $manifest, bool $replaced): ?array {
		if ($replaced === true) {
			return null;
		}

		return $this->checkManifestCaps(manifest: $manifest);
	}//end appendCapError()

	/**
	 * A page or widget config from the copilot without code or expressions,
	 * and the notice for the plan's review when any were left out
	 * (pages-custom-code D6: the copilot and agents never write code).
	 *
	 * @param array<mixed> $config The config the tool was given.
	 *
	 * @return array{0: array<mixed>, 1: string|null}
	 *
	 * @spec openspec/changes/archive/2026-11-24-pages-custom-code/specs/page-custom-code/spec.md#requirement-only-owners-write-code-and-only-when-allowed-req-bqcc-005
	 */
	protected function withoutCode(array $config): array {
		[$cleaned, $removed] = (new PageCodeGuard())->stripConfig(config: $config);
		if ($removed === []) {
			return [$cleaned, null];
		}

		return [$cleaned, 'Code and expressions were left out (' . implode(', ', $removed) . '): app owners write code on a page.'];
	}//end withoutCode()

	/**
	 * withoutCode() for a config argument as the tool received it: anything but an array reads as [].
	 *
	 * @param mixed $config The config argument.
	 *
	 * @return array{0: array<mixed>, 1: string|null}
	 */
	protected function withoutCodeArg(mixed $config): array {
		if (is_array($config) === false) {
			$config = [];
		}

		return $this->withoutCode(config: $config);
	}//end withoutCodeArg()

	/**
	 * The leading keys of a successful upsert result.
	 *
	 * @param bool $replaced True when an existing entry was replaced.
	 *
	 * @return array{success: true, action: string}
	 */
	protected function upsertOutcome(bool $replaced): array {
		$action = 'created';
		if ($replaced === true) {
			$action = 'updated';
		}

		return ['success' => true, 'action' => $action];
	}//end upsertOutcome()

	/**
	 * Summarise the saved version for a tool result.
	 *
	 * @param array<string, mixed> $saved The saved ApplicationVersion.
	 * @param string $versionSlug The slug the caller asked for, used when the saved version carries none.
	 *
	 * @return array{uuid: string, slug: string}
	 */
	protected function versionSummary(array $saved, string $versionSlug): array {
		return [
			'uuid' => $this->extractUuid(item: $saved),
			'slug' => (string)($saved['slug'] ?? $versionSlug),
		];
	}//end versionSummary()

	/**
	 * Build an MCP "source" descriptor pointing at the Buildiq app deep link.
	 *
	 * @param string $uuid Application UUID.
	 * @param string $slug Application slug used to build the deep link.
	 * @param string $label Human-readable label for the source descriptor.
	 *
	 * @return array{type: string, uuid: string, url: string, label: string}
	 */
	protected function sourceDescriptor(string $uuid, string $slug, string $label): array {
		return ['type' => 'buildiq.application', 'uuid' => $uuid, 'url' => $this->buildDeepLink(slug: $slug), 'label' => $label];
	}//end sourceDescriptor()

	/**
	 * Coerce an OR entity, array, or generic value into an associative array.
	 *
	 * @param mixed $item Value to coerce.
	 *
	 * @return array<string, mixed>
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	protected function toArray(mixed $item): array {
		return ObjectRecord::castArray(object: $item);
	}//end toArray()

	/**
	 * Extract a UUID from a normalised OR object array.
	 *
	 * @param array<string, mixed> $item Normalised OR object as an associative array.
	 *
	 * @return string
	 */
	protected function extractUuid(array $item): string {
		$uuid = $item['uuid'] ?? $item['id'] ?? ($item['@self']['uuid'] ?? ($item['@self']['id'] ?? ''));
		return (string)$uuid;
	}//end extractUuid()

	/**
	 * Resolve <appSlug, versionSlug> to {version, appUuid, appName}, or {error, message}.
	 *
	 * @param object $objectService OpenRegister ObjectService instance.
	 * @param string $appSlug Application slug to resolve.
	 * @param string $versionSlug ApplicationVersion slug to resolve.
	 *
	 * @return array{version?: array, appUuid?: string, appName?: string, error?: string, message?: string}
	 */
	protected function loadVersion(object $objectService, string $appSlug, string $versionSlug): array {
		$apps = self::appsWithSlug(objectService: $objectService, appSlug: $appSlug);
		if (is_array($apps) === false || $apps === []) {
			return ['error' => 'not_found', 'message' => "No virtual app found for slug '{$appSlug}'."];
		}

		$app = $this->toArray(item: $apps[0]);
		$appUuid = $this->extractUuid(item: $app);

		$versions = (new SlugSearch(register: self::REGISTER_SLUG, schema: 'applicationVersion'))->run(
			objectService: $objectService,
			filters: ['application' => $appUuid, 'slug' => $versionSlug],
			rbac: true,
			multitenancy: false
		);
		if (is_array($versions) === false || $versions === []) {
			return ['error' => 'not_found', 'message' => "No version '{$versionSlug}' found for app '{$appSlug}'."];
		}

		return [
			'version' => $this->toArray(item: $versions[0]),
			'appUuid' => $appUuid,
			'appName' => (string)($app['name'] ?? $appSlug),
		];

	}//end loadVersion()

	/**
	 * Save an ApplicationVersion with a new manifest, protected by an OR
	 * object lock to serialise concurrent manifest mutations (issue #159).
	 *
	 * The lock is acquired before the read-modify-write cycle. If OR returns
	 * a contention error (another agent holds the lock), a
	 * RuntimeException with code 409 is thrown so callers can return an
	 * `isError` envelope without retrying blindly.
	 *
	 * H3: The `method_exists` guard that previously silently skipped locking
	 * when ObjectService lacked `lockObject` has been removed. OR has shipped
	 * `lockObject` since the concurrency-fix release; failing loudly (503) is
	 * safer than silently allowing last-writer-wins data loss.
	 *
	 * @param ObjectServiceInterface $objectService OpenRegister ObjectService instance.
	 * @param array<string, mixed> $version The existing ApplicationVersion as an associative array.
	 * @param array<string, mixed> $manifest The new manifest blob to write onto the version.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws \RuntimeException (code 409) when the version is locked by another writer.
	 * @throws \RuntimeException (code 503) when the ObjectService does not provide lockObject.
	 */
	protected function saveVersionManifest(ObjectServiceInterface $objectService, array $version, array $manifest): array {
		$versionUuid = $this->extractUuid(item: $version);

		// Acquire an OR optimistic lock before the write to prevent last-writer-
		// wins data loss when two concurrent MCP agents mutate the same version.
		// H3: guard removed — fail loudly (503) rather than silently skip locking.
		// A lock failure throws out of this block, so the write below only ever
		// runs with the lock held — no `$locked` flag is needed to decide whether
		// the finally must release it.
		try {
			$objectService->lockObject(
				new LockRequest(identifier: $versionUuid, process: 'buildiq.mcp-manifest-edit', duration: 30)
			);
		} catch (\Throwable $lockError) {
			$this->logger->warning(
				'Buildiq MCP: manifest lock contention on version ' . $versionUuid,
				['exception' => $lockError->getMessage()]
			);
			throw new RuntimeException(
				'Version ' . $versionUuid . ' is currently locked by another writer. Retry after a moment.',
				409,
				$lockError
			);
		}

		try {
			$payload = $version;
			$payload['manifest'] = $manifest;

			// Drop OR-internal `@self` / metadata keys that some readers tack on so
			// saveObject treats the input as a clean property bag.
			unset($payload['@self'], $payload['id'], $payload['uuid']);

			$saved = $objectService->saveObject(
				object: $payload,
				options: new ObjectSaveOptions(
					target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: 'applicationVersion'),
					uuid: $versionUuid
				)
			);

			return $this->toArray(item: $saved);
		} finally {
			try {
				$objectService->unlockObject(new UnlockRequest(identifier: $versionUuid));
			} catch (\Throwable $unlockError) {
				$this->logger->warning(
					'Buildiq MCP: failed to release manifest lock on ' . $versionUuid,
					['exception' => $unlockError->getMessage()]
				);
			}
		}//end try

	}//end saveVersionManifest()

	/**
	 * The Applications carrying a slug, RBAC on and organisation scoping off (checked by the callers).
	 *
	 * @param object $objectService OpenRegister ObjectService instance.
	 * @param string $appSlug       The Application slug.
	 *
	 * @return mixed The matches as OpenRegister answers them.
	 *
	 * @spec openspec/changes/archive/2026-12-05-operate-organisation-scoped-apps/specs/organisation-scoped-apps/spec.md#requirement-a-scoped-app-is-invisible-to-other-organisations-req-bqos-002
	 */
	private static function appsWithSlug(object $objectService, string $appSlug): mixed {
		return (new SlugSearch(register: self::REGISTER_SLUG, schema: 'built-app'))->run(
			objectService: $objectService,
			filters: ['slug' => $appSlug],
			rbac: true,
			multitenancy: false
		);
	}//end appsWithSlug()

	/**
	 * The first manifest cap a manifest breaks, as its message, or null when it keeps every cap:
	 * 256 KB in total, 100 pages, 30 menu items and, for the page being written, 50 widgets.
	 *
	 * @param array<string,mixed> $manifest The manifest about to be stored.
	 * @param int|null $pageIdx Index of the page being written, or null.
	 *
	 * @return string|null
	 */
	private static function manifestCapMessage(array $manifest, ?int $pageIdx): ?string {
		$json = json_encode($manifest);
		$pages = (array)($manifest['pages'] ?? []);
		$caps = [
			'Manifest exceeds maximum size of 256 KB.' => ($json !== false && strlen($json) > 256 * 1024),
			'Manifest exceeds maximum of 100 pages.' => (count($pages) > 100),
			'Manifest exceeds maximum of 30 menu items.' => (count((array)($manifest['menu'] ?? [])) > 30),
			'Page exceeds maximum of 50 widgets.' => (self::pageWidgetCount(pages: $pages, pageIdx: $pageIdx) > 50),
		];
		$broken = array_search(true, $caps, true);
		if (is_string($broken) === true) {
			return $broken;
		}

		return null;
	}//end manifestCapMessage()

	/**
	 * The app as a hydrated ObjectEntity for an audit write, or null when it cannot be found.
	 *
	 * @param array<string,mixed> $app The app as found by slug.
	 *
	 * @return mixed
	 */
	private function appEntityOf(array $app): mixed {
		try {
			return $this->objectService->find((string)($app['uuid'] ?? ($app['id'] ?? '')));
		} catch (\Throwable $e) {
			return null;
		}
	}//end appEntityOf()

	/**
	 * How many widgets the page being written carries, 0 when no page is being written.
	 *
	 * @param array<int|string,mixed> $pages The manifest's pages.
	 * @param int|null $pageIdx Index of the page being written, or null.
	 *
	 * @return int
	 */
	private static function pageWidgetCount(array $pages, ?int $pageIdx): int {
		if ($pageIdx === null) {
			return 0;
		}

		return count((array)($pages[$pageIdx]['config']['widgets'] ?? []));
	}//end pageWidgetCount()
}//end class
