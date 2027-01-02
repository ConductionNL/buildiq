<?php

/**
 * Unit tests for FlowChannelProvisioner.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\ChannelApplyReport;
use OCA\Buildiq\Service\FlowChannelProvisioner;
use OCA\OpenRegister\Contract\ObjectEntityInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\Flow;
use OCA\OpenRegister\Service\Flow\FlowService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Tests the flows channel: skipped without an application, flows created and bound once, existing bindings kept,
 * failures recorded per flow, the 512 bound and a rebind that fails after the flows exist.
 */
#[CoversClass(\OCA\Buildiq\Service\FlowChannelProvisioner::class)]
#[UsesClass(\OCA\Buildiq\Service\ChannelApplyReport::class)]
class FlowChannelProvisionerTest extends TestCase {

	private const APP_UUID = 'app-1';

	/**
	 * @var FlowService&MockObject
	 */
	private FlowService&MockObject $flowService;

	/**
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface&MockObject $objectService;

	/**
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * Fresh collaborators per test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->flowService = $this->createMock(FlowService::class);
		$this->objectService = $this->createMock(ObjectServiceInterface::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * No flows: the channel is declared with zero and nothing is read.
	 *
	 * @return void
	 */
	public function testNoFlowsReadsNothing(): void {
		$this->objectService->expects($this->never())->method('find');
		$report = new ChannelApplyReport();

		$this->provisioner()->apply([], self::APP_UUID, $report);

		$channel = $report->toArray()['channels']['flows'];
		$this->assertSame(0, $channel['declared']);
		$this->assertSame(0, $channel['created']);
	}//end testNoFlowsReadsNothing()

	/**
	 * Without a local application the whole channel is skipped with its reason.
	 *
	 * @return void
	 */
	public function testNoApplicationContextSkipsTheChannel(): void {
		$this->flowService->expects($this->never())->method('save');
		foreach ([null, ''] as $uuid) {
			$report = new ChannelApplyReport();
			$this->provisioner()->apply(['f1' => ['name' => 'A'], 'f2' => ['name' => 'B']], $uuid, $report);

			$channel = $report->toArray()['channels']['flows'];
			$this->assertSame('no-local-application-context', $channel['reason']);
			$this->assertSame(2, $channel['skipped']);
		}
	}//end testNoApplicationContextSkipsTheChannel()

	/**
	 * An application that is absent, or whose lookup throws, skips the channel as not found.
	 *
	 * @return void
	 */
	public function testAnUnloadableApplicationSkipsTheChannel(): void {
		$this->objectService->method('find')->willReturnOnConsecutiveCalls(
			null,
			$this->throwException(new RuntimeException('broker down'))
		);
		$this->logger->expects($this->once())->method('warning')
			->with($this->stringContains('local application "app-1" could not be loaded: broker down'));
		$this->flowService->expects($this->never())->method('save');

		foreach (['absent', 'throws'] as $case) {
			$report = new ChannelApplyReport();
			$this->provisioner()->apply(['f1' => ['name' => 'A']], self::APP_UUID, $report);
			$this->assertSame('application-not-found', $report->toArray()['channels']['flows']['reason'], $case);
		}
	}//end testAnUnloadableApplicationSkipsTheChannel()

	/**
	 * New flows are saved as buildiq's and bound onto the application after the existing bindings.
	 *
	 * @return void
	 */
	public function testNewFlowsAreCreatedAndBound(): void {
		$existing = ['flow' => 'local-0', 'sourceUuid' => 'src-0', 'label' => 'Old'];
		$this->objectService->method('find')->willReturn(
			$this->entity(['name' => 'App', 'flows' => [$existing, 'garbage', ['sourceUuid' => '']]])
		);

		$saved = [];
		$this->flowService->expects($this->exactly(2))->method('save')->willReturnCallback(
			function (array $data) use (&$saved): Flow {
				$saved[] = $data;
				return $this->flow('local-'.count($saved));
			}
		);

		$rebound = null;
		$this->objectService->expects($this->once())->method('saveObject')->willReturnCallback(
			function (...$args) use (&$rebound) {
				$rebound = $args[0];
				return $this->entity([]);
			}
		);

		$report = new ChannelApplyReport();
		$this->provisioner()->apply(
			['src-0' => ['name' => 'Old'], 'src-1' => ['name' => 'Intake', 'uuid' => 'src-1'], 'src-2' => []],
			self::APP_UUID,
			$report
		);

		$this->assertSame(['name' => 'Intake', 'uuid' => 'src-1', 'app' => 'buildiq'], $saved[0]);
		$this->assertSame(['app' => 'buildiq'], $saved[1]);
		$this->assertSame(
			[
				$existing,
				'garbage',
				['sourceUuid' => ''],
				['flow' => 'local-1', 'sourceUuid' => 'src-1', 'label' => 'Intake'],
				['flow' => 'local-2', 'sourceUuid' => 'src-2', 'label' => ''],
			],
			$rebound['flows']
		);
		$this->assertSame('App', $rebound['name']);

		$channel = $report->toArray()['channels']['flows'];
		$this->assertSame(3, $channel['declared']);
		$this->assertSame(2, $channel['created']);
		$this->assertSame(1, $channel['skipped']);
		$this->assertSame(ChannelApplyReport::REASON_EXISTS, $channel['items'][0]['reason']);
		$this->assertSame('flows/src-0', $channel['items'][0]['item']);
	}//end testNewFlowsAreCreatedAndBound()

