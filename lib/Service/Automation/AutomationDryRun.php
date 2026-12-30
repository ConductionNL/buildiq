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
use OCA\Buildiq\Kernel\Values\DryRunSubject;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Dry-run evaluation of one automation.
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
	 * @param DryRunSubject $subject The automation and the uuid it was loaded by.
	 * @param mixed         $payload The payload to evaluate, an object.
	 *
	 * @return JSONResponse The outcome, or a 422 envelope.
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 */
	public function evaluate(DryRunSubject $subject, mixed $payload): JSONResponse {
		if (is_array($payload) === false) {
			return $this->refusal(code: 'invalid_payload', detail: 'payload must be an object');
		}

		$run = $this->preview(subject: $subject, payload: $payload);
		if ($run === null) {
			return $this->refusal(code: 'dry_run_failed', detail: 'Dry-run evaluation failed');
		}

		$data                  = self::outcomeFields(outcome: $run['outcome']);
		$data['durationMs']    = $run['durationMs'];
		$data['approvalState'] = $this->approvalState(automation: $subject->automation);

		return new JSONResponse(data: $data, statusCode: Http::STATUS_OK);
	}//end evaluate()

	/**
	 * Compile the dry-run rule and preview it against the payload, timing the preview.
	 *
	 * @param DryRunSubject       $subject The automation and the uuid it was loaded by.
	 * @param array<string,mixed> $payload The payload to evaluate.
	 *
	 * @return array{outcome: array<string,mixed>, durationMs: int}|null Null when the executor failed; the failure is logged.
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 */
	private function preview(DryRunSubject $subject, array $payload): ?array {
		$rule      = $this->compiler->compileDryRunRule(automation: $subject->automation);
		$startedAt = microtime(true);

		try {
			$outcome = $this->executor->preview([$rule], $payload);
		} catch (Throwable $e) {
			$this->logger->error('Buildiq: automation dry-run failed for ' . $subject->uuid . ': ' . $e->getMessage());
			return null;
		}

		return ['outcome' => $outcome, 'durationMs' => (int)round((microtime(true) - $startedAt) * 1000.0)];
	}//end preview()

	/**
	 * The answer's fields that come from the executor's preview outcome.
	 *
	 * @param array<string,mixed> $outcome The executor's preview outcome.
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 */
	private static function outcomeFields(array $outcome): array {
		return [
			'conditionMatched' => (count($outcome['triggeredRules']) > 0),
			'actions'          => ($outcome['triggeredRules'][0]['actions_executed'] ?? []),
			'errors'           => $outcome['errors'],
		];
	}//end outcomeFields()

	/**
	 * The automation's approval state, read from its provenance.
	 *
	 * @param array<string,mixed> $automation The automation.
	 *
	 * @return string One of `none|pending|approved|rejected`.
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 */
	private function approvalState(array $automation): string {
		$provenance = [];
		if (is_array($automation['provenance'] ?? null) === true) {
			$provenance = $automation['provenance'];
		}

		return $this->compiler->approvalState(automation: $automation, provenance: $provenance);
	}//end approvalState()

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
