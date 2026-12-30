<?php

/**
 * Buildiq Promotion Cycle Guard
 *
 * Refuses a `promotesTo` link that would close a promotion cycle, on a new
 * version and on an update of an existing one.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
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

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Kernel\Contracts\ApplicationVersionServiceInterface;

/**
 * Checks a version's promotion target for cycles before it is saved.
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-14
 */
final class PromotionCycleGuard {
	/**
	 * Constructor.
	 *
	 * @param ApplicationVersionServiceInterface $versionService Runs the cycle check.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ApplicationVersionServiceInterface $versionService,
	) {
	}//end __construct()

	/**
	 * Refuse a new version whose promotesTo target closes a promotion cycle.
	 *
	 * @param array<string,mixed> $payload The create payload.
	 *
	 * @return void
	 *
	 * @throws \RuntimeException When the target closes a cycle.
	 */
	public function guardCreate(array $payload): void {
		$promotesTo = (string)($payload['promotesTo'] ?? '');
		if ($promotesTo !== '') {
			// Cycle guard requires a uuid; for a brand-new row use a stable
			// placeholder string that cannot occur in OR's actual UUID space.
			$this->versionService->guardNoCycle(
				currentUuid: '__pending_create__',
				proposedTargetUuid: $promotesTo
			);
		}
	}//end guardCreate()

	/**
	 * Refuse a promotesTo target that would close a promotion cycle.
	 *
	 * @param string $currentUuid        The current version uuid.
	 * @param mixed  $proposedPromotesTo The proposed promotesTo value.
	 *
	 * @return void
	 *
	 * @throws \RuntimeException When the target closes a cycle.
	 */
	public function guardUpdate(string $currentUuid, mixed $proposedPromotesTo): void {
		if (is_string($proposedPromotesTo) === false) {
			return;
		}

		$cycleTarget = $proposedPromotesTo;
		if ($cycleTarget === '') {
			$cycleTarget = null;
		}

		$this->versionService->guardNoCycle(
			currentUuid: $currentUuid,
			proposedTargetUuid: $cycleTarget
		);
	}//end guardUpdate()
}//end class
