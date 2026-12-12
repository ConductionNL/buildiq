<?php

/**
 * Buildiq CleanupExpiredExports unit tests
 *
 * Asserts that expired export ZIPs are purged and fresh ones are kept, and
 * that the job is idempotent (re-running over an already-clean tree is a
 * no-op).
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\BackgroundJob
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @SPDX-License-Identifier: EUPL-1.2
 * @SPDX-FileCopyrightText:  2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\BackgroundJob;

use OCA\Buildiq\BackgroundJob\CleanupExpiredExports;
use OCA\Buildiq\Tests\Support\FunctionShadow;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Tests for {@see CleanupExpiredExports}.
 */
final class CleanupExpiredExportsTest extends TestCase {
	/**
	 * Build the job with a mocked time factory + null logger.
	 *
	 * @return CleanupExpiredExports Job under test.
	 */
	private function buildJob(): CleanupExpiredExports {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(time());
		$time->method('getDateTime')->willReturn(new \DateTime());

		return new CleanupExpiredExports($time, new NullLogger());
	}//end buildJob()

	/**
	 * Invoke the protected run() method via reflection.
	 *
	 * @param CleanupExpiredExports $job The job.
	 *
	 * @return void
	 */
	private function invokeRun(CleanupExpiredExports $job): void {
		$method = new \ReflectionMethod($job, 'run');
		$method->setAccessible(true);
		$method->invoke($job, null);
	}//end invokeRun()

	/**
	 * An expired ZIP (mtime older than 24h) is purged; a fresh ZIP survives.
	 *
	 * @return void
	 */
	public function testExpiredZipPurgedFreshKept(): void {
		$exportsRoot = sys_get_temp_dir() . '/buildiq-exports';
		if (is_dir($exportsRoot) === false) {
			mkdir($exportsRoot, 0o755, true);
		}

		$expired = $exportsRoot . '/expired-' . uniqid() . '.zip';
		$fresh = $exportsRoot . '/fresh-' . uniqid() . '.zip';
		file_put_contents($expired, 'old');
		file_put_contents($fresh, 'new');

		// Backdate the expired archive 48h.
		touch($expired, (time() - (48 * 3600)));

		$this->invokeRun($this->buildJob());

		self::assertFileDoesNotExist($expired, 'Expired ZIP must be purged');
		self::assertFileExists($fresh, 'Fresh ZIP must be kept');

		// Cleanup the fresh fixture.
		if (file_exists($fresh) === true) {
			unlink($fresh);
		}
	}//end testExpiredZipPurgedFreshKept()

	/**
	 * Re-running the job over an already-clean tree is a harmless no-op.
	 *
	 * @return void
	 */
	public function testRunIsIdempotent(): void {
		$job = $this->buildJob();
		$this->invokeRun($job);
		$this->invokeRun($job);

		// No exception thrown == idempotent.
		self::assertTrue(true);
	}//end testRunIsIdempotent()

	/**
	 * REQ-PLAT-010: the run also purges the archives kept in app data, with the
	 * same 24 hour window.
	 *
	 * @return void
	 */
	public function testRunPurgesTheAppDataArchivesToo(): void {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(time());
		$archives = $this->createMock(\OCA\Buildiq\Service\ExportArchiveStore::class);
		$archives->expects(self::once())
			->method('purgeOlderThan')
			->with(self::greaterThanOrEqual(time()), 86400)
			->willReturn(2);

		$this->invokeRun(new CleanupExpiredExports($time, new NullLogger(), $archives));
	}//end testRunPurgesTheAppDataArchivesToo()

	protected function tearDown(): void {
		FunctionShadow::reset();
		parent::tearDown();
	}//end tearDown()

	/**
	 * When the archive directory cannot be listed, nothing is deleted and no purge is reported.
	 *
	 * @return void
	 */
	public function testAnUnlistableExportsDirectoryPurgesNothing(): void {
		$exportsRoot = sys_get_temp_dir() . '/buildiq-exports';
		if (is_dir($exportsRoot) === false) {
			mkdir($exportsRoot, 0o755, true);
		}

		$expired = $exportsRoot . '/unlisted-' . uniqid() . '.zip';
		file_put_contents($expired, 'old');
		touch($expired, (time() - (48 * 3600)));
		FunctionShadow::override(
			'glob',
			static fn (array $args, callable $real): array|false => $args[0] === $exportsRoot . '/*.zip' ? false : $real(...$args)
		);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::never())->method('info');
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(time());

		try {
			$this->invokeRun(new CleanupExpiredExports($time, $logger));
			self::assertFileExists($expired, 'An archive the listing did not return is left alone');
		} finally {
			unlink($expired);
		}
	}//end testAnUnlistableExportsDirectoryPurgesNothing()
}//end class
