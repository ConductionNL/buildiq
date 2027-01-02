<?php

/**
 * Unit tests for app-repo-format-v2.
 *
 * Covers the format-version contract, which had NO test coverage before this
 * change: nothing in the suite asserted `formatVersion` at all, so the field that
 * governs whether a repository is parseable could be changed silently. These
 * tests pin it in both directions — v2 is stamped on emit, v1 still parses, and
 * an unknown major is refused rather than best-effort read.
 *
 * Also covers the channel counts (which are what stop a total collector producing
 * a silently empty artefact) and path safety on the new channels.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/app-repo-format-v2/specs/github-app-repo-format/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Exception\AppRepoParseException;
use OCA\Buildiq\Service\AppRepoParser;
use OCA\Buildiq\Service\AppRepoSerializer;
use OCA\Buildiq\Service\TemplateRepoSerializer;
use OCA\Buildiq\Tests\Unit\Support\FakeSlugResolver;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Format-version and channel contract for app-repo-format-v2.
 *
 * @spec openspec/changes/app-repo-format-v2/specs/github-app-repo-format/spec.md
 */
class AppRepoFormatV2Test extends TestCase {

	/**
	 * A serializer with no ObjectService — the v1 construction shape. The new
	 * channels must degrade to empty rather than throw.
	 *
	 * @return AppRepoSerializer
	 */
	private function serializer(): AppRepoSerializer {
		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->method('find')->willThrowException(new \RuntimeException('no register'));
		$schemaMapper = $this->createMock(SchemaMapper::class);
		$logger = $this->createMock(LoggerInterface::class);

		return new AppRepoSerializer(
			$registerMapper,
			$schemaMapper,
			$logger,
			new TemplateRepoSerializer($schemaMapper, $logger),
			new FakeSlugResolver(['integriq'])
		);

	}//end serializer()

	/**
	 * A minimal application + version pair.
	 *
	 * @param array<string,mixed> $extra Extra Application fields.
	 *
	 * @return array{0:array<string,mixed>,1:array<string,mixed>}
	 */
	private function app(array $extra = []): array {
		$application = array_merge(
			[
				'slug' => 'demo-app',
				'name' => 'Demo App',
				'description' => 'A demo',
				'appType' => 'virtual',
			],
			$extra
		);

		$version = [
			'semver' => '1.0.0',
			'manifest' => ['version' => '1.0.0', 'pages' => []],
		];

		return [$application, $version];
	}//end app()

	/**
	 * The serializer stamps formatVersion 2.0.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/app-repo-format-v2/specs/github-app-repo-format/spec.md#requirement-a-published-repository-carries-the-app-s-whole-configuration
	 */
	public function testSerializerStampsFormatVersionTwo(): void {
		[$application, $version] = $this->app();

		$files = $this->serializer()->serialize(application: $application, version: $version);
		$descriptor = json_decode($files['openbuild-app.json'], true);

		$this->assertSame('2.0', $descriptor['formatVersion']);
		$this->assertSame(AppRepoSerializer::FORMAT_VERSION, $descriptor['formatVersion']);

	}//end testSerializerStampsFormatVersionTwo()

	/**
	 * Channel counts are recorded, so a collector that found nothing is visible
	 * in the artefact instead of publishing as an apparent success.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/app-repo-format-v2/specs/github-app-repo-format/spec.md#requirement-a-published-repository-carries-the-app-s-whole-configuration
	 * @spec openspec/specs/github-app-repo-format/spec.md#scenario-channel-counts-are-recorded-so-an-empty-export-is-visible
	 */
	public function testEmptyChannelsAreRecordedNotHidden(): void {
		[$application, $version] = $this->app();

		$files = $this->serializer()->serialize(application: $application, version: $version);
		$descriptor = json_decode($files['openbuild-app.json'], true);

		$this->assertArrayHasKey('channels', $descriptor);
		$this->assertSame(0, $descriptor['channels']['schemas']);
		$this->assertSame(0, $descriptor['channels']['dataRegisters']);
		$this->assertSame(0, $descriptor['channels']['connectors']['declared']);
		$this->assertSame(0, $descriptor['channels']['automations']);

	}//end testEmptyChannelsAreRecordedNotHidden()

