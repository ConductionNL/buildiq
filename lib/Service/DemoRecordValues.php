<?php

/**
 * Demo Record Values
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * Generates one demo record from a schema's properties, so it validates
 * against that schema (capability-requirements-backfill REQ-BQCV-030): every
 * required property gets a value of its type, format, choice list and
 * bounds; optional scalar properties are filled too, so a list page shows
 * them. A property no value can be made for (a relation, a file, a pattern,
 * a read-only field) is left out, and when it is required the schema gets no
 * demo record at all rather than one that fails validation. Pure.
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
 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/application-creation-wizard/spec.md#requirement-a-maker-fills-a-new-app-with-demo-records-req-bqcv-030
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use stdClass;

/**
 * Builds a schema-valid demo record.
 *
 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/application-creation-wizard/spec.md#requirement-a-maker-fills-a-new-app-with-demo-records-req-bqcv-030
 */
final class DemoRecordValues {

	/**
	 * The scalar types an optional property is filled for.
	 *
	 * @var list<string>
	 */
	private const SCALARS = ['string', 'integer', 'number', 'boolean'];

	/**
	 * Constructor.
	 *
	 * @param int $n The record's number, from 1; varies the values.
	 */
	public function __construct(
		private readonly int $n,
	) {
	}//end __construct()

	/**
	 * This demo record of a schema, or null when a required property cannot be filled.
	 *
	 * @param array<string, mixed> $properties The schema's properties.
	 * @param list<string>         $required   The schema's required property names.
	 *
	 * @return array<string, mixed>|null
	 *
	 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/application-creation-wizard/spec.md#requirement-a-maker-fills-a-new-app-with-demo-records-req-bqcv-030
	 */
	public function record(array $properties, array $required): ?array {
		$record = [];
		foreach ($properties as $name => $property) {
			$name = (string)$name;
			$isRequired = in_array($name, $required, true);
			if (self::isSkipped(property: $property, isRequired: $isRequired) === true) {
				continue;
			}

			[$filled, $value] = $this->value(property: $property, name: $name);
			if ($filled === true) {
				$record[$name] = $value;
				continue;
			}

			if ($isRequired === true) {
				return null;
			}
		}

		return $record;
	}//end record()

	/**
	 * A value for one property, as `[filled, value]`.
	 *
	 * @param array<string, mixed> $property The property.
	 * @param string               $name     Its name, for a text value.
	 *
	 * @return array{0: bool, 1: mixed}
	 */
	private function value(array $property, string $name): array {
		if (self::isUnfillable(property: $property) === true) {
			return [false, null];
		}

		if (array_key_exists('const', $property) === true) {
			return [true, $property['const']];
		}

		$enum = ($property['enum'] ?? null);
		if (is_array($enum) === true && $enum !== []) {
			return [true, $this->enumChoice(choices: array_values($enum))];
		}

		return $this->byType(property: $property, name: $name);
	}//end value()

	/**
	 * The enum value for this record, cycling through the choices by record number.
	 *
	 * @param array<int, mixed> $choices The enum choices.
	 *
	 * @return mixed The choice for this record.
	 */
	private function enumChoice(array $choices): mixed {
		return $choices[(($this->n - 1) % count($choices))];
	}//end enumChoice()

	/**
	 * The demo value for a property, chosen by its JSON type.
	 *
	 * @param array<string, mixed> $property The schema property.
	 * @param string               $name     The property name.
	 *
	 * @return array{0: bool, 1: mixed} Whether a value was made, and the value.
	 */
	private function byType(array $property, string $name): array {
		return match ((string)($property['type'] ?? 'string')) {
			'string' => [true, $this->text(property: $property, name: $name)],
			'integer' => [true, (int)$this->bounded(property: $property)],
			'number' => [true, (float)$this->bounded(property: $property)],
			'boolean' => [true, ($this->n % 2) === 1],
			'array' => $this->items(property: $property, name: $name),
			'object' => $this->nested(property: $property),
			default => [false, null],
		};
	}//end byType()

	/**
	 * Whether a property is one no demo value is made for.
	 *
	 * A relation or file points at something that may not exist, a pattern
	 * cannot be met in general, and a read-only field is the server's to fill.
	 *
	 * @param array<string, mixed> $property The property.
	 *
	 * @return bool
	 */
	private static function isUnfillable(array $property): bool {
		foreach (['$ref', 'x-openregister-relation', 'objectConfiguration', 'pattern'] as $key) {
			if (array_key_exists($key, $property) === true) {
				return true;
			}
		}

		return ($property['readOnly'] ?? false) === true
			|| ($property['type'] ?? null) === 'file'
			|| in_array(($property['format'] ?? null), ['uuid', 'binary', 'byte'], true);
	}//end isUnfillable()

	/**
	 * Whether an optional property is a scalar or a choice, the kinds a list page shows.
	 *
	 * @param array<string, mixed> $property The property.
	 *
	 * @return bool
	 */
	private static function isOptionalScalar(array $property): bool {
		return is_array($property['enum'] ?? null) === true || in_array(($property['type'] ?? 'string'), self::SCALARS, true);
	}//end isOptionalScalar()

