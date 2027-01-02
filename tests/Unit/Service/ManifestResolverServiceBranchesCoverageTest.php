<?php

/**
 * Coverage tests for ManifestResolverService branches: organisation scope,
 * served-manifest checks, caller version resolution and lookup fallbacks.
 *
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-70
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Exception\InvalidServedManifestException;
use OCA\Buildiq\Service\AppOrganisationGuard;
use OCA\Buildiq\Service\ManifestBaseResolver;
use OCA\Buildiq\Service\ManifestEntryFilter;
use OCA\Buildiq\Service\ManifestVersionLookup;
use OCA\Buildiq\Service\ManifestApplicationLookup;
use OCA\Buildiq\Service\ManifestCallerAccess;
use OCA\Buildiq\Service\ManifestResolverService;
use OCA\Buildiq\Service\ManifestWidgetRoleFilter;
use OCA\Buildiq\Service\PermissionResolver;
use OCA\Buildiq\Service\ServedManifestShape;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use OCP\IUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Branches of the manifest resolver not reached by the scenario tests.
 */
#[CoversClass(ManifestResolverService::class)]
#[UsesClass(ObjectRecord::class)]
#[UsesClass(AppOrganisationGuard::class)]
#[UsesClass(ServedManifestShape::class)]
#[UsesClass(InvalidServedManifestException::class)]
#[UsesClass(ManifestEntryFilter::class)]
final class ManifestResolverServiceBranchesCoverageTest extends TestCase {

	private ObjectServiceInterface&MockObject $objects;

	private RegisterMapper&MockObject $registers;

	private LoggerInterface&MockObject $logger;

	private PermissionResolver&MockObject $permissions;

	private ManifestWidgetRoleFilter&MockObject $widgets;

	private IUser&MockObject $caller;

	/**
	 * Mock the collaborators; register id 1, schema id 2.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objects   = $this->createMock(ObjectServiceInterface::class);
		$this->logger    = $this->createMock(LoggerInterface::class);
		$this->registers = $this->createMock(RegisterMapper::class);
		$register        = $this->getMockBuilder(Register::class)->onlyMethods(['getId'])->getMock();
		$register->method('getId')->willReturn(1);
		$this->registers->method('find')->willReturn($register);
		$this->permissions = $this->createMock(PermissionResolver::class);
		$this->widgets     = $this->createMock(ManifestWidgetRoleFilter::class);
		$this->caller      = $this->createMock(IUser::class);
		$this->caller->method('getUID')->willReturn('carol');
	}//end setUp()

	/**
	 * The service under test.
	 *
	 * @param AppOrganisationGuard|null $guard The organisation guard.
	 * @param ManifestBaseResolver|null $bases The base resolver.
	 *
	 * @return ManifestResolverService
	 */
	private function service(?AppOrganisationGuard $guard = null, ?ManifestBaseResolver $bases = null): ManifestResolverService {
		$schema = $this->getMockBuilder(Schema::class)->onlyMethods(['getId'])->getMock();
		$schema->method('getId')->willReturn(2);
		$schemas = $this->createMock(SchemaMapper::class);
		$schemas->method('find')->willReturn($schema);

		return new ManifestResolverService(
			versions: new ManifestVersionLookup(objectService: $this->objects, registerMapper: $this->registers, schemaMapper: $schemas, logger: $this->logger),
			applications: new ManifestApplicationLookup(objectService: $this->objects, registerMapper: $this->registers, schemaMapper: $schemas, logger: $this->logger, organisationGuard: $guard),
			callerAccess: new ManifestCallerAccess(permissionResolver: $this->permissions, widgetRoleFilter: $this->widgets),
			logger: $this->logger,
			baseResolver: $bases,
		);
	}//end service()

