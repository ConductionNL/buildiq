<?php

/**
 * Buildiq Published Application Provider
 *
 * Owns the single per-request read of every published Application from
 * OpenRegister. Both boot-time consumers, AppNavigationService (top-bar
 * entries) and DashboardWidgetRegistrar (Nextcloud dashboard widgets), read
 * from this one cache, so registering widgets adds no second query to a
 * request that already reads the same records for the app menu.
 *
 * Boot runs on every Nextcloud request, every XHR included, so the read is
 * also kept in the distributed cache for a short while. A write to an
 * Application drops it (PublishedApplicationCacheListener), so a publish or
 * an unpublish shows on the next request.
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
 * @spec openspec/changes/archive/2026-11-24-publish-widgets-to-nc-dashboard/specs/nc-dashboard-widgets/spec.md#requirement-published-applications-are-read-once-per-request
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Kernel\Contracts\PublishedApplicationProviderInterface;
use OCA\Buildiq\Support\ObjectRecord;
use Closure;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCP\ICache;
use OCP\ICacheFactory;

/**
 * Single per-request source of the published Applications.
 *
 * Registered as a SHARED container service (see Application::register), because
 * an autowired resolution builds a fresh instance per call site and two
 * instances mean two caches and two queries, which is the thing this class
 * exists to prevent.
 */
class PublishedApplicationProvider implements PublishedApplicationProviderInterface {
	/**
	 * Register slug that hosts Application objects.
	 */
	public const REGISTER_SLUG = 'buildiq';

	/**
	 * Schema slug for Application objects.
	 */
	public const APPLICATION_SCHEMA = 'built-app';

	/**
	 * Status value that indicates a published Application.
	 */
	public const STATUS_PUBLISHED = 'published';

	/**
	 * Distributed cache namespace and key of the published Applications.
	 */
	public const CACHE_NAMESPACE = 'buildiq_published_apps';
	public const CACHE_KEY = 'published';

	/**
	 * Seconds the read stays in the distributed cache. A write to an
	 * Application drops it earlier; the TTL bounds a write that bypasses the
	 * object events.
	 */
	public const CACHE_TTL = 300;

	/**
	 * The OpenRegister query for every published application, with the
	 * production version extended in the same read (see getPublishedApplications()).
	 */
	private const PUBLISHED_QUERY = [
		'filters' => [
			'register' => self::REGISTER_SLUG,
			'schema' => self::APPLICATION_SCHEMA,
			'status' => self::STATUS_PUBLISHED,
		],
		'limit' => 1000,
		'extend' => ['productionVersion'],
	];

	/**
	 * The distributed cache, or null when none is configured.
	 *
	 * @var ICache|null
	 */
	private ?ICache $cache = null;

	/**
	 * Cache of published applications fetched this request (per-request).
	 *
	 * @var array<array<string,mixed>>|null
	 */
	private ?array $cachedApplications = null;

	/**
	 * Constructor.
	 *
	 * @param ObjectServiceInterface|Closure $objectService OpenRegister object service, or a
	 *                                                     closure returning it, so a cache hit
	 *                                                     builds no OpenRegister service tree.
	 * @param ICacheFactory|null             $cacheFactory  Distributed cache across requests.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ObjectServiceInterface|Closure $objectService,
		?ICacheFactory $cacheFactory = null,
	) {
		if ($cacheFactory !== null && $cacheFactory->isAvailable() === true) {
			$this->cache = $cacheFactory->createDistributed(self::CACHE_NAMESPACE);
		}
	}//end __construct()

	/**
	 * Fetch (and cache per-request) all published Applications from OpenRegister.
	 *
	 * RBAC + multitenancy are disabled here on purpose: this runs during app
	 * boot, where the user session is often NOT yet resolved (OCS navigation
	 * requests, WebDAV, cron). With the default filters the query silently
	 * returned 0 rows on those requests and no nav entries were ever
	 * registered. Per-user visibility is enforced later, by the caller, when
	 * the user IS known (AppNavigationService's entry closure, and
	 * VirtualAppWidget::isEnabled()).
	 *
	 * `productionVersion` is extended in this same query rather than fetched
	 * per application afterwards. The dashboard registrar needs the production
	 * manifest, and a second read per application would be exactly the N+1
	 * this class exists to prevent.
	 *
	 * @return array<array<string,mixed>> List of normalised Application arrays.
	 *
	 * @throws \Throwable When the OpenRegister query fails.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publish-widgets-to-nc-dashboard/specs/nc-dashboard-widgets/spec.md#requirement-published-applications-are-read-once-per-request
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	#[\Override]
	public function getPublishedApplications(): array {
		if ($this->cachedApplications !== null) {
			return $this->cachedApplications;
		}

		$cached = $this->cache?->get(self::CACHE_KEY);
		if (is_array($cached) === true) {
			$this->cachedApplications = $cached;
			return $cached;
		}

		$applications = $this->readPublishedApplications();

		$this->cachedApplications = $applications;
		$this->cache?->set(self::CACHE_KEY, $applications, self::CACHE_TTL);
		return $applications;
	}//end getPublishedApplications()

	/**
	 * Read every published application from OpenRegister, as normalised arrays.
	 *
	 * @return array<array<string,mixed>> List of normalised Application arrays.
	 *
	 * @throws \Throwable When the OpenRegister query fails.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function readPublishedApplications(): array {
		$objectService = $this->objectService;
		if ($objectService instanceof Closure) {
			$objectService = $objectService();
		}

		$results = $objectService->findAll(
			config: self::PUBLISHED_QUERY,
			_rbac: false,
			_multitenancy: false
		);

		$applications = [];
		foreach ($results as $item) {
			$applications[] = ObjectRecord::toArray(object: $item);
		}

		return $applications;
	}//end readPublishedApplications()

	/**
	 * Drop the cached read, here and in the distributed cache.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-publish-widgets-to-nc-dashboard/specs/nc-dashboard-widgets/spec.md#requirement-published-applications-are-read-once-per-request
	 */
	#[\Override]
	public function invalidate(): void {
		$this->cachedApplications = null;
		$this->cache?->remove(self::CACHE_KEY);
	}//end invalidate()
}//end class
