<?php

/**
 * Tests for AutomationRecordStore: the OpenRegister access of the automation write service.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service\Automation
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\Automation;

use OCA\Buildiq\Service\Automation\AutomationRecordStore;
use OCA\OpenRegister\Contract\ObjectEntityInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Saves and deletes without the object ACL, reads by uuid or slug and answers null on a miss or a failure.
 */
#[CoversClass(AutomationRecordStore::class)]
final class AutomationRecordStoreTest extends TestCase {
	/**
	 * The object service double.
	 *
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface $objects;

	/**
	 * The store under test.
	 *
	 * @var AutomationRecordStore
	 */
	private AutomationRecordStore $store;

	/**
	 * Build the store over a double.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objects = $this->createMock(ObjectServiceInterface::class);
		$this->store = new AutomationRecordStore(objectService: $this->objects);
	}//end setUp()

	/**
	 * An entity that serialises to the given data.
	 *
	 * @param array<string,mixed> $data The entity's data.
	 *
	 * @return ObjectEntityInterface
	 */
	private function entity(array $data): ObjectEntityInterface {
		$entity = $this->createMock(ObjectEntityInterface::class);
		$entity->method('jsonSerialize')->willReturn($data);
		return $entity;
	}//end entity()

	/**
	 * A save skips the object ACL, carries the uuid and returns the saved data.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 */
	public function testSaveSkipsTheObjectAclAndReturnsTheSavedData(): void {
		$this->objects->expects(self::once())->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options, bool $_rbac) {
				self::assertSame(['name' => 'Nightly'], $object);
				self::assertFalse($_rbac);
				self::assertSame('a-1', $options->uuid);
				return $this->entity(['name' => 'Nightly', 'id' => 'a-1']);
			}
		);

		self::assertSame(['name' => 'Nightly', 'id' => 'a-1'], $this->store->save(automation: ['name' => 'Nightly'], uuid: 'a-1'));
	}//end testSaveSkipsTheObjectAclAndReturnsTheSavedData()

	/**
	 * A delete names the automation and skips the object ACL.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 */
	public function testDeleteNamesTheAutomationAndSkipsTheObjectAcl(): void {
		$this->objects->expects(self::once())->method('deleteObject')->willReturnCallback(
			function (ObjectDeletion $deletion, bool $_rbac): bool {
				self::assertSame('a-1', $deletion->uuid);
				self::assertFalse($_rbac);
				return true;
			}
		);

		$this->store->delete(uuid: 'a-1');
	}//end testDeleteNamesTheAutomationAndSkipsTheObjectAcl()

	/**
	 * A read answers the record, and null for a miss or a failed read.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 */
	public function testFindAutomationAnswersTheRecordOrNull(): void {
		$this->objects->expects(self::exactly(3))->method('find')->willReturnCallback(
			function (string $id): ?ObjectEntityInterface {
				return match ($id) {
					'a-1' => $this->entity(['id' => 'a-1']),
					'gone' => null,
					default => throw new RuntimeException('down'),
				};
			}
		);

		self::assertSame(['id' => 'a-1'], $this->store->findAutomation(uuid: 'a-1'));
		self::assertNull($this->store->findAutomation(uuid: 'gone'));
		self::assertNull($this->store->findAutomation(uuid: 'broken'));
	}//end testFindAutomationAnswersTheRecordOrNull()

	/**
	 * An empty slug is not read, a found Application is returned, a miss or a failure answers null.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 */
	public function testFindApplicationSkipsAnEmptySlugAndAnswersNullOnAMiss(): void {
		$this->objects->expects(self::exactly(3))->method('find')->willReturnCallback(
			function (string $id): ?ObjectEntityInterface {
				return match ($id) {
					'hello' => $this->entity(['slug' => 'hello']),
					'gone' => null,
					default => throw new RuntimeException('down'),
				};
			}
		);

		self::assertNull($this->store->findApplication(slug: ''));
		self::assertSame(['slug' => 'hello'], $this->store->findApplication(slug: 'hello'));
		self::assertNull($this->store->findApplication(slug: 'gone'));
		self::assertNull($this->store->findApplication(slug: 'broken'));
	}//end testFindApplicationSkipsAnEmptySlugAndAnswersNullOnAMiss()
}//end class
