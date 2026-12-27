<?php

/**
 * Buildiq AppHealthSampleCleanup
 *
 * Deletes app health samples older than the retention window, once a day.
 *
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category BackgroundJob
 * @package  OCA\Buildiq\BackgroundJob
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-24-operate-debug-log-and-monitoring/specs/built-app-health-monitoring/spec.md#requirement-the-server-scopes-and-bounds-samples-req-bqdm-005
 */

declare(strict_types=1);

namespace OCA\Buildiq\BackgroundJob;

use OCA\Buildiq\Kernel\AppIdentity;
use OCA\Buildiq\Kernel\Contracts\AppHealthServiceInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Daily retention for app-health-sample objects.
 *
 * @spec openspec/changes/archive/2026-11-24-operate-debug-log-and-monitoring/specs/built-app-health-monitoring/spec.md#requirement-the-server-scopes-and-bounds-samples-req-bqdm-005
 */
class AppHealthSampleCleanup extends TimedJob {
	/**
	 * Run interval: one day.
	 */
	private const INTERVAL_SECONDS = 86400;

	/**
	 * Default retention in days, and the bounds an administrator may set.
	 */
	public const DEFAULT_DAYS = 30;
	public const MIN_DAYS = 7;
	public const MAX_DAYS = 90;

	/**
	 * The most samples one run deletes.
	 */
	private const BATCH = 5000;

	/**
	 * Constructor.
	 *
	 * @param ITimeFactory $time Time factory.
	 * @param ObjectServiceInterface $objectService OpenRegister objects.
	 * @param AppHealthServiceInterface $health Normalises stored samples.
	 * @param IAppConfig $appConfig Reads `health_retention_days`.
	 * @param LoggerInterface $logger Logger.
	 */
	public function __construct(
		ITimeFactory $time,
		private readonly ObjectServiceInterface $objectService,
		private readonly AppHealthServiceInterface $health,
		private readonly IAppConfig $appConfig,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(time: $time);
		$this->setInterval(seconds: self::INTERVAL_SECONDS);
	}//end __construct()

	/**
	 * Delete the samples whose window started before the retention cutoff.
	 *
	 * @param mixed $argument Job argument (unused).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-operate-debug-log-and-monitoring/specs/built-app-health-monitoring/spec.md#requirement-the-server-scopes-and-bounds-samples-req-bqdm-005
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 */
	#[\Override]
	protected function run($argument): void {
		unset($argument);
		$this->purge(now: $this->time->getTime());
	}//end run()

	/**
	 * Delete the samples older than the retention window.
	 *
	 * @param int $now Unix time of the run.
	 *
	 * @return int How many samples were deleted.
	 *
	 * @spec openspec/changes/archive/2026-11-24-operate-debug-log-and-monitoring/specs/built-app-health-monitoring/spec.md#requirement-the-server-scopes-and-bounds-samples-req-bqdm-005
	 */
	public function purge(int $now): int {
		$cutoff  = $this->retentionCutoff(now: $now);
		$deleted = 0;
		foreach ($this->sampleRows() as $row) {
			$uuid = $this->expiredUuid(row: $row, cutoff: $cutoff);
			if ($uuid === null) {
				continue;
			}

			if ($this->deleteSample(uuid: $uuid) === true) {
				$deleted++;
			}
		}

		return $deleted;
	}//end purge()

	/**
	 * The moment before which samples are expired, from the configured
	 * retention clamped to its bounds.
	 *
	 * @param int $now Unix time of the run.
	 *
	 * @return string The cutoff, `Y-m-d\TH:i:s` in UTC.
	 */
	private function retentionCutoff(int $now): string {
		$days = $this->appConfig->getValueInt(AppIdentity::APP_ID, 'health_retention_days', self::DEFAULT_DAYS);
		$days = max(self::MIN_DAYS, min(self::MAX_DAYS, $days));
		return gmdate('Y-m-d\TH:i:s', $now - ($days * 86400));
	}//end retentionCutoff()

	/**
	 * One batch of stored samples; none when the query fails.
	 *
	 * @return array<int, mixed> The sample objects.
	 */
	private function sampleRows(): array {
		try {
			return $this->objectService->findAll(
				config: [
					'filters' => ['register' => AppHealthServiceInterface::REGISTER_SLUG, 'schema' => AppHealthServiceInterface::SCHEMA_SLUG],
					'limit' => self::BATCH,
				],
				_rbac: false,
				_multitenancy: false
			);
		} catch (Throwable $e) {
			$this->logger->error('Buildiq: app health cleanup query failed', ['exception' => $e->getMessage()]);
			return [];
		}
	}//end sampleRows()

	/**
	 * The uuid of a sample whose window started before the cutoff; null for a
	 * sample to keep or one without a uuid.
	 *
	 * @param mixed  $row    One sample object.
	 * @param string $cutoff The cutoff.
	 *
	 * @return string|null The uuid to delete.
	 */
	private function expiredUuid(mixed $row, string $cutoff): ?string {
		$data = $this->health->normalise(object: $row);
		$uuid = (string)($data['id'] ?? ($data['uuid'] ?? ''));
		if ($uuid === '' || substr((string)($data['windowStart'] ?? ''), 0, 19) >= $cutoff) {
			return null;
		}

		return $uuid;
	}//end expiredUuid()

	/**
	 * Delete one sample; a failure is logged and answers false.
	 *
	 * @param string $uuid The sample.
	 *
	 * @return bool Whether it was deleted.
	 */
	private function deleteSample(string $uuid): bool {
		$target = new ObjectFindTarget(register: AppHealthServiceInterface::REGISTER_SLUG, schema: AppHealthServiceInterface::SCHEMA_SLUG);
		try {
			$this->objectService->deleteObject(new ObjectDeletion(uuid: $uuid, target: $target), _rbac: false, _multitenancy: false);
			return true;
		} catch (Throwable $e) {
			$this->logger->warning('Buildiq: an app health sample could not be deleted', ['uuid' => $uuid, 'exception' => $e->getMessage()]);
			return false;
		}
	}//end deleteSample()
}//end class
