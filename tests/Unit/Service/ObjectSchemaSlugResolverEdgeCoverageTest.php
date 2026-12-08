<?php

/**
 * Coverage tests for ObjectSchemaSlugResolver: throwing and non-scalar
 * accessors, blank ids, slug passthrough and the per-request cache.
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
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\ObjectSchemaSlugResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Edge cases of {@see ObjectSchemaSlugResolver}.
 */
#[CoversClass(ObjectSchemaSlugResolver::class)]
final class ObjectSchemaSlugResolverEdgeCoverageTest extends TestCase {

	/**
	 * An entity whose accessors answer the given values (a Throwable is thrown).
	 *
	 * @param mixed $schema   What getSchema() answers.
	 * @param mixed $register What getRegister() answers.
	 *
	 * @return object
	 */
	private static function entity(mixed $schema, mixed $register = null): object {
		return new class ($schema, $register) {
			public function __construct(private mixed $schema, private mixed $register) {
			}

			public function getSchema(): mixed {
				if ($this->schema instanceof \Throwable) {
					throw $this->schema;
				}

				return $this->schema;
			}

			public function getRegister(): mixed {
				return $this->register;
			}
		};
	}//end entity()

	/**
	 * A mapper answering a slug-carrying entity, counting its lookups.
	 *
	 * @param array<string,string> $slugs Slug per id.
	 * @param int                  $calls Lookup counter.
	 *
	 * @return ContainerInterface
	 */
	private function container(array $slugs, int &$calls): ContainerInterface {
		$mapper = new class ($slugs, $calls) {
			public function __construct(private array $slugs, private int &$calls) {
			}

			public function find(string $id, bool $_rbac = true, bool $_multitenancy = true): object {
				$this->calls++;
				$slug = $this->slugs[$id];
				return new class ($slug) {
					public function __construct(private string $slug) {
					}

					public function getSlug(): string {
						return $this->slug;
					}
				};
			}
		};
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($mapper);

		return $container;
	}//end container()

	/**
	 * A throwing accessor is logged at debug level and reads as no slug.
	 *
	 * @return void
	 */
	public function testAThrowingAccessorYieldsNoSlug(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('debug')
			->with(self::stringStartsWith('Buildiq: getSchema() unavailable on '), ['exception' => 'not hydrated']);
		$calls = 0;
		$resolver = new ObjectSchemaSlugResolver($this->container([], $calls), $logger);

		self::assertSame('', $resolver->schemaSlug(self::entity(new RuntimeException('not hydrated'))));
		self::assertSame(0, $calls);
	}//end testAThrowingAccessorYieldsNoSlug()

	/**
	 * A non-scalar id and a blank id both read as no slug, without a lookup.
	 *
	 * @return void
	 */
	public function testANonScalarOrBlankIdYieldsNoSlug(): void {
		$calls = 0;
		$resolver = new ObjectSchemaSlugResolver($this->container([], $calls), $this->createMock(LoggerInterface::class));

		self::assertSame('', $resolver->schemaSlug(self::entity(['id' => 3])));
		self::assertSame('', $resolver->schemaSlug(self::entity('   ')));
		self::assertSame(0, $calls);
	}//end testANonScalarOrBlankIdYieldsNoSlug()

	/**
	 * A resolved id is cached: the second read does not ask the mapper again.
	 *
	 * @return void
	 */
	public function testAResolvedIdIsLookedUpOnce(): void {
		$calls = 0;
		$resolver = new ObjectSchemaSlugResolver($this->container(['12' => 'automation'], $calls), $this->createMock(LoggerInterface::class));

		self::assertSame('automation', $resolver->schemaSlug(self::entity(12)));
		self::assertSame('automation', $resolver->schemaSlug(self::entity('12')));
		self::assertSame(1, $calls);
	}//end testAResolvedIdIsLookedUpOnce()

	/**
	 * A schema slug that does not match is refused before the register is read.
	 *
	 * @return void
	 */
	public function testIsBuildiqSchemaRefusesAnotherSchemaWithoutReadingTheRegister(): void {
		$calls = 0;
		$resolver = new ObjectSchemaSlugResolver($this->container([], $calls), $this->createMock(LoggerInterface::class));
		$entity = new class {
			public bool $registerRead = false;

			public function getSchema(): string {
				return 'invoice';
			}

			public function getRegister(): string {
				$this->registerRead = true;
				return 'buildiq';
			}
		};

		self::assertFalse($resolver->isBuildiqSchema($entity, 'automation'));
		self::assertFalse($entity->registerRead);
	}//end testIsBuildiqSchemaRefusesAnotherSchemaWithoutReadingTheRegister()
}//end class
