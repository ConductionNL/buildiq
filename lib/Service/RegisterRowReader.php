<?php

/**
 * Buildiq Register Row Reader
 *
 * SPDX-FileCopyrightText:  2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Reads every row held in an OpenRegister register, across all of the
 * schemas that register owns.
 *
 * OpenRegister's `ObjectService::searchObjects()` resolves its target
 * table from the PAIR `@self.register` + `@self.schema`. A query that
 * names only the register satisfies neither half of the mapper's
 * `if ($registerId !== null && $schemaId !== null)` guard, so it falls
 * through to a logged warning and an empty list. There is no error, no
 * exception and no signal at the call site: a register holding a
 * thousand rows answers exactly as one holding none.
 *
 * Three buildiq callers asked the register-only question and read the
 * empty answer as fact: the export bundler wrote an empty seed-data
 * fixture for a binding whose includeData the admin had just switched
 * on, and version promotion neither wiped nor copied a single row while
 * reporting the promotion published. This class is the one place that
 * knows the question has to be asked per schema.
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
 * @spec openspec/specs/version-promotion/spec.md#requirement-empty-start-drops-target-rows-imports-source-schema-set
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Exception\RegisterRowReadFailedException;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\Register;
use Throwable;

/**
 * Reads every row of a register by asking OpenRegister once per schema.
 *
 * A read that fails RAISES. The callers this replaces each treated a
 * failed read as "the register is empty", which is the same shape as the
 * defect it fixes: a caller cannot tell an empty register from one it was
 * unable to read unless the two answer differently.
 *
 * @spec openspec/specs/version-promotion/spec.md#requirement-empty-start-drops-target-rows-imports-source-schema-set
 * @spec openspec/specs/openbuild-exporter/spec.md#requirement-optional-seed-data-inclusion
 */
class RegisterRowReader {
	/**
	 * Constructor.
	 *
	 * @param ObjectServiceInterface $objectService OpenRegister's object service.
	 */
	public function __construct(
		private readonly ObjectServiceInterface $objectService,
	) {
	}//end __construct()

	/**
	 * Every row held in `$register`, across every schema it owns.
	 *
	 * The register's own schema list is the authority for which schemas to
	 * ask about. A register that owns no schemas holds no rows, and that
	 * is the one case where an empty list is a real answer.
	 *
	 * @param Register $register       The register to read.
	 * @param bool     $_rbac          Whether to apply RBAC checks.
	 * @param bool     $_multitenancy  Whether to apply the multi-tenancy filter.
	 *
	 * @return array<int, mixed> The rows, as OpenRegister returned them.
	 *
	 * @throws RegisterRowReadFailedException When a schema's rows cannot be read.
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) Flags mirror searchObjects() upstream.
	 *
	 * @spec openspec/specs/version-promotion/spec.md#requirement-empty-start-drops-target-rows-imports-source-schema-set
	 * @spec openspec/specs/openbuild-exporter/spec.md#requirement-optional-seed-data-inclusion
	 */
	public function rowsInRegister(
		Register $register,
		bool $_rbac=true,
		bool $_multitenancy=true
	): array {
		$rows = [];

		foreach ((array)$register->getSchemas() as $schemaId) {
			if ($schemaId === null || $schemaId === '') {
				continue;
			}

			foreach ($this->rowsInSchema(register: $register, schemaId: $schemaId, rbac: $_rbac, multitenancy: $_multitenancy) as $row) {
				$rows[] = $row;
			}
		}

		return $rows;
	}//end rowsInRegister()

	/**
	 * Every row one schema holds in `$register`.
	 *
	 * @param Register $register     The register to read.
	 * @param mixed    $schemaId     The schema to ask about.
	 * @param bool     $rbac         Whether to apply RBAC checks.
	 * @param bool     $multitenancy Whether to apply the multi-tenancy filter.
	 *
	 * @return array<int, mixed> The rows, or none when the search answered with a non-list.
	 *
	 * @throws RegisterRowReadFailedException When the schema's rows cannot be read.
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) Flags mirror searchObjects() upstream.
	 */
	private function rowsInSchema(Register $register, mixed $schemaId, bool $rbac, bool $multitenancy): array {
		try {
			$found = $this->objectService->searchObjects(
				query: [
					'@self' => [
						'register' => $register->getId(),
						'schema'   => $schemaId,
					],
				],
				_rbac: $rbac,
				_multitenancy: $multitenancy
			);
		} catch (Throwable $e) {
			// RAISE. A caller that reads a failed search as an empty
			// register deletes nothing, copies nothing and exports
			// nothing, and calls each of those a success.
			throw new RegisterRowReadFailedException(
				registerSlug: (string)$register->getSlug(),
				schemaId: (string)$schemaId,
				previous: $e
			);
		}

		if (is_array($found) === false) {
			return [];
		}

		return array_values($found);
	}//end rowsInSchema()
}//end class
