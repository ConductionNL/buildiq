<?php

/**
 * Buildiq AppOverrideDeltaValidator
 *
 * Pure (stateless) validation of a fleet-app manifest delta before it is
 * persisted by AppOverrideService (design D4). Two checks:
 *   - validateDeltaShape(): the body is a keyed delta — a plain object whose
 *     page/widget entries carry ids, whose `$op` values are the known deletion
 *     marker, and whose `__order` value is an array/object of ids.
 *   - wouldBlankApp(): the delta, applied over an EMPTY base, resolves to a
 *     manifest with no renderable pages or menu (an app-blanking delta), which
 *     would brick the per-instance-shared app for every user.
 *
 * Split out of AppOverrideService so the persistence surface stays small and
 * the validation grammar (which mirrors the nextcloud-vue mergeManifestDelta
 * contract) has one home.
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
 * @spec openspec/changes/openbuild-inline-edit-persistence/specs/app-override-persistence/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

/**
 * Stateless validator for fleet-app manifest deltas (design D4).
 *
 * @spec openspec/changes/openbuild-inline-edit-persistence/specs/app-override-persistence/spec.md
 */
class AppOverrideDeltaValidator {
	/**
	 * The known per-entry deletion marker recognised by mergeManifestDelta.
	 */
	private const REMOVE_MARKER = 'remove';

	/**
	 * The keyed lists whose object entries must carry their merge key.
	 *
	 * The merger also merges `queryPresets` and `sideColumn` by `id`, but a
	 * delta for those may carry key-less entries on purpose: the merge then
	 * replaces the list whole. Only these lists keep the stricter rule.
	 *
	 * @var array<string, string>
	 */
	private const ENTRY_KEYED_LISTS = [
		'pages' => 'id',
		'widgets' => 'id',
		'menu' => 'id',
		'children' => 'id',
		'defaultSavedViews' => 'slug',
	];

	/**
	 * Validate that a body is a well-formed keyed manifest delta.
	 *
	 * Returns a (possibly empty) list of human-readable violation strings.
	 * An empty list means the delta passed validation. The checks mirror the
	 * nextcloud-vue delta contract: the body must be a plain object;
	 * page/widget entries must carry ids; `$op` values must be the known
	 * deletion marker; `__order` must be an array (list of ids) or an object
	 * of id-keyed orderings.
	 *
	 * @param array<array-key, mixed> $delta The candidate delta body (may arrive list-shaped from a bad PUT).
	 *
	 * @return array<int, string> A list of violations; empty when the delta is valid.
	 *
	 * @spec openspec/changes/openbuild-inline-edit-persistence/specs/app-override-persistence/spec.md
	 */
	public function validateDeltaShape(array $delta): array {
		$violations = [];

		// A keyed delta is a plain (associative or empty) object. A list-shaped
		// payload at the top level is a whole-manifest POST mistake, not a delta.
		if ($delta !== [] && array_is_list($delta) === true) {
			$violations[] = 'delta must be a plain object, not a list';
			return $violations;
		}

		$this->collectDeltaViolations(node: $delta, path: '$', violations: $violations);

		return $violations;
	}//end validateDeltaShape()

	/**
	 * Detect a delta that, applied over an EMPTY base, resolves to a manifest
	 * with no renderable pages and no menu (an "app-blanking" delta).
	 *
	 * Buildiq cannot fully merge the delta over the real base (it lacks the
	 * fleet base — design D2), but it CAN detect the obvious self-blanking
	 * cases on write: a delta whose only page/menu effect is removals, or one
	 * that explicitly sets `pages`/`menu` to empty. Such a delta would brick
	 * the app for every user of the instance (it is shared), so the write is
	 * refused with 422 (design D4).
	 *
	 * Conservative by design: returns true ONLY for deltas that demonstrably
	 * leave nothing renderable; a delta that adds or keeps at least one page or
	 * menu entry passes.
	 *
	 * @param array<string, mixed> $delta The candidate delta body.
	 *
	 * @return bool True when the delta resolves (over an empty base) to no pages/menu.
	 *
	 * @spec openspec/changes/openbuild-inline-edit-persistence/specs/app-override-persistence/spec.md
	 */
	public function wouldBlankApp(array $delta): bool {
		// An empty delta is a no-op (the bundled manifest passes through), so it
		// never blanks the app.
		if ($delta === []) {
			return false;
		}

		// If the delta touches neither pages nor menu, it cannot blank them
		// (whatever the base had survives) — not a blanking delta.
		$touchesPages = array_key_exists('pages', $delta);
		$touchesMenu = array_key_exists('menu', $delta);
		if ($touchesPages === false && $touchesMenu === false) {
			return false;
		}

		// Over an empty base, an untouched branch contributes nothing. The app
		// is blanked iff neither touched branch leaves anything renderable.
		return $this->leavesSomethingRenderable(delta: $delta) === false;
	}//end wouldBlankApp()

