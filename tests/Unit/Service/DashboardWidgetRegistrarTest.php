<?php

/**
 * Unit tests for DashboardWidgetRegistrar.
 *
 * Covers descriptor collection from a fixture manifest, one registration per
 * promoted placement, the never-throwing boot guard, and the per-request query
 * accounting that keeps navigation and widgets on ONE OpenRegister read.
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

use OCA\Buildiq\Dashboard\VirtualAppWidget;
use OCA\Buildiq\Dashboard\VirtualAppWidgetContext;
use OCA\Buildiq\Kernel\Values\WidgetDescriptor;
use OCA\Buildiq\Service\AppNavigationService;
use OCA\Buildiq\Service\AppVisibilityResolver;
use OCA\Buildiq\Service\CallerContext;
use OCA\Buildiq\Service\Dashboard\WidgetItemProjector;
use OCA\Buildiq\Service\DashboardWidgetRegistrar;
use OCA\Buildiq\Service\PermissionResolver;
use OCA\Buildiq\Service\PublishedApplicationProvider;
use OCA\Buildiq\Service\PublishedApps;
use OCA\Buildiq\Tests\Unit\Dashboard\WidgetDescriptorTest;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCP\AppFramework\Services\IInitialState;
use OCP\Dashboard\IManager;
use OCP\IAppConfig;
use OCP\IContainer;
use OCP\IGroupManager;
use OCP\INavigationManager;
use OCP\IURLGenerator;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for {@see DashboardWidgetRegistrar}.
 */
class DashboardWidgetRegistrarTest extends TestCase {
	/**
	 * Mock object service.
	 *
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface&MockObject $objectService;

	/**
	 * Mock logger.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * Build the shared mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->objectService = $this->createMock(ObjectServiceInterface::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * One descriptor per promoted entry, none for an unpromoted one, and the
	 * panel fields come from ncDashboard while the placement fields do not.
	 *
	 * @spec openspec/specs/nc-dashboard-widgets/spec.md#a-widget-with-no-ncdashboard-object-stays-inside-the-app
	 *
	 * @return void
	 */
	public function testCollectsOneDescriptorPerPromotedEntry(): void {
		$descriptors = $this->registrar()->collectDescriptors(
			applications: [WidgetDescriptorTest::fixtureApplication(slug: 'pet-store', name: 'Pet Store')]
		);

		$this->assertCount(2, $descriptors, 'The unpromoted third placement must not appear.');

		$byEntry = [];
		foreach ($descriptors as $descriptor) {
			$byEntry[$descriptor->entryId] = $descriptor;
		}

		$this->assertSame(['open-cases', 'recent-cases'], array_keys($byEntry));
		$this->assertArrayNotHasKey('internal-only', $byEntry);

		// Panel fields from ncDashboard.
		$this->assertSame('Open cases', $byEntry['open-cases']->title);
		$this->assertSame(12, $byEntry['open-cases']->order);
		// Declared nothing, so the default order applies.
		$this->assertSame(WidgetDescriptor::DEFAULT_ORDER, $byEntry['recent-cases']->order);
		// Placement fields from the entry, not from ncDashboard.
		$this->assertSame('object-table', $byEntry['recent-cases']->widgetKey);
		$this->assertSame('/overview', $byEntry['recent-cases']->pageRoute);
		$this->assertSame(
			['register' => 'r', 'schema' => 's'],
			$byEntry['recent-cases']->dataSource
		);
		// Application identity from the Application record; the id is keyed on its uuid.
		foreach ($byEntry as $entryId => $descriptor) {
			$this->assertSame(
				['11111111-2222-3333-4444-555555555555', 'pet-store', 'Pet Store', WidgetDescriptor::deriveId(applicationUuid: '11111111-2222-3333-4444-555555555555', entryId: $entryId)],
				[$descriptor->applicationUuid, $descriptor->applicationSlug, $descriptor->applicationName, $descriptor->id]
			);
		}
	}//end testCollectsOneDescriptorPerPromotedEntry()

	/**
	 * A promoted placement carrying no id is skipped with a warning, rather
	 * than given an identity derived from its position in the array.
	 *
	 * @return void
	 */
	public function testAPromotedPlacementWithoutAnIdIsSkipped(): void {
		$application = WidgetDescriptorTest::fixtureApplication(slug: 'pet-store', name: 'Pet Store');
		$application['productionVersion']['manifest']['pages'][0]['widgets'] = [
			['widgetKey' => 'stat', 'slot' => 'body', 'ncDashboard' => ['title' => 'Nameless']],
		];

		$this->logger->expects($this->once())->method('warning');

		$descriptors = $this->registrar()->collectDescriptors(applications: [$application]);
		$this->assertSame([], $descriptors);
	}//end testAPromotedPlacementWithoutAnIdIsSkipped()

