<?php

/**
 * Tests for RegisterObjectPurger.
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
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use JsonSerializable;
use OCA\Buildiq\Service\RegisterObjectPurger;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The register drain: batches until empty, records what could not be listed or deleted, and stops
 * on a batch that cannot make progress.
 */
#[CoversClass(RegisterObjectPurger::class)]
class RegisterObjectPurgerTest extends TestCase {

	/**
	 * The object service double.
	 *
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface&MockObject $objects;

	/**
	 * The logger double.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * Fresh doubles per test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->objects = $this->createMock(ObjectServiceInterface::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * The purger under test.
	 *
	 * @return RegisterObjectPurger
	 */
	private function purger(): RegisterObjectPurger {
		return new RegisterObjectPurger(objectService: $this->objects, logger: $this->logger);
	}//end purger()

	/**
	 * Batches are deleted until the listing comes back empty, for every schema.
	 *
	 * @return void
	 */
	public function testDrainsEachSchemaUntilItsListingIsEmpty(): void {
		$listings = [['id' => 'a'], ['id' => 'b']];
		$calls = 0;
		$this->objects->method('findAll')->willReturnCallback(
			static function () use (&$calls, $listings): array {
				$calls++;
				// First listing of each schema returns one object, the next is empty.
				return (($calls % 2) === 1) ? [$listings[intdiv($calls, 2)]] : [];
			}
		);
		$deleted = [];
		$this->objects->method('deleteObject')->willReturnCallback(
			static function (ObjectDeletion $deletion) use (&$deleted): bool {
				$deleted[] = $deletion->uuid;
				return true;
			}
		);

		$orphaned = [];
		$this->purger()->purgeRegisterObjects(schemaIds: ['s1', 's2'], registerSlug: 'reg', orphaned: $orphaned);

		self::assertSame(['a', 'b'], $deleted);
		self::assertSame([], $orphaned);
		self::assertSame(4, $calls);
	}//end testDrainsEachSchemaUntilItsListingIsEmpty()

	/**
	 * A listing that throws is logged and recorded against the register, without aborting.
	 *
	 * @return void
	 */
	public function testAFailedListingIsOrphaned(): void {
		$this->objects->method('findAll')->willThrowException(new RuntimeException('db down'));
		$this->objects->expects(self::never())->method('deleteObject');
		$this->logger->expects(self::once())->method('error');

		$orphaned = [];
		$this->purger()->purgeRegisterObjects(schemaIds: ['s1'], registerSlug: 'reg', orphaned: $orphaned);

		self::assertSame(['register-objects:reg'], $orphaned);
	}//end testAFailedListingIsOrphaned()

	/**
	 * An object that will not delete is recorded, and a batch with no progress stops the drain.
	 *
	 * @return void
	 */
	public function testAnUndeletableBatchStopsTheDrain(): void {
		$entity = new class implements JsonSerializable {
			/**
			 * Serialise as an OpenRegister entity does.
			 *
			 * @return array<string,mixed>
			 */
			public function jsonSerialize(): array {
				return ['@self' => ['id' => 'from-self']];
			}
		};
		$this->objects->expects(self::once())->method('findAll')->willReturn([$entity, ['id' => ''], 'junk']);
		$this->objects->method('deleteObject')->willThrowException(new RuntimeException('append-only'));

		$orphaned = [];
		$this->purger()->purgeRegisterObjects(schemaIds: ['s1'], registerSlug: 'reg', orphaned: $orphaned);

		self::assertSame(['object:from-self'], $orphaned);
	}//end testAnUndeletableBatchStopsTheDrain()

	/**
	 * A drain that never empties logs why after the round cap.
	 *
	 * @return void
	 */
	public function testTheRoundCapIsLogged(): void {
		$this->objects->method('findAll')->willReturn([['id' => 'again']]);
		$this->objects->method('deleteObject');
		$this->logger->expects(self::once())->method('warning')->with(
			self::stringContains('hit MAX_PURGE_ROUNDS cap'),
			self::callback(static fn (array $context): bool => $context['slug'] === 'reg' && $context['rounds'] === 200)
		);

		$orphaned = [];
		$this->purger()->purgeRegisterObjects(schemaIds: ['s1'], registerSlug: 'reg', orphaned: $orphaned);

		self::assertSame([], $orphaned);
	}//end testTheRoundCapIsLogged()
}//end class
