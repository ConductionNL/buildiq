<?php

/**
 * Unit tests for the buildiq:app:import, :list, :delete and :export commands.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Command
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-24-lifecycle-import-app-and-cli/specs/app-management-cli/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Command;

use OCA\Buildiq\Command\AppDelete;
use OCA\Buildiq\Command\AppExport;
use OCA\Buildiq\Command\AppImport;
use OCA\Buildiq\Command\AppList;
use OCA\Buildiq\Kernel\Contracts\AppPackageImportServiceInterface;
use OCA\Buildiq\Kernel\Contracts\ApplicationDeletionServiceInterface;
use OCA\Buildiq\Kernel\Contracts\ExportJobServiceInterface;
use OCA\Buildiq\Kernel\Values\DeletionScope;
use OCA\Buildiq\Service\AppCatalogue;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Tests for the app management commands.
 */
#[CoversClass(\OCA\Buildiq\Command\AppImport::class)]
#[CoversClass(\OCA\Buildiq\Command\AppList::class)]
#[CoversClass(\OCA\Buildiq\Command\AppDelete::class)]
#[CoversClass(\OCA\Buildiq\Command\AppExport::class)]
#[UsesClass(\OCA\Buildiq\Support\ObjectRecord::class)]
class AppCommandsTest extends TestCase {

	/**
	 * Catalogue mock.
	 *
	 * @var AppCatalogue&MockObject
	 */
	private AppCatalogue&MockObject $catalogue;

	/**
	 * Build the catalogue mock with two apps.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->catalogue = $this->createMock(AppCatalogue::class);
		$apps = [
			'meldingen' => ['slug' => 'meldingen', 'name' => 'Meldingen', '@self' => ['id' => 'app-m']],
			'vergunningen' => ['slug' => 'vergunningen', 'name' => 'Vergunningen', '@self' => ['id' => 'app-v']],
		];
		$this->catalogue->method('apps')->willReturn(array_values($apps));
		$this->catalogue->method('app')->willReturnCallback(static fn (string $slug): ?array => ($apps[$slug] ?? null));
		$this->catalogue->method('versions')->willReturnCallback(
			static fn (string $uuid): array => match ($uuid) {
				'app-v' => [
					['slug' => 'development', 'semver' => '1.3.0', 'status' => 'draft'],
					['slug' => 'production', 'semver' => '1.2.0', 'status' => 'published'],
					['slug' => 'v1-1', 'semver' => '1.1.0', 'status' => 'published'],
				],
				default => [],
			}
		);

	}//end setUp()

	/**
	 * A command in a tester; interactive input is fed when given.
	 *
	 * @param Command $command The command.
	 *
	 * @return CommandTester The tester.
	 */
	private static function tester(Command $command): CommandTester {
		$application = new Application();
		$application->add($command);
		return new CommandTester($command);

	}//end tester()

	/**
	 * The list prints every app with its versions and their status, and as JSON for scripts.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-management-cli/spec.md#an-administrator-lists-the-apps-on-an-instance
	 */
	public function testTheListShowsEveryAppWithItsVersions(): void {
		$tester = self::tester(new AppList($this->catalogue));
		$this->assertSame(0, $tester->execute([]));
		$display = $tester->getDisplay();
		$this->assertMatchesRegularExpression('/Slug\s+\|\s+Name\s+\|\s+Versions/', $display);
		$this->assertStringContainsString('vergunningen', $display);
		$this->assertStringContainsString('development (draft), production (published), v1-1 (published)', $display);
		$this->assertStringContainsString('meldingen', $display);

		$this->assertSame(0, $tester->execute(['--json' => true]));
		$rows = json_decode($tester->getDisplay(), true);
		$this->assertSame(['slug' => 'meldingen', 'name' => 'Meldingen', 'versions' => []], $rows[0]);
		$this->assertSame('production', $rows[1]['versions'][1]['slug']);

	}//end testTheListShowsEveryAppWithItsVersions()

