<?php

/**
 * Coverage tests for ManualAutomationRun.
 *
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service\Automation
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-24-logic-automation-actions-that-run/specs/automation-designer/spec.md#requirement-app-users-run-manual-automations-from-a-record-req-bqar-006
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\Automation;

use OCA\Buildiq\Kernel\Contracts\AutomationRunRecorderInterface;
use OCA\Buildiq\Kernel\Contracts\ObjectSchemaSlugResolverInterface;
use OCA\Buildiq\Service\Automation\AutomationRecords;
use OCA\Buildiq\Service\Automation\ManualAutomationRun;
use OCA\Buildiq\Service\Automation\ManualRunReconciler;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\FlowRun;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\Flow\FlowRunOptions;
use OCA\OpenRegister\Service\Flow\FlowService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * Listing, subject reading and starting of manual automations.
 */
#[CoversClass(ManualAutomationRun::class)]
#[UsesClass(AutomationRecords::class)]
#[UsesClass(ObjectRecord::class)]
final class ManualAutomationRunCoverageTest extends TestCase {

	/**
	 * @var ContainerInterface&MockObject
	 */
	private ContainerInterface&MockObject $container;

	/**
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface&MockObject $objects;

	/**
	 * Mock the boundaries.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->container = $this->createMock(ContainerInterface::class);
		$this->objects   = $this->createMock(ObjectServiceInterface::class);
	}//end setUp()

	/**
	 * A runnable manual automation.
	 *
	 * @param array<string,mixed> $over Overrides.
	 *
	 * @return array<string,mixed>
	 */
	private static function automation(array $over = []): array {
		return array_merge(
			[
				'id' => 'auto-1',
				'name' => 'Approve',
				'enabled' => true,
				'trigger' => ['type' => 'manual', 'schema' => 'permit'],
				'provenance' => ['flowUuid' => 'flow-1'],
			],
			$over
		);
	}//end automation()

	/**
	 * isRunnable needs a manual trigger, enabled === true and a flow uuid.
	 *
	 * @return void
	 */
	public function testIsRunnable(): void {
		$svc = new ManualAutomationRun(container: $this->container, objectService: $this->objects);

		self::assertTrue($svc->isRunnable(automation: self::automation()));
		self::assertFalse($svc->isRunnable(automation: self::automation(['trigger' => 'manual'])));
		self::assertFalse($svc->isRunnable(automation: self::automation(['trigger' => ['type' => 'event']])));
		self::assertFalse($svc->isRunnable(automation: self::automation(['enabled' => 'yes'])));
		self::assertFalse($svc->isRunnable(automation: self::automation(['provenance' => 'flow-1'])));
		self::assertFalse($svc->isRunnable(automation: self::automation(['provenance' => []])));
	}//end testIsRunnable()

	/**
	 * listFor queries buildiq's automation schema for the app and keeps the runnable ones of the schema.
	 *
	 * @return void
	 */
	public function testListForFiltersRunnableOfSchema(): void {
		$this->objects->expects($this->once())
			->method('findAll')
			->with(
				[
					'filters' => ['register' => 'buildiq', 'schema' => 'automation', 'applicationSlug' => 'permits'],
					'limit' => 100,
				],
				false
			)
			->willReturn([
				self::automation(),
				self::automation(['id' => null, 'uuid' => 'auto-2', 'name' => null, 'slug' => 'second']),
				self::automation(['id' => 'auto-3', 'trigger' => ['type' => 'manual', 'schema' => 'other']]),
				self::automation(['id' => 'auto-4', 'enabled' => false]),
			]);

		$svc = new ManualAutomationRun(container: $this->container, objectService: $this->objects);

		self::assertSame(
			[
				['uuid' => 'auto-1', 'name' => 'Approve'],
				['uuid' => 'auto-2', 'name' => 'second'],
			],
			$svc->listFor(applicationSlug: 'permits', schemaSlug: 'permit')
		);
	}//end testListForFiltersRunnableOfSchema()

