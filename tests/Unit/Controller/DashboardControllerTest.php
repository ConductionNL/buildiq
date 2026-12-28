<?php

/**
 * Unit tests for DashboardController.
 *
 * Covers the standalone virtual-app runtime routes (#100 fix): the bare
 * `/builder/{slug}` route, its trailing-slash alias, the new generic
 * `/builder/{slug}/{path}` deep-link route, and the reserved-designer
 * `/builder/{slug}/{designerPath}` route that must keep serving the
 * Buildiq SPA shell.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Controller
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

namespace OCA\Buildiq\Tests\Unit\Controller;

use OCA\Buildiq\Service\Dashboard\DashboardInitialStatePublisher;
use OCA\Buildiq\Controller\DashboardController;
use OCA\Buildiq\Kernel\Contracts\ManifestResolverServiceInterface;
use OCA\Buildiq\Service\Dashboard\PageFramingPolicy;
use OCA\Buildiq\Service\EmbedOrigins;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IGroupManager;
use OCP\INavigationManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Tests for {@see DashboardController}.
 */
class DashboardControllerTest extends TestCase {
	/**
	 * Mock request.
	 *
	 * @var IRequest&MockObject
	 */
	private IRequest&MockObject $request;

	/**
	 * Mock initial-state writer.
	 *
	 * @var IInitialState&MockObject
	 */
	private IInitialState&MockObject $initialState;

	/**
	 * Mock user session.
	 *
	 * @var IUserSession&MockObject
	 */
	private IUserSession&MockObject $userSession;

	/**
	 * Mock group manager.
	 *
	 * @var IGroupManager&MockObject
	 */
	private IGroupManager&MockObject $groupManager;

	/**
	 * Mock top-bar navigation manager.
	 *
	 * @var INavigationManager&MockObject
	 */
	private INavigationManager&MockObject $navigationManager;

	/**
	 * Controller under test.
	 */
	private DashboardController $controller;

	/**
	 * Build mocks and the SUT.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->request = $this->createMock(IRequest::class);
		$this->initialState = $this->createMock(IInitialState::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->navigationManager = $this->createMock(INavigationManager::class);

		$user = $this->createMock(IUser::class);
		$this->userSession->method('getUser')->willReturn($user);
		$this->groupManager->method('getUserGroups')->willReturn([]);

		$this->request->method('getParam')->willReturn('');

		$this->controller = $this->dashboard(rasterises: false);
	}//end setUp()

	/**
	 * A DashboardController whose rasteriser can, or cannot, make a PNG.
	 *
	 * @param bool $rasterises Whether the server can rasterise SVG.
	 *
	 * @return DashboardController
	 */
	private function dashboard(bool $rasterises): DashboardController {
		$rasteriser = $this->createMock(\OCA\Buildiq\Service\Icon\SvgRasteriser::class);
		$rasteriser->method('available')->willReturn($rasterises);

		return new DashboardController(
			request: $this->request,
			initialState: $this->initialState,
			publisher: new DashboardInitialStatePublisher(
				initialState: $this->initialState,
				userSession: $this->userSession,
				groupManager: $this->groupManager
			),
			navigationManager: $this->navigationManager,
			rasteriser: $rasteriser,
			framing: new PageFramingPolicy(
				manifestResolver: $this->createMock(ManifestResolverServiceInterface::class),
				embedOrigins: new EmbedOrigins()
			)
		);
	}//end dashboard()

	/**
	 * Wire the initial-state mock to record every published key/value pair
	 * instead of constraining a single call — builder()/builderSlash()/
	 * builderPath() each publish THREE keys (currentUserGroups, builderSlug,
	 * builderVersion) via {@see DashboardController::publishCurrentUserGroups()}
	 * plus their own state, so a single `expects($this->once())->with(...)`
	 * would under-count the real call total.
	 *
	 * Returns an {@see \ArrayObject} (not a plain array) because it is
	 * returned BEFORE the controller method runs — a plain array would copy
	 * its (still-empty) value at return time, before the mock callback below
	 * ever fires. ArrayObject has reference/handle semantics, so mutations
	 * the closure makes afterwards are visible through the same handle.
	 *
	 * @return \ArrayObject<string, mixed> A live-updated map, keyed by state key.
	 */
	private function captureInitialState(): \ArrayObject {
		$published = new \ArrayObject();
		$this->initialState
			->method('provideInitialState')
			->willReturnCallback(function (string $key, $value) use ($published): void {
				$published[$key] = $value;
			});

		return $published;
	}//end captureInitialState()

