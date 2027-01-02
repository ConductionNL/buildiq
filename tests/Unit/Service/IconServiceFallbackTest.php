<?php

/**
 * Unit tests for the built-in fallback icons of IconService.
 *
 * Proves the filesystem end of the light and dark chains of REQ-OBICON-002 and
 * REQ-OBICON-003 against a real temporary img directory.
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
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Service\FileService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Fallback icon chain of {@see IconService}, against real files.
 */
class IconServiceFallbackTest extends TestCase {
	/**
	 * Temporary server root holding custom_apps/buildiq/img.
	 */
	private string $root;

	/**
	 * Create an empty img directory under a unique temporary server root.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->root = sys_get_temp_dir() . '/buildiq-icon-' . bin2hex(random_bytes(6));
		mkdir($this->root . '/custom_apps/buildiq/img', 0777, true);
	}//end setUp()

	/**
	 * Remove the temporary tree.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		foreach (glob($this->root . '/custom_apps/buildiq/img/*') ?: [] as $file) {
			unlink($file);
		}

		rmdir($this->root . '/custom_apps/buildiq/img');
		rmdir($this->root . '/custom_apps/buildiq');
		rmdir($this->root . '/custom_apps');
		rmdir($this->root);
		parent::tearDown();
	}//end tearDown()

	/**
	 * Build the service with the given Applications as the OpenRegister answer.
	 *
	 * @param array<int,array<string,mixed>> $applications Applications findAll returns.
	 *
	 * @return IconService
	 */
	private function service(array $applications): IconService {
		$objects = $this->createMock(ObjectServiceInterface::class);
		$objects->method('findAll')->willReturn($applications);
		$files = $this->createMock(FileService::class);
		$files->expects($this->never())->method('getFile');

		return new IconService($objects, $files, $this->createMock(LoggerInterface::class), $this->root);
	}//end service()

	/**
	 * Write a fallback file and return its content.
	 *
	 * @param string $name    File name inside img/.
	 * @param string $content File content.
	 *
	 * @return string The content written.
	 */
	private function put(string $name, string $content): string {
		file_put_contents($this->root . '/custom_apps/buildiq/img/' . $name, $content);
		return $content;
	}//end put()

	/**
	 * Read and close a result stream.
	 *
	 * @param array{stream: resource|null, mimeType: string} $result Service result.
	 *
	 * @return string The body.
	 */
	private function body(array $result): string {
		$this->assertSame('image/svg+xml', $result['mimeType']);
		$this->assertIsResource($result['stream']);
		$body = stream_get_contents($result['stream']);
		fclose($result['stream']);
		return $body;
	}//end body()

	/**
	 * An Application without an icon is served the bundled light icon.
	 *
	 * @spec openspec/specs/app-icon-management/spec.md#scenario-endpoint-falls-back-to-filesystem-icon-when-ref-absent
	 *
	 * @return void
	 */
	public function testLightFallsBackToTheBundledIconWhenNoRef(): void {
		$expected = $this->put('app.svg', '<svg id="light"/>');
		$result   = $this->service([['slug' => 'no-icon-app', 'uuid' => 'u1']])->getIconStream(slug: 'no-icon-app', dark: false);

		$this->assertSame($expected, $this->body($result));
	}//end testLightFallsBackToTheBundledIconWhenNoRef()

	/**
	 * With no icon refs the dark request is served the bundled dark icon.
	 *
	 * @spec openspec/specs/app-icon-management/spec.md#scenario-falls-back-to-filesystem-dark-icon-when-no-icon-refs-present
	 *
	 * @return void
	 */
	public function testDarkFallsBackToTheBundledDarkIconWhenNoRefs(): void {
		$this->put('app.svg', '<svg id="light"/>');
		$expected = $this->put('app-dark.svg', '<svg id="dark"/>');
		$result   = $this->service([['slug' => 'no-icon-app', 'uuid' => 'u1']])->getIconStream(slug: 'no-icon-app', dark: true);

		$this->assertSame($expected, $this->body($result));
	}//end testDarkFallsBackToTheBundledDarkIconWhenNoRefs()

	/**
	 * Without a bundled dark icon the dark request ends on the bundled light icon.
	 *
	 * @spec openspec/specs/app-icon-management/spec.md#scenario-falls-back-to-filesystem-dark-icon-when-no-icon-refs-present
	 *
	 * @return void
	 */
	public function testDarkEndsOnTheBundledLightIconWhenNoDarkFileExists(): void {
		$expected = $this->put('app.svg', '<svg id="light"/>');
		$result   = $this->service([['slug' => 'no-icon-app', 'uuid' => 'u1']])->getIconStream(slug: 'no-icon-app', dark: true);

		$this->assertSame($expected, $this->body($result));
	}//end testDarkEndsOnTheBundledLightIconWhenNoDarkFileExists()

	/**
	 * With no bundled files at all the service reports no stream instead of failing.
	 *
	 * @return void
	 */
	public function testNoBundledFilesGivesNoStream(): void {
		$result = $this->service([])->getIconStream(slug: 'x', dark: false);

		$this->assertNull($result['stream']);
		$this->assertSame('image/svg+xml', $result['mimeType']);
	}//end testNoBundledFilesGivesNoStream()
}//end class
