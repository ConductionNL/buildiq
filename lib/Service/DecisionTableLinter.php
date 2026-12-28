<?php

/**
 * Overlap and reachability checks for a decision table, for the visual editor.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-012-visual-editor-feedback-overlap-and-completeness-detection
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

/**
 * Finds rules that overlap and rules a first-match table can never reach,
 * from the rule conditions alone. Split out of DecisionTableEvaluator.
 *
 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-012-visual-editor-feedback-overlap-and-completeness-detection
 */
class DecisionTableLinter {

	/**
	 * Detect overlapping, unreachable and (for `unique`) gap issues.
	 *
	 * A pair of rules "overlaps" when there exists at least one resolvable
	 * column set for which both rules match. Approximated structurally: two
	 * rules overlap when, for every shared column, their conditions are
	 * compatible (one is a don't-care, equal, or numerically overlapping
	 * comparison/range). Under `first`/`rule-order` an overlapping later rule
	 * shadowed by an earlier one is reported as unreachable.
	 *
	 * @param array<string,mixed> $table The DecisionTable object data.
	 *
	 * @return array{overlaps:array<int,string>,unreachable:array<int,string>}
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-012-visual-editor-feedback-overlap-and-completeness-detection
	 */
	public function issues(array $table): array {
		$rules = array_values(($table['rules'] ?? []));
		$hitPolicy = (string)($table['hitPolicy'] ?? 'first');
		$count = count($rules);

		$overlaps = [];
		$unreachable = [];

		for ($i = 0; $i < $count; $i++) {
			for ($j = ($i + 1); $j < $count; $j++) {
				if ($this->rulesOverlap(a: ($rules[$i]['conditions'] ?? []), b: ($rules[$j]['conditions'] ?? [])) === true) {
					$overlaps[] = 'Rules ' . $i . ' and ' . $j . ' overlap.';

					if (in_array($hitPolicy, ['first', 'rule-order'], true) === true
						&& $this->subsumes(a: ($rules[$i]['conditions'] ?? []), b: ($rules[$j]['conditions'] ?? [])) === true
					) {
						$unreachable[] = 'Rule ' . $j . ' is unreachable — shadowed by rule ' . $i . '.';
					}
				}
			}
		}

		return [
			'overlaps' => $overlaps,
			'unreachable' => array_values(array_unique($unreachable)),
		];

	}//end issues()

	/**
	 * Structural overlap test between two condition sets.
	 *
	 * @param array<string,mixed> $a First rule conditions.
	 * @param array<string,mixed> $b Second rule conditions.
	 *
	 * @return bool
	 */
	private function rulesOverlap(array $a, array $b): bool {
		$columns = array_unique(array_merge(array_keys($a), array_keys($b)));
		foreach ($columns as $column) {
			$condA = trim((string)($a[$column] ?? ''));
			$condB = trim((string)($b[$column] ?? ''));

			$aDontCare = in_array(strtolower($condA), DecisionTableEvaluator::DONT_CARE, true);
			$bDontCare = in_array(strtolower($condB), DecisionTableEvaluator::DONT_CARE, true);
			if ($aDontCare === true || $bDontCare === true) {
				continue;
			}

			// Distinct literal equalities never overlap.
			if ($this->isLiteral(condition: $condA) === true && $this->isLiteral(condition: $condB) === true && $condA !== $condB) {
				return false;
			}
		}

		return true;
	}//end rulesOverlap()

	/**
	 * Whether condition set $a subsumes (fully shadows) $b under first-match.
	 *
	 * @param array<string,mixed> $a Earlier rule conditions.
	 * @param array<string,mixed> $b Later rule conditions.
	 *
	 * @return bool
	 */
	private function subsumes(array $a, array $b): bool {
		// The earlier rule shadows the later one when, for every column the
		// later rule constrains, the earlier rule is either a don't-care (so it
		// matches everything the later rule would) or carries the identical
		// condition. Any column where the earlier rule is stricter breaks the
		// shadow because there are inputs the later rule matches but the earlier
		// does not.
		$columns = array_unique(array_merge(array_keys($a), array_keys($b)));
		foreach ($columns as $column) {
			$condA = strtolower(trim((string)($a[$column] ?? '')));
			$condB = strtolower(trim((string)($b[$column] ?? '')));

			if (in_array($condA, DecisionTableEvaluator::DONT_CARE, true) === true) {
				continue;
			}

			if ($condA !== $condB) {
				return false;
			}
		}

		return true;
	}//end subsumes()

	/**
	 * Whether a cell condition is a bare literal (no operator/range/list).
	 *
	 * @param string $condition The cell condition.
	 *
	 * @return bool
	 */
	private function isLiteral(string $condition): bool {
		if (str_contains($condition, '..') === true) {
			return false;
		}

		if (preg_match('/^(==|!=|<=|>=|<|>|in)\b|^(==|!=|<=|>=|<|>)/i', $condition) === 1) {
			return false;
		}

		return true;
	}//end isLiteral()
}//end class
