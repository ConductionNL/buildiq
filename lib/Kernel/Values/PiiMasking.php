<?php

/**
 * Buildiq PiiMasking
 *
 * Whether the audit log of an evaluation masks personal data.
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
 * Whether the personal data in an evaluation's audit log is masked.
 *
 * @spec openspec/changes/archive/2026-06-14-business-rules-engine/tasks.md#5.1
 */
enum PiiMasking: string {
	// Personal data fields are masked in the audit log.
	case Masked = 'masked';

	// The payload is logged as it came in.
	case Raw = 'raw';
}//end enum
