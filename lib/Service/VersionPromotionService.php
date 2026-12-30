<?php

/**
 * Buildiq VersionPromotionService
 *
 * Owns the imperative promotion flow defined in spec
 * `buildiq-version-promotion` and ADR-002. Responsibilities:
 *
 *   - Resolve the target as `sourceVersion.promotesTo` (spec REQ-OBVP-001).
 *   - Validate the strategy against the closed enum
 *     `start-with-source-data | migrate-existing-data | empty-start`
 *     (spec REQ-OBVP-001).
 *   - Acquire OR's object lock on the target row (spec REQ-OBVP-006); release
 *     in a `finally` regardless of outcome.
 *   - Run the strategy branch (spec REQ-OBVP-002 / -003 / -004): manage rows
 *     and forward the source's schema set to OR's register-merge surface
 *     (spec REQ-OBVP-005 — deferred to OR).
 *   - Replace the target's `manifest` + `semver` with the source's (spec
 *     REQ-OBVP-008).
 *   - On any failure, flip the target's status to `archived`, stamp
 *     `_self.promotionFailedAt`, save, and re-throw a 500-mapped
 *     {@see PromotionFailedException} (spec REQ-OBVP-009).
 *
 * Per ADR-031 §Exceptions, every branch in this file is classified
 * imperative — the design decisions are documented in the change's
 * design.md "Declarative-vs-imperative decision section".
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
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-59
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-60
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-61
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-62
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-63
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-64
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-66
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-67
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-68
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Exception\InvalidStrategyException;
use OCA\Buildiq\Exception\NoPromoteTargetException;
use OCA\Buildiq\Exception\PromotionFailedException;
use OCA\Buildiq\Exception\VersionLockedException;
use OCA\Buildiq\Kernel\Contracts\VersionPromotionServiceInterface;
use OCA\Buildiq\Service\Promotion\PromotionRowShape;
use OCA\Buildiq\Service\Promotion\RegisterRowCopier;
use OCA\Buildiq\Service\Promotion\VersionRecordStore;
use OCA\Buildiq\Support\ReleaseOverride;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Imperative business-logic surface for ApplicationVersion promotion.
 */
class VersionPromotionService implements VersionPromotionServiceInterface {
	/**
	 * Strategy: replace target rows with source rows, import source schemas.
	 */
	public const STRATEGY_START_WITH_SOURCE_DATA = 'start-with-source-data';

	/**
	 * Strategy: keep target rows; OR handles schema-migration column-level changes.
	 */
	public const STRATEGY_MIGRATE_EXISTING_DATA = 'migrate-existing-data';

	/**
	 * Strategy: wipe target rows; install source's schema set.
	 */
	public const STRATEGY_EMPTY_START = 'empty-start';

	/**
	 * Closed enum of accepted strategy values.
	 *
	 * @var array<int,string>
	 */
	public const VALID_STRATEGIES = [
		self::STRATEGY_START_WITH_SOURCE_DATA,
		self::STRATEGY_MIGRATE_EXISTING_DATA,
		self::STRATEGY_EMPTY_START,
	];

	/**
	 * Status string applied to a target after a failed promotion (spec REQ-OBVP-009).
	 */
	private const STATUS_ARCHIVED = 'archived';

	/**
	 * Constructor.
	 *
	 * @param LoggerInterface $logger PSR logger
	 * @param VersionSchemaCarrier $schemaCarrier Carries schemas and manifest wiring to the target version
	 * @param ReleaseTestGate $testGate Runs the app's test suite before a promotion onto production
	 * @param VersionRecordStore $store Loads and saves versions and holds the promotion lock
	 * @param RegisterRowCopier $copier Empties or fills the target version's register
	 * @param PromotionRowShape $rows Reads uuids, schemas and plain arrays out of rows
	 *
	 * @return void
	 */
	public function __construct(
		private readonly LoggerInterface $logger,
		private readonly VersionSchemaCarrier $schemaCarrier,
		private readonly ReleaseTestGate $testGate,
		private readonly VersionRecordStore $store,
		private readonly RegisterRowCopier $copier,
		private readonly PromotionRowShape $rows,
	) {
	}//end __construct()

