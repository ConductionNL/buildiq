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

		self::assertSame([['mode' => 'explain', 'explanation' => 'Because.'], ''], $checker->checkAnswer(target: 'feel-condition', mode: 'explain', raw: '{"explanation":" Because. "}', names: []));
		self::assertSame([null, 'The answer has no explanation.'], $checker->checkAnswer(target: 'feel-condition', mode: 'write', raw: '{"value":"x"}', names: []));
		self::assertNull($checker->checkAnswer(target: 'feel-condition', mode: 'write', raw: 'not json', names: [])[0]);
		self::assertSame([null, 'The answer has no value.'], $checker->checkAnswer(target: 'feel-condition', mode: 'write', raw: '{"explanation":"e"}', names: []));
	}//end testExplanationIsRequired()

	/**
	 * A payload template is written back as pretty JSON.
	 *
	 * @return void
	 */
	public function testPayloadTemplateIsPrettyJson(): void {
		$checker = new CopilotAnswerChecker(feelParser: new FeelParser(), cellCondition: new FeelCellCondition());

		[$answer, $error] = $checker->checkAnswer(target: 'payload-template', mode: 'write', raw: '{"explanation":"e","value":{"a":1}}', names: []);

		self::assertSame('', $error);
		self::assertSame('write', $answer['mode']);
		self::assertSame(['a' => 1], json_decode($answer['value'], true));
	}//end testPayloadTemplateIsPrettyJson()
}//end class