	/**
	 * An empty uuid, a throwing find and a missing record all read as null.
	 *
	 * @return void
	 */
	public function testReadableSubjectNullCases(): void {
		$svc = new ManualAutomationRun(container: $this->container, objectService: $this->objects);
		self::assertNull($svc->readableSubject(objectUuid: '', schemaSlug: ''));

		$this->objects->method('find')->willReturnOnConsecutiveCalls(
			$this->throwException(new RuntimeException('forbidden')),
			null
		);
		self::assertNull($svc->readableSubject(objectUuid: 'obj-1', schemaSlug: ''));
		self::assertNull($svc->readableSubject(objectUuid: 'obj-1', schemaSlug: ''));
	}//end testReadableSubjectNullCases()

	/**
	 * Build a record entity.
	 *
	 * @param string|null $uuid The uuid.
	 *
	 * @return ObjectEntity
	 */
	private static function record(?string $uuid = 'obj-1'): ObjectEntity {
		$record = new ObjectEntity();
		$record->setUuid($uuid);
		$record->setRegister('5');
		$record->setSchema('12');
		return $record;
	}//end record()

	/**
	 * With no schema to match, any readable record is the subject; a null uuid falls back to the asked one.
	 *
	 * @return void
	 */
	public function testReadableSubjectWithoutSchema(): void {
		$this->objects->method('find')->with('obj-9')->willReturn(self::record(uuid: null));
		$this->container->expects($this->never())->method('get');

		$svc = new ManualAutomationRun(container: $this->container, objectService: $this->objects);

		self::assertSame(
			['uuid' => 'obj-9', 'register' => '5', 'schema' => '12'],
			$svc->readableSubject(objectUuid: 'obj-9', schemaSlug: '')
		);
	}//end testReadableSubjectWithoutSchema()

	/**
	 * The record's schema id is resolved to a slug before comparing.
	 *
	 * @return void
	 */
	public function testReadableSubjectResolvesSchemaSlug(): void {
		$record = self::record();
		$this->objects->method('find')->willReturn($record);
		$resolver = $this->createMock(ObjectSchemaSlugResolverInterface::class);
		$resolver->method('schemaSlug')->with($record)->willReturn('permit');
		$this->container->method('get')->with(ObjectSchemaSlugResolverInterface::class)->willReturn($resolver);

		$svc = new ManualAutomationRun(container: $this->container, objectService: $this->objects);

		self::assertSame(
			['uuid' => 'obj-1', 'register' => '5', 'schema' => '12'],
			$svc->readableSubject(objectUuid: 'obj-1', schemaSlug: 'permit')
		);
		self::assertNull($svc->readableSubject(objectUuid: 'obj-1', schemaSlug: 'other'));
	}//end testReadableSubjectResolvesSchemaSlug()

	/**
	 * Without a resolver (or with an empty slug) the stored schema value is compared.
	 *
	 * @return void
	 */
	public function testReadableSubjectFallsBackToStoredSchema(): void {
		$this->objects->method('find')->willReturn(self::record());
		$resolver = $this->createMock(ObjectSchemaSlugResolverInterface::class);
		$resolver->method('schemaSlug')->willReturn('');
		$this->container->method('get')->willReturnOnConsecutiveCalls(
			$this->throwException(new RuntimeException('no resolver')),
			$resolver
		);

		$svc = new ManualAutomationRun(container: $this->container, objectService: $this->objects);

		self::assertSame('12', $svc->readableSubject(objectUuid: 'obj-1', schemaSlug: '12')['schema'] ?? null);
		self::assertNull($svc->readableSubject(objectUuid: 'obj-1', schemaSlug: 'permit'));
	}//end testReadableSubjectFallsBackToStoredSchema()

