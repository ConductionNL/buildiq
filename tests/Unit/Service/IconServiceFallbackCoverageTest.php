<?php

/**
 * IconService fallback coverage test.
 *
 * The bundled icons are found through the app manager's app path, and through
 * the legacy server-root path when that lookup throws; the dark chain prefers
 * `app-dark.svg` and falls back to `app.svg`; an attached file that is missing,
 * empty or has no record to hang off yields the bundled icon instead.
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
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\IconService;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Service\FileService;
use OCP\App\IAppManager;
use OCP\Files\File;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use OCA\Buildiq\Tests\Support\FunctionShadow;

/**
 * Covers IconService's bundled-icon resolution and attached-file failure paths.
 */
#[CoversClass(IconService::class)]
#[UsesClass(ObjectRecord::class)]
final class IconServiceFallbackCoverageTest extends TestCase {

	/**
	 * A temp directory standing in for the app root.
	 *
	 * @var string
	 */
	private string $root;

	/**
	 * Object service double.
	 *
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface $objects;

	/**
	 * File service double.
	 *
	 * @var FileService&MockObject
	 */
	private FileService $files;

	/**
	 * Logger double.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface $logger;

	/**
	 * Build a temp app root and the doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->root = sys_get_temp_dir() . '/buildiq-icon-' . bin2hex(random_bytes(6));
		mkdir($this->root . '/img', 0777, true);
		$this->objects = $this->createMock(ObjectServiceInterface::class);
		$this->files = $this->createMock(FileService::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * Remove the temp tree.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		FunctionShadow::reset();
		foreach ([$this->root . '/img', $this->root . '/custom_apps/buildiq/img'] as $dir) {
			foreach (glob($dir . '/*') ?: [] as $file) {
				unlink($file);
			}
		}

		foreach ([$this->root . '/custom_apps/buildiq/img', $this->root . '/custom_apps/buildiq', $this->root . '/custom_apps', $this->root . '/img', $this->root] as $dir) {
			if (is_dir($dir) === true) {
				rmdir($dir);
			}
		}
	}//end tearDown()

	/**
	 * A service whose app manager points at the temp root.
	 *
	 * @return IconService
	 */
	private function serviceWithAppPath(): IconService {
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getAppPath')->with('buildiq')->willReturn($this->root . '/');
		return new IconService($this->objects, $this->files, $this->logger, '/nonexistent', $appManager);
	}//end serviceWithAppPath()

	/**
	 * The full contents of a resolved stream.
	 *
	 * @param array{stream: resource|null, mimeType: string} $result The resolved icon.
	 *
	 * @return string
	 */
	private static function body(array $result): string {
		self::assertSame('image/svg+xml', $result['mimeType']);
		self::assertIsResource($result['stream']);
		$body = (string)stream_get_contents($result['stream']);
		fclose($result['stream']);
		return $body;
	}//end body()

	/**
	 * An unknown app on the light chain gets the bundled app.svg from the app path.
	 *
	 * @return void
	 */
	public function testLightFallbackReadsTheBundledIconFromTheAppPath(): void {
		file_put_contents($this->root . '/img/app.svg', '<svg id="light"/>');
		$this->objects->method('findAll')->willReturn([]);

		$this->assertSame('<svg id="light"/>', self::body($this->serviceWithAppPath()->getIconStream(slug: 'none', dark: false)));
	}//end testLightFallbackReadsTheBundledIconFromTheAppPath()

	/**
	 * The dark chain prefers app-dark.svg.
	 *
	 * @return void
	 */
	public function testDarkFallbackPrefersTheDarkBundledIcon(): void {
		file_put_contents($this->root . '/img/app.svg', '<svg id="light"/>');
		file_put_contents($this->root . '/img/app-dark.svg', '<svg id="dark"/>');
		$this->objects->method('findAll')->willReturn([]);

		$this->assertSame('<svg id="dark"/>', self::body($this->serviceWithAppPath()->getIconStream(slug: 'none', dark: true)));
	}//end testDarkFallbackPrefersTheDarkBundledIcon()

	/**
	 * Without app-dark.svg the dark chain serves app.svg.
	 *
	 * @return void
	 */
	public function testDarkFallbackWithoutADarkIconServesTheLightOne(): void {
		file_put_contents($this->root . '/img/app.svg', '<svg id="light"/>');
		$this->objects->method('findAll')->willReturn([]);

		$this->assertSame('<svg id="light"/>', self::body($this->serviceWithAppPath()->getIconStream(slug: 'none', dark: true)));
	}//end testDarkFallbackWithoutADarkIconServesTheLightOne()

	/**
	 * Without any bundled icon the stream is null.
	 *
	 * @return void
	 */
	public function testNoBundledIconAtAllYieldsANullStream(): void {
		$this->objects->method('findAll')->willReturn([]);

		$this->assertSame(
			['stream' => null, 'mimeType' => 'image/svg+xml'],
			$this->serviceWithAppPath()->getIconStream(slug: 'none', dark: true)
		);
	}//end testNoBundledIconAtAllYieldsANullStream()

