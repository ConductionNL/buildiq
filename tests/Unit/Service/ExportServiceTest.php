<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\DataRegisterExportBundler;
use OCA\Buildiq\Service\ExportAppContentBundler;
use OCA\Buildiq\Service\ExportBundlers;
use OCA\Buildiq\Kernel\Values\ExportContents;
use OCA\Buildiq\Service\ExportService;
use OCA\Buildiq\Kernel\Values\ExportTarget;
use OCA\Buildiq\Service\PlaceholderResolver;
use OCA\Buildiq\Service\RegisterRowReader;
use OCA\Buildiq\Service\ScaffoldOptions;
use OCA\Buildiq\Service\ServerBundleWriter;
use OCA\Buildiq\Service\MobileProjectWriter;
use OCA\Buildiq\Service\IconService;
use OCA\Buildiq\Service\Icon\SvgRasteriser;
use OCP\IURLGenerator;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use OCP\App\IAppManager;
use OCP\Files\IAppData;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ZipArchive;

/**
 * Unit tests for {@see ExportService}.
 *
 * Every test drives one of the three real entry points — generateAppZip(),
 * buildScaffoldMap() or scratchTreeDir(). The pipeline steps (copyTemplate,
 * resolvePlaceholders, packageZip, listFilesSorted, isBinary,
 * prepareScratchDir, getOrCreateAppDataDir, rrmdir,
 * bundleDataRegisterSchemas) are private implementation detail and are
 * asserted through their effect on what those entry points produce, except
 * the two directory-creating branches a warm temp dir hides from them.
 */
final class ExportServiceTest extends TestCase {
	/**
	 * Paths created by the service under test, removed in tearDown().
	 *
	 * @var array<int,string>
	 */
	private array $litter = [];

	protected function tearDown(): void {
		foreach ($this->litter as $path) {
			if (is_dir($path) === true) {
				$this->rrmdir($path);
				continue;
			}

			if (file_exists($path) === true) {
				unlink($path);
			}
		}

		$this->litter = [];
		parent::tearDown();
	}//end tearDown()

	/**
	 * REQ-OBEX-003: the exported tree is the template with every `{{token}}`
	 * resolved against the export context.
	 */
	public function testGenerateAppZipResolvesPlaceholdersAcrossTheTree(): void {
		$entries = $this->export();

		self::assertArrayHasKey('appinfo/info.xml', $entries);
		self::assertStringContainsString('<id>demo-app</id>', $entries['appinfo/info.xml']);
		self::assertStringContainsString('DemoApp', $entries['appinfo/info.xml']);

		foreach ($entries as $relative => $contents) {
			if ($this->hasBinaryExtension($relative) === true) {
				continue;
			}

			self::assertDoesNotMatchRegularExpression(
				'/\{\{[a-zA-Z]+\}\}/',
				$contents,
				'Unresolved placeholder left in ' . $relative
			);
		}
	}//end testGenerateAppZipResolvesPlaceholdersAcrossTheTree()

	/**
	 * REQ-BQSD-001, REQ-BQSD-003, REQ-BQSD-004: an own-server export carries
	 * deploy/ with the app id and the builder's OpenRegister version filled in,
	 * no buildiq and no password, and the README points at it.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/standalone-server-bundle/spec.md#scenario-a-maker-exports-the-permit-app-to-run-on-its-own-server
	 *
	 * @spec openspec/specs/standalone-server-bundle/spec.md#scenario-a-server-without-a-database-password-refuses-to-start
	 *
	 * @spec openspec/specs/standalone-server-bundle/spec.md#scenario-the-bundle-names-the-openregister-version
	 */
	public function testServerBundleLandsInDeployWithTheAppAndVersionsFilledIn(): void {
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getAppVersion')->with('openregister')->willReturn('1.14.2');
		$service = $this->buildService(serverBundleWriter: new ServerBundleWriter($appManager));

		$entries = $this->export(service: $service, includeServerBundle: true);

		foreach (['Dockerfile', 'compose.yaml', '.env.example', 'README.md', 'install-apps.sh', 'enable-apps.sh'] as $file) {
			self::assertArrayHasKey('deploy/' . $file, $entries);
			self::assertDoesNotMatchRegularExpression('/\{\{[a-zA-Z]+\}\}/', $entries['deploy/' . $file], 'unresolved placeholder in deploy/' . $file);
			self::assertStringNotContainsStringIgnoringCase('buildiq', $entries['deploy/' . $file], 'deploy/' . $file . ' names buildiq');
		}

		self::assertStringContainsString('OPENREGISTER_VERSION=1.14.2', $entries['deploy/.env.example']);
		self::assertStringContainsString('The app was built on OpenRegister 1.14.2.', $entries['deploy/README.md']);
		self::assertStringContainsString('name: demo-app', $entries['deploy/compose.yaml']);
		self::assertStringContainsString('${POSTGRES_PASSWORD:?', $entries['deploy/compose.yaml']);
		self::assertStringContainsString('${NEXTCLOUD_ADMIN_PASSWORD:?', $entries['deploy/compose.yaml']);
		self::assertMatchesRegularExpression('/^(NEXTCLOUD_ADMIN_PASSWORD|POSTGRES_PASSWORD)=$/m', $entries['deploy/.env.example']);
		self::assertStringContainsString('app:enable demo-app', $entries['deploy/enable-apps.sh']);
		self::assertStringContainsString('deploy/README.md', $entries['README.md']);
	}//end testServerBundleLandsInDeployWithTheAppAndVersionsFilledIn()

