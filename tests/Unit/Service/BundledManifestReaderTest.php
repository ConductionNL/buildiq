<?php

/**
 * Unit tests for BundledManifestReader.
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
 * @SPDX-License-Identifier: EUPL-1.2
 * @SPDX-FileCopyrightText:  2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\BundledManifestReader;
use OCP\App\AppPathNotFoundException;
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * An installed app's bundled manifest is read, or null when there is none to read.
 */
#[CoversClass(BundledManifestReader::class)]
final class BundledManifestReaderTest extends TestCase {
	/**
	 * The scratch app folder of the current test.
	 *
	 * @var string
	 */
	private string $root = '';

	protected function setUp(): void {
		parent::setUp();
		$this->root = sys_get_temp_dir() . '/bq-bundled-manifest-' . bin2hex(random_bytes(4));
		mkdir($this->root . '/src', 0o755, true);
	}//end setUp()

	protected function tearDown(): void {
		exec('rm -rf ' . escapeshellarg($this->root));
		parent::tearDown();
	}//end tearDown()

	/**
	 * A manifest that decodes to an object is returned as an array.
	 */
	public function testReadsTheBundledManifest(): void {
		file_put_contents($this->root . '/src/manifest.json', '{"version": "1.0.0", "pages": []}');

		self::assertSame(expected: ['version' => '1.0.0', 'pages' => []], actual: $this->reader(path: $this->root . '/')->read(appId: 'permits'));
	}//end testReadsTheBundledManifest()

	/**
	 * An app that ships no manifest reads as null.
	 */
	public function testAnAppWithoutAManifestReadsAsNull(): void {
		self::assertNull($this->reader(path: $this->root)->read(appId: 'permits'));
	}//end testAnAppWithoutAManifestReadsAsNull()

	/**
	 * A manifest that is not a JSON object (here a bare number) reads as null.
	 */
	public function testAManifestThatIsNotAJsonObjectReadsAsNull(): void {
		file_put_contents($this->root . '/src/manifest.json', '42');

		self::assertNull($this->reader(path: $this->root)->read(appId: 'permits'));
	}//end testAManifestThatIsNotAJsonObjectReadsAsNull()

	/**
	 * An id that is not an app id is never looked up.
	 */
	public function testAnIdThatIsNotAnAppIdIsNotLookedUp(): void {
		$apps = $this->createMock(IAppManager::class);
		$apps->expects($this->never())->method('getAppPath');

		self::assertNull((new BundledManifestReader(appManager: $apps, logger: $this->createMock(LoggerInterface::class)))->read(appId: '../etc'));
	}//end testAnIdThatIsNotAnAppIdIsNotLookedUp()

	/**
	 * An app that is not installed reads as null and the reason is logged.
	 */
	public function testAnAppThatIsNotInstalledReadsAsNullAndIsLogged(): void {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('getAppPath')->willThrowException(new AppPathNotFoundException('gone'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('debug')->with(
			$this->stringContains('is not installed'),
			['app' => 'permits', 'message' => 'gone']
		);

		self::assertNull((new BundledManifestReader(appManager: $apps, logger: $logger))->read(appId: 'permits'));
	}//end testAnAppThatIsNotInstalledReadsAsNullAndIsLogged()

	/**
	 * A reader whose app manager places the app at the given folder.
	 *
	 * @param string $path The app folder.
	 *
	 * @return BundledManifestReader
	 */
	private function reader(string $path): BundledManifestReader {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('getAppPath')->with('permits')->willReturn($path);

		return new BundledManifestReader(appManager: $apps, logger: $this->createMock(LoggerInterface::class));
	}//end reader()
}//end class
