<?php

/**
 * Buildiq CreationRollback test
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
use OCA\Buildiq\Service\Creation\CreationRollback;
use OCA\Buildiq\Service\Creation\VersionRegisterProvisioner;
use OCA\Buildiq\Service\RegisterStore;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Service\RegisterService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tearing a failed wizard creation down: what is deleted, in which order, and what is reported as left behind.
 */
class CreationRollbackTest extends TestCase {

	private ObjectServiceInterface&MockObject $objects;

	private RegisterMapper&MockObject $registerMapper;

	private RegisterService&MockObject $registerService;

	private CreationRollback $rollback;

	/**
	 * Wire the doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objects = $this->createMock(ObjectServiceInterface::class);
		$this->registerMapper = $this->createMock(RegisterMapper::class);
		$this->registerService = $this->createMock(RegisterService::class);
		$logger = $this->createMock(LoggerInterface::class);
		$store = new RegisterStore($this->objects, $this->registerMapper, $this->createMock(SchemaMapper::class));

		$this->rollback = new CreationRollback(
			logger: $logger,
			store: $store,
			registers: new VersionRegisterProvisioner(store: $store, registerService: $this->registerService, logger: $logger),
		);
	}//end setUp()

	/**
	 * The failure is thrown with a complete rollback when every created object and register is removed.
	 *
	 * @return void
	 */
	public function testACompleteRollbackDeletesEverythingAndReportsComplete(): void {
		$deleted = [];
		$this->objects->method('deleteObject')->willReturnCallback(
			function ($deletion) use (&$deleted) {
				$deleted[] = $deletion->uuid;
				return true;
			}
		);
		$this->registerService->expects(self::exactly(2))->method('delete');

		$state = [
			'routeUuids' => ['route-1'],
			'registerSlugs' => ['reg-a', 'reg-b'],
			'versionUuids' => ['dev' => 'v-dev', 'prod' => 'v-prod'],
			'applicationUuid' => 'app-1',
		];

		try {
			$this->rollback->rollbackAndThrow(state: $state, failedAtStep: 'publish-route', cause: 'boom');
			self::fail('The rollback must throw.');
		} catch (WizardCreationException $e) {
			self::assertSame('complete', $e->getRollbackStatus());
			self::assertSame('publish-route', $e->getFailedAtStep());
			self::assertSame('boom', $e->getMessage());
			self::assertSame([], $e->getOrphanedResources());
		}

		self::assertSame(['route-1', 'v-prod', 'v-dev', 'app-1'], $deleted);
	}//end testACompleteRollbackDeletesEverythingAndReportsComplete()

	/**
	 * An object that cannot be deleted is named in the orphaned resources and the rollback is partial.
	 *
	 * @return void
	 */
	public function testAnObjectThatCannotBeDeletedMakesTheRollbackPartial(): void {
		$this->objects->method('deleteObject')->willThrowException(new \RuntimeException('locked'));

		try {
			$this->rollback->rollbackAndThrow(state: ['applicationUuid' => 'app-1'], failedAtStep: 'create-version-dev', cause: new \RuntimeException('root'));
			self::fail('The rollback must throw.');
		} catch (WizardCreationException $e) {
			self::assertSame('partial', $e->getRollbackStatus());
			self::assertSame(['application:app-1'], $e->getOrphanedResources());
			self::assertSame('root', $e->getMessage());
		}
	}//end testAnObjectThatCannotBeDeletedMakesTheRollbackPartial()

	/**
	 * A register that cannot be deleted is reported by its slug.
	 *
	 * @return void
	 */
	public function testARegisterThatCannotBeDeletedIsReportedBySlug(): void {
		$this->registerMapper->method('find')->willThrowException(new \RuntimeException('gone'));

		try {
			$this->rollback->rollbackAndThrow(state: ['registerSlugs' => ['reg-a']], failedAtStep: 'register-provision-dev', cause: 'x');
			self::fail('The rollback must throw.');
		} catch (WizardCreationException $e) {
			self::assertSame('partial', $e->getRollbackStatus());
			self::assertSame(['reg-a'], $e->getOrphanedResources());
		}
	}//end testARegisterThatCannotBeDeletedIsReportedBySlug()
}//end class