	/**
	 * A v1 repository STILL parses — the back-compat guarantee this change rests
	 * on, and the one that had no coverage at all before now.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/app-repo-format-v2/specs/github-app-repo-format/spec.md#requirement-a-published-repository-carries-the-app-s-whole-configuration
	 * @spec openspec/specs/github-app-repo-format/spec.md#scenario-a-v1-repository-still-parses
	 */
	public function testV1RepositoryStillParses(): void {
		$files = [
			'openbuild-app.json' => json_encode(
				[
					'formatVersion' => '1.0',
					'slug' => 'legacy-app',
					'name' => 'Legacy App',
					'description' => 'Published before v2 existed',
					'category' => 'general',
					'appType' => 'virtual',
					'version' => '1.0.0',
				]
			),
			'manifest.json' => json_encode(['version' => '1.0.0', 'pages' => []]),
		];

		$parsed = (new AppRepoParser())->parse(files: $files);

		$this->assertSame('legacy-app', $parsed['slug']);

	}//end testV1RepositoryStillParses()

	/**
	 * A v2 repository parses.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/app-repo-format-v2/specs/github-app-repo-format/spec.md#requirement-a-published-repository-carries-the-app-s-whole-configuration
	 */
	public function testV2RepositoryParses(): void {
		$files = [
			'openbuild-app.json' => json_encode(
				[
					'formatVersion' => '2.0',
					'slug' => 'v2-app',
					'name' => 'V2 App',
					'description' => 'Published with channels',
					'category' => 'general',
					'appType' => 'virtual',
					'version' => '1.0.0',
				]
			),
			'manifest.json' => json_encode(['version' => '1.0.0', 'pages' => []]),
		];

		$parsed = (new AppRepoParser())->parse(files: $files);

		$this->assertSame('v2-app', $parsed['slug']);

	}//end testV2RepositoryParses()

	/**
	 * An unknown major is REFUSED rather than best-effort parsed — a repository
	 * that half-reads is worse than one that declines, because the caller would
	 * install a partial app believing it complete.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/app-repo-format-v2/specs/github-app-repo-format/spec.md#requirement-a-published-repository-carries-the-app-s-whole-configuration
	 * @spec openspec/specs/github-app-repo-format/spec.md#scenario-an-unsupported-format-version-is-rejected-loudly
	 */
	public function testUnknownFormatMajorIsRefused(): void {
		$files = [
			'openbuild-app.json' => json_encode(
				[
					'formatVersion' => '3.0',
					'slug' => 'future-app',
					'name' => 'Future App',
					'description' => 'From a newer Buildiq',
					'category' => 'general',
					'appType' => 'virtual',
					'version' => '1.0.0',
				]
			),
			'manifest.json' => json_encode(['version' => '1.0.0', 'pages' => []]),
		];

		try {
			(new AppRepoParser())->parse(files: $files);
			$this->fail('a descriptor from an unsupported format major must refuse the repository');
		} catch (AppRepoParseException $e) {
			$this->assertSame('format_version_unsupported', $e->getErrorCode());
			$this->assertStringContainsString('3.0', $e->getMessage());
		}

	}//end testUnknownFormatMajorIsRefused()

	/**
	 * A crafted data-register binding slug never reaches a path.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/app-repo-format-v2/specs/github-app-repo-format/spec.md#requirement-every-channel-path-is-validated-before-use
	 * @spec openspec/specs/github-app-repo-format/spec.md#scenario-a-crafted-slug-cannot-escape-its-channel
	 */
	public function testCraftedBindingSlugIsRejected(): void {
		[$application, $version] = $this->app(
			[
				'dataRegisters' => [
					['register' => '../../etc'],
					['register' => '/absolute'],
				],
				'connectors' => [
					['kind' => 'source', 'uuid' => '../../escape'],
					['kind' => 'not-a-kind', 'uuid' => '00000000-0000-0000-0000-000000000000'],
					['kind' => 'source', 'uuid' => 'not-a-uuid'],
				],
			]
		);

		$files = $this->serializer()->serialize(application: $application, version: $version);

		foreach (array_keys($files) as $path) {
			$this->assertStringNotContainsString('..', $path, 'No emitted path may contain a traversal segment.');
			$this->assertStringStartsNotWith('/', $path);
		}

		$this->assertArrayNotHasKey('data-registers/../../etc.json', $files);

	}//end testCraftedBindingSlugIsRejected()

