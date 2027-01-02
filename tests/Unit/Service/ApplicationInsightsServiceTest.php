<?php

/**
 * Unit tests for ApplicationInsightsService (spec buildiq-app-detail-overview /
 * capability application-insights, REQ-OBAI-001..006).
 *
 * Covers:
 *  - 404 mapping: unknown appUuid, unknown versionUuid, IDOR mismatch
 *  - RBAC gate: viewer reads production, viewer denied non-production, editor reads non-production, admin without listed role denied
 *  - Window-to-hours mapping: 7d → 168, 30d → 720, 90d → 2160
 *  - Schema-set walk: dedupes; ignores tuples on other registers; empty manifest → zeros + empty activity
 *  - Invalid window → null
 *  - Active-users degrade path when AuditTrailMapper::getDistinctActorCount unavailable
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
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

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\ApplicationInsightsService;
use OCA\Buildiq\Service\PermissionResolver;
use OCA\Buildiq\Service\RegisterStore;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\AuditTrailMapper;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use RuntimeException;

/**
 * Tests for ApplicationInsightsService.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class ApplicationInsightsServiceTest extends TestCase {
	/**
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface&MockObject $objectService;

	/**
	 * @var AuditTrailMapper&MockObject
	 */
	private AuditTrailMapper&MockObject $auditTrailMapper;

	/**
	 * @var SchemaMapper&MockObject
	 */
	private SchemaMapper&MockObject $schemaMapper;

	/**
	 * @var RegisterMapper&MockObject
	 */
	private RegisterMapper&MockObject $registerMapper;

	/**
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * Service under test.
	 */
	private ApplicationInsightsService $service;

	/**
	 * Set up shared mocks and the SUT.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->objectService = $this->createMock(ObjectServiceInterface::class);
		$this->auditTrailMapper = $this->createMock(AuditTrailMapper::class);
		$this->schemaMapper = $this->createMock(SchemaMapper::class);
		$this->registerMapper = $this->createMock(RegisterMapper::class);
		$this->logger = $this->createMock(LoggerInterface::class);

		// Cache that always misses (get → null), so every test exercises the
		// real computation path; set() is a no-op.
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturn(null);
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($cache);

		$this->service = new ApplicationInsightsService(
			store: new RegisterStore(
				objectService: $this->objectService,
				registerMapper: $this->registerMapper,
				schemaMapper: $this->schemaMapper
			),
			auditTrailMapper: $this->auditTrailMapper,
			cacheFactory: $cacheFactory,
			logger: $this->logger,
		);
	}//end setUp()

	/**
	 * Invalid window value returns null even before any OR call.
	 *
	 * @return void
	 */
	public function testInvalidWindowReturnsNull(): void {
		$result = $this->service->computeInsights('app-uuid', 'version-uuid', '24h', null);
		self::assertNull($result);
	}//end testInvalidWindowReturnsNull()

	/**
	 * Unknown appUuid returns null (controller maps to 404).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-insights/spec.md#scenario-unknown-appuuid-returns-404
	 */
	public function testUnknownAppReturnsNull(): void {
		$this->objectService->method('find')->willReturn(null);
		$result = $this->service->computeInsights('app-uuid', 'version-uuid', '7d', $this->mockUser('alice'));
		self::assertNull($result);
	}//end testUnknownAppReturnsNull()

	/**
	 * Unknown versionUuid returns null.
	 *
	 * @return void
	 */
	public function testUnknownVersionReturnsNull(): void {
		$app = $this->mockEntity(['uuid' => 'app-uuid']);
		$this->objectService->method('find')
			->willReturnOnConsecutiveCalls($app, null);

		$result = $this->service->computeInsights('app-uuid', 'missing-version', '7d', $this->mockUser('alice'));
		self::assertNull($result);
	}//end testUnknownVersionReturnsNull()

	/**
	 * Version whose `application` relation does not match `appUuid` returns null (IDOR guard).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-insights/spec.md#scenario-versionuuid-that-belongs-to-a-different-appuuid-returns-404
	 */
	public function testVersionFromDifferentAppReturnsNull(): void {
		$app = $this->mockEntity(['uuid' => 'app-uuid']);
		$version = $this->mockEntity(['uuid' => 'version-uuid', 'application' => 'OTHER-APP-UUID']);
		$this->objectService->method('find')
			->willReturnOnConsecutiveCalls($app, $version);

		$result = $this->service->computeInsights('app-uuid', 'version-uuid', '7d', $this->mockUser('alice'));
		self::assertNull($result);
	}//end testVersionFromDifferentAppReturnsNull()

	/**
	 * Viewer can read the production version (RBAC scenario).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-insights/spec.md#scenario-viewer-can-read-production-insights
	 */
	public function testViewerCanReadProductionVersion(): void {
		$app = $this->mockEntity([
			'uuid' => 'app-uuid',
			'slug' => 'hello-world',
			'productionVersion' => 'prod-uuid',
			'permissions' => ['viewers' => ['user:alice']],
		]);
		$version = $this->mockEntity([
			'uuid' => 'prod-uuid',
			'slug' => 'production',
			'application' => 'app-uuid',
			'manifest' => ['pages' => []],
		]);

		$this->objectService->method('find')
			->willReturnOnConsecutiveCalls($app, $version);

		$result = $this->service->computeInsights('app-uuid', 'prod-uuid', '7d', $this->mockUser('alice'));
		self::assertNotNull($result);
		self::assertArrayHasKey('kpis', $result);
		self::assertArrayHasKey('activity', $result);
	}//end testViewerCanReadProductionVersion()

	/**
	 * Viewer cannot read non-production version (returns null → 404).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-insights/spec.md#scenario-viewer-cannot-read-non-production-insights-404
	 */
	public function testViewerCannotReadNonProductionVersion(): void {
		$app = $this->mockEntity([
			'uuid' => 'app-uuid',
			'slug' => 'hello-world',
			'productionVersion' => 'prod-uuid',
			'permissions' => ['viewers' => ['user:alice']],
		]);
		$version = $this->mockEntity([
			'uuid' => 'staging-uuid',
			'slug' => 'staging',
			'application' => 'app-uuid',
			'manifest' => ['pages' => []],
		]);

		$this->objectService->method('find')
			->willReturnOnConsecutiveCalls($app, $version);

		$result = $this->service->computeInsights('app-uuid', 'staging-uuid', '7d', $this->mockUser('alice'));
		self::assertNull($result);
	}//end testViewerCannotReadNonProductionVersion()

	/**
	 * Editor can read non-production version.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-insights/spec.md#scenario-editor-can-read-non-production-insights
	 */
	public function testEditorCanReadNonProductionVersion(): void {
		$app = $this->mockEntity([
			'uuid' => 'app-uuid',
			'slug' => 'hello-world',
			'productionVersion' => 'prod-uuid',
			'permissions' => ['editors' => ['user:alice']],
		]);
		$version = $this->mockEntity([
			'uuid' => 'staging-uuid',
			'slug' => 'staging',
			'application' => 'app-uuid',
			'manifest' => ['pages' => []],
		]);

		$this->objectService->method('find')
			->willReturnOnConsecutiveCalls($app, $version);

		$result = $this->service->computeInsights('app-uuid', 'staging-uuid', '7d', $this->mockUser('alice'));
		self::assertNotNull($result);
	}//end testEditorCanReadNonProductionVersion()

	/**
	 * Admin without listed role cannot read non-production (NC admin is NOT auto-granted).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-insights/spec.md#scenario-nextcloud-admin-without-listed-permission-cannot-read-non-production-404
	 */
	public function testAdminWithoutRoleCannotReadNonProduction(): void {
		$app = $this->mockEntity([
			'uuid' => 'app-uuid',
			'productionVersion' => 'prod-uuid',
			'permissions' => ['owners' => ['user:bob']],
		]);
		$version = $this->mockEntity([
			'uuid' => 'staging-uuid',
			'application' => 'app-uuid',
			'manifest' => ['pages' => []],
		]);

		$this->objectService->method('find')
			->willReturnOnConsecutiveCalls($app, $version);

		$result = $this->service->computeInsights('app-uuid', 'staging-uuid', '7d', $this->mockUser('admin'));
		self::assertNull($result);
	}//end testAdminWithoutRoleCannotReadNonProduction()

	/**
	 * Unauthenticated caller cannot read anything (null caller).
	 *
	 * @return void
	 */
	public function testUnauthenticatedCallerReturnsNull(): void {
		$app = $this->mockEntity([
			'uuid' => 'app-uuid',
			'productionVersion' => 'prod-uuid',
			'permissions' => [],
		]);
		$version = $this->mockEntity([
			'uuid' => 'prod-uuid',
			'application' => 'app-uuid',
			'manifest' => ['pages' => []],
		]);

		$this->objectService->method('find')
			->willReturnOnConsecutiveCalls($app, $version);

		$result = $this->service->computeInsights('app-uuid', 'prod-uuid', '7d', null);
		self::assertNull($result);
	}//end testUnauthenticatedCallerReturnsNull()

	/**
	 * Empty manifest pages → four zero KPIs + empty activity.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-insights/spec.md#scenario-empty-manifest-pages-yields-zero-kpis-and-empty-activity
	 */
	public function testEmptyManifestPagesYieldsZeros(): void {
		$app = $this->mockEntity([
			'uuid' => 'app-uuid',
			'slug' => 'hello-world',
			'productionVersion' => 'prod-uuid',
			'permissions' => ['viewers' => ['user:alice']],
		]);
		$version = $this->mockEntity([
			'uuid' => 'prod-uuid',
			'slug' => 'production',
			'application' => 'app-uuid',
			'manifest' => ['pages' => []],
		]);

		$this->objectService->method('find')
			->willReturnOnConsecutiveCalls($app, $version);

		$result = $this->service->computeInsights('app-uuid', 'prod-uuid', '7d', $this->mockUser('alice'));
		self::assertNotNull($result);
		self::assertSame(0, $result['kpis']['activeUsers']);
		self::assertSame(0, $result['kpis']['objectCount']);
		self::assertSame(0, $result['kpis']['filesCount']);
		self::assertSame(0, $result['kpis']['auditEventCount']);
		self::assertSame([], $result['activity']);
	}//end testEmptyManifestPagesYieldsZeros()

	/**
	 * Hybrid app: insights come from the installed-app registers (resolved via
	 * RegisterMapper by `register.application`), NOT the empty override version
	 * manifest — and the missing per-app permission buckets do not 404 it.
	 *
	 * @return void
	 */
	public function testHybridAppComputesFromInstalledAppRegisters(): void {
		// Hybrid app, NO permissions block (proves the RBAC bypass for hybrid).
		$app = $this->mockEntity([
			'uuid' => 'app-uuid',
			'slug' => 'pipelinq',
			'appType' => 'hybrid',
			'productionVersion' => 'prod-uuid',
		]);
		$version = $this->mockEntity([
			'uuid' => 'prod-uuid',
			'slug' => 'production',
			'application' => 'app-uuid',
			'manifest' => [],
		]);

		$this->objectService->method('find')
			->willReturnOnConsecutiveCalls($app, $version);

		// Two registers belong to the installed app; one belongs to another app.
		$reg = $this->getMockBuilder(Register::class)->disableOriginalConstructor()->onlyMethods(['getSchemas', 'getId', 'getApplication'])->getMock();
		$reg->method('getApplication')->willReturn('pipelinq');
		$reg->method('getId')->willReturn(16);
		$reg->method('getSchemas')->willReturn([16, 17]);

		$other = $this->getMockBuilder(Register::class)->disableOriginalConstructor()->onlyMethods(['getSchemas', 'getId', 'getApplication'])->getMock();
		$other->method('getApplication')->willReturn('decidesk');
		$other->method('getId')->willReturn(42);
		$other->method('getSchemas')->willReturn([99]);

		$this->registerMapper->method('findAll')->willReturn([$reg, $other]);

		// Each (register, schema) count returns 4 → 2 schemas → objectCount 8.
		$this->objectService->method('count')->willReturn(4);

		$result = $this->service->computeInsights('app-uuid', 'prod-uuid', '7d', $this->mockUser('admin'));

		self::assertNotNull($result, 'hybrid insights must not 404 despite absent permissions');
		self::assertSame(8, $result['kpis']['objectCount'], 'object count sums the installed app registers only');
		self::assertArrayHasKey('activeUsers', $result['kpis']);
		self::assertArrayHasKey('activity', $result);
	}//end testHybridAppComputesFromInstalledAppRegisters()

	/**
	 * Hello World keeps its messages in the `buildiq` register and has no
	 * register of its own. The object count read 0; it now counts where the
	 * pages point, and reports the count per schema for the Schemas widget.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-insights/spec.md#scenario-a-version-without-a-register-counts-where-its-pages-point
	 */
	public function testVersionWithoutOwnRegisterCountsWherePagesPoint(): void {
		$this->wireVersion(
			manifest: ['pages' => [
				['config' => ['register' => 'buildiq', 'schema' => 'hello-message']],
				['config' => ['register' => 'buildiq', 'schema' => 'hello-message']],
			]],
			register: 'openbuild-hello-world'
		);
		$this->registerMapper->method('find')->willThrowException(new \RuntimeException('no such register'));
		$this->schemaMapper->method('find')->willReturnCallback(
			static fn (string|int $ref): Schema => self::schema(id: 7, slug: 'hello-message')
		);
		$counted = &$this->countPerRegister(['buildiq#7' => 3]);

		$result = $this->service->computeInsights('app-uuid', 'prod-uuid', '7d', $this->mockUser('alice'));

		self::assertSame(3, $result['kpis']['objectCount']);
		self::assertSame(['buildiq#7'], $counted, 'counted once, in the register the pages name');
		self::assertSame(3, $result['schemaCounts']['hello-message']);
		self::assertSame(3, $result['schemaCounts']['7']);
	}//end testVersionWithoutOwnRegisterCountsWherePagesPoint()

	/**
	 * A schema in the version's register that no page names yet still counts.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-insights/spec.md#scenario-a-schema-without-a-page-still-counts
	 */
	public function testVersionRegisterSchemasCountEvenWithoutAPage(): void {
		$this->wireVersion(manifest: ['pages' => []], register: 'openbuild-shop-production');
		$register = new Register();
		$register->setSchemas([21]);
		$this->registerMapper->method('find')->willReturn($register);
		$this->schemaMapper->method('find')->willReturnCallback(
			static fn (string|int $ref): Schema => self::schema(id: (int)$ref, slug: 'shop-production-order')
		);
		$this->countPerRegister(['openbuild-shop-production#21' => 2]);

		$result = $this->service->computeInsights('app-uuid', 'prod-uuid', '7d', $this->mockUser('alice'));

		self::assertSame(2, $result['kpis']['objectCount']);
		self::assertSame(2, $result['schemaCounts']['shop-production-order']);
	}//end testVersionRegisterSchemasCountEvenWithoutAPage()

	/**
	 * The audit-event KPI sums the action chart of each schema in the set.
	 *
	 * @return void
	 */
	public function testAuditEventCountSumsActionChartPerSchema(): void {
		$this->wireVersion(manifest: ['pages' => []], register: 'openbuild-shop-production');
		$register = new Register();
		$register->setSchemas([21]);
		$this->registerMapper->method('find')->willReturn($register);
		$this->schemaMapper->method('find')->willReturnCallback(
			static fn (string|int $ref): Schema => self::schema(id: (int)$ref, slug: 'shop-production-order')
		);
		$this->countPerRegister(counts: ['openbuild-shop-production#21' => 2]);
		$this->auditTrailMapper->method('getActionChartData')->willReturn(
			['labels' => ['2026-11-09', '2026-11-10'], 'series' => [['name' => 'create', 'data' => [3, 4]]]]
		);

		$result = $this->service->computeInsights(appUuid: 'app-uuid', versionUuid: 'prod-uuid', window: '7d', caller: $this->mockUser(uid: 'alice'));

		self::assertSame(expected: 7, actual: $result['kpis']['auditEventCount']);
	}//end testAuditEventCountSumsActionChartPerSchema()

	/**
	 * Object count and Files count are current totals: no window shapes them.
	 *
	 * @param string $window The window the caller asks for.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-insights/spec.md#scenario-object-count-and-files-count-ignore-the-window
	 */
	#[DataProvider('windowProvider')]
	public function testObjectAndFilesCountIgnoreTheWindow(string $window): void {
		$this->wireVersion(manifest: ['pages' => []], register: 'openbuild-shop-production');
		$register = new Register();
		$register->setSchemas([21]);
		$this->registerMapper->method('find')->willReturn($register);
		$this->schemaMapper->method('find')->willReturnCallback(
			static fn (string|int $ref): Schema => self::schema(id: (int)$ref, slug: 'shop-production-order')
		);
		$this->countPerRegister(counts: ['openbuild-shop-production#21' => 2]);
		$this->auditTrailMapper->expects(self::once())->method('getStatisticsGroupedBySchema')
			->with([21])
			->willReturn([['size' => 5], ['size' => 6]]);

		$result = $this->service->computeInsights(appUuid: 'app-uuid', versionUuid: 'prod-uuid', window: $window, caller: $this->mockUser(uid: 'alice'));

		self::assertSame(expected: 2, actual: $result['kpis']['objectCount']);
		self::assertSame(expected: 11, actual: $result['kpis']['filesCount']);
	}//end testObjectAndFilesCountIgnoreTheWindow()

	/**
	 * The windows the insights endpoint accepts.
	 *
	 * @return array<string, array<int, string>>
	 */
	public static function windowProvider(): array {
		return ['7 days' => ['7d'], '30 days' => ['30d'], '90 days' => ['90d']];
	}//end windowProvider()

	/**
	 * A 7d window reads the audit trail over the last 168 hours.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-insights/spec.md#scenario-7d-window-translates-to-168-hours
	 */
	public function testSevenDayWindowReadsTheLast168Hours(): void {
		$this->wireVersion(manifest: ['pages' => []], register: 'openbuild-shop-production');
		$register = new Register();
		$register->setSchemas([21]);
		$this->registerMapper->method('find')->willReturn($register);
		$this->schemaMapper->method('find')->willReturnCallback(
			static fn (string|int $ref): Schema => self::schema(id: (int)$ref, slug: 'shop-production-order')
		);
		$this->countPerRegister(counts: ['openbuild-shop-production#21' => 2]);

		$spans = [];
		$this->auditTrailMapper->method('getActionChartData')->willReturnCallback(
			static function (\DateTime $from, \DateTime $till) use (&$spans): array {
				$spans[] = (($till->getTimestamp() - $from->getTimestamp()) / 3600);
				return ['labels' => [], 'series' => []];
			}
		);

		$this->service->computeInsights(appUuid: 'app-uuid', versionUuid: 'prod-uuid', window: '7d', caller: $this->mockUser(uid: 'alice'));

		self::assertNotEmpty(actual: $spans, message: 'the audit trail is read');
		foreach ($spans as $span) {
			self::assertEqualsWithDelta(expected: 168.0, actual: $span, delta: 0.01, message: 'the 7d window spans 168 hours');
		}
	}//end testSevenDayWindowReadsTheLast168Hours()

	/**
	 * The activity array lists the chart buckets as ISO 8601 timestamps with their event counts.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-insights/spec.md#scenario-activity-payload-reflects-getactionchartdata-buckets
	 */
	public function testActivityListsTheChartBucketsAsTimestampsAndCounts(): void {
		$this->wireVersion(manifest: ['pages' => []], register: 'openbuild-shop-production');
		$register = new Register();
		$register->setSchemas([21]);
		$this->registerMapper->method('find')->willReturn($register);
		$this->schemaMapper->method('find')->willReturnCallback(
			static fn (string|int $ref): Schema => self::schema(id: (int)$ref, slug: 'shop-production-order')
		);
		$this->countPerRegister(counts: ['openbuild-shop-production#21' => 2]);
		$this->auditTrailMapper->method('getActionChartData')->willReturn(
			['labels' => ['2026-11-09', '2026-11-10', '2026-11-11'], 'series' => [['name' => 'create', 'data' => [3, 0, 5]]]]
		);

		$result = $this->service->computeInsights(appUuid: 'app-uuid', versionUuid: 'prod-uuid', window: '7d', caller: $this->mockUser(uid: 'alice'));

		self::assertSame(
			expected: [
				['timestamp' => '2026-11-09T00:00:00Z', 'eventCount' => 3],
				['timestamp' => '2026-11-10T00:00:00Z', 'eventCount' => 0],
				['timestamp' => '2026-11-11T00:00:00Z', 'eventCount' => 5],
			],
			actual: $result['activity']
		);
	}//end testActivityListsTheChartBucketsAsTimestampsAndCounts()

	/**
	 * Wire an app (alice is a viewer) and its production version.
	 *
	 * @param array<string, mixed> $manifest The version manifest.
	 * @param string $register The version's register slug.
	 *
	 * @return void
	 */
	private function wireVersion(array $manifest, string $register): void {
		$app = $this->mockEntity([
			'uuid' => 'app-uuid',
			'slug' => 'hello-world',
			'productionVersion' => 'prod-uuid',
			'permissions' => ['viewers' => ['user:alice']],
		]);
		$version = $this->mockEntity([
			'uuid' => 'prod-uuid',
			'slug' => 'production',
			'application' => 'app-uuid',
			'register' => $register,
			'manifest' => $manifest,
		]);
		$this->objectService->method('find')->willReturnOnConsecutiveCalls($app, $version);
	}//end wireVersion()

	/**
	 * Answer count() per `register#schema` and record what was counted.
	 *
	 * @param array<string, int> $counts Count per `register#schema`.
	 *
	 * @return array<int, string> Reference to the list of counted pairs.
	 */
	private function &countPerRegister(array $counts): array {
		$state = ['register' => '', 'schema' => ''];
		$counted = [];
		$this->objectService->method('setRegister')->willReturnCallback(
			function ($register) use (&$state) {
				$state['register'] = (string)$register;
				return $this->objectService;
			}
		);
		$this->objectService->method('setSchema')->willReturnCallback(
			function ($schema) use (&$state) {
				$state['schema'] = (string)$schema;
				return $this->objectService;
			}
		);
		$this->objectService->method('count')->willReturnCallback(
			static function () use (&$state, &$counted, $counts): int {
				$key = $state['register'] . '#' . $state['schema'];
				$counted[] = $key;
				return ($counts[$key] ?? 0);
			}
		);
		return $counted;
	}//end countPerRegister()

	/**
	 * A Schema entity with an id and a slug.
	 *
	 * @param int $id Schema id.
	 * @param string $slug Schema slug.
	 *
	 * @return Schema
	 */
	private static function schema(int $id, string $slug): Schema {
		$schema = new Schema();
		$schema->setId($id);
		$schema->setSlug($slug);
		return $schema;
	}//end schema()

	/**
	 * Schema-set walk dedupes schema IDs and ignores tuples referencing other registers.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-insights/spec.md#scenario-walk-derives-unique-schema-ids-from-manifestpages
	 *
	 * @spec openspec/specs/application-insights/spec.md#scenario-tuples-referencing-other-registers-are-ignored
	 */
	public function testSchemaSetWalkDedupesAndFilters(): void {
		$manifest = [
			'pages' => [
				['config' => ['register' => 'openbuild-hello-world-production', 'schema' => '101']],
				['config' => ['register' => 'openbuild-hello-world-production', 'schema' => '101']], // dupe
				['config' => ['register' => 'openbuild-hello-world-production', 'schema' => '202']],
				['config' => ['register' => 'some-other-register', 'schema' => '303']], // ignored
				['config' => ['register' => 'openbuild-hello-world-production', 'schema' => '']], // skipped
				['unknown' => 'shape'],
			],
		];

		$ids = $this->service->deriveSchemaIds($manifest, 'openbuild-hello-world-production');
		// array_keys() upcasts numeric-string keys to int; cast back to compare.
		$stringIds = array_map(static fn (mixed $v) => (string)$v, $ids);
		sort($stringIds);
		self::assertSame(['101', '202'], $stringIds);
		self::assertCount(2, $ids);
	}//end testSchemaSetWalkDedupesAndFilters()

	/**
	 * Null manifest returns empty schema-id set.
	 *
	 * @return void
	 */
	public function testDeriveSchemaIdsHandlesNullManifest(): void {
		self::assertSame([], $this->service->deriveSchemaIds(null, 'openbuild-x-y'));
		self::assertSame([], $this->service->deriveSchemaIds([], 'openbuild-x-y'));
	}//end testDeriveSchemaIdsHandlesNullManifest()

	/**
	 * Build a stub OR ObjectEntity that round-trips the given payload via jsonSerialize().
	 *
	 * @param array<string, mixed> $payload The payload to return.
	 *
	 * @return ObjectEntity&MockObject
	 */
	private function mockEntity(array $payload): ObjectEntity&MockObject {
		$entity = $this->createMock(ObjectEntity::class);
		$entity->method('jsonSerialize')->willReturn($payload);
		return $entity;
	}//end mockEntity()

	/**
	 * Build a mock IUser with the given UID.
	 *
	 * @param string $uid User UID.
	 *
	 * @return IUser&MockObject
	 */
	private function mockUser(string $uid): IUser&MockObject {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		return $user;
	}//end mockUser()

	/**
	 * Build an insights service wired with a real PermissionResolver over the
	 * given group manager (for the L9 group-principal tests).
	 *
	 * @param IGroupManager $groupManager The group manager backing the resolver.
	 *
	 * @return ApplicationInsightsService
	 */
	private function serviceWithResolver(IGroupManager $groupManager): ApplicationInsightsService {
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturn(null);
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($cache);

		return new ApplicationInsightsService(
			store: new RegisterStore(
				objectService: $this->objectService,
				registerMapper: $this->registerMapper,
				schemaMapper: $this->schemaMapper
			),
			auditTrailMapper: $this->auditTrailMapper,
			cacheFactory: $cacheFactory,
			logger: $this->logger,
			permissionResolver: new PermissionResolver($groupManager, $this->logger)
		);
	}//end serviceWithResolver()

	/**
	 * L9: a caller authorized only via a `group:` principal is granted (the
	 * previous user-only matcher wrongly denied group-only members).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-insights/spec.md#scenario-a-group-only-authorized-caller-gets-insights
	 */
	public function testCallerInAnyRoleHonoursGroupPrincipal(): void {
		$groupManager = $this->createMock(IGroupManager::class);
		$group = $this->createMock(IGroup::class);
		$group->method('getGID')->willReturn('vets');
		$groupManager->method('getUserGroups')->willReturn([$group]);
		$groupManager->method('isAdmin')->willReturn(false);

		$service = $this->serviceWithResolver($groupManager);
		$method = new ReflectionMethod(ApplicationInsightsService::class, 'callerInAnyRole');
		$method->setAccessible(true);

		$permissions = ['owners' => ['group:vets'], 'editors' => [], 'viewers' => []];
		self::assertTrue(
			$method->invoke($service, $permissions, $this->mockUser('bob'), ['owners', 'editors'])
		);
	}//end testCallerInAnyRoleHonoursGroupPrincipal()

	/**
	 * L9: a caller matching neither a user nor a group principal (and not an
	 * admin) is denied (fail-closed).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-insights/spec.md#scenario-an-unauthorized-caller-is-still-denied
	 */
	public function testCallerInAnyRoleDeniesUnmatchedCaller(): void {
		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('getUserGroups')->willReturn([]);
		$groupManager->method('isAdmin')->willReturn(false);

		$service = $this->serviceWithResolver($groupManager);
		$method = new ReflectionMethod(ApplicationInsightsService::class, 'callerInAnyRole');
		$method->setAccessible(true);

		$permissions = ['owners' => ['group:vets', 'user:alice'], 'editors' => [], 'viewers' => []];
		self::assertFalse(
			$method->invoke($service, $permissions, $this->mockUser('mallory'), ['owners', 'editors'])
		);
	}//end testCallerInAnyRoleDeniesUnmatchedCaller()

	/**
	 * The whole payload and every cache call, for a computed version, a
	 * cached one, a refused caller while the cache is warm, a hybrid app, a
	 * failing read and a failing cache, compared with the recorded
	 * fixture. Set GOLDEN_RECORD=1 to write a missing fixture.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-insights/spec.md#valid-call-returns-kpis-activity-payload
	 */
	public function testInsightsPayloadGolden(): void {
		$fixture = __DIR__ . '/fixtures/application-insights-payload.golden.json';
		$cases = [];
		foreach (['computed', 'cached', 'refused-with-cache', 'hybrid', 'failing', 'cache-down'] as $shape) {
			$cases[] = $this->insightsCase(shape: $shape);
		}

		$actual = json_encode($cases, (JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) . "\n";
		if (file_exists($fixture) === false && getenv('GOLDEN_RECORD') === '1') {
			file_put_contents($fixture, $actual);
		}

		self::assertFileExists($fixture);
		self::assertSame(file_get_contents($fixture), $actual);
	}//end testInsightsPayloadGolden()

	/**
	 * Compute one golden case and record the payload and the cache traffic.
	 *
	 * @param string $shape Which case: computed, cached, refused-with-cache, hybrid, failing or cache-down.
	 *
	 * @return array<string,mixed>
	 */
	private function insightsCase(string $shape): array {
		$this->setUp();
		$trace = [];
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturnCallback(
			static function (string $key) use (&$trace, $shape) {
				$trace[] = 'get ' . $key;
				if ($shape === 'cached' || $shape === 'refused-with-cache') {
					return ['kpis' => ['from' => 'cache']];
				}

				if ($shape === 'cache-down') {
					throw new RuntimeException('cache down');
				}

				return null;
			}
		);
		$cache->method('set')->willReturnCallback(
			static function (string $key, $value, int $ttl = 0) use (&$trace): bool {
				$trace[] = 'set ' . $key . ' ' . $ttl;
				return true;
			}
		);
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($cache);
		$this->logger->method('error')->willReturnCallback(
			static function (string $message, array $context = []) use (&$trace): void {
				$trace[] = 'error ' . $message . ' ' . ($context['message'] ?? '');
			}
		);
		$service = new ApplicationInsightsService(
			store: new RegisterStore(objectService: $this->objectService, registerMapper: $this->registerMapper, schemaMapper: $this->schemaMapper),
			auditTrailMapper: $this->auditTrailMapper,
			cacheFactory: $cacheFactory,
			logger: $this->logger,
		);

		if ($shape === 'failing') {
			$this->objectService->method('find')->willThrowException(new RuntimeException('register offline'));
		} else if ($shape === 'hybrid') {
			$this->objectService->method('find')->willReturnOnConsecutiveCalls(
				$this->mockEntity(['uuid' => 'app-uuid', 'slug' => 'pipelinq', 'appType' => 'hybrid', 'productionVersion' => 'prod-uuid']),
				$this->mockEntity(['uuid' => 'prod-uuid', 'slug' => 'production', 'application' => 'app-uuid', 'manifest' => []])
			);
			$this->registerMapper->method('findAll')->willReturn([]);
		} else {
			$this->wireVersion(manifest: ['pages' => []], register: '');
			$register = new Register();
			$register->setSchemas([21, 22]);
			$this->registerMapper->method('find')->willReturn($register);
			$this->schemaMapper->method('find')->willReturnCallback(
				static fn (string|int $ref): Schema => self::schema(id: (int)$ref, slug: 'hello-world-production-s' . $ref)
			);
			$this->countPerRegister(counts: ['openbuild-hello-world-production#21' => 2, 'openbuild-hello-world-production#22' => 5]);
		}

		$this->auditTrailMapper->method('getActionChartData')->willReturn(
			['labels' => ['2026-11-10', '2026-11-09', ''], 'series' => [['name' => 'create', 'data' => [3, 4, 9]], 'junk', ['data' => [1]]]]
		);

		$uid = 'alice';
		if ($shape === 'refused-with-cache') {
			$uid = 'mallory';
		}

		$payload = $service->computeInsights(appUuid: 'app-uuid', versionUuid: 'prod-uuid', window: '30d', caller: $this->mockUser(uid: $uid));

		return ['shape' => $shape, 'payload' => $payload, 'trace' => $trace];
	}//end insightsCase()

	/**
	 * The private aggregation helpers degrade to zero (or leave the buckets
	 * alone) on an empty schema set or a chart that is not an array.
	 *
	 * @return void
	 */
	public function testAggregationHelpersDegradeOnEmptyOrMalformedInput(): void {
		$count = new ReflectionMethod(ApplicationInsightsService::class, 'countObjects');
		self::assertSame(0, $count->invoke($this->service, [], 'reg'));

		$sum = new ReflectionMethod(ApplicationInsightsService::class, 'sumChartSeries');
		self::assertSame(0, $sum->invoke($this->service, 'not-a-chart'));

		$merge   = new ReflectionMethod(ApplicationInsightsService::class, 'mergeChartIntoBuckets');
		$buckets = ['2026-12-01' => 3];
		$merge->invokeArgs($this->service, ['not-a-chart', &$buckets]);
		self::assertSame(['2026-12-01' => 3], $buckets);
	}//end testAggregationHelpersDegradeOnEmptyOrMalformedInput()
}//end class