	/**
	 * A schedule flow published with an empty trigger node gets the flow's cron on that node; a node's own cron,
	 * other node types and non-schedule flows are left as published.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-channel-application/spec.md#scenario-a-schedule-flow-published-with-an-empty-trigger-node-is-created
	 *
	 * @spec openspec/specs/app-channel-application/spec.md#scenario-a-trigger-nodes-own-cron-wins
	 */
	public function testAScheduleFlowCarriesItsCronOntoAnEmptyTriggerNode(): void {
		$this->objectService->method('find')->willReturn($this->entity(payload: ['flows' => []]));
		$saved = [];
		$this->flowService->method('save')->willReturnCallback(
			function (array $data) use (&$saved): Flow {
				$saved[] = $data;
				return $this->flow(uuid: 'local-'.count($saved));
			}
		);
		$this->objectService->method('saveObject')->willReturn($this->entity(payload: []));

		$empty = ['id' => 'start', 'type' => 'openregister.trigger-schedule', 'config' => []];
		$own = ['id' => 'start', 'type' => 'openregister.trigger-schedule', 'config' => ['cron' => '0 3 * * *']];
		$other = ['id' => 'step', 'type' => 'openregister.http-request', 'config' => []];
		$report = new ChannelApplyReport();
		$this->provisioner()->apply(
			[
				'f-empty' => ['trigger' => 'schedule', 'cron' => '*/5 * * * *', 'nodes' => [$empty, $other]],
				'f-own' => ['trigger' => 'schedule', 'cron' => '*/5 * * * *', 'nodes' => [$own]],
				'f-event' => ['trigger' => 'object.created', 'cron' => '*/5 * * * *', 'nodes' => [$empty]],
				'f-nocron' => ['trigger' => 'schedule', 'nodes' => [$empty]],
			],
			self::APP_UUID,
			$report
		);

		$this->assertSame(expected: ['cron' => '*/5 * * * *'], actual: $saved[0]['nodes'][0]['config']);
		$this->assertSame(expected: [], actual: $saved[0]['nodes'][1]['config']);
		$this->assertSame(expected: ['cron' => '0 3 * * *'], actual: $saved[1]['nodes'][0]['config']);
		$this->assertSame(expected: [], actual: $saved[2]['nodes'][0]['config']);
		$this->assertSame(expected: [], actual: $saved[3]['nodes'][0]['config']);
		$this->assertSame(expected: 4, actual: $report->toArray()['channels']['flows']['created']);
	}//end testAScheduleFlowCarriesItsCronOntoAnEmptyTriggerNode()