	// -------------------------------------------------------------------------
	// builder() — bare /builder/{slug}
	// -------------------------------------------------------------------------

	/**
	 * builder() renders the standalone 'builder' template and publishes the
	 * slug via IInitialState.
	 *
	 * @return void
	 */
	public function testBuilderRendersStandaloneTemplateAndPublishesSlug(): void {
		$published = $this->captureInitialState();

		$response = $this->controller->builder('spectr');

		$this->assertInstanceOf(TemplateResponse::class, $response);
		$this->assertSame('builder', $response->getTemplateName());
		$this->assertSame('spectr', $published['builderSlug']);
	}//end testBuilderRendersStandaloneTemplateAndPublishesSlug()

	/**
	 * page() tells the settings whether the organisation scope can be offered:
	 * only while OpenRegister's multitenancy is on, and never without a guard.
	 *
	 * @spec openspec/changes/archive/2026-12-05-operate-organisation-scoped-apps/specs/organisation-scoped-apps/spec.md#requirement-an-app-has-an-organisation-scope-req-bqos-001
	 *
	 * @return void
	 */
	public function testPagePublishesWhetherTheOrganisationScopeIsAvailable(): void {
		foreach ([true, false] as $on) {
			$this->setUp();
			$guard = $this->createMock(\OCA\Buildiq\Service\AppOrganisationGuard::class);
			$guard->expects($this->once())->method('multitenancyOn')->willReturn($on);
			$published = $this->captureInitialState();
			$controller = new DashboardController(
				request: $this->request,
				initialState: $this->initialState,
				publisher: new DashboardInitialStatePublisher(
					initialState: $this->initialState,
					userSession: $this->userSession,
					groupManager: $this->groupManager,
					organisationGuard: $guard
				),
				navigationManager: $this->navigationManager
			);

			$this->assertSame('index', $controller->page()->getTemplateName());
			$this->assertSame($on, $published['organisationScopeAvailable']);
		}

		$this->setUp();
		$published = $this->captureInitialState();
		$this->controller->page();
		$this->assertFalse($published['organisationScopeAvailable']);
	}//end testPagePublishesWhetherTheOrganisationScopeIsAvailable()

	// -------------------------------------------------------------------------
	// builderSlash() — trailing-slash alias
	// -------------------------------------------------------------------------

	/**
	 * builderSlash() delegates to builder() and serves the exact same page.
	 *
	 * @return void
	 */
	public function testBuilderSlashDelegatesToBuilder(): void {
		$published = $this->captureInitialState();

		$response = $this->controller->builderSlash('spectr');

		$this->assertInstanceOf(TemplateResponse::class, $response);
		$this->assertSame('builder', $response->getTemplateName());
		$this->assertSame('spectr', $published['builderSlug']);
	}//end testBuilderSlashDelegatesToBuilder()

	/**
	 * run() serves the same runtime at the installable path, and tells the template to link the web app manifest.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/installable-offline-apps/spec.md#requirement-a-maker-makes-an-app-installable-req-bqom-001
	 */
	public function testRunServesTheRuntimeAndLinksTheManifest(): void {
		$published = $this->captureInitialState();

		$response = $this->controller->run('spectr');

		$this->assertSame('builder', $response->getTemplateName());
		$this->assertSame('spectr', $published['builderSlug']);
		$this->assertSame(['webManifest' => true, 'touchIcon' => false, 'slug' => 'spectr'], $response->getParams());
		$this->assertSame([], $this->controller->builder('spectr')->getParams(), 'the /builder runtime links no manifest');
	}//end testRunServesTheRuntimeAndLinksTheManifest()

	/**
	 * The run page offers the PNG touch icon only when the server can make one.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-28-pages-installable-offline-and-mobile/tasks.md#T02
	 */
	public function testRunOffersTheTouchIconWhenTheServerCanRasterise(): void {
		$this->captureInitialState();

		$this->assertSame(['webManifest' => true, 'touchIcon' => true, 'slug' => 'spectr'], $this->dashboard(rasterises: true)->run('spectr')->getParams());
	}//end testRunOffersTheTouchIconWhenTheServerCanRasterise()

