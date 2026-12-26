<?php

/**
 * Layout Delta Service
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The PHP side of the keyed-delta contract `@conduction/nextcloud-vue` already
 * implements in JavaScript for app overrides: a patch is a map keyed by id, a
 * deletion is `{"$op": "remove"}`, and a reorder is `__order`. There is
 * deliberately no second merge algorithm here. The editor cuts the delta with
 * `diffManifest` in the browser; this applies the same shape on the server, so
 * the two halves cannot drift apart into two subtly different notions of what a
 * patch means.
 *
 * WHY A PATCH AND NOT A COPY
 * --------------------------
 * An override that stored a copy of the layout it extends is correct on the day
 * it is saved and wrong every day after: a fifth tab added to the base never
 * reaches it, and nobody can see that from the override. A patch that names
 * only what it changes inherits everything it did not mention, which is the
 * whole reason a fall-through exists.
 *
 * WHY THE FINGERPRINT IS OVER THE WHOLE BASE
 * -------------------------------------------
 * Checking that every patch still finds its key is not enough. A base can move
 * in ways a key match cannot see: a tab that kept its id and changed its kind,
 * a widget that kept its id and changed what it reads. The fingerprint is over
 * the normalised base, so any of those is drift.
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
 * @spec openspec/changes/screen-overrides-as-a-patch-with-fall-through/specs/screen-override-layers/spec.md (REQ-OBSO-001, REQ-OBSO-002)
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Kernel\Contracts\LayoutDeltaServiceInterface;
use OCA\Buildiq\Support\CanonicalJson;

/**
 * Applies and cuts keyed layout deltas, and fingerprints a base.
 *
 * @spec openspec/changes/screen-overrides-as-a-patch-with-fall-through/specs/screen-override-layers/spec.md (REQ-OBSO-001)
 */
final class LayoutDeltaService implements LayoutDeltaServiceInterface {
	/**
	 * Constructor.
	 *
	 * @param KeyedListMerger $keyedLists The rules for a list whose entries carry an id.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly KeyedListMerger $keyedLists = new KeyedListMerger(),
	) {
	}//end __construct()

	/**
	 * The one deletion marker the contract knows.
	 *
	 * @var string
	 */
	public const REMOVE_MARKER = 'remove';

	/**
	 * The key that carries a reordering.
	 *
	 * @var string
	 */
	public const ORDER_KEY = '__order';

	/**
	 * The properties of a layout whose lists are keyed by entry id rather than
	 * replaced wholesale. Only the lists whose entries CARRY an id: a list keyed
	 * by an id its entries do not have would merge two lists into one long one
	 * and look like a patch that did nothing.
	 *
	 * @var array<int, string>
	 */
	public const KEYED_LISTS = ['tabs', 'widgets'];

	/**
	 * Apply a delta to a base.
	 *
	 * @param array<string, mixed> $base The layout being patched.
	 * @param array<string, mixed> $delta The patch.
	 *
	 * @return array<string, mixed> The result.
	 *
	 * @spec openspec/changes/screen-overrides-as-a-patch-with-fall-through/specs/screen-override-layers/spec.md (REQ-OBSO-001)
	 */
	#[\Override]
	public function merge(array $base, array $delta): array {
		$result = $base;

		foreach (array_diff_key($delta, [self::ORDER_KEY => true]) as $key => $value) {
			$result = $this->withEntry(result: $result, entry: [$key => $value]);
		}

		return $result;
	}//end merge()

	/**
	 * The result with one delta entry applied: a keyed-list patch, a removal, or a merged value.
	 *
	 * @param array<string, mixed> $result The layout so far, which still holds the base value of the entry's key.
	 * @param array<int|string, mixed> $entry The delta entry, as a one-element map of key to value.
	 *
	 * @return array<string, mixed> The layout with the entry applied.
	 */
	private function withEntry(array $result, array $entry): array {
		$key = array_key_first($entry);
		$value = $entry[$key];

		if ($this->isKeyedListPatch(key: $key, value: $value) === true) {
			return $this->withKeyedList(result: $result, entry: $entry);
		}

		if (is_array($value) === true && ($value['$op'] ?? null) === self::REMOVE_MARKER) {
			unset($result[$key]);
			return $result;
		}

		$result[$key] = $this->mergedValue(baseValue: ($result[$key] ?? null), value: $value);
		return $result;
	}//end withEntry()

