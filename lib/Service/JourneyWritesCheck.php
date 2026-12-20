<?php

/**
 * Journey Writes Check
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Judges every `writes[]` entry of a journey before it is saved
 * (journey-designer, ADR-085 §6). `writes[]` is the field of a journey that
 * creates objects, so an invalid mapping found at submit time is found by a
 * citizen. Each write goes through FormDestinationCheck, which hands it to
 * OpenRegister's form destination validator: the validator the submit path
 * runs, so the designer cannot judge a mapping differently (decision 179).
 *
 * A `{ "$write": "<as>" }` value points at an earlier write of the same
 * submit. It must name a write made before it, and it is judged with the
 * placeholder id the submit path puts in its place, so a reference to an
 * organisation written one write earlier validates as the uuid it will be.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/journey-designer/specs/journey-designer/spec.md#requirement-write-mappings-must-be-validated-against-the-target-schema-at-author-time
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Kernel\Contracts\JourneyWritesCheckInterface;

/**
 * Every finding on a journey's writes, each tagged with its step and write.
 *
 * @spec openspec/changes/journey-designer/specs/journey-designer/spec.md#requirement-write-mappings-must-be-validated-against-the-target-schema-at-author-time
 */
class JourneyWritesCheck implements JourneyWritesCheckInterface {

	/**
	 * The id OpenRegister's submit path puts in place of a `{ "$write": "<as>" }` value before it validates.
	 *
	 * @var string
	 */
	public const PENDING_ID = '00000000-0000-4000-8000-000000000000';

	/**
	 * Finding code: a reference names no write made before it (OpenRegister's code for the same refusal).
	 *
	 * @var string
	 */
	public const WRITE_UNKNOWN = 'write-unknown';

	/**
	 * Finding code: a step's `writes` is not a list of writes.
	 *
	 * @var string
	 */
	public const WRITES_INVALID = 'writes-invalid';

	/**
	 * Finding code: a write's `forEach` is not the key of an answer (forms-multi-product-request REQ-BQMP-001).
	 *
	 * @var string
	 */
	public const FOREACH_INVALID = 'write-foreach-invalid';

	/**
	 * Finding code: `targetBy` or `targets` on a write that does not repeat (REQ-BQMP-002).
	 *
	 * @var string
	 */
	public const TARGETS_WITHOUT_FOREACH = 'write-targets-without-foreach';

	/**
	 * Finding code: `targets` without the item field that picks one (REQ-BQMP-002).
	 *
	 * @var string
	 */
	public const TARGET_BY_MISSING = 'write-target-by-missing';

	/**
	 * Finding code: a product's target names no register and schema (REQ-BQMP-002).
	 *
	 * @var string
	 */
	public const TARGET_INVALID = 'write-target-invalid';

	/**
	 * The message of a product whose target lacks a register or a schema, after the product.
	 */
	private const NEEDS_TARGET = ': the target needs a register and a schema.';

	/**
	 * Finding code: a bundle write that repeats; a bundle is written once (REQ-BQMP-003).
	 *
	 * @var string
	 */
	public const BUNDLE_REPEATS = 'write-bundle-repeats';

	/**
	 * Constructor.
	 *
	 * @param FormDestinationCheck $destinations Hands each write to OpenRegister's validator.
	 *
	 * @spec openspec/changes/journey-designer/specs/journey-designer/spec.md#requirement-write-mappings-must-be-validated-against-the-target-schema-at-author-time
	 */
	public function __construct(
		private readonly FormDestinationCheck $destinations,
	) {
	}//end __construct()