	/**
	 * Answer searchObjects: the app for a query without `application`, else the direct or full version rows.
	 *
	 * @param array<string,mixed>            $application The application.
	 * @param array<int,array<string,mixed>> $direct      Rows for slug + application.
	 * @param array<int,array<string,mixed>> $all         Rows for application only.
	 *
	 * @return void
	 */
	private function store(array $application, array $direct = [], array $all = []): void {
		$this->objects->method('searchObjects')->willReturnCallback(
			static function (array $query) use ($application, $direct, $all): array {
				if (isset($query['application']) === false) {
					return [$application];
				}

				return (isset($query['slug']) === true) ? $direct : $all;
			}
		);
	}//end store()

	/**
	 * A scoped app is hidden without a guard, and served when the guard admits the caller.
	 *
	 * @return void
	 */
	public function testScopedAppNeedsTheGuard(): void {
		$application = ['uuid' => 'app-1', 'organisationScope' => 'holder', 'manifest' => ['version' => '1']];
		$this->store($application);

		self::assertNull($this->service()->resolve(appSlug: 'crm', versionSlug: null, caller: $this->caller));

		$guard = $this->createMock(AppOrganisationGuard::class);
		$guard->method('canSee')->with($application, $this->caller)->willReturnOnConsecutiveCalls(true, false);
		$service = $this->service(guard: $guard);

		self::assertSame(['version' => '1'], $service->resolve(appSlug: 'crm', versionSlug: '', caller: $this->caller));
		self::assertNull($service->resolve(appSlug: 'crm', versionSlug: null, caller: $this->caller));
	}//end testScopedAppNeedsTheGuard()

	/**
	 * An inline production version serves its manifest; without one the app-level manifest is the fallback.
	 *
	 * @return void
	 */
	public function testProductionManifestInlineAndFallback(): void {
		$this->objects->method('searchObjects')->willReturnOnConsecutiveCalls(
			[['uuid' => 'a', 'productionVersion' => ['uuid' => 'v', 'manifest' => ['version' => 'inline']], 'manifest' => ['version' => 'app']]],
			[['uuid' => 'a', 'productionVersion' => ['uuid' => 'v'], 'manifest' => ['version' => 'app']]],
			[['uuid' => 'a']]
		);
		$this->logger->expects($this->once())->method('warning')
			->with('ManifestResolverService: no manifest found for application slug={slug}', ['slug' => 'crm']);
		$service = $this->service();

		self::assertSame(['version' => 'inline'], $service->resolve(appSlug: 'crm', versionSlug: null, caller: null));
		self::assertSame(['version' => 'app'], $service->resolve(appSlug: 'crm', versionSlug: null, caller: null));
		self::assertNull($service->resolve(appSlug: 'crm', versionSlug: null, caller: null));
	}//end testProductionManifestInlineAndFallback()

	/**
	 * A production version referenced by uuid is read from the version schema; a missing or failing read falls back.
	 *
	 * @return void
	 */
	public function testProductionVersionByUuid(): void {
		$this->store(['uuid' => 'a', 'productionVersion' => 'v-1', 'manifest' => ['version' => 'app']]);
		$entity = new ObjectEntity();
		$entity->setObject(['uuid' => 'v-1', 'manifest' => ['version' => 'prod']]);
		$this->objects->method('find')->willReturnCallback(
			static function (string $id, $options) use ($entity): ?ObjectEntity {
				TestCase::assertSame('v-1', $id);
				TestCase::assertSame('buildiq', $options->register);
				TestCase::assertSame('applicationVersion', $options->schema);
				static $calls = 0;
				$calls++;
				return match ($calls) {
					1 => $entity,
					2 => null,
					default => throw new RuntimeException('boom'),
				};
			}
		);
		$this->logger->expects($this->exactly(3))->method('debug');
		$service = $this->service();

		self::assertSame(['version' => 'prod'], $service->resolve(appSlug: 'crm', versionSlug: null, caller: null));
		self::assertSame(['version' => 'app'], $service->resolve(appSlug: 'crm', versionSlug: null, caller: null));
		self::assertSame(['version' => 'app'], $service->resolve(appSlug: 'crm', versionSlug: null, caller: null));
	}//end testProductionVersionByUuid()

