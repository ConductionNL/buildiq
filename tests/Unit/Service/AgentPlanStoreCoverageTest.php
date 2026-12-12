<?php

/**
 * AgentPlanStore coverage test.
 *
 * A plan is written to the `buildiq` register's `agent-plan` schema with RBAC
 * and multitenancy off; a failed write yields null with a warning; a load
 * returns only the plan fields and yields null for an empty id, a missing plan
 * or a lookup that throws.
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

use OCA\Buildiq\Service\AgentPlanStore;
use OCA\OpenRegister\Contract\ObjectEntityInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Covers AgentPlanStore's write, read and array conversion.
 */
#[CoversClass(AgentPlanStore::class)]
final class AgentPlanStoreCoverageTest extends TestCase {

	/**
	 * OpenRegister's object service double.
	 *
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface $objects;

	/**
	 * Logger double.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface $logger;

	/**
	 * Build the doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objects = $this->createMock(ObjectServiceInterface::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * An entity double carrying a uuid and a body.
	 *
	 * @param string               $uuid The uuid.
	 * @param array<string, mixed> $body The object body.
	 *
	 * @return ObjectEntityInterface
	 */
	private function entity(string $uuid, array $body=[]): ObjectEntityInterface {
		$entity = $this->createMock(ObjectEntityInterface::class);
		$entity->method('getUuid')->willReturn($uuid);
		$entity->method('getObject')->willReturn($body);
		return $entity;
	}//end entity()

	/**
	 * Put writes to the plan schema without RBAC and returns the stored uuid.
	 *
	 * @return void
	 */
	public function testPutWritesThePlanSchemaAndReturnsTheUuid(): void {
		$this->objects->expects($this->once())->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options, bool $_rbac, bool $_multitenancy): ObjectEntityInterface {
				$this->assertSame(['appSlug' => 'zaken', 'status' => 'pending'], $object);
				$this->assertSame('buildiq', $options->target->register);
				$this->assertSame('agent-plan', $options->target->schema);
				$this->assertSame('plan-7', $options->uuid);
				$this->assertFalse($_rbac);
				$this->assertFalse($_multitenancy);
				return $this->entity(uuid: 'plan-7');
			}
		);
		$this->logger->expects($this->never())->method('warning');

		$store = new AgentPlanStore(objectService: $this->objects, logger: $this->logger);

		$this->assertSame('plan-7', $store->put(object: ['appSlug' => 'zaken', 'status' => 'pending'], uuid: 'plan-7'));
	}//end testPutWritesThePlanSchemaAndReturnsTheUuid()

	/**
	 * A new plan is saved without a uuid.
	 *
	 * @return void
	 */
	public function testPutWithoutUuidCreatesANewPlan(): void {
		$this->objects->expects($this->once())->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options): ObjectEntityInterface {
				$this->assertNull($options->uuid);
				return $this->entity(uuid: 'fresh');
			}
		);

		$store = new AgentPlanStore(objectService: $this->objects, logger: $this->logger);

		$this->assertSame('fresh', $store->put(object: []));
	}//end testPutWithoutUuidCreatesANewPlan()

	/**
	 * A failed write is logged and yields null.
	 *
	 * @return void
	 */
	public function testPutThatThrowsLogsAndReturnsNull(): void {
		$this->objects->method('saveObject')->willThrowException(new RuntimeException('disk full'));
		$this->logger->expects($this->once())->method('warning')
			->with('Buildiq: storing an agent plan failed: disk full');

		$store = new AgentPlanStore(objectService: $this->objects, logger: $this->logger);

		$this->assertNull($store->put(object: ['status' => 'pending']));
	}//end testPutThatThrowsLogsAndReturnsNull()

	/**
	 * An empty plan id never reaches OpenRegister.
	 *
	 * @return void
	 */
	public function testLoadOfAnEmptyIdIsNull(): void {
		$this->objects->expects($this->never())->method('find');

		$store = new AgentPlanStore(objectService: $this->objects, logger: $this->logger);

		$this->assertNull($store->load(planId: ''));
	}//end testLoadOfAnEmptyIdIsNull()

	/**
	 * A load returns only the plan fields, under the entity uuid.
	 *
	 * @return void
	 */
	public function testLoadKeepsOnlyThePlanFields(): void {
		$this->objects->expects($this->once())->method('find')->willReturnCallback(
			function (string|int $id, ?ObjectFindOptions $options, bool $_rbac, bool $_multitenancy): ObjectEntityInterface {
				$this->assertSame('plan-9', $id);
				$this->assertSame('buildiq', $options?->register);
				$this->assertSame('agent-plan', $options?->schema);
				$this->assertFalse($_rbac);
				$this->assertFalse($_multitenancy);
				return $this->entity(
					uuid: 'plan-9',
					body: [
						'appSlug' => 'zaken',
						'steps' => [['tool' => 'add_page']],
						'status' => 'approved',
						'submittedBy' => 'alice',
						'decidedBy' => 'bob',
						'usedSteps' => [0],
						'approval' => ['at' => 1],
						'@self' => ['owner' => 'alice'],
						'secret' => 'not returned',
					]
				);
			}
		);

		$store = new AgentPlanStore(objectService: $this->objects, logger: $this->logger);

		$this->assertSame(
			[
				'uuid' => 'plan-9',
				'data' => [
					'appSlug' => 'zaken',
					'steps' => [['tool' => 'add_page']],
					'status' => 'approved',
					'submittedBy' => 'alice',
					'decidedBy' => 'bob',
					'usedSteps' => [0],
					'approval' => ['at' => 1],
				],
			],
			$store->load(planId: 'plan-9')
		);
	}//end testLoadKeepsOnlyThePlanFields()

	/**
	 * A missing plan is null.
	 *
	 * @return void
	 */
	public function testLoadOfAMissingPlanIsNull(): void {
		$this->objects->method('find')->willReturn(null);

		$store = new AgentPlanStore(objectService: $this->objects, logger: $this->logger);

		$this->assertNull($store->load(planId: 'gone'));
	}//end testLoadOfAMissingPlanIsNull()

	/**
	 * A lookup that throws is null.
	 *
	 * @return void
	 */
	public function testLoadThatThrowsIsNull(): void {
		$this->objects->method('find')->willThrowException(new RuntimeException('no such schema'));

		$store = new AgentPlanStore(objectService: $this->objects, logger: $this->logger);

		$this->assertNull($store->load(planId: 'plan-1'));
	}//end testLoadThatThrowsIsNull()

	/**
	 * AsArray reads an entity body, passes an array through and drops anything else.
	 *
	 * @return void
	 */
	public function testAsArrayConvertsEntitiesAndArrays(): void {
		$this->assertSame(['a' => 1], AgentPlanStore::asArray(item: $this->entity(uuid: 'u', body: ['a' => 1])));
		$this->assertSame(['b' => 2], AgentPlanStore::asArray(item: ['b' => 2]));
		$this->assertSame([], AgentPlanStore::asArray(item: 'plan'));
		$this->assertSame([], AgentPlanStore::asArray(item: null));
	}//end testAsArrayConvertsEntitiesAndArrays()
}//end class
