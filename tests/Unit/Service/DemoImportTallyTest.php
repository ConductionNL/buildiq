<?php

/**
 * Tests for the demo import tally.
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

use OCA\Buildiq\Service\DemoImportTally;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * What an import landed against what the file declared.
 */
#[CoversClass(\OCA\Buildiq\Service\DemoImportTally::class)]
class DemoImportTallyTest extends TestCase {
	/**
	 * Written and already-present objects both count as landed.
	 *
	 * @return void
	 */
	public function testWrittenAndUnchangedObjectsBothLand(): void {
		$tally = DemoImportTally::tallyOf(
			result: [
				'objects' => ['a', 'b'],
				'unchanged' => ['objects' => 3],
				'skipped' => ['objects' => 4],
				'registers' => ['r'],
				'schemas' => ['s', 't'],
			],
			declared: 9
		);

		$this->assertSame(['objects' => 5, 'declared' => 9, 'skipped' => 4, 'registers' => 1, 'schemas' => 2], $tally);

	}//end testWrittenAndUnchangedObjectsBothLand()

	/**
	 * A file that declares objects, none of which landed, is refused with the skipped count.
	 *
	 * @return void
	 */
	public function testDeclaredButNoneLandedIsRefused(): void {
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('declares 2 object(s) but OpenRegister imported none of them (2 skipped');

		DemoImportTally::tallyOf(result: ['skipped' => ['objects' => 2]], declared: 2);

	}//end testDeclaredButNoneLandedIsRefused()

	/**
	 * A file that declares nothing lands nothing without failing.
	 *
	 * @return void
	 */
	public function testAnEmptyFileIsNotAFailure(): void {
		$tally = DemoImportTally::tallyOf(result: [], declared: 0);

		$this->assertSame(['objects' => 0, 'declared' => 0, 'skipped' => 0, 'registers' => 0, 'schemas' => 0], $tally);

	}//end testAnEmptyFileIsNotAFailure()
}//end class
