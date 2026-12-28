<?php

/**
 * Promotion Source Loader Test
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Controller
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

namespace OCA\Buildiq\Tests\Unit\Controller;

use OCA\Buildiq\Controller\PromotionSourceLoader;
use OCA\Buildiq\Kernel\Contracts\VersionPromotionServiceInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Loading the Application and ApplicationVersion a promotion names.
 */
class PromotionSourceLoaderTest extends TestCase {

	/**
	 * A loader over an object service answering with the given callback.
	 *
	 * @param callable $find What `find()` does.
	 *
	 * @return PromotionSourceLoader
	 */
	private function loader(callable $find): PromotionSourceLoader {
		$service = $this->createMock(ObjectServiceInterface::class);
		$service->method('find')->willReturnCallback($find);

		return new PromotionSourceLoader(objectService: $service, logger: $this->createMock(LoggerInterface::class));

	}//end loader()

	/**
	 * An ObjectEntity carrying a payload.
	 *
	 * @param array<string,mixed> $payload The inner object.
	 *
	 * @return ObjectEntity
	 */
	private function entity(array $payload): ObjectEntity {
		$entity = new class() extends ObjectEntity {
			/**
			 * @var array<string,mixed>
			 */
			public array $payload = [];

			/**
			 * @return array<string,mixed>
			 */
			public function jsonSerialize(): array {
				return $this->payload;
			}

			/**
			 * @return array<string,mixed>
			 */
			public function getObject(): array {
				return $this->payload;
			}
		};
		$entity->payload = $payload;

		return $entity;

	}//end entity()

	/**
	 * Each load reads its own schema and returns the record as an array.
	 *
	 * @return void
	 */
	public function testEachLoadReadsItsOwnSchema(): void {
		$schemas = [];
		$loader  = $this->loader(
			function (string $id, $options) use (&$schemas): ObjectEntity {
				$schemas[] = $options->schema;
				return $this->entity(payload: ['uuid' => $id]);
			}
		);

		$this->assertSame(['uuid' => 'a1'], $loader->loadApplication(uuid: 'a1'));
		$this->assertSame(['uuid' => 'v1'], $loader->loadVersion(uuid: 'v1'));
		$this->assertSame(
			[VersionPromotionServiceInterface::APPLICATION_SCHEMA, VersionPromotionServiceInterface::APPLICATION_VERSION_SCHEMA],
			$schemas
		);

	}//end testEachLoadReadsItsOwnSchema()

	/**
	 * A lookup that throws or finds nothing is a miss, not an error.
	 *
	 * @return void
	 */
	public function testAMissingRecordIsNull(): void {
		$throwing = $this->loader(static fn (): never => throw new RuntimeException('not found'));
		$empty    = $this->loader(static fn (): null => null);

		$this->assertNull($throwing->loadApplication(uuid: 'a1'));
		$this->assertNull($throwing->loadVersion(uuid: 'v1'));
		$this->assertNull($empty->loadApplication(uuid: 'a1'));
		$this->assertNull($empty->loadVersion(uuid: 'v1'));

	}//end testAMissingRecordIsNull()
}//end class
