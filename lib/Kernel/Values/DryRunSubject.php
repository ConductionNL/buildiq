<?php

/**
 * Buildiq DryRunSubject
 *
 * The automation a dry run evaluates, and the uuid the route named it by.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Kernel\Values
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
 */

declare(strict_types=1);

namespace OCA\Buildiq\Kernel\Values;

/**
 * An automation and the uuid it was loaded by.
 *
 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
 */
final class DryRunSubject {
	/**
	 * Constructor.
	 *
	 * @param string              $uuid       The uuid the route named the automation by.
	 * @param array<string,mixed> $automation The automation object.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 */
	public function __construct(
		public readonly string $uuid,
		public readonly array $automation,
	) {
	}//end __construct()
}//end class