	/**
	 * Pure-function default-strategy rule (spec REQ-OBVP-011 / Decision 3).
	 *
	 * Returns `migrate-existing-data` when the target version IS the
	 * Application's `productionVersion`; otherwise returns
	 * `start-with-source-data`. Never returns `empty-start`.
	 *
	 * @param array<string,mixed> $application Application object (must carry `productionVersion`)
	 * @param array<string,mixed> $target Target ApplicationVersion object (must carry `id` / `uuid`)
	 *
	 * @return string One of {@see self::STRATEGY_MIGRATE_EXISTING_DATA},
	 *                {@see self::STRATEGY_START_WITH_SOURCE_DATA}.
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-68
	 */
	public static function defaultStrategyFor(array $application, array $target): string {
		$productionUuid = (string)($application['productionVersion'] ?? '');
		$targetUuid = (string)($target['id'] ?? ($target['uuid'] ?? ''));

		if ($productionUuid !== '' && $targetUuid !== '' && $productionUuid === $targetUuid) {
			return self::STRATEGY_MIGRATE_EXISTING_DATA;
		}

		return self::STRATEGY_START_WITH_SOURCE_DATA;
	}//end defaultStrategyFor()

	/**
	 * Orchestrate promotion from source to its `promotesTo` target (spec REQ-OBVP-001..-009).
	 *
	 * Acquires the OR object lock on the target, runs the strategy branch
	 * inside a `try { … }` block, and releases the lock in a `finally`
	 * regardless of outcome. On failure the target is archived and
	 * a {@see PromotionFailedException} is re-thrown so the controller can
	 * map it to a 500 response.
	 *
	 * A promotion onto the Application's production version first runs the
	 * app's test suite on the source (lifecycle-release-test-gate D2): a
	 * failing suite throws before the lock is taken and nothing is written,
	 * unless `$override` is an owner's "release anyway" with a reason.
	 *
	 * @param array<string,mixed> $source Source ApplicationVersion object data
	 * @param string $strategy One of {@see self::VALID_STRATEGIES}
	 * @param ReleaseOverride|null $override An owner's "release anyway", when asked for
	 *
	 * @return array<string,mixed> The updated target ApplicationVersion data
	 *
	 * @throws NoPromoteTargetException When the source has no `promotesTo`
	 * @throws InvalidStrategyException When the strategy is missing or unknown
	 * @throws VersionLockedException When OR's lock is held by another caller
	 * @throws PromotionFailedException When the strategy branch fails midway
	 * @throws \OCA\Buildiq\Exception\ReleaseTestsFailedException When the target is production and the suite fails
	 * @throws \OCA\Buildiq\Exception\ReleaseOverrideRefusedException When the override is not an owner's or has no reason
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-59
	 * @spec openspec/specs/app-release-test-gate/spec.md#requirement-release-waits-for-a-green-suite-req-bqrt-004
	 */
	#[\Override]
	public function promote(array $source, string $strategy, ?ReleaseOverride $override = null): array {
		$this->assertValidStrategy(strategy: $strategy);

		$targetUuid = $this->resolveTargetUuid(source: $source);
		$target = $this->store->loadVersion(uuid: $targetUuid);

		$this->guardProductionPromotion(source: $source, targetUuid: $targetUuid, override: $override);

		$this->store->acquireLock(targetUuid: $targetUuid);

		try {
			$updated = $this->runStrategy(strategy: $strategy, source: $source, target: $target);
			return $updated;
		} catch (PromotionFailedException $e) {
			// Already handled — re-throw after lock release.
			throw $e;
		} catch (Throwable $e) {
			// Convert any other failure into the on-failure flow.
			$this->handlePromotionFailure(targetUuid: $targetUuid, strategy: $strategy, error: $e);
		} finally {
			$this->store->releaseLock(targetUuid: $targetUuid);
		}//end try
	}//end promote()

	/**
	 * Branch on strategy and run the matching imperative step.
	 *
	 * Separate `private` methods make each branch independently
	 * unit-testable.
	 *
	 * @param string $strategy Validated strategy string
	 * @param array<string,mixed> $source Source ApplicationVersion
	 * @param array<string,mixed> $target Target ApplicationVersion
	 *
	 * @return array<string,mixed> The updated target row
	 *
	 * @throws PromotionFailedException On any failure inside the branch
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-60
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-61
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-62
	 */
	private function runStrategy(string $strategy, array $source, array $target): array {
		try {
			switch ($strategy) {
				case self::STRATEGY_START_WITH_SOURCE_DATA:
					return $this->runStartWithSourceData(source: $source, target: $target);
				case self::STRATEGY_MIGRATE_EXISTING_DATA:
					return $this->runMigrateExistingData(source: $source, target: $target);
				case self::STRATEGY_EMPTY_START:
					return $this->runEmptyStart(source: $source, target: $target);
				default:
					// Defensive — assertValidStrategy() already rejected this.
					throw new InvalidStrategyException(
						message: sprintf('Unhandled strategy "%s" in runStrategy().', $strategy)
					);
			}//end switch
		} catch (Throwable $e) {
			$targetUuid = (string)($target['id'] ?? ($target['uuid'] ?? ''));
			$this->handlePromotionFailure(targetUuid: $targetUuid, strategy: $strategy, error: $e);
		}//end try
	}//end runStrategy()

