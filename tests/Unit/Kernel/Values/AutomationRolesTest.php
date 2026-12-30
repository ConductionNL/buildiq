<?php

/**
 * Unit tests for AutomationRoles and AutomationAccessRequest.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Kernel\Values
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Kernel\Values;

use OCA\Buildiq\Kernel\Values\AutomationAccessRequest;
use OCA\Buildiq\Kernel\Values\AutomationRoles;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The roles that apply on and off the production version.
 */
#[CoversClass(AutomationRoles::class)]
#[CoversClass(AutomationAccessRequest::class)]
final class AutomationRolesTest extends TestCase {
	/**
	 * Without production roles the same roles apply everywhere.
	 *
	 * @return void
	 */
	public function testSameRolesWithoutProductionRoles(): void {
		$roles = new AutomationRoles(roles: ['editors']);

		self::assertSame(['editors'], $roles->forVersion(onProduction: false));
		self::assertSame(['editors'], $roles->forVersion(onProduction: true));
	}//end testSameRolesWithoutProductionRoles()

	/**
	 * Production roles replace the roles only on the production version.
	 *
	 * @return void
	 */
	public function testProductionRolesApplyOnlyOnProduction(): void {
		$roles = new AutomationRoles(roles: ['editors'], productionRoles: ['owners']);

		self::assertSame(['editors'], $roles->forVersion(onProduction: false));
		self::assertSame(['owners'], $roles->forVersion(onProduction: true));
	}//end testProductionRolesApplyOnlyOnProduction()

	/**
	 * An empty production-roles list still replaces the roles on production.
	 *
	 * @return void
	 */
	public function testEmptyProductionRolesReplaceTheRoles(): void {
		$roles = new AutomationRoles(roles: ['editors'], productionRoles: []);

		self::assertSame([], $roles->forVersion(onProduction: true));
	}//end testEmptyProductionRolesReplaceTheRoles()

	/**
	 * The request carries its uuid and roles unchanged.
	 *
	 * @return void
	 */
	public function testRequestCarriesUuidAndRoles(): void {
		$roles   = new AutomationRoles(roles: ['owners']);
		$request = new AutomationAccessRequest(uuid: 'a-1', roles: $roles);

		self::assertSame('a-1', $request->uuid);
		self::assertSame($roles, $request->roles);
	}//end testRequestCarriesUuidAndRoles()
}//end class