	/**
	 * A failing application read is logged as an error and reads as unknown.
	 *
	 * @return void
	 */
	public function testApplicationReadFailureIsNull(): void {
		$this->objects->method('searchObjects')->willThrowException(new RuntimeException('db down'));
		$this->logger->expects($this->once())->method('error')
			->with('ManifestResolverService: findApplicationBySlug failed for slug={slug}: {message}', ['slug' => 'crm', 'message' => 'db down']);

		self::assertNull($this->service()->findApplication(appSlug: 'crm'));
	}//end testApplicationReadFailureIsNull()

	/**
	 * A named version without a manifest is logged and reads as null.
	 *
	 * @return void
	 */
	public function testNamedVersionWithoutManifestIsNull(): void {
		$app = ['uuid' => 'a', 'productionVersion' => ['uuid' => 'v-prod']];
		$this->store($app, direct: [['uuid' => 'v-prod', 'slug' => 'live', 'application' => 'a']]);
		$this->logger->expects($this->once())->method('warning')->with(
			'ManifestResolverService: ApplicationVersion has no manifest for app={appSlug} version={versionSlug}',
			['appSlug' => 'crm', 'versionSlug' => 'live']
		);

		// The production version (named, matched by its embedded uuid) skips the role check.
		$this->permissions->expects($this->never())->method('matchesCaller');
		self::assertNull($this->service()->resolve(appSlug: 'crm', versionSlug: 'live', caller: null));
	}//end testNamedVersionWithoutManifestIsNull()

	/**
	 * resolveServed checks a merged manifest and refuses one the renderer cannot serve.
	 *
	 * @return void
	 */
	public function testResolveServedChecksMergedManifest(): void {
		$this->store(['uuid' => 'a', 'productionVersion' => ['uuid' => 'v', 'manifestDelta' => []]]);
		$bases = $this->createMock(ManifestBaseResolver::class);
		$bases->method('resolveVersion')->willReturnOnConsecutiveCalls(
			['manifest' => ['version' => '1', 'pages' => [['id' => 'home', 'route' => '/', 'type' => 'index', 'title' => 'Home']]], 'merged' => true],
			['manifest' => ['version' => '1'], 'merged' => false],
			['manifest' => ['pages' => []], 'merged' => true]
		);
		$service = $this->service(bases: $bases);

		self::assertSame(['version' => '1', 'pages' => [['id' => 'home', 'route' => '/', 'type' => 'index', 'title' => 'Home']]], $service->resolveServed(appSlug: 'crm', versionSlug: null, caller: null));
		self::assertSame(['version' => '1'], $service->resolveServed(appSlug: 'crm', versionSlug: null, caller: null));

		$this->expectException(InvalidServedManifestException::class);
		$service->resolveServed(appSlug: 'crm', versionSlug: null, caller: null);
	}//end testResolveServedChecksMergedManifest()

	/**
	 * servedManifest uses the base resolver, whose visibility callback asks the organisation scope.
	 *
	 * @return void
	 */
	public function testServedManifestVisibilityCallback(): void {
		$bases = $this->createMock(ManifestBaseResolver::class);
		$bases->method('manifestOf')->willReturnCallback(static function (array $version, callable $visible): ?array {
			TestCase::assertTrue($visible(['slug' => 'shared']));
			TestCase::assertFalse($visible(['slug' => 'scoped', 'organisationScope' => 'holder']));
			return null;
		});

		self::assertSame(['version' => 'blob'], $this->service(bases: $bases)->servedManifest(version: ['manifest' => ['version' => 'blob']], caller: null));
	}//end testServedManifestVisibilityCallback()

