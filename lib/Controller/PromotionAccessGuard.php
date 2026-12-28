<?php

/**
 * Buildiq PromotionAccessGuard
 *
 * Decides who may promote an Application's versions, and who may release past failing tests.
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
 */

declare(strict_types=1);

namespace OCA\Buildiq\Controller;

use OCA\Buildiq\Exception\InsufficientPermissionException;
use OCA\Buildiq\Kernel\Contracts\PermissionResolverInterface;
use OCA\Buildiq\Service\ProductionVersion;
use OCP\IUser;

/**
 * Decides who may promote an Application's versions, and who may release past failing tests.
 *
 * @spec openspec/specs/version-promotion/spec.md
 */
class PromotionAccessGuard {
	/**
	 * Roles allowed to invoke promotion (spec REQ-OBVP-007).
	 *
	 * @var array<int,string>
	 */
	private const WRITE_ROLES = ['owners', 'editors'];

	/**
	 * The role allowed to promote onto production past failing tests (REQ-BQRT-004).
	 *
	 * @var array<int,string>
	 */
	private const OWNER_ROLES = ['owners'];

	/**
	 * Constructor.
	 *
	 * @param PermissionResolverInterface $permissionResolver Shared permission-grammar resolver
	 *
	 * @return void
	 */
	public function __construct(
		private readonly PermissionResolverInterface $permissionResolver,
	) {

	}//end __construct()

	/**
	 * Verify the calling user holds `owners` or `editors` role on the Application.
	 *
	 * Spec REQ-OBVP-007 — NC admins are NOT auto-granted. The check is
	 * performed in-controller (NOT via `#[AuthorizedAdminSetting]`) so it
	 * does not collide with the `#[NoAdminRequired]` annotation.
	 *
	 * @param array<string,mixed> $application Application data
	 * @param IUser $user Current Nextcloud user
	 *
	 * @return void
	 *
	 * @throws InsufficientPermissionException When the user lacks owner/editor role
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-65
	 */
	public function assertEditorOrOwner(array $application, IUser $user): void {
		$permissions = ($application['permissions'] ?? []);
		if (is_array($permissions) === false) {
			throw new InsufficientPermissionException(
				message: 'Application has no permissions block; no caller may promote.'
			);
		}

		// Use PermissionResolver for consistent grammar (H1 fix).
		// NC admin bypass is NOT applied here (spec REQ-OBVP-007 — allowAdminBypass:false).
		$userGroups = $this->permissionResolver->resolveUserGroups($user);
		$allowed = $this->permissionResolver->matchesCaller(
			permissions: $permissions,
			caller: $user,
			userGroups: $userGroups,
			allowAdminBypass: false,
			roles: self::WRITE_ROLES
		);

		if ($allowed === true) {
			return;
		}

		throw new InsufficientPermissionException(
			message: 'User ' . $user->getUID() . ' is not an owner or editor on Application '
				. (string)($application['slug'] ?? ($application['id'] ?? '?'))
		);
	}//end assertEditorOrOwner()

	/**
	 * Whether the calling user owns the Application: only an owner may release
	 * past failing tests (lifecycle-release-test-gate REQ-BQRT-004). NC admins
	 * are not auto-granted, as for the promotion itself.
	 *
	 * @param array<string,mixed> $application Application data
	 * @param IUser $user Current Nextcloud user
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/app-release-test-gate/spec.md#requirement-release-waits-for-a-green-suite-req-bqrt-004
	 */
	public function isOwner(array $application, IUser $user): bool {
		$permissions = ($application['permissions'] ?? []);
		if (is_array($permissions) === false) {
			return false;
		}

		return $this->permissionResolver->matchesCaller(
			permissions: $permissions,
			caller: $user,
			userGroups: $this->permissionResolver->resolveUserGroups($user),
			allowAdminBypass: false,
			roles: self::OWNER_ROLES
		);
	}//end isOwner()

	/**
	 * Whether a release to production needs an owner the caller is not.
	 *
	 * @param array<string, mixed> $application The parent Application.
	 * @param array<string, mixed> $source      The version to promote.
	 * @param bool                 $byOwner     Whether the caller owns the app.
	 *
	 * @return bool True when the release must be refused.
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) The flag is the caller's ownership, already resolved.
	 * @SuppressWarnings(PHPMD.StaticAccess) ProductionVersion is a pure check with no collaborators.
	 *
	 * @spec openspec/specs/version-promotion/spec.md
	 */
	public function ownerRequired(array $application, array $source, bool $byOwner): bool {
		$toProduction = ProductionVersion::isProduction(application: $application, version: ($source['promotesTo'] ?? null));

		return $byOwner === false && $toProduction === true;

	}//end ownerRequired()
}//end class
