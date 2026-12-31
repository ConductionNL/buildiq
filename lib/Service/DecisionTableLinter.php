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
		$conditions  = array_map(static fn (mixed $rule): array => (array)($rule['conditions'] ?? []), array_values(($table['rules'] ?? [])));
		$overlapping = array_values(
			array_filter(
				self::pairs(count: count($conditions)),
				fn (array $pair): bool => $this->rulesOverlap(a: $conditions[$pair[0]], b: $conditions[$pair[1]])
			)
		);
		$shadowed = [];
		if (in_array((string)($table['hitPolicy'] ?? 'first'), ['first', 'rule-order'], true) === true) {
			$shadowed = array_filter($overlapping, fn (array $pair): bool => $this->subsumes(a: $conditions[$pair[0]], b: $conditions[$pair[1]]));
		}

		return self::report(overlapping: $overlapping, shadowed: $shadowed);

	}//end issues()

	/**
	 * The overlap and unreachable messages for the overlapping and the shadowed rule pairs.
	 *
	 * @param array<int, array{0: int, 1: int}> $overlapping The pairs of rules that overlap.
	 * @param array<int, array{0: int, 1: int}> $shadowed    The pairs whose later rule the earlier one shadows.
	 *
	 * @return array{overlaps:array<int,string>,unreachable:array<int,string>}
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-012-visual-editor-feedback-overlap-and-completeness-detection
	 */
	private static function report(array $overlapping, array $shadowed): array {
		$unreachable = array_map(
			static fn (array $pair): string => 'Rule ' . $pair[1] . ' is unreachable — shadowed by rule ' . $pair[0] . '.',
			$shadowed
		);

		return [
			'overlaps' => array_map(static fn (array $pair): string => 'Rules ' . $pair[0] . ' and ' . $pair[1] . ' overlap.', $overlapping),
			'unreachable' => array_values(array_unique($unreachable)),
		];
	}//end report()

	/**
	 * Every pair of rule indexes, each earlier index with every later one, in order.
	 *
	 * @param int $count The number of rules.
	 *
	 * @return array<int, array{0: int, 1: int}> The pairs.
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-012-visual-editor-feedback-overlap-and-completeness-detection
	 */
	private static function pairs(int $count): array {
		$pairs = [];
		for ($i = 0; $i < $count; $i++) {
			for ($j = ($i + 1); $j < $count; $j++) {
				$pairs[] = [$i, $j];
			}
		}

		return $pairs;
	}//end pairs()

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
