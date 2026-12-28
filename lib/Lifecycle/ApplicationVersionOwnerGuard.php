<?php

/**
 * Buildiq ApplicationVersionOwnerGuard
 *
 * OpenRegister lifecycle guard for the destructive ApplicationVersion
 * transitions (publish, archive, reopen). Enforces that the caller holds the
 * `owners` role on the *parent* Application — closing the gap documented in the
 * Application schema's `authorization._note`, where OR's schema-level group
 * ACLs (create/update/delete = admin) cannot express the per-Application
 * owners/editors/viewers role rows stored in `permissions`.
 *
 * Per ADR-022/ADR-023 the real role rule lives here, in an app-registered,
 * default-secure, fail-closed `LifecycleGuardInterface` resolved by OR's
 * `LifecycleGuardRegistry` from the schema's
 * `x-openregister-lifecycle.transitions[*].requires` tag — NOT in a wrapper
 * around OR's REST endpoints and NOT in the descriptive `authorization` block
 * (which OR does not enforce for per-object role rows). The guard fires inside
 * OR's `LifecycleValidationListener` on every `publish` / `archive` / `reopen`
 * transition, so the OR write path itself is gated, not merely the in-app
 * controllers.
 *
 * Decision: Nextcloud admins are granted the transition as the audited
 * incident-response escape hatch (design.md Decision 5); every other caller
 * MUST be an owner of the parent Application. Resolving the version's
 * `application` relation prevents the IDOR where a caller who owns Application
 * B could drive a transition on a version belonging to Application A.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Lifecycle
 * @package  OCA\Buildiq\Lifecycle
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

namespace OCA\Buildiq\Lifecycle;

use OCA\Buildiq\Kernel\Contracts\ApplicationVersionServiceInterface;
use OCA\Buildiq\Kernel\Contracts\PermissionResolverInterface;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Lifecycle\GuardResult;
use OCA\OpenRegister\Lifecycle\LifecycleTransitionGuardInterface;
use OCP\IUser;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * Owner-only guard for the destructive ApplicationVersion transitions.
 *
 * Fails closed: any inability to resolve the caller or the parent Application
 * denies the transition, and a caller who is neither an owner of the parent
 * Application nor an NC admin is denied. When the parent Application carries no
 * `permissions` block (rechtenblok) at all — the shape of a programmatically /
 * synthetically created Application — only the audited NC-admin escape hatch is
 * granted; every ordinary caller is still denied.
 *
 * The parent `application`, the row's `scope` and its `owner` are read from
 * the stored version, not from the write that drives the transition.
 *
 * @spec openspec/changes/archive/2026-06-14-openbuild-rbac/tasks.md#2.1
 */
class ApplicationVersionOwnerGuard implements LifecycleTransitionGuardInterface {
	use DecidesOnStoredOwnership;

	/**
	 * The role buckets that authorise a destructive version transition.
	 *
	 * Per REQ-OBRBAC-004 publish / archive / reopen are owner-only.
	 *
	 * @var array<int, string>
	 */
	private const OWNER_ROLES = ['owners'];

	/**
	 * The version fields that decide whose row this is; read from the stored version.
	 *
	 * @return array<int, string>
	 */
	protected function storedOwnershipFields(): array {
		return ['application', 'scope', 'owner'];
	}//end storedOwnershipFields()

	/**
	 * Constructor.
	 *
	 * @param ObjectServiceInterface $objectService OR object surface used to load the parent Application.
	 * @param PermissionResolverInterface $permissionResolver Shared permission-grammar resolver (same grammar as the controllers).
	 * @param IUserManager $userManager Resolves the acting UID to an IUser for the resolver.
	 * @param LoggerInterface $logger PSR logger for fail-closed diagnostics.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ObjectServiceInterface $objectService,
		private readonly PermissionResolverInterface $permissionResolver,
		private readonly IUserManager $userManager,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Authorise a destructive ApplicationVersion transition.
	 *
	 * @param array<string, mixed> $object The ApplicationVersion payload at its current state.
	 * @param string $action The transition action (publish | archive | reopen).
	 * @param string $userId The acting user's UID.
	 *
	 * @return GuardResult Allow when the caller owns the parent Application (or
	 *                     is a Nextcloud admin exercising the audited escape
	 *                     hatch); deny — fail-closed — otherwise.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) GuardResult exposes only the static
	 *  allow()/deny() factories mandated by OpenRegister's contract.
	 *
	 * @spec openspec/changes/archive/2026-06-14-openbuild-rbac/tasks.md#2.1
	 */
	public function check(array $object, string $action, string $userId): GuardResult {
		$caller = $this->userManager->get($userId);
		if ($caller === null) {
			$this->logger->warning(
				'Buildiq ApplicationVersionOwnerGuard: could not resolve caller UID; denying transition',
				['uid' => $userId, 'action' => $action]
			);
			return GuardResult::deny('Uw gebruiker kon niet worden bepaald; transitie geweigerd.');
		}

		// User-scope branch (layered-versioned-app-deltas). A `scope: user` row
		// is a single user's personal delta — authorised iff the caller owns it
		// (audited NC-admin bypass aside) AND the parent Application still
		// permits per-user overrides. No group/owners-role logic applies to a
		// user row; the parent's `permissions` block is irrelevant here. Fails
		// closed: a foreign owner, an unresolvable parent, or a disabled flag
		// denies.
		if ((string)($object['scope'] ?? 'admin') === 'user') {
			return $this->checkUserScoped(object: $object, action: $action, caller: $caller, userId: $userId);
		}

		return $this->checkAppScoped(object: $object, action: $action, caller: $caller);
	}//end check()