	/**
	 * Whether the delta's pages or menu branch keeps at least one renderable entry.
	 *
	 * @param array<string,mixed> $delta The override delta.
	 *
	 * @return bool
	 */
	private function leavesSomethingRenderable(array $delta): bool {
		return $this->branchHasRenderableEntries(node: ($delta['pages'] ?? null)) === true
			|| $this->branchHasRenderableEntries(node: ($delta['menu'] ?? null)) === true;
	}//end leavesSomethingRenderable()

	/**
	 * Recursively collect delta-shape violations from a node.
	 *
	 * @param mixed $node The current node.
	 * @param string $path The JSON-path-ish breadcrumb for messages.
	 * @param array<int,string> $violations Accumulator (by reference).
	 *
	 * @return void
	 */
	private function collectDeltaViolations(mixed $node, string $path, array &$violations): void {
		if (is_array($node) === false) {
			return;
		}

		foreach ($node as $key => $value) {
			$this->checkDeltaKey(key: (string)$key, value: $value, path: $path, violations: $violations);
		}

	}//end collectDeltaViolations()

	/**
	 * Validate a single key/value pair inside a delta node.
	 *
	 * Dispatches on the key: `$op` must be the known marker, `__order` must be
	 * an array, a list value is validated as a page/widget entry list, and a
	 * nested object is recursed into.
	 *
	 * @param string $key The current key.
	 * @param mixed $value The value at that key.
	 * @param string $path The breadcrumb for messages.
	 * @param array<int,string> $violations Accumulator (by reference).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-30-delta-validation-checks-keyed-lists-only/tasks.md#task-1
	 */
	private function checkDeltaKey(string $key, mixed $value, string $path, array &$violations): void {
		// `$op` markers must be the known deletion marker.
		if ($key === '$op') {
			array_push($violations, ...self::markerViolations(value: $value, path: $path));
			return;
		}

		// `__order` must be an array (list of ids) or an object of id orderings.
		if ($key === '__order') {
			array_push($violations, ...self::orderViolations(value: $value, path: $path));
			return;
		}

		if (is_array($value) === false) {
			return;
		}

		if (array_is_list($value) === true) {
			// Only the keyed arrays (pages, widgets, menu, children by `id`,
			// defaultSavedViews by `slug`) merge entry by entry, so only their
			// entries need the key. Every other list (a widget's columns, a
			// dashboard's layout, ...) is replaced whole by the merge and is a
			// plain value: its entries carry no merge key. Requiring one refused
			// every dashboard widget added in buildiq edit mode with a 422.
			$keyField = (self::ENTRY_KEYED_LISTS[$key] ?? null);
			if ($keyField !== null) {
				$this->validateEntryList(list: $value, path: $path . '.' . $key, keyField: $keyField, violations: $violations);
			}

			return;
		}

		// Recurse into nested plain objects.
		$this->collectDeltaViolations(node: $value, path: $path . '.' . $key, violations: $violations);

	}//end checkDeltaKey()

	/**
	 * The violation of a `$op` marker other than the deletion marker, if any.
	 *
	 * @param mixed  $value The marker.
	 * @param string $path  The breadcrumb for messages.
	 *
	 * @return array<int,string> None, or the one violation.
	 */
	private static function markerViolations(mixed $value, string $path): array {
		if ($value === self::REMOVE_MARKER) {
			return [];
		}

		$shown = 'non-scalar';
		if (is_scalar($value) === true) {
			$shown = (string)$value;
		}

		return [$path . '.$op has unknown marker "' . $shown . '" (only "' . self::REMOVE_MARKER . '" is supported)'];
	}//end markerViolations()