	/**
	 * The import needs an existing owner and a readable file, and runs the browser's import service.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-management-cli/spec.md#an-administrator-imports-an-archive-for-a-colleague
	 */
	public function testTheImportRunsAsAnExistingOwner(): void {
		$file = (string)tempnam(sys_get_temp_dir(), 'bqcli');
		$users = $this->createMock(IUserManager::class);
		$users->method('userExists')->willReturnCallback(static fn (string $uid): bool => $uid === 'sanne');
		$importer = $this->createMock(AppPackageImportServiceInterface::class);
		$importer->expects($this->once())->method('importWithRecords')
			->with($file, ['name' => '', 'slug' => 'vergunningen', 'owner' => 'sanne', 'records' => false])
			->willReturn(['status' => 201, 'data' => ['slug' => 'vergunningen', 'warnings' => ['skills skipped']]]);
		$tester = self::tester(new AppImport($importer, $users));

		$this->assertSame(Command::INVALID, $tester->execute(['file' => $file]));
		$this->assertStringContainsString('--owner is required', $tester->getDisplay());
		$this->assertSame(Command::INVALID, $tester->execute(['file' => $file, '--owner' => 'nobody-here']));
		$this->assertStringContainsString('The user "nobody-here" does not exist', $tester->getDisplay());
		$this->assertSame(Command::INVALID, $tester->execute(['file' => $file . '-missing', '--owner' => 'sanne']));

		$this->assertSame(Command::SUCCESS, $tester->execute(['file' => $file, '--owner' => 'sanne', '--slug' => 'vergunningen']));
		$this->assertStringContainsString('Imported the app "vergunningen" for sanne.', $tester->getDisplay());
		$this->assertStringContainsString('Warning: skills skipped', $tester->getDisplay());
		unlink($file);

	}//end testTheImportRunsAsAnExistingOwner()

	/**
	 * A refused package exits non-zero with the parser's code and the file at fault.
	 *
	 * @return void
	 */
	public function testARefusedPackagePrintsTheCodeAndFile(): void {
		$file = (string)tempnam(sys_get_temp_dir(), 'bqcli');
		$users = $this->createMock(IUserManager::class);
		$users->method('userExists')->willReturn(true);
		$importer = $this->createMock(AppPackageImportServiceInterface::class);
		$importer->method('importWithRecords')->willReturn(['status' => 422, 'data' => ['error' => 'schema_unparseable', 'detail' => 'bad JSON', 'path' => 'schemas/permit.json']]);
		$tester = self::tester(new AppImport($importer, $users));

		$this->assertSame(Command::FAILURE, $tester->execute(['file' => $file, '--owner' => 'sanne']));
		$this->assertStringContainsString('Import refused: schema_unparseable in schemas/permit.json: bad JSON', $tester->getDisplay());
		unlink($file);

	}//end testARefusedPackagePrintsTheCodeAndFile()

	/**
	 * With --records the records come along, and each schema's outcome is printed; a failed schema does not fail the import.
	 *
	 * @return void
	 */
	public function testRecordsAreImportedAndReportedPerSchema(): void {
		$file = (string)tempnam(sys_get_temp_dir(), 'bqcli');
		$users = $this->createMock(IUserManager::class);
		$users->method('userExists')->willReturn(true);
		$importer = $this->createMock(AppPackageImportServiceInterface::class);
		$importer->expects($this->once())->method('importWithRecords')
			->with($file, ['name' => '', 'slug' => '', 'owner' => 'sanne', 'records' => true])
			->willReturn(
				[
					'status' => 201,
					'data' => [
						'slug' => 'vergunningen',
						'records' => [
							'imported' => 40,
							'failed' => 3,
							'schemas' => [
								['schema' => 'permit', 'imported' => 40, 'failed' => 0],
								['schema' => 'zaak', 'imported' => 0, 'failed' => 3, 'error' => 'import_failed'],
							],
						],
					],
				]
			);
		$tester = self::tester(new AppImport($importer, $users));

		$this->assertSame(Command::SUCCESS, $tester->execute(['file' => $file, '--owner' => 'sanne', '--records' => true]));
		$this->assertStringContainsString('40 permit records imported.', $tester->getDisplay());
		$this->assertStringContainsString('0 zaak records imported.', $tester->getDisplay());
		$this->assertStringContainsString('3 zaak records failed: import_failed.', $tester->getDisplay());
		$this->assertStringNotContainsString('permit records failed', $tester->getDisplay());
		unlink($file);

	}//end testRecordsAreImportedAndReportedPerSchema()