	/**
	 * Every finding on the journey's writes; empty when every destination accepts its mapping.
	 *
	 * @param array<string, mixed> $journey The journey: `steps[]`, each with optional `writes[]`, and `audience`.
	 *
	 * @return array<int, array<string, mixed>> The findings, each with `step` and `write` added.
	 *
	 * @spec openspec/changes/journey-designer/specs/journey-designer/spec.md#requirement-write-mappings-must-be-validated-against-the-target-schema-at-author-time
	 */
	#[\Override]
	public function findings(array $journey): array {
		$context = ['options' => $this->optionsOf(journey: $journey), 'made' => []];
		$out     = [];
		foreach ($this->writeEntries(journey: $journey) as $entry) {
			if ($entry['write'] === null) {
				$out[] = [
					'step'     => $entry['step'],
					'write'    => '',
					'property' => '',
					'code'     => self::WRITES_INVALID,
					'message'  => 'The writes of a step have to be a list of writes.',
				];
				continue;
			}

			foreach ($this->writeFindings(entry: $entry, context: $context) as $finding) {
				$out[] = ['step' => $entry['step'], 'write' => $entry['as']] + $finding;
			}

			$context['made'][$entry['as']] = true;
		}

		return $out;
	}//end findings()

	/**
	 * Every write of the journey in step order, each with its step and its `as`;
	 * a step whose writes are not a list gives one entry with a null write.
	 *
	 * @param array<string, mixed> $journey The journey.
	 *
	 * @return list<array{step: string, as: string, write: array<string, mixed>|null}>
	 *
	 * @spec openspec/changes/journey-designer/specs/journey-designer/spec.md#requirement-write-mappings-must-be-validated-against-the-target-schema-at-author-time
	 */
	private function writeEntries(array $journey): array {
		$entries = [];
		$index   = 0;
		foreach ($this->stepsOf(journey: $journey) as $step) {
			$stepEntries = $this->stepEntries(step: $step, index: $index);
			$index      += count(array_filter($stepEntries, static fn (array $entry): bool => $entry['write'] !== null));
			array_push($entries, ...$stepEntries);
		}

		return $entries;
	}//end writeEntries()

	/**
	 * The writes of one step; a write without `as` is named after its place in the journey.
	 *
	 * @param array<string, mixed> $step  The step.
	 * @param int                  $index The place in the journey of the step's first write.
	 *
	 * @return list<array{step: string, as: string, write: array<string, mixed>|null}>
	 *
	 * @spec openspec/changes/journey-designer/specs/journey-designer/spec.md#requirement-write-mappings-must-be-validated-against-the-target-schema-at-author-time
	 */
	private function stepEntries(array $step, int $index): array {
		$stepId = (string)($step['id'] ?? '');
		$writes = ($step['writes'] ?? []);
		if (is_array($writes) === false || array_is_list($writes) === false) {
			return [['step' => $stepId, 'as' => '', 'write' => null]];
		}

		$entries = [];
		foreach ($writes as $write) {
			if (is_array($write) === false) {
				$write = [];
			}

			$entries[] = ['step' => $stepId, 'as' => (string)($write['as'] ?? ('write' . $index)), 'write' => $write];
			$index++;
		}

		return $entries;
	}//end stepEntries()

	/**
	 * The findings on one write: placeholder refusals, repeat refusals and what the destination finds.
	 *
	 * @param array{step: string, as: string, write: array<string, mixed>} $entry   The write.
	 * @param array{options: array<string, string>, made: array<string, true>} $context The validator options and the writes made before this one.
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @spec openspec/changes/journey-designer/specs/journey-designer/spec.md#requirement-write-mappings-must-be-validated-against-the-target-schema-at-author-time
	 */
	private function writeFindings(array $entry, array $context): array {
		$write   = $entry['write'];
		$mapping = [];
		if (is_array($write['mapping'] ?? null) === true) {
			$mapping = $write['mapping'];
		}

		[$mapping, $refusals] = $this->withPlaceholders(mapping: $mapping, made: $context['made']);

		return array_merge(
			$refusals,
			$this->repeatRefusals(write: $write),
			$this->destinationFindings(write: $write, mapping: $mapping, options: $context['options'])
		);
	}//end writeFindings()