	/**
	 * Strategy: start-with-source-data (spec REQ-OBVP-002).
	 *
	 * Schema-import → delete-all-target-rows → copy-source-rows → write
	 * manifest + semver → save.
	 *
	 * @param array<string,mixed> $source Source ApplicationVersion
	 * @param array<string,mixed> $target Target ApplicationVersion
	 *
	 * @return array<string,mixed> The updated target row
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-60
	 */
	private function runStartWithSourceData(array $source, array $target): array {
		$maps = $this->schemaCarrier->carrySchemas(source: $source, target: $target);
		$this->copier->wipeTargetRegister(target: $target);
		$this->copier->copyRowsFromSource(source: $source, target: $target, schemaIds: $maps['schemaIds']);
		return $this->applyManifestAndSemver(source: $source, target: $target, maps: $maps);
	}//end runStartWithSourceData()

	/**
	 * Strategy: migrate-existing-data (spec REQ-OBVP-003).
	 *
	 * Schema-import (OR handles column-level migration) → leave target rows
	 * → write manifest + semver → save.
	 *
	 * @param array<string,mixed> $source Source ApplicationVersion
	 * @param array<string,mixed> $target Target ApplicationVersion
	 *
	 * @return array<string,mixed> The updated target row
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-61
	 */
	private function runMigrateExistingData(array $source, array $target): array {
		$maps = $this->schemaCarrier->carrySchemas(source: $source, target: $target);
		return $this->applyManifestAndSemver(source: $source, target: $target, maps: $maps);
	}//end runMigrateExistingData()

	/**
	 * Strategy: empty-start (spec REQ-OBVP-004).
	 *
	 * Delete-all-target-rows → schema-import → write manifest + semver → save.
	 *
	 * @param array<string,mixed> $source Source ApplicationVersion
	 * @param array<string,mixed> $target Target ApplicationVersion
	 *
	 * @return array<string,mixed> The updated target row
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-62
	 */
	private function runEmptyStart(array $source, array $target): array {
		$this->copier->wipeTargetRegister(target: $target);
		$maps = $this->schemaCarrier->carrySchemas(source: $source, target: $target);
		return $this->applyManifestAndSemver(source: $source, target: $target, maps: $maps);
	}//end runEmptyStart()

	/**
	 * Write the source's manifest + semver onto the target row, then save (spec REQ-OBVP-008).
	 *
	 * Marks the target's `status` as `published` so a previously-archived
	 * target recovers (idempotent re-promotion, REQ-OBVP-009 scenario 2).
	 *
	 * The manifest is rewired to the target's own register and schemas on the
	 * way over, see {@see VersionSchemaCarrier::rewriteManifestWiring()}.
	 *
	 * @param array<string,mixed> $source Source ApplicationVersion
	 * @param array<string,mixed> $target Target ApplicationVersion
	 * @param array{schemaSlugs: array<string,string>, schemaIds: array<string,string>} $maps Source to target schema maps
	 *
	 * @return array<string,mixed> The persisted target row
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-66
	 */
	private function applyManifestAndSemver(array $source, array $target, array $maps): array {
		$targetUuid = (string)($target['id'] ?? ($target['uuid'] ?? ''));
		$manifest = $source['manifest'] ?? ($target['manifest'] ?? []);
		if (isset($source['manifest']) === true) {
			$manifest = $this->schemaCarrier->rewriteManifestWiring(
				node: $manifest,
				sourceRegister: (string)($source['register'] ?? ''),
				targetRegister: (string)($target['register'] ?? ''),
				maps: $maps
			);
		}

		$target['manifest'] = $manifest;
		$target['semver'] = (string)($source['semver'] ?? ($target['semver'] ?? '0.1.0'));
		$target['status'] = 'published';

		return $this->store->saveVersion(version: $target, uuid: $targetUuid);
	}//end applyManifestAndSemver()