	/**
	 * Delete asks first: a declined prompt deletes nothing, a confirmed one keeps the data by default.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-management-cli/spec.md#an-administrator-deletes-an-app-and-keeps-its-data
	 */
	public function testDeleteAsksAndKeepsTheDataByDefault(): void {
		$deletion = $this->createMock(ApplicationDeletionServiceInterface::class);
		$deletion->expects($this->once())->method('deleteApplication')->with('app-m', 'meldingen', DeletionScope::KeepData)->willReturn([]);
		$tester = self::tester(new AppDelete($this->catalogue, $deletion));

		$tester->setInputs(['n']);
		$this->assertSame(Command::SUCCESS, $tester->execute(['slug' => 'meldingen']));
		$this->assertStringContainsString('Nothing was deleted.', $tester->getDisplay());

		$tester->setInputs(['y']);
		$this->assertSame(Command::SUCCESS, $tester->execute(['slug' => 'meldingen']));
		$this->assertStringContainsString('Its registers and records were kept.', $tester->getDisplay());

	}//end testDeleteAsksAndKeepsTheDataByDefault()

	/**
	 * A forced delete with its data skips the prompt, lists what it could not remove, and exits non-zero.
	 *
	 * @return void
	 */
	public function testAForcedDeleteListsWhatWasLeft(): void {
		$deletion = $this->createMock(ApplicationDeletionServiceInterface::class);
		$deletion->expects($this->once())->method('deleteApplication')->with('app-v', 'vergunningen', DeletionScope::WithData)->willReturn(['register:vergunningen-production']);
		$tester = self::tester(new AppDelete($this->catalogue, $deletion));

		$this->assertSame(Command::FAILURE, $tester->execute(['slug' => 'vergunningen', '--force' => true, '--delete-data' => true]));
		$this->assertStringContainsString('register:vergunningen-production', $tester->getDisplay());

		$this->assertSame(Command::INVALID, $tester->execute(['slug' => 'onbekend', '--force' => true]));

	}//end testAForcedDeleteListsWhatWasLeft()

	/**
	 * Export writes the newest published version's archive to the output path.
	 *
	 * @return void
	 */
	public function testExportWritesTheNewestPublishedVersion(): void {
		$archive = (string)tempnam(sys_get_temp_dir(), 'bqzip');
		file_put_contents($archive, 'PK-archive');
		$target = sys_get_temp_dir() . '/bq-export-' . uniqid() . '.zip';
		$exports = $this->createMock(ExportJobServiceInterface::class);
		$exports->expects($this->once())->method('queue')
			->with('vergunningen', ['applicationUuid' => 'app-v', 'applicationVersion' => '1.2.0', 'applicationVersionSlug' => 'production', 'target' => 'zip', 'includeSeedData' => true], null)
			->willReturn('job-1');
		$exports->expects($this->once())->method('runNow')->with('job-1')->willReturn(true);
		$exports->method('resolveDownload')->with('job-1')->willReturn(['path' => $archive, 'expired' => false]);
		$tester = self::tester(new AppExport($this->catalogue, $exports));

		$this->assertSame(Command::SUCCESS, $tester->execute(['slug' => 'vergunningen', '--output' => $target, '--seed-data' => true]));
		$this->assertSame('PK-archive', file_get_contents($target));
		unlink($target);
		unlink($archive);

	}//end testExportWritesTheNewestPublishedVersion()