	/**
	 * A text value in the property's format and length.
	 *
	 * @param array<string, mixed> $property The property.
	 * @param string               $name     Its name.
	 *
	 * @return string
	 */
	private function text(array $property, string $name): string {
		$n = $this->n;
		$day = sprintf('2026-01-%02d', (1 + (($n - 1) % 28)));
		$text = match ((string)($property['format'] ?? '')) {
			'date' => $day,
			'date-time' => $day . 'T09:00:00+00:00',
			'time' => '09:00:00',
			'email', 'idn-email' => 'demo' . $n . '@example.com',
			'uri', 'url', 'iri' => 'https://example.com/demo-' . $n,
			default => 'Demo ' . (string)($property['title'] ?? $name) . ' ' . $n,
		};

		return $this->fitted(text: $text, property: $property);
	}//end text()

	/**
	 * A text cut to the property's maximum length and padded to its minimum length.
	 *
	 * @param string               $text     The text.
	 * @param array<string, mixed> $property The property.
	 *
	 * @return string
	 */
	private function fitted(string $text, array $property): string {
		$maxLength = ($property['maxLength'] ?? null);
		if (is_int($maxLength) === true && $maxLength >= 0) {
			$text = substr($text, 0, $maxLength);
		}

		$minLength = ($property['minLength'] ?? null);
		if (is_int($minLength) === true && strlen($text) < $minLength) {
			$text = str_pad($text, $minLength, 'x');
		}

		return $text;
	}//end fitted()

	/**
	 * A number within the property's bounds, near the record's number.
	 *
	 * @param array<string, mixed> $property The property.
	 *
	 * @return int|float
	 */
	private function bounded(array $property): int|float {
		$value = $this->aboveMinimums(value: $this->n, property: $property);
		$maximum = ($property['maximum'] ?? null);
		if (is_numeric($maximum) === true && $value > $maximum) {
			$value = $maximum;
		}

		return $value;
	}//end bounded()

	/**
	 * A number raised to the property's minimum, and above its exclusive minimum.
	 *
	 * @param int|float            $value    The number.
	 * @param array<string, mixed> $property The property.
	 *
	 * @return int|float
	 */
	private function aboveMinimums(int|float $value, array $property): int|float {
		$minimum = ($property['minimum'] ?? null);
		if (is_numeric($minimum) === true && $value < $minimum) {
			$value = $minimum;
		}

		$exclusiveMinimum = ($property['exclusiveMinimum'] ?? null);
		if (is_numeric($exclusiveMinimum) === true && $value <= $exclusiveMinimum) {
			$value = $this->justAbove(number: (+$exclusiveMinimum));
		}

		return $value;
	}//end aboveMinimums()

	/**
	 * The smallest step above an exclusive minimum, keeping an int an int.
	 *
	 * @param int|float $number The exclusive minimum.
	 *
	 * @return int|float
	 */
	private function justAbove(int|float $number): int|float {
		if (is_int($number) === true) {
			return ($number + 1);
		}

		return ($number + 1.0);
	}//end justAbove()

	/**
	 * A list value: as many items as the property needs, else none.
	 *
	 * @param array<string, mixed> $property The property.
	 * @param string               $name     Its name.
	 *
	 * @return array{0: bool, 1: mixed}
	 */
	private function items(array $property, string $name): array {
		$count = (int)($property['minItems'] ?? 0);
		if ($count <= 0) {
			return [true, []];
		}

		[$filled, $item] = $this->value(property: self::arrayField(property: $property, key: 'items'), name: $name);
		if ($filled === false) {
			return [false, null];
		}

		return [true, array_fill(0, $count, $item)];
	}//end items()

	/**
	 * An object value built from its own properties.
	 *
	 * @param array<string, mixed> $property The property.
	 *
	 * @return array{0: bool, 1: mixed}
	 */
	private function nested(array $property): array {
		$record = $this->record(
			properties: self::arrayField(property: $property, key: 'properties'),
			required: array_values(array_map('strval', (array)($property['required'] ?? [])))
		);
		if ($record === null) {
			return [false, null];
		}

		if ($record === []) {
			return [true, new stdClass()];
		}

		return [true, $record];
	}//end nested()

	/**
	 * One array-valued keyword of a property; anything but an array counts as empty.
	 *
	 * @param array<string, mixed> $property The property.
	 * @param string               $key      The keyword, such as items or properties.
	 *
	 * @return array<mixed>
	 */
	private static function arrayField(array $property, string $key): array {
		$value = ($property[$key] ?? []);
		if (is_array($value) === false) {
			return [];
		}

		return $value;
	}//end arrayField()

	/**
	 * Whether a property gets no value: it is not an object, or it is optional and not a plain scalar.
	 *
	 * @param mixed $property   The property.
	 * @param bool  $isRequired Whether the schema requires it.
	 *
	 * @return bool
	 */
	private static function isSkipped(mixed $property, bool $isRequired): bool {
		return is_array($property) === false || ($isRequired === false && self::isOptionalScalar(property: $property) === false);
	}//end isSkipped()
}//end class
