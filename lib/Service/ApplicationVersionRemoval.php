<?php

/**
 * Buildiq ApplicationVersionRemoval
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-25
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Kernel\Contracts\ApplicationVersionServiceInterface;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\RegisterService;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Deletes an ApplicationVersion with the chosen register strategy (spec REQ-OBV-108): drop the per-version register,
 * flag it orphaned for a later sweep, or keep it. A version the Application's production version points at is refused.
 *
 * @spec openspec/specs/application-versions/spec.md
 */
class ApplicationVersionRemoval {

	/**
	 * Valid strategy values accepted by {@see deleteVersion()}.
	 *
	 * @var array<int,string>
	 */
	private const VALID_STRATEGIES = [
		ApplicationVersionService::STRATEGY_DELETE_NOW,
		ApplicationVersionService::STRATEGY_ORPHAN_GRACE,
		ApplicationVersionService::STRATEGY_KEEP_REGISTER,
	];

	/**
	 * @param LoggerInterface        $logger          Logger.
	 * @param ObjectServiceInterface $objectService   Reads and deletes the version and Application objects.
	 * @param RegisterService        $registerService Drops a per-version register.
	 * @param RegisterMapper         $registerMapper  Reads and flags a per-version register.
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
	 * Delete an ApplicationVersion using the named strategy (spec REQ-OBV-108).
	 *
	 * Branching effect chain:
	 *
	 *   - `delete-now`: drop the per-version register (and every row inside
	 *     it) via {@see RegisterService::delete()}, then delete the
	 *     ApplicationVersion row.
	 *   - `orphan-grace`: mark the per-version register orphaned by writing
	 *     a timestamped flag into its `configuration` array, then delete the
	 *     ApplicationVersion row. A background job (out of scope here)
	 *     prunes registers orphaned for more than 30 days.
	 *   - `keep-register`: leave the register untouched; delete only the
	 *     ApplicationVersion row.
	 *
	 * Rejects deletion of an ApplicationVersion currently pointed at by its
	 * parent Application's `productionVersion`.
	 *
	 * @param string $versionUuid UUID of the ApplicationVersion to delete
	 * @param string $strategy One of the STRATEGY_* constants
	 *
	 * @return void
	 *
	 * @throws RuntimeException On unknown strategy, missing version, or
	 *                          production-version refusal
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-25
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	public function deleteVersion(string $versionUuid, string $strategy): void {
		$this->assertValidStrategy(strategy: $strategy);

		$version = $this->objectService->find(
			id: $versionUuid,
			options: $this->versionOptions()
		);

		if ($version === null) {
			throw new RuntimeException(
				message: sprintf('ApplicationVersion %s does not exist — nothing to delete.', $versionUuid)
			);
		}

		$versionData = ObjectRecord::toArray(object: $version);
		$this->assertNotProductionVersion(versionData: $versionData, versionUuid: $versionUuid);

		$registerSlug = (string)($versionData['register'] ?? '');

		// REQ-OBV-111 / design Decision 2: never drop a register shared with
		// production. When this version's register is the SAME as the parent
		// Application's production version's register (manifest-only case),
		// downgrade `delete-now` to keep-register — dropping a shared register
		// would destroy production data.
		$effectiveStrategy = $strategy;
		if ($strategy === ApplicationVersionService::STRATEGY_DELETE_NOW
			&& $this->registerSharedWithProduction(versionData: $versionData, registerSlug: $registerSlug) === true
		) {
			$this->logger->warning(
				sprintf(
					'Buildiq: delete-now on ApplicationVersion %s downgraded to keep-register — register %s is shared with production.',
					$versionUuid,
					$registerSlug
				)
			);
			$effectiveStrategy = ApplicationVersionService::STRATEGY_KEEP_REGISTER;
		}

		$this->applyRegisterStrategy(strategy: $effectiveStrategy, registerSlug: $registerSlug, versionUuid: $versionUuid);

		$this->objectService->deleteObject(new ObjectDeletion(uuid: $versionUuid));
	}//end deleteVersion()

	/**
	 * Apply a delete strategy to the version's register: drop it, flag it orphaned, or keep it.
	 *
	 * @param string $strategy     The effective strategy.
	 * @param string $registerSlug The version's register slug.
	 * @param string $versionUuid  The version being deleted.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-versions/spec.md
	 */
	private function applyRegisterStrategy(string $strategy, string $registerSlug, string $versionUuid): void {
		switch ($strategy) {
			case ApplicationVersionService::STRATEGY_DELETE_NOW:
				$this->dropPerVersionRegister(registerSlug: $registerSlug, versionUuid: $versionUuid);
				break;
			case ApplicationVersionService::STRATEGY_ORPHAN_GRACE:
				$this->flagRegisterOrphaned(registerSlug: $registerSlug, versionUuid: $versionUuid);
				break;
			case ApplicationVersionService::STRATEGY_KEEP_REGISTER:
				// No-op on the register — admin retains the data.
				$this->logger->info(
					sprintf(
						'Buildiq: keep-register strategy on ApplicationVersion %s — register %s left untouched.',
						$versionUuid,
						$registerSlug
					)
				);
				break;
		}//end switch
	}//end applyRegisterStrategy()

