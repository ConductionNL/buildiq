<?php

/**
 * Coverage tests for RuleSetRunSteps failure, skip and reason branches.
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

use OCA\Buildiq\Service\RuleSetRunSteps;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Covers stepsOf (failed / skipped / continueOnError / inactive rules) and falseConditionReason.
 */
#[CoversClass(RuleSetRunSteps::class)]
class RuleSetRunStepsCoverageTest extends TestCase {

	public function testFailedActionStopsTheRestOfTheRule(): void {
		$rules = [
			'not-a-rule',
			['name' => 'Off', 'active' => false, 'actions' => [['type' => 'never']]],
			['name' => 'R1', 'actions' => [['type' => 'email'], ['type' => 'webhook'], ['type' => 'log']]],
		];
		$errors = ['Action "webhook" failed in rule "R1": HTTP 500'];

		$steps = (new RuleSetRunSteps())->stepsOf(rules: $rules, errors: $errors);

		$this->assertSame(
			[
				['action' => 'email', 'outcome' => 'succeeded', 'message' => ''],
				['action' => 'webhook', 'outcome' => 'failed', 'message' => 'HTTP 500'],
				['action' => 'log', 'outcome' => 'skipped', 'message' => 'Not run: an earlier action failed.'],
			],
			$steps
		);
		$this->assertSame('HTTP 500', (new RuleSetRunSteps())->firstFailure($steps));
	}//end testFailedActionStopsTheRestOfTheRule()

	public function testContinueOnErrorKeepsRunningLaterActions(): void {
		$rules  = [['name' => 'R2', 'continueOnError' => true, 'actions' => [['type' => 'a'], ['type' => 'b']]]];
		$errors = ['unrelated', 'Action "a" failed in rule "R2": boom'];

		$steps = (new RuleSetRunSteps())->stepsOf(rules: $rules, errors: $errors);

		$this->assertSame('failed', $steps[0]['outcome']);
		$this->assertSame('boom', $steps[0]['message']);
		$this->assertSame(['action' => 'b', 'outcome' => 'succeeded', 'message' => ''], $steps[1]);
	}//end testContinueOnErrorKeepsRunningLaterActions()

	public function testFalseConditionReasonListsActiveConditions(): void {
		$rules = [
			['condition' => 'amount > 10'],
			['condition' => 'ignored', 'active' => false],
			['condition' => ''],
			'junk',
			['condition' => 'status == "open"'],
		];

		$this->assertSame(
			'The condition was false: amount > 10; status == "open".',
			(new RuleSetRunSteps())->falseConditionReason($rules)
		);
	}//end testFalseConditionReasonListsActiveConditions()

	public function testFalseConditionReasonWithoutActiveRules(): void {
		$this->assertSame(
			'No rule of the automation is active.',
			(new RuleSetRunSteps())->falseConditionReason([['condition' => 'x', 'active' => false]])
		);
	}//end testFalseConditionReasonWithoutActiveRules()
}//end class
