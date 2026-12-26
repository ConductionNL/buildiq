<?php

/**
 * FormLiveValuesRecomputer coverage test.
 *
 * Calculated fields are written from their rule set's output; a blocking check
 * that passes saves, one that fails refuses with its explanation (or a default
 * one), and a rule set that throws or reports errors refuses the save.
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

use OCA\Buildiq\Kernel\Values\RuleEvaluationOptions;
use OCA\Buildiq\Service\FormLiveValuesRecomputer;
use OCA\Buildiq\Service\RuleEngineService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Covers FormLiveValuesRecomputer::recompute().
 */
#[CoversClass(FormLiveValuesRecomputer::class)]
#[UsesClass(RuleEvaluationOptions::class)]
final class FormLiveValuesRecomputerCoverageTest extends TestCase {

	/**
	 * Rule engine double.
	 *
	 * @var RuleEngineService&MockObject
	 */
	private RuleEngineService $engine;

	/**
	 * Logger double.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface $logger;

	/**
	 * Payloads each rule set was evaluated with.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $payloads = [];

	/**
	 * Build the doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->engine = $this->createMock(RuleEngineService::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->payloads = [];
	}//end setUp()

	/**
	 * Answer each rule set from a map of outcomes (an exception is thrown).
	 *
	 * @param array<string, mixed> $outcomes Per rule set: an outcome array or a Throwable.
	 *
	 * @return FormLiveValuesRecomputer
	 */
	private function recomputer(array $outcomes): FormLiveValuesRecomputer {
		$this->engine->method('evaluate')->willReturnCallback(
			function (string $ruleSetSlug, array $payload, ?RuleEvaluationOptions $options = null) use ($outcomes): array {
				// A save evaluates with the defaults: no version, a real run, PII masked.
				$given = ($options ?? new RuleEvaluationOptions());
				$this->assertNull($given->version);
				$this->assertFalse($given->dryRun);
				$this->assertTrue($given->maskPii);
				$this->assertFalse($given->preview);
				$this->payloads[$ruleSetSlug] = $payload;
				$outcome = $outcomes[$ruleSetSlug];
				if ($outcome instanceof \Throwable) {
					throw $outcome;
				}

				return $outcome;
			}
		);
		return new FormLiveValuesRecomputer(engine: $this->engine, logger: $this->logger);
	}//end recomputer()

	/**
	 * One binding with a calculation and an eligibility check.
	 *
	 * @param array<string, mixed>|null $check The eligibility check.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function bindings(?array $check): array {
		return [[
			'calculate' => [[
				'field' => 'total',
				'inputs' => ['price', 'qty'],
				'ruleSet' => 'calc-total',
				'output' => 'sum',
			]],
			'eligibility' => $check,
		]];
	}//end bindings()

	/**
	 * A passing check saves with the calculated value; the check reads it too.
	 *
	 * @return void
	 */
	public function testAPassingCheckSavesTheCalculatedValue(): void {
		$service = $this->recomputer([
			'calc-total' => ['errors' => [], 'result' => ['sum' => 30]],
			'check' => ['errors' => [], 'result' => ['ok' => true]],
		]);

		$out = $service->recompute(
			object: ['price' => 10, 'qty' => 3, 'name' => 'x'],
			bindings: self::bindings(['ruleSet' => 'check', 'passWhen' => ['output' => 'ok', 'equals' => '1']])
		);

		$this->assertSame(['changes' => ['total' => 30], 'refusal' => null], $out);
		$this->assertSame(['price' => 10, 'qty' => 3], $this->payloads['calc-total']);
		$this->assertSame(['price' => 10, 'qty' => 3, 'name' => 'x', 'total' => 30], $this->payloads['check']);
	}//end testAPassingCheckSavesTheCalculatedValue()

	/**
	 * A failing check refuses with the rule set's explanation.
	 *
	 * @return void
	 */
	public function testAFailingCheckRefusesWithItsExplanation(): void {
		$service = $this->recomputer([
			'calc-total' => ['errors' => [], 'result' => ['sum' => 30]],
			'check' => ['errors' => [], 'result' => ['ok' => 'no', 'why' => 'Too young.']],
		]);

		$out = $service->recompute(
			object: ['price' => 10, 'qty' => 3],
			bindings: self::bindings(['ruleSet' => 'check', 'passWhen' => ['output' => 'ok', 'equals' => 'yes'], 'explainWith' => 'why'])
		);

		$this->assertSame(['code' => 'buildiq.form_live.not_eligible', 'message' => 'Too young.'], $out['refusal']);
	}//end testAFailingCheckRefusesWithItsExplanation()

	/**
	 * A failing check without an explanation refuses with the default message.
	 *
	 * @return void
	 */
	public function testAFailingCheckWithoutExplanationUsesTheDefault(): void {
		$service = $this->recomputer([
			'calc-total' => ['errors' => [], 'result' => ['sum' => 30]],
			'check' => ['errors' => [], 'result' => ['ok' => 'no', 'why' => '']],
		]);

		$out = $service->recompute(
			object: [],
			bindings: self::bindings(['ruleSet' => 'check', 'passWhen' => ['output' => 'ok', 'equals' => 'yes'], 'explainWith' => 'why'])
		);

		$this->assertSame(
			['code' => 'buildiq.form_live.not_eligible', 'message' => 'The conditions of this form are not met.'],
			$out['refusal']
		);
	}//end testAFailingCheckWithoutExplanationUsesTheDefault()

	/**
	 * A check rule set that throws refuses the save and logs why.
	 *
	 * @return void
	 */
	public function testACheckThatThrowsRefusesTheSave(): void {
		$service = $this->recomputer([
			'calc-total' => ['errors' => [], 'result' => ['sum' => 30]],
			'check' => new RuntimeException('no such rule set'),
		]);
		$this->logger->expects($this->once())->method('warning')->with(
			'Buildiq: a live form rule set could not be evaluated on save.',
			['ruleSet' => 'check', 'exception' => 'no such rule set']
		);

		$out = $service->recompute(object: [], bindings: self::bindings(['ruleSet' => 'check', 'passWhen' => []]));

		$this->assertSame([], $out['changes']);
		$this->assertSame('buildiq.form_live.check_failed', $out['refusal']['code']);
	}//end testACheckThatThrowsRefusesTheSave()

	/**
	 * A calculation reporting errors refuses the save naming the field.
	 *
	 * @return void
	 */
	public function testACalculationReportingErrorsRefusesTheSave(): void {
		$service = $this->recomputer([
			'calc-total' => ['errors' => ['division by zero'], 'result' => []],
		]);
		$this->logger->expects($this->once())->method('warning')->with(
			'Buildiq: a live form rule set reported errors on save.',
			['ruleSet' => 'calc-total', 'errors' => ['division by zero']]
		);

		$out = $service->recompute(object: [], bindings: self::bindings(null));

		$this->assertSame(
			[
				'code' => 'buildiq.form_live.calculation_failed',
				'message' => 'The value of total could not be worked out, so the record was not saved.',
			],
			$out['refusal']
		);
	}//end testACalculationReportingErrorsRefusesTheSave()

	/**
	 * A binding without a check only calculates.
	 *
	 * @return void
	 */
	public function testABindingWithoutACheckOnlyCalculates(): void {
		$service = $this->recomputer(['calc-total' => ['errors' => [], 'result' => []]]);

		$this->assertSame(
			['changes' => ['total' => null], 'refusal' => null],
			$service->recompute(object: ['price' => 1], bindings: self::bindings(null))
		);
	}//end testABindingWithoutACheckOnlyCalculates()
}//end class
