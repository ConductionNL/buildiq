<?php

/**
 * Buildiq AutomationAccessRequest
 *
 * Which automation a route acts on, and the roles the caller needs for it.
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
 * The automation uuid and the roles that guard it.
 *
 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
 */
final class AutomationAccessRequest {
	/**
	 * Constructor.
	 *
	 * @param string          $uuid  The Automation object uuid.
	 * @param AutomationRoles $roles The roles the caller needs.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 */
	public function __construct(
		public readonly string $uuid,
		public readonly AutomationRoles $roles,
	) {
	}//end __construct()
}//end class
