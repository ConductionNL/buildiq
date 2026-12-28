<?php

/**
 * Buildiq EvaluationMode
 *
 * How far one rule-set evaluation may act.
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
 * @spec openspec/changes/archive/2026-06-14-business-rules-engine/tasks.md#5.1
 */

declare(strict_types=1);

namespace OCA\Buildiq\Kernel\Values;

/**
 * Whether an evaluation acts, only reports what it would do, or is a live form preview.
 *
 * @spec openspec/changes/archive/2026-06-14-business-rules-engine/tasks.md#5.1
 */
enum EvaluationMode: string {
	// The rules run and their side-effecting actions take effect.
	case Live = 'live';

	// Side-effecting actions are suppressed; the run is still logged.
	case DryRun = 'dry-run';

	// A live preview for a form being filled in: no side-effecting action and no execution log
	// entry (REQ-BQLV-004). A preview answer is never trusted for a save.
	case Preview = 'preview';
}//end enum
