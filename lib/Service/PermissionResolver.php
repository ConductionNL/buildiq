<?php

/**
 * Buildiq PermissionResolver Service
 *
 * Single source of truth for the permission-grammar used across all four
 * call sites in Buildiq (AbstractToolHandler, ApplicationsController,
 * VersionPromotionController, ManifestResolverService). Replaces four
 * diverging inline implementations that each parsed the same `user:` /
 * `group:` principal grammar differently.
 *
 * Grammar (REQ-OBRBAC-002):
 *   - `user:<uid>`   — grants access to the specific user with UID `<uid>`.
 *   - `group:<gid>`  — grants access to any user whose group membership
 *                      includes `<gid>`.
 *   - `<value>`      — back-compat: treated as a group GID (same as
 *                      `group:<value>`). Apps that want to grant access to a
 *                      specific user MUST use the `user:` prefix.
 *
 * Bare (unqualified) values that look like user IDs are treated as group GIDs
 * for backward-compatibility with seeds that shipped before the prefix mandate.
 * A warning is logged for each bare value encountered so operators can migrate.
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

use OCA\Buildiq\Kernel\Contracts\PermissionResolverInterface;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use Psr\Log\LoggerInterface;

/**
 * Centralised principal matching for Buildiq Application permissions blocks.
 *
 * All four previous call sites (AbstractToolHandler::callerHasWriteRole,
 * ApplicationsController::classifyPrincipal + collectAuthorisedGroups,
 * VersionPromotionController::assertEditorOrOwner,
 * ManifestResolverService::bucketContainsUid) are replaced by
 * PermissionResolver::matchesCaller().
 */
class PermissionResolver implements PermissionResolverInterface {
	/**
	 * Constructor.
	 *
	 * @param IGroupManager $groupManager Group membership resolver.
	 * @param LoggerInterface $logger PSR logger for bare-principal warnings.
	 * @param AppOrganisationGuard|null $organisationGuard Hides another organisation's scoped app; without it a scoped app is hidden from everyone.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly IGroupManager $groupManager,
		private readonly LoggerInterface $logger,
		private readonly ?AppOrganisationGuard $organisationGuard = null,
	) {
	}//end __construct()

	/**
	 * Check whether the caller holds any of the requested roles on the Application.
	 *
	 * Iterates the specified role buckets in the Application's `permissions`
	 * block and tests each principal against the caller using the canonical
	 * grammar (`user:` / `group:` prefixes, bare-value back-compat).
	 *
	 * @param array<string, mixed> $permissions The Application's `permissions` block.
	 * @param IUser $caller The authenticated caller.
	 * @param array<string> $userGroups The caller's group GID list
	 *                                  (pre-resolved by the call
	 *                                  site).
	 * @param bool|null $allowAdminBypass When true, NC admin group
	 *                                    membership grants access
	 *                                    regardless of role
	 *                                    entries. When false
	 *                                    (explicit), no bypass is
	 *                                    applied. Defaults to true
	 *                                    for read/write gates; use
	 *                                    false for promotion
	 *                                    (REQ-OBVP-007).
	 * @param array<int, string> $roles Role bucket names to check
	 *                                  (e.g.
	 *                                  ['owners','editors']).
	 *
	 * @return bool True when the caller matches any entry in any of the given roles.
	 *
	 * @spec openspec/specs/version-promotion/spec.md#requirement-permission-editor-or-owner-on-parent-application-required
	 */
	#[\Override]
	public function matchesCaller(
		array $permissions,
		IUser $caller,
		array $userGroups,
		?bool $allowAdminBypass,
		array $roles,
	): bool {
		if ($permissions === []) {
			return false;
		}

		$callerUid = $caller->getUID();

		// Admin bypass — checked before the role scan so it short-circuits cleanly.
		// Only applied when $allowAdminBypass is explicitly true (not null / false).
		if ($this->bypassesAsAdmin(allowAdminBypass: $allowAdminBypass, uid: $callerUid) === true) {
			return true;
		}

		[$userSet, $groupSet] = $this->principalsIn(permissions: $permissions, roles: $roles);

		// Direct UID match, else a group the caller shares with a bucket.
		return (isset($userSet[$callerUid]) === true || self::sharesAGroup(userGroups: $userGroups, groupSet: $groupSet) === true);
	}//end matchesCaller()

