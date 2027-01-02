<?php

/**
 * Unit test for the ApplicationVersion schema as the register seed declares it.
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
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Settings;

use PHPUnit\Framework\TestCase;

/**
 * The repair step imports `lib/Settings/openbuild_register.json` into
 * OpenRegister as is, so what the seed declares for ApplicationVersion is what
 * OpenRegister exposes after install.
 */
class ApplicationVersionSchemaDeclarationTest extends TestCase {
	/**
	 * The register seed.
	 *
	 * @return array<string, mixed>
	 */
	private static function seed(): array {
		$seed = json_decode((string)file_get_contents(__DIR__ . '/../../../lib/Settings/openbuild_register.json'), true);
		self::assertIsArray($seed);

		return $seed;
	}//end seed()

	/**
	 * The ApplicationVersion schema of the seed.
	 *
	 * @return array<string, mixed>
	 */
	private static function versionSchema(): array {
		return self::seed()['components']['schemas']['ApplicationVersion'];
	}//end versionSchema()

	/**
	 * The buildiq register lists the applicationVersion schema, and the schema
	 * declares the properties REQ-OBV-101 names, the required ones required.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-versions/spec.md#scenario-schema-is-available-after-install
	 */
	public function testTheSchemaIsListedInTheBuildiqRegisterWithItsProperties(): void {
		$schema = self::versionSchema();

		$this->assertSame('applicationVersion', $schema['slug']);
		$this->assertContains('applicationVersion', self::seed()['components']['registers']['buildiq']['schemas']);

		foreach (['name', 'slug', 'manifest', 'register', 'semver', 'status', 'application', 'promotesTo'] as $property) {
			$this->assertArrayHasKey($property, $schema['properties'], $property);
		}

		$this->assertSame(['name', 'slug', 'manifest', 'register', 'semver', 'status', 'application'], $schema['required']);
		$this->assertNotContains('promotesTo', $schema['required'], 'a terminal version has promotesTo null');
	}//end testTheSchemaIsListedInTheBuildiqRegisterWithItsProperties()

	/**
	 * commitSha and sourceRef are declared as optional strings, so a version
	 * that omits both, such as every version saved before they existed, is
	 * still valid and needs no back-fill.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-versions/spec.md#scenario-schema-declares-the-provenance-fields-after-install
	 *
	 * @spec openspec/specs/application-versions/spec.md#scenario-legacy-applicationversion-without-provenance-stays-valid
	 */
	public function testTheProvenanceFieldsAreOptionalStrings(): void {
		$schema = self::versionSchema();

		foreach (['commitSha', 'sourceRef'] as $property) {
			$this->assertSame('string', $schema['properties'][$property]['type'], $property);
			$this->assertNotContains($property, $schema['required'], $property . ' must be omittable');
			$this->assertArrayNotHasKey('default', $schema['properties'][$property], $property . ' must stay absent, not back-filled');
		}

		$legacy = [
			'name' => 'Shop',
			'slug' => 'shop-v1',
			'manifest' => ['version' => '1.0.0', 'menu' => [], 'pages' => []],
			'register' => 'shop',
			'semver' => '0.1.0',
			'status' => 'draft',
			'application' => 'app-uuid',
		];
		$this->assertSame([], array_values(array_diff($schema['required'], array_keys($legacy))));

		foreach ($schema['x-openregister-validations'] as $name => $validation) {
			$this->assertNotContains('commitSha', $validation['properties'], $name);
			$this->assertNotContains('sourceRef', $validation['properties'], $name);
		}
	}//end testTheProvenanceFieldsAreOptionalStrings()
}//end class
