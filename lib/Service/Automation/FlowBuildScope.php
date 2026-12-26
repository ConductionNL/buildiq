<?php

/**
 * Buildiq Flow Build Scope
 *
 * What one flow build passes between its steps: the automation, its app version and the node builders.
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
 * The inputs shared by the action-node builders of one flow.
 */
final class FlowBuildScope {

	/**
	 * Constructor.
	 *
	 * @param CompileInput                        $input    The automation.
	 * @param string                              $register The app version's register slug.
	 * @param array<int, string>                  $schemas  The app version's schema slugs.
	 * @param array<string, array<string, mixed>> $ruleSets The rule sets the rule-decision steps name.
	 * @param AiStepNodes                         $aiSteps  The AI step node builder.
	 */
	public function __construct(
		public readonly CompileInput $input,
		public readonly string $register,
		public readonly array $schemas,
		public readonly array $ruleSets,
		public readonly AiStepNodes $aiSteps,
	) {
	}//end __construct()
}//end class