	/**
	 * The result with one keyed-list patch applied to the list the base holds under its key.
	 *
	 * @param array<string, mixed> $result The layout so far.
	 * @param array<int|string, mixed> $entry The keyed-list patch, as a one-element map of key to patch.
	 *
	 * @return array<string, mixed> The layout with the list patched.
	 */
	private function withKeyedList(array $result, array $entry): array {
		$key = array_key_first($entry);
		$baseList = [];
		if (is_array($result[$key] ?? null) === true) {
			$baseList = $result[$key];
		}

		$result[$key] = $this->keyedLists->apply(
			baseList: $baseList,
			patch: $entry[$key],
			order: $this->keyedLists->orderFor(patch: $entry[$key]),
			deltas: $this
		);

		return $result;
	}//end withKeyedList()

	/**
	 * Whether this key and value are a patch OF a keyed list rather than a
	 * replacement FOR one.
	 *
	 * A LIST is a whole layer handing over its own tabs rather than patching
	 * somebody else's, and it replaces. Running it through the keyed merge would
	 * skip every integer key and silently leave the layer beneath it in place,
	 * which reads as a layout that did nothing.
	 *
	 * @param int|string $key The key being merged.
	 * @param mixed $value The value being merged.
	 *
	 * @return bool True when the keyed-list rules apply.
	 */
	private function isKeyedListPatch(int|string $key, mixed $value): bool {
		if (in_array($key, self::KEYED_LISTS, true) === false || is_array($value) === false) {
			return false;
		}

		return (array_is_list($value) === false);
	}//end isKeyedListPatch()

	/**
	 * What a single key becomes: a recursive merge when both sides are maps, and
	 * the new value otherwise.
	 *
	 * @param mixed $baseValue What the base holds for this key.
	 * @param mixed $value What the delta holds for it.
	 *
	 * @return mixed The merged value.
	 */
	private function mergedValue(mixed $baseValue, mixed $value): mixed {
		if ($this->isMap(value: $value) === true && $this->isMap(value: $baseValue) === true) {
			return $this->merge(base: $baseValue, delta: $value);
		}

		return $value;
	}//end mergedValue()

	/**
	 * Which paths of a delta find nothing in the base.
	 *
	 * Used to say WHICH parts of a withheld override no longer apply. A
	 * maintainer told only that something drifted has to diff two layouts by
	 * hand to find out what.
	 *
	 * @param array<string, mixed> $base The base.
	 * @param array<string, mixed> $delta The patch.
	 *
	 * @return array<int, string> The orphaned paths.
	 *
	 * @spec openspec/changes/screen-overrides-as-a-patch-with-fall-through/specs/screen-override-layers/spec.md (REQ-OBSO-003)
	 */
	#[\Override]
	public function orphanedPaths(array $base, array $delta): array {
		$orphans = [];

		foreach ($delta as $key => $value) {
			if (self::patchesKeyedList(key: $key, value: $value) === false) {
				continue;
			}

			$existing = $this->idsIn(entries: self::entriesAt(base: $base, key: $key));
			foreach ($this->orphansUnder(existing: $existing, patch: $value) as $id) {
				$orphans[] = $key . '.' . $id;
			}
		}

		return $orphans;
	}//end orphanedPaths()

	/**
	 * The base layout's entries under a key, or [] when it has none.
	 *
	 * @param array<string,mixed> $base The base layout.
	 * @param int|string          $key  The keyed list's key.
	 *
	 * @return array<int|string,mixed>
	 */
	private static function entriesAt(array $base, int|string $key): array {
		if (is_array($base[$key] ?? null) === true) {
			return $base[$key];
		}

		return [];
	}//end entriesAt()

	/**
	 * Whether a delta entry patches one of the keyed lists (not the order key), in any shape.
	 *
	 * @param int|string $key   The delta key.
	 * @param mixed      $value The delta value.
	 *
	 * @return bool
	 *
	 * @psalm-assert-if-true array $value
	 */
	private static function patchesKeyedList(int|string $key, mixed $value): bool {
		return $key !== self::ORDER_KEY && in_array($key, self::KEYED_LISTS, true) === true && is_array($value) === true;
	}//end patchesKeyedList()

