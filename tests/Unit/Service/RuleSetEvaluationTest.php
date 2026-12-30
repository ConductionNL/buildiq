<?php

/**
 * RuleSetEvaluation unit test.
 *
 * A rule-set evaluation request keeps what it was asked and records when it
 * started, which the time budget measures against.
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

use OCA\Buildiq\Kernel\Values\EvaluationMode;
use OCA\Buildiq\Kernel\Values\RuleEvaluationOptions;
use OCA\Buildiq\Service\RuleSetEvaluation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RuleSetEvaluation::class)]
#[UsesClass(RuleEvaluationOptions::class)]
final class RuleSetEvaluationTest extends TestCase {

	/**
	 * The request keeps its rule set, payload and options, and stamps its start time on construction.
	 *
	 * @return void
	 */
	public function testItKeepsTheRequestAndStampsTheStart(): void {
		$options = new RuleEvaluationOptions(mode: EvaluationMode::DryRun);
		$before = microtime(true);

		$evaluation = new RuleSetEvaluation(ruleSetSlug: 'eligibility', payload: ['age' => 30], options: $options);

		$after = microtime(true);
		$this->assertSame('eligibility', $evaluation->ruleSetSlug);
		$this->assertSame(['age' => 30], $evaluation->payload);
		$this->assertSame($options, $evaluation->options);
		$this->assertGreaterThanOrEqual($before, $evaluation->startedAt);
		$this->assertLessThanOrEqual($after, $evaluation->startedAt);
	}//end testItKeepsTheRequestAndStampsTheStart()
}//end class