	/**
	 * start queues the flow run, then records the run waiting with the flow run's uuid.
	 *
	 * @return void
	 */
	public function testStartQueuesAndRecordsWaiting(): void {
		$flowRun = new FlowRun();
		$flowRun->setUuid('run-7');
		$subject = ['uuid' => 'obj-1', 'register' => '5', 'schema' => '12'];

		$flows = $this->createMock(FlowService::class);
		$flows->expects($this->once())
			->method('runForAction')
			->with(
				'flow-1',
				$this->callback(static fn (FlowRunOptions $o): bool => $o->subject === $subject
					&& $o->context === ['automation' => 'auto-1']
					&& $o->sync === false
					&& $o->trigger === 'manual')
			)
			->willReturn($flowRun);
		$this->container->method('get')->with(FlowService::class)->willReturn($flows);

		$runs = $this->createMock(AutomationRunRecorderInterface::class);
		$runs->expects($this->once())
			->method('start')
			->with(self::automation(), 'manual', ['schema' => '12', 'uuid' => 'obj-1'], 'olga')
			->willReturn(['uuid' => 'log-1']);
		$runs->expects($this->once())
			->method('finish')
			->with(['uuid' => 'log-1', 'flowRun' => 'run-7'], 'waiting')
			->willReturn('log-1');

		$svc = new ManualAutomationRun(container: $this->container, objectService: $this->objects, runs: $runs);

		self::assertSame(
			['flowUuid' => 'flow-1', 'run' => 'run-7'],
			$svc->start(automation: self::automation(), subject: $subject, actor: 'olga')
		);
	}//end testStartQueuesAndRecordsWaiting()

	/**
	 * A recorder that could not write (it answers null and logs the error itself)
	 * does not stop the automation: the flow run is still queued and returned.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/automation-designer/spec.md#scenario-a-recorder-failure-does-not-stop-the-automation
	 */
	public function testARecorderThatCannotWriteDoesNotStopTheRun(): void {
		$flowRun = new FlowRun();
		$flowRun->setUuid('run-8');
		$flows = $this->createMock(FlowService::class);
		$flows->expects($this->once())->method('runForAction')->willReturn($flowRun);
		$this->container->method('get')->with(FlowService::class)->willReturn($flows);

		$runs = $this->createMock(AutomationRunRecorderInterface::class);
		$runs->method('start')->willReturn(['uuid' => 'log-2']);
		$runs->expects($this->once())->method('finish')->willReturn(null);

		$svc = new ManualAutomationRun(container: $this->container, objectService: $this->objects, runs: $runs);

		self::assertSame(
			['flowUuid' => 'flow-1', 'run' => 'run-8'],
			$svc->start(automation: self::automation(), subject: ['uuid' => 'obj-1', 'register' => '5', 'schema' => '12'], actor: 'olga')
		);
	}//end testARecorderThatCannotWriteDoesNotStopTheRun()

	/**
	 * A run without uuid is not recorded; the automation uuid falls back to `uuid`.
	 *
	 * @return void
	 */
	public function testStartWithoutRunUuidRecordsNothing(): void {
		$flows = $this->createMock(FlowService::class);
		$flows->expects($this->once())
			->method('runForAction')
			->with('flow-1', $this->callback(static fn (FlowRunOptions $o): bool => $o->context === ['automation' => 'u-2']))
			->willReturn(new FlowRun());
		$this->container->method('get')->willReturn($flows);

		$runs = $this->createMock(AutomationRunRecorderInterface::class);
		$runs->expects($this->never())->method('start');
		$runs->expects($this->never())->method('finish');

		$svc = new ManualAutomationRun(container: $this->container, objectService: $this->objects, runs: $runs);

		self::assertSame(
			['flowUuid' => 'flow-1', 'run' => null],
			$svc->start(automation: self::automation(['id' => null, 'uuid' => 'u-2']), subject: ['uuid' => 'o', 'register' => 'r', 'schema' => 's'])
		);
	}//end testStartWithoutRunUuidRecordsNothing()

	/**
	 * A flow service without runForAction cannot start a run.
	 *
	 * @return void
	 */
	public function testStartWithoutRunForActionIsNull(): void {
		$this->container->method('get')->willReturn(new \stdClass());
		$svc = new ManualAutomationRun(container: $this->container, objectService: $this->objects);

		self::assertNull($svc->start(automation: self::automation(), subject: ['uuid' => 'o', 'register' => 'r', 'schema' => 's']));
	}//end testStartWithoutRunForActionIsNull()

	/**
	 * reconcile delegates to the reconciler.
	 *
	 * @return void
	 */
	public function testReconcileDelegates(): void {
		$reconciler = $this->createMock(ManualRunReconciler::class);
		$reconciler->expects($this->once())->method('reconcile')->with('auto-1');

		$svc = new ManualAutomationRun(container: $this->container, objectService: $this->objects, reconciler: $reconciler);
		$svc->reconcile(automationUuid: 'auto-1');
	}//end testReconcileDelegates()
}//end class
