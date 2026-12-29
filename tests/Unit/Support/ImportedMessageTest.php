<?php

/**
 * ImportedMessage unit test.
 *
 * The demo-data import message counts the imported objects against the
 * declared ones and names the skipped objects only when there are any.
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
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Support;

use OCA\Buildiq\Support\ImportedMessage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ImportedMessage::class)]
final class ImportedMessageTest extends TestCase {

	/**
	 * Nothing skipped: only the imported-of-declared sentence.
	 *
	 * @return void
	 */
	public function testAllImportedHasNoSkippedSentence(): void {
		$this->assertSame(
			'Imported 4 of 4 demo object(s).',
			ImportedMessage::words(['objects' => 4, 'declared' => 4, 'skipped' => 0])
		);
	}//end testAllImportedHasNoSkippedSentence()

	/**
	 * Skipped objects add the sentence that names their count and why.
	 *
	 * @return void
	 */
	public function testSkippedObjectsAreNamed(): void {
		$this->assertSame(
			'Imported 3 of 5 demo object(s). 2 skipped: their schema is not installed on this instance.',
			ImportedMessage::words(['objects' => 3, 'declared' => 5, 'skipped' => 2])
		);
	}//end testSkippedObjectsAreNamed()

	/**
	 * Without a declared count the imported count stands in for it, and no skipped count means none.
	 *
	 * @return void
	 */
	public function testMissingDeclaredAndSkippedFallBack(): void {
		$this->assertSame(
			'Imported 6 of 6 demo object(s).',
			ImportedMessage::words(['objects' => 6])
		);
	}//end testMissingDeclaredAndSkippedFallBack()

	/**
	 * Counts given as strings are read as numbers.
	 *
	 * @return void
	 */
	public function testStringCountsAreReadAsNumbers(): void {
		$this->assertSame(
			'Imported 1 of 2 demo object(s). 1 skipped: their schema is not installed on this instance.',
			ImportedMessage::words(['objects' => '1', 'declared' => '2', 'skipped' => '1'])
		);
	}//end testStringCountsAreReadAsNumbers()
}//end class
