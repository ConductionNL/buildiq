<?php

/**
 * Evaluate a live form's calculations and blocking check again on save.
 *
 * What a person's browser computed while they filled in the form is never
 * trusted: before the record is stored, every calculated field is evaluated
 * again with the record's own values and overwritten, and a blocking
 * eligibility check that fails refuses the save with its explanation
 * (REQ-BQLV-005). These evaluations are not previews, so they are logged.
 *
 * A calculation or check that cannot be evaluated refuses the save: storing
 * the browser's value instead would be exactly the hole this closes.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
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
 * @link https://buildiq.nl
 *
 * @spec openspec/changes/archive/2026-11-24-forms-live-values-and-checks/specs/form-live-values/spec.md#requirement-the-server-recomputes-before-a-save-req-bqlv-005
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Kernel\Contracts\FormLiveBindingIndexInterface;
use OCA\Buildiq\Kernel\Contracts\FormLiveValuesRecomputerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Recomputes calculated fields and enforces blocking checks for a save.
 *
 * @psalm-import-type LiveBinding from FormLiveBindingIndexInterface
 * @phpstan-import-type LiveBinding from FormLiveBindingIndexInterface
 */
class FormLiveValuesRecomputer implements FormLiveValuesRecomputerInterface {

	/**
	 * What a person is told when an eligibility check cannot be evaluated.
	 */
	private const CHECK_FAILED = 'The conditions of this form could not be checked, so the record was not saved.';

	/**
	 * Constructor.
	 *
	 * @param RuleEngineService $engine The rule engine
	 * @param LoggerInterface $logger PSR logger
	 *
	 * @return void
	 */
	public function __construct(
		private readonly RuleEngineService $engine,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Recompute an object's calculated fields and run its blocking checks.
	 *
	 * @param array<string,mixed> $object The object data being saved
	 * @param list<LiveBinding> $bindings The live forms writing here
	 *
	 * @return array{changes:array<string,mixed>,refusal:array{code:string,message:string}|null}
	 *
	 * @spec openspec/changes/archive/2026-11-24-forms-live-values-and-checks/specs/form-live-values/spec.md#requirement-the-server-recomputes-before-a-save-req-bqlv-005
	 */
	#[\Override]
	public function recompute(array $object, array $bindings): array {
		$changes = [];
		foreach ($bindings as $binding) {
			$calculated = $this->calculate(object: $object, calculations: $binding['calculate']);
			if ($calculated['refusal'] !== null) {
				return $calculated;
			}

			$changes = array_replace($changes, $calculated['changes']);
			$refusal = $this->eligibilityRefusal(values: array_merge($object, $changes), check: $binding['eligibility']);
			if ($refusal !== null) {
				return $refusal;
			}
		}

		return ['changes' => $changes, 'refusal' => null];
	}//end recompute()

	/**
	 * Work out one binding's calculated fields from the object's own inputs.
	 *
	 * @param array<string,mixed>     $object       The object data being saved
	 * @param array<int,array<mixed>> $calculations The binding's `calculate` entries
	 *
	 * @return array{changes:array<string,mixed>,refusal:array{code:string,message:string}|null}
	 */
	private function calculate(array $object, array $calculations): array {
		$changes = [];
		foreach ($calculations as $calc) {
			$payload = array_intersect_key($object, array_flip($calc['inputs']));
			$result = $this->evaluate(ruleSet: $calc['ruleSet'], payload: $payload);
			if ($result === null) {
				return $this->refuse(
					code: 'buildiq.form_live.calculation_failed',
					message: 'The value of ' . $calc['field'] . ' could not be worked out, so the record was not saved.'
				);
			}

			$changes[$calc['field']] = ($result[$calc['output']] ?? null);
		}

		return ['changes' => $changes, 'refusal' => null];
	}//end calculate()

	/**
	 * The refusal of a binding's eligibility check, or null when it passes or there is none.
	 *
	 * @param array<string,mixed> $values The object with its calculated fields
	 * @param mixed               $check  The binding's `eligibility` entry
	 *
	 * @return array{changes:array<string,mixed>,refusal:array{code:string,message:string}}|null
	 */
	private function eligibilityRefusal(array $values, mixed $check): ?array {
		if (is_array($check) === false) {
			return null;
		}

		$result = $this->evaluate(ruleSet: (string)$check['ruleSet'], payload: $values);
		if ($result === null) {
			return $this->refuse(code: 'buildiq.form_live.check_failed', message: self::CHECK_FAILED);
		}

		if (self::passes(result: $result, check: $check) === true) {
			return null;
		}

		return $this->refuse(code: 'buildiq.form_live.not_eligible', message: self::explanationOf(result: $result, check: $check));
	}//end eligibilityRefusal()

	/**
	 * Whether the check's output equals the value its `passWhen` names.
	 *
	 * @param array<string,mixed> $result The check's result
	 * @param array<string,mixed> $check  The binding's `eligibility` entry
	 *
	 * @return bool
	 */
	private static function passes(array $result, array $check): bool {
		$passWhen = (array)($check['passWhen'] ?? []);
		return (string)($result[(string)($passWhen['output'] ?? '')] ?? '') === (string)($passWhen['equals'] ?? '');
	}//end passes()

	/**
	 * What a person is told when the check does not pass: the rule set's own
	 * explanation, else a plain sentence.
	 *
	 * @param array<string,mixed> $result The check's result
	 * @param array<string,mixed> $check  The binding's `eligibility` entry
	 *
	 * @return string
	 */
	private static function explanationOf(array $result, array $check): string {
		$explanation = ($result[(string)($check['explainWith'] ?? '')] ?? '');
		if (is_string($explanation) === false || $explanation === '') {
			return 'The conditions of this form are not met.';
		}

		return $explanation;
	}//end explanationOf()

	/**
	 * Evaluate a rule set, logged; null when it cannot be evaluated.
	 *
	 * @param string $ruleSet The rule set slug
	 * @param array<string,mixed> $payload The values it reads
	 *
	 * @return array<string,mixed>|null
	 */
	private function evaluate(string $ruleSet, array $payload): ?array {
		try {
			$outcome = $this->engine->evaluate(
				ruleSetSlug: $ruleSet,
				payload: $payload,
				version: null,
				dryRun: false,
				maskPii: true,
				preview: false
			);
		} catch (Throwable $e) {
			$this->logger->warning(
				'Buildiq: a live form rule set could not be evaluated on save.',
				['ruleSet' => $ruleSet, 'exception' => $e->getMessage()]
			);
			return null;
		}

		if ($outcome['errors'] !== []) {
			$this->logger->warning(
				'Buildiq: a live form rule set reported errors on save.',
				['ruleSet' => $ruleSet, 'errors' => $outcome['errors']]
			);
			return null;
		}

		return $outcome['result'];
	}//end evaluate()

	/**
	 * A refusal outcome.
	 *
	 * @param string $code The error code
	 * @param string $message What the person is told
	 *
	 * @return array{changes:array<string,mixed>,refusal:array{code:string,message:string}}
	 */
	private function refuse(string $code, string $message): array {
		return ['changes' => [], 'refusal' => ['code' => $code, 'message' => $message]];
	}//end refuse()
}//end class