	/**
	 * The transition check of an app-scoped row: the caller must hold the owner
	 * role on the parent Application (NC admins pass as the audited escape hatch).
	 *
	 * @param array<string, mixed> $object The ApplicationVersion payload.
	 * @param string               $action The transition being attempted.
	 * @param IUser                $caller The caller.
	 *
	 * @return GuardResult
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) GuardResult is the lifecycle engine's result value; its named constructors hold no collaborators.
	 */
	private function checkAppScoped(array $object, string $action, IUser $caller): GuardResult {
		$application = $this->loadParentApplication(version: $object);
		if ($application === null) {
			$this->logger->warning(
				'Buildiq ApplicationVersionOwnerGuard: parent Application unresolved; denying transition',
				['action' => $action, 'application' => ($object['application'] ?? null)]
			);
			return GuardResult::deny(
				'De bovenliggende applicatie kon niet worden bepaald; transitie geweigerd.'
			);
		}

		$permissions = ($application['permissions'] ?? []);
		if (is_array($permissions) === false || $permissions === []) {
			return $this->checkWithoutPermissions(application: $application, action: $action, caller: $caller);
		}

		// Owner role required. NC admins are granted as the audited
		// incident-response escape hatch (design.md Decision 5); the
		// PermissionResolver writes no audit here — OR's per-object change
		// trail records the transition itself.
		$userGroups = $this->permissionResolver->resolveUserGroups(user: $caller);
		$allowed = $this->permissionResolver->matchesCaller(
			permissions: $permissions,
			caller: $caller,
			userGroups: $userGroups,
			allowAdminBypass: true,
			roles: self::OWNER_ROLES
		);

		if ($allowed === true) {
			return GuardResult::allow();
		}

		return GuardResult::deny(
			'U mag deze versie niet ' . $action . '. Alleen een eigenaar van de bovenliggende '
			. 'applicatie (of een beheerder) is gemachtigd voor publiceren, archiveren of heropenen.'
		);
	}//end checkAppScoped()

	/**
	 * The transition check of a `scope: user` row: the caller must own the delta
	 * and the parent Application must still permit per-user overrides.
	 *
	 * @param array<string, mixed> $object The ApplicationVersion payload.
	 * @param string               $action The transition being attempted.
	 * @param IUser                $caller The caller.
	 * @param string               $userId The caller's UID as the transition named it.
	 *
	 * @return GuardResult
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) GuardResult is the lifecycle engine's result value; its named constructors hold no collaborators.
	 */
	private function checkUserScoped(array $object, string $action, IUser $caller, string $userId): GuardResult {
		if ($this->permissionResolver->matchesUserScopeOwner(version: $object, caller: $caller) === false) {
			$this->logger->warning(
				'Buildiq ApplicationVersionOwnerGuard: non-owner denied on user-scoped delta',
				['action' => $action, 'uid' => $userId]
			);
			return GuardResult::deny(
				'U mag deze persoonlijke aanpassing niet ' . $action . '; alleen de eigenaar is gemachtigd.'
			);
		}

		$parent = $this->loadParentApplication(version: $object);
		$flag = ($parent['allowUserOverrides'] ?? false);
		// An NC admin keeps the audited escape hatch even when the flag is off.
		if ($flag !== true && $this->permissionResolver->isAdmin(caller: $caller) === false) {
			$this->logger->warning(
				'Buildiq ApplicationVersionOwnerGuard: user-scoped transition denied — '
				. 'parent app does not allow user overrides',
				['action' => $action, 'uid' => $userId]
			);
			return GuardResult::deny(
				'Deze app staat geen persoonlijke aanpassingen (meer) toe; transitie geweigerd.'
			);
		}

		return GuardResult::allow();
	}//end checkUserScoped()

