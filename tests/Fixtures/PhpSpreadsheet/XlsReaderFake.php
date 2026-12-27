<?php

/**
 * A stand-in for PhpSpreadsheet's XLS reader, handed to SpreadsheetHeaderReader
 * by class name. It lives in the test namespace, never under PhpOffice, so it
 * cannot collide with the real class where the library is installed.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Fixtures
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Fixtures\PhpSpreadsheet;

use RuntimeException;

/**
 * Loads a "workbook" whose first row is `['Name', 7, null]`, or fails for a
 * path containing `broken`.
 *
 */
final class XlsReaderFake {

	/**
	 * The range the last sheet was asked for.
	 *
	 * @var string|null
	 */
	public static ?string $lastRange = null;

	/**
	 * Load the workbook at the path.
	 *
	 * @param string $path The file.
	 *
	 * @return object A workbook answering getSheet().
	 *
	 * @throws RuntimeException For a path containing `broken`.
	 */
	public function load(string $path): object {
		if (str_contains($path, 'broken') === true) {
			throw new RuntimeException('not a BIFF file');
		}

		return new class {
			/**
			 * The sheet at the index.
			 *
			 * @param int $index The sheet index.
			 *
			 * @return object
			 */
			public function getSheet(int $index): object {
				return new class {
					/**
					 * The rightmost used column.
					 *
					 * @return string
					 */
					public function getHighestColumn(): string {
						return 'C';
					}

					/**
					 * The cells in the range.
					 *
					 * @param string $range       The range.
					 * @param mixed  $nullValue   The value for empty cells.
					 * @param bool   $calculate   Whether formulas are calculated.
					 * @param bool   $format      Whether values are formatted.
					 *
					 * @return array<int, array<int, mixed>>
					 */
					public function rangeToArray(string $range, mixed $nullValue, bool $calculate, bool $format): array {
						XlsReaderFake::$lastRange = $range;
						return [['Name', 7, $nullValue]];
					}
				};
			}
		};
	}
}
