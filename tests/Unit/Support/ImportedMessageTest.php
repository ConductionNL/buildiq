<?php

/**
 * The message of a finished demo-data import states both counts.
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
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/first-time-setup/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Support;

use OCA\Buildiq\Support\ImportedMessage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * What an operator is told after the demo data was loaded.
 */
#[CoversClass(ImportedMessage::class)]
final class ImportedMessageTest extends TestCase {

	/**
	 * A full import names the imported count and the declared count.
	 *
	 * @return void
	 */
	public function testAFullImportNamesBothCounts(): void {
		self::assertSame(
			'Imported 12 of 12 demo object(s).',
			(new ImportedMessage())->words(imported: ['objects' => 12, 'declared' => 12])
		);
	}//end testAFullImportNamesBothCounts()

	/**
	 * Skipped objects are counted and the reason is given.
	 *
	 * @return void
	 */
	public function testSkippedObjectsAreCountedAndExplained(): void {
		self::assertSame(
			'Imported 9 of 12 demo object(s). 3 skipped: their schema is not installed on this instance.',
			(new ImportedMessage())->words(imported: ['objects' => 9, 'declared' => 12, 'skipped' => 3])
		);
	}//end testSkippedObjectsAreCountedAndExplained()

	/**
	 * Without a declared count the imported count stands in for it.
	 *
	 * @return void
	 */
	public function testAMissingDeclaredCountFallsBackToTheImportedCount(): void {
		self::assertSame(
			'Imported 5 of 5 demo object(s).',
			(new ImportedMessage())->words(imported: ['objects' => 5])
		);
	}//end testAMissingDeclaredCountFallsBackToTheImportedCount()

	/**
	 * Counts given as numeric strings, as a decoded request can carry them, are read as numbers.
	 *
	 * @return void
	 */
	public function testNumericStringCountsAreReadAsNumbers(): void {
		self::assertSame(
			'Imported 2 of 4 demo object(s). 2 skipped: their schema is not installed on this instance.',
			(new ImportedMessage())->words(imported: ['objects' => '2', 'declared' => '4', 'skipped' => '2'])
		);
	}//end testNumericStringCountsAreReadAsNumbers()
}//end class
