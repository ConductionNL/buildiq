<?php

/**
 * Buildiq VersionRecordStore
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service\Promotion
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

namespace OCA\Buildiq\Service\Promotion;

use OCA\Buildiq\Exception\VersionLockedException;
use OCA\Buildiq\Kernel\Contracts\ApplicationVersionServiceInterface;
use OCA\Buildiq\Kernel\Contracts\VersionPromotionServiceInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\LockRequest;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\UnlockRequest;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Loads an ApplicationVersion and holds the promotion lock on it.
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-63
 */
class VersionRecordStore {
	/**
	 * Default lock duration in seconds passed to OR's `lockObject()`.
	 *
	 * OR auto-extends the lock on save; this value is the safety net if
	 * the caller's flow stalls.
	 */
	private const LOCK_DURATION_SECONDS = 60;

	/**
	 * Constructor.
	 *
	 * @param ObjectServiceInterface $objectService OpenRegister object service.
	 * @param LoggerInterface $logger PSR logger.
	 * @param PromotionRowShape $rows Reads rows into plain arrays.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ObjectServiceInterface $objectService,
		private readonly LoggerInterface $logger,
		private readonly PromotionRowShape $rows,
	) {
	}//end __construct()
	/**
	 * Load an ApplicationVersion row by UUID via OR's object service.
	 *
	 * @param string $uuid UUID to fetch
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/specs/version-promotion/spec.md
	 */
	public function loadVersion(string $uuid): array {
		$entity = $this->objectService->find(
			id: $uuid,
			options: new ObjectFindOptions(
				register: VersionPromotionServiceInterface::REGISTER_SLUG,
				schema: VersionPromotionServiceInterface::APPLICATION_VERSION_SCHEMA
			)
		);

		if ($entity === null) {
			return [];
		}

		return $this->rows->normaliseObjectArray(object: $entity);
	}//end loadVersion()
	/**
	 * Acquire OR's object lock on the target ApplicationVersion row (spec REQ-OBVP-006).
	 *
	 * On contention we surface a 409-mapped {@see VersionLockedException}
	 * with `lockedBy` + `expiresAt` read from the target row's `@self.locked`.
	 *
	 * @param string $targetUuid UUID of the target row
	 *
	 * @return void
	 *
	 * @throws VersionLockedException When OR's lockObject reports contention
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-64
	 */
	public function acquireLock(string $targetUuid): void {
		try {
			$this->objectService->lockObject(
				new LockRequest(
					identifier: $targetUuid,
					process: 'buildiq.version-promotion',
					duration: self::LOCK_DURATION_SECONDS
				)
			);
		} catch (Throwable $e) {
			// ObjectService surfaces OR's LockedException + any other lock
			// failure. We translate both into VersionLockedException with
			// best-effort metadata; if OR didn't supply the lock context,
			// the controller still returns 409 + `code: "version_locked"`.
			$lock = $this->readLock(targetUuid: $targetUuid);
			$lockedBy = $this->rows->stringOrNull(value: ($lock['user'] ?? null));
			$expiresAt = $this->rows->stringOrNull(value: ($lock['expiration'] ?? null));

			throw new VersionLockedException(
				lockedBy: $lockedBy,
				expiresAt: $expiresAt,
				message: 'Target ApplicationVersion ' . $targetUuid . ' is locked: ' . $e->getMessage(),
				previous: $e
			);
		}//end try
	}//end acquireLock()
	/**
	 * Release the OR object lock on the target ApplicationVersion row.
	 *
	 * Failures are logged and swallowed — the lock release is a cleanup
	 * step that must not mask the surrounding success or failure.
	 *
	 * @param string $targetUuid UUID of the target row
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-64
	 */
	public function releaseLock(string $targetUuid): void {
		try {
			$this->objectService->unlockObject(new UnlockRequest(identifier: $targetUuid));
		} catch (Throwable $e) {
			$this->logger->warning(
				'Buildiq: failed to release lock on target ' . $targetUuid . ': ' . $e->getMessage()
			);
		}
	}//end releaseLock()
	/**
	 * Read the lock payload stored on the target row (`@self.locked`).
	 *
	 * Best effort: a failed lookup yields an empty array so the 409 still
	 * goes out, only without the holder and expiry.
	 *
	 * @param string $targetUuid UUID of the locked row
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-64
	 */
	private function readLock(string $targetUuid): array {
		try {
			$target = $this->loadVersion(uuid: $targetUuid);
		} catch (Throwable $e) {
			$this->logger->debug(
				'Buildiq: lock lookup for ' . $targetUuid . ' failed: ' . $e->getMessage()
			);
			return [];
		}

		$lock = ($target['@self']['locked'] ?? null);
		if (is_array($lock) === false) {
			return [];
		}

		return $lock;
	}//end readLock()
	/**
	 * Save an ApplicationVersion, without RBAC or multitenancy, and return it as an array.
	 *
	 * @param array<string,mixed> $version The version to store.
	 * @param string $uuid The version's uuid.
	 *
	 * @return array<string,mixed> The stored version.
	 *
	 * @spec openspec/specs/version-promotion/spec.md
	 */
	public function saveVersion(array $version, string $uuid): array {
		$saved = $this->objectService->saveObject(
			object: $version,
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(
					register: VersionPromotionServiceInterface::REGISTER_SLUG,
					schema: VersionPromotionServiceInterface::APPLICATION_VERSION_SCHEMA
				),
				uuid: $uuid
			),
			_rbac: false,
			_multitenancy: false
		);

		return $this->rows->normaliseObjectArray(object: $saved);
	}//end saveVersion()

	/**
	 * Load the Application a version belongs to, as an array; empty when it cannot be found.
	 *
	 * @param string $uuid The Application uuid.
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/specs/app-release-test-gate/spec.md#requirement-release-waits-for-a-green-suite-req-bqrt-004
	 */
	public function loadApplication(string $uuid): array {
		$entity = $this->objectService->find(
			id: $uuid,
			options: new ObjectFindOptions(
				register: VersionPromotionServiceInterface::REGISTER_SLUG,
				schema: ApplicationVersionServiceInterface::APPLICATION_SCHEMA
			)
		);
		if ($entity === null) {
			return [];
		}

		return $this->rows->normaliseObjectArray(object: $entity);
	}//end loadApplication()
}//end class
