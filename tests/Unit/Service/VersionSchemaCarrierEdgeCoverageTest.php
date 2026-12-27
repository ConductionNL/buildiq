<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\VersionSchemaCarrier;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use OCP\AppFramework\Db\Entity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * VersionSchemaCarrier: skipped carries, shared registers, a non-Schema
 * update result and the manifest rewiring edge values.
 */
#[CoversClass(VersionSchemaCarrier::class)]
final class VersionSchemaCarrierEdgeCoverageTest extends TestCase {

	/**
	 * Same source and target register: nothing is carried and nothing is looked up.
	 *
	 * @return void
	 */
	public function testSameRegisterIsSkipped(): void {
		$registers = $this->createMock(RegisterMapper::class);
		$registers->expects($this->never())->method('find');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('info')
			->with($this->stringContains('carrySchemas skipped'));

		$carrier = new VersionSchemaCarrier($logger, $registers, $this->createMock(SchemaMapper::class));

		self::assertSame(
			['schemaSlugs' => [], 'schemaIds' => []],
			$carrier->carrySchemas(['register' => 'openbuild-a-dev'], ['register' => 'openbuild-a-dev'])
		);
	}

	/**
	 * An empty target register slug is skipped too.
	 *
	 * @return void
	 */
	public function testEmptyTargetIsSkipped(): void {
		$registers = $this->createMock(RegisterMapper::class);
		$registers->expects($this->never())->method('update');
		$carrier = new VersionSchemaCarrier(new NullLogger(), $registers, $this->createMock(SchemaMapper::class));

		self::assertSame(
			['schemaSlugs' => [], 'schemaIds' => []],
			$carrier->carrySchemas(['register' => 'openbuild-a-dev'], [])
		);
	}

	/**
	 * A source register outside the per-version convention shares every schema as-is.
	 *
	 * @return void
	 */
	public function testNonVersionSourceRegisterSharesSchemas(): void {
		$source = (new Register())->setSchemas([11, 12]);
		$target = (new Register())->setSchemas([]);
		$registers = $this->createMock(RegisterMapper::class);
		$registers->method('find')->willReturnMap([
			['shared-register', true, false, $source],
			['openbuild-a-test', true, false, $target],
		]);
		$registers->expects($this->once())->method('update')->with($this->identicalTo($target));

		$schemas = $this->createMock(SchemaMapper::class);
		$schemas->method('find')->willReturnCallback(fn ($id) => $this->schema((int)$id, 'a-dev-thing-' . $id));
		$schemas->expects($this->never())->method('createFromArray');

		$carrier = new VersionSchemaCarrier(new NullLogger(), $registers, $schemas);
		$maps = $carrier->carrySchemas(['register' => 'shared-register'], ['register' => 'openbuild-a-test']);

		self::assertSame(['schemaSlugs' => [], 'schemaIds' => []], $maps);
		self::assertSame([11, 12], $target->getSchemas());
	}

	/**
	 * When the mapper's update does not hand back a Schema, the hydrated existing schema is used.
	 *
	 * @return void
	 */
	public function testExistingTargetKeptWhenUpdateReturnsNonSchema(): void {
		$source = (new Register())->setSchemas([5]);
		$target = (new Register())->setSchemas([]);
		$registers = $this->createMock(RegisterMapper::class);
		$registers->method('find')->willReturnMap([
			['openbuild-a-dev', true, false, $source],
			['openbuild-a-test', true, false, $target],
		]);

		$sourceSchema = $this->schema(5, 'a-dev-case');
		$sourceSchema->setTitle('Case v2');
		$existing = $this->schema(9, 'a-test-case');
		$existing->setTitle('Case v1');

		$schemas = $this->createMock(SchemaMapper::class);
		$schemas->method('find')->willReturnMap([
			[5, [], false, false, $sourceSchema],
			['a-test-case', [], false, false, $existing],
		]);
		$schemas->expects($this->once())->method('update')->with($this->identicalTo($existing))
			->willReturn(new class extends Entity {
			});
		$schemas->expects($this->never())->method('createFromArray');

		$carrier = new VersionSchemaCarrier(new NullLogger(), $registers, $schemas);
		$maps = $carrier->carrySchemas(['register' => 'openbuild-a-dev'], ['register' => 'openbuild-a-test']);

		self::assertSame(['a-dev-case' => 'a-test-case'], $maps['schemaSlugs']);
		self::assertSame(['5' => '9'], $maps['schemaIds']);
		self::assertSame('Case v2', $existing->getTitle());
		self::assertSame([9], $target->getSchemas());
	}

