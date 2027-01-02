<?php

/**
 * Unit tests for AppPackageImportService: the archive checks, the package
 * filter, the parser's refusals and the hand-over to the install seam.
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
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-24-lifecycle-import-app-and-cli/specs/app-package-import/spec.md#requirement-the-archive-is-read-and-never-run-req-bqic-002
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Controller\ApplicationsController;
use OCA\Buildiq\Service\AppPackageImportService;
use OCA\Buildiq\Service\AppRecordsImporter;
use OCA\Buildiq\Service\AppRepoParser;
use OCA\Buildiq\Service\TemplateInstall;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/**
 * Tests for importing an exported archive.
 */
#[CoversClass(\OCA\Buildiq\Service\AppPackageImportService::class)]
#[UsesClass(\OCA\Buildiq\Service\TemplateInstall::class)]
#[UsesClass(\OCA\Buildiq\Service\AppRepoParser::class)]
#[UsesClass(\OCA\Buildiq\Exception\AppRepoParseException::class)]
#[UsesClass(\OCA\Buildiq\Service\SchemaSlugClaims::class)]
#[UsesClass(\OCA\Buildiq\Service\AppRecordsImporter::class)]
#[UsesClass(\OCA\Buildiq\Service\PageCodeGuard::class)]
class AppPackageImportServiceTest extends TestCase {

	/**
	 * The install seam mock.
	 *
	 * @var ApplicationsController&MockObject
	 */
	private ApplicationsController&MockObject $install;

	/**
	 * The records importer mock.
	 *
	 * @var AppRecordsImporter&MockObject
	 */
	private AppRecordsImporter&MockObject $records;

	/**
	 * The archives written by this test, removed afterwards.
	 *
	 * @var array<int,string>
	 */
	private array $archives = [];

	/**
	 * Build the install seam mock.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->install = $this->createMock(ApplicationsController::class);
		$this->records = $this->createMock(AppRecordsImporter::class);

	}//end setUp()

	/**
	 * Remove the archives.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		foreach ($this->archives as $archive) {
			@unlink($archive);
		}

		parent::tearDown();

	}//end tearDown()

	/**
	 * The service under test, with the real parser.
	 *
	 * @param bool|null $allowCode The instance setting "Allow code on pages"; null for no app config.
	 *
	 * @return AppPackageImportService The service.
	 */
	private function service(?bool $allowCode = null): AppPackageImportService {
		$config = null;
		if ($allowCode !== null) {
			$config = $this->createMock(IAppConfig::class);
			$config->method('getValueBool')->willReturnCallback(
				static fn (string $app, string $key, bool $default = false): bool => ($app === 'buildiq' && $key === 'allow_page_code') ? $allowCode : $default
			);
		}

		return new AppPackageImportService(new AppRepoParser(), $this->install, $this->records, $config);

	}//end service()

	/**
	 * Write an archive with the given entries.
	 *
	 * @param array<string,string> $entries  Contents by path.
	 * @param array<int,string>    $symlinks Paths to mark as Unix symlinks.
	 *
	 * @return string The archive path.
	 */
	private function archive(array $entries, array $symlinks = []): string {
		$path = (string)tempnam(sys_get_temp_dir(), 'bqimport');
		$zip = new ZipArchive();
		$zip->open($path, (ZipArchive::CREATE | ZipArchive::OVERWRITE));
		foreach ($entries as $name => $contents) {
			$zip->addFromString($name, $contents);
		}

		foreach ($symlinks as $name) {
			$zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, ((0120777 << 16)));
		}