	/**
	 * When the app path cannot be resolved the legacy custom_apps path is used, with a warning.
	 *
	 * @return void
	 */
	public function testAnUnresolvableAppPathFallsBackToTheServerRoot(): void {
		mkdir($this->root . '/custom_apps/buildiq/img', 0777, true);
		file_put_contents($this->root . '/custom_apps/buildiq/img/app.svg', '<svg id="legacy"/>');
		$this->objects->method('findAll')->willReturn([]);

		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getAppPath')->willThrowException(new RuntimeException('not installed'));
		$this->logger->expects($this->once())->method('warning')
			->with('IconService: could not resolve buildiq app path, using legacy fallback: not installed');

		$service = new IconService($this->objects, $this->files, $this->logger, $this->root, $appManager);

		$this->assertSame('<svg id="legacy"/>', self::body($service->getIconStream(slug: 'none', dark: false)));
	}//end testAnUnresolvableAppPathFallsBackToTheServerRoot()

	/**
	 * A non-string iconDark ref is skipped and the light icon ref is used.
	 *
	 * @return void
	 */
	public function testANonStringDarkRefFallsThroughToTheLightRef(): void {
		$this->objects->method('findAll')->willReturn([
			['uuid' => 'app-1', 'iconDark' => ['ref' => 42], 'icon' => ['ref' => 'light.svg']],
		]);
		$file = $this->createMock(File::class);
		$file->method('getContent')->willReturn('<svg id="attached"/>');
		$this->files->expects($this->once())->method('getFile')->with('app-1', 'light.svg')->willReturn($file);

		$this->assertSame('<svg id="attached"/>', self::body($this->serviceWithAppPath()->getIconStream(slug: 'a', dark: true)));
	}//end testANonStringDarkRefFallsThroughToTheLightRef()

	/**
	 * A record without uuid never asks OR for a file and serves the bundled icon.
	 *
	 * @return void
	 */
	public function testARecordWithoutUuidServesTheBundledIcon(): void {
		file_put_contents($this->root . '/img/app.svg', '<svg id="light"/>');
		$this->objects->method('findAll')->willReturn([['icon' => ['ref' => 'light.svg']]]);
		$this->files->expects($this->never())->method('getFile');

		$this->assertSame('<svg id="light"/>', self::body($this->serviceWithAppPath()->getIconStream(slug: 'a', dark: false)));
	}//end testARecordWithoutUuidServesTheBundledIcon()

	/**
	 * A missing attached file serves the bundled icon.
	 *
	 * @return void
	 */
	public function testAMissingAttachedFileServesTheBundledIcon(): void {
		file_put_contents($this->root . '/img/app.svg', '<svg id="light"/>');
		$this->objects->method('findAll')->willReturn([['uuid' => 'app-1', 'icon' => ['ref' => 'gone.svg']]]);
		$this->files->expects($this->once())->method('getFile')->willReturn(null);

		$this->assertSame('<svg id="light"/>', self::body($this->serviceWithAppPath()->getIconStream(slug: 'a', dark: false)));
	}//end testAMissingAttachedFileServesTheBundledIcon()

	/**
	 * An empty attached file serves the bundled icon.
	 *
	 * @return void
	 */
	public function testAnEmptyAttachedFileServesTheBundledIcon(): void {
		file_put_contents($this->root . '/img/app.svg', '<svg id="light"/>');
		$this->objects->method('findAll')->willReturn([['uuid' => 'app-1', 'icon' => ['ref' => 'empty.svg']]]);
		$file = $this->createMock(File::class);
		$file->method('getContent')->willReturn('');
		$this->files->method('getFile')->willReturn($file);

		$this->assertSame('<svg id="light"/>', self::body($this->serviceWithAppPath()->getIconStream(slug: 'a', dark: false)));
	}//end testAnEmptyAttachedFileServesTheBundledIcon()

	/**
	 * An attached icon that no memory stream can hold serves the bundled icon.
	 *
	 * @return void
	 */
	public function testAnAttachedIconWithoutAMemoryStreamServesTheBundledIcon(): void {
		file_put_contents($this->root . '/img/app.svg', '<svg id="light"/>');
		$this->objects->method('findAll')->willReturn([['uuid' => 'app-1', 'icon' => ['ref' => 'light.svg']]]);
		$file = $this->createMock(File::class);
		$file->method('getContent')->willReturn('<svg id="attached"/>');
		$this->files->expects($this->once())->method('getFile')->with('app-1', 'light.svg')->willReturn($file);
		FunctionShadow::override(
			'fopen',
			static fn (array $args, callable $real): mixed => ($args['filename'] ?? $args[0]) === 'php://memory' ? false : $real(...$args)
		);

		$this->assertSame('<svg id="light"/>', self::body($this->serviceWithAppPath()->getIconStream(slug: 'a', dark: false)));
	}//end testAnAttachedIconWithoutAMemoryStreamServesTheBundledIcon()

	/**
	 * A bundled icon that exists but cannot be opened yields a null stream.
	 *
	 * @return void
	 */
	public function testABundledIconThatCannotBeOpenedYieldsANullStream(): void {
		file_put_contents($this->root . '/img/app.svg', '<svg id="light"/>');
		$this->objects->method('findAll')->willReturn([]);
		FunctionShadow::override(
			'fopen',
			static fn (array $args, callable $real): mixed => str_ends_with((string)($args['filename'] ?? $args[0]), '/app.svg') ? false : $real(...$args)
		);

		$this->assertSame(
			['stream' => null, 'mimeType' => 'image/svg+xml'],
			$this->serviceWithAppPath()->getIconStream(slug: 'none', dark: false)
		);
	}//end testABundledIconThatCannotBeOpenedYieldsANullStream()
}//end class
