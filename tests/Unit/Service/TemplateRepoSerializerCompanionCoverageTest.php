<?php

/**
 * Coverage tests for TemplateRepoSerializer: companion-schema entries and encode failure.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\RepoDescriptor;
use OCA\Buildiq\Service\TemplateRepoSerializer;
use OCA\Buildiq\Support\CanonicalJson;
use OCA\Buildiq\Support\SchemaBlob;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Pins which companionSchemas entries become `schemas/<slug>.json` files, how
 * a referenced schema is resolved, and the fallback when encoding fails.
 */
#[CoversClass(TemplateRepoSerializer::class)]
#[UsesClass(RepoDescriptor::class)]
#[UsesClass(CanonicalJson::class)]
#[UsesClass(SchemaBlob::class)]
class TemplateRepoSerializerCompanionCoverageTest extends TestCase {

	/**
	 * The schema mapper double.
	 *
	 * @var SchemaMapper&MockObject
	 */
	private SchemaMapper&MockObject $schemaMapper;

	/**
	 * The logger double.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * Fresh doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->schemaMapper = $this->createMock(SchemaMapper::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * A companionSchemas value that is not a list adds no schema files.
	 *
	 * @return void
	 */
	public function testNonListCompanionSchemasAddNoFiles(): void {
		$this->schemaMapper->expects(self::never())->method('find');

		$files = $this->serializer()->serialize(template: ['slug' => 'demo', 'companionSchemas' => 'case']);

		self::assertSame(['openbuild-app.json', 'manifest.json'], array_keys($files));
	}//end testNonListCompanionSchemasAddNoFiles()

	/**
	 * Unusable entries (a float, a blank slug, an inline schema without slug) are skipped without a lookup.
	 *
	 * @return void
	 */
	public function testUnusableEntriesAreSkipped(): void {
		$this->schemaMapper->expects(self::never())->method('find');

		$files = $this->serializer()->serialize(
			template: ['slug' => 'demo', 'companionSchemas' => [1.5, '  ', ['slug' => ''], ['properties' => ['a' => []]], ['title' => 'no ref']]]
		);

		self::assertSame(['openbuild-app.json', 'manifest.json'], array_keys($files));
	}//end testUnusableEntriesAreSkipped()

	/**
	 * An inline schema without a version is emitted at 0.1.0 with defaults filled in.
	 *
	 * @return void
	 */
	public function testAnInlineSchemaWithoutVersionDefaultsTo010(): void {
		$files = $this->serializer()->serialize(
			template: ['slug' => 'demo', 'companionSchemas' => [['slug' => 'case', 'version' => ' ', 'properties' => ['name' => ['type' => 'string']]]]]
		);

		$blob = json_decode($files['schemas/case.json'], true);
		self::assertSame('0.1.0', $blob['version']);
		self::assertSame('case', $blob['title']);
		self::assertSame([], $blob['required']);
		self::assertSame(['name' => ['type' => 'string']], $blob['properties']);
	}//end testAnInlineSchemaWithoutVersionDefaultsTo010()

	/**
	 * A reference by slug or id resolves through the mapper; an unversioned schema is emitted at 0.1.0.
	 *
	 * @return void
	 */
	public function testAReferenceIsResolvedThroughTheMapper(): void {
		$this->schemaMapper->expects(self::exactly(2))->method('find')
			->willReturnCallback(fn (int|string $id): Schema => $id === 42 ? $this->schema(slug: 'zaak', version: '2.0.0') : $this->schema(slug: 'case', version: ''));

		$files = $this->serializer()->serialize(template: ['slug' => 'demo', 'companionSchemas' => [['slug' => 'case'], 42]]);

		self::assertSame(['openbuild-app.json', 'manifest.json', 'schemas/case.json', 'schemas/zaak.json'], array_keys($files));
		$case = json_decode($files['schemas/case.json'], true);
		self::assertSame(
			['description' => 'About case', 'properties' => ['title' => ['type' => 'string']], 'required' => ['title'], 'slug' => 'case', 'title' => 'Case title', 'type' => 'object', 'version' => '0.1.0'],
			$case
		);
		self::assertSame('2.0.0', json_decode($files['schemas/zaak.json'], true)['version']);
	}//end testAReferenceIsResolvedThroughTheMapper()

	/**
	 * A reference the mapper cannot resolve, or that resolves to a slug-less schema, is skipped; the failure is logged at debug.
	 *
	 * @return void
	 */
	public function testAnUnresolvableReferenceIsSkipped(): void {
		$this->schemaMapper->method('find')->willReturnCallback(
			function (int|string $id): Schema {
				if ($id === 'gone') {
					throw new RuntimeException('no such schema');
				}

				return $this->schema(slug: '', version: '1.0.0');
			}
		);
		$this->logger->expects(self::once())->method('debug')
			->with('Buildiq TemplateRepoSerializer: could not resolve companion schema "gone": no such schema');

		$files = $this->serializer()->serialize(template: ['slug' => 'demo', 'companionSchemas' => ['gone', 'blank-slug']]);

		self::assertSame(['openbuild-app.json', 'manifest.json'], array_keys($files));
	}//end testAnUnresolvableReferenceIsSkipped()

	/**
	 * A payload json_encode() refuses (invalid UTF-8) is written as `{}` and a warning is logged.
	 *
	 * @return void
	 */
	public function testAnUnencodablePayloadIsWrittenAsEmptyObject(): void {
		$this->logger->expects(self::once())->method('warning')
			->with('Buildiq TemplateRepoSerializer: JSON encode failed for a repo file.');

		$files = $this->serializer()->serialize(template: ['slug' => 'demo', 'title' => "bad \xB1 title"]);

		self::assertSame("{}\n", $files['openbuild-app.json']);
		self::assertSame("[]\n", $files['manifest.json']);
	}//end testAnUnencodablePayloadIsWrittenAsEmptyObject()

	/**
	 * A schema double.
	 *
	 * @param string $slug    The slug.
	 * @param string $version The version.
	 *
	 * @return Schema
	 */
	private function schema(string $slug, string $version): Schema {
		$schema = $this->createMock(Schema::class);
		$schema->method('getSlug')->willReturn($slug);
		$schema->method('getVersion')->willReturn($version);
		$schema->method('getTitle')->willReturn(ucfirst($slug) . ' title');
		$schema->method('getDescription')->willReturn('About ' . $slug);
		$schema->method('getRequired')->willReturn(['title']);
		$schema->method('getProperties')->willReturn(['title' => ['type' => 'string']]);
		return $schema;
	}//end schema()

	/**
	 * The serializer under test.
	 *
	 * @return TemplateRepoSerializer
	 */
	private function serializer(): TemplateRepoSerializer {
		return new TemplateRepoSerializer(schemaMapper: $this->schemaMapper, logger: $this->logger);
	}//end serializer()
}//end class
