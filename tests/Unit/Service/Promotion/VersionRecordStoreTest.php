<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\Promotion;

use OCA\Buildiq\Exception\VersionLockedException;
use OCA\Buildiq\Service\Promotion\PromotionRowShape;
use OCA\Buildiq\Service\Promotion\VersionRecordStore;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * Loading, saving and locking an ApplicationVersion.
 *
 * @spec openspec/specs/version-promotion/spec.md
 */
class VersionRecordStoreTest extends TestCase {

	/**
	 * An object entity carrying the payload.
	 *
	 * @param array<string,mixed> $payload The object payload.
	 *
	 * @return ObjectEntity
	 */
	private static function entity(array $payload): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setObject($payload);
		return $entity;
	}//end entity()

	/**
	 * A store over the given object service double.
	 *
	 * @param ObjectServiceInterface $objects The object service.
	 *
	 * @return VersionRecordStore
	 */
	private function store(ObjectServiceInterface $objects): VersionRecordStore {
		return new VersionRecordStore(objectService: $objects, logger: new NullLogger(), rows: new PromotionRowShape(logger: new NullLogger()));
	}//end store()

	/**
	 * A lock that fails becomes VersionLockedException with who holds it and until when.
	 *
	 * @return void
	 */
	public function testFailedLockNamesTheHolder(): void {
		$objects = $this->createMock(ObjectServiceInterface::class);
		$objects->method('lockObject')->willThrowException(new RuntimeException('held'));
		$objects->method('find')->willReturn(self::entity(payload: ['@self' => ['locked' => ['user' => 'alice', 'expiration' => '2026-12-30T13:00:00Z']]]));

		try {
			$this->store(objects: $objects)->acquireLock(targetUuid: 'v-1');
			self::fail('The lock was not refused.');
		} catch (VersionLockedException $e) {
			self::assertSame('alice', $e->getLockedBy());
			self::assertSame('2026-12-30T13:00:00Z', $e->getExpiresAt());
		}
	}//end testFailedLockNamesTheHolder()

	/**
	 * A missing Application or version reads as an empty array, and a save answers the stored row.
	 *
	 * @return void
	 */
	public function testLoadAndSave(): void {
		$objects = $this->createMock(ObjectServiceInterface::class);
		$objects->method('find')->willReturn(null);
		$objects->expects(self::once())->method('saveObject')->willReturn(self::entity(payload: ['id' => 'v-1', 'status' => 'published']));
		$store = $this->store(objects: $objects);

		self::assertSame([], $store->loadApplication(uuid: 'a-1'));
		self::assertSame([], $store->loadVersion(uuid: 'v-1'));
		self::assertSame(['id' => 'v-1', 'status' => 'published'], $store->saveVersion(version: ['status' => 'published'], uuid: 'v-1'));
	}//end testLoadAndSave()

	/**
	 * A failing unlock is logged, not thrown.
	 *
	 * @return void
	 */
	public function testReleaseLockSwallowsFailure(): void {
		$objects = $this->createMock(ObjectServiceInterface::class);
		$objects->expects(self::once())->method('unlockObject')->willThrowException(new RuntimeException('gone'));

		$this->store(objects: $objects)->releaseLock(targetUuid: 'v-1');
		self::assertTrue(true);
	}//end testReleaseLockSwallowsFailure()
}//end class
