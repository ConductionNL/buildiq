<?php

/**
 * Buildiq CopilotAnswerChecker
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service\Copilot
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service\Copilot;

use InvalidArgumentException;
use OCA\Buildiq\Service\FeelCellCondition;
use OCA\Buildiq\Service\FeelParser;
use Throwable;

/**
 * Checks a copilot answer: it must be a JSON object with an explanation, and
 * a written value must fit the grammar of the construct it is for.
 *
 * @spec openspec/specs/ai-builder-assist/spec.md
 */
class CopilotAnswerChecker {

	/**
	 * Constructor.
	 *
	 * @param FeelParser $feelParser The server FEEL grammar.
	 * @param FeelCellCondition $cellCondition The decision-table cell grammar.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly FeelParser $feelParser,
		private readonly FeelCellCondition $cellCondition,
	) {
	}//end __construct()
	/**
	 * Check one model answer and shape it for the dialog.
	 *
	 * @param array{target: string, mode: string, names?: array<string, string[]>} $ask The editor field, `write` or
	 *        `explain`, and the names the prompt carried.
	 * @param string                                                                $raw The model's text.
	 *
	 * @return array{0: array<string, mixed>|null, 1: string} `[answer|null, checker message]`.
	 *
	 * @spec openspec/specs/ai-builder-assist/spec.md#requirement-the-assist-proposes-a-checked-value-req-bqch-002
	 */
	public function checkAnswer(array $ask, string $raw): array {
		$decoded = $this->decodeObject(text: $raw);
		[$explanation, $error] = $this->explanationOf(decoded: $decoded);
		if ($explanation === null) {
			return [null, $error];
		}

		if ($ask['mode'] === 'explain') {
			return [['mode' => 'explain', 'explanation' => $explanation], ''];
		}

		[$value, $error] = $this->checkValue(ask: $ask, decoded: $decoded);
		if ($error !== '') {
			return [null, $error];
		}

		return [['mode' => 'write', 'value' => $value, 'explanation' => $explanation], ''];
	}//end checkAnswer()

	/**
	 * The written value of a decoded answer, checked against the grammar of the construct it is for.
	 *
	 * @param array{target: string, names?: array<string, string[]>} $ask     The editor field and the names the prompt carried.
	 * @param array<string, mixed>                                   $decoded The decoded answer.
	 *
	 * @return array{0: mixed, 1: string} The value and the error.
	 *
	 * @spec openspec/specs/ai-builder-assist/spec.md#requirement-the-assist-proposes-a-checked-value-req-bqch-002
	 */
	private function checkValue(array $ask, array $decoded): array {
		if (array_key_exists('value', $decoded) === false) {
			return [null, 'The answer has no value.'];
		}

		$names = ($ask['names'] ?? []);
		return match ($ask['target']) {
			'feel-condition' => $this->checkCondition(value: $decoded['value']),
			'decision-rule' => $this->checkDecisionRule(value: $decoded['value'], columns: ($names['columns'] ?? [])),
			'field-mapping' => $this->checkFieldMapping(value: $decoded['value'], properties: ($names['properties'] ?? [])),
			default => $this->checkPayloadTemplate(value: $decoded['value']),
		};
	}//end checkValue()
	/**
	 * The trimmed explanation of a decoded answer, or null and why not.
	 *
	 * @param array<string, mixed>|null $decoded The decoded answer, null when it was not a JSON object.
	 *
	 * @return array{0: string|null, 1: string} The explanation (or null) and the error.
	 */
	private function explanationOf(?array $decoded): array {
		if ($decoded === null) {
			return [null, 'The answer was not a JSON object.'];
		}

		$explanation = $decoded['explanation'] ?? '';
		if (is_string($explanation) === false || trim($explanation) === '') {
			return [null, 'The answer has no explanation.'];
		}

		return [trim($explanation), ''];
	}//end explanationOf()
	/**
	 * Decode a JSON object from the model's text, without code fences.
	 *
	 * @param string $text The model's text.
	 *
	 * @return array<string, mixed>|null
	 */
	private function decodeObject(string $text): ?array {
		$trimmed = trim($text);
		if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/s', $trimmed, $matches) === 1) {
			$trimmed = trim($matches[1]);
		}

