<?php

/**
 * Buildiq Cleanup Expired Exports
 *
 * Daily background job that purges expired ZIP archives from app-data while
 * preserving the ExportJob audit trail.
 *
 * @category BackgroundJob
 * @package  OCA\Buildiq\BackgroundJob
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-36
 *
 * @SPDX-License-Identifier: EUPL-1.2
 * @SPDX-FileCopyrightText:  2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Buildiq\BackgroundJob;

use OCA\Buildiq\Kernel\Contracts\ExportArchiveStoreInterface;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * 24-hour cleanup job for expired export archives.
 *
 * @spec openspec/changes/archive/2026-06-14-openbuild-exporter/tasks.md#task-5.3
 */
class CleanupExpiredExports extends TimedJob {
	/**
	 * Constructor.
	 *
	 * @param ITimeFactory $time Time factory.
	 * @param LoggerInterface $logger Logger.
	 * @param ExportArchiveStoreInterface|null $archives The archives kept in app data (REQ-PLAT-010).
	 */
	public function __construct(
		ITimeFactory $time,
		private LoggerInterface $logger,
		private ?ExportArchiveStoreInterface $archives = null,
	) {
		parent::__construct(time: $time);
		$this->setInterval(seconds: 86400);
	}//end __construct()

	/**
	 * Iterate ExportJobs with `downloadExpiresAt < now()` and unlink ZIPs.
	 *
	 * Preserves the ExportJob OR record — only the ZIP file is purged
	 * (audit trail remains intact). Idempotent.
	 *
	 * @param mixed $argument Job argument injected by Nextcloud. Unused —
	 *                        we always scan the same fixed location.
	 *
	 * @return void
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-36
	 */
	#[\Override]
	protected function run($argument): void {
		unset($argument);

		$now = time();
		$expiryWindow = 86400;
		// 24h
		// The copies kept in app data for the other web servers go with the
		// local ones (REQ-PLAT-010).
		$purged = ($this->archives?->purgeOlderThan(now: $now, window: $expiryWindow) ?? 0);

		$purged += $this->purgeLocalZips(now: $now, window: $expiryWindow);

		if ($purged > 0) {
			$this->logger->info('Buildiq cleanup: purged ' . $purged . ' expired export archive(s)');
		}
	}//end run()

	/**
	 * Delete the local export ZIPs older than the window.
	 *
	 * @param int $now    Unix time of the run.
	 * @param int $window The expiry window in seconds.
	 *
	 * @return int How many were deleted.
	 */
	private function purgeLocalZips(int $now, int $window): int {
		$purged = 0;
		foreach (self::localZips() as $zip) {
			$mtime = filemtime($zip);
			// Suppress unlink warnings — concurrent cleanup of the same
			// ZIP from a sibling worker is harmless and need not be logged.
			if ($mtime !== false && ($now - $mtime) > $window && unlink($zip) === true) {
				$purged++;
			}
		}

		return $purged;
	}//end purgeLocalZips()

	/**
	 * The export ZIPs in the local exports directory; none when it does not exist.
	 *
	 * @return array<int, string> The ZIP paths.
	 */
	private static function localZips(): array {
		$exportsRoot = sys_get_temp_dir() . '/buildiq-exports';
		if (is_dir($exportsRoot) === false) {
			return [];
		}

		$zipPaths = glob($exportsRoot . '/*.zip');
		if ($zipPaths === false) {
			return [];
		}

		return $zipPaths;
	}//end localZips()
}//end class