	/**
	 * The placement's roles travel apart from the Application's permissions,
	 * so the dashboard can require both; a single-string role is one role.
	 *
	 * @return void
	 */
	public function testThePlacementRolesAreKeptApartFromTheAppPermissions(): void {
		$application = WidgetDescriptorTest::fixtureApplication(slug: 'pet-store', name: 'Pet Store');
		$application['productionVersion']['manifest']['pages'][0]['widgets'][0]['roles'] = ['group:controllers'];
		$application['productionVersion']['manifest']['pages'][0]['widgets'][1]['roles'] = 'user:alice';

		$descriptors = $this->registrar()->collectDescriptors(applications: [$application]);

		$this->assertSame(expected: ['group:*'], actual: $descriptors[0]->principals);
		$this->assertSame(expected: ['group:controllers'], actual: $descriptors[0]->roles);
		$this->assertSame(expected: ['user:alice'], actual: $descriptors[1]->roles);
	}//end testThePlacementRolesAreKeptApartFromTheAppPermissions()

	/**
	 * REQ-BQOS-002: each Application's organisation scope and holder are read by
	 * uuid for the widget context, and nothing else of the record is.
	 *
	 * @return void
	 */
	public function testTheOrganisationScopeIsReadPerApplication(): void {
		$scoped = WidgetDescriptorTest::fixtureApplication(slug: 'pet-store', name: 'Pet Store');
		$scoped['organisationScope'] = 'holder';
		$scoped['@self'] = ['organisation' => 'org-a'];
		$shared = WidgetDescriptorTest::fixtureApplication(slug: 'other', name: 'Other');
		$shared['uuid'] = 'other-uuid';

		$scopes = $this->registrar()->scopesByApplication(applications: [$scoped, $shared, ['slug' => 'no-uuid']]);

		$this->assertSame(
			expected: [
				(string)$scoped['uuid'] => ['organisationScope' => 'holder', '@self' => ['organisation' => 'org-a']],
				'other-uuid' => [],
			],
			actual: $scopes
		);
	}//end testTheOrganisationScopeIsReadPerApplication()

	/**
	 * A placement whose roles are neither a string nor a list is skipped with
	 * a warning instead of falling open to every viewer of the Application.
	 *
	 * @return void
	 */
	public function testAPlacementWithMalformedRolesIsSkipped(): void {
		$application = WidgetDescriptorTest::fixtureApplication(slug: 'pet-store', name: 'Pet Store');
		$application['productionVersion']['manifest']['pages'][0]['widgets'][0]['roles'] = 42;

		$this->logger->expects($this->once())->method('warning');

		$descriptors = $this->registrar()->collectDescriptors(applications: [$application]);
		$this->assertSame(expected: ['recent-cases'], actual: array_map(static fn (WidgetDescriptor $d): string => $d->entryId, $descriptors));
	}//end testAPlacementWithMalformedRolesIsSkipped()

	/**
	 * An Application whose production pointer is still a bare UUID falls back
	 * to its own manifest, the same order ManifestResolverService applies.
	 *
	 * @return void
	 */
	public function testFallsBackToTheApplicationManifestWhenTheVersionIsNotEmbedded(): void {
		$application = WidgetDescriptorTest::fixtureApplication(slug: 'pet-store', name: 'Pet Store');
		$application['manifest'] = $application['productionVersion']['manifest'];
		$application['productionVersion'] = '99999999-8888-7777-6666-555555555555';

		$descriptors = $this->registrar()->collectDescriptors(applications: [$application]);
		$this->assertCount(2, $descriptors);
	}//end testFallsBackToTheApplicationManifestWhenTheVersionIsNotEmbedded()

