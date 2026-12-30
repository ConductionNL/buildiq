<?php

/**
 * Automation Dry Run
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * Evaluates an automation through the rules engine with dryRun on: no side effect, no compiled artifact touched (REQ-AUTD-007).
 *
 * @category Service
 * @package  OCA\Buildiq\Service\Automation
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

namespace OCA\Buildiq\Service\Automation;

use OCA\Buildiq\Kernel\Contracts\AutomationCompilerServiceInterface;
use OCA\Buildiq\Kernel\Contracts\ConditionActionExecutorInterface;
use OCA\Buildiq\Service\AgentPlanStore;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Dry-run evaluation of one automation.
 *
 * @SuppressWarnings(PHPMD.StaticAccess) AgentPlanStore::asArray() is a pure coercion with no state to inject.
 *
 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
 */
final class AutomationDryRun {
	/**
	 * Constructor.
	 *
	 * @param AutomationCompilerServiceInterface $compiler The compiler, for the dry-run rule and approval state.
	 * @param ConditionActionExecutorInterface   $executor The rules engine executor.
	 * @param LoggerInterface                    $logger   PSR logger.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 */
	public function __construct(
		private readonly AutomationCompilerServiceInterface $compiler,
		private readonly ConditionActionExecutorInterface $executor,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Evaluate the automation against a payload.
	 *
	 * @param array<string,mixed> $automation The automation; its `id` or `uuid` names it in the log line.
	 * @param mixed               $payload    The payload to evaluate, an object.
	 *
	 * @return JSONResponse The outcome, or a 422 envelope.
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 */
	public function evaluate(array $automation, mixed $payload): JSONResponse {
		if (is_array($payload) === false) {
			return $this->refusal(code: 'invalid_payload', detail: 'payload must be an object');
		}

		$rule      = $this->compiler->compileDryRunRule(automation: $automation);
		$startedAt = microtime(true);

		try {
			$outcome = $this->executor->preview([$rule], $payload);
		} catch (Throwable $e) {
			$this->logger->error('Buildiq: automation dry-run failed for ' . ($automation['id'] ?? $automation['uuid'] ?? '') . ': ' . $e->getMessage());
			return $this->refusal(code: 'dry_run_failed', detail: 'Dry-run evaluation failed');
		}

		$outcome['durationMs'] = (int)round((microtime(true) - $startedAt) * 1000.0);
		return $this->answer(automation: $automation, outcome: $outcome);
	}//end evaluate()

	/**
	 * The 200 answer for an evaluated dry run.
	 *
	 * @param array<string,mixed> $automation The automation.
	 * @param array<string,mixed> $outcome    The executor's preview plus `durationMs`.
	 *
	 * @return JSONResponse
	 */
	private function answer(array $automation, array $outcome): JSONResponse {
		$provenance = AgentPlanStore::asArray($automation['provenance'] ?? null);

		return new JSONResponse(
			data: [
				'conditionMatched' => (count($outcome['triggeredRules']) > 0),
				'actions'          => ($outcome['triggeredRules'][0]['actions_executed'] ?? []),
				'errors'           => $outcome['errors'],
				'durationMs'       => $outcome['durationMs'],
				'approvalState'    => $this->compiler->approvalState(automation: $automation, provenance: $provenance),
			],
			statusCode: Http::STATUS_OK
		);
	}//end answer()

	/**
	 * A 422 envelope.
	 *
	 * @param string $code   Error code.
	 * @param string $detail Detail text.
	 *
	 * @return JSONResponse
	 */
	private function refusal(string $code, string $detail): JSONResponse {
		return new JSONResponse(data: ['error' => $code, 'detail' => $detail], statusCode: Http::STATUS_UNPROCESSABLE_ENTITY);
	}//end refusal()
}//end class
