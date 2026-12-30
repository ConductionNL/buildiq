<?php

/**
 * Buildiq Register Object Purger
 *
 * Drains every object out of a register, schema by schema, in batches, so the
 * register-delete guard (which counts attached objects) lets the register go.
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
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Best-effort drain of a register's objects, used by the application teardown.
 *
 * @spec openspec/specs/application-detail-ui/spec.md
 */
class RegisterObjectPurger {
	/**
	 * Page size when draining a register's objects before deleting it.
	 *
	 * @var int
	 */
	private const PURGE_BATCH_LIMIT = 500;

	/**
	 * Safety cap on drain rounds per schema, so a delete that never removes a
	 * row cannot spin forever.
	 *
	 * @var int
	 */
	private const MAX_PURGE_ROUNDS = 200;

	/**
	 * Constructor.
	 *
	 * @param ObjectServiceInterface $objectService OR object surface (find + delete).
	 * @param LoggerInterface        $logger        PSR logger.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ObjectServiceInterface $objectService,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Delete every object stored in a register, across all its schemas.
	 *
	 * Best-effort: per-schema query failures and per-object delete failures are
	 * logged and collected into $orphaned rather than aborting. Deletes are soft
	 * (OR default), which is enough to satisfy the register-delete guard — its
	 * object count excludes soft-deleted rows (`_deleted IS NULL`).
	 *
	 * @param array<int,mixed> $schemaIds The schemas to drain the register over.
	 * @param string $registerSlug The register slug (for log context).
	 * @param array<int,string> $orphaned Collector for failures.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-detail-ui/spec.md
	 */
	public function purgeRegisterObjects(array $schemaIds, string $registerSlug, array &$orphaned): void {
		foreach ($schemaIds as $schemaId) {
			$this->purgeRegisterSchema(registerSlug: $registerSlug, schemaId: $schemaId, orphaned: $orphaned);
		}
	}//end purgeRegisterObjects()

	/**
	 * Drain all objects for a single register+schema pair, in batches.
	 *
	 * @param string $registerSlug The register slug.
	 * @param mixed $schemaId The schema identifier (id or slug).
	 * @param array<int,string> $orphaned Collector for failures.
	 *
	 * @return void
	 */
	private function purgeRegisterSchema(string $registerSlug, mixed $schemaId, array &$orphaned): void {
		for ($round = 0; $round < self::MAX_PURGE_ROUNDS; $round++) {
			$objects = $this->listPurgeBatch(filters: ['register' => $registerSlug, 'schema' => $schemaId], orphaned: $orphaned);
			if ($objects === null) {
				return;
			}

			if ($objects === []) {
				return;
			}

			// Track progress so a batch that can never be deleted (e.g. an
			// append-only/archival schema) breaks the loop instead of spinning.
			if ($this->deleteBatch(objects: $objects, orphaned: $orphaned) === false) {
				return;
			}
		}//end for

		$this->warnPurgeCapReached(registerSlug: $registerSlug, schemaId: $schemaId);
	}//end purgeRegisterSchema()

	/**
	 * List one batch of objects for a register+schema pair.
	 *
	 * @param array{register: string, schema: mixed} $filters  The register slug and the schema identifier (id or slug).
	 * @param array<int,string>                      $orphaned Collector for failures.
	 *
	 * @return array<int, mixed>|null The batch, or null when listing failed (recorded in $orphaned).
	 */
	private function listPurgeBatch(array $filters, array &$orphaned): ?array {
		try {
			return $this->objectService->findAll(config: ['filters' => $filters, 'limit' => self::PURGE_BATCH_LIMIT]);
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: deleteApplication failed to list objects in register {slug} schema {schema}: {message}',
				['slug' => $filters['register'], 'schema' => (string)$filters['schema'], 'message' => $e->getMessage()]
			);
			$orphaned[] = 'register-objects:' . $filters['register'];
			return null;
		}
	}//end listPurgeBatch()

	/**
	 * Log that a purge ran the full round cap and may have left objects behind.
	 *
	 * @param string $registerSlug The register slug.
	 * @param mixed  $schemaId     The schema identifier (id or slug).
	 *
	 * @return void
	 */
	private function warnPurgeCapReached(string $registerSlug, mixed $schemaId): void {
		// Every other exit above returns early; reaching here means the loop ran
		// the full MAX_PURGE_ROUNDS and still drained a complete batch each round,
		// so the register was NOT emptied. deleteRegister() will now fail the
		// register-delete guard ("objects still attached") and orphan the
		// register — log the true root cause here so that downstream failure is
		// diagnosable instead of surfacing as an unexplained duplicate-key
		// rollback on the next same-slug re-create.
		$this->logger->warning(
			'Buildiq: purgeRegisterSchema hit MAX_PURGE_ROUNDS cap for register {slug} '
			. 'schema {schema} — register may still hold objects; downstream '
			. 'register-delete will orphan',
			['slug' => $registerSlug, 'schema' => (string)$schemaId, 'batch' => self::PURGE_BATCH_LIMIT, 'rounds' => self::MAX_PURGE_ROUNDS]
		);
	}//end warnPurgeCapReached()

	/**
	 * Delete one listed batch of objects, recording each one that would not go.
	 *
	 * @param array<int, mixed> $objects  The listed objects.
	 * @param array<int,string> $orphaned Accumulator for resources that could not be removed.
	 *
	 * @return bool Whether at least one object was deleted.
	 */
	private function deleteBatch(array $objects, array &$orphaned): bool {
		$progressed = false;
		foreach ($objects as $object) {
			$uuid = $this->extractUuid(item: $object);
			if ($uuid === '') {
				continue;
			}

			try {
				$this->objectService->deleteObject(new ObjectDeletion(uuid: $uuid));
				$progressed = true;
			} catch (Throwable $e) {
				$this->logger->error(
					'Buildiq: deleteApplication failed to delete object {uuid}: {message}',
					['uuid' => $uuid, 'message' => $e->getMessage()]
				);
				$orphaned[] = 'object:' . $uuid;
			}
		}//end foreach

		return $progressed;
	}//end deleteBatch()

	/**
	 * Extract an object UUID/id from a findAll result item (array or entity).
	 *
	 * @param mixed $item A rendered object array or an entity.
	 *
	 * @return string The object UUID/id, or '' when it cannot be determined.
	 */
	private function extractUuid(mixed $item): string {
		if (is_array($item) === true) {
			return (string)($item['id'] ?? ($item['@self']['id'] ?? ''));
		}

		if (is_object($item) === true && method_exists($item, 'jsonSerialize') === true) {
			$serialised = $item->jsonSerialize();
			if (is_array($serialised) === true) {
				return (string)($serialised['id'] ?? ($serialised['@self']['id'] ?? ''));
			}
		}

		return '';
	}//end extractUuid()
}//end class