		try {
			$decoded = json_decode($trimmed, associative: true, flags: JSON_THROW_ON_ERROR);
		} catch (Throwable $e) {
			return null;
		}

		if (is_array($decoded) === false || array_is_list($decoded) === true) {
			return null;
		}

		return $decoded;
	}//end decodeObject()
	/**
	 * A condition must be a string FeelParser accepts.
	 *
	 * @param mixed $value The proposed value.
	 *
	 * @return array{0: mixed, 1: string}
	 */
	private function checkCondition(mixed $value): array {
		if (is_string($value) === false || trim($value) === '') {
			return [null, 'The condition must be a non-empty string.'];
		}

		try {
			$this->feelParser->parse(expression: trim($value));
		} catch (InvalidArgumentException $e) {
			return [null, 'The condition does not parse: ' . $e->getMessage()];
		}

		return [trim($value), ''];
	}//end checkCondition()
	/**
	 * A row must name only the table's input columns, each cell passing the cell grammar.
	 *
	 * @param mixed    $value   The proposed value.
	 * @param string[] $columns The table's input column names.
	 *
	 * @return array{0: mixed, 1: string}
	 */
	private function checkDecisionRule(mixed $value, array $columns): array {
		if (is_array($value) === false || is_array($value['conditions'] ?? null) === false) {
			return [null, 'The rule must be an object with "conditions" and "decision".'];
		}

		$decision = ($value['decision'] ?? null);
		if (is_scalar($decision) === false || trim((string)$decision) === '') {
			return [null, 'The rule has no decision.'];
		}

		$conditions = [];
		foreach ($value['conditions'] as $column => $cell) {
			$column = (string)$column;
			if (in_array($column, $columns, true) === false) {
				return [null, "The rule uses the column '{$column}', which the table does not have."];
			}

			if ($this->cellCondition->isValid(raw: $cell) === false) {
				return [null, "The cell for '{$column}' is not a valid condition."];
			}

			$conditions[$column] = trim((string)$cell);
		}

		return [['conditions' => $conditions, 'decision' => trim((string)$decision)], ''];
	}//end checkDecisionRule()
	/**
	 * A mapping must be a JSON object whose keys are target schema properties.
	 *
	 * @param mixed    $value      The proposed value.
	 * @param string[] $properties The target schema's property names.
	 *
	 * @return array{0: mixed, 1: string}
	 */
	private function checkFieldMapping(mixed $value, array $properties): array {
		$mapping = $this->jsonValue(value: $value);
		if (is_array($mapping) === false || ($mapping !== [] && array_is_list($mapping) === true)) {
			return [null, 'The field mapping must be a JSON object.'];
		}

		$unknown = array_values(array_diff(array_map('strval', array_keys($mapping)), $properties));
		if ($unknown !== []) {
			return [null, 'The target schema has no property ' . implode(', ', $unknown) . '.'];
		}

		return [$this->pretty(value: $mapping), ''];
	}//end checkFieldMapping()
	/**
	 * A payload template must be JSON: an object or an array.
	 *
	 * @param mixed $value The proposed value.
	 *
	 * @return array{0: mixed, 1: string}
	 */
	private function checkPayloadTemplate(mixed $value): array {
		$template = $this->jsonValue(value: $value);
		if (is_array($template) === false) {
			return [null, 'The payload template must be a JSON object or array.'];
		}

		return [$this->pretty(value: $template), ''];
	}//end checkPayloadTemplate()
	/**
	 * The decoded value: a JSON string is decoded, anything else is kept.
	 *
	 * @param mixed $value The proposed value.
	 *
	 * @return mixed The decoded value, or null when a string is not JSON.
	 */
	private function jsonValue(mixed $value): mixed {
		if (is_string($value) === false) {
			return $value;
		}

		try {
			return json_decode($value, associative: true, flags: JSON_THROW_ON_ERROR);
		} catch (Throwable $e) {
			return null;
		}
	}//end jsonValue()
	/**
	 * The JSON text the editor's textarea takes.
	 *
	 * @param array<mixed> $value A decoded object or list.
	 *
	 * @return string
	 */
	private function pretty(array $value): string {
		if ($value === []) {
			return '{}';
		}

		return (string)json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	}//end pretty()
}//end class
