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
use OCA\Buildiq\Tests\Fixtures\PhpSpreadsheet\XlsReaderFake;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use OCA\Buildiq\Tests\Support\FunctionShadow;

/**
 * SpreadsheetHeaderReader::xls() with a stand-in XLS reader handed in by class
 * name, so no class is declared under the library's namespace.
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
		XlsReaderFake::$lastRange = null;
	}//end setUp()

	/**
	 * A reader that reads through the stand-in.
	 *
	 * @return SpreadsheetHeaderReader
	 */
	private function reader(): SpreadsheetHeaderReader {
		return new SpreadsheetHeaderReader(xlsReader: XlsReaderFake::class);
	}//end reader()

	/**
	 * The first row of the first sheet comes back as strings, empty cells as ''.
	 *
	 * @return void
	 */
	public function testTheFirstRowIsReadAsStrings(): void {
		$headers = $this->reader()->xls(path: '/tmp/book.xls');

		self::assertSame(['Name', '7', ''], $headers);
		self::assertSame('A1:C1', XlsReaderFake::$lastRange);
	}//end testTheFirstRowIsReadAsStrings()

	/**
	 * A workbook the library cannot load is refused, keeping the cause.
	 *
	 * @return void
	 */
	public function testAnUnreadableWorkbookIsRefused(): void {
		try {
			$this->reader()->xls(path: '/tmp/broken.xls');
			self::fail('An unreadable workbook must be refused.');
		} catch (InvalidArgumentException $exception) {
			self::assertSame('The file is not a readable XLS workbook.', $exception->getMessage());
			self::assertInstanceOf(RuntimeException::class, $exception->getPrevious());
			self::assertSame('not a BIFF file', $exception->getPrevious()->getMessage());
		}
	}//end testAnUnreadableWorkbookIsRefused()

	protected function tearDown(): void {
		FunctionShadow::reset();
		parent::tearDown();
	}//end tearDown()

	/**
	 * Without a temporary file the upload is refused.
	 *
	 * @return void
	 */
	public function testNoTemporaryFileIsRefused(): void {
		FunctionShadow::override('tempnam', static fn (): bool => false);

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('No temporary file for the spreadsheet.');

		(new SpreadsheetHeaderReader())->tempFile(bytes: 'a,b', extension: 'csv');
	}//end testNoTemporaryFileIsRefused()

	/**
	 * A temporary file that cannot be renamed is removed again and the upload is refused.
	 *
	 * @return void
	 */
	public function testATemporaryFileThatCannotBeRenamedIsRemovedAndRefused(): void {
		$made = null;
		FunctionShadow::override('tempnam', static function (array $args, callable $real) use (&$made): string|false {
			$made = $real(...$args);
			return $made;
		});
		FunctionShadow::override('rename', static fn (): bool => false);

		try {
			(new SpreadsheetHeaderReader())->tempFile(bytes: 'a,b', extension: 'csv');
			self::fail('A temporary file that cannot be renamed must be refused.');
		} catch (\RuntimeException $e) {
			self::assertSame('No temporary file for the spreadsheet.', $e->getMessage());
		}

		self::assertIsString($made);
		self::assertFileDoesNotExist($made);
	}//end testATemporaryFileThatCannotBeRenamedIsRemovedAndRefused()
}//end class
