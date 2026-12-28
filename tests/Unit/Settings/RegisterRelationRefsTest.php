<?php

/**
 * Every relation `$ref` in the register names a schema by its slug.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Settings
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Settings;

use PHPUnit\Framework\TestCase;

/**
 * OpenRegister resolves a property's `$ref` by schema slug only, on import and
 * when it writes the inverse relation. A `$ref` that names the component key
 * instead (`Application` for the schema slugged `built-app`) never resolves,
 * so the related object never learns of the relation.
 */
final class RegisterRelationRefsTest extends TestCase {
	/**
	 * The register file and its fragments, decoded.
	 *
	 * @return array<string, array<mixed>> Each file's content, by file name.
	 */
	private static function registerFiles(): array {
		$dir   = dirname(path: __DIR__, levels: 3) . '/lib/Settings';
		$files = array_merge([$dir . '/openbuild_register.json'], glob(pattern: $dir . '/register.d/*.json'));
		$decoded = [];
		foreach ($files as $file) {
			$decoded[basename(path: $file)] = json_decode(json: (string)file_get_contents(filename: $file), associative: true, flags: JSON_THROW_ON_ERROR);
		}

		return $decoded;
	}//end registerFiles()

	/**
	 * Every schema slug the register declares.
	 *
	 * @param array<string, array<mixed>> $files The decoded register files.
	 *
	 * @return list<string> The slugs.
	 */
	private static function slugs(array $files): array {
		$slugs = [];
		foreach ($files as $content) {
			foreach (($content['components']['schemas'] ?? []) as $schema) {
				if (is_string(value: $schema['slug'] ?? null) === true) {
					$slugs[] = $schema['slug'];
				}
			}
		}

		return $slugs;
	}//end slugs()

	/**
	 * Every `$ref` on a property or its items, as "file schema.property" => ref.
	 *
	 * @param array<string, array<mixed>> $files The decoded register files.
	 *
	 * @return array<string, string> The references.
	 */
	private static function refs(array $files): array {
		$refs = [];
		foreach ($files as $name => $content) {
			foreach (($content['components']['schemas'] ?? []) as $schemaKey => $schema) {
				foreach (($schema['properties'] ?? []) as $propertyKey => $property) {
					$ref = ($property['$ref'] ?? $property['items']['$ref'] ?? null);
					if (is_string(value: $ref) === true) {
						$refs[$name . ' ' . $schemaKey . '.' . $propertyKey] = $ref;
					}
				}
			}
		}

		return $refs;
	}//end refs()

	/**
	 * No relation names a schema by anything but its exact slug.
	 *
	 * @return void
	 */
	public function testEveryRelationRefIsASchemaSlug(): void {
		$files = self::registerFiles();
		$slugs = self::slugs(files: $files);
		$refs  = self::refs(files: $files);

		$this->assertNotSame(expected: [], actual: $refs);
		foreach ($refs as $where => $ref) {
			$this->assertContains(needle: $ref, haystack: $slugs, message: $where . ' names "' . $ref . '", which is no schema slug');
		}
	}//end testEveryRelationRefIsASchemaSlug()

	/**
	 * The relations to an application point at the schema slugged built-app.
	 *
	 * @return void
	 */
	public function testApplicationRelationsNameTheBuiltAppSlug(): void {
		$refs = self::refs(files: self::registerFiles());

		$this->assertSame(expected: 'built-app', actual: $refs['openbuild_register.json ApplicationVersion.application']);
		$this->assertSame(expected: 'built-app', actual: $refs['openbuild_register.json BuiltAppRoute.applicationUuid']);
		$this->assertSame(expected: 'applicationVersion', actual: $refs['openbuild_register.json Application.productionVersion']);
	}//end testApplicationRelationsNameTheBuiltAppSlug()
}//end class