	/**
	 * Reject an unknown deletion strategy.
	 *
	 * @param string $strategy Strategy value to validate
	 *
	 * @return void
	 *
	 * @throws RuntimeException When the strategy is not recognised
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-25
	 */
	private function assertValidStrategy(string $strategy): void {
		if (in_array($strategy, self::VALID_STRATEGIES, true) === false) {
			throw new RuntimeException(
				message: sprintf(
					'Unknown deletion strategy "%s" — must be one of: %s',
					$strategy,
					implode(', ', self::VALID_STRATEGIES)
				)
			);
		}
	}//end assertValidStrategy()

	/**
	 * Reject deletion when the version is the parent's production version.
	 *
	 * @param array<string,mixed> $versionData Normalised ApplicationVersion data
	 * @param string $versionUuid The version's UUID
	 *
	 * @return void
	 *
	 * @throws RuntimeException When the row is the parent's productionVersion
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-25
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function assertNotProductionVersion(array $versionData, string $versionUuid): void {
		$applicationUuid = (string)($versionData['application'] ?? '');
		if ($applicationUuid === '') {
			return;
		}

		$application = $this->objectService->find(
			id: $applicationUuid,
			options: $this->applicationOptions()
		);

		if ($application === null) {
			return;
		}

		$applicationData = ObjectRecord::toArray(object: $application);
		$productionVersion = (string)($applicationData['productionVersion'] ?? '');
		if ($productionVersion === '' || $productionVersion !== $versionUuid) {
			return;
		}

		throw new RuntimeException(
			message: sprintf(
				'Cannot delete ApplicationVersion %s — it is the production version for Application %s.',
				$versionUuid,
				$applicationUuid
			)
		);
	}//end assertNotProductionVersion()

	/**
	 * Whether the given version's register is shared with production (REQ-OBV-111).
	 *
	 * Returns true when the version's `register` equals the parent Application's
	 * production version's `register` (the manifest-only / shared-register case).
	 * Handles both the UUID-string and inline-object shapes of
	 * `Application.productionVersion`.
	 *
	 * @param array<string,mixed> $versionData Normalised ApplicationVersion data
	 * @param string $registerSlug The version's register slug
	 *
	 * @return bool True when the register is shared with production
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function registerSharedWithProduction(array $versionData, string $registerSlug): bool {
		if ($registerSlug === '') {
			return false;
		}

		$applicationUuid = (string)($versionData['application'] ?? '');
		if ($applicationUuid === '') {
			return false;
		}

		$application = $this->objectService->find(
			id: $applicationUuid,
			options: $this->applicationOptions()
		);
		if ($application === null) {
			return false;
		}

		$productionRegister = $this->productionRegisterOf(
			productionVersion: (ObjectRecord::toArray(object: $application)['productionVersion'] ?? null)
		);

		return ($productionRegister !== '' && $productionRegister === $registerSlug);
	}//end registerSharedWithProduction()

	/**
	 * Drop a per-version register entirely (delete-now strategy).
	 *
	 * @param string $registerSlug The OR register slug to drop
	 * @param string $versionUuid The owning ApplicationVersion UUID (diagnostics)
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-25
	 */
	private function dropPerVersionRegister(string $registerSlug, string $versionUuid): void {
		if ($registerSlug === '') {
			$this->logger->warning(
				sprintf(
					'Buildiq: ApplicationVersion %s has no register slug; nothing to drop.',
					$versionUuid
				)
			);
			return;
		}

		try {
			$register = $this->registerMapper->find($registerSlug, _multitenancy: false);
		} catch (Throwable $e) {
			$this->logger->warning(
				sprintf(
					'Buildiq: register %s not found while deleting ApplicationVersion %s (%s) — continuing.',
					$registerSlug,
					$versionUuid,
					$e->getMessage()
				)
			);
			return;
		}

		$this->registerService->delete(register: $register);
		$this->logger->info(
			sprintf(
				'Buildiq: dropped per-version register %s for ApplicationVersion %s.',
				$registerSlug,
				$versionUuid
			)
		);
	}//end dropPerVersionRegister()