	/**
	 * The run routes are signed-in routes: no public run or manifest route exists.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/installable-offline-apps/spec.md#requirement-a-maker-makes-an-app-installable-req-bqom-001
	 */
	public function testTheRunRoutesAreNotPublic(): void {
		$routes = require __DIR__ . '/../../../appinfo/routes.php';
		$run = array_values(array_filter($routes['routes'], static fn (array $route): bool => str_starts_with($route['url'], '/run/')));

		$this->assertSame(['/run/{slug}/', '/run/{slug}/manifest.webmanifest', '/run/{slug}/offline-worker.js'], array_column($run, 'url'));
		foreach ([[\OCA\Buildiq\Controller\DashboardController::class, 'run'], [\OCA\Buildiq\Controller\ApplicationsController::class, 'webManifest'], [\OCA\Buildiq\Controller\ApplicationsController::class, 'offlineWorker']] as [$class, $method]) {
			$this->assertSame([], (new \ReflectionMethod($class, $method))->getAttributes(\OCP\AppFramework\Http\Attribute\PublicPage::class));
		}
	}//end testTheRunRoutesAreNotPublic()

	// -------------------------------------------------------------------------
	// builderPath() — generic virtual-app deep link (#100)
	// -------------------------------------------------------------------------

	/**
	 * builderPath() serves the SAME standalone 'builder' template as the bare
	 * route regardless of the app-defined sub-path — the deployed app's own
	 * client-side router resolves {path}, not the server.
	 *
	 * @return void
	 */
	public function testBuilderPathServesStandaloneTemplateForAnySubPath(): void {
		$published = $this->captureInitialState();

		$response = $this->controller->builderPath('spectr', 'tenders');

		$this->assertInstanceOf(TemplateResponse::class, $response);
		$this->assertSame('builder', $response->getTemplateName());
		$this->assertSame('spectr', $published['builderSlug']);
	}//end testBuilderPathServesStandaloneTemplateForAnySubPath()

	/**
	 * builderPath() ignores nested multi-segment sub-paths the same way —
	 * the deployed app's own router resolves them client-side.
	 *
	 * @return void
	 */
	public function testBuilderPathServesStandaloneTemplateForNestedSubPath(): void {
		$response = $this->controller->builderPath('spectr', 'tenders/123');

		$this->assertInstanceOf(TemplateResponse::class, $response);
		$this->assertSame('builder', $response->getTemplateName());
	}//end testBuilderPathServesStandaloneTemplateForNestedSubPath()

	// -------------------------------------------------------------------------
	// builderDesigner() — reserved Buildiq designer surfaces (#100)
	// -------------------------------------------------------------------------

	/**
	 * builderDesigner() serves the Buildiq SPA's own 'index' template — the
	 * SAME page as catchAll() — for the reserved designer sub-paths, NOT the
	 * standalone virtual-app runtime.
	 *
	 * @return void
	 */
	public function testBuilderDesignerServesSpaIndexTemplate(): void {
		$response = $this->controller->builderDesigner('spectr', 'pages');

		$this->assertInstanceOf(TemplateResponse::class, $response);
		$this->assertSame('index', $response->getTemplateName());
	}//end testBuilderDesignerServesSpaIndexTemplate()

	/**
	 * builderDesigner() serves the same SPA index template for the
	 * `schemas/{schemaId}` designer detail sub-path.
	 *
	 * @return void
	 */
	public function testBuilderDesignerServesSpaIndexTemplateForSchemaDetail(): void {
		$response = $this->controller->builderDesigner('spectr', 'schemas/abc-123');

		$this->assertInstanceOf(TemplateResponse::class, $response);
		$this->assertSame('index', $response->getTemplateName());
	}//end testBuilderDesignerServesSpaIndexTemplateForSchemaDetail()

