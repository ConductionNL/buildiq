<?php

/**
 * Buildiq Copilot Assist Prompt
 *
 * The prompt text the builder assist sends to the model.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service\Copilot
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service\Copilot;

/**
 * Builds the assist prompt for one target and mode, and its repair prompt. It holds no state.
 *
 * @spec openspec/specs/ai-builder-assist/spec.md
 */
final class CopilotAssistPrompt {

	/**
	 * The prompt label of each list of names.
	 *
	 * @var array<string, string>
	 */
	private const NAME_LABELS = [
		'columns' => 'Decision table input columns',
		'paths' => 'Payload paths',
		'triggerSchema' => 'Trigger schema',
		'targetSchema' => 'Target schema',
		'properties' => 'Properties of the target schema',
	];

	/**
	 * Build the prompt for one target and mode.
	 *
	 * @param array{target: string, mode: string, request: string, current: string} $ask   The target, mode, request and current value.
	 * @param array<string, string[]>                                                $names The names the prompt may carry.
	 *
	 * @return string
	 *
	 * @spec openspec/specs/ai-builder-assist/spec.md#requirement-the-assist-proposes-a-checked-value-req-bqch-002
	 * @spec openspec/specs/ai-builder-assist/spec.md#requirement-the-assist-explains-the-current-value-req-bqch-003
	 */
	public function build(array $ask, array $names): string {
		$lines = [
			'You help a maker in a no-code app builder fill in one field.',
			$this->targetGrammar(target: $ask['target']),
			...$this->nameLines(names: $names),
		];

		if (trim($ask['current']) !== '') {
			array_push($lines, 'Current value:', $ask['current']);
		}

		array_push($lines, ...$this->instructionLines(ask: $ask));

		return implode("\n", $lines);
	}//end build()

	/**
	 * The prompt lines that list the names the answer may use.
	 *
	 * @param array<string, string[]> $names The names the prompt may carry.
	 *
	 * @return list<string>
	 */
	private function nameLines(array $names): array {
		$lines = [];
		foreach (self::NAME_LABELS as $key => $label) {
			if (($names[$key] ?? []) !== []) {
				$lines[] = $label . ': ' . implode(', ', $names[$key]);
			}
		}

		return $lines;
	}//end nameLines()

	/**
	 * The closing prompt lines: what to explain, or what the maker asks and the answer's shape.
	 *
	 * @param array{target: string, mode: string, request: string, current: string} $ask The ask.
	 *
	 * @return list<string>
	 */
	private function instructionLines(array $ask): array {
		if ($ask['mode'] === 'explain') {
			return [
				'Explain in one or two plain sentences what the current value does. Do not propose a new value.',
				'Answer with only a JSON object: {"explanation": "..."}',
			];
		}

		return [
			'The maker asks:',
			$ask['request'],
			'Answer with only a JSON object: {"value": <the value>, "explanation": "<one line saying what it does>"}',
		];
	}//end instructionLines()

	/**
	 * What a value for the target must look like.
	 *
	 * @param string $target The editor field.
	 *
	 * @return string
	 */
	private function targetGrammar(string $target): string {
		return match ($target) {
			'feel-condition' => 'The field is a FEEL condition, given as a string. Allowed: comparisons == != < > <= >=, '
				. 'ranges 5..10, lists in (1, 2), and, or, not, is null, is not null, arithmetic + - * /, numbers, '
				. 'single-quoted strings, true, false, null and dot paths such as applicant.age. No function calls.',
			'decision-rule' => 'The field is one decision table row, given as '
				. '{"conditions": {<input column>: <cell>}, "decision": "<decision>"}. Use only the input columns listed. '
				. 'A cell is -, a comparison such as >= 18, a range 18..65, a list in (\'NL\', \'BE\') or a literal. Never a single =.',
			'field-mapping' => 'The field is a field mapping, given as a JSON object whose keys are properties of the target schema '
				. 'and whose values are payload paths or literals. Use only the properties listed.',
			default => 'The field is a webhook payload template, given as a JSON object or array.',
		};
	}//end targetGrammar()

	/**
	 * The repair prompt: the original prompt, the refused answer and why.
	 *
	 * @param string                                 $prompt  The original prompt.
	 * @param array{previous: string, error: string} $refusal The refused answer and the checker's message.
	 *
	 * @return string
	 *
	 * @spec openspec/specs/ai-builder-assist/spec.md#requirement-the-assist-proposes-a-checked-value-req-bqch-002
	 */
	public function repair(string $prompt, array $refusal): string {
		return $prompt . "\n\nYour previous answer was refused.\nPrevious answer:\n" . $refusal['previous']
			. "\nWhy: " . $refusal['error'] . "\nAnswer again with only the JSON object.";
	}//end repair()
}//end class
