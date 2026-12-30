<?php

/**
 * Buildiq PromotionRowShape
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service\Promotion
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

namespace OCA\Buildiq\Service\Promotion;

use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Reads the uuid, the schema and the plain array out of a promoted row, whether it is an array or an entity.
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-63
 */
class PromotionRowShape {

	/**
	 * Constructor.
	 *
	 * @param LoggerInterface $logger PSR logger (debug lines only).
	 *
	 * @return void
	 */
	public function __construct(
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()
	/**
	 * Pull the UUID off an OR row entry (entity or array shape).
	 *
	 * @param mixed $row OR row entry
	 *
	 * @return string UUID, or empty string when unavailable
	 *
	 * @spec openspec/specs/version-promotion/spec.md
	 */
	public function extractUuid(mixed $row): string {
		if (is_array($row) === true) {
			$value = ($row['id'] ?? ($row['uuid'] ?? ''));
			return (string)$value;
		}

		if (is_object($row) === true && method_exists($row, 'getUuid') === true) {
			$uuid = $row->getUuid();
			if (is_string($uuid) === true) {
				return $uuid;
			}
		}

		if (is_object($row) === true && method_exists($row, 'jsonSerialize') === true) {
			$payload = $row->jsonSerialize();
			if (is_array($payload) === true) {
				return (string)($payload['id'] ?? ($payload['uuid'] ?? ''));
			}
		}

		return '';
	}//end extractUuid()
	/**
	 * Read a schema-slug hint off an OR row (for copyRowsFromSource's save call).
	 *
	 * @param mixed $row The OR row entry
	 * @param array<string,mixed> $payload Pre-normalised payload of the row
	 *
	 * @return string|null Schema slug if available, else null
	 *
	 * @spec openspec/specs/version-promotion/spec.md
	 */
	public function extractSchemaSlug(mixed $row, array $payload): ?string {
		return ($this->schemaSlugOfPayload(payload: $payload) ?? $this->schemaSlugOfEntity(row: $row));
	}//end extractSchemaSlug()
	/**
	 * The schema slug the row's `@self` block names.
	 *
	 * @param array<string,mixed> $payload Pre-normalised payload of the row
	 *
	 * @return string|null The slug, or null when `@self.schema` is not a non-empty string
	 */
	private function schemaSlugOfPayload(array $payload): ?string {
		$self = ($payload['@self'] ?? []);
		if (is_array($self) === false) {
			return null;
		}

		return self::nonEmptyString(value: ($self['schema'] ?? null));
	}//end schemaSlugOfPayload()
	/**
	 * The schema slug an OR entity reports through `getSchema()`.
	 *
	 * @param mixed $row The OR row entry
	 *
	 * @return string|null The slug, or null when the row has none or the getter throws
	 */
	private function schemaSlugOfEntity(mixed $row): ?string {
		if (is_object($row) === false || method_exists($row, 'getSchema') === false) {
			return null;
		}

		try {
			// @phpstan-ignore-next-line method.notFound
			return self::nonEmptyString(value: $row->getSchema());
		} catch (Throwable $e) {
			$this->logger->debug('Buildiq: extractSchemaSlug fallthrough: ' . $e->getMessage());
			return null;
		}
	}//end schemaSlugOfEntity()
	/**
	 * The value when it is a non-empty string, else null.
	 *
	 * @param mixed $value The value
	 *
	 * @return string|null
	 */
	private static function nonEmptyString(mixed $value): ?string {
		if (is_string($value) === true && $value !== '') {
			return $value;
		}

		return null;
	}//end nonEmptyString()
	/**
	 * Coerce an OR result entry to a plain associative array.
	 *
	 * @param mixed $object The OR object/result entry
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/specs/version-promotion/spec.md
	 */
	public function normaliseObjectArray(mixed $object): array {
		if (is_array($object) === true) {
			return $object;
		}

		if (is_object($object) === true && method_exists($object, 'jsonSerialize') === true) {
			$serialised = $object->jsonSerialize();
			if (is_array($serialised) === true) {
				return $serialised;
			}
		}

		if (is_object($object) === true && method_exists($object, 'getObject') === true) {
			$inner = $object->getObject();
			if (is_array($inner) === true) {
				return $inner;
			}
		}

		return [];
	}//end normaliseObjectArray()
	/**
	 * Reduce a mixed scalar/null to a non-empty string or null.
	 *
	 * @param mixed $value Arbitrary scalar
	 *
	 * @return string|null
	 *
	 * @spec openspec/specs/version-promotion/spec.md
	 */
	public function stringOrNull(mixed $value): ?string {
		if (is_string($value) === true && $value !== '') {
			return $value;
		}

		return null;
	}//end stringOrNull()
}//end class
