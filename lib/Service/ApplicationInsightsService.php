<?php

/**
 * Buildiq ApplicationInsightsService
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Computes the four KPI scalars + activity timeline rendered by the
 * Application detail-page maintainer dashboard (spec
 * `buildiq-app-detail-overview`, capability `application-insights`).
 *
 * Responsibilities:
 *   - Resolve the Application + ApplicationVersion records (IDOR-safe).
 *   - Enforce the RBAC gate (REQ-OBAI-002 — same shape as
 *     ManifestResolverService): viewer-or-better for production,
 *     editor-or-better for non-production. Nextcloud admins are NOT
 *     auto-granted.
 *   - Walk `manifest.pages[].config.{register,schema}` to derive the
 *     schema-set scoped to the version's per-version register
 *     (`openbuild-{appSlug}-{versionSlug}`, from
 *     ApplicationVersionService::VERSION_REGISTER_PREFIX, which is frozen at
 *     the old prefix on purpose and is what the applicationVersion schema
 *     pattern accepts).
 *   - Fan out four KPI calls + one chart call to OpenRegister mappers /
 *     services and assemble the response payload.
 *
 * Per ADR-031 §Exceptions: cross-table aggregations that fan across
 * schemas are imperative work, not schema-declarative. The RBAC gate is
 * a cross-cutting service concern (mirrors ManifestResolverService).
 *
 * Defensive `method_exists` guards on the OR `AuditTrailMapper` are used
 * for `getDistinctActorCount` (delivered by
 * `openregister-distinct-actor-aggregation`). When that floor change has
 * not yet landed, the Active-users KPI degrades to `0` rather than
 * 500-ing the whole endpoint.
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
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-16
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-17
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-18
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-19
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-20
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use DateTime;
use OCA\Buildiq\Kernel\Contracts\ApplicationInsightsServiceInterface;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\AuditTrailMapper;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IUser;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Insights aggregation for an ApplicationVersion's per-version register.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class ApplicationInsightsService implements ApplicationInsightsServiceInterface {

	/**
	 * How long a computed insights payload is memoised (seconds). The
	 * aggregation is expensive for large apps; 10 minutes balances freshness
	 * against recompute cost.
	 *
	 * @var int
	 */
	private const CACHE_TTL_SECONDS = 600;

	/**
	 * Window-to-hours mapping (REQ-OBAI-004).
	 *
	 * @var array<string, int>
	 */
	private const WINDOW_HOURS = [
		'7d' => 168,
		'30d' => 720,
		'90d' => 2160,
	];

	/**
	 * Schema slug for Application records.
	 *
	 * @var string
	 */
	private const APPLICATION_SCHEMA = 'built-app';

	/**
	 * Schema slug for ApplicationVersion records.
	 *
	 * @var string
	 */
	private const APPLICATION_VERSION_SCHEMA = 'applicationVersion';

	/**
	 * Shared register slug carrying Application + ApplicationVersion rows.
	 *
	 * @var string
	 */
	private const REGISTER_SLUG = 'buildiq';

	/**
	 * OR object surface
	 *
	 * @var ObjectServiceInterface
	 */
	private readonly ObjectServiceInterface $objectService;

	/**
	 * Register lookup (installed-app footprint for hybrid apps)
	 *
	 * @var RegisterMapper
	 */
	private readonly RegisterMapper $registerMapper;

	/**
	 * Constructor.
	 *
	 * Per ADR-022 — no app-local DB access; everything flows through
	 * OpenRegister abstractions.
	 *
	 * @param RegisterStore $store OpenRegister's object service, register and schema mappers and audit trail.
	 * @param AuditTrailMapper $auditTrailMapper Audit-trail aggregations (chart + actors + counts)
	 * @param ICacheFactory $cacheFactory Distributed-cache factory (memoises computed payloads)
	 * @param LoggerInterface $logger PSR logger
	 * @param PermissionResolver|null $permissionResolver Shared role/group matcher (group-aware insights authz, L9)
	 * @param VersionDataSourceResolver|null $dataSourceResolver Finds the (register, schema) pairs holding a version's data
	 *
	 * @return void
	 */
	public function __construct(
		RegisterStore $store,
		private readonly AuditTrailMapper $auditTrailMapper,
		ICacheFactory $cacheFactory,
		private readonly LoggerInterface $logger,
		private readonly ?PermissionResolver $permissionResolver = null,
		?VersionDataSourceResolver $dataSourceResolver = null,
	) {
		$this->objectService = $store->objectService;
		$this->registerMapper = $store->registerMapper;
		$this->cache = $cacheFactory->createDistributed('buildiq_insights');
		$this->dataSources = ($dataSourceResolver ?? new VersionDataSourceResolver(
			registerMapper: $this->registerMapper,
			schemaMapper: $store->schemaMapper
		));
	}//end __construct()

	/**
	 * Finds the (register, schema) pairs holding a version's data.
	 *
	 * @var VersionDataSourceResolver
	 */
	private VersionDataSourceResolver $dataSources;

	/**
	 * Distributed cache for computed insights payloads.
	 *
	 * @var ICache
	 */
	private ICache $cache;

	/**
	 * Resolve + authorise the (Application, Version, caller) tuple.
	 *
	 * Returns `[$application, $version]` on success, or `null` on any 404
	 * mode (unknown app, unknown version, IDOR mismatch, RBAC denial).
	 *
	 * Public so the controller can call it explicitly as a guard step —
	 * hydra gate-7 (no-admin-idor) expects a `require*` / `authorize*` /
	 * `ensure*` / `check*` call in the controller method body alongside
	 * the `#[NoAdminRequired]` annotation, even when the same logic also
	 * lives inside the service layer.
	 *
	 * @param string $appUuid Application UUID.
	 * @param string $versionUuid ApplicationVersion UUID.
	 * @param IUser|null $caller The authenticated user, or null for unauthenticated.
	 *
	 * @return array{0: array<string, mixed>, 1: array<string, mixed>}|null
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-17
	 */
	#[\Override]
	public function requireAuthorisedCaller(
		string $appUuid,
		string $versionUuid,
		?IUser $caller,
	): ?array {
		$application = $this->loadApplication(uuid: $appUuid);
		if ($application === null) {
			return null;
		}

		$version = $this->loadVersion(uuid: $versionUuid);
		if ($version === null) {
			return null;
		}

		if ($this->versionBelongsToApplication(version: $version, applicationUuid: $appUuid) === false) {
			return null;
		}

		if ($this->isAuthorised(application: $application, version: $version, caller: $caller) === false) {
			return null;
		}

		return [$application, $version];
	}//end requireAuthorisedCaller()

	/**
	 * Compute the insights payload for a given Application + Version + window.
	 *
	 * Returns `null` for any failure mode the caller maps to 404 (IDOR-safe
	 * — no existence leak):
	 *   - Unknown `appUuid`
	 *   - Unknown `versionUuid`
	 *   - Version whose `application` relation does not point at `appUuid`
	 *   - RBAC failure (viewer-on-non-production, no role at all on production)
	 *
	 * Returns `null` for an invalid `window` value (caller is expected to
	 * pre-validate at the controller layer; the defensive check here keeps
	 * the service safe in isolation).
	 *
	 * The per-version register fallback takes its prefix from
	 * {@see ApplicationVersionService::VERSION_REGISTER_PREFIX}. This method
	 * used to type it as `sprintf('buildiq-%s-%s', ...)`, and that named a
	 * register no instance can hold: every writer of a per-version register
	 * uses the constant, which is `openbuild-` and is frozen there on purpose,
	 * and the applicationVersion schema pins `"pattern": "^openbuild-..."` so a
	 * `buildiq-` register is rejected at write time. The read then matched
	 * nothing and the panel showed zero objects, zero files and zero audit
	 * events, which is byte for byte what a real but empty version looks like.
	 * {@see \OCA\Buildiq\Tests\Unit\Support\RegisterSlugPinTest} guards it now.
	 *
	 * @param string $appUuid Application UUID (path parameter).
	 * @param string $versionUuid ApplicationVersion UUID (path parameter).
	 * @param string $window Window string — one of `7d`, `30d`, `90d`.
	 * @param IUser|null $caller The authenticated user, or null for unauthenticated.
	 *
	 * @return array<string, mixed>|null Insights payload `{kpis, activity}` or null on 404.
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-16
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-19
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-20
	 */
	#[\Override]
	public function computeInsights(
		string $appUuid,
		string $versionUuid,
		string $window,
		?IUser $caller,
	): ?array {
		if (in_array($window, self::ALLOWED_WINDOWS, true) === false) {
			return null;
		}

		// Null DENIES: the controller answers 404 and no payload leaves this service,
		// whether authorisation refused or computing the insights failed.
		$insights = $this->guardedInsights(request: new InsightsRequest(appUuid: $appUuid, versionUuid: $versionUuid, window: $window), caller: $caller);
		if ($insights === null) {
			return null;
		}

		return $insights;
	}//end computeInsights()

	/**
	 * The insights payload, null (after an error log) when computing it fails.
	 *
	 * @param InsightsRequest $request The Application, version and window.
	 * @param IUser|null      $caller  The authenticated user, or null for unauthenticated.
	 *
	 * @return array<string, mixed>|null
	 */
	private function guardedInsights(InsightsRequest $request, ?IUser $caller): ?array {
		try {
			return $this->authorisedInsights(request: $request, caller: $caller);
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: ApplicationInsightsService::computeInsights failed: {message}',
				['message' => $e->getMessage(), 'exception' => $e]
			);
			return null;
		}
	}//end guardedInsights()

	/**
	 * The insights payload once the caller is authorised, from the cache when present.
	 *
	 * These aggregations fan out across every schema/register of the
	 * (possibly very large) installed app — tens of seconds for a big hybrid
	 * app. The PAYLOAD is identical for all callers (RBAC is already enforced
	 * first), so it is memoised in the distributed cache keyed by (app,
	 * version, window). First viewer pays the cost (the dashboard shows a
	 * spinner); everyone else gets it instantly until the short TTL lapses.
	 *
	 * @param InsightsRequest $request The Application, version and window.
	 * @param IUser|null      $caller  The authenticated user, or null for unauthenticated.
	 *
	 * @return array<string, mixed>|null Insights payload, or null on 404.
	 */
	private function authorisedInsights(InsightsRequest $request, ?IUser $caller): ?array {
		$resolved = $this->requireAuthorisedCaller(appUuid: $request->appUuid, versionUuid: $request->versionUuid, caller: $caller);
		if ($resolved === null) {
			return null;
		}

		$cached = $this->cache->get($request->cacheKey());
		if (is_array($cached) === true) {
			return $cached;
		}

		$payload = $this->insightsPayload(resolved: $resolved, hours: self::WINDOW_HOURS[$request->window]);
		$this->cache->set($request->cacheKey(), $payload, self::CACHE_TTL_SECONDS);
		return $payload;
	}//end authorisedInsights()

	/**
	 * Compute the payload for an authorised Application and version.
	 *
	 * A hybrid app mirrors a live installed Nextcloud app — its KPIs should
	 * reflect that installed app's real footprint (objects / audit / files
	 * across the registers OpenRegister associates with the app via
	 * `register.application`), NOT the override version's per-version
	 * register (which is usually empty). See REQ unified-app.
	 *
	 * @param array{0: array<string, mixed>, 1: array<string, mixed>} $resolved The Application and version.
	 * @param int                                                     $hours    Window hours.
	 *
	 * @return array<string, mixed>
	 */
	private function insightsPayload(array $resolved, int $hours): array {
		$application = $resolved[0];
		if (($application['appType'] ?? 'virtual') === 'hybrid') {
			return $this->computeHybridInsights(appSlug: (string)($application['slug'] ?? ''), hours: $hours);
		}

		return $this->computeVersionInsights(resolved: $resolved, hours: $hours);
	}//end insightsPayload()

	/**
	 * Compute the payload of a virtual app's version from the data its pages read.
	 *
	 * @param array{0: array<string, mixed>, 1: array<string, mixed>} $resolved The Application and version.
	 * @param int                                                     $hours    Window hours.
	 *
	 * @return array<string, mixed> Payload `{kpis, activity, schemaCounts}`.
	 */
	private function computeVersionInsights(array $resolved, int $hours): array {
		$registerSlug = $this->versionRegisterSlug(application: $resolved[0], version: $resolved[1]);
		[$objectCount, $schemaCounts, $schemaIds] = $this->countVersionData(version: $resolved[1], registerSlug: $registerSlug);

		return [
			'kpis' => [
				'activeUsers' => $this->safeDistinctActorCount(schemaIds: $schemaIds, hours: $hours),
				'objectCount' => $objectCount,
				'filesCount' => $this->countAttachedFiles(registerSlug: $registerSlug, schemaIds: $schemaIds),
				'auditEventCount' => $this->countAuditEvents(schemaIds: $schemaIds, hours: $hours),
			],
			'activity' => $this->buildActivityTimeline(schemaIds: $schemaIds, hours: $hours),
			'schemaCounts' => $schemaCounts,
		];
	}//end computeVersionInsights()

	/**
	 * The register a version's data lives in.
	 *
	 * Prefer the version's REAL register; fall back to the per-version naming
	 * convention only when the version carries none. The prefix comes from
	 * ApplicationVersionService and is never typed here: see
	 * {@see computeInsights()}'s docblock.
	 *
	 * @param array<string, mixed> $application The Application.
	 * @param array<string, mixed> $version     The version.
	 *
	 * @return string
	 */
	private function versionRegisterSlug(array $application, array $version): string {
		$registerSlug = (string)($version['register'] ?? '');
		if ($registerSlug === '') {
			$registerSlug = ApplicationVersionService::VERSION_REGISTER_PREFIX . (string)($application['slug'] ?? '')
				. '-' . (string)($version['slug'] ?? '');
		}

		return $registerSlug;
	}//end versionRegisterSlug()

	/**
	 * Count the data a version's pages read, plus its register's own schemas.
	 *
	 * @param array<string, mixed> $version      The version.
	 * @param string               $registerSlug The version's register.
	 *
	 * @return array{0: int, 1: array<string, int>, 2: array<int, int>} Object count, count per schema, schema ids.
	 */
	private function countVersionData(array $version, string $registerSlug): array {
		$manifest = $this->extractManifest(version: $version);
		$sources = $this->dataSources->resolve(
			manifest: $manifest,
			registerSlug: $registerSlug,
			pageSchemaRefs: $this->deriveSchemaIds(manifest: $manifest, registerSlug: $registerSlug)
		);

		return $this->countDataSources(sources: $sources);
	}//end countVersionData()

	/**
	 * Compute insights for a hybrid app from its installed-app footprint.
	 *
	 * A hybrid app's slug equals the installed Nextcloud app id. OpenRegister
	 * associates registers with an app via `register.application`, so we gather
	 * every register where `application === appSlug`, union their schema-sets and
	 * run the same KPI aggregations the virtual path uses — but across the real,
	 * live registers instead of the (usually empty) per-version override register.
	 *
	 * @param string $appSlug The hybrid app slug (== installed app id).
	 * @param int $hours Window hours.
	 *
	 * @return array<string, mixed> Insights payload `{kpis, activity}`.
	 *
	 * @spec openspec/specs/unified-app-model/spec.md
	 */
	private function computeHybridInsights(string $appSlug, int $hours): array {
		$registers = $this->resolveInstalledAppRegisters(appSlug: $appSlug);
		$allSchemaIds = [];
		$registerIds = [];
		$objectCount = 0;

		foreach ($registers as $register) {
			$registerIds[] = $register['registerId'];
			$schemaIds = $register['schemaIds'];
			if (empty($schemaIds) === true) {
				continue;
			}

			// Count by register ID (string-numeric) — slugs are NOT unique
			// across registers (e.g. two "pipelinq" registers), so setRegister
			// by slug would resolve ambiguously; the ID is unambiguous.
			$objectCount += $this->countObjects(schemaIds: $schemaIds, registerSlug: (string)$register['registerId']);
			foreach ($schemaIds as $schemaId) {
				$allSchemaIds[$schemaId] = true;
			}
		}

		$schemaIds = array_keys($allSchemaIds);

		// Audit count + activity timeline are computed PER REGISTER (one
		// getActionChartData call per register, not per schema). An installed
		// app can span dozens of schemas (pipelinq ≈ 58), so the per-schema
		// fan-out the virtual path uses would be ~2 audit queries × 58 — the
		// dominant cost. Per-register collapses that to a handful of queries.
		[$auditCount, $activity] = $this->auditByRegisters(registerIds: $registerIds, hours: $hours);

		$kpis = [
			'activeUsers' => $this->safeDistinctActorCount(schemaIds: $schemaIds, hours: $hours),
			'objectCount' => $objectCount,
			'filesCount' => $this->countAttachedFiles(registerSlug: '', schemaIds: $schemaIds),
			'auditEventCount' => $auditCount,
		];

		return [
			'kpis' => $kpis,
			'activity' => $activity,
		];
	}//end computeHybridInsights()

	/**
	 * Audit-event count + activity timeline for a set of registers, computed
	 * with ONE `getActionChartData` call per register (registerId filter) rather
	 * than per schema. Returns `[auditCount, timeline]`.
	 *
	 * @param array<int, int> $registerIds Register IDs to aggregate over.
	 * @param int $hours Window hours.
	 *
	 * @return array{0: int, 1: array<int, array{timestamp: string, eventCount: int}>}
	 *
	 * @spec openspec/specs/unified-app-model/spec.md
	 */
	private function auditByRegisters(array $registerIds, int $hours): array {
		if (empty($registerIds) === true) {
			return [0, []];
		}

		try {
			[$count, $buckets] = $this->tallyRegisters(registerIds: $registerIds, hours: $hours);

			return [$count, $this->timelineOf(buckets: $buckets)];
		} catch (Throwable $e) {
			$this->logger->debug(
				'Buildiq: auditByRegisters failed: {message}',
				['message' => $e->getMessage()]
			);
			return [0, []];
		}//end try
	}//end auditByRegisters()

	/**
	 * The audit events of the registers over the window: the total and the per-date buckets.
	 *
	 * @param array<int, int> $registerIds Register IDs to aggregate over.
	 * @param int             $hours       Window hours.
	 *
	 * @return array{0: int, 1: array<string, int>}
	 */
	private function tallyRegisters(array $registerIds, int $hours): array {
		$from = new DateTime(sprintf('-%d hours', $hours));
		$till = new DateTime();
		$count = 0;
		$buckets = [];
		foreach ($registerIds as $registerId) {
			$chart = $this->auditTrailMapper->getActionChartData(from: $from, till: $till, registerId: (int)$registerId, schemaId: null);
			$count += $this->sumChartSeries(chart: $chart);
			$this->mergeChartIntoBuckets(chart: $chart, buckets: $buckets);
		}

		return [$count, $buckets];
	}//end tallyRegisters()

	/**
	 * Resolve the OpenRegister registers belonging to an installed app.
	 *
	 * Returns one entry per register where `register.application === $appSlug`,
	 * each `{registerId, schemaIds}` with integer schema IDs. Empty array on any
	 * failure (degrades the hybrid KPIs to 0 rather than 500-ing).
	 *
	 * @param string $appSlug The installed app id (hybrid app slug).
	 *
	 * @return array<int, array{registerId: int, schemaIds: array<int, int>}>
	 *
	 * @spec openspec/specs/unified-app-model/spec.md
	 */
	private function resolveInstalledAppRegisters(string $appSlug): array {
		if ($appSlug === '') {
			return [];
		}

		$out = [];
		foreach ($this->allRegisters() as $register) {
			$entry = $this->installedRegisterEntry(register: $register, appSlug: $appSlug);
			if ($entry !== null) {
				$out[] = $entry;
			}
		}

		return $out;
	}//end resolveInstalledAppRegisters()

	/**
	 * Every register the mapper knows, or none when the lookup fails.
	 *
	 * @return array<int|string, mixed>
	 */
	private function allRegisters(): array {
		try {
			return $this->registerMapper->findAll(filters: [], _multitenancy: false);
		} catch (Throwable $e) {
			$this->logger->debug(
				'Buildiq: resolveInstalledAppRegisters findAll failed: {message}',
				['message' => $e->getMessage()]
			);
			return [];
		}
	}//end allRegisters()

	/**
	 * The register id and schema ids of a register that belongs to the app, or null for any other.
	 *
	 * NB: getApplication() is a magic getter (Entity __call), so a method_exists()
	 * guard would skip every register: don't add one.
	 *
	 * @param mixed  $register The register entity.
	 * @param string $appSlug  The installed app id.
	 *
	 * @return array{registerId: int, schemaIds: array<int, int>}|null
	 */
	private function installedRegisterEntry(mixed $register, string $appSlug): ?array {
		if (is_object($register) === false || (string)$register->getApplication() !== $appSlug) {
			return null;
		}

		return [
			'registerId' => (int)$register->getId(),
			'schemaIds' => self::numericIds(values: (array)$register->getSchemas()),
		];
	}//end installedRegisterEntry()

	/**
	 * The distinct numeric values as ints, in first-seen order.
	 *
	 * @param array<int|string, mixed> $values The raw schema ids.
	 *
	 * @return array<int, int>
	 */
	private static function numericIds(array $values): array {
		$ids = [];
		foreach ($values as $value) {
			if (is_numeric($value) === true) {
				$ids[] = (int)$value;
			}
		}

		return array_values(array_unique($ids));
	}//end numericIds()

	/**
	 * Derive the schema-set for the version per REQ-OBAI-003.
	 *
	 * Walks `manifest.pages[].config.{register,schema}`, filters to the
	 * version's own per-version register, and uniques by schema id.
	 *
	 * Public so it can be unit-tested in isolation.
	 *
	 * @param array<string, mixed>|null $manifest The version's manifest payload (null tolerated).
	 * @param string $registerSlug The version's per-version register slug.
	 *
	 * @return array<int, string> Unique schema IDs (string form — OR stores audit schema column as VARCHAR).
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-18
	 */
	public function deriveSchemaIds(?array $manifest, string $registerSlug): array {
		if ($manifest === null) {
			return [];
		}

		$pages = ($manifest['pages'] ?? null);
		if (is_array($pages) === false) {
			return [];
		}

		$schemaIds = [];
		foreach ($pages as $page) {
			$schemaId = $this->extractSchemaIdForRegister(page: $page, registerSlug: $registerSlug);
			if ($schemaId === null) {
				continue;
			}

			$schemaIds[$schemaId] = true;
		}//end foreach

		return array_keys($schemaIds);
	}//end deriveSchemaIds()

	/**
	 * Count the objects in each data source.
	 *
	 * @param array<int, array{register: string, schemaId: int, schemaSlug: string}> $sources The data sources.
	 *
	 * @return array{0: int, 1: array<string, int>, 2: array<int, int>} Total, count per schema id and slug, schema ids.
	 *
	 * @spec openspec/specs/application-insights/spec.md
	 */
	private function countDataSources(array $sources): array {
		$total = 0;
		$perSchema = [];
		$schemaIds = [];
		foreach ($sources as $source) {
			$schemaIds[$source['schemaId']] = true;
			$count = $this->countObjects(schemaIds: [$source['schemaId']], registerSlug: $source['register']);
			$total += $count;
			foreach (array_filter([(string)$source['schemaId'], $source['schemaSlug']]) as $key) {
				$perSchema[$key] = (($perSchema[$key] ?? 0) + $count);
			}
		}

		return [$total, $perSchema, array_keys($schemaIds)];
	}//end countDataSources()

	/**
	 * Extract a schema ID from a manifest page entry IF the entry's
	 * `config.register` matches the supplied register slug AND
	 * `config.schema` is a non-empty string. Returns null otherwise.
	 *
	 * Split out from {@see deriveSchemaIds()} to keep that method below
	 * PHPMD's cyclomatic-complexity threshold.
	 *
	 * @param mixed $page The manifest page entry (or non-array junk).
	 * @param string $registerSlug The version's per-version register slug.
	 *
	 * @return string|null The schema ID, or null when the page does not match.
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-18
	 */
	private function extractSchemaIdForRegister(mixed $page, string $registerSlug): ?string {
		if (is_array($page) === false) {
			return null;
		}

		$config = ($page['config'] ?? null);
		if (is_array($config) === false) {
			return null;
		}

		$pageRegister = ($config['register'] ?? null);
		if (is_string($pageRegister) === false || $pageRegister !== $registerSlug) {
			return null;
		}

		$pageSchema = ($config['schema'] ?? null);
		if (is_string($pageSchema) === false || $pageSchema === '') {
			return null;
		}

		return $pageSchema;
	}//end extractSchemaIdForRegister()

	/**
	 * Apply the RBAC gate per REQ-OBAI-002.
	 *
	 * Production version: viewer-or-better required.
	 * Non-production: editor-or-better required.
	 * Nextcloud admins are NOT auto-granted.
	 *
	 * @param array<string, mixed> $application The Application record.
	 * @param array<string, mixed> $version The ApplicationVersion record.
	 * @param IUser|null $caller The authenticated user.
	 *
	 * @return bool True when authorised, false otherwise.
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-17
	 * @spec openspec/changes/archive/2026-12-05-operate-organisation-scoped-apps/specs/organisation-scoped-apps/spec.md#requirement-a-scoped-app-is-invisible-to-other-organisations-req-bqos-002
	 */
	private function isAuthorised(array $application, array $version, ?IUser $caller): bool {
		// No caller, or another organisation's scoped app: not found, before any role (REQ-BQOS-002).
		if ($caller === null || $this->seesApplication(application: $application, caller: $caller) === false) {
			return false;
		}

		// Hybrid apps mirror an installed Nextcloud app and are not created with
		// the per-app permission buckets virtual apps carry. Their insights are
		// aggregate counts of the installed app (which has its own RBAC on the
		// underlying data), surfaced on the Buildiq detail page that the caller
		// already reached — so gate on an authenticated caller rather than the
		// (absent) per-app role buckets.
		if ((($application['appType'] ?? 'virtual') === 'hybrid')) {
			return true;
		}

		$prodUuid = $this->extractProductionVersionUuid(application: $application);
		$resolvedUuid = (string)($version['uuid'] ?? $version['id'] ?? '');
		$isProduction = $prodUuid !== '' && $resolvedUuid === $prodUuid;

		$permissions = ($application['permissions'] ?? []);
		if (is_array($permissions) === false) {
			return false;
		}

		if ($isProduction === true) {
			return $this->callerInAnyRole(
				permissions: $permissions,
				caller: $caller,
				roles: ['owners', 'editors', 'viewers']
			);
		}

		return $this->callerInAnyRole(
			permissions: $permissions,
			caller: $caller,
			roles: ['owners', 'editors']
		);
	}//end isAuthorised()

	/**
	 * Whether the caller may see the app at all; without a resolver only a shared app.
	 *
	 * @param array<string, mixed> $application The Application.
	 * @param IUser                $caller      The caller.
	 *
	 * @return bool
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) AppOrganisationGuard::isShared() is a pure scope check with no collaborators.
	 *
	 * @spec openspec/changes/archive/2026-12-05-operate-organisation-scoped-apps/specs/organisation-scoped-apps/spec.md#requirement-a-scoped-app-is-invisible-to-other-organisations-req-bqos-002
	 */
	private function seesApplication(array $application, IUser $caller): bool {
		return $this->permissionResolver?->seesApplication(application: $application, caller: $caller)
			?? AppOrganisationGuard::isShared(application: $application);
	}//end seesApplication()

	/**
	 * Check whether the caller appears in any of the named permission roles.
	 *
	 * Matches both `user:<uid>` and bare `<uid>` entries for backwards-compat
	 * with pre-RBAC-canonicalisation manifests (mirrors VersionPromotionService).
	 *
	 * @param array<string, mixed> $permissions The Application's permissions block.
	 * @param IUser $caller The authenticated caller.
	 * @param array<int, string> $roles Roles to check (e.g. ['owners', 'editors']).
	 *
	 * @return bool True when the caller is found in any of the listed buckets.
	 */
	private function callerInAnyRole(array $permissions, IUser $caller, array $roles): bool {
		// Delegate to the shared PermissionResolver so insights authorization is
		// consistent with every other guard — including `group:` principals,
		// which the previous user-only matcher ignored (fail-closed) —
		// (harden-rules-authz-and-audit-parity, L9). No admin bypass: insights
		// access still requires an explicit role match.
		if ($this->permissionResolver !== null) {
			return $this->permissionResolver->matchesCaller(
				permissions: $permissions,
				caller: $caller,
				userGroups: $this->permissionResolver->resolveUserGroups($caller),
				allowAdminBypass: false,
				roles: $roles
			);
		}

		// Fallback (no resolver injected): user-principal match only.
		$callerUid = $caller->getUID();
		foreach ($roles as $role) {
			$bucket = ($permissions[$role] ?? []);
			if (is_array($bucket) === false) {
				continue;
			}

			foreach ($bucket as $principal) {
				if (is_string($principal) === false || $principal === '') {
					continue;
				}

				if ($principal === 'user:' . $callerUid || $principal === $callerUid) {
					return true;
				}
			}
		}

		return false;
	}//end callerInAnyRole()

	/**
	 * Load the Application record by UUID via OR's ObjectService.
	 *
	 * @param string $uuid Application UUID.
	 *
	 * @return array<string, mixed>|null
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function loadApplication(string $uuid): ?array {
		try {
			$entity = $this->objectService->find(
				id: $uuid,
				options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::APPLICATION_SCHEMA)
			);

			if ($entity === null) {
				return null;
			}

			return ObjectRecord::toArray(object: $entity);
		} catch (Throwable $e) {
			$this->logger->debug(
				'Buildiq: ApplicationInsightsService::loadApplication failed for uuid={uuid}: {message}',
				['uuid' => $uuid, 'message' => $e->getMessage()]
			);
			return null;
		}
	}//end loadApplication()

	/**
	 * Load the ApplicationVersion record by UUID via OR's ObjectService.
	 *
	 * @param string $uuid ApplicationVersion UUID.
	 *
	 * @return array<string, mixed>|null
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function loadVersion(string $uuid): ?array {
		try {
			$entity = $this->objectService->find(
				id: $uuid,
				options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::APPLICATION_VERSION_SCHEMA)
			);

			if ($entity === null) {
				return null;
			}

			return ObjectRecord::toArray(object: $entity);
		} catch (Throwable $e) {
			$this->logger->debug(
				'Buildiq: ApplicationInsightsService::loadVersion failed for uuid={uuid}: {message}',
				['uuid' => $uuid, 'message' => $e->getMessage()]
			);
			return null;
		}
	}//end loadVersion()

	/**
	 * Verify an ApplicationVersion's `application` relation points at the
	 * expected Application UUID (IDOR guard).
	 *
	 * @param array<string, mixed> $version The version record.
	 * @param string $applicationUuid The expected parent UUID.
	 *
	 * @return bool
	 */
	private function versionBelongsToApplication(array $version, string $applicationUuid): bool {
		$relation = ($version['application'] ?? null);

		if (is_string($relation) === true) {
			return $relation === $applicationUuid;
		}

		if (is_array($relation) === true) {
			$relUuid = (string)($relation['uuid'] ?? $relation['id'] ?? '');
			return $relUuid === $applicationUuid;
		}

		return false;
	}//end versionBelongsToApplication()

	/**
	 * Extract the productionVersion UUID from an Application record.
	 *
	 * @param array<string, mixed> $application Application data.
	 *
	 * @return string The UUID, empty string when not determinable.
	 */
	private function extractProductionVersionUuid(array $application): string {
		$productionVersion = ($application['productionVersion'] ?? null);

		if (is_string($productionVersion) === true) {
			return $productionVersion;
		}

		if (is_array($productionVersion) === true) {
			return (string)($productionVersion['uuid'] ?? $productionVersion['id'] ?? '');
		}

		return '';
	}//end extractProductionVersionUuid()

	/**
	 * Pull the manifest payload off an ApplicationVersion record.
	 *
	 * @param array<string, mixed> $version Version record.
	 *
	 * @return array<string, mixed>|null
	 */
	private function extractManifest(array $version): ?array {
		$manifest = ($version['manifest'] ?? null);
		if (is_array($manifest) === true) {
			return $manifest;
		}

		return null;
	}//end extractManifest()

	/**
	 * Active-users KPI: distinct actor UIDs in audit-trail rows scoped to
	 * the schema-set within the window (REQ-OBAI-004).
	 *
	 * Defensively `method_exists` guarded so the controller keeps a 200
	 * response (with `activeUsers: 0`) when running against an OR floor
	 * that has not yet landed the `openregister-distinct-actor-aggregation`
	 * change.
	 *
	 * @param array<int, int> $schemaIds Integer schema IDs.
	 * @param int $hours Window hours.
	 *
	 * @return int Distinct actor count, or 0 when the aggregation API is unavailable.
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-19
	 */
	private function safeDistinctActorCount(array $schemaIds, int $hours): int {
		if (empty($schemaIds) === true) {
			return 0;
		}

		if (method_exists($this->auditTrailMapper, 'getDistinctActorCount') === false) {
			$this->logger->debug(
				'Buildiq: getDistinctActorCount not available on AuditTrailMapper — '
				. 'degrade to 0 (depends on openregister-distinct-actor-aggregation)'
			);
			return 0;
		}

		try {
			return (int)$this->auditTrailMapper->getDistinctActorCount($schemaIds, $hours);
		} catch (Throwable $e) {
			$this->logger->warning(
				'Buildiq: getDistinctActorCount failed: {message}',
				['message' => $e->getMessage()]
			);
			return 0;
		}
	}//end safeDistinctActorCount()

	/**
	 * Object-count KPI: sum of `count()` across each schema in the
	 * schema-set (REQ-OBAI-004).
	 *
	 * Per OR's ObjectService::count() signature, we pass register +
	 * schema via the config array. Schema-set may be empty (returns 0).
	 *
	 * @param array<int, int> $schemaIds Integer schema IDs.
	 * @param string $registerSlug The version's register slug.
	 *
	 * @return int Total object count across the schema-set.
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-19
	 */
	private function countObjects(array $schemaIds, string $registerSlug): int {
		if (empty($schemaIds) === true) {
			return 0;
		}

		$total = 0;
		foreach ($schemaIds as $schemaId) {
			try {
				$this->objectService->setRegister($registerSlug);
				$this->objectService->setSchema($schemaId);

				$total += (int)$this->objectService->count();
			} catch (Throwable $e) {
				// Per-schema failure should not kill the aggregate — log and continue.
				$this->logger->debug(
					'Buildiq: count for schema={schemaId} on register={register} failed: {message}',
					['schemaId' => $schemaId, 'register' => $registerSlug, 'message' => $e->getMessage()]
				);
				continue;
			}
		}

		return $total;
	}//end countObjects()

	/**
	 * Files-count KPI: count of OR-attached files across all objects in
	 * the version's register (REQ-OBAI-004 v1 proxy for storage).
	 *
	 * No first-class OR aggregation exists today; we walk OR's audit
	 * trail for `file.attach` actions on the schema-set as a defensive
	 * fallback. The result is a v1 proxy — when the canonical
	 * `FileService::countAttachedFilesForRegister` lands we should swap
	 * the implementation in place without changing the spec contract.
	 *
	 * Returns 0 when the schema-set is empty.
	 *
	 * @param string $registerSlug The version's register slug (reserved for future use).
	 * @param array<int, int> $schemaIds Integer schema IDs.
	 *
	 * @return int File count.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-19
	 */
	private function countAttachedFiles(string $registerSlug, array $schemaIds): int {
		if (empty($schemaIds) === true || method_exists($this->auditTrailMapper, 'getStatisticsGroupedBySchema') === false) {
			return 0;
		}

		try {
			return self::sumSizes(stats: $this->auditTrailMapper->getStatisticsGroupedBySchema($schemaIds));
		} catch (Throwable $e) {
			$this->logger->debug('Buildiq: countAttachedFiles fallback failed: {message}', ['message' => $e->getMessage()]);
			return 0;
		}
	}//end countAttachedFiles()

	/**
	 * The summed `size` of the statistics rows; a row that is not an array counts for nothing.
	 *
	 * @param iterable<mixed> $stats The audit-trail statistics grouped by schema.
	 *
	 * @return int
	 */
	private static function sumSizes(iterable $stats): int {
		$total = 0;
		foreach ($stats as $row) {
			if (is_array($row) === true) {
				$total += (int)($row['size'] ?? 0);
			}
		}

		return $total;
	}//end sumSizes()

	/**
	 * Audit-events KPI: total audit-trail rows scoped to the schema-set
	 * within the window (REQ-OBAI-004).
	 *
	 * Sums `getActionChartData` across actions, per schema.
	 *
	 * @param array<int, int> $schemaIds Integer schema IDs.
	 * @param int $hours Window hours.
	 *
	 * @return int Audit-event count.
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-19
	 */
	private function countAuditEvents(array $schemaIds, int $hours): int {
		if (empty($schemaIds) === true) {
			return 0;
		}

		try {
			$from = new DateTime(sprintf('-%d hours', $hours));
			$till = new DateTime();

			$total = 0;
			foreach ($schemaIds as $schemaId) {
				$chart = $this->auditTrailMapper->getActionChartData(
					from: $from,
					till: $till,
					registerId: null,
					schemaId: $schemaId
				);
				$total += $this->sumChartSeries(chart: $chart);
			}

			return $total;
		} catch (Throwable $e) {
			$this->logger->debug(
				'Buildiq: audit-event count failed: {message}',
				['message' => $e->getMessage()]
			);
			return 0;
		}//end try
	}//end countAuditEvents()

	/**
	 * Sum every numeric data point in every series of a getActionChartData
	 * payload. Defensively typed — accepts arbitrary input and returns 0
	 * when any expected key is missing.
	 *
	 * Split out from {@see countAuditEvents()} to keep that method below
	 * PHPMD's cyclomatic-complexity threshold.
	 *
	 * @param mixed $chart The chart payload.
	 *
	 * @return int
	 */
	private function sumChartSeries(mixed $chart): int {
		if (is_array($chart) === false || is_array($chart['series'] ?? null) === false) {
			return 0;
		}

		$total = 0;
		foreach ($chart['series'] as $seriesEntry) {
			$total += self::sumSeriesData(seriesEntry: $seriesEntry);
		}

		return $total;
	}//end sumChartSeries()

	/**
	 * The sum of the counts in one chart series, 0 when it carries no data list.
	 *
	 * @param mixed $seriesEntry One entry of the chart's `series`.
	 *
	 * @return int
	 */
	private static function sumSeriesData(mixed $seriesEntry): int {
		if (is_array($seriesEntry) === false || is_array($seriesEntry['data'] ?? null) === false) {
			return 0;
		}

		return (int)array_sum(array_map('intval', $seriesEntry['data']));
	}//end sumSeriesData()

	/**
	 * Activity timeline (REQ-OBAI-005): one bucket per (date, total-events)
	 * pair sourced from `AuditTrailMapper::getActionChartData`.
	 *
	 * Returns an empty array when the schema-set is empty.
	 *
	 * @param array<int, int> $schemaIds Integer schema IDs.
	 * @param int $hours Window hours.
	 *
	 * @return array<int, array{timestamp: string, eventCount: int}>
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-20
	 */
	private function buildActivityTimeline(array $schemaIds, int $hours): array {
		if (empty($schemaIds) === true) {
			return [];
		}

		try {
			return $this->timelineOf(buckets: $this->auditBuckets(schemaIds: $schemaIds, hours: $hours));
		} catch (Throwable $e) {
			$this->logger->debug(
				'Buildiq: buildActivityTimeline failed: {message}',
				['message' => $e->getMessage()]
			);
			return [];
		}//end try
	}//end buildActivityTimeline()

	/**
	 * Total audit events per date across the schemas.
	 *
	 * @param array<int, int> $schemaIds Integer schema IDs.
	 * @param int $hours Window hours.
	 *
	 * @return array<string, int> Date string → total event count.
	 */
	private function auditBuckets(array $schemaIds, int $hours): array {
		$from = new DateTime(sprintf('-%d hours', $hours));
		$till = new DateTime();

		$merged = [];
		foreach ($schemaIds as $schemaId) {
			$chart = $this->auditTrailMapper->getActionChartData(
				$from,
				$till,
				null,
				$schemaId
			);

			$this->mergeChartIntoBuckets(chart: $chart, buckets: $merged);
		}

		return $merged;
	}//end auditBuckets()

	/**
	 * One timeline entry per date bucket, in date order.
	 *
	 * @param array<string, int> $buckets Date string → total event count.
	 *
	 * @return array<int, array{timestamp: string, eventCount: int}>
	 */
	private function timelineOf(array $buckets): array {
		ksort($buckets);

		$timeline = [];
		foreach ($buckets as $date => $count) {
			$timeline[] = [
				'timestamp' => sprintf('%sT00:00:00Z', $date),
				'eventCount' => (int)$count,
			];
		}

		return $timeline;
	}//end timelineOf()

	/**
	 * Merge one `getActionChartData` payload's series rows into the
	 * accumulating date-keyed bucket map.
	 *
	 * @param mixed $chart The chart payload (or anything else —
	 *                     defensively typed).
	 * @param array<string, int> $buckets Accumulator: date string → total event
	 *                                    count.
	 *
	 * @return void
	 */
	private function mergeChartIntoBuckets(mixed $chart, array &$buckets): void {
		if (is_array($chart) === false) {
			return;
		}

		$labels = ($chart['labels'] ?? []);
		$series = ($chart['series'] ?? []);
		if (is_array($labels) === false || is_array($series) === false) {
			return;
		}

		foreach ($series as $seriesEntry) {
			$this->mergeSeriesData(seriesEntry: $seriesEntry, labels: $labels, buckets: $buckets);
		}
	}//end mergeChartIntoBuckets()

	/**
	 * Add one chart-series' `data[]` rows into the accumulating bucket map.
	 *
	 * Split out from {@see mergeChartIntoBuckets()} to keep that method
	 * below PHPMD's cyclomatic-complexity threshold.
	 *
	 * @param mixed $seriesEntry The series entry (or non-array junk).
	 * @param array<int, mixed> $labels Label list parallel to series data.
	 * @param array<string, int> $buckets Accumulator (mutated by reference).
	 *
	 * @return void
	 */
	private function mergeSeriesData(mixed $seriesEntry, array $labels, array &$buckets): void {
		if (is_array($seriesEntry) === false) {
			return;
		}

		$data = ($seriesEntry['data'] ?? []);
		if (is_array($data) === false) {
			return;
		}

		foreach ($data as $idx => $count) {
			$label = ($labels[$idx] ?? null);
			if (is_string($label) === false || $label === '') {
				continue;
			}

			$buckets[$label] = ($buckets[$label] ?? 0) + (int)$count;
		}
	}//end mergeSeriesData()
}//end class
