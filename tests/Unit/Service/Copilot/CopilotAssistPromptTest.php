<?php

/**
 * Unit tests for CopilotAssistPrompt: the prompt the copilot builds for one field.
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
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\Copilot;

// phpcs:disable CustomSniffs.Functions.NamedParameters.RequireNamedParameters -- PHPUnit positional assertions.

use OCA\Buildiq\Service\Copilot\CopilotAssistPrompt;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests for CopilotAssistPrompt.
 *
 * @spec openspec/specs/ai-builder-assist/spec.md
 */
#[CoversClass(\OCA\Buildiq\Service\Copilot\CopilotAssistPrompt::class)]
final class CopilotAssistPromptTest extends TestCase {

	/**
	 * A suggest ask carries the target grammar, the known names, the current value and the maker's request, in that order.
	 *
	 * @return void
	 */
	public function testASuggestAskListsGrammarNamesCurrentValueAndRequest(): void {
		$prompt = (new CopilotAssistPrompt())->build(
			ask: ['target' => 'decision-rule', 'current' => '{"conditions": {}}', 'mode' => 'suggest', 'request' => 'adults only'],
			names: ['columns' => ['age', 'country'], 'paths' => [], 'targetSchema' => ['person']]
		);

		$lines = explode("\n", $prompt);
		$this->assertSame('You help a maker in a no-code app builder fill in one field.', $lines[0]);
		$this->assertStringStartsWith('The field is one decision table row', $lines[1]);
		$this->assertSame('Decision table input columns: age, country', $lines[2]);
		$this->assertSame('Target schema: person', $lines[3]);
		$this->assertSame(['Current value:', '{"conditions": {}}', 'The maker asks:', 'adults only'], array_slice($lines, 4, 4));
		$this->assertStringContainsString('{"value": <the value>', $lines[8]);
		$this->assertStringNotContainsString('Payload paths', $prompt, 'an empty name list is left out');

	}//end testASuggestAskListsGrammarNamesCurrentValueAndRequest()

	/**
	 * An explain ask asks for an explanation only, and a blank current value is left out.
	 *
	 * @return void
	 */
	public function testAnExplainAskAsksForAnExplanationOnly(): void {
		$prompt = (new CopilotAssistPrompt())->build(
			ask: ['target' => 'feel-condition', 'current' => '   ', 'mode' => 'explain', 'request' => 'ignored'],
			names: []
		);

		$this->assertStringContainsString('The field is a FEEL condition', $prompt);
		$this->assertStringContainsString('Do not propose a new value.', $prompt);
		$this->assertStringEndsWith('Answer with only a JSON object: {"explanation": "..."}', $prompt);
		$this->assertStringNotContainsString('Current value:', $prompt);
		$this->assertStringNotContainsString('ignored', $prompt);

	}//end testAnExplainAskAsksForAnExplanationOnly()

	/**
	 * Each target gets its own grammar; an unknown target is a webhook payload template.
	 *
	 * @return void
	 */
	public function testEachTargetGetsItsGrammar(): void {
		$builder = new CopilotAssistPrompt();
		$grammar = static fn (string $target): string => explode(
			"\n",
			$builder->build(ask: ['target' => $target, 'current' => '', 'mode' => 'explain', 'request' => ''], names: [])
		)[1];

		$this->assertStringStartsWith('The field is a field mapping', $grammar('field-mapping'));
		$this->assertStringStartsWith('The field is a webhook payload template', $grammar('webhook-template'));
		$this->assertStringStartsWith('The field is a webhook payload template', $grammar('anything'));

	}//end testEachTargetGetsItsGrammar()

	/**
	 * A repair prompt keeps the original and adds the refused answer, the reason and the instruction.
	 *
	 * @return void
	 */
	public function testARepairPromptNamesTheRefusedAnswerAndWhy(): void {
		$this->assertSame(
			"Original.\n\nYour previous answer was refused.\nPrevious answer:\nx = 1\nWhy: single = is not allowed\nAnswer again with only the JSON object.",
			(new CopilotAssistPrompt())->repair(prompt: 'Original.', refusal: ['previous' => 'x = 1', 'error' => 'single = is not allowed'])
		);

	}//end testARepairPromptNamesTheRefusedAnswerAndWhy()
}//end class
