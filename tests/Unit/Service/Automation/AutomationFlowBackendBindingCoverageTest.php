<?php

/**
 * Coverage tests for AutomationFlowBackend: unreadable registers and versions,
 * and binding/unbinding when the version's application cannot be resolved.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service\Automation
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\Automation;

use OCA\Buildiq\Exception\UnsupportedAutomationCombinationException;
use OCA\Buildiq\Service\Automation\AutomationFlowBackend;
use OCA\Buildiq\Service\Automation\AutomationRecords;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\Flow;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\Flow\FlowService;
use OCA\OpenRegister\Service\Flow\FlowVersionServiceInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Edge cases of {@see AutomationFlowBackend}.
 */
#[CoversClass(AutomationFlowBackend::class)]
#[UsesClass(AutomationRecords::class)]
#[UsesClass(\OCA\Buildiq\Support\ObjectRecord::class)]
#[UsesClass(UnsupportedAutomationCombinationException::class)]
final class AutomationFlowBackendBindingCoverageTest extends TestCase {

	private ObjectServiceInterface&MockObject $objects;

	private FlowService&MockObject $flows;

	private FlowVersionServiceInterface&MockObject $versions;

	private RegisterMapper&MockObject $registers;

	private LoggerInterface&MockObject $logger;

	/**
	 * What find() answers for the version; a Throwable is thrown.
	 *
	 * @var array<string,mixed>|\Throwable|null
	 */
	private array|\Throwable|null $version = null;

	/**
	 * What find() answers for the application; a Throwable is thrown.
	 *
	 * @var array<string,mixed>|\Throwable|null
	 */
	private array|\Throwable|null $application = null;

	/**
	 * Wire the mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objects = $this->createMock(ObjectServiceInterface::class);
		$this->flows = $this->createMock(FlowService::class);
		$this->versions = $this->createMock(FlowVersionServiceInterface::class);
		$this->registers = $this->createMock(RegisterMapper::class);
		$this->logger = $this->createMock(LoggerInterface::class);

		$this->objects->method('find')->willReturnCallback(
			function (int|string $id, ?ObjectFindOptions $options = null): ?ObjectEntity {
				$answer = $options?->schema === 'applicationVersion' ? $this->version : $this->application;
				if ($answer instanceof \Throwable) {
					throw $answer;
				}

				if ($answer === null) {
					return null;
				}

				$entity = $this->createMock(ObjectEntity::class);
				$entity->method('jsonSerialize')->willReturn($answer);
				$entity->method('getObject')->willReturn($answer);
				return $entity;
			}
		);
	}//end setUp()

	/**
	 * The backend under test.
	 *
	 * @return AutomationFlowBackend
	 */
	private function backend(): AutomationFlowBackend {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			fn (string $id): object => match ($id) {
				FlowService::class => $this->flows,
				FlowVersionServiceInterface::class => $this->versions,
			}
		);

