<?php

/**
 * Buildiq RuleExecutionLogWriter
 *
 * Writes the RuleExecutionLog audit record of a rule-set run (AVG art. 22),
 * masking PII fields in the logged input when the run asks for it. It was
 * part of RuleEngineService and moved out unchanged so the engine only
 * evaluates.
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
 *
 * @spec openspec/changes/archive/2026-06-14-business-rules-engine/tasks.md#5.3
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Kernel\Contracts\RuleEngineServiceInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Persists RuleExecutionLog records.
 */
class RuleExecutionLogWriter {

	/**
	 * Maximum recursion depth of {@see maskPii()} (defence-in-depth against a
	 * deeply-nested payload; primary bound is the controller's payload cap).
	 */
	private const MAX_MASK_DEPTH = 64;

	/**
	 * Fields masked in RuleExecutionLog input when masking is enabled.
	 *
	 * @var array<int,string>
	 */
	private const PII_FIELDS = ['bsn', 'ssn', 'email', 'phone', 'iban'];

	/**
	 * Constructor.
	 *
	 * @param ObjectServiceInterface $objectService OpenRegister object service.
	 * @param IUserSession $userSession Current user session.
	 * @param LoggerInterface $logger PSR logger.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ObjectServiceInterface $objectService,
		private readonly IUserSession $userSession,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * Persist a RuleExecutionLog audit record.
	 *
	 * @param array{ruleSetSlug:string,version:string,payload:array<string,mixed>,maskPii:bool,callerApp:string,dryRun:bool} $run The run:
	 *        the RuleSet slug and version, the raw input payload, whether to mask PII in the log,
	 *        the app that asked (empty for the API), and whether it was a dry run.
	 * @param array{result:array<string,mixed>,triggeredRules:array<int,mixed>,executionTime:int,errors:array<int,string>} $outcome The answer.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-06-14-business-rules-engine/tasks.md#5.3
	 */
	public function persist(array $run, array $outcome): void {
		$log = $this->logRecord(run: $run, outcome: $outcome);

		try {
			$this->objectService->saveObject(object: $log, options: self::logTarget());
		} catch (Throwable $e) {
			// A failed audit write must not abort the evaluation response, but
			// it is a compliance gap — log at error so ops alerting catches it.
			$this->logger->error(
				'Buildiq: failed to persist RuleExecutionLog',
				['ruleSet' => $run['ruleSetSlug'], 'exception' => $e->getMessage()]
			);
		}

	}//end persist()

	/**
	 * Where RuleExecutionLog records are saved.
	 *
	 * @return ObjectSaveOptions The register and schema of the execution log.
	 *
	 * @spec openspec/changes/archive/2026-06-14-business-rules-engine/tasks.md#5.3
	 */
	private static function logTarget(): ObjectSaveOptions {
		return new ObjectSaveOptions(
			target: new ObjectFindTarget(
				register: RuleEngineServiceInterface::REGISTER_SLUG,
				schema: RuleEngineServiceInterface::EXECUTION_LOG_SCHEMA
			)
		);
	}//end logTarget()

	/**
	 * The RuleExecutionLog record of a run.
	 *
	 * @param array{ruleSetSlug:string,version:string,payload:array<string,mixed>,maskPii:bool,callerApp:string,dryRun:bool} $run     The run.
	 * @param array{result:array<string,mixed>,triggeredRules:array<int,mixed>,executionTime:int,errors:array<int,string>} $outcome The answer.
	 *
	 * @return array<string,mixed>
	 */
	private function logRecord(array $run, array $outcome): array {
		$log = [
			'ruleSetId' => $run['ruleSetSlug'],
			'ruleSetVersion' => $run['version'],
			'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
			'triggerContext' => 'api',
			'inputPayload' => $this->loggedInput(run: $run),
			...self::outcomeFields(outcome: $outcome),
			'userId' => ($this->userSession->getUser()?->getUID() ?? ''),
			'dryRun' => $run['dryRun'],
			'archived' => false,
		];

		return $this->withCallerApp(log: $log, callerApp: $run['callerApp']);
	}//end logRecord()

	/**
	 * The log fields that come from the evaluation outcome.
	 *
	 * @param array{result:array<string,mixed>,triggeredRules:array<int,mixed>,executionTime:int,errors:array<int,string>} $outcome The answer.
	 *
	 * @return array<string,mixed>
	 */
	private static function outcomeFields(array $outcome): array {
		return [
			'outputResult' => $outcome['result'],
			'triggeredRules' => array_map('strval', $outcome['triggeredRules']),
			'executionDurationMs' => $outcome['executionTime'],
			'errors' => $outcome['errors'],
		];
	}//end outcomeFields()

	/**
	 * The input payload as logged: masked when the run asks for it.
	 *
	 * @param array{payload:array<string,mixed>,maskPii:bool} $run The run.
	 *
	 * @return array<string,mixed>
	 */
	private function loggedInput(array $run): array {
		if ($run['maskPii'] === true) {
			return $this->maskPii(payload: $run['payload']);
		}

		return $run['payload'];
	}//end loggedInput()

	/**
	 * Tag the log with the app that asked, so an auditor sees which app used which rule set version (REQ-BQRX-002).
	 *
	 * @param array<string,mixed> $log       The log record.
	 * @param string              $callerApp The asking app, empty for the API.
	 *
	 * @return array<string,mixed>
	 */
	private function withCallerApp(array $log, string $callerApp): array {
		if ($callerApp === '') {
			return $log;
		}

		$log['triggerContext'] = 'app';
		$log['callerApp'] = $callerApp;

		return $log;
	}//end withCallerApp()

	/**
	 * Recursively mask configured PII fields in a payload.
	 *
	 * @param array<string,mixed> $payload The payload to mask.
	 * @param int $depth Current recursion depth (guards against a deeply-nested payload).
	 *
	 * @return array<string,mixed> A masked copy.
	 */
	private function maskPii(array $payload, int $depth = 0): array {
		// Defence-in-depth: a payload nested beyond the cap is redacted wholesale
		// rather than recursed into, so a pathological structure cannot exhaust
		// the stack while building the audit record.
		if ($depth >= self::MAX_MASK_DEPTH) {
			return ['***' => '***'];
		}

		$masked = [];
		foreach ($payload as $key => $value) {
			if (is_array($value) === true) {
				$masked[$key] = $this->maskPii(payload: $value, depth: ($depth + 1));
				continue;
			}

			if (in_array(strtolower((string)$key), self::PII_FIELDS, true) === true) {
				$masked[$key] = '***';
				continue;
			}

			$masked[$key] = $value;
		}

		return $masked;
	}//end maskPii()
}//end class
