<?php

/**
 * Buildiq Admin Bypass
 *
 * Whether a Nextcloud administrator passes a role check without holding a role.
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

/**
 * An administrator either passes a role check or has to hold a role like anyone else.
 *
 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
 */
enum AdminBypass {
	case Allowed;
	case Denied;
}
