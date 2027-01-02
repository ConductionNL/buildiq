<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\AppHealthSamples;
use PHPUnit\Framework\TestCase;

/**
 * REQ-BQDM-004, REQ-BQDM-005, REQ-BQDM-006: what a sample may hold and what a window adds up to.
 */
final class AppHealthSamplesTest extends TestCase {
	public function testASampleKeepsOnlyCappedCountsAndAValidPageId(): void {
		$kept = (new AppHealthSamples())->sanitise(pages: [
			['pageId' => 'permits', 'requests' => 3, 'failures5xx' => 1, 'loads' => 3, 'userId' => 'anna', 'message' => 'boom', 'path' => '/objects/x?id=1'],
			['pageId' => 'big', 'requests' => 10_000_000, 'loadMsSum' => -5],
			['pageId' => 'not a page id!', 'requests' => 1],
			['pageId' => 'idle'],
			'junk',
		]);

		self::assertSame(['permits', 'big'], array_column($kept, 'pageId'));
		self::assertArrayNotHasKey('userId', $kept[0]);
		self::assertArrayNotHasKey('message', $kept[0]);
		self::assertArrayNotHasKey('path', $kept[0]);
		self::assertSame(1, $kept[0]['failures5xx']);
		self::assertSame(AppHealthSamples::MAX_COUNT, $kept[1]['requests']);
		self::assertSame(0, $kept[1]['loadMsSum']);
	}//end testASampleKeepsOnlyCappedCountsAndAValidPageId()

	/**
	 * REQ-BQDM-007: the request failure metric sums one field, so the server
	 * derives `failures` from the 4xx and 5xx counts and ignores a posted one.
	 */
	public function testFailuresAreDerivedNeverPosted(): void {
		$kept = (new AppHealthSamples())->sanitise(pages: [
			['pageId' => 'permits', 'requests' => 9, 'failures4xx' => 2, 'failures5xx' => 3, 'failures' => 9000],
			['pageId' => 'clean', 'requests' => 4, 'failures' => 4],
		]);

		self::assertSame(5, $kept[0]['failures']);
		self::assertSame(0, $kept[1]['failures']);
	}//end testFailuresAreDerivedNeverPosted()

	public function testAtMostFiftyPagesPerPost(): void {
		$pages = array_map(static fn (int $i): array => ['pageId' => 'p' . $i, 'loads' => 1], range(1, 80));

		self::assertCount(AppHealthSamples::MAX_PAGES, (new AppHealthSamples())->sanitise(pages: $pages));
	}//end testAtMostFiftyPagesPerPost()

	/**
	 * The slowest page comes first with its average load time, slow-load share, loads and failures.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/built-app-health-monitoring/spec.md#scenario-a-maker-finds-the-slow-page
	 */
	public function testTheSlowestPageComesFirstWithItsAverage(): void {
		$health = (new AppHealthSamples())->aggregate(samples: [
			['pageId' => 'permit-detail', 'loads' => 5, 'loadMsSum' => 12000, 'slowLoads' => 2, 'requests' => 20, 'failures5xx' => 1, 'durationUnder3000' => 4],
			['pageId' => 'permits', 'loads' => 10, 'loadMsSum' => 8000, 'requests' => 30, 'failures4xx' => 2, 'durationOver3000' => 1],
			['pageId' => 'permit-detail', 'loads' => 5, 'loadMsSum' => 12000, 'requests' => 10],
		]);

		self::assertSame('permit-detail', $health['slowestPages'][0]['pageId']);
		self::assertSame(2400, $health['slowestPages'][0]['averageLoadMs']);
		self::assertSame(0.2, $health['slowestPages'][0]['slowLoadShare']);
		self::assertSame(60, $health['requests']);
		self::assertSame(3, $health['failures']);
		self::assertSame(0.05, $health['failureShare']);
		self::assertSame(round(5 / 60, 4), $health['slowRequestShare']);
		self::assertSame(1600, $health['averageLoadMs']);
	}//end testTheSlowestPageComesFirstWithItsAverage()

	public function testNoSamplesGiveNoShares(): void {
		$health = (new AppHealthSamples())->aggregate(samples: []);

		self::assertNull($health['failureShare']);
		self::assertNull($health['averageLoadMs']);
		self::assertSame([], $health['slowestPages']);
	}//end testNoSamplesGiveNoShares()

	/**
	 * A body that is not a list keeps nothing, and a count that is not a finite
	 * number counts as zero, so a page carrying only such counts is dropped.
	 *
	 * @return void
	 */
	public function testNonListBodiesAndNonNumericCountsKeepNothing(): void {
		$samples = new AppHealthSamples();

		self::assertSame(expected: [], actual: $samples->sanitise(pages: 'permits'));
		self::assertSame(expected: [], actual: $samples->sanitise(pages: null));

		$kept = $samples->sanitise(pages: [
			['pageId' => 'strings', 'requests' => '5', 'loads' => true, 'loadMsSum' => INF],
			['pageId' => 'mixed', 'requests' => 2.9, 'loads' => '3'],
		]);

		self::assertSame(expected: ['mixed'], actual: array_column($kept, 'pageId'));
		self::assertSame(expected: 2, actual: $kept[0]['requests']);
		self::assertSame(expected: 0, actual: $kept[0]['loads']);
	}//end testNonListBodiesAndNonNumericCountsKeepNothing()

	/**
	 * Samples without a page id, or for a page that never loaded, count towards
	 * the totals but get no slowest-page row.
	 *
	 * @return void
	 */
	public function testPagesWithoutLoadsOrIdGetNoRow(): void {
		$health = (new AppHealthSamples())->aggregate(samples: [
			['requests' => 4, 'loads' => 2, 'loadMsSum' => 900],
			['pageId' => 'api-only', 'requests' => 6, 'loads' => 0],
			['pageId' => 'permits', 'loads' => 1, 'loadMsSum' => 300],
		]);

		self::assertSame(expected: 10, actual: $health['requests']);
		self::assertSame(expected: 3, actual: $health['loads']);
		self::assertSame(expected: ['permits'], actual: array_column($health['slowestPages'], 'pageId'));
	}//end testPagesWithoutLoadsOrIdGetNoRow()
}//end class
