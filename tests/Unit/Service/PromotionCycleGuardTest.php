<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Tests the promotion cycle check on create and update.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Kernel\Contracts\ApplicationVersionServiceInterface;
use OCA\Buildiq\Service\PromotionCycleGuard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Only a promotion target is checked; an emptied target clears the link.
 */
#[CoversClass(PromotionCycleGuard::class)]
class PromotionCycleGuardTest extends TestCase {
	/**
	 * A new version with a target is checked under the pending placeholder; without one nothing is checked.
	 *
	 * @return void
	 */
	public function testCreateChecksOnlyATarget(): void {
		$versions = $this->createMock(type: ApplicationVersionServiceInterface::class);
		$versions->expects($this->once())->method('guardNoCycle')->with('__pending_create__', 'v-prod');
		$guard = new PromotionCycleGuard(versionService: $versions);

		$guard->guardCreate(payload: ['promotesTo' => 'v-prod']);
		$guard->guardCreate(payload: []);
	}//end testCreateChecksOnlyATarget()

	/**
	 * An update to a string target is checked, an empty string checks a cleared link, a non-string is ignored.
	 *
	 * @return void
	 */
	public function testUpdateChecksStringTargets(): void {
		$calls = [];
		$versions = $this->createStub(type: ApplicationVersionServiceInterface::class);
		$versions->method('guardNoCycle')->willReturnCallback(static function (string $current, ?string $target) use (&$calls): void {
			$calls[] = [$current, $target];
		});
		$guard = new PromotionCycleGuard(versionService: $versions);

		$guard->guardUpdate(currentUuid: 'v-dev', proposedPromotesTo: 'v-prod');
		$guard->guardUpdate(currentUuid: 'v-dev', proposedPromotesTo: '');
		$guard->guardUpdate(currentUuid: 'v-dev', proposedPromotesTo: null);

		$this->assertSame(expected: [['v-dev', 'v-prod'], ['v-dev', null]], actual: $calls);
	}//end testUpdateChecksStringTargets()
}//end class