	/**
	 * One container service and one lazyRegisterWidget() call per promoted
	 * placement, each under its own synthetic name, and none for an
	 * unpromoted one.
	 *
	 * @return void
	 */
	public function testRegistersOneWidgetPerPromotedPlacement(): void {
		$this->objectService->method('findAll')->willReturn(
			[WidgetDescriptorTest::fixtureApplication(slug: 'pet-store', name: 'Pet Store')]
		);

		$services = [];
		$container = $this->createMock(IContainer::class);
		$container->method('registerService')
			->willReturnCallback(function (string $name, $factory) use (&$services): void {
				$services[$name] = $factory;
			});

		$lazy = [];
		$dashboard = $this->createMock(IManager::class);
		$dashboard->method('lazyRegisterWidget')
			->willReturnCallback(function (string $class, string $appId) use (&$lazy): void {
				$lazy[] = [$class, $appId];
			});

		$count = $this->registrar()->registerWidgets(
			container: $container,
			dashboardManager: $dashboard,
			context: $this->widgetContext()
		);

		$this->assertSame(2, $count);
		$this->assertCount(2, $lazy);
		$this->assertSame(
			array_keys($services),
			array_column($lazy, 0),
			'Every registered service name must be the one handed to lazyRegisterWidget().'
		);

		foreach ($lazy as [$name, $appId]) {
			$this->assertSame('buildiq', $appId);
			$this->assertStringStartsWith(DashboardWidgetRegistrar::SERVICE_PREFIX, $name);
			$this->assertFalse(
				class_exists($name, false),
				'The synthetic name must be a SERVICE name. No class is generated and none is faked.'
			);
		}

		// Each factory builds a real VirtualAppWidget with its own id.
		$ids = [];
		foreach ($services as $factory) {
			$widget = $factory();
			$this->assertInstanceOf(VirtualAppWidget::class, $widget);
			$ids[] = $widget->getId();
		}

		$this->assertSame($ids, array_unique($ids), 'Two widgets from one class must carry two ids.');
	}//end testRegistersOneWidgetPerPromotedPlacement()

	/**
	 * A failing object service completes, logs a warning and registers nothing,
	 * so an instance without OpenRegister still renders its other widgets.
	 *
	 * @return void
	 */
	public function testAFailingObjectServiceRegistersNothingAndLogsAWarning(): void {
		$this->objectService->method('findAll')
			->willThrowException(new \RuntimeException('OpenRegister is not installed'));

		$this->logger->expects($this->once())->method('warning');

		$container = $this->createMock(IContainer::class);
		$container->expects($this->never())->method('registerService');
		$dashboard = $this->createMock(IManager::class);
		$dashboard->expects($this->never())->method('lazyRegisterWidget');

		$count = $this->registrar()->registerWidgets(
			container: $container,
			dashboardManager: $dashboard,
			context: $this->widgetContext()
		);

		$this->assertSame(0, $count);
	}//end testAFailingObjectServiceRegistersNothingAndLogsAWarning()

	/**
	 * THE QUERY ACCOUNTING. One boot registers the navigation entries AND the
	 * dashboard widgets, and the published Applications are read exactly once.
	 *
	 * @return void
	 */
	public function testOneBootReadsThePublishedApplicationsExactlyOnce(): void {
		$reads = 0;
		$this->objectService
			->method('findAll')
			->willReturnCallback(function () use (&$reads): array {
				$reads++;
				return [WidgetDescriptorTest::fixtureApplication(slug: 'pet-store', name: 'Pet Store')];
			});

		// The shared instance, exactly as Application::register binds it.
		$provider = new PublishedApplicationProvider(objectService: $this->objectService);
		$visibility = new AppVisibilityResolver();

		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRoute')->willReturn('/apps/buildiq/builder/pet-store');
		$urlGenerator->method('linkToRouteAbsolute')->willReturn('/icon/pet-store.svg');

		$navigation = new AppNavigationService(
			objectService: $this->objectService,
			urlGenerator: $urlGenerator,
			caller: new CallerContext(
				userSession: $this->createMock(IUserSession::class),
				groupManager: $this->createMock(IGroupManager::class),
				permissionResolver: $this->createMock(PermissionResolver::class)
			),
			appConfig: $this->createMock(IAppConfig::class),
			logger: $this->logger,
			published: new PublishedApps(
				applicationProvider: $provider,
				visibilityResolver: $visibility
			)
		);

		$registrar = new DashboardWidgetRegistrar(
			applications: $provider,
			visibility: $visibility,
			logger: $this->logger
		);

		// One boot: navigation entries, then dashboard widgets.
		$navigation->registerNavEntries($this->createMock(INavigationManager::class));
		$registered = $registrar->registerWidgets(
			container: $this->createMock(IContainer::class),
			dashboardManager: $this->createMock(IManager::class),
			context: $this->widgetContext()
		);

		$this->assertSame(
			1,
			$reads,
			'Registering dashboard widgets must add no second OpenRegister read to a boot '
			. 'that already reads the same records for the app menu.'
		);
		$this->assertSame(
			2,
			$registered,
			'The widgets must still be registered off the one shared read.'
		);
	}//end testOneBootReadsThePublishedApplicationsExactlyOnce()

