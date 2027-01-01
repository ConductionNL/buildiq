<?php

/**
 * Unit tests for AutomationAccess.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service\Automation
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\Automation;

use OCA\Buildiq\Service\Automation\AutomationAccess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The production roles replace the roles only on the production version, and only when set.
 */
#[CoversClass(AutomationAccess::class)]
final class AutomationAccessTest extends TestCase {

	/**
	 * Production roles apply on the production version only.
	 *
	 * @return void
	 */
	public function testProductionRolesApplyOnTheProductionVersionOnly(): void {
		$access = new AutomationAccess(uuid: 'u', roles: ['editors'], productionRoles: ['owners']);

		self::assertSame(['owners'], $access->rolesFor(onProduction: true));
		self::assertSame(['editors'], $access->rolesFor(onProduction: false));
	}//end testProductionRolesApplyOnTheProductionVersionOnly()

	/**
	 * Without production roles the same roles apply everywhere.
	 *
	 * @return void
	 */
	public function testWithoutProductionRolesTheSameRolesApply(): void {
		$access = new AutomationAccess(uuid: 'u', roles: ['editors']);

		self::assertSame(['editors'], $access->rolesFor(onProduction: true));
	}//end testWithoutProductionRolesTheSameRolesApply()
}//end class