	/**
	 * REQ-BQSD-002: an exported app carries neither composer.lock nor
	 * package-lock.json, so the Dockerfile must build without them: `npm ci`
	 * refuses to run without a lock, and `composer install` without a lock
	 * resolves require-dev (phpqa needs ext-xsl, absent from composer:2).
	 * Found in the apps-standalone-deploy T07 live run.
	 *
	 * @spec openspec/changes/archive/2026-11-29-apps-standalone-deploy/tasks.md#T07
	 *
	 * @return void
	 */
	public function testServerBundleDockerfileBuildsWithoutLockfiles(): void {
		$appManager = $this->createMock(type: IAppManager::class);
		$appManager->method('getAppVersion')->with('openregister')->willReturn('1.14.2');
		$service = $this->buildService(serverBundleWriter: new ServerBundleWriter(appManager: $appManager));

		$entries = $this->export(service: $service, includeServerBundle: true);

		self::assertArrayNotHasKey(key: 'composer.lock', array: $entries);
		self::assertArrayNotHasKey(key: 'package-lock.json', array: $entries);

		$dockerfile = $entries['deploy/Dockerfile'];
		self::assertStringContainsString(needle: 'if [ -f composer.lock ]', haystack: $dockerfile);
		self::assertStringContainsString(needle: 'unset($c["require-dev"])', haystack: $dockerfile);
		self::assertStringContainsString(needle: 'COMPOSER=composer.runtime.json composer update --no-dev', haystack: $dockerfile);
		self::assertStringContainsString(needle: 'if [ -f package-lock.json ]; then npm ci; else npm install', haystack: $dockerfile);
		self::assertDoesNotMatchRegularExpression(
			pattern: '/^RUN npm ci &&/m',
			string: $dockerfile,
			message: 'bare npm ci fails without a package-lock.json'
		);
	}//end testServerBundleDockerfileBuildsWithoutLockfiles()

	/**
	 * REQ-BQSD-002: an exported app imports its registers on its first
	 * install, not only on upgrades. Nextcloud runs only `<install>` repair
	 * steps when an app is first enabled, so the step must be listed there
	 * as well as under `<post-migration>`. Found in the apps-standalone-deploy
	 * T07 live run: the own-server Nextcloud came up with no app register.
	 *
	 * @spec openspec/changes/archive/2026-11-29-apps-standalone-deploy/tasks.md#T07
	 *
	 * @return void
	 */
	public function testExportedAppImportsItsRegistersOnFirstInstall(): void {
		$entries = $this->export(service: $this->buildService());

		self::assertArrayHasKey(key: 'appinfo/info.xml', array: $entries);
		$info = simplexml_load_string($entries['appinfo/info.xml']);
		self::assertNotFalse(condition: $info);

		foreach (['install', 'post-migration'] as $list) {
			$steps = array_map('strval', $info->xpath('/info/repair-steps/' . $list . '/step'));
			$import = array_values(array_filter($steps, static fn (string $step): bool => str_ends_with($step, '\Repair\InitializeSettings')));
			self::assertCount(expectedCount: 1, haystack: $import, message: 'InitializeSettings is not a ' . $list . ' repair step');
			self::assertStringNotContainsString(needle: 'AppTemplate', haystack: $import[0], message: 'unresolved template namespace in ' . $list);
		}
	}//end testExportedAppImportsItsRegistersOnFirstInstall()

	/**
	 * REQ-BQSD-001: without the flag there is no deploy/ folder, even when
	 * the writer is wired.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/standalone-server-bundle/spec.md#scenario-a-plain-zip-export-carries-no-server-bundle
	 *
	 * @spec openspec/specs/standalone-server-bundle/spec.md#scenario-other-exports-carry-no-server-bundle-either
	 */
	public function testExportWithoutTheServerBundleHasNoDeployFolder(): void {
		$service = $this->buildService(serverBundleWriter: new ServerBundleWriter($this->createMock(IAppManager::class)));

		$entries = $this->export(service: $service);

		self::assertSame([], array_values(array_filter(array_keys($entries), static fn (string $path): bool => str_starts_with($path, 'deploy/'))));
	}//end testExportWithoutTheServerBundleHasNoDeployFolder()

