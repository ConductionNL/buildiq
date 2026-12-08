<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\ExportTreeFiles;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * ExportTreeFiles: entries that are not regular files, and a rename into a
 * directory that does not exist yet.
 */
#[CoversClass(ExportTreeFiles::class)]
final class ExportTreeFilesEdgeCoverageTest extends TestCase {

	/**
	 * Scratch dir.
	 *
	 * @var string
	 */
	private string $dir;

	protected function setUp(): void {
		$this->dir = sys_get_temp_dir() . '/buildiq-treefiles-' . bin2hex(random_bytes(6));
		mkdir($this->dir . '/sub', 0o755, true);
		file_put_contents($this->dir . '/a.txt', 'a');
		file_put_contents($this->dir . '/sub/b.txt', 'b');
		// A dangling symlink is a leaf that is not a file.
		symlink($this->dir . '/does-not-exist', $this->dir . '/dangling');
	}

	protected function tearDown(): void {
		(new ExportTreeFiles())->removeTree($this->dir);
	}

	/**
	 * filePaths lists only regular files.
	 *
	 * @return void
	 */
	public function testFilePathsSkipsNonFiles(): void {
		$paths = (new ExportTreeFiles())->filePaths($this->dir);
		sort($paths);

		self::assertSame([$this->dir . '/a.txt', $this->dir . '/sub/b.txt'], $paths);
	}

	/**
	 * listFilesSorted lists only regular files, relative and sorted.
	 *
	 * @return void
	 */
	public function testListFilesSortedSkipsNonFiles(): void {
		self::assertSame(['a.txt', 'sub/b.txt'], (new ExportTreeFiles())->listFilesSorted($this->dir));
	}

	/**
	 * A rename into a directory that does not exist creates it and pins the timestamp.
	 *
	 * @return void
	 */
	public function testRenameIntoNewDirectoryCreatesIt(): void {
		(new ExportTreeFiles())->renamePaths($this->dir, ['sub/' => 'deep/er/'], 1767225600);

		self::assertFileDoesNotExist($this->dir . '/sub/b.txt');
		self::assertSame('b', file_get_contents($this->dir . '/deep/er/b.txt'));
		self::assertSame(1767225600, filemtime($this->dir . '/deep/er/b.txt'));
		self::assertSame('a', file_get_contents($this->dir . '/a.txt'));
	}
}