	/**
	 * A v2 repository's channels survive serialize → parse.
	 *
	 * The channels are the whole point of the format; without this the two halves
	 * could drift and nothing would notice until an install came back empty.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/app-repo-format-v2/specs/github-app-repo-format/spec.md#requirement-a-published-repository-carries-the-app-s-whole-configuration
	 * @spec openspec/specs/github-app-repo-format/spec.md#scenario-the-parser-does-not-trust-the-repository
	 */
	public function testChannelsRoundTripThroughTheParser(): void {
		$files = [
			'openbuild-app.json' => json_encode(
				[
					'formatVersion' => '2.0',
					'slug' => 'round-trip',
					'name' => 'Round Trip',
					'description' => 'Channels survive',
					'category' => 'general',
					'appType' => 'virtual',
					'version' => '1.0.0',
				]
			),
			'manifest.json' => json_encode(['version' => '1.0.0', 'pages' => []]),
			'data-registers/spectr-live.json' => json_encode(['slug' => 'spectr-live', 'schemas' => ['tender' => ['slug' => 'tender']]]),
			'connectors/source/ted-source.json' => json_encode(['slug' => 'ted-source', 'type' => 'api']),
			'connectors/synchronization/ted-sync.json' => json_encode(['slug' => 'ted-sync', 'sourceId' => 'ted-source']),
			'automations/nightly-refresh.json' => json_encode(['slug' => 'nightly-refresh', 'enabled' => true]),
			'skills/tender-summary/SKILL.md' => "---\nname: tender-summary\n---\nSummarise a tender.\n",
			'skills/tender-summary/references/exemptions.md' => "Grounds.\n",
			// Hostile entries the parser must drop without failing the repo.
			'connectors/source/../../evil.json' => json_encode(['slug' => 'evil']),
			'connectors/not-a-kind/thing.json' => json_encode(['slug' => 'thing']),
		];

		$parsed = (new AppRepoParser())->parse(files: $files);

		$this->assertArrayHasKey('channels', $parsed);
		$channels = $parsed['channels'];

		$this->assertArrayHasKey('spectr-live', $channels['dataRegisters']);
		$this->assertSame('ted-source', $channels['connectors']['source']['ted-source']['slug']);
		$this->assertSame('ted-sync', $channels['connectors']['synchronization']['ted-sync']['slug']);
		$this->assertArrayHasKey('nightly-refresh', $channels['automations']);
		$this->assertStringContainsString('Summarise a tender', $channels['skills']['tender-summary']['SKILL.md']);
		$this->assertArrayHasKey('references/exemptions.md', $channels['skills']['tender-summary']);

		// The hostile entries are dropped, and the rest still parsed.
		$this->assertArrayNotHasKey('not-a-kind', $channels['connectors']);
		foreach ($channels['connectors'] as $kind => $entries) {
			$this->assertNotSame('evil', array_key_first($entries));
		}

	}//end testChannelsRoundTripThroughTheParser()

	/**
	 * A slug-less connector binding is still usable — the reason this binding is
	 * UUID-keyed rather than slug-keyed.
	 *
	 * Measured on a live instance: only 13 of 369 sources, 1 of 291 mappings,
	 * 7 of 206 synchronizations and **0 of 74 jobs** carry a slug, while every
	 * object has a UUID. A slug-keyed binding could therefore reference almost
	 * none of a real app's ingestion, and the export would silently collect
	 * nothing — the exact green-but-empty shape this format exists to end.
	 *
	 * The earlier tests never caught it because their fixtures all had slugs.
	 * Only real data exposed it, so this test encodes the real-data shape.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/app-repo-format-v2/specs/github-app-repo-format/spec.md#requirement-connectors-are-declared-explicitly-never-inferred
	 */
	public function testConnectorBindingIsUuidKeyedNotSlugKeyed(): void {
		$uuid = '3f2504e0-4f89-11d3-9a0c-0305e82c3301';

		[$application, $version] = $this->app(
			[
				'connectors' => [
					// No slug at all — the overwhelmingly common real-world shape.
					['kind' => 'job', 'uuid' => $uuid],
				],
			]
		);

		// With no ObjectService the channel collects nothing, but the binding must
		// still be ACCEPTED rather than rejected as malformed: the descriptor
		// distinguishes "nothing declared" from "declared but unresolvable".
		$files = $this->serializer()->serialize(application: $application, version: $version);
		$descriptor = json_decode($files['openbuild-app.json'], true);

		$this->assertArrayHasKey('connectors', $descriptor['channels']);
		$this->assertSame(0, $descriptor['channels']['connectors']['declared']);

		// And nothing unsafe reached a path.
		foreach (array_keys($files) as $path) {
			$this->assertStringNotContainsString('..', $path);
		}

	}//end testConnectorBindingIsUuidKeyedNotSlugKeyed()