		return new AutomationFlowBackend(
			container: $container,
			objectService: $this->objects,
			registerMapper: $this->registers,
			schemaMapper: $this->createMock(SchemaMapper::class),
			logger: $this->logger,
		);
	}//end backend()

	/**
	 * A freshly stored flow.
	 *
	 * @return Flow
	 */
	private static function stored(): Flow {
		$flow = new Flow();
		$flow->setUuid('flow-1');
		return $flow;
	}//end stored()

	/**
	 * An unreadable register is refused by name, carrying the cause.
	 *
	 * @return void
	 */
	public function testScopeRefusesAnUnreadableRegister(): void {
		$this->version = ['register' => 'claims-main'];
		$cause = new RuntimeException('register gone');
		$this->registers->method('find')->willThrowException($cause);

		try {
			$this->backend()->scope('v-1');
			self::fail('Expected a refusal.');
		} catch (UnsupportedAutomationCombinationException $e) {
			self::assertSame('The register "claims-main" of this automation\'s app version could not be read.', $e->getMessage());
			self::assertSame($cause, $e->getPrevious());
		}
	}//end testScopeRefusesAnUnreadableRegister()

	/**
	 * Without a version uuid, scope is refused before any lookup.
	 *
	 * @return void
	 */
	public function testScopeRefusesAMissingVersionUuid(): void {
		$this->objects->expects(self::never())->method('find');
		$this->expectException(UnsupportedAutomationCombinationException::class);
		$this->expectExceptionMessage('This automation belongs to no app version, so its steps cannot be compiled.');

		$this->backend()->scope('');
	}//end testScopeRefusesAMissingVersionUuid()

	/**
	 * A failing version lookup is logged and refused as unreadable.
	 *
	 * @return void
	 */
	public function testScopeRefusesAVersionWhoseLookupFails(): void {
		$this->version = new RuntimeException('db down');
		$this->logger->expects(self::once())->method('warning')
			->with('Buildiq: AutomationFlowBackend could not load version "v-1": db down');
		$this->expectException(UnsupportedAutomationCombinationException::class);
		$this->expectExceptionMessage('The app version of this automation could not be read.');

		$this->backend()->scope('v-1');
	}//end testScopeRefusesAVersionWhoseLookupFails()

	/**
	 * A new flow on an unreadable version is stored but not bound.
	 *
	 * @return void
	 */
	public function testApplyOnAnUnreadableVersionStoresWithoutBinding(): void {
		$this->version = null;
		$this->flows->method('save')->willReturn(self::stored());
		$this->objects->expects(self::never())->method('saveObject');

		self::assertSame('flow-1', $this->backend()->apply(['name' => 'aut-x', 'nodes' => [], 'edges' => []], null, true, 'v-1'));
	}//end testApplyOnAnUnreadableVersionStoresWithoutBinding()

	/**
	 * A version without an application relation logs and binds nothing.
	 *
	 * @return void
	 */
	public function testApplyOnAVersionWithoutAnApplicationLogsAndBindsNothing(): void {
		$this->version = ['register' => 'r', 'application' => 42];
		$this->flows->method('save')->willReturn(self::stored());
		$this->objects->expects(self::never())->method('saveObject');
		$this->logger->expects(self::once())->method('warning')
			->with('Buildiq: AutomationFlowBackend found no application on version "v-1"; the flow is not bound.');

		$this->backend()->apply(['name' => 'aut-x'], null, true, 'v-1');
	}//end testApplyOnAVersionWithoutAnApplicationLogsAndBindsNothing()

	/**
	 * An application relation given as an object binds onto that application's uuid.
	 *
	 * @return void
	 */
	public function testApplyBindsThroughAnObjectShapedApplicationRelation(): void {
		$this->version = ['register' => 'r', 'application' => ['id' => 'app-7']];
		$this->application = ['slug' => 'claims', 'flows' => []];
		$this->flows->method('save')->willReturn(self::stored());
		$saved = null;
		$this->objects->expects(self::once())->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options) use (&$saved): ObjectEntity {
				$saved = [$object, $options->uuid, $options->target->schema];
				return $this->createMock(ObjectEntity::class);
			}
		);

		$this->backend()->apply(['name' => 'aut-x'], null, true, 'v-1');

		self::assertSame([['slug' => 'claims', 'flows' => [['label' => 'aut-x', 'flow' => 'flow-1']]], 'app-7', 'built-app'], $saved);
	}//end testApplyBindsThroughAnObjectShapedApplicationRelation()

	/**
	 * A failing or empty application lookup binds nothing; the failure is logged.
	 *
	 * @return void
	 */
	public function testApplyOnAnUnreadableApplicationBindsNothing(): void {
		$this->version = ['register' => 'r', 'application' => 'app-1'];
		$this->flows->method('save')->willReturn(self::stored());
		$this->objects->expects(self::never())->method('saveObject');
		$this->logger->expects(self::once())->method('warning')
			->with('Buildiq: AutomationFlowBackend could not load application "app-1": locked');

		$this->application = new RuntimeException('locked');
		$this->backend()->apply(['name' => 'aut-x'], null, true, 'v-1');
		$this->application = null;
		$this->backend()->apply(['name' => 'aut-x'], null, true, 'v-1');
	}//end testApplyOnAnUnreadableApplicationBindsNothing()

	/**
	 * Removing an empty flow uuid touches nothing.
	 *
	 * @return void
	 */
	public function testRemoveOfAnEmptyUuidDoesNothing(): void {
		$this->flows->expects(self::never())->method(self::anything());
		$this->objects->expects(self::never())->method(self::anything());

		$this->backend()->remove('', 'v-1');
	}//end testRemoveOfAnEmptyUuidDoesNothing()

	/**
	 * Removing a gone flow from a version-less automation deletes and unbinds nothing.
	 *
	 * @return void
	 */
	public function testRemoveWithoutAVersionUnbindsNothing(): void {
		$this->flows->method('find')->willThrowException(new RuntimeException('no such flow'));
		$this->flows->expects(self::never())->method('delete');
		$this->objects->expects(self::never())->method('saveObject');

		$this->backend()->remove('flow-1', '');
	}//end testRemoveWithoutAVersionUnbindsNothing()
}//end class