	/**
	 * A flow whose schedule trigger names no runAs is saved switched off and listed under needsRunAs; a trigger
	 * that names one, and a flow without a schedule trigger, keep their published enabled state and are not listed.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-channel-application/spec.md#scenario-a-schedule-flow-without-a-runas-lands-switched-off
	 *
	 * @spec openspec/specs/app-channel-application/spec.md#scenario-a-schedule-flow-that-names-its-runas-is-imported-as-published
	 */
	public function testAScheduleFlowWithoutRunAsIsImportedSwitchedOff(): void {
		$this->objectService->method('find')->willReturn($this->entity(payload: ['flows' => []]));
		$saved = [];
		$this->flowService->method('save')->willReturnCallback(
			function (array $data) use (&$saved): Flow {
				$saved[] = $data;
				return $this->flow(uuid: 'local-'.count($saved));
			}
		);
		$this->objectService->method('saveObject')->willReturn($this->entity(payload: []));

		$noRunAs = ['id' => 'start', 'type' => 'openregister.trigger-schedule', 'config' => ['cron' => '0 3 * * *']];
		$runAs = ['id' => 'start', 'type' => 'openregister.trigger-schedule', 'config' => ['cron' => '0 3 * * *', 'runAs' => 'admin']];
		$other = ['id' => 'step', 'type' => 'openregister.http-request', 'config' => []];
		$report = new ChannelApplyReport();
		$this->provisioner()->apply(
			[
				'f-norunas' => ['trigger' => 'schedule', 'enabled' => true, 'nodes' => [$noRunAs, $other]],
				'f-runas' => ['trigger' => 'schedule', 'enabled' => true, 'nodes' => [$runAs]],
				'f-mixed' => ['trigger' => 'schedule', 'enabled' => true, 'nodes' => [$runAs, $noRunAs]],
				'f-event' => ['trigger' => 'object.created', 'enabled' => true, 'nodes' => [$other]],
			],
			self::APP_UUID,
			$report
		);

		$this->assertFalse(condition: $saved[0]['enabled']);
		$this->assertTrue(condition: $saved[1]['enabled']);
		$this->assertFalse(condition: $saved[2]['enabled']);
		$this->assertTrue(condition: $saved[3]['enabled']);
		$out = $report->toArray();
		$this->assertSame(expected: 4, actual: $out['channels']['flows']['created']);
		$this->assertSame(expected: ['flows/f-mixed', 'flows/f-norunas'], actual: $out['needsRunAs']);
	}//end testAScheduleFlowWithoutRunAsIsImportedSwitchedOff()

	/**
	 * A flow that fails to save is not listed under needsRunAs: it was never imported.
	 *
	 * @return void
	 */
	public function testAFailedScheduleFlowIsNotListedAsNeedingRunAs(): void {
		$this->objectService->method('find')->willReturn($this->entity(payload: ['flows' => []]));
		$this->flowService->method('save')->willThrowException(new RuntimeException('refused'));

		$node = ['id' => 'start', 'type' => 'openregister.trigger-schedule', 'config' => ['cron' => '0 3 * * *']];
		$report = new ChannelApplyReport();
		$this->provisioner()->apply(['f-norunas' => ['trigger' => 'schedule', 'nodes' => [$node]]], self::APP_UUID, $report);

		$out = $report->toArray();
		$this->assertSame(expected: 1, actual: $out['channels']['flows']['failed']);
		$this->assertSame(expected: [], actual: $out['needsRunAs']);
	}//end testAFailedScheduleFlowIsNotListedAsNeedingRunAs()

	/**
	 * Only already-bound flows: nothing is created and the application is not rewritten.
	 *
	 * @return void
	 */
	public function testAllExistingFlowsLeaveTheApplicationAlone(): void {
		$this->objectService->method('find')->willReturn(
			$this->entity(['flows' => [['flow' => 'x', 'sourceUuid' => 'src-0']]])
		);
		$this->flowService->expects($this->never())->method('save');
		$this->objectService->expects($this->never())->method('saveObject');

		$report = new ChannelApplyReport();
		$this->provisioner()->apply(['src-0' => ['name' => 'Old']], self::APP_UUID, $report);

		$this->assertSame(1, $report->toArray()['channels']['flows']['skipped']);
	}//end testAllExistingFlowsLeaveTheApplicationAlone()

	/**
	 * A flow that cannot be saved is recorded as failed with its reason; the rest are still bound.
	 *
	 * @return void
	 */
	public function testAFailedFlowIsRecordedAndTheOthersBound(): void {
		$this->objectService->method('find')->willReturn($this->entity([]));
		$this->flowService->method('save')->willReturnOnConsecutiveCalls(
			$this->throwException(new RuntimeException('invalid nodes')),
			$this->flow('local-b')
		);
		$this->logger->expects($this->once())->method('warning')
			->with('Buildiq channel apply: flow "src-a" could not be created: invalid nodes');

		$rebound = null;
		$this->objectService->expects($this->once())->method('saveObject')->willReturnCallback(
			function (...$args) use (&$rebound) {
				$rebound = $args[0];
				return $this->entity([]);
			}
		);

		$report = new ChannelApplyReport();
		$this->provisioner()->apply(['src-a' => ['name' => 'A'], 'src-b' => ['name' => 'B']], self::APP_UUID, $report);

		$this->assertSame([['flow' => 'local-b', 'sourceUuid' => 'src-b', 'label' => 'B']], $rebound['flows']);
		$channel = $report->toArray()['channels']['flows'];
		$this->assertSame(1, $channel['failed']);
		$this->assertSame(1, $channel['created']);
		$this->assertSame('invalid nodes', $channel['items'][0]['reason']);
	}//end testAFailedFlowIsRecordedAndTheOthersBound()