	/**
	 * Build the registrar under test.
	 *
	 * @return DashboardWidgetRegistrar The registrar.
	 */
	private function registrar(): DashboardWidgetRegistrar {
		return new DashboardWidgetRegistrar(
			applications: new PublishedApplicationProvider(objectService: $this->objectService),
			visibility: new AppVisibilityResolver(),
			logger: $this->logger
		);
	}//end registrar()

	/**
	 * Every descriptor field, and every warning, for applications, pages and
	 * placements of every shape, compared with the recorded fixture. Set
	 * GOLDEN_RECORD=1 to write a missing fixture.
	 *
	 * @return void
	 */
	public function testCollectedDescriptorsGolden(): void {
		$fixture = __DIR__ . '/fixtures/dashboard-widget-descriptors.golden.json';
		$warnings = [];
		$this->logger->method('warning')->willReturnCallback(
			static function (string $message) use (&$warnings): void {
				$warnings[] = $message;
			}
		);

		$placements = [
			'not-an-entry',
			['id' => 'plain', 'widgetKey' => 'stat'],
			['widgetKey' => 'stat', 'ncDashboard' => ['title' => 'Nameless']],
			['id' => 'bad-roles', 'roles' => 7, 'ncDashboard' => []],
			['id' => 'full', 'widgetKey' => 'object-table', 'roles' => ['group:staff'], 'props' => ['limit' => 5], 'dataSource' => ['register' => 'r'], 'ncDashboard' => ['title' => 'Full', 'icon' => 'icon-x', 'order' => 3, 'link' => '/x', 'extra' => 'dropped']],
			['id' => 'bare', 'roles' => 'group:admins', 'ncDashboard' => []],
		];
		$pages = ['not-a-page', ['route' => '/a', 'widgets' => 'nope'], ['route' => '/b', 'widgets' => $placements], ['widgets' => [['id' => 'no-route', 'ncDashboard' => []]]]];
		$applications = [
			['slug' => 'no-uuid', 'manifest' => ['pages' => $pages]],
			['uuid' => 'u-1', 'manifest' => ['pages' => $pages]],
			['uuid' => 'u-2', 'slug' => 'pages-not-a-list', 'manifest' => ['pages' => 'x']],
			['id' => 'u-3', 'slug' => 'by-id', 'permissions' => 'nope', 'manifest' => ['pages' => $pages]],
			['uuid' => 'u-4', 'slug' => 'named', 'name' => 'Named', 'permissions' => ['owners' => ['user:alice'], 'viewers' => ['group:staff']], 'productionVersion' => ['manifest' => ['pages' => $pages]]],
		];

		$descriptors = array_map(
			static fn (WidgetDescriptor $descriptor): array => get_object_vars($descriptor),
			$this->registrar()->collectDescriptors(applications: $applications)
		);
		$actual = json_encode(['descriptors' => $descriptors, 'warnings' => $warnings], (JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) . "\n";
		if (file_exists($fixture) === false && getenv('GOLDEN_RECORD') === '1') {
			file_put_contents($fixture, $actual);
		}

		$this->assertFileExists($fixture);
		$this->assertSame(file_get_contents($fixture), $actual);
	}//end testCollectedDescriptorsGolden()

	/**
	 * A widget context wired from mocks.
	 *
	 * @return VirtualAppWidgetContext The context.
	 */
	private function widgetContext(): VirtualAppWidgetContext {
		return new VirtualAppWidgetContext(
			urlGenerator: $this->createMock(IURLGenerator::class),
			caller: new CallerContext(
				userSession: $this->createMock(originalClassName: IUserSession::class),
				groupManager: $this->createMock(originalClassName: IGroupManager::class),
				permissionResolver: $this->createMock(originalClassName: PermissionResolver::class)
			),
			visibility: new AppVisibilityResolver(),
			projector: $this->createMock(WidgetItemProjector::class),
			initialState: $this->createMock(IInitialState::class)
		);
	}//end widgetContext()

	/**
	 * An Application with neither an embedded production manifest nor one of its own promotes nothing.
	 *
	 * @return void
	 */
	public function testAnApplicationWithoutAManifestPromotesNothing(): void {
		$application = WidgetDescriptorTest::fixtureApplication(slug: 'pet-store', name: 'Pet Store');
		$application['productionVersion'] = '99999999-8888-7777-6666-555555555555';
		unset($application['manifest']);

		$this->assertSame([], $this->registrar()->collectDescriptors(applications: [$application]));
	}//end testAnApplicationWithoutAManifestPromotesNothing()
}//end class