	/**
	 * What OpenRegister's validator finds on the write's mapping: against the
	 * write's own destination, or, for a write that repeats with `targets`,
	 * against the schema of every product, each finding naming its product.
	 *
	 * @param array<string, mixed> $write   The write.
	 * @param array<string, mixed> $mapping The mapping, with placeholders.
	 * @param array<string, string> $options The validator options.
	 *
	 * @return array<int, array<string, mixed>> The findings.
	 *
	 * @spec openspec/changes/archive/2026-11-24-forms-multi-product-request/specs/journey-designer/spec.md#requirement-each-item-goes-to-its-products-target-req-bqmp-002
	 */
	private function destinationFindings(array $write, array $mapping, array $options): array {
		$targets = $write['targets'] ?? null;
		$input = ['mapping' => $mapping, 'options' => $options];
		if (is_array($targets) === false || array_is_list($targets) === true) {
			return $this->checkAgainst(destination: $write, input: $input);
		}

		$out = [];
		foreach ($targets as $product => $target) {
			if (self::isCompleteTarget(target: $target) === false) {
				$out[] = ['product' => (string)$product, 'property' => '', 'code' => self::TARGET_INVALID, 'message' => $product . self::NEEDS_TARGET];
				continue;
			}

			$out = array_merge($out, self::forProduct(product: (string)$product, findings: $this->checkAgainst(destination: $target, input: $input)));
		}

		return $out;
	}//end destinationFindings()

	/**
	 * What OpenRegister's validator finds on the mapping against one destination.
	 *
	 * @param array<string, mixed>                       $destination The register and schema to check against.
	 * @param array{mapping: array<string, mixed>, options: array<string, string>} $input The mapping and the validator options.
	 *
	 * @return array<int, array<string, mixed>> The findings.
	 */
	private function checkAgainst(array $destination, array $input): array {
		return $this->destinations->check(
			register: (string)($destination['register'] ?? ''),
			schema: (string)($destination['schema'] ?? ''),
			mapping: $input['mapping'],
			options: $input['options']
		);
	}//end checkAgainst()

	/**
	 * Whether a product's target names both a register and a schema.
	 *
	 * @param mixed $target The product's target.
	 *
	 * @return bool
	 */
	private static function isCompleteTarget(mixed $target): bool {
		return is_array($target) === true && (string)($target['register'] ?? '') !== '' && (string)($target['schema'] ?? '') !== '';
	}//end isCompleteTarget()

	/**
	 * The validator's findings for one product, each naming the product.
	 *
	 * @param string                           $product  The product.
	 * @param array<int, array<string, mixed>> $findings The validator's findings.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function forProduct(string $product, array $findings): array {
		$out = [];
		foreach ($findings as $finding) {
			$finding['message'] = sprintf('%s: %s', $product, (string)($finding['message'] ?? ''));
			$out[] = ['product' => $product] + $finding;
		}

		return $out;
	}//end forProduct()

	/**
	 * The refusals on a write's repeat settings: `forEach` names an answer, `targetBy`
	 * and `targets` only on a write that repeats and only together, and a bundle is
	 * written once.
	 *
	 * Whether the `forEach` answer is a list asked before the write, and whether every
	 * product value has a target, is checked in the designer, which has the forms.
	 *
	 * @param array<string, mixed> $write The write.
	 *
	 * @return array<int, array<string, string>> The refusals.
	 *
	 * @spec openspec/changes/archive/2026-11-24-forms-multi-product-request/specs/journey-designer/spec.md#requirement-a-write-can-repeat-per-list-item-req-bqmp-001
	 */
	private function repeatRefusals(array $write): array {
		$refusals = [];
		$forEach  = $write['forEach'] ?? null;
		$repeats  = is_string($forEach) === true && trim($forEach) !== '';
		if ($forEach !== null && $repeats === false) {
			$refusals[] = ['property' => '', 'code' => self::FOREACH_INVALID, 'message' => 'A repeating write has to name the list answer it repeats over.'];
		}

		$refusals = array_merge($refusals, self::targetRefusals(write: $write, repeats: $repeats));

		if (($write['bundle'] ?? false) === true && $repeats === true) {
			$refusals[] = ['property' => '', 'code' => self::BUNDLE_REPEATS, 'message' => 'A bundle is written once; it cannot repeat over a list.'];
		}

		return $refusals;
	}//end repeatRefusals()

