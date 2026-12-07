<?php

/**
 * Tests for ManualRunReconciler: the flow run's own outcome and unreadable automations.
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

use OCA\Buildiq\Kernel\Contracts\AutomationRunRecorderInterface;
use OCA\Buildiq\Service\Automation\AutomationRecords;
use OCA\Buildiq\Service\Automation\FlowRunOutcome;
use OCA\Buildiq\Service\Automation\ManualRunReconciler;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\FlowRun;
use OCA\OpenRegister\Db\FlowRunMapper;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Pins that a flow run's own outcome wins over its status, and that an
 * automation that cannot be read contributes no actions.
 */
#[CoversClass(ManualRunReconciler::class)]
#[UsesClass(FlowRunOutcome::class)]
#[UsesClass(AutomationRecords::class)]
#[UsesClass(ObjectRecord::class)]
final class ManualRunReconcilerEdgesCoverageTest extends TestCase
{
    private AutomationRunRecorderInterface&MockObject $runs;
    private ObjectServiceInterface&MockObject $objects;
    private FlowRunMapper&MockObject $flowRuns;

    /**
     * Wire doubles; one run waits on fr-1.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->runs     = $this->createMock(AutomationRunRecorderInterface::class);
        $this->objects  = $this->createMock(ObjectServiceInterface::class);
        $this->flowRuns = $this->createMock(FlowRunMapper::class);
        $this->runs->method('waitingOnFlowRuns')->willReturn([['id' => 'run-1', 'flowRun' => 'fr-1']]);
    }

    /**
     * The reconciler under test.
     *
     * @return ManualRunReconciler
     */
    private function reconciler(): ManualRunReconciler
    {
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->willReturn($this->flowRuns);
        return new ManualRunReconciler(container: $container, runs: $this->runs, objectService: $this->objects, logger: $this->createMock(LoggerInterface::class));
    }

    /**
     * The result handed to completeFromFlowRun for the single waiting run.
     *
     * @return array<string, mixed>
     */
    private function completedResult(): array
    {
        $result = null;
        $this->runs->expects($this->once())->method('completeFromFlowRun')->willReturnCallback(
            static function (string $runUuid, array $r) use (&$result): bool {
                self::assertSame('run-1', $runUuid);
                $result = $r;
                return true;
            }
        );

        self::assertSame(1, $this->reconciler()->reconcile(automationUuid: 'aut-1'));
        return $result;
    }

    /**
     * A flow run that reports its own outcome is judged by it, not by its status.
     *
     * @return void
     */
    public function testTheFlowRunsOwnOutcomeWins(): void
    {
        $run = new class() extends FlowRun {
            /**
             * The engine's verdict.
             *
             * @return string
             */
            public function getOutcome(): string
            {
                return 'failed';
            }
        };
        $run->setStatus('completed');
        $run->setError('boom');
        $run->setLog([]);
        $this->flowRuns->method('findByUuid')->willReturn($run);
        $this->objects->method('find')->willReturn(null);

        $result = $this->completedResult();

        self::assertSame('failed', $result['outcome']);
        self::assertSame('boom', $result['reason']);
    }

    /**
     * Automations that cannot be read, are missing or carry no action list.
     *
     * @return array<string, array{0: string}>
     */
    public static function unreadableAutomations(): array
    {
        return [
            'find throws'        => ['throws'],
            'not found'          => ['null'],
            'actions not a list' => ['scalar'],
        ];
    }

    /**
     * An unreadable automation contributes no actions, so the result has no steps.
     *
     * @param string $case Which unreadable automation.
     *
     * @return void
     */
    #[DataProvider('unreadableAutomations')]
    public function testUnreadableAutomationHasNoSteps(string $case): void
    {
        $run = new FlowRun();
        $run->setStatus('completed');
        $run->setLog([['transition' => 'step-1', 'status' => 'completed', 'durationMs' => 5]]);
        $this->flowRuns->method('findByUuid')->willReturn($run);

        $stub = $this->objects->expects($this->once())->method('find');
        if ($case === 'throws') {
            $stub->willThrowException(new RuntimeException('db'));
        } elseif ($case === 'null') {
            $stub->willReturn(null);
        } else {
            $entity = $this->createMock(ObjectEntity::class);
            $entity->method('jsonSerialize')->willReturn(['actions' => 'object-op']);
            $stub->willReturn($entity);
        }

        $result = $this->completedResult();

        self::assertSame('succeeded', $result['outcome']);
        self::assertSame([], $result['steps']);
    }
}
