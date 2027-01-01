<?php

/**
 * InsightsRequest unit test.
 *
 * An insights request names its cached payload by app, version and window.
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

use OCA\Buildiq\Service\InsightsRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(InsightsRequest::class)]
final class InsightsRequestTest extends TestCase {

	/**
	 * The cache key names the app, the version and the window in that order.
	 *
	 * @return void
	 */
	public function testCacheKeyNamesAppVersionAndWindow(): void {
		$request = new InsightsRequest(appUuid: 'app-1', versionUuid: 'v-2', window: '30d');

		$this->assertSame('payload_app-1_v-2_30d', $request->cacheKey());
	}//end testCacheKeyNamesAppVersionAndWindow()

	/**
	 * A different window gives a different key, so windows never share a cached payload.
	 *
	 * @return void
	 */
	public function testWindowsDoNotShareAKey(): void {
		$week = new InsightsRequest(appUuid: 'app-1', versionUuid: 'v-2', window: '7d');
		$month = new InsightsRequest(appUuid: 'app-1', versionUuid: 'v-2', window: '30d');

		$this->assertNotSame($week->cacheKey(), $month->cacheKey());
	}//end testWindowsDoNotShareAKey()
}//end class
