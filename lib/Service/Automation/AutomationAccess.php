<?php

/**
 * Automation Access
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service\Automation
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service\Automation;

/**
 * Which automation a route acts on and which Application roles it needs.
 *
 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
 */
final class AutomationAccess {
	/**
	 * Constructor.
	 *
	 * @param string                 $uuid            The Automation object uuid.
	 * @param array<int,string>      $roles           Roles required on a non-production version.
	 * @param array<int,string>|null $productionRoles Roles required instead on the production version, null for the same roles.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 */
	public function __construct(
		public readonly string $uuid,
		public readonly array $roles,
		public readonly ?array $productionRoles = null,
	) {
	}//end __construct()

	/**
	 * The roles that apply to a version.
	 *
	 * @param bool $onProduction Whether the automation sits on the Application's production version.
	 *
	 * @return array<int,string>
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 */
	public function rolesFor(bool $onProduction): array {
		if ($onProduction === true && $this->productionRoles !== null) {
			return $this->productionRoles;
		}

		return $this->roles;
	}//end rolesFor()
}//end class
