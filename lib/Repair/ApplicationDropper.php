<?php

/**
 * ApplicationDropper: drops an Application and its per-app register.
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Repair;

use Closure;
use OCA\Buildiq\Kernel\Contracts\ApplicationVersionServiceInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Service\RegisterService;
use OCP\Migration\IOutput;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Drops one pre-migration Application: its per-app register first, then its row.
 * The work of {@see MigrateToVersionedModel}, moved out of it unchanged.
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-28
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-29
 */
class ApplicationDropper {
	/**
	 * The row was dropped (or there was nothing to drop).
	 */
	public const ROW_OK = 'row_ok';

	/**
	 * The row could not be dropped; always operator-facing.
	 */
	public const ROW_FAILED = 'row_failed';

	/**
	 * Constructor.
	 *
	 * @param LoggerInterface        $logger          PSR logger for diagnostics.
	 * @param ObjectServiceInterface $objectService   OpenRegister object service.
	 * @param RegisterService        $registerService OpenRegister register service.
	 * @param RegisterMapper         $registerMapper  Resolves register slugs.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly LoggerInterface $logger,
		private readonly ObjectServiceInterface $objectService,
		private readonly RegisterService $registerService,
		private readonly RegisterMapper $registerMapper,
	) {
	}//end __construct()

	/**
	 * Migrate a single pre-migration Application row.
	 *
	 * Drops the per-app register first; only deletes the row when the
	 * register drop succeeded. On failure, leaves the row in place so
	 * the operator can retry on the next upgrade after fixing the
	 * underlying issue (spec REQ-OBGFM-004).
	 *
	 * The repair step runs without a Nextcloud user session (Anonymous),
	 * which OpenRegister RBAC denies write access to by default. Both
	 * OpenRegister mutations are wrapped in `ObjectService::runAsSystem()`,
	 * elevating the caller to a trusted system principal for the duration of
	 * the callable only.
	 *
	 * @param array<string,mixed> $application Application row data
	 * @param IOutput $output Output channel for progress
	 *
	 * @return string One of self::ROW_OK, self::ROW_FAILED
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-28
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-29
	 */
	public function drop(array $application, IOutput $output): string {
		$slug = (string)($application['slug'] ?? '');
		if ($slug === '') {
			$this->logger->warning(
				'Buildiq: MigrateToVersionedModel skipped Application without slug',
				['application' => $application]
			);
			return self::ROW_FAILED;
		}

		if ($this->dropPerAppRegister(slug: $slug, output: $output) === false) {
			return self::ROW_FAILED;
		}

		return $this->deleteApplicationRow(application: $application, output: $output);
	}//end drop()

	/**
	 * Delete the Application row once its per-app register is gone.
	 *
	 * @param array<string, mixed> $application The Application row.
	 * @param IOutput              $output      The repair-step output.
	 *
	 * @return string ROW_OK or ROW_FAILED.
	 */
	private function deleteApplicationRow(array $application, IOutput $output): string {
		$slug            = (string)($application['slug'] ?? '');
		$applicationUuid = (string)($application['id'] ?? $application['uuid'] ?? '');
		if ($applicationUuid === '') {
			return $this->rowWithoutUuid(slug: $slug);
		}

		try {
			$this->deleteByUuid(uuid: $applicationUuid);
		} catch (Throwable $e) {
			$output->warning(self::rowDeleteFailedMessage(slug: $slug, reason: $e->getMessage()));
			$this->logRowDeleteFailed(slug: $slug, reason: $e->getMessage());
			return self::ROW_FAILED;
		}

		return $this->reportRowDropped(slug: $slug, output: $output);
	}//end deleteApplicationRow()

	/**
	 * Tell the operator an Application and its register were dropped.
	 *
	 * @param string  $slug   The Application slug.
	 * @param IOutput $output The repair-step output.
	 *
	 * @return string ROW_OK.
	 */
	private function reportRowDropped(string $slug, IOutput $output): string {
		$output->info(
			"Migrated-to-versioned-model: dropped Application '" . $slug . "' and register 'buildiq-" . $slug . "'"
		);
		return self::ROW_OK;
	}//end reportRowDropped()

	/**
	 * Log an Application row that has no uuid and so cannot be deleted.
	 *
	 * @param string $slug The Application slug.
	 *
	 * @return string ROW_FAILED.
	 */
	private function rowWithoutUuid(string $slug): string {
		$this->logger->warning(
			'Buildiq: MigrateToVersionedModel: Application \'' . $slug . '\' has no UUID; cannot delete row.'
		);
		return self::ROW_FAILED;
	}//end rowWithoutUuid()

	/**
	 * Delete one Application object with elevated rights.
	 *
	 * @param string $uuid The Application uuid.
	 *
	 * @return void
	 */
	private function deleteByUuid(string $uuid): void {
		$this->runElevated(
			work: function () use ($uuid): void {
				$this->objectService->deleteObject(new ObjectDeletion(uuid: $uuid));
			}
		);
	}//end deleteByUuid()

