<?php

/**
 * Buildiq Live Version Write Guard
 *
 * Tells whether the signed-in user may change the manifest of the version an
 * app's users see: only an owner of the app may (REQ-BQCV-027). Editors make
 * their changes on a draft version, which an owner releases.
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
 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/version-lifecycle-ui/spec.md#requirement-a-change-goes-live-only-when-an-owner-releases-it-req-bqcv-027
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Kernel\Contracts\PermissionResolverInterface;
use OCP\IUserSession;

/**
 * Decides who may write the production version's manifest.
 *
 * There is no administrator bypass, the same rule as promoting onto
 * production (VersionPromotionController): a Nextcloud administrator who is
 * not an owner of the app makes changes on a draft like an editor. A write
 * without a signed-in user (a background job, a migration, a release run by
 * the system) is not a person's change and passes.
 *
 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/version-lifecycle-ui/spec.md#requirement-a-change-goes-live-only-when-an-owner-releases-it-req-bqcv-027
 */
class LiveVersionWriteGuard {
	/**
	 * The error code of a refused write.
	 */
	public const CODE = 'buildiq.rbac.owner_required';

	/**
	 * The message of a refused write.
	 */
	public const MESSAGE = 'Only an owner of the app changes the version its users see. Make the change on a draft version; an owner releases it.';

	/**
	 * Constructor.
	 *
	 * @param PermissionResolverInterface $permissions Matches the caller against the app's roles.
	 * @param IUserSession                $userSession Who is writing.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly PermissionResolverInterface $permissions,
		private readonly IUserSession $userSession,
	) {
	}//end __construct()

	/**
	 * Whether the signed-in user may change the app's production version.
	 *
	 * @param array<string,mixed> $application The Application record.
	 *
	 * @return bool True for an owner of the app, or when nobody is signed in.
	 *
	 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/version-lifecycle-ui/spec.md#requirement-a-change-goes-live-only-when-an-owner-releases-it-req-bqcv-027
	 */
	public function mayChangeLive(array $application): bool {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return true;
		}

		return $this->permissions->matchesCaller(
			permissions: self::permissionsOf(application: $application),
			caller: $user,
			userGroups: $this->permissions->resolveUserGroups($user),
			allowAdminBypass: false,
			roles: ['owners']
		);
	}//end mayChangeLive()

	/**
	 * The application's permissions block; anything but an array counts as none.
	 *
	 * @param array<string,mixed> $application The application.
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/version-lifecycle-ui/spec.md#requirement-a-change-goes-live-only-when-an-owner-releases-it-req-bqcv-027
	 */
	public static function permissionsOf(array $application): array {
		$permissions = ($application['permissions'] ?? []);
		if (is_array($permissions) === false) {
			return [];
		}

		return $permissions;
	}//end permissionsOf()
}//end class
