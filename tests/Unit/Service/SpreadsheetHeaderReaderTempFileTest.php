<?php

/**
 * Unit tests for SpreadsheetHeaderReader's temporary file: only a known
 * spreadsheet suffix reaches the file name.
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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * SpreadsheetHeaderReader::tempFile() and removeFile().
 *
 * phpcs:disable CustomSniffs.Functions.NamedParameters
 */
final class SpreadsheetHeaderReaderTempFileTest extends TestCase {

	/**
	 * Each known suffix gives a file in the temp dir holding the bytes, which removeFile deletes.
	 *
	 * @param string $extension A known spreadsheet suffix.
	 *
	 * @return void
	 */
	#[DataProvider('knownSuffixes')]
	public function testAKnownSuffixWritesTheBytes(string $extension): void {
		$reader = new SpreadsheetHeaderReader();
		$path   = $reader->tempFile(bytes: 'a,b', extension: $extension);

		self::assertStringEndsWith('.' . $extension, $path);
		self::assertSame(realpath(sys_get_temp_dir()), realpath(dirname($path)));
		self::assertSame('a,b', file_get_contents($path));

		$reader->removeFile(path: $path);
		self::assertFileDoesNotExist($path);
	}//end testAKnownSuffixWritesTheBytes()

	/**
	 * The suffixes the importer accepts.
	 *
	 * @return array<string, array{string}>
	 */
	public static function knownSuffixes(): array {
		return ['csv' => ['csv'], 'xlsx' => ['xlsx'], 'xls' => ['xls']];
	}//end knownSuffixes()

	/**
	 * Any other suffix is refused before a file is made.
	 *
	 * @param string $extension A suffix that is not a spreadsheet.
	 *
	 * @return void
	 */
	#[DataProvider('otherSuffixes')]
	public function testAnyOtherSuffixIsRefused(string $extension): void {
		$this->expectException(InvalidArgumentException::class);
		(new SpreadsheetHeaderReader())->tempFile(bytes: 'a,b', extension: $extension);
	}//end testAnyOtherSuffixIsRefused()

	/**
	 * Suffixes that must never reach a file name.
	 *
	 * @return array<string, array{string}>
	 */
	public static function otherSuffixes(): array {
		return [
			'php'       => ['php'],
			'traversal' => ['csv/../../x'],
			'empty'     => [''],
			'uppercase' => ['CSV'],
		];
	}//end otherSuffixes()
}//end class
