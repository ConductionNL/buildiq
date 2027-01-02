<?php

/**
 * The plan, prompt, rollback and run-log collaborators the copilot works through.
 *
 * @category Service
 * @package  OCA\Buildiq\Service\Copilot
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service\Copilot;

use OCA\Buildiq\Service\AgentRunLogger;
use OCA\Buildiq\Service\ApplicationDeletionService;

/**
 * Groups the copilot's plan validator, prompt builder, app deletion service and agent run logger.
 */
final readonly class CopilotPlanTools {

	/**
	 * Constructor.
	 *
	 * @param CopilotPlanValidator       $planValidator      Structural plan validator.
	 * @param CopilotPromptBuilder       $promptBuilder      System-prompt builder.
	 * @param ApplicationDeletionService $appDeletionService Compensates a plan-created app on rollback.
	 * @param AgentRunLogger             $agentRunLogger     Persists the transparent AgentRun record for every agent-scoped turn.
	 */
	public function __construct(
		public CopilotPlanValidator $planValidator,
		public CopilotPromptBuilder $promptBuilder,
		public ApplicationDeletionService $appDeletionService,
		public AgentRunLogger $agentRunLogger,
	) {
	}//end __construct()
}//end class