	/**
	 * The SPA and the runtime publish whether apps may work offline, read from the instance setting.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/installable-offline-apps/spec.md#requirement-offline-is-the-administrators-choice-first-req-bqom-002
	 */
	public function testTheOfflineSettingIsPublished(): void {
		$published = $this->captureInitialState();
		$settings = $this->createMock(\OCA\Buildiq\Kernel\Contracts\SettingsServiceInterface::class);
		$settings->method('offlineAppsAllowed')->willReturn(true);
		$rasteriser = $this->createMock(\OCA\Buildiq\Service\Icon\SvgRasteriser::class);
		$controller = new DashboardController(
			request: $this->request,
			initialState: $this->initialState,
			publisher: new DashboardInitialStatePublisher(
				initialState: $this->initialState,
				userSession: $this->userSession,
				groupManager: $this->groupManager,
				settings: $settings
			),
			navigationManager: $this->navigationManager,
			rasteriser: $rasteriser
		);

		$controller->page();
		$this->assertTrue($published['offlineAppsAllowed']);

		unset($published['offlineAppsAllowed']);
		$controller->run('spectr');
		$this->assertTrue($published['offlineAppsAllowed']);
	}//end testTheOfflineSettingIsPublished()

	/**
	 * Without the settings service, or when it fails, offline is published as off.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/installable-offline-apps/spec.md#requirement-offline-is-the-administrators-choice-first-req-bqom-002
	 */
	public function testOfflineIsPublishedOffWhenTheSettingCannotBeRead(): void {
		$published = $this->captureInitialState();

		$this->controller->builder('spectr');
		$this->assertFalse($published['offlineAppsAllowed']);

		$settings = $this->createMock(\OCA\Buildiq\Kernel\Contracts\SettingsServiceInterface::class);
		$settings->method('offlineAppsAllowed')->willThrowException(new \RuntimeException('config down'));
		$controller = new DashboardController(
			request: $this->request,
			initialState: $this->initialState,
			publisher: new DashboardInitialStatePublisher(
				initialState: $this->initialState,
				userSession: $this->userSession,
				groupManager: $this->groupManager,
				settings: $settings
			),
			navigationManager: $this->navigationManager,
			rasteriser: $this->createMock(\OCA\Buildiq\Service\Icon\SvgRasteriser::class)
		);
		$published['offlineAppsAllowed'] = true;
		$controller->page();
		$this->assertFalse($published['offlineAppsAllowed']);
	}//end testOfflineIsPublishedOffWhenTheSettingCannotBeRead()

	/**
	 * The SPA publishes whether script steps are allowed, and off when the setting cannot be read.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-05-logic-script-step/specs/automation-script-step/spec.md#requirement-the-composer-offers-a-script-step-req-bqss-001
	 */
	public function testTheScriptStepSettingIsPublished(): void {
		$published = $this->captureInitialState();
		$on = $this->createMock(originalClassName: \OCA\Buildiq\Kernel\Contracts\SettingsServiceInterface::class);
		$on->method('scriptStepsAllowed')->willReturn(true);
		$down = $this->createMock(originalClassName: \OCA\Buildiq\Kernel\Contracts\SettingsServiceInterface::class);
		$down->method('scriptStepsAllowed')->willThrowException(new \RuntimeException('config down'));

		foreach ([[$on, true], [$down, false], [null, false]] as [$settings, $expected]) {
			$controller = new DashboardController(
				request: $this->request,
				initialState: $this->initialState,
				publisher: new DashboardInitialStatePublisher(
					initialState: $this->initialState,
					userSession: $this->userSession,
					groupManager: $this->groupManager,
					settings: $settings
				),
				navigationManager: $this->navigationManager,
				rasteriser: $this->createMock(originalClassName: \OCA\Buildiq\Service\Icon\SvgRasteriser::class)
			);
			$controller->page();
			$this->assertSame(expected: $expected, actual: $published['scriptStepsAllowed']);
		}
	}//end testTheScriptStepSettingIsPublished()

	/**
	 * The caller's group ids are published for the frontend's role derivation.
	 *
	 * @return void
	 */
	public function testTheCallersGroupIdsArePublished(): void {
		$admins = $this->createMock(\OCP\IGroup::class);
		$admins->method('getGID')->willReturn('admin');
		$staff = $this->createMock(\OCP\IGroup::class);
		$staff->method('getGID')->willReturn('staff');
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->groupManager->method('getUserGroups')->willReturn([$admins, $staff]);
		$published = $this->captureInitialState();

		$this->dashboard(rasterises: false)->builder('spectr');

		$this->assertSame(['admin', 'staff'], $published['currentUserGroups']);
	}//end testTheCallersGroupIdsArePublished()
}//end class
