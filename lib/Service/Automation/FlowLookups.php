<?php

/**
 * Buildiq Flow Lookups
 *
 * What the compiler looked up for one automation before the flow builder runs.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service\Automation
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service\Automation;

/**
 * The lookups a flow build needs: sub-flow targets, the code step entry and the trigger schema.
 */
final class FlowLookups {

	/**
	 * Constructor.
	 *
	 * @param array<string, array<string, mixed>> $subFlowTargets    The named automations, by uuid.
	 * @param array<string, mixed>|null           $codeNodeEntry     The catalogue's entry for the code step, or null.
	 * @param array<string, mixed>|null           $schemaProperties  The trigger schema's properties, or null.
	 */
	public function __construct(
		public readonly array $subFlowTargets=[],
		public readonly ?array $codeNodeEntry=null,
		public readonly ?array $schemaProperties=null,
	) {
	}//end __construct()
}//end class
