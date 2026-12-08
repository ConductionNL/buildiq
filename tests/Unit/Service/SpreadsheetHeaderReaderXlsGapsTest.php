<?php

/**
 * Unit tests for SpreadsheetHeaderReader::xls() on an instance whose
 * spreadsheet library is loaded.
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

use InvalidArgumentException;
use OCA\Buildiq\Service\SpreadsheetHeaderReader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use PhpOffice\PhpSpreadsheet\Reader\Xls;
use RuntimeException;

/**
 * SpreadsheetHeaderReader::xls() with a stand-in XLS reader, each test in its
 * own process so the stand-in never leaks into the rest of the suite.
 *
 * phpcs:disable CustomSniffs.Functions.NamedParameters
 */
#[CoversClass(SpreadsheetHeaderReader::class)]
final class SpreadsheetHeaderReaderXlsGapsTest extends TestCase {

	/**
	 * Load the stand-in reader.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		require_once __DIR__ . '/../../Fixtures/PhpSpreadsheet/XlsReaderFake.php';
	}//end setUp()

	/**
	 * The first row of the first sheet comes back as strings, empty cells as ''.
	 *
	 * @return void
	 */
	#[RunInSeparateProcess]
	public function testTheFirstRowIsReadAsStrings(): void {
		$headers = (new SpreadsheetHeaderReader())->xls(path: '/tmp/book.xls');

		self::assertSame(['Name', '7', ''], $headers);
		self::assertSame('A1:C1', Xls::$lastRange);
	}//end testTheFirstRowIsReadAsStrings()

	/**
	 * A workbook the library cannot load is refused, keeping the cause.
	 *
	 * @return void
	 */
	#[RunInSeparateProcess]
	public function testAnUnreadableWorkbookIsRefused(): void {
		try {
			(new SpreadsheetHeaderReader())->xls(path: '/tmp/broken.xls');
			self::fail('An unreadable workbook must be refused.');
		} catch (InvalidArgumentException $exception) {
			self::assertSame('The file is not a readable XLS workbook.', $exception->getMessage());
			self::assertInstanceOf(RuntimeException::class, $exception->getPrevious());
			self::assertSame('not a BIFF file', $exception->getPrevious()->getMessage());
		}
	}//end testAnUnreadableWorkbookIsRefused()
}//end class