	/**
	 * resolveVersionForCaller: no caller, unknown app, production ids, and an app without uuid.
	 *
	 * @return void
	 */
	public function testResolveVersionForCallerProduction(): void {
		self::assertNull($this->service()->resolveVersionForCaller(appSlug: 'crm', versionSlug: null, caller: null));

		$this->objects->method('searchObjects')->willReturnOnConsecutiveCalls(
			[],
			[['uuid' => 'a', 'productionVersion' => 'v-1']],
			[['id' => 'a', 'productionVersion' => ['id' => 'v-2']]],
			[['productionVersion' => 'v-1']],
			[['uuid' => 'a']]
		);
		$service = $this->service();

		self::assertNull($service->resolveVersionForCaller(appSlug: 'crm', versionSlug: null, caller: $this->caller));
		self::assertSame(['applicationUuid' => 'a', 'versionUuid' => 'v-1'], $service->resolveVersionForCaller(appSlug: 'crm', versionSlug: '', caller: $this->caller));
		self::assertSame(['applicationUuid' => 'a', 'versionUuid' => 'v-2'], $service->resolveVersionForCaller(appSlug: 'crm', versionSlug: null, caller: $this->caller));
		self::assertNull($service->resolveVersionForCaller(appSlug: 'crm', versionSlug: null, caller: $this->caller));
		self::assertNull($service->resolveVersionForCaller(appSlug: 'crm', versionSlug: null, caller: $this->caller));
	}//end testResolveVersionForCallerProduction()

	/**
	 * A named version is given to an owner or editor, refused to anyone else, and unknown reads as null.
	 *
	 * @return void
	 */
	public function testResolveVersionForCallerNamedVersion(): void {
		$app = ['uuid' => 'a', 'productionVersion' => 'v-prod', 'permissions' => ['editors' => ['user:carol']]];
		$this->store($app, direct: [['uuid' => 'v-next', 'slug' => 'next', 'application' => ['uuid' => 'a']]]);
		$this->permissions->method('resolveUserGroups')->with($this->caller)->willReturn(['staff']);
		$this->permissions->expects($this->exactly(2))->method('matchesCaller')
			->with(['editors' => ['user:carol']], $this->caller, ['staff'], false, ['owners', 'editors'])
			->willReturnOnConsecutiveCalls(true, false);
		$this->logger->expects($this->once())->method('debug')->with(
			$this->stringContains('version_access_denied'),
			$this->callback(static fn (array $c): bool => $c['callerUid'] === 'carol' && $c['versionSlug'] === 'next')
		);
		$service = $this->service();

		self::assertSame(['applicationUuid' => 'a', 'versionUuid' => 'v-next'], $service->resolveVersionForCaller(appSlug: 'crm', versionSlug: 'next', caller: $this->caller));
		self::assertNull($service->resolveVersionForCaller(appSlug: 'crm', versionSlug: 'next', caller: $this->caller));
	}//end testResolveVersionForCallerNamedVersion()

	/**
	 * An unknown named version reads as null for resolveVersionForCaller; an app without uuid has no versions.
	 *
	 * @return void
	 */
	public function testResolveVersionForCallerUnknownVersion(): void {
		$this->store(['uuid' => 'a'], direct: [], all: [['uuid' => 'v-x', 'slug' => 'other', 'application' => 'a']]);

		self::assertNull($this->service()->resolveVersionForCaller(appSlug: 'crm', versionSlug: 'next', caller: $this->caller));
	}//end testResolveVersionForCallerUnknownVersion()

	/**
	 * The fallback matches the slug in PHP and checks the relation (string, embedded or missing).
	 *
	 * @return void
	 */
	public function testVersionFallbackMatchesSlugAndRelation(): void {
		$app = ['uuid' => 'a', 'permissions' => []];
		$this->store(
			$app,
			direct: [['uuid' => 'v-foreign', 'slug' => 'next', 'application' => 'b']],
			all: [
				['uuid' => 'v-none', 'slug' => 'next'],
				['uuid' => 'v-other', 'slug' => 'next', 'application' => ['id' => 'b']],
				['uuid' => 'v-ok', 'slug' => 'next', 'application' => ['id' => 'a'], 'manifest' => ['version' => 'next']],
			]
		);
		$this->permissions->method('resolveUserGroups')->willReturn([]);
		$this->permissions->method('matchesCaller')->willReturn(true);

		self::assertSame(['version' => 'next'], $this->service()->resolve(appSlug: 'crm', versionSlug: 'next', caller: $this->caller));
	}//end testVersionFallbackMatchesSlugAndRelation()