	/**
	 * An unknown slug, an unknown version or an unwritable path writes nothing and queues nothing.
	 *
	 * @return void
	 */
	public function testExportRefusesBeforeQueueing(): void {
		$exports = $this->createMock(ExportJobServiceInterface::class);
		$exports->expects($this->never())->method('queue');
		$tester = self::tester(new AppExport($this->catalogue, $exports));
		$target = sys_get_temp_dir() . '/bq-export-' . uniqid() . '.zip';

		$this->assertSame(Command::INVALID, $tester->execute(['slug' => 'onbekend', '--output' => $target]));
		$this->assertSame(Command::INVALID, $tester->execute(['slug' => 'vergunningen', '--output' => $target, '--app-version' => 'nope']));
		$this->assertSame(Command::INVALID, $tester->execute(['slug' => 'meldingen', '--output' => $target]));
		$this->assertSame(Command::INVALID, $tester->execute(['slug' => 'vergunningen', '--output' => '/nonexistent-dir/x.zip']));
		$this->assertSame(Command::INVALID, $tester->execute(['slug' => 'vergunningen']));
		$this->assertFileDoesNotExist($target);

	}//end testExportRefusesBeforeQueueing()

	/**
	 * A failed export job exits non-zero and writes nothing.
	 *
	 * @return void
	 */
	public function testAnExportWithoutAnArchiveFails(): void {
		$exports = $this->createMock(ExportJobServiceInterface::class);
		$exports->method('queue')->willReturn('job-2');
		$exports->method('resolveDownload')->willReturn(null);
		$tester = self::tester(new AppExport($this->catalogue, $exports));
		$target = sys_get_temp_dir() . '/bq-export-' . uniqid() . '.zip';

		$this->assertSame(Command::FAILURE, $tester->execute(['slug' => 'vergunningen', '--output' => $target, '--app-version' => 'v1-1']));
		$this->assertStringContainsString('produced no archive (job job-2)', $tester->getDisplay());
		$this->assertFileDoesNotExist($target);

	}//end testAnExportWithoutAnArchiveFails()

	/**
	 * The export of the production version leaves a file at the output path that holds openbuild-app.json with the app's slug.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-management-cli/spec.md#an-administrator-exports-the-production-version
	 */
	public function testTheExportedFileHoldsTheManifestWithTheSlug(): void {
		$archive = sys_get_temp_dir() . '/bq-src-' . uniqid() . '.zip';
		$zip = new \ZipArchive();
		$zip->open($archive, \ZipArchive::CREATE);
		$zip->addFromString('openbuild-app.json', (string)json_encode(['slug' => 'vergunningen', 'name' => 'Vergunningen']));
		$zip->close();
		$target = sys_get_temp_dir() . '/bq-export-' . uniqid() . '.zip';
		$exports = $this->createMock(ExportJobServiceInterface::class);
		$exports->expects($this->once())->method('queue')
			->with('vergunningen', $this->callback(static fn (array $o): bool => $o['applicationVersionSlug'] === 'production' && $o['includeSeedData'] === false), null)
			->willReturn('job-3');
		$exports->method('runNow')->willReturn(true);
		$exports->method('resolveDownload')->with('job-3')->willReturn(['path' => $archive, 'expired' => false]);
		$tester = self::tester(new AppExport($this->catalogue, $exports));

		$this->assertSame(Command::SUCCESS, $tester->execute(['slug' => 'vergunningen', '--output' => $target]));
		$this->assertFileExists($target);
		$read = new \ZipArchive();
		$this->assertTrue($read->open($target));
		$manifest = json_decode((string)$read->getFromName('openbuild-app.json'), true);
		$read->close();
		$this->assertSame('vergunningen', $manifest['slug']);
		unlink($target);
		unlink($archive);

	}//end testTheExportedFileHoldsTheManifestWithTheSlug()

	/**
	 * An import for an owner that does not exist exits non-zero, names the user and never reaches the import service.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-management-cli/spec.md#an-unknown-owner-is-refused
	 */
	public function testAnUnknownOwnerCreatesNothing(): void {
		$file = (string)tempnam(sys_get_temp_dir(), 'bqcli');
		$users = $this->createMock(IUserManager::class);
		$users->method('userExists')->willReturn(false);
		$importer = $this->createMock(AppPackageImportServiceInterface::class);
		$importer->expects($this->never())->method('importWithRecords');
		$tester = self::tester(new AppImport($importer, $users));

		$this->assertNotSame(Command::SUCCESS, $tester->execute(['file' => $file, '--owner' => 'nobody-here']));
		$this->assertStringContainsString('The user "nobody-here" does not exist', $tester->getDisplay());
		unlink($file);

	}//end testAnUnknownOwnerCreatesNothing()
}//end class
