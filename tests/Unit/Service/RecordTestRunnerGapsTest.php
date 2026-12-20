<?php

/**
 * Unit tests for RecordTestRunner's handling of a record that is not a map.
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
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\RecordTestRunner;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectValidationVerdict;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests for {@see RecordTestRunner}.
 *
 * phpcs:disable CustomSniffs.Functions.NamedParameters
 */
#[CoversClass(RecordTestRunner::class)]
final class RecordTestRunnerGapsTest extends TestCase {

	/**
	 * A record that is not a map is checked as an empty record.
	 *
	 * @return void
	 */
	public function testARecordThatIsNotAMapIsCheckedAsEmpty(): void {
		$records = $this->createMock(ObjectServiceInterface::class);
		$records->expects($this->once())->method('validateObject')
			->with([], 'plain-register', 'permit')
			->willReturn(new ObjectValidationVerdict());

		$result = (new RecordTestRunner(records: $records))->run(
			test: ['schema' => 'permit', 'record' => 'not a map', 'expect' => 'accept'],
			register: 'plain-register'
		);

		self::assertSame(['outcome' => 'passed', 'message' => ''], $result);
	}//end testARecordThatIsNotAMapIsCheckedAsEmpty()

	/**
	 * A test without a record is checked as an empty record.
	 *
	 * @return void
	 */
	public function testATestWithoutARecordIsCheckedAsEmpty(): void {
		$records = $this->createMock(ObjectServiceInterface::class);
		$records->expects($this->once())->method('validateObject')
			->with([], 'plain-register', 'permit')
			->willReturn(new ObjectValidationVerdict());

		$result = (new RecordTestRunner(records: $records))->run(
			test: ['schema' => 'permit', 'expect' => 'accept'],
			register: 'plain-register'
		);

		self::assertSame(['outcome' => 'passed', 'message' => ''], $result);
	}//end testATestWithoutARecordIsCheckedAsEmpty()

	/**
	 * An answer that is neither a map nor serialisable reads as a refusal naming no field,
	 * and an acceptance test on it fails without an " on ..." list.
	 *
	 * @return void
	 */
	public function testAShapelessVerdictIsARefusalOnNoField(): void {
		$refused = (new \ReflectionMethod(RecordTestRunner::class, 'refusedFields'))->invoke(null, 'not a verdict');
		self::assertSame([], $refused);

		$judged = (new \ReflectionMethod(RecordTestRunner::class, 'judgeAcceptance'))->invoke(null, $refused);
		self::assertSame(
			['outcome' => 'failed', 'message' => 'Expected the record to be accepted, but it was refused.'],
			$judged
		);
	}//end testAShapelessVerdictIsARefusalOnNoField()

	/**
	 * A refusal names each refused field once, in the order the validator gave them;
	 * an error without a property names the record.
	 *
	 * @return void
	 */
	public function testARefusalNamesEachFieldOnce(): void {
		$verdict = [
			'valid' => false,
			'errors' => [['property' => 'naam'], ['property' => 'leeftijd'], ['property' => 'naam'], ['message' => 'x'], 'kapot'],
		];
		$refused = (new \ReflectionMethod(RecordTestRunner::class, 'refusedFields'))->invoke(null, $verdict);
		self::assertSame(['naam', 'leeftijd', '(record)'], $refused);

		$accepted = (new \ReflectionMethod(RecordTestRunner::class, 'refusedFields'))->invoke(null, ['valid' => true, 'errors' => []]);
		self::assertNull($accepted);
	}//end testARefusalNamesEachFieldOnce()
}//end class
