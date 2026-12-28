<?php

/**
 * Buildiq DeletionScope
 *
 * What an application teardown removes beyond the application wrapper.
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
 * @spec openspec/specs/application-detail-ui/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Kernel\Values;

/**
 * What deleting an application removes.
 *
 * KeepData removes the app wrapper (versions, routes, the Application) and
 * preserves the per-version registers and the data in them. WithData also
 * removes those registers, every object stored in them and the schemas they
 * owned; the caller must opt in to it.
 *
 * @spec openspec/specs/application-detail-ui/spec.md
 */
enum DeletionScope {

	case KeepData;

	case WithData;
}//end enum