	/**
	 * An app with no uuid has no named versions, without a version query.
	 *
	 * @return void
	 */
	public function testAppWithoutUuidHasNoNamedVersion(): void {
		$this->objects->expects($this->once())->method('searchObjects')->willReturn([['slug' => 'crm']]);

		self::assertNull($this->service()->resolve(appSlug: 'crm', versionSlug: 'next', caller: $this->caller));
	}//end testAppWithoutUuidHasNoNamedVersion()

	/**
	 * A failing direct version read, and a failing fallback read, are logged as errors and read as null.
	 *
	 * @return void
	 */
	public function testVersionLookupFailuresAreLogged(): void {
		$this->objects->method('searchObjects')->willReturnCallback(
			static function (array $query): array {
				if (isset($query['application']) === false) {
					return [['uuid' => 'a']];
				}

				throw new RuntimeException((isset($query['slug']) === true) ? 'direct' : 'fallback');
			}
		);
		$messages = [];
		$this->logger->method('error')->willReturnCallback(static function (string $msg, array $ctx) use (&$messages): void {
			$messages[] = [$msg, $ctx['message']];
		});

		self::assertNull($this->service()->resolve(appSlug: 'crm', versionSlug: 'next', caller: $this->caller));
		self::assertSame([['ManifestResolverService: findVersionBySlug failed: {message}', 'direct']], $messages);
	}//end testVersionLookupFailuresAreLogged()

	/**
	 * A failing fallback read is logged as an error and reads as null.
	 *
	 * @return void
	 */
	public function testFallbackFailureIsLogged(): void {
		$this->objects->method('searchObjects')->willReturnCallback(
			static function (array $query): array {
				if (isset($query['application']) === false) {
					return [['uuid' => 'a']];
				}

				if (isset($query['slug']) === true) {
					return [];
				}

				throw new RuntimeException('fallback');
			}
		);
		$this->logger->expects($this->once())->method('error')
			->with('ManifestResolverService: findVersionBySlugFallback failed: {message}', ['message' => 'fallback']);

		self::assertNull($this->service()->resolve(appSlug: 'crm', versionSlug: 'next', caller: $this->caller));
	}//end testFallbackFailureIsLogged()

	/**
	 * Display permissions are empty for no caller and for an admin.
	 *
	 * @return void
	 */
	public function testDisplayPermissionsEmptyForNobodyAndAdmin(): void {
		$this->permissions->method('isAdmin')->with($this->caller)->willReturn(true);
		$this->permissions->expects($this->never())->method('resolveUserGroups');
		$service = $this->service();

		self::assertSame([], $service->resolveCallerPermissionsForDisplay(application: [], caller: null));
		self::assertSame([], $service->resolveCallerPermissionsForDisplay(application: [], caller: $this->caller));
	}//end testDisplayPermissionsEmptyForNobodyAndAdmin()

	/**
	 * Non-array menu and page entries are dropped by the filter.
	 *
	 * @return void
	 */
	public function testFilterDropsMalformedEntries(): void {
		$this->widgets->method('filterManifest')->willReturnArgument(0);

		$result = $this->service()->filterManifestForCaller(
			manifest: [
				'menu' => ['junk', ['id' => 'home']],
				'pages' => ['junk', ['id' => 'Home', 'route' => '/']],
			],
			application: [],
			caller: null
		);

		self::assertSame([['id' => 'home']], $result['menu']);
		self::assertSame([['id' => 'Home', 'route' => '/']], $result['pages']);
	}//end testFilterDropsMalformedEntries()
}//end class