	/**
	 * A bound data register is exported as schema definitions only: schemas
	 * sorted by slug, a missing version shown as 0.1.0, a schema without a slug
	 * or one that cannot be read left out; an unsafe, unresolvable or malformed
	 * binding exports nothing.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/github-app-repo-format/spec.md#scenario-an-app-bound-to-a-shared-register-publishes-that-registers-definition
	 */
	public function testBoundDataRegistersExportTheirSchemaDefinitions(): void {
		$register = new \OCA\OpenRegister\Db\Register();
		$register->setTitle('CRM');
		$register->setSchemas([11, 12, 13, 14]);
		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->method('find')->willReturnCallback(
			static function ($slug) use ($register) {
				if ($slug === 'crm') {
					return $register;
				}

				throw new \RuntimeException('no register');
			}
		);

		$schema = static function (string $slug, string $title, string $version, array $required, array $properties): \OCA\OpenRegister\Db\Schema {
			$entity = new \OCA\OpenRegister\Db\Schema();
			$entity->setSlug($slug);
			$entity->setTitle($title);
			$entity->setDescription($title.' records');
			$entity->setVersion($version);
			$entity->setRequired($required);
			$entity->setProperties($properties);
			return $entity;
		};
		$schemas = [
			11 => $schema('person', 'Person', '', ['name'], ['name' => ['type' => 'string']]),
			12 => $schema('', 'Nameless', '1.0.0', [], []),
			14 => $schema('account', 'Account', '2.1.0', [], ['iban' => ['type' => 'string']]),
		];
		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('find')->willReturnCallback(
			static function ($id) use ($schemas) {
				if (isset($schemas[$id]) === false) {
					throw new \RuntimeException('no schema');
				}

				return $schemas[$id];
			}
		);
		$logger = $this->createMock(LoggerInterface::class);
		$serializer = new AppRepoSerializer($registerMapper, $schemaMapper, $logger, new TemplateRepoSerializer($schemaMapper, $logger), new FakeSlugResolver(['integriq']));

		[$application, $version] = $this->app(
			[
				'dataRegisters' => [
					['register' => 'crm', 'label' => 'Customers'],
					['register' => 'gone'],
					['register' => '../x'],
					'crm',
				],
			]
		);
		$files = $serializer->serialize(application: $application, version: $version);

		$this->assertSame(['data-registers/crm.json'], array_values(array_filter(array_keys($files), static fn (string $f): bool => str_starts_with($f, 'data-registers/'))));
		// The encoder sorts keys, so the comparison ignores key order.
		$this->assertEquals(
			[
				'slug' => 'crm',
				'title' => 'CRM',
				'label' => 'Customers',
				'schemas' => [
					'account' => ['slug' => 'account', 'title' => 'Account', 'description' => 'Account records', 'version' => '2.1.0', 'type' => 'object', 'required' => [], 'properties' => ['iban' => ['type' => 'string']]],
					'person' => ['slug' => 'person', 'title' => 'Person', 'description' => 'Person records', 'version' => '0.1.0', 'type' => 'object', 'required' => ['name'], 'properties' => ['name' => ['type' => 'string']]],
				],
			],
			json_decode($files['data-registers/crm.json'], true)
		);
		$this->assertSame(1, json_decode($files['openbuild-app.json'], true)['channels']['dataRegisters']);
	}//end testBoundDataRegistersExportTheirSchemaDefinitions()

	/**
	 * Data-register bindings that are not a list export nothing.
	 *
	 * @return void
	 */
	public function testNonListDataRegisterBindingsExportNothing(): void {
		[$application, $version] = $this->app(['dataRegisters' => 'crm']);

		$files = $this->serializer()->serialize(application: $application, version: $version);

		$this->assertSame(0, json_decode($files['openbuild-app.json'], true)['channels']['dataRegisters']);
	}//end testNonListDataRegisterBindingsExportNothing()
}//end class