	/**
	 * A freshly built archive must not already be older than the window the
	 * cleanup job purges by.
	 *
	 * `CleanupExpiredExports` unlinks any ZIP where
	 * `time() - filemtime($zip) > 86400`. The exporter used to `touch()` the
	 * finished archive to its deterministic 2026-01-01 timestamp, which made
	 * every archive roughly 22 million seconds old the moment it was written,
	 * so the next cleanup pass deleted it while the ExportJob still read
	 * "Succeeded" and still offered a Download ZIP button.
	 *
	 * The second assertion is the control: it pins the reason the `touch()`
	 * was there in the first place. Entry timestamps INSIDE the archive stay
	 * deterministic, because those are the bytes that have to match between
	 * two exports of the same tree. Deleting the whole determinism story to
	 * fix the expiry would pass the first assertion and fail this one.
	 *
	 * @return void
	 */
	public function testGeneratedZipIsNotBornOlderThanTheCleanupWindow(): void {
		$jobUuid = 'unit-' . bin2hex(random_bytes(6));
		$zipPath = $this->buildService()->generateAppZip(
			target: new ExportTarget(applicationUuid: 'app-uuid', versionSlug: '1.2.3', jobUuid: $jobUuid),
			contents: new ExportContents(context: $this->context(), dataRegisters: [], source: null)
		);
		$this->litter[] = $zipPath;
		$this->litter[] = sys_get_temp_dir() . '/buildiq-work/' . $jobUuid;

		self::assertFileExists(filename: $zipPath);

		$age = time() - (int)filemtime($zipPath);
		self::assertLessThan(
			maximum: 86400,
			actual: $age,
			message: 'a just-written export archive is already past the cleanup window, so the next pass deletes it'
		);

		$zip = new ZipArchive();
		self::assertTrue(condition: $zip->open($zipPath) === true);
		$entryStamps = [];
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$stat = $zip->statIndex($i);
			if ($stat !== false) {
				$entryStamps[] = (int)$stat['mtime'];
			}
		}

		$zip->close();

