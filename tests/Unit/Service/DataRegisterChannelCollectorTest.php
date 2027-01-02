<?php

/**
 * DataRegisterChannelCollector test.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-21-github-app-repo-format/specs/github-app-repo-format/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\AppRepoPayloadSafety;
use OCA\Buildiq\Service\DataRegisterChannelCollector;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The bound data registers export as schema definitions only; unsafe, unknown and
 * non-array bindings are left out.
 */
class DataRegisterChannelCollectorTest extends TestCase {

	/**
	 * A bound register exports its readable, named schemas, sorted by slug, with a default version.
	 *
	 * @return void
	 */
	public function testABoundRegisterExportsItsNamedSchemas(): void {
		$collector = $this->collector();

		$out = $collector->collectDataRegisters(
			application: [
				'dataRegisters' => [
					['register' => 'crm', 'label' => 'Customers'],
					['register' => 'gone'],
					['register' => '../x'],
					'crm',
				],
			]
		);

		$this->assertSame(['crm'], array_keys($out));
		$this->assertSame('CRM', $out['crm']['title']);
		$this->assertSame('Customers', $out['crm']['label']);
		$this->assertSame(['account', 'person'], array_keys($out['crm']['schemas']));
		$this->assertSame('0.1.0', $out['crm']['schemas']['person']['version']);
		$this->assertSame('2.1.0', $out['crm']['schemas']['account']['version']);
		$this->assertSame(['name'], $out['crm']['schemas']['person']['required']);
	}//end testABoundRegisterExportsItsNamedSchemas()

	/**
	 * Bindings that are not a list export nothing.
	 *
	 * @return void
	 */
	public function testNonListBindingsExportNothing(): void {
		$this->assertSame([], $this->collector()->collectDataRegisters(application: ['dataRegisters' => 'crm']));
		$this->assertSame([], $this->collector()->collectDataRegisters(application: []));
	}//end testNonListBindingsExportNothing()

	/**
	 * Build the collector over a register `crm` with schemas 11 (person), 12 (no slug), 13 (unreadable) and 14 (account).
	 *
	 * @return DataRegisterChannelCollector
	 */
	private function collector(): DataRegisterChannelCollector {
		$register = new Register();
		$register->setTitle('CRM');
		$register->setSchemas([11, 12, 13, 14]);
		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->method('find')->willReturnCallback(
			static function ($slug) use ($register) {
				if ($slug === 'crm') {
					return $register;
				}

				throw new RuntimeException('no register');
			}
		);

		$schemas = [
			11 => self::schema(slug: 'person', version: '', required: ['name']),
			12 => self::schema(slug: '', version: '1.0.0', required: []),
			14 => self::schema(slug: 'account', version: '2.1.0', required: []),
		];
		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('find')->willReturnCallback(
			static function ($id) use ($schemas) {
				if (isset($schemas[$id]) === false) {
					throw new RuntimeException('no schema');
				}

				return $schemas[$id];
			}
		);

		return new DataRegisterChannelCollector(
			registerMapper: $registerMapper,
			schemaMapper: $schemaMapper,
			logger: $this->createMock(LoggerInterface::class),
			payloadSafety: new AppRepoPayloadSafety()
		);
	}//end collector()

	/**
	 * One schema entity.
	 *
	 * @param string            $slug     The slug.
	 * @param string            $version  The version, empty for none.
	 * @param array<int,string> $required The required properties.
	 *
	 * @return Schema
	 */
	private static function schema(string $slug, string $version, array $required): Schema {
		$entity = new Schema();
		$entity->setSlug($slug);
		$entity->setTitle(ucfirst($slug));
		$entity->setVersion($version);
		$entity->setRequired($required);
		$entity->setProperties([]);
		return $entity;
	}//end schema()
}//end class