	/**
	 * The user UIDs and group GIDs the requested role buckets name.
	 *
	 * @param array<string, mixed> $permissions The Application's `permissions` object.
	 * @param array<int, string>   $roles       Role bucket names to read.
	 *
	 * @return array{0: array<string, true>, 1: array<string, true>} The user set and the group set.
	 */
	private function principalsIn(array $permissions, array $roles): array {
		$userSet = [];
		$groupSet = [];
		foreach ($roles as $role) {
			$bucket = ($permissions[$role] ?? []);
			if (is_array($bucket) === false) {
				continue;
			}

			foreach ($bucket as $principal) {
				$this->classifyPrincipal(principal: $principal, userSet: $userSet, groupSet: $groupSet);
			}
		}

		return [$userSet, $groupSet];
	}//end principalsIn()

	/**
	 * Whether one of the caller's groups is in the group set.
	 *
	 * @param array<int, string>  $userGroups The caller's group GIDs.
	 * @param array<string, true> $groupSet   The GIDs the role buckets name.
	 *
	 * @return bool
	 */
	private static function sharesAGroup(array $userGroups, array $groupSet): bool {
		foreach ($userGroups as $gid) {
			if (isset($groupSet[$gid]) === true) {
				return true;
			}
		}

		return false;
	}//end sharesAGroup()

	/**
	 * Resolve the caller's group GID list from the current session user.
	 *
	 * Convenience wrapper around IGroupManager::getUserGroups() that returns a
	 * flat array of GID strings.
	 *
	 * @param IUser $user The Nextcloud user.
	 *
	 * @return array<int, string> Group GID list.
	 */
	#[\Override]
	public function resolveUserGroups(IUser $user): array {
		$groups = $this->groupManager->getUserGroups($user);
		$ids = [];
		foreach ($groups as $group) {
			if ($group instanceof IGroup) {
				$ids[] = $group->getGID();
			}
		}

		return $ids;
	}//end resolveUserGroups()

	/**
	 * Check whether the caller owns a `scope: user` ApplicationVersion (user-delta RBAC).
	 *
	 * A user-scoped delta (layered-versioned-app-deltas) has exactly one owner —
	 * the UID in its `owner` field. Unlike the admin `permissions` grammar there
	 * is NO group logic on a user row: the caller is authorised iff their UID
	 * equals the row's `owner` (or they are a Nextcloud admin exercising the
	 * audited escape hatch when `adminBypass` is Allowed). Fail-closed: an
	 * absent / non-string owner denies.
	 *
	 * @param array<string, mixed> $version The ApplicationVersion payload (must carry `owner`).
	 * @param IUser $caller The authenticated caller.
	 * @param AdminBypass $adminBypass Allowed lets an NC admin through regardless of ownership.
	 *
	 * @return bool True when the caller owns the user-scoped row (or is an admin under bypass).
	 *
	 * @spec openspec/specs/layered-app-deltas/spec.md
	 */
	#[\Override]
	public function matchesUserScopeOwner(array $version, IUser $caller, AdminBypass $adminBypass = AdminBypass::Allowed): bool {
		$owner = ($version['owner'] ?? null);
		if (is_string($owner) === false || $owner === '') {
			// Fail-closed: a user-scoped delta with no resolvable owner is never matchable.
			return false;
		}

		if ($caller->getUID() === $owner) {
			return true;
		}

		if ($adminBypass === AdminBypass::Allowed && $this->groupManager->isAdmin($caller->getUID()) === true) {
			return true;
		}

		return false;
	}//end matchesUserScopeOwner()