		self::assertNotEmpty(actual: $entryStamps);
		self::assertSame(
			expected: [1767225600],
			actual: array_values(array_unique($entryStamps)),
			message: 'archive entries must keep the single deterministic timestamp that makes two exports byte-identical'
		);
	}//end testGeneratedZipIsNotBornOlderThanTheCleanupWindow()

	/**
	 * REQ-OBEX-008: archive entries are written in a stable, case-sensitive
	 * ASCII sort, so two exports of the same tree line up entry-for-entry.
	 */
	public function testGenerateAppZipOrdersArchiveEntriesLexicographically(): void {
		$names = array_keys($this->export());

		$sorted = $names;
		sort($sorted, SORT_STRING);

		self::assertSame($sorted, $names, 'ZIP entries must be in stable ASCII order');
		self::assertNotEmpty($names);
	}//end testGenerateAppZipOrdersArchiveEntriesLexicographically()

	/**
	 * The register file is renamed with the app, because the resolved
	 * SettingsService reads `<app_id>_register.json`.
	 */
	public function testGenerateAppZipRenamesTheRegisterFileTheAppReads(): void {
		$entries = $this->export();

		self::assertArrayHasKey('lib/Settings/demo_app_register.json', $entries);
		self::assertArrayNotHasKey('lib/Settings/app_template_register.json', $entries);
		self::assertStringContainsString("Settings/demo_app_register.json'", $entries['lib/Service/SettingsService.php']);
	}//end testGenerateAppZipRenamesTheRegisterFileTheAppReads()

	/**
	 * With a source application, the archive carries its pages and schemas,
	 * not the template's empty manifest and example schema.
	 */
	public function testGenerateAppZipCarriesTheApplicationContent(): void {
		$bundler = $this->createMock(ExportAppContentBundler::class);
		$bundler->expects(self::once())
			->method('bundle')
			->with(
				self::anything(),
				['application' => ['slug' => 'demo-app'], 'version' => ['slug' => 'development'], 'includeSeedData' => true],
				'demo-app',
				'1.2.3'
			)
			->willReturnCallback(
				static function (string $rootDir): array {
					file_put_contents($rootDir . '/manifest.json', '{"pages":[{"id":"Home"}]}');
					return ['pages' => 1, 'menu' => 0, 'schemas' => 0, 'records' => 0];
				}
			);

		$service = $this->buildService(contentBundler: $bundler);
		$entries = $this->export(
			service: $service,
			source: ['application' => ['slug' => 'demo-app'], 'version' => ['slug' => 'development'], 'includeSeedData' => true]
		);

		self::assertSame('{"pages":[{"id":"Home"}]}', $entries['manifest.json']);
		self::assertSame(['pages' => 1, 'menu' => 0, 'schemas' => 0, 'records' => 0], $service->lastContent());
	}//end testGenerateAppZipCarriesTheApplicationContent()

	/**
	 * An app with a bound flow and an agent pointing at it exports both
	 * definitions into the produced ZIP: the flow under its UUID with its
	 * graph, the agent under its id without the OpenRegister envelope.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-export-completeness/spec.md#scenario-an-operator-exports-an-app-with-its-flows-and-agents
	 */
	public function testTheZipCarriesTheBoundFlowAndTheAppsAgent(): void {
		$uuid = '6b14a1fd-0cab-40c0-a3e7-7fea3be29bdc';
		$flow = new \OCA\OpenRegister\Db\Flow();
		$flow->setUuid($uuid);
		$flow->setName('Intake');
		$flow->setNodes([['id' => 'start', 'type' => 'openregister.trigger-schedule']]);
		$flow->setEdges([]);
		$flowMapper = $this->createMock(\OCA\OpenRegister\Db\FlowMapper::class);
		$flowMapper->method('findByUuid')->with($uuid)->willReturn($flow);
		$agents = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$agents->method('findAll')->willReturn([['@self' => ['id' => 'agent-1'], 'name' => 'Intake helper', 'applicationSlug' => 'toezicht']]);
		$service = $this->buildService(
			flowAndAgentBundler: new \OCA\Buildiq\Service\FlowAndAgentExportBundler(
				$flowMapper,
				$agents,
				appManager: $this->createMock(type: \OCP\App\IAppManager::class),
				logger: new NullLogger()
			)
		);

		$entries = $this->export(service: $service, flows: [['flow' => $uuid]]);

		$flowFile = 'lib/Settings/flows/' . $uuid . '.json';
		$agentFile = 'lib/Settings/agents/agent-1.json';
		self::assertArrayHasKey($flowFile, $entries);
		self::assertArrayHasKey($agentFile, $entries);
		$writtenFlow = json_decode($entries[$flowFile], true);
		self::assertSame($uuid, $writtenFlow['uuid']);
		self::assertSame([['id' => 'start', 'type' => 'openregister.trigger-schedule']], $writtenFlow['nodes']);
		$writtenAgent = json_decode($entries[$agentFile], true);
		self::assertSame('Intake helper', $writtenAgent['name']);
		self::assertArrayNotHasKey('@self', $writtenAgent);
		self::assertSame([], $service->lastSkipped());
	}//end testTheZipCarriesTheBoundFlowAndTheAppsAgent()

	/**
	 * The snapshot bookkeeping files are artefacts of Buildiq, not of the
	 * produced app, and must never reach the exported tree.
	 */
	public function testGenerateAppZipOmitsSnapshotHelperFiles(): void {
		$entries = $this->export();

		self::assertArrayNotHasKey('.snapshot-meta.json', $entries);
		self::assertArrayNotHasKey('.path-manifest.txt', $entries);
	}//end testGenerateAppZipOmitsSnapshotHelperFiles()

	/**
	 * REQ (buildiq-exporter, data-registers-runtime): bound data
	 * registers' schema definitions are bundled into every export.
	 */
	public function testGenerateAppZipBundlesSchemaDefsForBoundRegister(): void {
		$register = $this->buildRegisterMock(schemaIds: [42]);
		$schema = $this->buildSchemaMock(
			slug: 'spectr-company',
			title: 'Company',
			required: ['name'],
			properties: ['name' => ['type' => 'string']]
		);

		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->method('find')->with('spectr')->willReturn($register);

		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('find')->with(42)->willReturn($schema);

		$entries = $this->export(
			dataRegisters: [['register' => 'spectr']],
			service: $this->buildService(registerMapper: $registerMapper, schemaMapper: $schemaMapper)
		);

		self::assertArrayHasKey('lib/Settings/data-registers/spectr.schema.json', $entries);

		$decoded = json_decode($entries['lib/Settings/data-registers/spectr.schema.json'], true);
		self::assertArrayHasKey('spectr-company', $decoded['components']['schemas']);
		self::assertSame('Company', $decoded['components']['schemas']['spectr-company']['title']);
		self::assertSame(['name'], $decoded['components']['schemas']['spectr-company']['required']);
		self::assertSame(
			['name' => ['type' => 'string']],
			$decoded['components']['schemas']['spectr-company']['properties']
		);

		// Namespaced away from an app-owned-looking filename (Decision 5).
		self::assertArrayNotHasKey('lib/Settings/spectr_register.json', $entries);
	}//end testGenerateAppZipBundlesSchemaDefsForBoundRegister()

	/**
	 * REQ (buildiq-exporter, data-registers-runtime): row data is only
	 * bundled when a binding's `includeData` is explicitly true.
	 */
	public function testGenerateAppZipWritesSeedDataOnlyWhenIncludeDataTrue(): void {
		$register = $this->buildRegisterMock(schemaIds: [42]);
		$schema = $this->buildSchemaMock(slug: 'spectr-company', title: 'Company', required: [], properties: []);

		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->method('find')->with('spectr')->willReturn($register);

		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('find')->with(42)->willReturn($schema);

		$objectService = $this->createMock(ObjectServiceInterface::class);
		$objectService->method('searchObjects')->willReturn([
			['id' => 'row-1', 'name' => 'Acme'],
			['id' => 'row-2', 'name' => 'Beta'],
		]);

		$entries = $this->export(
			dataRegisters: [['register' => 'spectr', 'includeData' => true]],
			service: $this->buildService(
				registerMapper: $registerMapper,
				schemaMapper: $schemaMapper,
				objectService: $objectService
			)
		);

		self::assertArrayHasKey('lib/Settings/data-registers/spectr.schema.json', $entries);
		self::assertArrayHasKey('lib/Settings/data-registers/spectr.seed-data.json', $entries);

		$decodedSeed = json_decode($entries['lib/Settings/data-registers/spectr.seed-data.json'], true);
		self::assertArrayHasKey('_comment', $decodedSeed);
		self::assertCount(2, $decodedSeed['objects']);
		self::assertSame('Acme', $decodedSeed['objects'][0]['name']);
	}//end testGenerateAppZipWritesSeedDataOnlyWhenIncludeDataTrue()

	/**
	 * The seed-data fixture carries the register's rows, read per schema.
	 *
	 * The test above cannot see this defect, because its double answers the
	 * same two rows to any query at all. In production the bundler asked
	 * `@self.register` with no `@self.schema`, which OpenRegister answers
	 * `[]` to whatever the register holds, so every includeData export
	 * shipped `"objects": []` — a fixture that reads exactly like a register
	 * with nothing in it, for a toggle the admin had just switched on.
	 *
	 * The double here answers only the register+schema pair that actually
	 * holds the rows. Mutation check, run 2026-09-19: drop
	 * `'schema' => $schemaId` from the query RegisterRowReader emits, and the
	 * assertCount below reddens with "the exported fixture must carry the
	 * register's rows, not an empty list / actual size 0 matches expected
	 * size 1" — the assertion, not a setup line.
	 *
	 * @return void
	 */
	public function testSeedDataFixtureCarriesRowsReadPerSchema(): void {
		$register = $this->buildRegisterMock(schemaIds: [42]);
		$schema = $this->buildSchemaMock(slug: 'spectr-company', title: 'Company', required: [], properties: []);

		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->method('find')->with('spectr')->willReturn($register);

		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('find')->with(42)->willReturn($schema);

		$objectService = $this->createMock(ObjectServiceInterface::class);
		$objectService->method('searchObjects')->willReturnCallback(
			static function (array $query): array {
				// OpenRegister resolves its table from the PAIR. A query that
				// names only the register reaches no table and answers [].
				if (isset($query['@self']['schema']) === false) {
					return [];
				}

				if ((string)$query['@self']['register'] !== '7' || (string)$query['@self']['schema'] !== '42') {
					return [];
				}

				return [['id' => 'row-1', 'name' => 'Acme']];
			}
		);

		$entries = $this->export(
			dataRegisters: [['register' => 'spectr', 'includeData' => true]],
			service: $this->buildService(
				registerMapper: $registerMapper,
				schemaMapper: $schemaMapper,
				objectService: $objectService
			)
		);

		$decodedSeed = json_decode($entries['lib/Settings/data-registers/spectr.seed-data.json'], true);

		self::assertCount(
			1,
			$decodedSeed['objects'],
			'the exported fixture must carry the register\'s rows, not an empty list'
		);
		self::assertSame('Acme', $decodedSeed['objects'][0]['name']);
	}//end testSeedDataFixtureCarriesRowsReadPerSchema()

	/**
	 * REQ (buildiq-exporter, data-registers-runtime): includeData omitted
	 * (or explicitly false) defaults to schema-defs-only — no seed-data file,
	 * and no row read against OpenRegister at all.
	 */
	public function testGenerateAppZipOmitsSeedDataWhenIncludeDataAbsent(): void {
		$register = $this->buildRegisterMock(schemaIds: [42]);
		$schema = $this->buildSchemaMock(slug: 'spectr-company', title: 'Company', required: [], properties: []);

		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->method('find')->with('spectr')->willReturn($register);

		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('find')->with(42)->willReturn($schema);

		$objectService = $this->createMock(ObjectServiceInterface::class);
		$objectService->expects(self::never())->method('searchObjects');

		// No dataRegisters[].includeData at all — the request body omitted it.
		$entries = $this->export(
			dataRegisters: [['register' => 'spectr']],
			service: $this->buildService(
				registerMapper: $registerMapper,
				schemaMapper: $schemaMapper,
				objectService: $objectService
			)
		);

		self::assertArrayHasKey('lib/Settings/data-registers/spectr.schema.json', $entries);
		self::assertArrayNotHasKey('lib/Settings/data-registers/spectr.seed-data.json', $entries);
	}//end testGenerateAppZipOmitsSeedDataWhenIncludeDataAbsent()

	/**
	 * REQ (buildiq-exporter): an Application with no `dataRegisters`
	 * produces an export tree with no `lib/Settings/data-registers/`
	 * entries at all — and never touches OpenRegister.
	 */
	public function testGenerateAppZipWritesNoDataRegisterDirectoryWhenNoneBound(): void {
		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->expects(self::never())->method('find');

		$entries = $this->export(
			dataRegisters: [],
			service: $this->buildService(registerMapper: $registerMapper)
		);

		$bundled = array_filter(
			array_keys($entries),
			static fn (string $path): bool => str_starts_with($path, 'lib/Settings/data-registers/')
		);

		self::assertSame([], array_values($bundled));
	}//end testGenerateAppZipWritesNoDataRegisterDirectoryWhenNoneBound()

	/**
	 * Non-Goal precedent: a `dataRegisters[].register` slug that does not
	 * resolve in OR (dangling reference) is skipped silently — nothing is
	 * bundled for it, and it does not block other, resolvable bindings.
	 */
	public function testGenerateAppZipSkipsDanglingRegisterReference(): void {
		$goodRegister = $this->buildRegisterMock(schemaIds: [1]);
		$goodSchema = $this->buildSchemaMock(slug: 'ok-schema', title: 'Ok', required: [], properties: []);

		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper
			->method('find')
			->willReturnCallback(function (string $slug) use ($goodRegister) {
				if ($slug === 'ghost-register') {
					throw new \RuntimeException('not found');
				}

				return $goodRegister;
			});

		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('find')->with(1)->willReturn($goodSchema);

		$entries = $this->export(
			dataRegisters: [
				['register' => 'ghost-register'],
				['register' => 'spectr'],
			],
			service: $this->buildService(registerMapper: $registerMapper, schemaMapper: $schemaMapper)
		);

		self::assertArrayNotHasKey('lib/Settings/data-registers/ghost-register.schema.json', $entries);
		self::assertArrayHasKey('lib/Settings/data-registers/spectr.schema.json', $entries);
	}//end testGenerateAppZipSkipsDanglingRegisterReference()

	/**
	 * buildScaffoldMap() returns the same resolved tree as an in-memory map,
	 * carrying the NC-app files that make a config-set repo app-store
	 * installable and standalone on nc-vue.
	 */
	public function testBuildScaffoldMapProducesAnInstallableStandaloneApp(): void {
		$map = $this->buildService()->buildScaffoldMap(context: $this->context());

		$this->assertArrayHasKey('appinfo/info.xml', $map);
		$this->assertArrayHasKey('package.json', $map);
		$this->assertArrayHasKey('src/main.js', $map);

		// Placeholders resolved to the app.
		$this->assertStringContainsString('demo-app', $map['appinfo/info.xml']);
		// The build packages the nc-vue stack itself.
		$this->assertStringContainsString('@conduction/nextcloud-vue', $map['package.json']);
		// OpenRegister is declared its data-layer dependency.
		$this->assertStringContainsString('OpenRegister', $map['appinfo/info.xml']);
	}//end testBuildScaffoldMapProducesAnInstallableStandaloneApp()

	/**
	 * buildScaffoldMap() bundles the bound data registers' schemas into the
	 * map, and adds nothing else to the plain scaffold for them.
	 */
	public function testBuildScaffoldMapBundlesBoundDataRegisters(): void {
		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->method('find')->willReturn($this->buildRegisterMock(schemaIds: [1]));
		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('find')->with(1)->willReturn($this->buildSchemaMock(slug: 'ok-schema', title: 'Ok', required: [], properties: []));
		$service = $this->buildService(registerMapper: $registerMapper, schemaMapper: $schemaMapper);

		$plain = $service->buildScaffoldMap(context: $this->context());
		$bound = $service->buildScaffoldMap(
			context: $this->context(),
			options: new ScaffoldOptions(dataRegisters: [['register' => 'spectr']], applicationSlug: 'demo-app')
		);

		self::assertSame(['lib/Settings/data-registers/spectr.schema.json'], array_values(array_diff(array_keys($bound), array_keys($plain))));
		self::assertSame([], array_diff(array_keys($plain), array_keys($bound)));
		self::assertStringContainsString('ok-schema', $bound['lib/Settings/data-registers/spectr.schema.json']);
	}//end testBuildScaffoldMapBundlesBoundDataRegisters()

	/**
	 * buildScaffoldMap() stages on disk but hands back only the map — it must
	 * leave no scratch tree behind, on the success path or on the throw path.
	 */
	public function testBuildScaffoldMapRemovesItsScratchDirectory(): void {
		$appId = 'cleanup-' . bin2hex(random_bytes(4));
		$context = $this->context();
		$context['appId'] = $appId;

		$map = $this->buildService()->buildScaffoldMap(context: $context);

		self::assertNotSame([], $map);
		self::assertSame(
			[],
			glob(sys_get_temp_dir() . '/buildiq-work/scaffold-' . $appId . '-*'),
			'buildScaffoldMap() must remove its scratch tree'
		);
	}//end testBuildScaffoldMapRemovesItsScratchDirectory()

	/**
	 * scratchTreeDir() is the pure, job-scoped path resolver RunExportJob uses
	 * to hand the generated tree to the GitHub push target: deterministic,
	 * distinct per job, and it never creates or wipes the directory itself.
	 */
	public function testScratchTreeDirIsAPureJobScopedPathResolver(): void {
		$service = $this->buildService();
		$jobUuid = 'probe-' . bin2hex(random_bytes(4));

		$path = $service->scratchTreeDir(jobUuid: $jobUuid);

		self::assertSame(sys_get_temp_dir() . '/buildiq-work/' . $jobUuid, $path);
		self::assertSame($path, $service->scratchTreeDir(jobUuid: $jobUuid));
		self::assertNotSame($path, $service->scratchTreeDir(jobUuid: $jobUuid . '-other'));
		self::assertDirectoryDoesNotExist($path);
	}//end testScratchTreeDirIsAPureJobScopedPathResolver()

	/**
	 * Run a real export and return the archive as `path => contents`.
	 *
	 * @param array<int,mixed> $dataRegisters Bindings handed to the export.
	 * @param ExportService|null $service Service under test.
	 *
	 * @return array<string,string> Archive entries, in archive order.
	 */
	private function export(
		array $dataRegisters = [],
		?ExportService $service = null,
		?array $source = null,
		bool $includeServerBundle = false,
		?string $mobileBundleId = null,
		array $flows = [],
	): array {
		$jobUuid = 'unit-' . bin2hex(random_bytes(6));

		$zipPath = ($service ?? $this->buildService())->generateAppZip(
			target: new ExportTarget(applicationUuid: 'app-uuid', versionSlug: '1.2.3', jobUuid: $jobUuid, applicationSlug: 'toezicht'),
			contents: new ExportContents(context: $this->context(), dataRegisters: $dataRegisters, flows: $flows, source: $source),
			includeServerBundle: $includeServerBundle,
			mobileBundleId: $mobileBundleId
		);

		$this->litter[] = $zipPath;
		$this->litter[] = sys_get_temp_dir() . '/buildiq-work/' . $jobUuid;

		self::assertFileExists($zipPath);

		$entries = [];
		$zip = new ZipArchive();
		self::assertTrue($zip->open($zipPath) === true);
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$name = (string)$zip->getNameIndex($i);
			$entries[$name] = (string)$zip->getFromIndex($i);
		}

		$zip->close();
		return $entries;
	}//end export()

	/**
	 * The placeholder context used by every export in this class.
	 *
	 * @return array<string,string> Context map.
	 */
	private function context(): array {
		return [
			'appId' => 'demo-app',
			'appNamespace' => 'DemoApp',
			'appName' => 'Demo App',
			'appDescription' => 'Exported from Buildiq',
			'appVersion' => '1.2.3',
			'authorName' => 'Dev',
			'authorEmail' => 'dev@conduction.nl',
			'license' => 'agpl',
		];
	}//end context()

	/**
	 * The test's own view of which exported files are binary assets.
	 *
	 * Deliberately the test's own list, not the service's — asking the service
	 * what to skip would make the assertion agree with itself.
	 *
	 * @param string $path Relative path inside the export.
	 *
	 * @return bool True when the file is a binary asset.
	 */
	private function hasBinaryExtension(string $path): bool {
		$binary = ['png', 'jpg', 'jpeg', 'gif', 'svg', 'ico', 'webp', 'zip', 'gz', 'tar', 'phar'];
		return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), $binary, true);
	}//end hasBinaryExtension()

	private function buildService(
		?RegisterMapper $registerMapper = null,
		?SchemaMapper $schemaMapper = null,
		?ObjectServiceInterface $objectService = null,
		?ExportAppContentBundler $contentBundler = null,
		?ServerBundleWriter $serverBundleWriter = null,
		?MobileProjectWriter $mobileProjectWriter = null,
		?\OCA\Buildiq\Service\FlowAndAgentExportBundler $flowAndAgentBundler = null,
	): ExportService {
		$appData = $this->createStub(IAppData::class);
		$bundler = new DataRegisterExportBundler(
			$registerMapper ?? $this->createMock(RegisterMapper::class),
			$schemaMapper ?? $this->createMock(SchemaMapper::class),
			new NullLogger(),
			new RegisterRowReader($objectService ?? $this->createMock(ObjectServiceInterface::class))
		);

		return new ExportService(
			appData: $appData,
			placeholderResolver: new PlaceholderResolver(),
			logger: new NullLogger(),
			bundlers: new ExportBundlers(
				dataRegisterBundler: $bundler,
				flowAndAgentBundler: $flowAndAgentBundler ?? new \OCA\Buildiq\Service\FlowAndAgentExportBundler(
					$this->createMock(\OCA\OpenRegister\Db\FlowMapper::class),
					$this->createMock(\OCA\OpenRegister\Service\ObjectService::class),
					appManager: $this->createMock(type: \OCP\App\IAppManager::class),
					logger: new NullLogger()
				),
				contentBundler: $contentBundler,
				serverBundleWriter: $serverBundleWriter,
				mobileProjectWriter: $mobileProjectWriter
			)
		);
	}//end buildService()

	/**
	 * Build a Register mock resolving the given schema ids.
	 *
	 * @param array<int,int> $schemaIds Schema ids the register carries.
	 *
	 * @return Register&\PHPUnit\Framework\MockObject\MockObject
	 */
	private function buildRegisterMock(array $schemaIds): Register {
		$register = $this->createMock(Register::class);
		$register->method('getId')->willReturn(7);
		$register->method('getSchemas')->willReturn($schemaIds);
		return $register;
	}//end buildRegisterMock()

	/**
	 * Build a Schema mock with the given definition fields.
	 *
	 * @param string $slug Schema slug.
	 * @param string $title Schema title.
	 * @param array<int,string> $required Required property names.
	 * @param array<string,mixed> $properties JSON Schema properties map.
	 *
	 * @return Schema&\PHPUnit\Framework\MockObject\MockObject
	 */
	private function buildSchemaMock(string $slug, string $title, array $required, array $properties): Schema {
		$schema = $this->createMock(Schema::class);
		$schema->method('getSlug')->willReturn($slug);
		$schema->method('getTitle')->willReturn($title);
		$schema->method('getDescription')->willReturn('A ' . $title . ' record.');
		$schema->method('getRequired')->willReturn($required);
		$schema->method('getProperties')->willReturn($properties);
		return $schema;
	}//end buildSchemaMock()

	private function rrmdir(string $dir): void {
		if (is_dir($dir) === false) {
			return;
		}

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ($iterator as $entry) {
			if ($entry->isDir() === true) {
				rmdir((string)$entry->getPathname());
			} else {
				unlink((string)$entry->getPathname());
			}
		}

		rmdir($dir);
	}//end rrmdir()
	/**
	 * A mobile app project writer for https://cloud.example.nl, whose icon is a PNG.
	 *
	 * @return MobileProjectWriter
	 */
	private function mobileWriter(): MobileProjectWriter {
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->with('buildiq.dashboard.run', ['slug' => 'toezicht'])
			->willReturn('https://cloud.example.nl/index.php/apps/buildiq/run/toezicht/');
		$stream = fopen('php://memory', 'r+');
		fwrite($stream, "\x89PNG-icon");
		rewind($stream);
		$icons = $this->createMock(IconService::class);
		$icons->method('getIconStream')->with('toezicht', false)->willReturn(['stream' => $stream, 'mimeType' => 'image/png']);

		return new MobileProjectWriter($urls, $icons, $this->createMock(SvgRasteriser::class));
	}//end mobileWriter()

	/**
	 * REQ-BQOM-006: with "Mobile app project" on, the archive holds mobile/ with the project, the icons and a
	 * README, and the project's only allowed origin is this instance.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-28-pages-installable-offline-and-mobile/tasks.md#T08
	 */
	public function testTheMobileAppProjectLandsInMobileWithThisInstanceAsItsOnlyOrigin(): void {
		$entries = $this->export(service: $this->buildService(mobileProjectWriter: $this->mobileWriter()), mobileBundleId: '');

		foreach (['capacitor.config.json', 'package.json', 'README.md', 'www/index.html', 'resources/icon.png', 'resources/splash.png'] as $file) {
			self::assertArrayHasKey('mobile/' . $file, $entries);
		}

		$config = json_decode($entries['mobile/capacitor.config.json'], true);
		self::assertSame('nl.cloudexamplenl.toezicht', $config['appId']);
		self::assertSame('Demo App', $config['appName']);
		self::assertSame('https://cloud.example.nl/index.php/apps/buildiq/run/toezicht/', $config['server']['url']);
		self::assertSame(['cloud.example.nl'], $config['server']['allowNavigation']);
		self::assertFalse($config['server']['cleartext']);
		self::assertSame("\x89PNG-icon", $entries['mobile/resources/icon.png']);
		self::assertStringContainsString('Sign and publish', $entries['mobile/README.md']);
	}//end testTheMobileAppProjectLandsInMobileWithThisInstanceAsItsOnlyOrigin()

	/**
	 * Without the choice there is no mobile/ folder, even when the writer is wired.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-28-pages-installable-offline-and-mobile/tasks.md#T08
	 */
	public function testExportWithoutTheMobileProjectHasNoMobileFolder(): void {
		$entries = $this->export(service: $this->buildService(mobileProjectWriter: $this->mobileWriter()));

		self::assertSame([], array_values(array_filter(array_keys($entries), static fn (string $path): bool => str_starts_with($path, 'mobile/'))));
	}//end testExportWithoutTheMobileProjectHasNoMobileFolder()

	/**
	 * A staging area or scratch destination that does not exist yet is
	 * created, and the template is copied into the new destination.
	 *
	 * @return void
	 */
	public function testMissingStagingAndScratchDirectoriesAreCreated(): void {
		$service = $this->buildService();

		$name  = 'cov-' . bin2hex(random_bytes(4));
		$local = (new \ReflectionMethod(ExportService::class, 'getOrCreateAppDataDir'))->invoke($service, $name);
		self::assertSame(sys_get_temp_dir() . '/buildiq-' . $name, $local);
		self::assertDirectoryExists($local);
		rmdir($local);

		$source = sys_get_temp_dir() . '/buildiq-cov-src-' . bin2hex(random_bytes(4));
		mkdir($source);
		file_put_contents($source . '/a.txt', 'hello');
		file_put_contents($source . '/.snapshot-meta.json', '{}');
		$dest = sys_get_temp_dir() . '/buildiq-cov-dest-' . bin2hex(random_bytes(4)) . '/nested';

		(new \ReflectionMethod(ExportService::class, 'copyTemplate'))->invoke($service, $source, $dest);

		self::assertSame('hello', file_get_contents($dest . '/a.txt'));
		self::assertFileDoesNotExist($dest . '/.snapshot-meta.json');
		$this->rrmdir($source);
		$this->rrmdir(dirname($dest));
	}//end testMissingStagingAndScratchDirectoriesAreCreated()
}//end class
