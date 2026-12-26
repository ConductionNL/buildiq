<?php

/**
 * SchemaBlob: an OpenRegister schema as the JSON Schema blob a repo carries.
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
 * @spec exclude shared shaping helper for companion schema blobs, no behaviour of its own
 */

declare(strict_types=1);

namespace OCA\Buildiq\Support;

use OCA\OpenRegister\Db\Schema;

/**
 * Shapes a schema as a companion schema blob.
 *
 * @spec exclude shared shaping helper for companion schema blobs, no behaviour of its own
 */
final class SchemaBlob {

	/**
	 * One schema as its blob: JSON Schema shape, version 0.1.0 when it has none.
	 *
	 * @param Schema $schema The schema.
	 *
	 * @return array<string,mixed> The blob.
	 *
	 * @spec exclude shared shaping helper for companion schema blobs, no behaviour of its own
	 */
	public static function fromSchema(Schema $schema): array {
		$version = (string)$schema->getVersion();
		if ($version === '') {
			$version = '0.1.0';
		}

		return [
			'slug' => $schema->getSlug(),
			'title' => (string)$schema->getTitle(),
			'description' => (string)$schema->getDescription(),
			'version' => $version,
			'type' => 'object',
			'required' => array_values((array)$schema->getRequired()),
			'properties' => (array)$schema->getProperties(),
		];
	}//end fromSchema()
}//end class
