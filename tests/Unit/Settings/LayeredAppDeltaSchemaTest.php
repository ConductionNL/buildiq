<?php

/**
 * Unit tests for the register declarations behind layered app deltas.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Settings
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/layered-app-deltas/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Settings;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Tests the scope and allowUserOverrides declarations OpenRegister applies on save.
 */
#[CoversNothing]
class LayeredAppDeltaSchemaTest extends TestCase {

	/**
	 * The schemas of the register seed.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function schemas(): array {
		$seed = json_decode((string)file_get_contents(__DIR__ . '/../../../lib/Settings/openbuild_register.json'), true);
		self::assertIsArray($seed);

		return $seed['components']['schemas'];

	}//end schemas()

	/**
	 * A version saved without a scope reads as admin and needs no owner.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/layered-app-deltas/spec.md#scenario-admin-scoped-version-defaults-correctly
	 */
	public function testAVersionWithoutScopeReadsAsAdminAndNeedsNoOwner(): void {
		$version = self::schemas()['ApplicationVersion'];

		$this->assertSame('admin', $version['properties']['scope']['default']);
		$this->assertSame(['admin', 'user'], $version['properties']['scope']['enum']);
		$this->assertNotContains('scope', $version['required']);
		$this->assertNotContains('owner', $version['required']);

	}//end testAVersionWithoutScopeReadsAsAdminAndNeedsNoOwner()

	/**
	 * An application saved without the flag reads as not allowing user overrides.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/layered-app-deltas/spec.md#scenario-flag-defaults-to-false
	 */
	public function testAllowUserOverridesDefaultsToFalse(): void {
		$flag = self::schemas()['Application']['properties']['allowUserOverrides'];

		$this->assertSame('boolean', $flag['type']);
		$this->assertFalse($flag['default']);

	}//end testAllowUserOverridesDefaultsToFalse()

	/**
	 * The flag is an ordinary writable boolean, so an admin's true is stored as true.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/layered-app-deltas/spec.md#scenario-flag-can-be-enabled-by-an-admin
	 */
	public function testAnAdminCanEnableTheFlag(): void {
		$application = self::schemas()['Application'];
		$flag = $application['properties']['allowUserOverrides'];

		$this->assertSame('boolean', $flag['type']);
		$this->assertNotTrue($flag['readOnly'] ?? false);
		$this->assertArrayNotHasKey('const', $flag);
		$this->assertArrayNotHasKey('enum', $flag);

	}//end testAnAdminCanEnableTheFlag()
}//end class
