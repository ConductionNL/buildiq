<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Kernel\Values\ExportContents;
use OCA\Buildiq\Kernel\Values\ExportTarget;
use OCA\Buildiq\Service\DataRegisterExportBundler;
use OCA\Buildiq\Service\ExportArchiveStore;
use OCA\Buildiq\Service\ExportBundlers;
use OCA\Buildiq\Service\ExportService;
use OCA\Buildiq\Service\ExportTreeFiles;
use OCA\Buildiq\Service\FlowAndAgentExportBundler;
use OCA\Buildiq\Service\PlaceholderResolver;
use OCA\Buildiq\Service\RegisterRowReader;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\FlowMapper;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Service\ObjectService;
use OCP\App\IAppManager;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFolder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use ZipArchive;
use OCA\Buildiq\Tests\Support\FunctionShadow;

/**
 * ExportService: a re-run of the same job, and the IAppData folder hint.
 */
#[CoversClass(ExportService::class)]
#[UsesClass(DataRegisterExportBundler::class)]
#[UsesClass(ExportBundlers::class)]
#[UsesClass(FlowAndAgentExportBundler::class)]
#[UsesClass(RegisterRowReader::class)]
#[UsesClass(ExportContents::class)]
#[UsesClass(ExportTarget::class)]
#[UsesClass(ExportArchiveStore::class)]
#[UsesClass(ExportTreeFiles::class)]
#[UsesClass(PlaceholderResolver::class)]
final class ExportServiceRerunCoverageTest extends TestCase {

	/**
	 * Paths removed in tearDown().
	 *
	 * @var array<int,string>
	 */
	private array $litter = [];

	protected function tearDown(): void {
		FunctionShadow::reset();
		foreach ($this->litter as $path) {
			if (is_dir($path) === true) {
				$this->rrmdir($path);
			} elseif (file_exists($path) === true) {
				unlink($path);
			}
		}

		$this->litter = [];
		parent::tearDown();
	}

	/**
	 * Re-running a job wipes the stale scratch tree and replaces the old ZIP.
	 *
	 * @return void
	 */
	public function testRerunSameJobWipesScratchAndReplacesZip(): void {
		$service = $this->service(appData: $this->createStub(IAppData::class));
		$jobUuid = 'unit-rerun-' . bin2hex(random_bytes(6));
		$this->litter[] = $service->scratchTreeDir($jobUuid);

		$first = $this->generate($service, $jobUuid);
		$this->litter[] = $first;

		// Leave a stale file in the scratch tree and garbage in the zip slot.
		$stale = $service->scratchTreeDir($jobUuid) . '/STALE.txt';
		file_put_contents($stale, 'stale');
		file_put_contents($first, 'not a zip');

		$second = $this->generate($service, $jobUuid);

		self::assertSame($first, $second);
		self::assertFileDoesNotExist($stale);
		$zip = new ZipArchive();
		self::assertTrue($zip->open($second) === true, 'the old file was replaced by a real archive');
		self::assertFalse($zip->locateName('STALE.txt'));
		self::assertNotFalse($zip->locateName('appinfo/info.xml'));
		$zip->close();
	}

	/**
	 * A missing IAppData folder is created.
	 *
	 * @return void
	 */
	public function testMissingAppDataFolderIsCreated(): void {
		$appData = $this->createMock(IAppData::class);
		$appData->expects($this->once())->method('getFolder')->with('work')
			->willThrowException(new NotFoundException('missing'));
		$appData->expects($this->once())->method('newFolder')->with('work')
			->willReturn($this->createStub(ISimpleFolder::class));

		$path = $this->service(appData: $appData)->scratchTreeDir('job-1');

		self::assertSame(sys_get_temp_dir() . '/buildiq-work/job-1', $path);
		self::assertDirectoryExists(sys_get_temp_dir() . '/buildiq-work');
	}

	/**
	 * Any other IAppData failure is logged at debug and the local path is still returned.
	 *
	 * @return void
	 */
	public function testAppDataFailureIsLoggedAndIgnored(): void {
		$appData = $this->createMock(IAppData::class);
		$appData->method('getFolder')->willThrowException(new \RuntimeException('storage down'));
		$appData->expects($this->never())->method('newFolder');

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('debug')->with(
			$this->stringContains('IAppData folder hint failed'),
			['name' => 'exports', 'reason' => 'storage down']
		);

		$service = $this->service(appData: $appData, logger: $logger);
		// The exports dir is only reached through generateAppZip's packaging step,
		// which would log for 'work' first; call the private resolver for 'exports' alone.
		$method = new \ReflectionMethod(ExportService::class, 'getOrCreateAppDataDir');
		$path = $method->invoke($service, 'exports');

		self::assertSame(sys_get_temp_dir() . '/buildiq-exports', $path);
		self::assertDirectoryExists($path);
	}

	/**
	 * Generate the job's ZIP.
	 *
	 * @param ExportService $service The service.
	 * @param string        $jobUuid The job.
	 *
	 * @return string The ZIP path.
	 */
	private function generate(ExportService $service, string $jobUuid): string {
		return $service->generateAppZip(
			target: new ExportTarget(applicationUuid: 'app-uuid', versionSlug: '1.0.0', jobUuid: $jobUuid, applicationSlug: 'demo'),
			contents: new ExportContents(
				context: [
					'appId' => 'demo-app',
					'appNamespace' => 'DemoApp',
					'appName' => 'Demo App',
					'appDescription' => 'Exported',
					'appVersion' => '1.0.0',
					'authorName' => 'Dev',
				],
				dataRegisters: []
			)
		);
	}

