<?php

/**
 * Buildiq CreationPublication test
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service\Creation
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

namespace OCA\Buildiq\Tests\Unit\Service\Creation;

use OCA\Buildiq\Exception\WizardCreationException;
use OCA\Buildiq\Service\Creation\CreationPublication;
use OCA\Buildiq\Service\Creation\CreationRollback;
use OCA\Buildiq\Service\Creation\VersionRegisterProvisioner;
use OCA\Buildiq\Service\RegisterStore;
use OCA\OpenRegister\Contract\ObjectEntityInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Service\RegisterService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The last wizard steps: chaining the versions, setting the production version and publishing the route.
 */
class CreationPublicationTest extends TestCase {

	private ObjectServiceInterface&MockObject $objects;

	private CreationPublication $publication;

	/**
	 * Wire the doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objects = $this->createMock(ObjectServiceInterface::class);
		$logger = $this->createMock(LoggerInterface::class);
		$store = new RegisterStore($this->objects, $this->createMock(RegisterMapper::class), $this->createMock(SchemaMapper::class));
		$rollback = new CreationRollback(
			logger: $logger,
			store: $store,
			registers: new VersionRegisterProvisioner(store: $store, registerService: $this->createMock(RegisterService::class), logger: $logger),
		);

		$this->publication = new CreationPublication(logger: $logger, store: $store, rollback: $rollback);
	}//end setUp()

	/**
	 * An entity double whose data is the given object.
	 *
	 * @param array<string,mixed> $object The entity data.
	 *
	 * @return ObjectEntityInterface
	 */
	private function entity(array $object): ObjectEntityInterface {
		$entity = $this->createMock(ObjectEntityInterface::class);
		$entity->method('getObject')->willReturn($object);

		return $entity;
	}//end entity()

	/**
	 * Each version is saved with the next one in its chain as promotesTo, and the last is left alone.
	 *
	 * @return void
	 */
	public function testEachVersionPromotesToTheNextOne(): void {
		$saved = [];
		$this->objects->method('saveObject')->willReturnCallback(
			function (array $object, $options) use (&$saved) {
				$saved[$options->uuid] = $object['promotesTo'] ?? null;
				return $this->entity(object: $object);
			}
		);

		$this->publication->wirePromotionChain(
			plan: ['versions' => [['slug' => 'dev'], ['slug' => 'staging'], ['slug' => 'prod']]],
			state: [
				'versionUuids' => ['dev' => 'u-dev', 'staging' => 'u-staging', 'prod' => 'u-prod'],
				'versionPayloads' => ['dev' => ['slug' => 'dev'], 'staging' => ['slug' => 'staging']],
			]
		);

		self::assertSame(['u-dev' => 'u-staging', 'u-staging' => 'u-prod'], $saved);
	}//end testEachVersionPromotesToTheNextOne()

	/**
	 * The Application is saved with its terminal version as production version.
	 *
	 * @return void
	 */
	public function testTheLastVersionBecomesTheProductionVersion(): void {
		$captured = null;
		$uuid = null;
		$this->objects->method('saveObject')->willReturnCallback(
			function (array $object, $options) use (&$captured, &$uuid) {
				$captured = $object;
				$uuid = $options->uuid;
				return $this->entity(object: $object);
			}
		);

		$this->publication->setProductionVersion(
			applicationPayload: ['slug' => 'demo'],
			plan: ['versions' => [['slug' => 'dev'], ['slug' => 'prod']]],
			state: ['versionUuids' => ['dev' => 'u-dev', 'prod' => 'u-prod'], 'applicationUuid' => 'app-1']
		);

		self::assertSame('u-prod', $captured['productionVersion']);
		self::assertSame('demo', $captured['slug']);
		self::assertSame('app-1', $uuid);
	}//end testTheLastVersionBecomesTheProductionVersion()

	/**
	 * The published route is tracked in the state so a later failure can remove it.
	 *
	 * @return void
	 */
	public function testThePublishedRouteIsTrackedForRollback(): void {
		$this->objects->method('saveObject')->willReturn($this->entity(object: ['id' => 'route-9']));
		$state = ['applicationUuid' => 'app-1'];

		$this->publication->publishRoute(plan: ['slug' => 'demo'], state: $state);

		self::assertSame(['route-9'], $state['routeUuids']);
	}//end testThePublishedRouteIsTrackedForRollback()

	/**
	 * A failed route save rolls the creation back and names the step.
	 *
	 * @return void
	 */
	public function testAFailedRouteSaveRollsBackAtThePublishRouteStep(): void {
		$this->objects->method('saveObject')->willThrowException(new \RuntimeException('no route'));
		$state = ['applicationUuid' => 'app-1'];

		try {
			$this->publication->publishRoute(plan: ['slug' => 'demo'], state: $state);
			self::fail('The publication must throw.');
		} catch (WizardCreationException $e) {
			self::assertSame('publish-route', $e->getFailedAtStep());
			self::assertSame('no route', $e->getMessage());
		}
	}//end testAFailedRouteSaveRollsBackAtThePublishRouteStep()
}//end class
