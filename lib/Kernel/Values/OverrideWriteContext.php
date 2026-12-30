<?php

/**
 * Buildiq OverrideWriteContext
 *
 * Whose authority an app override is written under.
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
 * @spec openspec/specs/app-override-persistence/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Kernel\Values;

/**
 * The authority an app override is written under.
 *
 * Session writes apply the signed-in user's OpenRegister RBAC. System writes
 * bypass OR RBAC and multitenancy: the migration repair step runs as the
 * Anonymous system user and cannot satisfy the Application schema's
 * create:[admin] guard.
 *
 * @spec openspec/specs/app-override-persistence/spec.md
 */
enum OverrideWriteContext {

	case Session;

	case System;
}//end enum
