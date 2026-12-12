<?php

/**
 * Coverage tests for DutchFormatValidator messages and malformed IBAN / plate input.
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

use OCA\Buildiq\Service\DutchFormatValidator;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use OCA\Buildiq\Tests\Support\FunctionShadow;

/**
 * Covers every message() arm and the shape rejections of iban() and plate().
 */
#[CoversClass(DutchFormatValidator::class)]
class DutchFormatValidatorMessageCoverageTest extends TestCase {

	private function validator(): DutchFormatValidator {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text): string => '[' . $text . ']');

		return new DutchFormatValidator($l10n);
	}//end validator()

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function messages(): array {
		return [
			'bsn'                 => ['bsn', '[This BSN is not valid. Check the nine digits.]'],
			'iban'                => ['iban', '[This IBAN is not valid. Check the digits.]'],
			'nl-licence-plate'    => ['nl-licence-plate', '[This is not a Dutch licence plate.]'],
			'phone-nl'            => ['phone-nl', '[Enter a Dutch phone number of ten digits.]'],
			'phone-international' => ['phone-international', '[Enter the number with + and the country code.]'],
			'postcode'            => ['postcode', '[Enter a postcode like 1234 AB.]'],
			'kvk'                 => ['kvk', '[A KvK number has eight digits.]'],
			'kvk-branch'          => ['kvk-branch', '[A branch number has twelve digits.]'],
			'unknown'             => ['shoe-size', '[This value does not have the expected format.]'],
		];
	}//end messages()

	#[DataProvider('messages')]
	public function testMessageIsTranslatedPerFormat(string $format, string $expected): void {
		$this->assertSame($expected, $this->validator()->message($format));
	}//end testMessageIsTranslatedPerFormat()

	public function testIbanWithWrongShapeIsRejected(): void {
		$validator = $this->validator();
		$this->assertNull($validator->normalise('iban', 'NL91'));
		$this->assertNull($validator->normalise('iban', '1234ABNA0417164300'));
		$this->assertSame('NL91ABNA0417164300', $validator->normalise('iban', 'nl91 abna 0417 1643 00'));
	}//end testIbanWithWrongShapeIsRejected()

	public function testPlateWithWrongLengthIsRejected(): void {
		$validator = $this->validator();
		$this->assertNull($validator->normalise('nl-licence-plate', 'AB-12'));
		$this->assertNull($validator->normalise('nl-licence-plate', 'AB-12-CD-3'));
		$this->assertNull($validator->normalise('nl-licence-plate', 'AB!12C'));
	}//end testPlateWithWrongLengthIsRejected()

	protected function tearDown(): void {
		FunctionShadow::reset();
		parent::tearDown();
	}//end tearDown()

	public function testUnreadableRulesFileIsRefusedWithItsPath(): void {
		FunctionShadow::override(
			'file_get_contents',
			static fn (array $args, callable $real): string|false => $args[0] === DutchFormatValidator::RULES_FILE ? false : $real(...$args)
		);

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('The Dutch format rules could not be read from ' . DutchFormatValidator::RULES_FILE . '.');

		$this->validator()->normalise('iban', 'NL91ABNA0417164300');
	}//end testUnreadableRulesFileIsRefusedWithItsPath()
}//end class
