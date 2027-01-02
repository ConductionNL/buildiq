<?php

/**
 * Buildiq ProductionPromotionGuard
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service\Promotion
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

namespace OCA\Buildiq\Service\Promotion;

use OCA\Buildiq\Exception\NoPromoteTargetException;
use OCA\Buildiq\Service\ReleaseTestGate;
use OCA\Buildiq\Support\ReleaseOverride;
use RuntimeException;

/**
 * What must hold before a promotion starts: the source names a target, and a
 * promotion onto the production version passes the app's test suite.
 *
 * @spec openspec/specs/version-promotion/spec.md#requirement-promotion-endpoint-accepts-a-strategy-and-targets-sourceversionpromotesto
 */
class ProductionPromotionGuard {
	/**
	 * Constructor.
	 *
	 * @param VersionRecordStore $store Loads the application of the promoted version
	 * @param ReleaseTestGate $testGate Runs the app's test suite before a promotion onto production
	 *
	 * @return void
	 */
	public function __construct(
		private readonly VersionRecordStore $store,
		private readonly ReleaseTestGate $testGate,
	) {
	}//end __construct()

	/**
	 * The uuid of the version the source promotes to.
	 *
	 * @param array<string,mixed> $source Source ApplicationVersion object data
	 *
	 * @return string The target version's uuid
	 *
	 * @throws NoPromoteTargetException When the source has no `promotesTo`
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-59
	 */
	public function targetOf(array $source): string {
		$target = $source['promotesTo'] ?? null;
		if (is_string($target) === false || $target === '') {
			throw new NoPromoteTargetException(
				message: 'Source ApplicationVersion has no promotesTo target.'
			);
		}

		return $target;
	}//end targetOf()

	/**
	 * Run the app's test suite when the target is the application's production version.
	 *
	 * @param array<string,mixed> $source Source ApplicationVersion object data
	 * @param string $targetUuid Target version uuid
	 * @param ReleaseOverride|null $override An owner's "release anyway", when asked for
	 *
	 * @return void
	 *
	 * @throws RuntimeException When the application of the promoted version cannot be read
	 * @throws \OCA\Buildiq\Exception\ReleaseTestsFailedException When the target is production and the suite fails
	 * @throws \OCA\Buildiq\Exception\ReleaseOverrideRefusedException When the override is not an owner's or has no reason
	 *
	 * @spec openspec/specs/app-release-test-gate/spec.md#requirement-release-waits-for-a-green-suite-req-bqrt-004
	 */
	public function guard(array $source, string $targetUuid, ?ReleaseOverride $override): void {
		$applicationUuid = (string)($source['application'] ?? '');
		$application = [];
		if ($applicationUuid !== '') {
			$application = $this->store->loadApplication(uuid: $applicationUuid);
		}

		if ($application === []) {
			throw new RuntimeException(
				message: sprintf('Application %s of the promoted version could not be read; the promotion was not run.', $applicationUuid)
			);
		}

		if ((string)($application['productionVersion'] ?? '') !== $targetUuid) {
			return;
		}

		$this->testGate->guard(
			application: $application + ['id' => $applicationUuid],
			version: $source,
			trigger: ReleaseTestGate::TRIGGER_PROMOTION,
			override: $override
		);
	}//end guard()
}//end class
