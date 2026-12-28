<?php

/**
 * Gap tests for AppRepoChannelReader: unreadable entries are skipped.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\AppRepoChannelReader;
use OCA\Buildiq\Service\AppRepoParser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * An entry too large or not a JSON object is dropped, its neighbours kept.
 */
#[CoversClass(\OCA\Buildiq\Service\AppRepoChannelReader::class)]
class AppRepoChannelReaderGapsTest extends TestCase {

	/**
	 * An oversized entry and a non-object entry are skipped; a good one is read.
	 *
	 * @return void
	 */
	public function testOversizedAndNonObjectEntriesAreSkipped(): void {
		$reader = new AppRepoChannelReader(
			files: [
				'automations/too-big.json' => '{"x":"' . str_repeat('a', AppRepoParser::MAX_FILE_BYTES) . '"}',
				'automations/scalar.json' => '"just a string"',
				'automations/good.json' => '{"name":"good"}',
			]
		);

		$channels = $reader->read();

		self::assertSame(expected: ['good' => ['name' => 'good']], actual: $channels['automations']);
	}//end testOversizedAndNonObjectEntriesAreSkipped()
}//end class
