<?php

/**
 * Buildiq MergeUnitForms
 *
 * The shapes a three-way version merge compares: canonical forms, items keyed
 * by id, the keys of three maps in order, and a schema split into its
 * properties and the rest.
 *
 * @category Service
 * @package  OCA\Buildiq\Service\Branch
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-24-lifecycle-git-branches/specs/app-version-branches/spec.md#requirement-a-maker-merges-a-branch-and-picks-a-side-per-conflict-req-bqgb-003
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service\Branch;

/**
 * Pure helpers for VersionMergeService: nothing here keeps state.
 *
 * @spec openspec/changes/archive/2026-11-24-lifecycle-git-branches/specs/app-version-branches/spec.md#requirement-a-maker-merges-a-branch-and-picks-a-side-per-conflict-req-bqgb-003
 */
final class MergeUnitForms {

	/**
	 * The three states of a merge, in the order their units are compared.
	 */
	public const SIDES = ['base', 'source', 'target'];

	/**
	 * A unit's canonical form on each side.
	 *
	 * @param string                            $key   The unit's key in the maps.
	 * @param array<string,array<string,mixed>> $sides The base, source and target maps.
	 *
	 * @return array<string,string> Side => canonical form.
	 *
	 * @spec openspec/changes/archive/2026-11-24-lifecycle-git-branches/specs/app-version-branches/spec.md#requirement-a-maker-merges-a-branch-and-picks-a-side-per-conflict-req-bqgb-003
	 */
	public function formsOf(string $key, array $sides): array {
		$forms = [];
		foreach (self::SIDES as $side) {
			$forms[$side] = $this->canonical(present: array_key_exists($key, $sides[$side]), value: ($sides[$side][$key] ?? null));
		}

		return $forms;
	}//end formsOf()

	/**
	 * A value's canonical form, or a marker for "absent".
	 *
	 * The same form `ApplicationVersionService::canonicaliseManifest()` gives:
	 * object keys sorted at every depth, list order kept.
	 *
	 * @param bool  $present Whether the unit exists on this side.
	 * @param mixed $value   Its value.
	 *
	 * @return string The canonical JSON, or `absent`.
	 *
	 * @spec openspec/changes/archive/2026-11-24-lifecycle-git-branches/specs/app-version-branches/spec.md#requirement-a-maker-merges-a-branch-and-picks-a-side-per-conflict-req-bqgb-003
	 */
	public function canonical(bool $present, mixed $value): string {
		if ($present === false) {
			return 'absent';
		}

		return (string)json_encode(
			$this->sorted(value: $value),
			JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);
	}//end canonical()

	/**
	 * A list of items keyed by their `id`; an item without one keeps its position as key.
	 *
	 * @param mixed $list The list.
	 *
	 * @return array<string,mixed> The items by id.
	 *
	 * @spec openspec/changes/archive/2026-11-24-lifecycle-git-branches/specs/app-version-branches/spec.md#requirement-a-maker-merges-a-branch-and-picks-a-side-per-conflict-req-bqgb-003
	 */
	public function byId(mixed $list): array {
		if (is_array($list) === false) {
			return [];
		}

		$keyed = [];
		foreach ($list as $position => $item) {
			$id = '#' . $position;
			if (is_array($item) === true && is_scalar($item['id'] ?? null) === true) {
				$id = (string)$item['id'];
			}

			$keyed[$id] = $item;
		}

		return $keyed;
	}//end byId()

	/**
	 * Every key of the target, then the source, then the base map, once.
	 *
	 * @param array<string,array<string|int,mixed>> $sides The base, source and target maps.
	 *
	 * @return array<int,string|int> The keys in that order.
	 *
	 * @spec openspec/changes/archive/2026-11-24-lifecycle-git-branches/specs/app-version-branches/spec.md#requirement-a-maker-merges-a-branch-and-picks-a-side-per-conflict-req-bqgb-003
	 */
	public function orderedKeys(array $sides): array {
		return array_values(
			array_unique(
				array_merge(array_keys($sides['target']), array_keys($sides['source']), array_keys($sides['base'])),
				SORT_REGULAR
			)
		);
	}//end orderedKeys()

	/**
	 * A schema split into its properties and the rest, or null when the side has no such schema.
	 *
	 * @param array<string,mixed> $schemas The side's schemas by slug.
	 * @param string              $slug    The schema slug.
	 *
	 * @return array{meta: array<string,mixed>, properties: array<string,mixed>}|null The split schema.
	 *
	 * @spec openspec/changes/archive/2026-11-24-lifecycle-git-branches/specs/app-version-branches/spec.md#requirement-a-maker-merges-a-branch-and-picks-a-side-per-conflict-req-bqgb-003
	 */
	public function splitSchema(array $schemas, string $slug): ?array {
		if (array_key_exists($slug, $schemas) === false || is_array($schemas[$slug]) === false) {
			return null;
		}

		$schema = $schemas[$slug];
		$properties = [];
		if (is_array($schema['properties'] ?? null) === true) {
			$properties = $schema['properties'];
		}

		unset($schema['properties']);
		return ['meta' => $schema, 'properties' => $properties];
	}//end splitSchema()

	/**
	 * The two unit maps of one schema on every side: the schema minus its
	 * properties under the slug, and each property under `<slug>.<name>`.
	 *
	 * @param string                                                                     $slug  The schema slug.
	 * @param array<string,array{meta: array<string,mixed>, properties: array<string,mixed>}> $split The split schema per side.
	 *
	 * @return array{meta: array<string,array<string,mixed>>, qualified: array<string,array<string,mixed>>} The maps.
	 *
	 * @spec openspec/changes/archive/2026-11-24-lifecycle-git-branches/specs/app-version-branches/spec.md#requirement-a-maker-merges-a-branch-and-picks-a-side-per-conflict-req-bqgb-003
	 */
	public function schemaSides(string $slug, array $split): array {
		$meta = [];
		$qualified = [];
		foreach (self::SIDES as $side) {
			$meta[$side] = [$slug => $split[$side]['meta']];
			$qualified[$side] = [];
			foreach ($split[$side]['properties'] as $name => $definition) {
				$qualified[$side][$slug . '.' . $name] = $definition;
			}
		}

		return ['meta' => $meta, 'qualified' => $qualified];
	}//end schemaSides()

	/**
	 * Sort object keys at every depth, keeping list order.
	 *
	 * @param mixed $value The value.
	 *
	 * @return mixed The value with sorted keys.
	 */
	private function sorted(mixed $value): mixed {
		if (is_array($value) === false) {
			return $value;
		}

		if (array_is_list($value) === false) {
			ksort($value);
		}

		return array_map(fn (mixed $item): mixed => $this->sorted(value: $item), $value);
	}//end sorted()
}//end class
