<?php

/**
 * Coverage tests for ApplicationInsightsService's degrade paths and shape guards.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\AppOrganisationGuard;
use OCA\Buildiq\Service\ApplicationInsightsService;
use OCA\Buildiq\Service\InsightsRequest;
use OCA\Buildiq\Service\RegisterStore;
use OCA\Buildiq\Service\VersionDataSourceResolver;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\Buildiq\Tests\Support\FunctionShadow;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\AuditTrailMapper;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Edge and degrade paths of {@see ApplicationInsightsService}.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
#[CoversClass(ApplicationInsightsService::class)]
#[UsesClass(RegisterStore::class)]
#[UsesClass(InsightsRequest::class)]
#[UsesClass(ObjectRecord::class)]
#[UsesClass(AppOrganisationGuard::class)]
final class ApplicationInsightsServiceEdgesCoverageTest extends TestCase {

	/**
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface&MockObject $objectService;

	/**
	 * @var AuditTrailMapper&MockObject
	 */
	private AuditTrailMapper&MockObject $audit;

	/**
	 * @var RegisterMapper&MockObject
	 */
	private RegisterMapper&MockObject $registerMapper;

	/**
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * @var VersionDataSourceResolver&MockObject
	 */
	private VersionDataSourceResolver&MockObject $sources;

	/**
	 * @var ApplicationInsightsService
	 */
	private ApplicationInsightsService $service;

	/**
	 * Wire the service with a cache that always misses.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objectService  = $this->createMock(ObjectServiceInterface::class);
		$this->audit          = $this->createMock(AuditTrailMapper::class);
		$this->registerMapper = $this->createMock(RegisterMapper::class);
		$this->logger         = $this->createMock(LoggerInterface::class);
		$this->sources        = $this->createMock(VersionDataSourceResolver::class);

		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturn(null);
		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('createDistributed')->willReturn($cache);

		$this->service = new ApplicationInsightsService(
			store: new RegisterStore(
				objectService: $this->objectService,
				registerMapper: $this->registerMapper,
				schemaMapper: $this->createMock(SchemaMapper::class)
			),
			auditTrailMapper: $this->audit,
			cacheFactory: $factory,
			logger: $this->logger,
			dataSourceResolver: $this->sources
		);
	}//end setUp()

	/**
	 * A hybrid app sums only its own registers, skips non-objects and schema-less registers,
	 * and builds the timeline per register from the action chart.
	 *
	 * @return void
	 */
	public function testHybridTimelineFilesAndSkippedRegisters(): void {
		$this->wireHybrid(slug: 'pipelinq');
		$own   = $this->register(app: 'pipelinq', id: 5, schemas: [10, '11', 'x', 10]);
		$empty = $this->register(app: 'pipelinq', id: 6, schemas: []);
		$this->registerMapper->method('findAll')->with(false, false)->willReturn(['not-an-object', $own, $empty]);
		$this->objectService->method('count')->willReturn(2);

		$charts = [];
		$this->audit->method('getActionChartData')->willReturnCallback(
			function ($from, $till, $registerId, $schemaId) use (&$charts): array {
				$charts[] = [$registerId, $schemaId];
				return ['labels' => ['2026-12-02', '2026-12-01', ''], 'series' => [['data' => [1, 2, 9]], ['data' => [3, 0]]]];
			}
		);
		$this->audit->method('getStatisticsGroupedBySchema')->with([10, 11])->willReturn([['size' => 4], 'junk', ['other' => 1], ['size' => '3']]);
		$this->audit->method('getDistinctActorCount')->with([10, 11], 168)->willReturn(6);

		$result = $this->service->computeInsights('app', 'ver', '7d', $this->user('admin'));

		$this->assertSame(4, $result['kpis']['objectCount']);
		$this->assertSame(7, $result['kpis']['filesCount']);
		$this->assertSame(6, $result['kpis']['activeUsers']);
		$this->assertSame(30, $result['kpis']['auditEventCount'], 'every series value counts, labelled or not, once per register');
		$this->assertSame([[5, null], [6, null]], $charts);
		$this->assertSame(
			[
				['timestamp' => '2026-12-01T00:00:00Z', 'eventCount' => 4],
				['timestamp' => '2026-12-02T00:00:00Z', 'eventCount' => 8],
			],
			$result['activity']
		);
	}//end testHybridTimelineFilesAndSkippedRegisters()

	/**
	 * A hybrid app with no slug reads no registers and reports zeros.
	 *
	 * @return void
	 */
	public function testHybridWithoutSlugReportsZeros(): void {
		$this->wireHybrid(slug: '');
		$this->registerMapper->expects($this->never())->method('findAll');
		$this->audit->expects($this->never())->method('getActionChartData');

		$result = $this->service->computeInsights('app', 'ver', '30d', $this->user('admin'));

		$this->assertSame(['activeUsers' => 0, 'objectCount' => 0, 'filesCount' => 0, 'auditEventCount' => 0], $result['kpis']);
		$this->assertSame([], $result['activity']);
	}//end testHybridWithoutSlugReportsZeros()

	/**
	 * A failing register listing degrades the hybrid KPIs to zero and is logged.
	 *
	 * @return void
	 */
	public function testHybridRegisterListingFailureDegrades(): void {
		$this->wireHybrid(slug: 'pipelinq');
		$this->registerMapper->method('findAll')->willThrowException(new RuntimeException('db down'));
		$this->logger->expects($this->atLeastOnce())->method('debug')
			->with($this->stringContains('resolveInstalledAppRegisters findAll failed'), ['message' => 'db down']);

		$result = $this->service->computeInsights('app', 'ver', '90d', $this->user('admin'));

		$this->assertSame(0, $result['kpis']['objectCount']);
		$this->assertSame([], $result['activity']);
	}//end testHybridRegisterListingFailureDegrades()

	/**
	 * A failing audit chart on the hybrid path zeroes the audit KPI and the timeline, keeping the object count.
	 *
	 * @return void
	 */
	public function testHybridAuditFailureDegrades(): void {
		$this->wireHybrid(slug: 'pipelinq');
		$this->registerMapper->method('findAll')->willReturn([$this->register(app: 'pipelinq', id: 5, schemas: [10])]);
		$this->objectService->method('count')->willReturn(3);
		$this->audit->method('getActionChartData')->willThrowException(new RuntimeException('chart'));
		$this->audit->method('getDistinctActorCount')->willThrowException(new RuntimeException('actors'));
		$this->audit->method('getStatisticsGroupedBySchema')->willThrowException(new RuntimeException('stats'));
		$this->logger->expects($this->once())->method('warning')
			->with($this->stringContains('getDistinctActorCount failed'), ['message' => 'actors']);

		$result = $this->service->computeInsights('app', 'ver', '7d', $this->user('admin'));

		$this->assertSame(['activeUsers' => 0, 'objectCount' => 3, 'filesCount' => 0, 'auditEventCount' => 0], $result['kpis']);
		$this->assertSame([], $result['activity']);
	}//end testHybridAuditFailureDegrades()

	/**
	 * On the virtual path a failing per-schema count is skipped, and failing audit reads degrade to zero.
	 *
	 * @return void
	 */
	public function testVirtualPathDegradesPerSchema(): void {
		$this->wireVirtual(version: ['manifest' => 'not-an-array']);
		$this->sources->expects($this->once())->method('resolve')
			->with(null, 'reg', [])
			->willReturn(
				[
					['register' => 'reg', 'schemaId' => 1, 'schemaSlug' => 'a'],
					['register' => 'reg', 'schemaId' => 2, 'schemaSlug' => ''],
				]
			);
		$schema = '';
		$this->objectService->method('setSchema')->willReturnCallback(
			function ($s) use (&$schema) {
				$schema = (string)$s;
				return $this->objectService;
			}
		);
		$this->objectService->method('count')->willReturnCallback(
			static function () use (&$schema): int {
				if ($schema === '1') {
					throw new RuntimeException('count failed');
				}

				return 5;
			}
		);
		$this->audit->method('getActionChartData')->willThrowException(new RuntimeException('chart'));

		$result = $this->service->computeInsights('app', 'ver', '7d', $this->user('alice'));

		$this->assertSame(5, $result['kpis']['objectCount']);
		$this->assertSame(['1' => 0, 'a' => 0, '2' => 5], $result['schemaCounts']);
		$this->assertSame(0, $result['kpis']['auditEventCount']);
		$this->assertSame([], $result['activity']);
	}//end testVirtualPathDegradesPerSchema()

	/**
	 * Malformed chart series (not a list, or entries that are not arrays) count as zero.
	 *
	 * @return void
	 */
	public function testMalformedChartsCountZero(): void {
		$this->wireVirtual(version: ['manifest' => ['pages' => ['not-a-page', ['config' => 'x'], ['config' => ['register' => 'reg', 'schema' => 's']]]]]);
		$this->sources->expects($this->once())->method('resolve')
			->with($this->isType('array'), 'reg', ['s'])
			->willReturn([['register' => 'reg', 'schemaId' => 1, 'schemaSlug' => 'a'], ['register' => 'reg', 'schemaId' => 2, 'schemaSlug' => 'b']]);
		$this->objectService->method('count')->willReturn(1);
		$this->audit->method('getActionChartData')->willReturnCallback(
			static fn ($from, $till, $reg, $schemaId): array => match ($schemaId) {
				1 => ['labels' => ['2026-12-01'], 'series' => 'nope'],
				default => ['labels' => ['2026-12-01'], 'series' => ['entry', ['data' => 'x'], ['data' => [2]]]],
			}
		);

		$result = $this->service->computeInsights('app', 'ver', '7d', $this->user('alice'));

		$this->assertSame(2, $result['kpis']['auditEventCount']);
		$this->assertSame([['timestamp' => '2026-12-01T00:00:00Z', 'eventCount' => 2]], $result['activity']);
	}//end testMalformedChartsCountZero()

	/**
	 * Array-shaped relations and production versions are resolved by uuid, then id.
	 *
	 * @return void
	 */
	public function testArrayRelationsResolve(): void {
		$app = $this->entity(
			[
				'uuid'              => 'app',
				'productionVersion' => ['id' => 'ver'],
				'permissions'       => ['owners' => [7, '', 'bob'], 'editors' => 'not-a-list', 'viewers' => ['user:erin']],
			]
		);
		$version = $this->entity(['id' => 'ver', 'application' => ['uuid' => 'app']]);
		$this->objectService->method('find')->willReturnOnConsecutiveCalls($app, $version, $app, $version, $app, $version, $app, $version);

		$this->assertNotNull($this->service->requireAuthorisedCaller('app', 'ver', $this->user('bob')), 'owner');
		$this->assertNotNull($this->service->requireAuthorisedCaller('app', 'ver', $this->user('erin')), 'viewer of the production version');
		$this->assertNull($this->service->requireAuthorisedCaller('app', 'ver', $this->user('dave')), 'no role');
		$this->assertNull($this->service->requireAuthorisedCaller('app', 'ver', $this->user('')), 'an empty principal never matches');
	}//end testArrayRelationsResolve()

	/**
	 * A relation that is neither string nor array, a scalar production version, and
	 * a non-array permissions block all deny.
	 *
	 * @return void
	 */
	public function testOddShapesDeny(): void {
		$app = $this->entity(['uuid' => 'app', 'productionVersion' => 42, 'permissions' => 'all']);
		$this->objectService->method('find')->willReturnOnConsecutiveCalls(
			$app,
			$this->entity(['uuid' => 'ver', 'application' => 12]),
			$app,
			$this->entity(['uuid' => 'ver', 'application' => 'app'])
		);

		$this->assertNull($this->service->requireAuthorisedCaller('app', 'ver', $this->user('alice')), 'numeric relation');
		$this->assertNull($this->service->requireAuthorisedCaller('app', 'ver', $this->user('alice')), 'permissions not an array');
	}//end testOddShapesDeny()

	/**
	 * A failing version read is logged and treated as not found.
	 *
	 * @return void
	 */
	public function testVersionReadFailureIsNotFound(): void {
		$this->objectService->method('find')->willReturnCallback(
			function ($id) {
				if ($id === 'ver') {
					throw new RuntimeException('boom');
				}

				return $this->entity(['uuid' => 'app']);
			}
		);
		$this->logger->expects($this->once())->method('debug')
			->with($this->stringContains('loadVersion failed'), ['uuid' => 'ver', 'message' => 'boom']);

		$this->assertNull($this->service->computeInsights('app', 'ver', '7d', $this->user('alice')));
	}//end testVersionReadFailureIsNotFound()

	/**
	 * Wire a hybrid app and its version.
	 *
	 * @param string $slug The app slug.
	 *
	 * @return void
	 */
	private function wireHybrid(string $slug): void {
		$this->objectService->method('find')->willReturnOnConsecutiveCalls(
			$this->entity(['uuid' => 'app', 'slug' => $slug, 'appType' => 'hybrid']),
			$this->entity(['uuid' => 'ver', 'application' => 'app'])
		);
	}//end wireHybrid()

	/**
	 * Wire a virtual app where alice is an editor, and a non-production version in register `reg`.
	 *
	 * @param array<string, mixed> $version Extra version fields.
	 *
	 * @return void
	 */
	private function wireVirtual(array $version): void {
		$this->objectService->method('find')->willReturnOnConsecutiveCalls(
			$this->entity(['uuid' => 'app', 'slug' => 'x', 'permissions' => ['editors' => ['alice']]]),
			$this->entity($version + ['uuid' => 'ver', 'application' => 'app', 'register' => 'reg'])
		);
	}//end wireVirtual()

	/**
	 * A register double.
	 *
	 * @param string            $app     The owning app.
	 * @param int               $id      The id.
	 * @param array<int, mixed> $schemas Schema refs.
	 *
	 * @return Register
	 */
	private function register(string $app, int $id, array $schemas): Register {
		$reg = $this->getMockBuilder(Register::class)->disableOriginalConstructor()
			->onlyMethods(['getSchemas', 'getId'])->addMethods(['getApplication'])->getMock();
		$reg->method('getApplication')->willReturn($app);
		$reg->method('getId')->willReturn($id);
		$reg->method('getSchemas')->willReturn($schemas);
		return $reg;
	}//end register()

	/**
	 * An object entity serialising to a payload.
	 *
	 * @param array<string, mixed> $payload The payload.
	 *
	 * @return ObjectEntity
	 */
	private function entity(array $payload): ObjectEntity {
		$entity = $this->createMock(ObjectEntity::class);
		$entity->method('jsonSerialize')->willReturn($payload);
		return $entity;
	}//end entity()

	/**
	 * A user double.
	 *
	 * @param string $uid The uid.
	 *
	 * @return IUser
	 */
	private function user(string $uid): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		return $user;
	}//end user()

	protected function tearDown(): void {
		FunctionShadow::reset();
		parent::tearDown();
	}//end tearDown()

	/**
	 * Against an OpenRegister whose audit mapper lacks the aggregation methods, active users and files read as zero.
	 *
	 * @return void
	 */
	public function testHybridOnAnOlderAuditMapperReportsZeroUsersAndFiles(): void {
		$this->wireHybrid(slug: 'pipelinq');
		$own = $this->register(app: 'pipelinq', id: 5, schemas: [10, 11]);
		$this->registerMapper->method('findAll')->with(false, false)->willReturn([$own]);
		$this->objectService->method('count')->willReturn(2);
		$this->audit->method('getActionChartData')->willReturn(['labels' => [], 'series' => []]);
		$audit = $this->audit;
		FunctionShadow::override(
			'method_exists',
			static fn (array $args, callable $real): bool => $args[0] === $audit
				&& in_array($args[1], ['getDistinctActorCount', 'getStatisticsGroupedBySchema'], true) === true ? false : $real(...$args)
		);
		$this->audit->expects($this->never())->method('getDistinctActorCount');
		$this->audit->expects($this->never())->method('getStatisticsGroupedBySchema');
		$this->logger->expects($this->once())->method('debug')
			->with($this->stringContains('getDistinctActorCount not available on AuditTrailMapper'));

		$result = $this->service->computeInsights('app', 'ver', '7d', $this->user('admin'));

		$this->assertSame(0, $result['kpis']['activeUsers']);
		$this->assertSame(0, $result['kpis']['filesCount']);
		$this->assertSame(4, $result['kpis']['objectCount'], 'two objects in each of the two schemas');
	}//end testHybridOnAnOlderAuditMapperReportsZeroUsersAndFiles()
}//end class
