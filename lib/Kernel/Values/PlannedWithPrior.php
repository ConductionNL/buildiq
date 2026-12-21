<?php

/**
 * Buildiq PlannedWithPrior
 *
 * The rows a compile plans for one kind of declaration, with the rows the
 * previous compile recorded for it, so one value reconciles the two.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Kernel\Values
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-07-11-automation-designer/tasks.md#2.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Kernel\Values;

/**
 * Planned rows next to the prior provenance rows.
 *
 * @spec openspec/changes/archive/2026-07-11-automation-designer/tasks.md#2.2
 */
final class PlannedWithPrior {

	/**
	 * Constructor.
	 *
	 * @param array<int,mixed> $planned Rows the plan declares now.
	 * @param array<int,mixed> $prior   Rows the prior provenance recorded.
	 *
	 * @return void
	 */
	public function __construct(
		public readonly array $planned,
		public readonly array $prior,
	) {
	}//end __construct()
}//end class
