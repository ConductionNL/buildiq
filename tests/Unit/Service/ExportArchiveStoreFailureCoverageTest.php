<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\ExportArchiveStore;
use OCP\Files\IAppData;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\SimpleFS\ISimpleFolder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * ExportArchiveStore: an unreadable archive and an archive that cannot be deleted.
 */
#[CoversClass(ExportArchiveStore::class)]
final class ExportArchiveStoreFailureCoverageTest extends TestCase {

	/**
	 * A storage failure other than "not found" is logged as a warning and reads as no archive.
	 *
	 * @return void
	 */
	public function testReadFailureIsLoggedAndReturnsNull(): void {
		$file = $this->createMock(ISimpleFile::class);
		$file->method('getContent')->willThrowException(new RuntimeException('storage offline'));
		$folder = $this->createMock(ISimpleFolder::class);
		$folder->method('getFile')->with('job-1.zip')->willReturn($file);
		$appData = $this->createMock(IAppData::class);
		$appData->method('getFolder')->with('exports')->willReturn($folder);

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			'Buildiq export: could not read the archive from app data',
			['jobUuid' => 'job-1', 'reason' => 'storage offline']
		);

		self::assertNull((new ExportArchiveStore($appData, $logger))->read('job-1'));
	}

	/**
	 * An archive whose delete fails is logged at debug and not counted; the others are purged.
	 *
	 * @return void
	 */
	public function testPurgeSkipsArchiveThatCannotBeDeleted(): void {
		$stuck = $this->file('stuck.zip', 100);
		$stuck->method('delete')->willThrowException(new RuntimeException('gone already'));
		$old = $this->file('old.zip', 100);
		$old->expects($this->once())->method('delete');
		$young = $this->file('young.zip', 990);
		$young->expects($this->never())->method('delete');

		$folder = $this->createMock(ISimpleFolder::class);
		$folder->method('getDirectoryListing')->willReturn([$stuck, $old, $young]);
		$appData = $this->createMock(IAppData::class);
		$appData->method('getFolder')->willReturn($folder);

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('debug')->with(
			'Buildiq cleanup: an app-data archive could not be deleted',
			['name' => 'stuck.zip', 'reason' => 'gone already']
		);

		self::assertSame(1, (new ExportArchiveStore($appData, $logger))->purgeOlderThan(1000, 60));
	}

	/**
	 * A file mock with a name and mtime.
	 *
	 * @param string $name  The name.
	 * @param int    $mtime The mtime.
	 *
	 * @return ISimpleFile&\PHPUnit\Framework\MockObject\MockObject
	 */
	private function file(string $name, int $mtime): ISimpleFile {
		$file = $this->createMock(ISimpleFile::class);
		$file->method('getName')->willReturn($name);
		$file->method('getMTime')->willReturn($mtime);
		return $file;
	}
}