	/**
	 * The violation of an `__order` that is not an array, if any.
	 *
	 * @param mixed  $value The ordering.
	 * @param string $path  The breadcrumb for messages.
	 *
	 * @return array<int,string> None, or the one violation.
	 */
	private static function orderViolations(mixed $value, string $path): array {
		if (is_array($value) === true) {
			return [];
		}

		return [$path . '.__order must be an array or object of ids'];
	}//end orderViolations()

	/**
	 * Validate a keyed list of entries inside a delta.
	 *
	 * Each object entry must carry its merge key (`id`, or `slug` for
	 * defaultSavedViews) unless it is itself a pure deletion marker
	 * (`{ "$op": "remove" }`). Scalar entries are tolerated (e.g. a bare id in
	 * an `__order` list, handled elsewhere).
	 *
	 * @param array<int,mixed> $list The list of entries.
	 * @param string $path The breadcrumb for messages.
	 * @param string $keyField The field that identifies an entry of this list.
	 * @param array<int,string> $violations Accumulator (by reference).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-30-delta-validation-checks-keyed-lists-only/tasks.md#task-1
	 */
	private function validateEntryList(array $list, string $path, string $keyField, array &$violations): void {
		foreach ($list as $index => $entry) {
			if (is_array($entry) === false) {
				// A non-object entry in a keyed list is not a page/widget entry — skip.
				continue;
			}

			// A pure deletion marker needs no id.
			if (($entry['$op'] ?? null) === self::REMOVE_MARKER) {
				$this->collectDeltaViolations(node: $entry, path: $path . '[' . $index . ']', violations: $violations);
				continue;
			}

			if ($this->lacksId(entry: $entry, keyField: $keyField) === true) {
				$violations[] = $path . '[' . $index . '] entry is missing a string "' . $keyField . '" (page/widget entries must carry ids for keyed merge)';
			}

			$this->collectDeltaViolations(node: $entry, path: $path . '[' . $index . ']', violations: $violations);
		}//end foreach

	}//end validateEntryList()

	/**
	 * Whether an entry has no non-empty string under its key field.
	 *
	 * @param array<int|string, mixed> $entry    The list entry.
	 * @param string                   $keyField The field that identifies an entry of this list.
	 *
	 * @return bool
	 */
	private function lacksId(array $entry, string $keyField): bool {
		$id = ($entry[$keyField] ?? null);

		return is_string($id) === false || $id === '';
	}//end lacksId()

	/**
	 * Determine whether a delta branch (e.g. `pages` or `menu`) contributes at
	 * least one renderable entry over an empty base.
	 *
	 * A branch is renderable when it is a non-empty list (or object) carrying
	 * at least one entry that is NOT a pure deletion marker, or any non-empty
	 * scalar. An explicit empty array / null / all-removals branch is not.
	 *
	 * @param mixed $node The branch value from the delta.
	 *
	 * @return bool True when the branch leaves at least one renderable entry.
	 */
	private function branchHasRenderableEntries(mixed $node): bool {
		if (is_array($node) === false) {
			// A non-empty scalar (unusual for pages/menu) counts as "something"; null does not.
			return $node !== null;
		}

		foreach ($node as $key => $entry) {
			if ($this->entryRenders(key: $key, entry: $entry) === true) {
				return true;
			}
		}

		return false;
	}//end branchHasRenderableEntries()

	/**
	 * Whether one branch entry leaves something renderable.
	 *
	 * @param int|string $key   The entry key; `__order` is structural.
	 * @param mixed      $entry The entry; a removal marker contributes nothing.
	 *
	 * @return bool True when the entry renders.
	 */
	private function entryRenders(int|string $key, mixed $entry): bool {
		if ($key === '__order') {
			return false;
		}

		return (is_array($entry) === true && ($entry['$op'] ?? null) === self::REMOVE_MARKER) === false;
	}//end entryRenders()
}//end class
