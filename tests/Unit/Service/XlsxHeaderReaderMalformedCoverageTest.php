<?php

/**
 * Buildiq XlsxHeaderReader / SpreadsheetHeaderReader malformed-input coverage tests.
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

use InvalidArgumentException;
use OCA\Buildiq\Service\SpreadsheetHeaderReader;
use OCA\Buildiq\Service\XlsxHeaderReader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/**
 * Workbooks missing their parts, and an empty CSV.
 */
#[CoversClass(XlsxHeaderReader::class)]
#[CoversClass(SpreadsheetHeaderReader::class)]
final class XlsxHeaderReaderMalformedCoverageTest extends TestCase {

	/**
	 * Files to remove.
	 *
	 * @var array<int,string>
	 */
	private array $files = [];

	/**
	 * Remove the workbooks.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		foreach ($this->files as $file) {
			if (is_file($file) === true) {
				unlink($file);
			}
		}
	}//end tearDown()

	/**
	 * Build a zip with the given parts.
	 *
	 * @param array<string,string> $parts Path => content.
	 *
	 * @return string The path.
	 */
	private function workbook(array $parts): string {
		$path = tempnam(sys_get_temp_dir(), 'xlsx-cov');
		$this->files[] = $path;
		$zip = new ZipArchive();
		$zip->open($path, ZipArchive::OVERWRITE);
		foreach ($parts as $name => $content) {
			$zip->addFromString($name, $content);
		}

		$zip->close();
		return $path;
	}//end workbook()

	/**
	 * A zip with neither a workbook nor a default sheet has no sheet to read.
	 *
	 * @return void
	 */
	public function testAZipWithoutASheetIsRefused(): void {
		$path = $this->workbook(['docProps/app.xml' => '<Properties/>']);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('The workbook has no sheet to read.');
		(new XlsxHeaderReader())->header($path);
	}//end testAZipWithoutASheetIsRefused()

	/**
	 * Without workbook or relationships the first sheet is read from its default
	 * path, and without shared strings the inline strings and values still come through.
	 *
	 * @return void
	 */
	public function testTheDefaultSheetPathIsReadWithoutSharedStrings(): void {
		$sheet = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
			. '<row r="1"><c r="A1" t="inlineStr"><is><t>Name</t></is></c><c r="B1"><v>42</v></c>'
			. '<c r="C1" t="s"><v>0</v></c></row>'
			. '<row r="2"><c r="A2" t="inlineStr"><is><t>ignored</t></is></c></row>'
			. '</sheetData></worksheet>';
		$path = $this->workbook(['xl/worksheets/sheet1.xml' => $sheet]);

		// The shared-string cell has no shared strings to index, so it reads empty.
		self::assertSame(['Name', '42', ''], (new XlsxHeaderReader())->header($path));
	}//end testTheDefaultSheetPathIsReadWithoutSharedStrings()

	/**
	 * A sheet part that is not XML is refused.
	 *
	 * @return void
	 */
	public function testASheetThatIsNotXmlIsRefused(): void {
		$path = $this->workbook(['xl/worksheets/sheet1.xml' => 'this is <not xml']);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage("The workbook's sheet could not be read.");
		(new XlsxHeaderReader())->header($path);
	}//end testASheetThatIsNotXmlIsRefused()

	/**
	 * A sheet carrying a DOCTYPE is refused before it is parsed.
	 *
	 * @return void
	 */
	public function testASheetWithADoctypeIsRefused(): void {
		$path = $this->workbook(
			['xl/worksheets/sheet1.xml' => '<!DOCTYPE x [<!ENTITY e "boom">]><worksheet><sheetData><row><c t="inlineStr"><is><t>&e;</t></is></c></row></sheetData></worksheet>']
		);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage("The workbook's sheet could not be read.");
		(new XlsxHeaderReader())->header($path);
	}//end testASheetWithADoctypeIsRefused()

	/**
	 * An empty CSV, or one of only line breaks, has no header.
	 *
	 * @return void
	 */
	public function testAnEmptyCsvHasNoHeader(): void {
		$reader = new SpreadsheetHeaderReader();
		self::assertSame([], $reader->csv(''));
		self::assertSame([], $reader->csv("\xEF\xBB\xBF\r\n\r\n"));
	}//end testAnEmptyCsvHasNoHeader()

	/**
	 * The CSV header is split on the separator that occurs most in it: a
	 * semicolon or a tab beats a comma that sits inside a column name.
	 *
	 * @return void
	 */
	public function testTheCsvSeparatorIsTheMostFrequentOne(): void {
		$reader = new SpreadsheetHeaderReader();
		self::assertSame(['Naam, voluit', 'Plaats', 'Postcode'], $reader->csv("Naam, voluit;Plaats;Postcode\r\nJan;Utrecht;1234AB"));
		self::assertSame(['Naam', 'Plaats', 'Stad, gemeente'], $reader->csv("Naam\tPlaats\tStad, gemeente\n"));
		self::assertSame(['Naam', 'Plaats'], $reader->csv("Naam,Plaats\n"));
	}//end testTheCsvSeparatorIsTheMostFrequentOne()
}//end class