	/**
	 * Whether the caller is a Nextcloud administrator.
	 *
	 * Exposed so guards can grant the audited NC-admin escape hatch in the
	 * degenerate case where no `permissions` block exists to feed
	 * {@see matchesCaller()} (which short-circuits on an empty block before its
	 * own admin bypass can run). Uses the SAME `IGroupManager::isAdmin()` check
	 * that {@see matchesCaller()}'s `allowAdminBypass` path trusts, so the admin
	 * grammar stays in one place.
	 *
	 * @param IUser $caller The authenticated caller.
	 *
	 * @return bool True when the caller belongs to the NC `admin` group.
	 */
	#[\Override]
	public function isAdmin(IUser $caller): bool {
		return $this->groupManager->isAdmin($caller->getUID());
	}//end isAdmin()

	/**
	 * Whether the caller may see this Application at all, before any role.
	 *
	 * A shared app is visible to everyone; a scoped app only to members of the
	 * organisation that holds it (or a child of it). Administrators get no
	 * bypass. Without the guard a scoped app is hidden from everyone, so the
	 * check fails closed.
	 *
	 * @param array<string, mixed> $application The Application, as OpenRegister renders it.
	 * @param IUser|null           $caller      The caller; null sees only shared apps.
	 *
	 * @return bool
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) AppOrganisationGuard::isShared() is a pure scope check with no collaborators.
	 *
	 * @spec openspec/changes/archive/2026-12-05-operate-organisation-scoped-apps/specs/organisation-scoped-apps/spec.md#requirement-a-scoped-app-is-invisible-to-other-organisations-req-bqos-002
	 */
	#[\Override]
	public function seesApplication(array $application, ?IUser $caller): bool {
		if (AppOrganisationGuard::isShared(application: $application) === true) {
			return true;
		}

		return $this->organisationGuard?->canSee(application: $application, user: $caller) === true;
	}//end seesApplication()

	/**
	 * Classify a single principal string into the UID or GID accumulator maps.
	 *
	 * Canonical forms:
	 *   `user:<uid>`  → added to $userSet  keyed by `<uid>`.
	 *   `group:<gid>` → added to $groupSet keyed by `<gid>`.
	 *   `<bare>`      → back-compat: added to $groupSet (with a one-time warning).
	 *
	 * Modifies $userSet and $groupSet by reference.
	 *
	 * @param mixed $principal The raw principal value from a permissions bucket.
	 * @param array<string, true> $userSet Accumulator for user UIDs (keyed, deduped).
	 * @param array<string, true> $groupSet Accumulator for group GIDs (keyed, deduped).
	 *
	 * @return void
	 */
	private function classifyPrincipal(mixed $principal, array &$userSet, array &$groupSet): void {
		if (is_string($principal) === false || $principal === '') {
			return;
		}

		if (str_starts_with($principal, 'user:') === true) {
			$uid = substr($principal, 5);
			if ($uid !== '') {
				$userSet[$uid] = true;
			}

			return;
		}

		if (str_starts_with($principal, 'group:') === true) {
			$gid = substr($principal, 6);
			if ($gid !== '') {
				$groupSet[$gid] = true;
			}

			return;
		}

		// Back-compat: bare value treated as group GID. Log a warning so operators
		// can migrate to the `group:` prefix form.
		$this->logger->warning(
			'Buildiq: bare principal value in permissions block — treat as group GID (migrate to group:<gid>)',
			['principal' => $principal]
		);
		$groupSet[$principal] = true;

	}//end classifyPrincipal()

	/**
	 * Whether the caller is an admin and the surface explicitly allows the admin bypass.
	 *
	 * @param bool|null $allowAdminBypass Only an explicit true allows the bypass.
	 * @param string    $uid              The caller's uid.
	 *
	 * @return bool
	 */
	private function bypassesAsAdmin(?bool $allowAdminBypass, string $uid): bool {
		return $allowAdminBypass === true && $this->groupManager->isAdmin($uid) === true;
	}//end bypassesAsAdmin()
}//end class
