<?php

/**
 * Buildiq Role Need
 *
 * What a route asks of a caller: who, which roles, and whether an administrator passes anyway.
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

use OCP\IUser;

/**
 * The roles a caller must hold on an Application, checked by {@see CallerContext::holds()}.
 *
 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
 */
final class RoleNeed {
	/**
	 * Constructor.
	 *
	 * @param IUser $user The calling user.
	 * @param array<int,string> $roles Roles that satisfy the check.
	 * @param AdminBypass $adminBypass Whether a Nextcloud administrator passes without a role.
	 * @param array<int,string>|null $productionRoles Roles required instead on the production version (null = the same roles).
	 * @param string $versionUuid The ApplicationVersion the route acts on, to tell whether it is the production one.
	 *
	 * @return void
	 */
	public function __construct(
		public readonly IUser $user,
		public readonly array $roles,
		public readonly AdminBypass $adminBypass = AdminBypass::Denied,
		public readonly ?array $productionRoles = null,
		public readonly string $versionUuid = '',
	) {
	}//end __construct()
}//end class
