<?php

/**
 * CopilotAssistPrompt unit test.
 *
 * The copilot prompt for one field names the field's grammar, the names the
 * maker can use, the current value when there is one and the answer shape for
 * propose or explain; a repair prompt adds the refused answer and why.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service\Copilot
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

namespace OCA\Buildiq\Tests\Unit\Service\Copilot;

use OCA\Buildiq\Service\Copilot\CopilotAssistPrompt;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CopilotAssistPrompt::class)]
final class CopilotAssistPromptTest extends TestCase {

	/**
	 * A propose ask.
	 *
	 * @param array<string,string> $overrides Fields to change.
	 *
	 * @return array<string,string>
	 */
	private function ask(array $overrides = []): array {
		return array_merge(
			['target' => 'feel-condition', 'current' => '', 'mode' => 'propose', 'request' => 'adults only'],
			$overrides
		);
	}//end ask()

	/**
	 * A propose prompt names the grammar, the known names, the maker's request and the JSON shape to answer.
	 *
	 * @return void
	 */
	public function testAProposePromptCarriesTheRequest(): void {
		$prompt = (new CopilotAssistPrompt())->build(
			ask: $this->ask(),
			names: ['paths' => ['applicant.age', 'applicant.country'], 'columns' => []]
		);
		$lines = explode("\n", $prompt);

		$this->assertSame('You help a maker in a no-code app builder fill in one field.', $lines[0]);
		$this->assertStringStartsWith('The field is a FEEL condition', $lines[1]);
		$this->assertSame('Payload paths: applicant.age, applicant.country', $lines[2]);
		$this->assertSame('The maker asks:', $lines[3]);
		$this->assertSame('adults only', $lines[4]);
		$this->assertStringContainsString('{"value": <the value>', $lines[5]);
		$this->assertCount(6, $lines);
		$this->assertStringNotContainsString('Decision table input columns', $prompt);
		$this->assertStringNotContainsString('Current value:', $prompt);
	}//end testAProposePromptCarriesTheRequest()

	/**
	 * An explain prompt shows the current value and asks for an explanation only.
	 *
	 * @return void
	 */
	public function testAnExplainPromptShowsTheCurrentValue(): void {
		$prompt = (new CopilotAssistPrompt())->build(
			ask: $this->ask(overrides: ['mode' => 'explain', 'current' => 'age >= 18', 'request' => 'ignored']),
			names: []
		);

		$this->assertStringContainsString("Current value:\nage >= 18", $prompt);
		$this->assertStringContainsString('Do not propose a new value.', $prompt);
		$this->assertStringEndsWith('{"explanation": "..."}', $prompt);
		$this->assertStringNotContainsString('ignored', $prompt);
	}//end testAnExplainPromptShowsTheCurrentValue()

	/**
	 * A blank current value is left out.
	 *
	 * @return void
	 */
	public function testABlankCurrentValueIsLeftOut(): void {
		$prompt = (new CopilotAssistPrompt())->build(ask: $this->ask(overrides: ['current' => "  \n"]), names: []);

		$this->assertStringNotContainsString('Current value:', $prompt);
	}//end testABlankCurrentValueIsLeftOut()

	/**
	 * Each target has its own grammar line, and an unknown target is read as a webhook payload template.
	 *
	 * @return void
	 */
	public function testEachTargetHasItsGrammar(): void {
		$builder = new CopilotAssistPrompt();
		$second = static fn (string $target): string => explode("\n", $builder->build(ask: ['target' => $target, 'current' => '', 'mode' => 'explain', 'request' => ''], names: []))[1];

		$this->assertStringStartsWith('The field is one decision table row', $second('decision-rule'));
		$this->assertStringStartsWith('The field is a field mapping', $second('field-mapping'));
		$this->assertSame('The field is a webhook payload template, given as a JSON object or array.', $second('webhook-payload'));
	}//end testEachTargetHasItsGrammar()

	/**
	 * Known names are listed in a fixed order under their labels.
	 *
	 * @return void
	 */
	public function testNamesAreListedInAFixedOrder(): void {
		$prompt = (new CopilotAssistPrompt())->build(
			ask: $this->ask(),
			names: ['properties' => ['title'], 'columns' => ['age'], 'targetSchema' => ['case'], 'triggerSchema' => ['lead']]
		);
		$lines = explode("\n", $prompt);

		$this->assertSame(
			[
				'Decision table input columns: age',
				'Trigger schema: lead',
				'Target schema: case',
				'Properties of the target schema: title',
			],
			array_slice($lines, 2, 4)
		);
	}//end testNamesAreListedInAFixedOrder()

	/**
	 * A repair prompt adds the refused answer and why to the original prompt.
	 *
	 * @return void
	 */
	public function testRepairAddsTheRefusalToThePrompt(): void {
		$prompt = (new CopilotAssistPrompt())->repair(prompt: 'P', refusal: ['previous' => '{"value": 1}', 'error' => 'not a string']);

		$this->assertSame(
			"P\n\nYour previous answer was refused.\nPrevious answer:\n{\"value\": 1}\nWhy: not a string\nAnswer again with only the JSON object.",
			$prompt
		);
	}//end testRepairAddsTheRefusalToThePrompt()
}//end class
