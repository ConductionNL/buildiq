<?php

/**
 * Buildiq RegisterSchemaIds
 *
 * Turns a register slug and a schema slug into OpenRegister ids.
 *
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\Buildiq\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;

/**
 * Looks up the numeric id of a register or schema by slug.
 *
 * Both lookups throw OpenRegister's DoesNotExistException when the slug is
 * unknown; the caller decides how to translate that.
 */
class RegisterSchemaIds {

	/**
	 * Constructor.
	 *
	 * @param RegisterMapper $registerMapper Resolves register slugs
	 * @param SchemaMapper   $schemaMapper   Resolves schema slugs
	 *
	 * @return void
	 */
	public function __construct(
		private readonly RegisterMapper $registerMapper,
		private readonly SchemaMapper $schemaMapper,
	) {
	}//end __construct()

	/**
	 * The id of the register with this slug.
	 *
	 * @param string $slug The register slug
	 *
	 * @return int The register id
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-24
	 */
	public function registerId(string $slug): int {
		return $this->registerMapper->find($slug, _multitenancy: false)->getId();
	}//end registerId()

	/**
	 * The id of the schema with this slug.
	 *
	 * @param string $slug The schema slug
	 *
	 * @return int The schema id
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-24
	 */
	public function schemaId(string $slug): int {
		return $this->schemaMapper->find($slug, _multitenancy: false)->getId();
	}//end schemaId()
}//end class