	/**
	 * A schema the mapper finds under another slug is not the counterpart: a new
	 * target schema is created from the source definition instead of updating it.
	 *
	 * @return void
	 */
	public function testFoundSchemaWithAnotherSlugIsNotUpdated(): void {
		$source = (new Register())->setSchemas([5]);
		$target = (new Register())->setSchemas([]);
		$registers = $this->createMock(RegisterMapper::class);
		$registers->method('find')->willReturnMap([
			['openbuild-a-dev', true, false, $source],
			['openbuild-a-test', true, false, $target],
		]);

		$schemas = $this->createMock(SchemaMapper::class);
		$schemas->method('find')->willReturnMap([
			[5, [], false, false, $this->schema(5, 'a-dev-case')],
			['a-test-case', [], false, false, $this->schema(9, 'something-else')],
		]);
		$schemas->expects($this->never())->method('update');
		$schemas->expects($this->once())->method('createFromArray')
			->with($this->callback(static fn (array $definition): bool => ($definition['slug'] ?? null) === 'a-test-case'))
			->willReturn($this->schema(12, 'a-test-case'));

		$carrier = new VersionSchemaCarrier(new NullLogger(), $registers, $schemas);
		$maps = $carrier->carrySchemas(['register' => 'openbuild-a-dev'], ['register' => 'openbuild-a-test']);

		self::assertSame(['5' => '12'], $maps['schemaIds']);
		self::assertSame([12], $target->getSchemas());
	}

	/**
	 * When the mapper's update hands back a Schema, that updated schema is the target.
	 *
	 * @return void
	 */
	public function testUpdatedSchemaIsTheTarget(): void {
		$source = (new Register())->setSchemas([5]);
		$target = (new Register())->setSchemas([]);
		$registers = $this->createMock(RegisterMapper::class);
		$registers->method('find')->willReturnMap([
			['openbuild-a-dev', true, false, $source],
			['openbuild-a-test', true, false, $target],
		]);

		$existing = $this->schema(9, 'a-test-case');
		$schemas = $this->createMock(SchemaMapper::class);
		$schemas->method('find')->willReturnMap([
			[5, [], false, false, $this->schema(5, 'a-dev-case')],
			['a-test-case', [], false, false, $existing],
		]);
		$schemas->expects($this->once())->method('update')->with($this->identicalTo($existing))
			->willReturn($this->schema(10, 'a-test-case'));
		$schemas->expects($this->never())->method('createFromArray');

		$carrier = new VersionSchemaCarrier(new NullLogger(), $registers, $schemas);
		$maps = $carrier->carrySchemas(['register' => 'openbuild-a-dev'], ['register' => 'openbuild-a-test']);

		self::assertSame(['5' => '10'], $maps['schemaIds']);
		self::assertSame([10], $target->getSchemas());
	}

	/**
	 * Rewiring leaves non-scalar values alone and keeps an int schema id an int.
	 *
	 * @return void
	 */
	public function testRewireKeepsNonScalarsAndIntIds(): void {
		$carrier = new VersionSchemaCarrier(
			new NullLogger(),
			$this->createMock(RegisterMapper::class),
			$this->createMock(SchemaMapper::class)
		);
		$maps = ['schemaSlugs' => [], 'schemaIds' => ['5' => '9']];

		$out = $carrier->rewriteManifestWiring(
			[
				'pages' => [
					['schema' => 5, 'register' => 'openbuild-a-dev'],
					['schema' => ['nested' => true], 'register' => null],
					['schema' => '5'],
					['schema' => 77],
				],
			],
			'openbuild-a-dev',
			'openbuild-a-test',
			$maps
		);

		self::assertSame(9, $out['pages'][0]['schema']);
		self::assertSame('openbuild-a-test', $out['pages'][0]['register']);
		self::assertSame(['nested' => true], $out['pages'][1]['schema']);
		self::assertNull($out['pages'][1]['register']);
		self::assertSame('9', $out['pages'][2]['schema']);
		self::assertSame(77, $out['pages'][3]['schema']);
	}

	/**
	 * A schema with an id and slug.
	 *
	 * @param int    $id   The id.
	 * @param string $slug The slug.
	 *
	 * @return Schema
	 */
	private function schema(int $id, string $slug): Schema {
		// The stub Schema lacks some carried columns; declare them so the
		// carrier's `get<Field>()` calls resolve like on the real entity.
		$schema = new class extends Schema {
			protected ?string $summary = null;
			protected ?bool $hardValidation = null;
			protected ?bool $immutable = null;
			protected ?bool $appendOnly = null;
			protected ?int $maxDepth = null;
			protected ?array $authorization = null;
			protected ?array $hooks = null;

			/**
			 * Assign every given column, like the real entity's hydrate().
			 *
			 * @param array<string,mixed> $object Column values.
			 *
			 * @return static
			 */
			public function hydrate(array $object): static {
				foreach ($object as $field => $value) {
					$this->{'set' . ucfirst($field)}($value);
				}

				return $this;
			}
		};
		$schema->setId($id);
		$schema->setSlug($slug);
		return $schema;
	}
}
