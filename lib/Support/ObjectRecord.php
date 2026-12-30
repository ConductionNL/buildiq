<?php

/**
 * ObjectRecord: reads an OpenRegister result entry as a plain array.
 *
 * OpenRegister hands back an entry as an array, a `JsonSerializable` entity, or
 * an object that exposes its data through `getObject()`. Callers differ in which
 * of those shapes they accept and in what they return for anything else, so each
 * reading is its own method.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Support
 * @package  OCA\Buildiq\Support
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec exclude shared coercion helper for OpenRegister result entries, no behaviour of its own
 */

declare(strict_types=1);

namespace OCA\Buildiq\Support;

/**
 * Coerces an OpenRegister result entry to an associative array.
 *
 * @spec exclude shared coercion helper for OpenRegister result entries, no behaviour of its own
 */
final class ObjectRecord {

	/**
	 * The entry as an array: itself when it is one, else its `jsonSerialize()`
	 * array, else null.
	 *
	 * @param mixed $object The OR object/result entry.
	 *
	 * @return array<string,mixed>|null
	 *
	 * @spec exclude shared coercion helper for OpenRegister result entries, no behaviour of its own
	 */
	public static function arrayOrNull(mixed $object): ?array {
		if (is_array($object) === true) {
			return $object;
		}

		$serialised = self::jsonOf(object: $object);
		if (is_array($serialised) === false) {
			return null;
		}

		return $serialised;
	}//end arrayOrNull()

	/**
	 * The entry as an array, or [] when it is neither an array nor serialises to one.
	 *
	 * @param mixed $object The OR object/result entry.
	 *
	 * @return array<string,mixed>
	 *
	 * @spec exclude shared coercion helper for OpenRegister result entries, no behaviour of its own
	 */
	public static function serialised(mixed $object): array {
		return self::arrayOrNull(object: $object) ?? [];
	}//end serialised()

	/**
	 * The entry as an array, falling back to the array its `getObject()` returns,
	 * or [] when neither applies.
	 *
	 * @param mixed $object The OR object/result entry.
	 *
	 * @return array<string,mixed>
	 *
	 * @spec exclude shared coercion helper for OpenRegister result entries, no behaviour of its own
	 */
	public static function toArray(mixed $object): array {
		$data = self::arrayOrNull(object: $object);
		if ($data !== null) {
			return $data;
		}

		$inner = null;
		if (is_object($object) === true && method_exists($object, 'getObject') === true) {
			$inner = $object->getObject();
		}

		if (is_array($inner) === false) {
			return [];
		}

		return $inner;
	}//end toArray()

	/**
	 * The entry as an array, or the entry cast to an array when it neither is
	 * one nor serialises to one.
	 *
	 * @param mixed $object The OR object/result entry.
	 *
	 * @return array<array-key,mixed>
	 *
	 * @spec exclude shared coercion helper for OpenRegister result entries, no behaviour of its own
	 */
	public static function castArray(mixed $object): array {
		return self::arrayOrNull(object: $object) ?? (array)$object;
	}//end castArray()

	/**
	 * An `ObjectEntity`'s data: its `getObject()` array, else its
	 * `jsonSerialize()` array without the `@self` metadata block, else [].
	 *
	 * @param object $entity The `ObjectEntity` instance.
	 *
	 * @return array<string,mixed>
	 *
	 * @spec exclude shared coercion helper for OpenRegister result entries, no behaviour of its own
	 */
	public static function entityData(object $entity): array {
		if (method_exists($entity, 'getObject') === true) {
			$object = $entity->getObject();
			if (is_array($object) === true) {
				return $object;
			}
		}

		$serialised = self::arrayOrNull(object: $entity);
		if ($serialised === null) {
			return [];
		}

		unset($serialised['@self']);
		return $serialised;
	}//end entityData()

	/**
	 * A normalised record's uuid: its `@self` id (or `@self` uuid), else its own
	 * `uuid`, else null when neither is a non-empty string.
	 *
	 * @param array<string,mixed> $record The normalised OR record.
	 *
	 * @return string|null
	 *
	 * @spec exclude shared coercion helper for OpenRegister result entries, no behaviour of its own
	 */
	public static function uuid(array $record): ?string {
		foreach ([self::selfId(record: $record), ($record['uuid'] ?? null)] as $candidate) {
			if (is_string($candidate) === true && $candidate !== '') {
				return $candidate;
			}
		}

		return null;
	}//end uuid()

	/**
	 * A serialised object's id: its non-empty `@self` id, else its own `id`,
	 * else its `uuid`, else ''.
	 *
	 * @param array<string,mixed> $record The serialised object.
	 *
	 * @return string
	 *
	 * @spec exclude shared coercion helper for OpenRegister result entries, no behaviour of its own
	 */
	public static function idOf(array $record): string {
		$self = ($record['@self'] ?? []);
		if (is_array($self) === false || (string)($self['id'] ?? '') === '') {
			return (string)($record['id'] ?? ($record['uuid'] ?? ''));
		}

		return (string)$self['id'];
	}//end idOf()

	/**
	 * The id (or else uuid) in a record's @self block, or null without one.
	 *
	 * @param array<string,mixed> $record The record.
	 *
	 * @return mixed
	 */
	private static function selfId(array $record): mixed {
		$self = ($record['@self'] ?? []);
		if (is_array($self) === false) {
			return null;
		}

		return ($self['id'] ?? ($self['uuid'] ?? null));
	}//end selfId()

	/**
	 * What an object's jsonSerialize returns, or null for a value that has none.
	 *
	 * @param mixed $object The value.
	 *
	 * @return mixed
	 */
	private static function jsonOf(mixed $object): mixed {
		if (is_object($object) === true && method_exists($object, 'jsonSerialize') === true) {
			return $object->jsonSerialize();
		}

		return null;
	}//end jsonOf()
}//end class
