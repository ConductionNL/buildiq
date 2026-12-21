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
use OCA\Buildiq\Support\ReleaseOverride;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Kernel\Contracts\Value\LockRequest;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\UnlockRequest;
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
	 * Default lock duration in seconds passed to OR's `lockObject()`.
	 *
	 * OR auto-extends the lock on save; this value is the safety net if
	 * the caller's flow stalls.
	 */
	private const LOCK_DURATION_SECONDS = 60;

	/**
	 * Constructor.
	 *
	 * @param LoggerInterface $logger PSR logger
	 * @param ObjectServiceInterface $objectService OR object surface (lock, save, search, delete)
	 * @param RegisterMapper $registerMapper Resolves register slugs to entities
	 * @param VersionSchemaCarrier $schemaCarrier Carries schemas and manifest wiring to the target version
	 * @param RegisterRowReader $rowReader Reads a register's rows across every schema it owns
	 * @param ReleaseTestGate $testGate Runs the app's test suite before a promotion onto production
	 *
	 * @return void
	 */
	public function __construct(
		private readonly LoggerInterface $logger,
		private readonly ObjectServiceInterface $objectService,
		private readonly RegisterMapper $registerMapper,
		private readonly VersionSchemaCarrier $schemaCarrier,
		private readonly RegisterRowReader $rowReader,
		private readonly ReleaseTestGate $testGate,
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
		$target = $this->loadVersion(uuid: $targetUuid);

		$this->guardProductionPromotion(source: $source, targetUuid: $targetUuid, override: $override);

		$this->acquireLock(targetUuid: $targetUuid);

		try {
			$updated = $this->runStrategy(strategy: $strategy, pair: ['source' => $source, 'target' => $target]);
			return $updated;
		} catch (PromotionFailedException $e) {
			// Already handled — re-throw after lock release.
			throw $e;
		} catch (Throwable $e) {
			// Convert any other failure into the on-failure flow.
			$this->handlePromotionFailure(targetUuid: $targetUuid, strategy: $strategy, error: $e);
		} finally {
			$this->releaseLock(targetUuid: $targetUuid);
		}//end try
	}//end promote()

	/**
	 * Branch on strategy and run the matching imperative step.
	 *
	 * Separate `private` methods make each branch independently
	 * unit-testable.
	 *
	 * @param string $strategy Validated strategy string
	 * @param array{source: array<string,mixed>, target: array<string,mixed>} $pair Source and target ApplicationVersion
	 *
	 * @return array<string,mixed> The updated target row
	 *
	 * @throws PromotionFailedException On any failure inside the branch
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-60
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-61
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-62
	 */
	private function runStrategy(string $strategy, array $pair): array {
		try {
			switch ($strategy) {
				case self::STRATEGY_START_WITH_SOURCE_DATA:
					return $this->runStartWithSourceData(source: $pair['source'], target: $pair['target']);
				case self::STRATEGY_MIGRATE_EXISTING_DATA:
					return $this->runMigrateExistingData(source: $pair['source'], target: $pair['target']);
				case self::STRATEGY_EMPTY_START:
					return $this->runEmptyStart(source: $pair['source'], target: $pair['target']);
				default:
					// Defensive — assertValidStrategy() already rejected this.
					throw new InvalidStrategyException(
						message: sprintf('Unhandled strategy "%s" in runStrategy().', $strategy)
					);
			}//end switch
		} catch (Throwable $e) {
			$targetUuid = (string)($pair['target']['id'] ?? ($pair['target']['uuid'] ?? ''));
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
		$this->wipeTargetRegister(target: $target);
		$this->copyRowsFromSource(pair: compact('source', 'target'), schemaIds: $maps['schemaIds']);
		return $this->applyManifestAndSemver(pair: compact('source', 'target'), maps: $maps);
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
		return $this->applyManifestAndSemver(pair: compact('source', 'target'), maps: $maps);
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
		$this->wipeTargetRegister(target: $target);
		$maps = $this->schemaCarrier->carrySchemas(source: $source, target: $target);
		return $this->applyManifestAndSemver(pair: compact('source', 'target'), maps: $maps);
	}//end runEmptyStart()

	/**
	 * Delete every row in the target version's register (used by REQ-OBVP-002 / -004).
	 *
	 * The target ApplicationVersion row itself is NOT deleted — only the
	 * companion data rows hosted in its per-version register.
	 *
	 * @param array<string,mixed> $target Target ApplicationVersion
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-60
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-62
	 */
	private function wipeTargetRegister(array $target): void {
		$targetRegisterSlug = (string)($target['register'] ?? '');
		if ($targetRegisterSlug === '') {
			return;
		}

		$register = $this->registerMapper->find($targetRegisterSlug, _multitenancy: false);

		// Per schema, not per register. A register-only search names no table
		// for OpenRegister to read, so it answered [] for every target and
		// this wipe deleted nothing while empty-start reported published.
		$rows = $this->rowReader->rowsInRegister(
			register: $register,
			_rbac: false,
			_multitenancy: false
		);

		if ($rows === []) {
			return;
		}

		foreach ($rows as $row) {
			$uuid = $this->extractUuid(row: $row);
			if ($uuid === '') {
				continue;
			}

			$this->objectService->deleteObject(new ObjectDeletion(uuid: $uuid), _rbac: false, _multitenancy: false);
		}
	}//end wipeTargetRegister()

	/**
	 * Copy every row from source register into target register (used by REQ-OBVP-002).
	 *
	 * Rows are written via `ObjectService::saveObject` against the target
	 * register's slug; OR assigns fresh UUIDs (we explicitly strip any
	 * source-side identifiers before save).
	 *
	 * @param array{source: array<string,mixed>, target: array<string,mixed>} $pair Source and target ApplicationVersion
	 * @param array<string,string> $schemaIds Source schema id to target schema id
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-60
	 */
	private function copyRowsFromSource(array $pair, array $schemaIds = []): void {
		$sourceRegisterSlug = (string)($pair['source']['register'] ?? '');
		$targetRegisterSlug = (string)($pair['target']['register'] ?? '');

		if ($sourceRegisterSlug === '' || $targetRegisterSlug === '') {
			return;
		}

		$sourceRegister = $this->registerMapper->find($sourceRegisterSlug, _multitenancy: false);

		// Per schema, not per register: see wipeTargetRegister(). This read
		// answered [] for every source, so start-with-source-data copied
		// nothing into a target it had also failed to wipe.
		$rows = $this->rowReader->rowsInRegister(
			register: $sourceRegister,
			_rbac: false,
			_multitenancy: false
		);

		if ($rows === []) {
			return;
		}

		foreach ($rows as $row) {
			$payload = $this->normaliseObjectArray(object: $row);
			$schemaIdHint = $this->extractSchemaSlug(row: $row, payload: $payload);
			// A copied row belongs to the target version's own schema.
			if ($schemaIdHint !== null && isset($schemaIds[$schemaIdHint]) === true) {
				$schemaIdHint = $schemaIds[$schemaIdHint];
			}

			unset($payload['id'], $payload['uuid'], $payload['@self']);

			$this->objectService->saveObject(
				object: $payload,
				options: new ObjectSaveOptions(target: new ObjectFindTarget(register: $targetRegisterSlug, schema: $schemaIdHint)),
				_rbac: false,
				_multitenancy: false
			);
		}
	}//end copyRowsFromSource()

	/**
	 * Write the source's manifest + semver onto the target row, then save (spec REQ-OBVP-008).
	 *
	 * Marks the target's `status` as `published` so a previously-archived
	 * target recovers (idempotent re-promotion, REQ-OBVP-009 scenario 2).
	 *
	 * The manifest is rewired to the target's own register and schemas on the
	 * way over, see {@see VersionSchemaCarrier::rewriteManifestWiring()}.
	 *
	 * @param array{source: array<string,mixed>, target: array<string,mixed>} $pair Source and target ApplicationVersion
	 * @param array{schemaSlugs: array<string,string>, schemaIds: array<string,string>} $maps Source to target schema maps
	 *
	 * @return array<string,mixed> The persisted target row
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-66
	 */
	private function applyManifestAndSemver(array $pair, array $maps): array {
		$targetUuid = (string)($pair['target']['id'] ?? ($pair['target']['uuid'] ?? ''));
		$manifest = $pair['source']['manifest'] ?? ($pair['target']['manifest'] ?? []);
		if (isset($pair['source']['manifest']) === true) {
			$manifest = $this->schemaCarrier->rewriteManifestWiring(
				node: $manifest,
				sourceRegister: (string)($pair['source']['register'] ?? ''),
				targetRegister: (string)($pair['target']['register'] ?? ''),
				maps: $maps
			);
		}

		$pair['target']['manifest'] = $manifest;
		$pair['target']['semver'] = (string)($pair['source']['semver'] ?? ($pair['target']['semver'] ?? '0.1.0'));
		$pair['target']['status'] = 'published';

		$saved = $this->objectService->saveObject(
			object: $pair['target'],
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::APPLICATION_VERSION_SCHEMA),
				uuid: $targetUuid
			),
			_rbac: false,
			_multitenancy: false
		);

		return $this->normaliseObjectArray(object: $saved);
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
			$current = $this->loadVersion(uuid: $targetUuid);
			$current['status'] = self::STATUS_ARCHIVED;

			$self = ($current['_self'] ?? []);
			if (is_array($self) === false) {
				$self = [];
			}

			$self['promotionFailedAt'] = gmdate(format: 'Y-m-d\TH:i:s\Z');
			$current['_self'] = $self;

			$this->objectService->saveObject(
				object: $current,
				options: new ObjectSaveOptions(
					target: new ObjectFindTarget(
							register: self::REGISTER_SLUG,
							schema: self::APPLICATION_VERSION_SCHEMA
						),
					uuid: $targetUuid
				),
				_rbac: false,
				_multitenancy: false
			);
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
	private function acquireLock(string $targetUuid): void {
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
			$lockedBy = $this->stringOrNull(value: ($lock['user'] ?? null));
			$expiresAt = $this->stringOrNull(value: ($lock['expiration'] ?? null));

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
	private function releaseLock(string $targetUuid): void {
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
	 * Load an ApplicationVersion row by UUID via OR's object service.
	 *
	 * @param string $uuid UUID to fetch
	 *
	 * @return array<string,mixed>
	 */
	private function loadVersion(string $uuid): array {
		$entity = $this->objectService->find(
			id: $uuid,
			options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::APPLICATION_VERSION_SCHEMA)
		);

		if ($entity === null) {
			return [];
		}

		return $this->normaliseObjectArray(object: $entity);
	}//end loadVersion()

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
			$entity = $this->objectService->find(
				id: $applicationUuid,
				options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::APPLICATION_SCHEMA)
			);
			if ($entity !== null) {
				$application = $this->normaliseObjectArray(object: $entity);
			}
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

	/**
	 * Pull the UUID off an OR row entry (entity or array shape).
	 *
	 * @param mixed $row OR row entry
	 *
	 * @return string UUID, or empty string when unavailable
	 */
	private function extractUuid(mixed $row): string {
		if (is_array($row) === true) {
			$value = ($row['id'] ?? ($row['uuid'] ?? ''));
			return (string)$value;
		}

		if (is_object($row) === true && method_exists($row, 'getUuid') === true) {
			$uuid = $row->getUuid();
			if (is_string($uuid) === true) {
				return $uuid;
			}
		}

		if (is_object($row) === true && method_exists($row, 'jsonSerialize') === true) {
			$payload = $row->jsonSerialize();
			if (is_array($payload) === true) {
				return (string)($payload['id'] ?? ($payload['uuid'] ?? ''));
			}
		}

		return '';
	}//end extractUuid()

	/**
	 * Read a schema-slug hint off an OR row (for copyRowsFromSource's save call).
	 *
	 * @param mixed $row The OR row entry
	 * @param array<string,mixed> $payload Pre-normalised payload of the row
	 *
	 * @return string|null Schema slug if available, else null
	 */
	private function extractSchemaSlug(mixed $row, array $payload): ?string {
		return ($this->schemaSlugOfPayload(payload: $payload) ?? $this->schemaSlugOfEntity(row: $row));
	}//end extractSchemaSlug()

	/**
	 * The schema slug the row's `@self` block names.
	 *
	 * @param array<string,mixed> $payload Pre-normalised payload of the row
	 *
	 * @return string|null The slug, or null when `@self.schema` is not a non-empty string
	 */
	private function schemaSlugOfPayload(array $payload): ?string {
		$self = ($payload['@self'] ?? []);
		if (is_array($self) === false) {
			return null;
		}

		return self::nonEmptyString(value: ($self['schema'] ?? null));
	}//end schemaSlugOfPayload()

	/**
	 * The schema slug an OR entity reports through `getSchema()`.
	 *
	 * @param mixed $row The OR row entry
	 *
	 * @return string|null The slug, or null when the row has none or the getter throws
	 */
	private function schemaSlugOfEntity(mixed $row): ?string {
		if (is_object($row) === false || method_exists($row, 'getSchema') === false) {
			return null;
		}

		try {
			// @phpstan-ignore-next-line method.notFound
			return self::nonEmptyString(value: $row->getSchema());
		} catch (Throwable $e) {
			$this->logger->debug('Buildiq: extractSchemaSlug fallthrough: ' . $e->getMessage());
			return null;
		}
	}//end schemaSlugOfEntity()

	/**
	 * The value when it is a non-empty string, else null.
	 *
	 * @param mixed $value The value
	 *
	 * @return string|null
	 */
	private static function nonEmptyString(mixed $value): ?string {
		if (is_string($value) === true && $value !== '') {
			return $value;
		}

		return null;
	}//end nonEmptyString()

	/**
	 * Coerce an OR result entry to a plain associative array.
	 *
	 * @param mixed $object The OR object/result entry
	 *
	 * @return array<string,mixed>
	 */
	private function normaliseObjectArray(mixed $object): array {
		if (is_array($object) === true) {
			return $object;
		}

		if (is_object($object) === true && method_exists($object, 'jsonSerialize') === true) {
			$serialised = $object->jsonSerialize();
			if (is_array($serialised) === true) {
				return $serialised;
			}
		}

		if (is_object($object) === true && method_exists($object, 'getObject') === true) {
			$inner = $object->getObject();
			if (is_array($inner) === true) {
				return $inner;
			}
		}

		return [];
	}//end normaliseObjectArray()

	/**
	 * Reduce a mixed scalar/null to a non-empty string or null.
	 *
	 * @param mixed $value Arbitrary scalar
	 *
	 * @return string|null
	 */
	private function stringOrNull(mixed $value): ?string {
		if (is_string($value) === true && $value !== '') {
			return $value;
		}

		return null;
	}//end stringOrNull()
}//end class
