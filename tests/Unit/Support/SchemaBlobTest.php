<?php

/**
 * SchemaBlob unit test.
 *
 * A schema entity becomes the blob an app repository stores: its texts, a
 * version that defaults to 0.1.0, the required names as a list and its properties.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Support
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

namespace OCA\Buildiq\Tests\Unit\Support;

use OCA\Buildiq\Support\SchemaBlob;
use OCA\OpenRegister\Db\Schema;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SchemaBlob::class)]
final class SchemaBlobTest extends TestCase {

	/**
	 * A described schema becomes its blob with its own version, required list and properties.
	 *
	 * @return void
	 */
	public function testASchemaBecomesItsBlob(): void {
		$schema = new Schema();
		$schema->setSlug('case');
		$schema->setTitle('Case');
		$schema->setDescription('A case file');
		$schema->setVersion('2.1.0');
		$schema->setRequired(['title' => 'title', 'status' => 'status']);
		$schema->setProperties(['title' => ['type' => 'string']]);

		$this->assertSame(
			[
				'slug' => 'case',
				'title' => 'Case',
				'description' => 'A case file',
				'version' => '2.1.0',
				'type' => 'object',
				'required' => ['title', 'status'],
				'properties' => ['title' => ['type' => 'string']],
			],
			SchemaBlob::fromSchema(schema: $schema)
		);
	}//end testASchemaBecomesItsBlob()

	/**
	 * A schema without a version gets 0.1.0, and missing texts and lists become empty.
	 *
	 * @return void
	 */
	public function testABareSchemaGetsDefaults(): void {
		$schema = new Schema();
		$schema->setSlug('note');

		$blob = SchemaBlob::fromSchema(schema: $schema);

		$this->assertSame('0.1.0', $blob['version']);
		$this->assertSame('', $blob['title']);
		$this->assertSame('', $blob['description']);
		$this->assertSame('object', $blob['type']);
		$this->assertSame([], $blob['required']);
		$this->assertSame([], $blob['properties']);
	}//end testABareSchemaGetsDefaults()
}//end class
