<?php

/**
 * Buildiq RegisterRowCopier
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

use OCA\Buildiq\Service\RegisterRowReader;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;

/**
 * Empties a target version's register, or copies the source version's rows into it.
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-63
 */
class RegisterRowCopier {

	/**
	 * Constructor.
	 *
	 * @param ObjectServiceInterface $objectService OpenRegister object service.
	 * @param RegisterMapper $registerMapper Finds a register by slug.
	 * @param RegisterRowReader $rowReader Reads every row of a register, schema by schema.
	 * @param PromotionRowShape $rows Reads uuids and schemas from rows.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ObjectServiceInterface $objectService,
		private readonly RegisterMapper $registerMapper,
		private readonly RegisterRowReader $rowReader,
		private readonly PromotionRowShape $rows,
	) {
	}//end __construct()
	/**
	 * Delete every row in the target version's register (used by REQ-OBVP-002 / -004).
	 *
	 * The target ApplicationVersion row itself is NOT deleted — only the
	 * companion data rows hosted in its per-version register.
	 *
	 * @param array<string,mixed> $target Target ApplicationVersion
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-60
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-62
	 */
	public function wipeTargetRegister(array $target): void {
		$targetRegisterSlug = (string)($target['register'] ?? '');
		if ($targetRegisterSlug === '') {
			return;
		}

		$register = $this->registerMapper->find($targetRegisterSlug, _multitenancy: false);

		// Per schema, not per register. A register-only search names no table
		// for OpenRegister to read, so it answered [] for every target and
		// this wipe deleted nothing while empty-start reported published.
		$rows = $this->rowReader->rowsInRegister(
			register: $register,
			_rbac: false,
			_multitenancy: false
		);

		if ($rows === []) {
			return;
		}

		foreach ($rows as $row) {
			$uuid = $this->rows->extractUuid(row: $row);
			if ($uuid === '') {
				continue;
			}

			$this->objectService->deleteObject(new ObjectDeletion(uuid: $uuid), _rbac: false, _multitenancy: false);
		}
	}//end wipeTargetRegister()
	/**
	 * Copy every row from source register into target register (used by REQ-OBVP-002).
	 *
	 * Rows are written via `ObjectService::saveObject` against the target
	 * register's slug; OR assigns fresh UUIDs (we explicitly strip any
	 * source-side identifiers before save).
	 *
	 * @param array<string,mixed> $source Source ApplicationVersion
	 * @param array<string,mixed> $target Target ApplicationVersion
	 * @param array<string,string> $schemaIds Source schema id to target schema id
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-60
	 */
	public function copyRowsFromSource(array $source, array $target, array $schemaIds = []): void {
		$sourceRegisterSlug = (string)($source['register'] ?? '');
		$targetRegisterSlug = (string)($target['register'] ?? '');

		if ($sourceRegisterSlug === '' || $targetRegisterSlug === '') {
			return;
		}

		$sourceRegister = $this->registerMapper->find($sourceRegisterSlug, _multitenancy: false);

		// Per schema, not per register: see wipeTargetRegister(). This read
		// answered [] for every source, so start-with-source-data copied
		// nothing into a target it had also failed to wipe.
		$rows = $this->rowReader->rowsInRegister(
			register: $sourceRegister,
			_rbac: false,
			_multitenancy: false
		);

		if ($rows === []) {
			return;
		}

		foreach ($rows as $row) {
			$payload = $this->rows->normaliseObjectArray(object: $row);
			$schemaIdHint = $this->rows->extractSchemaSlug(row: $row, payload: $payload);
			// A copied row belongs to the target version's own schema.
			if ($schemaIdHint !== null && isset($schemaIds[$schemaIdHint]) === true) {
				$schemaIdHint = $schemaIds[$schemaIdHint];
			}

			unset($payload['id'], $payload['uuid'], $payload['@self']);

			$this->objectService->saveObject(
				object: $payload,
				options: new ObjectSaveOptions(target: new ObjectFindTarget(register: $targetRegisterSlug, schema: $schemaIdHint)),
				_rbac: false,
				_multitenancy: false
			);
		}
	}//end copyRowsFromSource()
}//end class
