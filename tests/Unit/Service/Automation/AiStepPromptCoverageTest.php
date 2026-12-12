<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Unit tests for AiStepPrompt's refusals and name list.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\Automation;

use OCA\Buildiq\Exception\UnsupportedAutomationCombinationException;
use OCA\Buildiq\Service\Automation\AiStepPrompt;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * Empty instructions and foreign placeholders are refused; names are trimmed, distinct and scalar.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */
#[CoversClass(AiStepPrompt::class)]
#[UsesClass(UnsupportedAutomationCombinationException::class)]
final class AiStepPromptCoverageTest extends TestCase {

	/**
	 * A placeholder outside the source fields is refused, naming it.
	 *
	 * @return void
	 */
	public function testPlaceholderOutsideSourcesIsRefused(): void {
		$this->expectException(UnsupportedAutomationCombinationException::class);
		$this->expectExceptionMessage('The instruction reads {{bsn}}, which is not a field the AI step sends.');

		(new AiStepPrompt())->prompt(['prompt' => 'Use {{ body }} and {{bsn}}'], 'custom', ['body']);

	}//end testPlaceholderOutsideSourcesIsRefused()

	/**
	 * A translate step without a language is refused.
	 *
	 * @return void
	 */
	public function testTranslateWithoutLanguageIsRefused(): void {
		$this->expectException(UnsupportedAutomationCombinationException::class);
		$this->expectExceptionMessage('Pick the language the AI step translates into.');

		(new AiStepPrompt())->prompt(['language' => '  '], 'translate', ['body']);

	}//end testTranslateWithoutLanguageIsRefused()

	/**
	 * A custom step without an instruction is refused.
	 *
	 * @return void
	 */
	public function testEmptyOwnInstructionIsRefused(): void {
		$this->expectException(UnsupportedAutomationCombinationException::class);
		$this->expectExceptionMessage('Write the instruction the AI step follows.');

		(new AiStepPrompt())->prompt(['prompt' => ''], 'custom', ['body']);

	}//end testEmptyOwnInstructionIsRefused()

	/**
	 * A source the instruction names is accepted and every source gets its placeholder.
	 *
	 * @return void
	 */
	public function testOwnInstructionReadingASourceIsKept(): void {
		$this->assertSame(
			"Shorten {{body}}\n\nbody:\n{{body}}",
			(new AiStepPrompt())->prompt(['prompt' => ' Shorten {{body}} '], 'custom', ['body'])
		);

	}//end testOwnInstructionReadingASourceIsKept()

	/**
	 * Non-scalar values are skipped; the rest are trimmed, non-empty and distinct.
	 *
	 * @return void
	 */
	public function testNamesSkipsNonScalarsAndDuplicates(): void {
		$this->assertSame(
			['spoed', 'normaal', '3'],
			(new AiStepPrompt())->names([' spoed', ['nested'], null, 'normaal', 'spoed ', '', 3])
		);

	}//end testNamesSkipsNonScalarsAndDuplicates()

}//end class
