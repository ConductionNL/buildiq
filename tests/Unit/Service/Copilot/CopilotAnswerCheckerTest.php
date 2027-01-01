<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\Copilot;

use OCA\Buildiq\Service\Copilot\CopilotAnswerChecker;
use OCA\Buildiq\Service\FeelCellCondition;
use OCA\Buildiq\Service\FeelParser;
use PHPUnit\Framework\TestCase;

/**
 * A copilot answer is a JSON object with an explanation, and a written value fits its grammar.
 *
 * @spec openspec/specs/ai-builder-assist/spec.md
 */
class CopilotAnswerCheckerTest extends TestCase {

	/**
	 * Explain answers, missing explanations and non-JSON answers.
	 *
	 * @return void
	 */
	public function testExplanationIsRequired(): void {
		$checker = new CopilotAnswerChecker(feelParser: new FeelParser(), cellCondition: new FeelCellCondition());

		self::assertSame([['mode' => 'explain', 'explanation' => 'Because.'], ''], $checker->checkAnswer(ask: ['target' => 'feel-condition', 'mode' => 'explain', 'names' => []], raw: '{"explanation":" Because. "}'));
		self::assertSame([null, 'The answer has no explanation.'], $checker->checkAnswer(ask: ['target' => 'feel-condition', 'mode' => 'write', 'names' => []], raw: '{"value":"x"}'));
		self::assertNull($checker->checkAnswer(ask: ['target' => 'feel-condition', 'mode' => 'write', 'names' => []], raw: 'not json')[0]);
		self::assertSame([null, 'The answer has no value.'], $checker->checkAnswer(ask: ['target' => 'feel-condition', 'mode' => 'write', 'names' => []], raw: '{"explanation":"e"}'));
	}//end testExplanationIsRequired()

	/**
	 * A payload template is written back as pretty JSON.
	 *
	 * @return void
	 */
	public function testPayloadTemplateIsPrettyJson(): void {
		$checker = new CopilotAnswerChecker(feelParser: new FeelParser(), cellCondition: new FeelCellCondition());

		[$answer, $error] = $checker->checkAnswer(ask: ['target' => 'payload-template', 'mode' => 'write', 'names' => []], raw: '{"explanation":"e","value":{"a":1}}');

		self::assertSame('', $error);
		self::assertSame('write', $answer['mode']);
		self::assertSame(['a' => 1], json_decode($answer['value'], true));
	}//end testPayloadTemplateIsPrettyJson()
}//end class