	/**
	 * The refusals on a write's `targets` and `targetBy`: only on a write that
	 * repeats, and `targets` needs a `targetBy`.
	 *
	 * @param array<string, mixed> $write   The write.
	 * @param bool                 $repeats Whether the write repeats over a list answer.
	 *
	 * @return array<int, array<string, string>> The refusals.
	 *
	 * @spec openspec/changes/archive/2026-11-24-forms-multi-product-request/specs/journey-designer/spec.md#requirement-a-write-can-repeat-per-list-item-req-bqmp-001
	 */
	private static function targetRefusals(array $write, bool $repeats): array {
		$refusals   = [];
		$hasTargets = isset($write['targets']) === true || isset($write['targetBy']) === true;
		if ($hasTargets === true && $repeats === false) {
			$refusals[] = [
				'property' => '',
				'code'     => self::TARGETS_WITHOUT_FOREACH,
				'message'  => 'Only a write that repeats over a list can send each item to its own target.',
			];
		}

		if (isset($write['targets']) === true && trim((string)($write['targetBy'] ?? '')) === '') {
			$refusals[] = [
				'property' => '',
				'code'     => self::TARGET_BY_MISSING,
				'message'  => 'Name the item field that picks the target, usually the product.',
			];
		}

		return $refusals;
	}//end targetRefusals()

	/**
	 * The mapping with each `{ "$write": "<as>" }` fixed value replaced by the placeholder id,
	 * and a refusal for each that names no earlier write.
	 *
	 * @param array<string, mixed> $mapping The mapping.
	 * @param array<string, true>  $made    The writes made before this one, by `as`.
	 *
	 * @return array{0: array<string, mixed>, 1: array<int, array<string, string>>} The mapping and the refusals.
	 */
	private function withPlaceholders(array $mapping, array $made): array {
		$fixed = $mapping['fixed'] ?? null;
		if (is_array($fixed) === false) {
			return [$mapping, []];
		}

		$refusals = [];
		foreach ($fixed as $property => $value) {
			if (is_array($value) === false || count($value) !== 1 || is_string($value['$write'] ?? null) === false) {
				continue;
			}

			if (isset($made[$value['$write']]) === false) {
				$refusals[] = [
					'property' => (string)$property,
					'code'     => self::WRITE_UNKNOWN,
					'message'  => sprintf('Write "%s" is referenced before it is made.', $value['$write']),
				];
			}

			$fixed[$property] = self::PENDING_ID;
		}

		$mapping['fixed'] = $fixed;

		return [$mapping, $refusals];
	}//end withPlaceholders()

	/**
	 * The journey's steps that are objects.
	 *
	 * @param array<string, mixed> $journey The journey.
	 *
	 * @return array<int, array<string, mixed>> The steps.
	 */
	private function stepsOf(array $journey): array {
		$steps = $journey['steps'] ?? [];
		if (is_array($steps) === false) {
			return [];
		}

		return array_values(array_filter($steps, 'is_array'));
	}//end stepsOf()

	/**
	 * The validator options: the audience when the journey is not internal.
	 *
	 * @param array<string, mixed> $journey The journey.
	 *
	 * @return array<string, string> The options.
	 */
	private function optionsOf(array $journey): array {
		$audience = (string)($journey['audience'] ?? '');
		if (in_array($audience, ['public', 'authenticated'], true) === true) {
			return ['audience' => $audience];
		}

		return [];
	}//end optionsOf()
}//end class