	/**
	 * Log a row delete that failed after the register was already dropped.
	 *
	 * @param string $slug   The Application slug.
	 * @param string $reason The failure message.
	 *
	 * @return void
	 */
	private function logRowDeleteFailed(string $slug, string $reason): void {
		$this->logger->error(
			'Buildiq: MigrateToVersionedModel: row-delete failed after register dropped',
			['slug' => $slug, 'exception' => $reason]
		);
	}//end logRowDeleteFailed()

	/**
	 * Warning text for an Application row that could not be deleted after its register was dropped.
	 *
	 * @param string $slug   The Application slug.
	 * @param string $reason The failure message.
	 *
	 * @return string The warning.
	 */
	private static function rowDeleteFailedMessage(string $slug, string $reason): string {
		return sprintf(
			'Migrated-to-versioned-model: dropped register \'%s\''
			. ' but FAILED to delete Application row \'%s\' (%s).',
			ApplicationVersionServiceInterface::VERSION_REGISTER_PREFIX . $slug,
			$slug,
			$reason
		);
	}//end rowDeleteFailedMessage()

	/**
	 * Drop the Application's per-version register when it exists.
	 *
	 * @param string  $slug   The Application slug.
	 * @param IOutput $output The repair output.
	 *
	 * @return bool False when the register exists but could not be dropped.
	 */
	private function dropPerAppRegister(string $slug, IOutput $output): bool {
		$register = $this->findPerAppRegister(slug: $slug);
		if ($register === null) {
			return true;
		}

		try {
			$this->deleteRegister(register: $register);
		} catch (Throwable $e) {
			$output->warning(self::registerDropFailedMessage(slug: $slug, reason: $e->getMessage()));
			$this->logRegisterDropFailed(slug: $slug, reason: $e->getMessage());
			return false;
		}

		return true;
	}//end dropPerAppRegister()

	/**
	 * Delete a register with elevated rights.
	 *
	 * @param Register $register The register to delete.
	 *
	 * @return void
	 */
	private function deleteRegister(Register $register): void {
		$this->runElevated(
			work: function () use ($register): void {
				$this->registerService->delete(register: $register);
			}
		);
	}//end deleteRegister()

	/**
	 * The per-app version register, or null when there is none to drop.
	 *
	 * @param string $slug The Application slug.
	 *
	 * @return Register|null The register, or null when it does not exist.
	 */
	private function findPerAppRegister(string $slug): ?Register {
		$perAppRegisterSlug = ApplicationVersionServiceInterface::VERSION_REGISTER_PREFIX . $slug;

		try {
			return $this->registerMapper->find($perAppRegisterSlug, _multitenancy: false);
		} catch (Throwable $e) {
			// No per-app register to drop; proceed to delete the row.
			$this->logger->debug(
				'Buildiq: MigrateToVersionedModel: register ' . $perAppRegisterSlug . ' not found (' . $e->getMessage() . '); proceeding to row delete.'
			);
			return null;
		}
	}//end findPerAppRegister()

	/**
	 * Warning text for a register that could not be dropped.
	 *
	 * @param string $slug   The Application slug.
	 * @param string $reason The failure message.
	 *
	 * @return string The warning.
	 */
	private static function registerDropFailedMessage(string $slug, string $reason): string {
		return sprintf(
			'Migrated-to-versioned-model: FAILED to drop register \'%s\''
			. ' for Application \'%s\' (%s); Application row NOT deleted.',
			ApplicationVersionServiceInterface::VERSION_REGISTER_PREFIX . $slug,
			$slug,
			$reason
		);
	}//end registerDropFailedMessage()

	/**
	 * Log that the register could not be dropped, so the Application row is kept.
	 *
	 * @param string $slug   The Application slug.
	 * @param string $reason The failure message.
	 *
	 * @return void
	 */
	private function logRegisterDropFailed(string $slug, string $reason): void {
		$this->logger->error(
			'Buildiq: MigrateToVersionedModel: register-delete failed; preserving Application row',
			[
				'slug'      => $slug,
				'register'  => ApplicationVersionServiceInterface::VERSION_REGISTER_PREFIX . $slug,
				'exception' => $reason,
			]
		);
	}//end logRegisterDropFailed()

	/**
	 * Run a unit of work under OpenRegister's system context.
	 *
	 * Extracted from {@see self::drop()}, which called this twice.
	 * `runAsSystem()` is declared on ObjectServiceInterface, so the
	 * `method_exists()` probe that used to guard it could never be false and
	 * the un-elevated fallback was unreachable — an OpenRegister old enough to
	 * lack the method also lacks the Contract namespace this class type-hints,
	 * so the app cannot resolve its dependencies there at all.
	 *
	 * @param Closure $work The work to run.
	 *
	 * @return void
	 */
	private function runElevated(Closure $work): void {
		$this->objectService->runAsSystem($work);

	}//end runElevated()
}//end class