	/**
	 * Mark a per-version register as orphaned (orphan-grace strategy).
	 *
	 * Writes an `orphanedAt` ISO 8601 timestamp into the Register's
	 * `configuration` JSON column via RegisterMapper::update(). A background
	 * job (out of scope for this spec) prunes registers orphaned for
	 * more than 30 days.
	 *
	 * @param string $registerSlug The OR register slug to flag
	 * @param string $versionUuid The owning ApplicationVersion UUID (diagnostics)
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-25
	 */
	private function flagRegisterOrphaned(string $registerSlug, string $versionUuid): void {
		if ($registerSlug === '') {
			$this->logger->warning(
				sprintf(
					'Buildiq: ApplicationVersion %s has no register slug; nothing to orphan-flag.',
					$versionUuid
				)
			);
			return;
		}

		try {
			$register = $this->registerMapper->find($registerSlug, _multitenancy: false);
		} catch (Throwable $e) {
			$this->logger->warning(
				sprintf(
					'Buildiq: register %s not found while orphan-flagging for ApplicationVersion %s (%s).',
					$registerSlug,
					$versionUuid,
					$e->getMessage()
				)
			);
			return;
		}

		$configuration = $register->getConfiguration();
		$configuration['orphanedAt'] = gmdate(format: 'Y-m-d\TH:i:s\Z');
		$register->setConfiguration($configuration);
		$this->registerMapper->update($register);
		$this->logger->info(
			sprintf(
				'Buildiq: orphan-flagged register %s for ApplicationVersion %s at %s.',
				$registerSlug,
				$versionUuid,
				$configuration['orphanedAt']
			)
		);
	}//end flagRegisterOrphaned()

	/**
	 * The register slug of an application's production version, inline or referenced.
	 *
	 * @param mixed $productionVersion The application's `productionVersion` value.
	 *
	 * @return string The register slug, '' when none can be read.
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function productionRegisterOf(mixed $productionVersion): string {
		if (is_array($productionVersion) === true) {
			return (string)($productionVersion['register'] ?? '');
		}

		$productionUuid = (string)($productionVersion ?? '');
		if ($productionUuid === '') {
			return '';
		}

		$options = $this->versionOptions();
		$prod = $this->objectService->find(id: $productionUuid, options: $options);
		if ($prod === null) {
			return '';
		}

		return (string)(ObjectRecord::toArray(object: $prod)['register'] ?? '');
	}//end productionRegisterOf()

	/**
	 * The find options of an ApplicationVersion object.
	 *
	 * @return ObjectFindOptions
	 */
	private function versionOptions(): ObjectFindOptions {
		return new ObjectFindOptions(
			register: ApplicationVersionServiceInterface::REGISTER_SLUG,
			schema: ApplicationVersionServiceInterface::APPLICATION_VERSION_SCHEMA
		);
	}//end versionOptions()

	/**
	 * The find options of an Application object.
	 *
	 * @return ObjectFindOptions
	 */
	private function applicationOptions(): ObjectFindOptions {
		return new ObjectFindOptions(
			register: ApplicationVersionServiceInterface::REGISTER_SLUG,
			schema: ApplicationVersionServiceInterface::APPLICATION_SCHEMA
		);
	}//end applicationOptions()
}//end class