	/**
	 * The transition check when the parent Application has no permissions block:
	 * only the audited NC-admin escape hatch passes.
	 *
	 * @param array<string, mixed> $application The parent Application.
	 * @param string               $action      The transition being attempted.
	 * @param IUser                $caller      The caller.
	 *
	 * @return GuardResult
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) GuardResult is the lifecycle engine's result value; its named constructors hold no collaborators.
	 */
	private function checkWithoutPermissions(array $application, string $action, IUser $caller): GuardResult {
		// No rechtenblok (permissions block). This is the shape of a
		// programmatically / synthetically created Application — e.g. one
		// seeded via `occ`, an import pipeline, or the App Host engine —
		// that never went through the controller path which materialises
		// the owners/editors/viewers role rows. A blanket deny here is the
		// wrong fail-closed posture: it bricks publish/archive/reopen for
		// every such Application, including the documented NC-admin escape
		// hatch (design.md Decision 5), because this branch short-circuits
		// BEFORE the admin bypass inside PermissionResolver::matchesCaller()
		// can run.
		//
		// Security choice: WITHOUT a permissions block no per-Application
		// owner can be proven, so we must NOT widen access to ordinary
		// callers. We therefore grant ONLY the audited NC-admin escape
		// hatch — exactly the principal matchesCaller() would have admitted
		// had the block existed — and continue to deny everyone else. This
		// keeps the guard fail-closed for non-admins (no privilege
		// escalation on orphaned/synthetic Applications) while unblocking
		// the legitimate admin/programmatic publish path.
		if ($this->permissionResolver->isAdmin(caller: $caller) === true) {
			return GuardResult::allow();
		}

		$this->logger->warning(
			'Buildiq ApplicationVersionOwnerGuard: parent Application has no permissions block; '
			. 'denying non-admin caller (admin escape hatch only)',
			['action' => $action, 'slug' => ($application['slug'] ?? null)]
		);
		return GuardResult::deny(
			'De bovenliggende applicatie heeft geen rechtenblok. Alleen een beheerder mag deze versie '
			. $action . '; vraag een beheerder om het rechtenblok van de applicatie in te stellen.'
		);
	}//end checkWithoutPermissions()

	/**
	 * Resolve the parent Application from the version's `application` relation.
	 *
	 * The relation stores the Application UUID. Loading it here — rather than
	 * trusting any caller-supplied identifier — is what makes the guard
	 * IDOR-safe: the role check is always performed against the Application the
	 * version actually belongs to.
	 *
	 * @param array<string, mixed> $version The ApplicationVersion payload.
	 *
	 * @return array<string, mixed>|null The parent Application data, or null when unresolvable.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function loadParentApplication(array $version): ?array {
		$applicationUuid = ($version['application'] ?? null);
		if (is_string($applicationUuid) === false || $applicationUuid === '') {
			return null;
		}

		try {
			$entity = $this->findApplication(uuid: $applicationUuid);
		} catch (\Throwable $e) {
			$this->logParentLoadFailed(applicationUuid: $applicationUuid, reason: $e->getMessage());
			return null;
		}

		return ObjectRecord::arrayOrNull(object: $entity);
	}//end loadParentApplication()

	/**
	 * Look up an Application object by uuid.
	 *
	 * @param string $uuid The Application uuid.
	 *
	 * @return mixed The object, or null when it does not exist.
	 */
	private function findApplication(string $uuid): mixed {
		return $this->objectService->find(
			id: $uuid,
			options: new ObjectFindOptions(
				register: ApplicationVersionServiceInterface::REGISTER_SLUG,
				schema: ApplicationVersionServiceInterface::APPLICATION_SCHEMA
			)
		);
	}//end findApplication()

	/**
	 * Log that the parent Application of a version could not be loaded.
	 *
	 * @param string $applicationUuid The parent Application uuid.
	 * @param string $reason          The failure message.
	 *
	 * @return void
	 */
	private function logParentLoadFailed(string $applicationUuid, string $reason): void {
		$this->logger->warning(
			'Buildiq ApplicationVersionOwnerGuard: failed to load parent Application: ' . $reason,
			['application' => $applicationUuid]
		);
	}//end logParentLoadFailed()
}//end class
