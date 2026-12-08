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
}//end class