	/**
	 * Build the service.
	 *
	 * @param IAppData             $appData The app data.
	 * @param LoggerInterface|null $logger  Optional logger.
	 *
	 * @return ExportService
	 */
	private function service(IAppData $appData, ?LoggerInterface $logger = null): ExportService {
		return new ExportService(
			appData: $appData,
			placeholderResolver: new PlaceholderResolver(),
			logger: $logger ?? new NullLogger(),
			bundlers: new ExportBundlers(
				dataRegisterBundler: new DataRegisterExportBundler(
					$this->createMock(RegisterMapper::class),
					$this->createMock(SchemaMapper::class),
					new NullLogger(),
					new RegisterRowReader($this->createMock(ObjectServiceInterface::class))
				),
				flowAndAgentBundler: new FlowAndAgentExportBundler(
					$this->createMock(FlowMapper::class),
					$this->createMock(ObjectService::class),
					appManager: $this->createMock(IAppManager::class),
					logger: new NullLogger()
				)
			)
		);
	}

	/**
	 * A listed file that cannot be read is skipped while the readable ones are still resolved.
	 *
	 * @return void
	 */
	public function testAnUnreadableTreeFileIsSkippedDuringPlaceholderResolution(): void {
		$root = sys_get_temp_dir() . '/buildiq-placeholders-' . bin2hex(random_bytes(4));
		mkdir($root, 0o700, true);
		file_put_contents($root . '/info.txt', 'id={{appId}}');
		$missing = $root . '/vanished.txt';

		$service = $this->service($this->createMock(IAppData::class));
		$listing = new class ($missing) extends ExportTreeFiles {
			/**
			 * Constructor.
			 *
			 * @param string $missing A path listed although it cannot be read.
			 */
			public function __construct(private readonly string $missing) {
			}

			/**
			 * The real listing, led by the unreadable path.
			 *
			 * @param string $dir The directory.
			 *
			 * @return array<int, string>
			 */
			public function filePaths(string $dir): array {
				return array_merge([$this->missing], parent::filePaths(dir: $dir));
			}
		};
		(new \ReflectionProperty(ExportService::class, 'treeFiles'))->setValue($service, $listing);

		$warnings = [];
		set_error_handler(
			static function (int $errno, string $errstr) use (&$warnings): bool {
				$warnings[] = $errstr;
				return true;
			}
		);
		try {
			(new \ReflectionMethod(ExportService::class, 'resolvePlaceholders'))->invoke($service, $root, ['appId' => 'demo-app']);
		} finally {
			restore_error_handler();
		}

		try {
			$this->assertSame('id=demo-app', file_get_contents($root . '/info.txt'));
			$this->assertFileDoesNotExist($missing);
			$this->assertCount(1, $warnings);
			$this->assertStringContainsString('vanished.txt', $warnings[0]);
		} finally {
			$this->rrmdir($root);
		}
	}

	/**
	 * Remove a directory tree.
	 *
	 * @param string $dir The directory.
	 *
	 * @return void
	 */
	private function rrmdir(string $dir): void {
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
	}

	/**
	 * A missing exports folder is created, recursively, before the archive is written.
	 *
	 * @return void
	 */
	public function testAMissingExportsFolderIsCreatedBeforePackaging(): void {
		$service = $this->service(appData: $this->createStub(IAppData::class));
		$jobUuid = 'unit-mkdir-' . bin2hex(random_bytes(6));
		$this->litter[] = $service->scratchTreeDir($jobUuid);
		$exports = sys_get_temp_dir() . '/buildiq-exports';
		$made = [];
		FunctionShadow::override(
			'is_dir',
			static fn (array $args, callable $real): bool => $args[0] === $exports ? false : $real(...$args)
		);
		FunctionShadow::override('mkdir', static function (array $args, callable $real) use (&$made, $exports): bool {
			if ($args[0] === $exports) {
				$made[] = $args;
				return true;
			}

			return $real(...$args);
		});

		$zip = $this->generate($service, $jobUuid);
		$this->litter[] = $zip;

		// Once when the exports folder is resolved, once more when the archive is packaged.
		self::assertSame([[$exports, 0o755, true], [$exports, 0o755, true]], $made);
		self::assertSame($exports . '/' . $jobUuid . '.zip', $zip);
		self::assertFileExists($zip);
	}

	/**
	 * A data-registers folder scandir() cannot list is left as it is.
	 *
	 * @return void
	 */
	public function testAnUnlistableDataRegistersFolderIsLeftAlone(): void {
		$root = sys_get_temp_dir() . '/buildiq-pin-' . bin2hex(random_bytes(6));
		mkdir($root . '/lib/Settings/data-registers', 0o755, true);
		$this->litter[] = $root;
		file_put_contents($root . '/lib/Settings/data-registers/r.json', '{}');
		touch($root . '/lib/Settings/data-registers/r.json', 1000000000);
		clearstatcache();
		$listed = 0;
		FunctionShadow::override('scandir', static function () use (&$listed): bool {
			$listed++;
			return false;
		});

		$method = new \ReflectionMethod(ExportService::class, 'pinDataRegisterFileTimestamps');
		$method->invoke($this->service(appData: $this->createStub(IAppData::class)), $root);

		clearstatcache();
		self::assertSame(1, $listed);
		self::assertSame(1000000000, filemtime($root . '/lib/Settings/data-registers/r.json'));
	}
}
