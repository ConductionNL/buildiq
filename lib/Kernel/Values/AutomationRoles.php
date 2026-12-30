<?php

/**
 * Buildiq AutomationRoles
 *
 * The roles an automation route requires, and the roles it requires instead
 * when the automation belongs to the Application's production version.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Kernel\Values
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
 */

declare(strict_types=1);

namespace OCA\Buildiq\Kernel\Values;

/**
 * Roles required on a non-production version, and optionally on the production version.
 *
 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
 */
final class AutomationRoles {
	/**
	 * Constructor.
	 *
	 * @param array<int,string>      $roles           Roles required on a non-production version.
	 * @param array<int,string>|null $productionRoles Roles required instead on the production version, null for the same roles.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 */
	public function __construct(
		public readonly array $roles,
		public readonly ?array $productionRoles = null,
	) {
	}//end __construct()

	/**
	 * The roles that apply to an automation on, or off, the production version.
	 *
	 * @param bool $onProduction Whether the automation's version is the production version.
	 *
	 * @return array<int,string>
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 */
	public function forVersion(bool $onProduction): array {
		if ($onProduction === true && $this->productionRoles !== null) {
			return $this->productionRoles;
		}

		return $this->roles;
	}//end forVersion()
}//end class
