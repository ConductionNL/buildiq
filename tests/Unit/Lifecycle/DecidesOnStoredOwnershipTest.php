<?php

/**
 * Unit tests for the DecidesOnStoredOwnership trait.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Lifecycle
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

namespace OCA\Buildiq\Tests\Unit\Lifecycle;

use OCA\Buildiq\Lifecycle\DecidesOnStoredOwnership;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Lifecycle\GuardResult;
use OCA\OpenRegister\Lifecycle\LifecycleGuardContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * checkTransition() hands check() the payload with the stored object's ownership fields.
 */
#[CoversClass(\OCA\Buildiq\Lifecycle\DecidesOnStoredOwnership::class)]
class DecidesOnStoredOwnershipTest extends TestCase {

	/**
	 * A guard using the trait that records what check() was given.
	 *
	 * @return object
	 */
	private static function guard(): object {
		return new class {
			use DecidesOnStoredOwnership;

			/**
			 * The arguments check() was called with.
			 *
			 * @var array<int, array{object: array<string, mixed>, action: string, userId: string}>
			 */
			public array $calls = [];

			/**
			 * The ownership fields.
			 *
			 * @return array<int, string>
			 */
			protected function storedOwnershipFields(): array {
				return ['owner', 'application'];
			}

			/**
			 * Record the call and allow it.
			 *
			 * @param array<string, mixed> $object The object as decided on.
			 * @param string               $action The action.
			 * @param string               $userId The user.
			 *
			 * @return GuardResult
			 */
			public function check(array $object, string $action, string $userId): GuardResult {
				$this->calls[] = ['object' => $object, 'action' => $action, 'userId' => $userId];
				return GuardResult::allow();
			}
		};

	}//end guard()

	/**
	 * A guard context over a stored object.
	 *
	 * @param array<string, mixed> $payload The incoming payload.
	 * @param array<string, mixed> $stored  The stored object.
	 *
	 * @return LifecycleGuardContext
	 */
	private function context(array $payload, array $stored): LifecycleGuardContext {
		$entity = $this->createMock(ObjectEntity::class);
		$entity->method('getObject')->willReturn($stored);

		return new LifecycleGuardContext(object: $payload, stored: $entity, action: 'publish', userId: 'bob');

	}//end context()

	/**
	 * The stored owner replaces the one in the payload, other fields pass through, and action and user are handed on.
	 *
	 * @return void
	 */
	public function testTheStoredOwnershipOverridesThePayload(): void {
		$guard = self::guard();

		$result = $guard->checkTransition($this->context(
			payload: ['owner' => 'bob', 'application' => 'app-evil', 'title' => 'New title'],
			stored: ['owner' => 'alice', 'application' => 'app-1', 'title' => 'Old title']
		));

		$this->assertTrue($result->isAllowed());
		$this->assertSame(
			[['object' => ['title' => 'New title', 'owner' => 'alice', 'application' => 'app-1'], 'action' => 'publish', 'userId' => 'bob']],
			$guard->calls
		);

	}//end testTheStoredOwnershipOverridesThePayload()

	/**
	 * A field the stored object does not carry is removed, so the payload cannot add it.
	 *
	 * @return void
	 */
	public function testThePayloadCannotAddAnOwnershipField(): void {
		$guard = self::guard();

		$guard->checkTransition($this->context(
			payload: ['owner' => 'bob', 'application' => 'app-evil'],
			stored: ['application' => 'app-1']
		));

		$this->assertSame(['application' => 'app-1'], $guard->calls[0]['object']);

	}//end testThePayloadCannotAddAnOwnershipField()
}//end class
