<?php

/**
 * Tests for EvaluationTimeBudget: a rule evaluation over its time budget runs no more actions.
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
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Kernel\Contracts\RuleEngineServiceInterface;
use OCA\Buildiq\Service\EvaluationTimeBudget;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Pins that the dispatcher stops running actions once the budget is used, and that
 * the outcome flags an evaluation over the budget without touching the answer.
 *
 * @spec openspec/changes/archive/2026-06-14-business-rules-engine/tasks.md#5.1
 */
#[CoversClass(EvaluationTimeBudget::class)]
class EvaluationTimeBudgetTest extends TestCase
{
    /**
     * A start time that is the given number of milliseconds in the past.
     *
     * @param int $ms Milliseconds ago
     *
     * @return float
     */
    private function startedAgo(int $ms): float
    {
        return (microtime(true) - ($ms / 1000.0));
    }

    /**
     * Within the budget the action is handed to the dispatcher and its result returned.
     *
     * @return void
     */
    public function testActionRunsWhileWithinTheBudget(): void
    {
        $dispatch = EvaluationTimeBudget::dispatcher(
            dispatcher: static fn (string $type, array $params, array $payload): mixed => [$type, $params, $payload],
            startedAt: microtime(true)
        );

        $this->assertSame(
            expected: ['notify', ['to' => 'a'], ['id' => 1]],
            actual: $dispatch('notify', ['to' => 'a'], ['id' => 1])
        );
    }

    /**
     * Over the budget the action is not run and a 408 names it.
     *
     * @return void
     */
    public function testActionIsNotRunOnceTheBudgetIsUsed(): void
    {
        $ran = false;
        $dispatch = EvaluationTimeBudget::dispatcher(
            dispatcher: static function () use (&$ran): mixed {
                $ran = true;
                return null;
            },
            startedAt: $this->startedAgo(ms: (RuleEngineServiceInterface::TIMEOUT_MS + 1000))
        );

        try {
            $dispatch('notify', [], []);
            $this->fail(message: 'The dispatch should have thrown');
        } catch (RuntimeException $e) {
            $this->assertSame(expected: 408, actual: $e->getCode());
            $this->assertStringContainsString(
                needle: RuleEngineServiceInterface::TIMED_OUT.': the notify action was not run.',
                haystack: $e->getMessage()
            );
        }

        $this->assertFalse(condition: $ran);
    }

    /**
     * Within the budget the answer is carried over with its duration and no extra error.
     *
     * @return void
     */
    public function testOutcomeWithinTheBudgetAddsNoError(): void
    {
        $answer = ['result' => ['x' => 1], 'triggeredRules' => ['r1'], 'errors' => ['earlier']];

        $out = EvaluationTimeBudget::outcome(answer: $answer, startedAt: microtime(true));

        $this->assertSame(expected: ['x' => 1], actual: $out['result']);
        $this->assertSame(expected: ['r1'], actual: $out['triggeredRules']);
        $this->assertSame(expected: ['earlier'], actual: $out['errors']);
        $this->assertLessThan(expected: RuleEngineServiceInterface::TIMEOUT_MS, actual: $out['executionTime']);
    }

    /**
     * Over the budget the outcome keeps its earlier errors and adds the time-out one.
     *
     * @return void
     */
    public function testOutcomeOverTheBudgetFlagsTheTimeout(): void
    {
        $answer = ['result' => [], 'triggeredRules' => [], 'errors' => ['earlier']];

        $out = EvaluationTimeBudget::outcome(
            answer: $answer,
            startedAt: $this->startedAgo(ms: (RuleEngineServiceInterface::TIMEOUT_MS + 1000))
        );

        $this->assertCount(expectedCount: 2, haystack: $out['errors']);
        $this->assertSame(expected: 'earlier', actual: $out['errors'][0]);
        $this->assertStringStartsWith(prefix: RuleEngineServiceInterface::TIMED_OUT.' after ', string: $out['errors'][1]);
        $this->assertGreaterThan(expected: RuleEngineServiceInterface::TIMEOUT_MS, actual: $out['executionTime']);
    }
}
