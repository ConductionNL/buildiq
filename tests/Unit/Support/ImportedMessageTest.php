<?php

/**
 * Unit tests for ImportedMessage: the sentence the demo import answers with.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Support
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Support;

// phpcs:disable CustomSniffs.Functions.NamedParameters.RequireNamedParameters -- PHPUnit positional assertions.

use OCA\Buildiq\Support\ImportedMessage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests for ImportedMessage.
 *
 * @spec openspec/specs/first-time-setup/spec.md
 */
#[CoversClass(\OCA\Buildiq\Support\ImportedMessage::class)]
final class ImportedMessageTest extends TestCase {

	/**
	 * A full import names the imported count against the declared count and says nothing about skips.
	 *
	 * @return void
	 */
	public function testAFullImportCountsAgainstTheDeclaredObjects(): void {
		$this->assertSame(
			'Imported 12 of 12 demo object(s).',
			ImportedMessage::words(imported: ['objects' => 12, 'declared' => 12, 'skipped' => 0])
		);
	}//end testAFullImportCountsAgainstTheDeclaredObjects()

	/**
	 * Without a declared count the imported count stands in for it.
	 *
	 * @return void
	 */
	public function testWithoutADeclaredCountTheImportedCountIsTheTotal(): void {
		$this->assertSame(
			'Imported 5 of 5 demo object(s).',
			ImportedMessage::words(imported: ['objects' => 5])
		);
	}//end testWithoutADeclaredCountTheImportedCountIsTheTotal()

	/**
	 * Skipped objects are counted and the reason is given.
	 *
	 * @return void
	 */
	public function testSkippedObjectsAreCountedWithTheReason(): void {
		$this->assertSame(
			'Imported 7 of 10 demo object(s). 3 skipped: their schema is not installed on this instance.',
			ImportedMessage::words(imported: ['objects' => 7, 'declared' => 10, 'skipped' => 3])
		);
	}//end testSkippedObjectsAreCountedWithTheReason()

	/**
	 * Counts given as numeric strings, as a decoded request can carry them, are read as numbers.
	 *
	 * @return void
	 */
	public function testNumericStringCountsAreReadAsNumbers(): void {
		$this->assertSame(
			'Imported 2 of 4 demo object(s). 2 skipped: their schema is not installed on this instance.',
			ImportedMessage::words(imported: ['objects' => '2', 'declared' => '4', 'skipped' => '2'])
		);
	}//end testNumericStringCountsAreReadAsNumbers()
}//end class