		$zip->close();
		$this->archives[] = $path;
		return $path;

	}//end archive()

	/**
	 * A minimal exported package, plus whatever else the export carries.
	 *
	 * @param array<string,string> $extra More entries.
	 *
	 * @return array<string,string> The entries.
	 */
	private static function package(array $extra = []): array {
		return array_merge(
			[
				'openbuild-app.json' => (string)json_encode(['slug' => 'vergunningen', 'name' => 'Vergunningen', 'version' => '1.2.0', 'formatVersion' => '1.0', 'appType' => 'virtual']),
				'manifest.json' => (string)json_encode(['version' => '1.0.0', 'menu' => [], 'pages' => []]),
				'schemas/permit.json' => (string)json_encode(['slug' => 'permit', 'title' => 'Permit', 'properties' => ['name' => ['type' => 'string']]]),
			],
			$extra
		);

	}//end package()

	/**
	 * An exported archive is parsed and installed under its own slug and name, owned by the caller,
	 * and the exported Nextcloud app code in it is never read.
	 *
	 * @return void
	 */
	public function testAnExportedArchiveIsInstalledForTheCaller(): void {
		$archive = $this->archive(self::package(['lib/Evil.php' => '<?php exit;', 'appinfo/info.xml' => '<info/>', 'data/permit.jsonl' => "{\"name\":\"a\"}\n", 'README.md' => '# x']));
		$this->install->expects($this->once())->method('installFromTemplateArray')
			->willReturnCallback(
				function (TemplateInstall $install, string $ownerUid): array {
					$template = $install->template;
					$name     = $install->name;
					$newSlug  = $install->newSlug;
					$this->assertSame('Vergunningen', $name);
					$this->assertSame('vergunningen', $newSlug);
					$this->assertSame('sanne', $ownerUid);
					$this->assertSame('permit', $template['companionSchemas'][0]['slug']);
					return ['status' => 201, 'data' => ['slug' => $newSlug, 'uuid' => 'app-1']];
				}
			);

		$this->assertSame(['status' => 201, 'data' => ['slug' => 'vergunningen', 'uuid' => 'app-1']], $this->service()->import($archive, '', '', 'sanne'));

		$read = $this->service()->readPackage($archive);
		$this->assertSame(['openbuild-app.json', 'manifest.json', 'schemas/permit.json', 'data/permit.jsonl'], array_keys($read));

	}//end testAnExportedArchiveIsInstalledForTheCaller()

	/**
	 * A given slug and name win over the archive's own, and a taken slug is the seam's 409, passed on.
	 *
	 * @return void
	 */
	public function testAGivenSlugIsUsedAndATakenOneIsPassedOn(): void {
		$archive = $this->archive(self::package());
		$this->install->expects($this->once())->method('installFromTemplateArray')
			->with($this->callback(static fn (TemplateInstall $i): bool => $i->name === 'Vergunningen test' && $i->newSlug === 'vergunningen-test'), 'sanne')
			->willReturn(['status' => 409, 'data' => ['error' => 'slug_collision', 'detail' => 'vergunningen-test']]);

		$result = $this->service()->import($archive, 'Vergunningen test', 'vergunningen-test', 'sanne');

		$this->assertSame(409, $result['status']);
		$this->assertSame('slug_collision', $result['data']['error']);

	}//end testAGivenSlugIsUsedAndATakenOneIsPassedOn()

	/**
	 * A slug that is not kebab-case is refused before anything is installed.
	 *
	 * @return void
	 */
	public function testABadSlugIsRefused(): void {
		$this->install->expects($this->never())->method('installFromTemplateArray');

		$result = $this->service()->import($this->archive(self::package()), '', 'Not A Slug', 'sanne');

		$this->assertSame(400, $result['status']);
		$this->assertSame('invalid_slug', $result['data']['error']);

	}//end testABadSlugIsRefused()

	/**
	 * Unsafe archives are refused as a whole, naming the entry, and nothing is installed.
	 *
	 * @spec openspec/specs/app-package-import/spec.md#scenario-an-archive-with-a-path-outside-the-package-is-refused
	 * @spec openspec/specs/app-package-import/spec.md#scenario-a-broken-schema-file-names-itself
	 *
	 * @return void
	 */
	public function testUnsafeArchivesAreRefused(): void {
		$this->install->expects($this->never())->method('installFromTemplateArray');
		$cases = [
			'archive_unsafe_path' => [$this->archive(self::package(['../../config/config.php' => 'x'])), '../../config/config.php'],
			'archive_symlink' => [$this->archive(self::package(['schemas/link.json' => '/etc/passwd']), ['schemas/link.json']), 'schemas/link.json'],
			'schema_unparseable' => [$this->archive(self::package(['schemas/permit.json' => '{not json'])), 'schemas/permit.json'],
		];

		foreach ($cases as $code => [$archive, $path]) {
			$result = $this->service()->import($archive, '', '', 'sanne');
			$this->assertSame(422, $result['status'], $code);
			$this->assertSame($code, $result['data']['error']);
			$this->assertSame($path, $result['data']['path']);
		}

	}//end testUnsafeArchivesAreRefused()

	/**
	 * An absolute path and a Windows drive path are unsafe too.
	 *
	 * @return void
	 */
	public function testAbsolutePathsAreUnsafe(): void {
		foreach (['/etc/passwd', 'C:/Windows/x', 'schemas\\..\\..\\x'] as $name) {
			$result = $this->service()->import($this->archive(self::package([$name => 'x'])), '', '', 'sanne');
			$this->assertSame('archive_unsafe_path', $result['data']['error'], $name);
		}

	}//end testAbsolutePathsAreUnsafe()

	/**
	 * An archive over the entry cap is refused before it is read, as too large.
	 *
	 * @return void
	 */
	public function testAnArchiveOverTheEntryCapIsRefused(): void {
		$entries = self::package();
		for ($index = 0; $index < AppPackageImportService::MAX_ENTRIES; $index++) {
			$entries['assets/' . $index . '.txt'] = '';
		}

		$result = $this->service()->import($this->archive($entries), '', '', 'sanne');

		$this->assertSame(413, $result['status']);
		$this->assertSame('archive_too_many_entries', $result['data']['error']);

	}//end testAnArchiveOverTheEntryCapIsRefused()

	/**
	 * A file that is not a zip, or is missing, is refused as unreadable.
	 *
	 * @return void
	 */
	public function testANonArchiveIsUnreadable(): void {
		$path = (string)tempnam(sys_get_temp_dir(), 'bqimport');
		file_put_contents($path, 'not a zip');
		$this->archives[] = $path;

		$this->assertSame('archive_unreadable', $this->service()->import($path, '', '', 'sanne')['data']['error']);
		$this->assertSame('archive_unreadable', $this->service()->import($path . '-missing', '', '', 'sanne')['data']['error']);

	}//end testANonArchiveIsUnreadable()

	/**
	 * A file over 50 MB is refused as too large before it is opened as a zip.
	 *
	 * @return void
	 */
	public function testAnArchiveOverTheSizeCapIsRefused(): void {
		$path = (string)tempnam(sys_get_temp_dir(), 'bqimport');
		$this->archives[] = $path;
		// Sparse: no disk is written, but filesize() reports one byte over the cap.
		$handle = fopen($path, 'w');
		ftruncate($handle, (AppPackageImportService::MAX_ARCHIVE_BYTES + 1));
		fclose($handle);

		$result = $this->service()->import($path, '', '', 'sanne');

		$this->assertSame(413, $result['status']);
		$this->assertSame('archive_too_large', $result['data']['error']);

	}//end testAnArchiveOverTheSizeCapIsRefused()

	/**
	 * A small archive whose package entries unpack past 200 MB is refused as a zip bomb.
	 *
	 * @return void
	 */
	public function testAnArchiveThatUnpacksPastTheCapIsRefused(): void {
		$zeros = (string)tempnam(sys_get_temp_dir(), 'bqzeros');
		$handle = fopen($zeros, 'w');
		ftruncate($handle, (AppPackageImportService::MAX_UNPACKED_BYTES + 1));
		fclose($handle);

		$path = (string)tempnam(sys_get_temp_dir(), 'bqimport');
		$this->archives[] = $path;
		$zip = new ZipArchive();
		$zip->open($path, (ZipArchive::CREATE | ZipArchive::OVERWRITE));
		$zip->addFile($zeros, 'data/bomb.jsonl');
		$zip->close();
		unlink($zeros);

		$this->assertLessThan(AppPackageImportService::MAX_ARCHIVE_BYTES, filesize($path));

		try {
			$this->service()->readPackage($path);
			$this->fail('A zip bomb must be refused.');
		} catch (\OCA\Buildiq\Exception\AppRepoParseException $e) {
			$this->assertSame('archive_too_large_unpacked', $e->getErrorCode());
			$this->assertSame('data/bomb.jsonl', $e->getFilePath());
		}

	}//end testAnArchiveThatUnpacksPastTheCapIsRefused()

	/**
	 * Reading many small package entries holds about their own size, not the unpacked-size cap for each.
	 *
	 * @return void
	 */
	public function testManySmallEntriesAreReadWithoutReservingTheCapForEach(): void {
		$entries = [];
		for ($number = 0; $number < 40; $number++) {
			$entries['schemas/s' . $number . '.json'] = (string)json_encode(['slug' => 's' . $number]);
		}

		$archive = $this->archive(self::package($entries));
		$before  = memory_get_usage();
		$files   = $this->service()->readPackage($archive);

		$this->assertArrayHasKey('schemas/s39.json', $files);
		$this->assertSame('{"slug":"s39"}', $files['schemas/s39.json']);
		$this->assertLessThan(50000000, (memory_get_usage() - $before));

	}//end testManySmallEntriesAreReadWithoutReservingTheCapForEach()

	/**
	 * Only the package paths are package files; folders and the app's own code are not.
	 *
	 * @return void
	 */
	public function testOnlyPackagePathsAreRead(): void {
		foreach (['openbuild-app.json', 'manifest.json', 'schemas/a.json', 'flows/f.json', 'agents/a.json', 'data/a.jsonl', 'connectors/c.json'] as $path) {
			$this->assertTrue(AppPackageImportService::isPackagePath($path), $path);
		}

		foreach (['lib/A.php', 'src/main.js', 'appinfo/info.xml', 'schemas/', 'README.md', 'sub/manifest.json'] as $path) {
			$this->assertFalse(AppPackageImportService::isPackagePath($path), $path);
		}

	}//end testOnlyPackagePathsAreRead()
	/**
	 * Without the records flag the app arrives empty: the records importer is never asked.
	 *
	 * @return void
	 */
	public function testRecordsStayBehindUnlessAsked(): void {
		$archive = $this->archive(self::package(['data/permit.jsonl' => "{\"name\":\"a\"}\n"]));
		$this->install->method('installFromTemplateArray')->willReturn(['status' => 201, 'data' => ['slug' => 'vergunningen', 'register' => 'vergunningen']]);
		$this->records->expects($this->never())->method('import');

		$result = $this->service()->importWithRecords($archive, ['owner' => 'sanne']);

		$this->assertSame(201, $result['status']);
		$this->assertArrayNotHasKey('records', $result['data']);

	}//end testRecordsStayBehindUnlessAsked()

	/**
	 * With the records flag the archive's entries and the install result, with the owner, go to the records importer,
	 * and its report comes back under `records`.
	 *
	 * @return void
	 */
	public function testRecordsComeAlongWhenAsked(): void {
		$archive = $this->archive(self::package(['data/permit.jsonl' => "{\"name\":\"a\"}\n"]));
		$installed = ['slug' => 'vergunningen', 'register' => 'vergunningen', 'companionSchemas' => [7]];
		$this->install->method('installFromTemplateArray')->willReturn(['status' => 201, 'data' => $installed]);
		$report = ['imported' => 1, 'failed' => 0, 'schemas' => [['schema' => 'permit', 'imported' => 1, 'failed' => 0]]];
		$this->records->expects($this->once())->method('import')
			->willReturnCallback(
				function (array $files, array $given) use ($installed, $report): array {
					$this->assertSame("{\"name\":\"a\"}\n", $files['data/permit.jsonl']);
					$this->assertSame($installed + ['owner' => 'sanne'], $given);
					return $report;
				}
			);

		$result = $this->service()->importWithRecords($archive, ['owner' => 'sanne', 'records' => true, 'slug' => 'vergunningen']);

		$this->assertSame(201, $result['status']);
		$this->assertSame($report, $result['data']['records']);

	}//end testRecordsComeAlongWhenAsked()

	/**
	 * A refused install (a taken slug) writes no records, even when they were asked.
	 *
	 * @return void
	 */
	public function testARefusedInstallWritesNoRecords(): void {
		$archive = $this->archive(self::package(['data/permit.jsonl' => "{\"name\":\"a\"}\n"]));
		$taken = ['status' => 409, 'data' => ['error' => 'slug_taken']];
		$this->install->method('installFromTemplateArray')->willReturn($taken);
		$this->records->expects($this->never())->method('import');

		$this->assertSame($taken, $this->service()->importWithRecords($archive, ['owner' => 'sanne', 'records' => true]));

	}//end testARefusedInstallWritesNoRecords()

	/**
	 * Only a real true turns records on: a truthy string from a caller is not enough.
	 *
	 * @return void
	 */
	public function testOnlyTrueTurnsRecordsOn(): void {
		$archive = $this->archive(self::package(['data/permit.jsonl' => "{\"name\":\"a\"}\n"]));
		$this->install->method('installFromTemplateArray')->willReturn(['status' => 201, 'data' => ['slug' => 'vergunningen']]);
		$this->records->expects($this->never())->method('import');

		$this->assertSame(201, $this->service()->importWithRecords($archive, ['owner' => 'sanne', 'records' => '1'])['status']);

	}//end testOnlyTrueTurnsRecordsOn()
	/**
	 * The preview names the app and counts its pages, schemas and records, and installs nothing.
	 *
	 * @return void
	 */
	public function testThePreviewCountsWithoutInstalling(): void {
		$archive = $this->archive(self::package(['data/permit.jsonl' => "{\"name\":\"a\"}\n\n{\"name\":\"b\"}\n", 'data/notes.txt' => 'x']));
		$this->install->expects($this->never())->method('installFromTemplateArray');
		$this->records->expects($this->never())->method('import');

		$result = $this->service()->preview($archive);

		$this->assertSame(200, $result['status']);
		$this->assertSame('Vergunningen', $result['data']['name']);
		$this->assertSame('vergunningen', $result['data']['slug']);
		$this->assertSame(1, $result['data']['schemas']);
		$this->assertSame(2, $result['data']['records']);
		$this->assertSame(['permit' => 2], $result['data']['recordsBySchema']);
		$this->assertSame(0, $result['data']['pages']);

	}//end testThePreviewCountsWithoutInstalling()

	/**
	 * A package the import would refuse is refused by the preview with the same code and path.
	 *
	 * @return void
	 */
	public function testThePreviewRefusesWhatTheImportRefuses(): void {
		$archive = $this->archive(self::package(['schemas/permit.json' => '{not json']));

		$preview = $this->service()->preview($archive);
		$import = $this->service()->import($archive, '', '', 'sanne');

		$this->assertSame($import, $preview);
		$this->assertSame(422, $preview['status']);

	}//end testThePreviewRefusesWhatTheImportRefuses()
	/**
	 * An archive with code on its pages is refused while code on pages is switched off, and nothing is installed.
	 *
	 * @return void
	 */
	public function testAnArchiveWithCodeIsRefusedWhileCodeIsSwitchedOff(): void {
		$manifest = ['version' => '1.0.0', 'menu' => [], 'pages' => [['id' => 'chart', 'type' => 'custom', 'config' => ['code' => 'return 1;']]]];
		$archive  = $this->archive(self::package(['manifest.json' => (string)json_encode($manifest)]));
		$this->install->expects($this->never())->method('installFromTemplateArray');

		foreach ([$this->service(allowCode: false), $this->service()] as $service) {
			$result = $service->import($archive, '', '', 'sanne');
			$this->assertSame(403, $result['status']);
			$this->assertSame('buildiq.code.disabled', $result['data']['code']);
		}

	}//end testAnArchiveWithCodeIsRefusedWhileCodeIsSwitchedOff()

	/**
	 * With code on pages allowed, the importer (the new owner) imports an archive with code.
	 *
	 * @return void
	 */
	public function testAnArchiveWithCodeIsImportedWhenCodeIsAllowed(): void {
		$manifest = ['version' => '1.0.0', 'menu' => [], 'pages' => [['id' => 'chart', 'type' => 'custom', 'config' => ['code' => 'return 1;']]]];
		$archive  = $this->archive(self::package(['manifest.json' => (string)json_encode($manifest)]));
		$this->install->expects($this->once())->method('installFromTemplateArray')
			->willReturnCallback(
				function (TemplateInstall $install, string $ownerUid): array {
					$template = $install->template;
					$name     = $install->name;
					$newSlug  = $install->newSlug;
					$this->assertSame('return 1;', $template['manifest']['pages'][0]['config']['code']);
					return ['status' => 201, 'data' => ['slug' => $newSlug]];
				}
			);

		$this->assertSame(201, $this->service(allowCode: true)->import($archive, '', '', 'sanne')['status']);

	}//end testAnArchiveWithCodeIsImportedWhenCodeIsAllowed()
}//end class
