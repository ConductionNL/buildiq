<?php

/**
 * Coverage tests for ExportAppContentBundler default register, manifest merge and JSON edge cases.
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

use OCA\Buildiq\Service\AppContentBundleRun;
use OCA\Buildiq\Service\ExportAppContentBundler;
use OCA\Buildiq\Service\ExportAppSchemaReader;
use OCA\Buildiq\Service\ExportAppSourceResolver;
use OCA\Buildiq\Service\ExportAppTranslationWriter;
use OCA\Buildiq\Service\GitHub\TokenScrubber;
use OCA\Buildiq\Service\RepoDescriptor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Covers bundle() with a version lacking register/slug, identity keys, an unreadable template manifest and unencodable data.
 */
#[CoversClass(ExportAppContentBundler::class)]
#[UsesClass(AppContentBundleRun::class)]
#[UsesClass(RepoDescriptor::class)]
#[UsesClass(TokenScrubber::class)]
#[UsesClass(ExportAppTranslationWriter::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\OCA\Buildiq\Service\ExportAppReadme::class)]
final class ExportAppContentBundlerEdgeCoverageTest extends TestCase {

	private string $root;

	/** @var ExportAppSchemaReader&MockObject */
	private ExportAppSchemaReader&MockObject $schemaReader;

	/** @var LoggerInterface&MockObject */
	private LoggerInterface&MockObject $logger;

	protected function setUp(): void {
		$this->root = sys_get_temp_dir() . '/bq-bundler-edge-' . bin2hex(random_bytes(4));
		mkdir($this->root . '/src', 0777, true);
		mkdir($this->root . '/lib/Settings', 0777, true);

		$this->schemaReader = $this->createMock(ExportAppSchemaReader::class);
		$this->schemaReader->method('renameSlugs')->willReturnArgument(0);
		$this->logger = $this->createMock(LoggerInterface::class);
	}//end setUp()

	protected function tearDown(): void {
		if (is_dir($this->root) === true) {
			$items = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator($this->root, RecursiveDirectoryIterator::SKIP_DOTS),
				RecursiveIteratorIterator::CHILD_FIRST
			);
			foreach ($items as $item) {
				$item->isDir() === true ? rmdir($item->getPathname()) : unlink($item->getPathname());
			}

			rmdir($this->root);
		}
	}//end tearDown()

	private function bundler(): ExportAppContentBundler {
		return new ExportAppContentBundler(
			$this->createMock(ExportAppSourceResolver::class),
			$this->schemaReader,
			$this->logger
		);
	}//end bundler()

	public function testVersionWithoutRegisterOrSlugReadsTheDefaultRegisterUnprefixed(): void {
		file_put_contents($this->root . '/src/manifest.json', '{not json');
		$this->schemaReader->expects($this->once())
			->method('collectSchemas')
			->with('openbuild-myapp', '')
			->willReturn([]);

		$summary = $this->bundler()->bundle(
			$this->root,
			[
				'application' => ['slug' => 'myapp', 'name' => 'My app'],
				'version'     => ['manifest' => ['id' => 'from-version', 'name' => 'Ignored', 'pages' => 'not-a-list', 'menu' => [['id' => 'm']]]],
			],
			'myapp',
			'1.2.3'
		);

		$this->assertSame(['pages' => 0, 'menu' => 1, 'schemas' => 0, 'records' => 0], $summary);

		$manifest = json_decode((string)file_get_contents($this->root . '/src/manifest.json'), true);
		$this->assertArrayNotHasKey('id', $manifest);
		$this->assertArrayNotHasKey('name', $manifest);
		$this->assertSame('not-a-list', $manifest['pages']);
		$this->assertSame('1.2.3', $manifest['version']);
	}//end testVersionWithoutRegisterOrSlugReadsTheDefaultRegisterUnprefixed()

	public function testTemplateIdentityIsKeptOverTheVersionsIdentity(): void {
		file_put_contents($this->root . '/src/manifest.json', json_encode(['id' => 'template-id', 'description' => 'tpl']));
		$this->schemaReader->method('collectSchemas')->willReturn([]);

		$this->bundler()->bundle(
			$this->root,
			['application' => ['slug' => 'myapp'], 'version' => ['register' => 'reg', 'slug' => 'v1', 'manifest' => ['id' => 'x', 'description' => 'y']]],
			'myapp',
			'2.0.0'
		);

		$manifest = json_decode((string)file_get_contents($this->root . '/src/manifest.json'), true);
		$this->assertSame('template-id', $manifest['id']);
		$this->assertSame('tpl', $manifest['description']);
	}//end testTemplateIdentityIsKeptOverTheVersionsIdentity()

	public function testUnencodableDataIsLoggedAndNotWritten(): void {
		$this->schemaReader->method('collectSchemas')->willReturn([]);
		$this->logger->expects($this->atLeastOnce())
			->method('warning')
			->with($this->stringStartsWith('Buildiq export: could not encode '));

		$this->bundler()->bundle(
			$this->root,
			['application' => ['slug' => 'myapp', 'name' => "bad \xB1 name"], 'version' => ['register' => 'reg']],
			'myapp',
			'1.0.0'
		);

		$this->assertFileDoesNotExist($this->root . '/lib/Settings/myapp_register.json');
		$this->assertFileDoesNotExist($this->root . '/openbuild-app.json');
		$this->assertFileExists($this->root . '/manifest.json');
	}//end testUnencodableDataIsLoggedAndNotWritten()
}//end class