	/**
	 * On-failure path: flip target to archived, stamp metadata, save, re-throw 500 (spec REQ-OBVP-009).
	 *
	 * Called from inside the `try` block in {@see runStrategy()}. The
	 * surrounding `finally` releases the lock independently — this method
	 * MUST NOT swallow or wrap the lock-release error.
	 *
	 * @param string $targetUuid UUID of the target row
	 * @param string $strategy Strategy the admin chose
	 * @param Throwable $error The underlying failure
	 *
	 * @return never
	 *
	 * @throws PromotionFailedException Always
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-67
	 */
	private function handlePromotionFailure(string $targetUuid, string $strategy, Throwable $error): never {
		$message = $error->getMessage();
		$this->logger->error(
			'Buildiq: promotion failed (strategy ' . $strategy . ', target ' . $targetUuid . '): ' . $message,
			['exception' => $error]
		);

		try {
			$current = $this->store->loadVersion(uuid: $targetUuid);
			$current['status'] = self::STATUS_ARCHIVED;

			$self = ($current['_self'] ?? []);
			if (is_array($self) === false) {
				$self = [];
			}

			$self['promotionFailedAt'] = gmdate(format: 'Y-m-d\TH:i:s\Z');
			$current['_self'] = $self;

			$this->store->saveVersion(version: $current, uuid: $targetUuid);
		} catch (Throwable $persistError) {
			// Persisting the archived flip itself failed — log and continue
			// so we still surface the original failure to the caller.
			$this->logger->error(
				'Buildiq: failed to persist archived flip for target ' . $targetUuid . ': '
				. $persistError->getMessage(),
				['exception' => $persistError]
			);
		}//end try

		throw new PromotionFailedException(
			strategy: $strategy,
			message: $message,
			previous: $error
		);
	}//end handlePromotionFailure()

	/**
	 * Run the test gate when the promotion lands on the Application's production version.
	 *
	 * The suite runs on the source, whose manifest the target receives. The
	 * Application is read to know which version is production; when it cannot
	 * be read the promotion stops rather than skip the gate.
	 *
	 * @param array<string,mixed> $source The source ApplicationVersion.
	 * @param string $targetUuid The target's uuid.
	 * @param ReleaseOverride|null $override An owner's "release anyway", when asked for.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When the Application cannot be read.
	 *
	 * @spec openspec/specs/app-release-test-gate/spec.md#requirement-release-waits-for-a-green-suite-req-bqrt-004
	 */
	private function guardProductionPromotion(array $source, string $targetUuid, ?ReleaseOverride $override): void {
		$applicationUuid = (string)($source['application'] ?? '');
		$application = [];
		if ($applicationUuid !== '') {
			$application = $this->store->loadApplication(uuid: $applicationUuid);
		}

		if ($application === []) {
			throw new RuntimeException(
				message: sprintf('Application %s of the promoted version could not be read; the promotion was not run.', $applicationUuid)
			);
		}

		if ((string)($application['productionVersion'] ?? '') !== $targetUuid) {
			return;
		}

		$this->testGate->guard(
			application: $application + ['id' => $applicationUuid],
			version: $source,
			trigger: ReleaseTestGate::TRIGGER_PROMOTION,
			override: $override
		);
	}//end guardProductionPromotion()

	/**
	 * Resolve the target UUID from the source's `promotesTo` field (spec REQ-OBVP-001).
	 *
	 * @param array<string,mixed> $source Source ApplicationVersion
	 *
	 * @return string UUID of the target version
	 *
	 * @throws NoPromoteTargetException When `promotesTo` is null / empty
	 */
	private function resolveTargetUuid(array $source): string {
		$target = $source['promotesTo'] ?? null;
		if (is_string($target) === false || $target === '') {
			throw new NoPromoteTargetException(
				message: 'Source ApplicationVersion has no promotesTo target.'
			);
		}

		return $target;
	}//end resolveTargetUuid()

	/**
	 * Reject any strategy outside {@see self::VALID_STRATEGIES} (spec REQ-OBVP-001).
	 *
	 * @param string $strategy Strategy value supplied by the client
	 *
	 * @return void
	 *
	 * @throws InvalidStrategyException When the strategy is missing or unknown
	 */
	private function assertValidStrategy(string $strategy): void {
		if (in_array($strategy, self::VALID_STRATEGIES, true) === false) {
			throw new InvalidStrategyException(
				message: sprintf(
					'Unknown promotion strategy "%s" — must be one of: %s',
					$strategy,
					implode(', ', self::VALID_STRATEGIES)
				)
			);
		}
	}//end assertValidStrategy()

}//end class
