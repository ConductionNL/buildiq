<?php

/**
 * Tests for ProductionPromotionGuard: what must hold before a promotion starts.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service\Promotion
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\Promotion;

use OCA\Buildiq\Exception\NoPromoteTargetException;
use OCA\Buildiq\Service\Promotion\ProductionPromotionGuard;
use OCA\Buildiq\Service\Promotion\VersionRecordStore;
use OCA\Buildiq\Service\ReleaseTestGate;
use OCA\Buildiq\Support\ReleaseOverride;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The guard names the target and runs the suite only for production.
 */
#[CoversClass(ProductionPromotionGuard::class)]
final class ProductionPromotionGuardTest extends TestCase {
	/**
	 * The store double.
	 *
	 * @var VersionRecordStore&MockObject
	 */
	private VersionRecordStore $store;

	/**
	 * The test gate double.
	 *
	 * @var ReleaseTestGate&MockObject
	 */
	private ReleaseTestGate $gate;

	/**
	 * The guard under test.
	 *
	 * @var ProductionPromotionGuard
	 */
	private ProductionPromotionGuard $guard;

	/**
	 * Build the guard over doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->store = $this->createMock(VersionRecordStore::class);
		$this->gate = $this->createMock(ReleaseTestGate::class);
		$this->guard = new ProductionPromotionGuard(store: $this->store, testGate: $this->gate);
	}//end setUp()

	/**
	 * The target is the source's `promotesTo`.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/version-promotion/spec.md#requirement-promotion-endpoint-accepts-a-strategy-and-targets-sourceversionpromotesto
	 */
	public function testTargetOfReturnsPromotesTo(): void {
		self::assertSame('u-target', $this->guard->targetOf(source: ['promotesTo' => 'u-target']));
	}//end testTargetOfReturnsPromotesTo()

	/**
	 * A source without a usable target is refused.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/version-promotion/spec.md#requirement-promotion-endpoint-accepts-a-strategy-and-targets-sourceversionpromotesto
	 */
	public function testTargetOfRefusesAMissingOrEmptyTarget(): void {
		foreach ([[], ['promotesTo' => ''], ['promotesTo' => 7]] as $source) {
			try {
				$this->guard->targetOf(source: $source);
				self::fail('A source without a promotesTo string must be refused.');
			} catch (NoPromoteTargetException) {
				self::addToAssertionCount(1);
			}
		}
	}//end testTargetOfRefusesAMissingOrEmptyTarget()

	/**
	 * An application that cannot be read stops the promotion.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-release-test-gate/spec.md#requirement-release-waits-for-a-green-suite-req-bqrt-004
	 */
	public function testGuardRefusesWhenTheApplicationCannotBeRead(): void {
		$this->store->method('loadApplication')->willReturn([]);
		$this->gate->expects(self::never())->method('guard');

		$this->expectException(RuntimeException::class);
		$this->guard->guard(source: ['application' => 'app-1'], targetUuid: 'u-1', override: null);
	}//end testGuardRefusesWhenTheApplicationCannotBeRead()

	/**
	 * A source without an application is refused before anything is read.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-release-test-gate/spec.md#requirement-release-waits-for-a-green-suite-req-bqrt-004
	 */
	public function testGuardRefusesASourceWithoutAnApplication(): void {
		$this->store->expects(self::never())->method('loadApplication');

		$this->expectException(RuntimeException::class);
		$this->guard->guard(source: [], targetUuid: 'u-1', override: null);
	}//end testGuardRefusesASourceWithoutAnApplication()

	/**
	 * A target that is not the production version skips the suite.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-release-test-gate/spec.md#requirement-release-waits-for-a-green-suite-req-bqrt-004
	 */
	public function testGuardSkipsTheSuiteForANonProductionTarget(): void {
		$this->store->method('loadApplication')->willReturn(['productionVersion' => 'u-prod']);
		$this->gate->expects(self::never())->method('guard');

		$this->guard->guard(source: ['application' => 'app-1'], targetUuid: 'u-test', override: null);
	}//end testGuardSkipsTheSuiteForANonProductionTarget()

	/**
	 * A target that is the production version runs the suite as a promotion, with the override.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-release-test-gate/spec.md#requirement-release-waits-for-a-green-suite-req-bqrt-004
	 */
	public function testGuardRunsTheSuiteForTheProductionTarget(): void {
		$override = new ReleaseOverride(reason: 'hotfix', userId: 'owner', byOwner: true);
		$source = ['application' => 'app-1', 'id' => 'v-1'];
		$this->store->method('loadApplication')->willReturn(['productionVersion' => 'u-prod']);
		$this->gate->expects(self::once())->method('guard')->with(
			['productionVersion' => 'u-prod', 'id' => 'app-1'],
			$source,
			ReleaseTestGate::TRIGGER_PROMOTION,
			$override
		)->willReturn([]);

		$this->guard->guard(source: $source, targetUuid: 'u-prod', override: $override);
	}//end testGuardRunsTheSuiteForTheProductionTarget()
}//end class