	/**
	 * Every flow failing means no rebind at all.
	 *
	 * @return void
	 */
	public function testNoCreatedFlowMeansNoRebind(): void {
		$this->objectService->method('find')->willReturn($this->entity([]));
		$this->flowService->method('save')->willThrowException(new RuntimeException('nope'));
		$this->objectService->expects($this->never())->method('saveObject');

		$report = new ChannelApplyReport();
		$this->provisioner()->apply(['src-a' => []], self::APP_UUID, $report);

		$this->assertSame(1, $report->toArray()['channels']['flows']['failed']);
	}//end testNoCreatedFlowMeansNoRebind()

	/**
	 * Flows past the 512 bound are recorded as truncated, with one warning each, and not created.
	 *
	 * @return void
	 */
	public function testFlowsPastTheBoundAreTruncated(): void {
		$this->objectService->method('find')->willReturn($this->entity([]));
		$this->flowService->expects($this->exactly(512))->method('save')->willReturnCallback(
			fn (array $data): Flow => $this->flow('local')
		);
		$this->logger->expects($this->exactly(2))->method('warning')
			->with($this->stringContains('declared 514 items but the bound is 512'));
		$this->objectService->expects($this->once())->method('saveObject');

		$flows = [];
		for ($i = 0; $i < 514; $i++) {
			$flows['src-'.$i] = ['name' => 'F'.$i];
		}

		$report = new ChannelApplyReport();
		$this->provisioner()->apply($flows, self::APP_UUID, $report);

		$channel = $report->toArray()['channels']['flows'];
		$this->assertSame(512, $channel['created']);
		$this->assertSame(2, $channel['skipped']);
		$this->assertSame(2, $channel['truncated']);
		$this->assertSame('flows/src-513', $channel['items'][513]['item']);
	}//end testFlowsPastTheBoundAreTruncated()

	/**
	 * A rebind that fails keeps the flows reported as created and logs an error naming the count.
	 *
	 * @return void
	 */
	public function testAFailedRebindKeepsTheCreatedOutcome(): void {
		$this->objectService->method('find')->willReturn($this->entity([]));
		$this->flowService->method('save')->willReturn($this->flow('local-a'));
		$this->objectService->method('saveObject')->willThrowException(new RuntimeException('locked'));
		$this->logger->expects($this->once())->method('error')->with(
			'Buildiq channel apply: created 1 flow(s) but could not rebind them onto application "app-1": locked'
		);

		$report = new ChannelApplyReport();
		$this->provisioner()->apply(['src-a' => ['name' => 'A']], self::APP_UUID, $report);

		$this->assertSame(1, $report->toArray()['channels']['flows']['created']);
	}//end testAFailedRebindKeepsTheCreatedOutcome()

	/**
	 * The provisioner under test.
	 *
	 * @return FlowChannelProvisioner The provisioner.
	 */
	private function provisioner(): FlowChannelProvisioner {
		return new FlowChannelProvisioner($this->flowService, $this->objectService, $this->logger);
	}//end provisioner()

	/**
	 * A flow as FlowService::save() hands it back.
	 *
	 * @param string $uuid The minted uuid.
	 *
	 * @return Flow The flow.
	 */
	private function flow(string $uuid): Flow {
		$flow = new Flow();
		$flow->setUuid($uuid);
		return $flow;
	}//end flow()

	/**
	 * An object entity wrapping a payload.
	 *
	 * @param array<string, mixed> $payload The payload.
	 *
	 * @return ObjectEntityInterface&MockObject The entity.
	 */
	private function entity(array $payload): ObjectEntityInterface&MockObject {
		$entity = $this->createMock(ObjectEntityInterface::class);
		$entity->method('getObject')->willReturn($payload);
		return $entity;
	}//end entity()
}//end class