	/**
	 * The ids the base list carries.
	 *
	 * @param array<int, mixed> $entries The base entries.
	 *
	 * @return array<int, string> The ids.
	 */
	private function idsIn(array $entries): array {
		$ids = [];
		foreach ($entries as $entry) {
			if (is_array($entry) === true && (string)($entry['id'] ?? '') !== '') {
				$ids[] = (string)$entry['id'];
			}
		}

		return $ids;
	}//end idsIn()

	/**
	 * The ids a patch names that the base does not have.
	 *
	 * A patch that ADDS an entry is not an orphan: it names an id the base does
	 * not have on purpose.
	 *
	 * @param array<int, string> $existing The ids the base carries.
	 * @param array<string, mixed> $patch The patch, keyed by entry id.
	 *
	 * @return array<int, string> The orphaned ids.
	 */
	private function orphansUnder(array $existing, array $patch): array {
		$orphans = [];

		foreach ($patch as $id => $entryPatch) {
			if ($id === self::ORDER_KEY || is_string($id) === false) {
				continue;
			}

			if ($this->isAnAddition(patch: $entryPatch) === true) {
				continue;
			}

			if (in_array($id, $existing, true) === false) {
				$orphans[] = $id;
			}
		}

		return $orphans;
	}//end orphansUnder()

	/**
	 * Whether an entry patch adds an entry rather than patching one.
	 *
	 * @param mixed $patch The entry patch.
	 *
	 * @return bool True when it adds.
	 */
	private function isAnAddition(mixed $patch): bool {
		if (is_array($patch) === false || ($patch['$op'] ?? null) === self::REMOVE_MARKER) {
			return false;
		}

		return $this->keyedLists->looksLikeANewEntry(patch: $patch);
	}//end isAnAddition()

	/**
	 * A stable hash of a base layout, over the parts an override can patch.
	 *
	 * Normalised first: key order in a stored object is not meaningful, and a
	 * fingerprint that changed when a store reordered its keys would report
	 * drift on every layout that was never touched.
	 *
	 * @param array<string, mixed> $base The base layout.
	 *
	 * @return string The fingerprint.
	 *
	 * @spec openspec/changes/screen-overrides-as-a-patch-with-fall-through/specs/screen-override-layers/spec.md (REQ-OBSO-002)
	 * @SuppressWarnings(PHPMD.StaticAccess) CanonicalJson is a pure function with no collaborators.
	 */
	public function fingerprint(array $base): string {
		$patchable = [];
		foreach (['header', 'tabs', 'widgets', 'taskList', 'uploadFields'] as $key) {
			if (array_key_exists($key, $base) === true) {
				$patchable[$key] = $base[$key];
			}
		}

		return hash('sha256', (string)json_encode(CanonicalJson::sortKeys(value: $patchable)));
	}//end fingerprint()

	/**
	 * Whether a stored fingerprint still describes the base in hand.
	 *
	 * An override with no fingerprint at all is NOT treated as current. It was
	 * written by something that did not pin its base, and the honest answer is
	 * that nobody knows what it was cut against.
	 *
	 * @param array<string, mixed> $base The base layout.
	 * @param string $storedFingerprint The fingerprint the override recorded.
	 *
	 * @return bool True when the base is unchanged.
	 *
	 * @spec openspec/changes/screen-overrides-as-a-patch-with-fall-through/specs/screen-override-layers/spec.md (REQ-OBSO-002)
	 */
	#[\Override]
	public function isCurrent(array $base, string $storedFingerprint): bool {
		if ($storedFingerprint === '') {
			return false;
		}

		return ($this->fingerprint(base: $base) === $storedFingerprint);
	}//end isCurrent()

	/**
	 * Whether an array is a map rather than a list.
	 *
	 * @param mixed $value The value.
	 *
	 * @return bool True when it is a map.
	 */
	private function isMap(mixed $value): bool {
		return (is_array($value) === true && ($value === [] || array_is_list($value) === false));
	}//end isMap()
}//end class
