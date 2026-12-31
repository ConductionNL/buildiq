<?php

/**
 * Unit tests for StoreController (remote template "store") auth + delegation.
 *
 * Covers buildiq-remote-template-store: anonymous search/install rejected
 * (401), authenticated search proxies the store service and returns its cards,
 * an unresolvable slug yields 404 without touching the install seam, and a
 * resolvable slug delegates exactly once to
 * ApplicationsController::installFromTemplateArray and returns its response.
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
 *
 * @spec openspec/changes/openbuild-remote-template-store/specs/openbuild-remote-template-store/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Controller;

use OCA\Buildiq\Controller\ApplicationsController;
use OCA\Buildiq\Controller\StoreController;
use OCA\Buildiq\Service\StoreCatalogue;
use OCA\Buildiq\Service\StoreClient;
use OCA\Buildiq\Service\TemplateInstall;
use OCA\OpenRegister\AppHost\Service\GenericStoreService;
use OCA\OpenRegister\AppHost\Service\StoreDescriptor;
use OCA\OpenRegister\AppHost\Store\StoreActionAuthorizer;
use OCP\AppFramework\Http;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for StoreController.
 */
class StoreControllerTest extends TestCase {
	/**
	 * Mock HTTP request.
	 *
	 * @var IRequest&MockObject
	 */
	private IRequest&MockObject $request;

	/**
	 * Mock logger.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * Mock user session.
	 *
	 * @var IUserSession&MockObject
	 */
	private IUserSession&MockObject $userSession;

	/**
	 * Mock store service.
	 *
	 * @var GenericStoreService&MockObject
	 */
	private GenericStoreService&MockObject $storeService;

	/**
	 * Who may publish (OpenRegister).
	 *
	 * @var StoreActionAuthorizer&MockObject
	 */
	private StoreActionAuthorizer&MockObject $actionAuthorizer;

	/**
	 * Mock shared install seam.
	 *
	 * @var ApplicationsController&MockObject
	 */
	private ApplicationsController&MockObject $appsController;

	/**
	 * Set up shared mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->request = $this->createMock(IRequest::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->storeService = $this->createMock(GenericStoreService::class);
		$this->appsController = $this->createMock(ApplicationsController::class);
		$this->actionAuthorizer = $this->createMock(StoreActionAuthorizer::class);

	}//end setUp()

	/**
	 * Build the controller under test.
	 *
	 * @return StoreController
	 */
	private function controller(): StoreController {
		return new StoreController(
			request: $this->request,
			logger: $this->logger,
			userSession: $this->userSession,
			store: new StoreClient(
				storeService: $this->storeService,
				actionAuthorizer: $this->actionAuthorizer
			),
			appsController: $this->appsController
		);

	}//end controller()

	/**
	 * Build a mock IUser with the given UID.
	 *
	 * @param string $uid The user UID.
	 *
	 * @return IUser&MockObject
	 */
	private function mockUser(string $uid): IUser&MockObject {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);

		return $user;
	}//end mockUser()

	/**
	 * Publish refuses an anonymous caller, so the canonical route never 500s.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/buildiq-store/spec.md#requirement-the-publish-route-answers
	 */
	public function testAnonymousPublishIsRejected(): void {
		$this->userSession->method('getUser')->willReturn(null);
		$this->storeService->expects(self::never())->method('publish');

		$response = $this->controller()->publish();

		self::assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
		self::assertSame(['outcome' => 'unauthenticated', 'slug' => ''], $response->getData());
	}//end testAnonymousPublishIsRejected()

	/**
	 * A user the store's publish groups do not admit gets 403, and nothing is sent.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/buildiq-store/spec.md#requirement-the-publish-route-answers
	 */
	public function testPublishRefusesAUserWhoMayNotPublish(): void {
		$this->userSession->method('getUser')->willReturn($this->mockUser(uid: 'alice'));
		$this->actionAuthorizer->method('canPublish')->willReturn(false);
		$this->storeService->expects(self::never())->method('publish');

		$response = $this->controller()->publish();

		self::assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		self::assertSame(['outcome' => 'forbidden', 'slug' => ''], $response->getData());
	}//end testPublishRefusesAUserWhoMayNotPublish()

	/**
	 * Publish passes the item to the engine and returns its answer.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/buildiq-store/spec.md#requirement-the-publish-route-answers
	 */
	public function testPublishIsPassedToTheEngine(): void {
		$this->userSession->method('getUser')->willReturn($this->mockUser(uid: 'admin'));
		$this->actionAuthorizer->method('canPublish')->willReturn(true);
		$this->request->method('getParam')->willReturn(['slug' => 'crm-starter']);
		$this->storeService->expects(self::once())->method('publish')
			->with(self::isInstanceOf(StoreDescriptor::class), ['slug' => 'crm-starter'])
			->willReturn(['outcome' => 'not_publishable', 'slug' => '']);

		$response = $this->controller()->publish();

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertSame(['outcome' => 'not_publishable', 'slug' => ''], $response->getData());
	}//end testPublishIsPassedToTheEngine()

	/**
	 * A publish without an item is a bad request, and the engine is not asked.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/buildiq-store/spec.md#requirement-the-publish-route-answers
	 */
	public function testPublishWithoutAnItemIsABadRequest(): void {
		$this->userSession->method('getUser')->willReturn($this->mockUser(uid: 'admin'));
		$this->actionAuthorizer->method('canPublish')->willReturn(true);
		$this->request->method('getParam')->willReturn(null);
		$this->storeService->expects(self::never())->method('publish');

		$response = $this->controller()->publish();

		self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		self::assertSame(['outcome' => 'not_publishable', 'slug' => ''], $response->getData());
	}//end testPublishWithoutAnItemIsABadRequest()

	/**
	 * Anonymous search is rejected 401 and the store service is never queried.
	 *
	 * @return void
	 */
	public function testAnonymousSearchIsRejected(): void {
		$this->userSession->method('getUser')->willReturn(null);
		$this->storeService->expects(self::never())->method('search');

		$response = $this->controller()->search();

		self::assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());

	}//end testAnonymousSearchIsRejected()

	/**
	 * Anonymous install is rejected 401 and nothing is resolved/installed.
	 *
	 * @return void
	 */
	public function testAnonymousInstallIsRejected(): void {
		$this->userSession->method('getUser')->willReturn(null);
		$this->storeService->expects(self::never())->method('resolve');
		$this->appsController->expects(self::never())->method('installFromTemplateArray');

		$response = $this->controller()->install(templateSlug: 'permit-tracker');

		self::assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());

	}//end testAnonymousInstallIsRejected()

	/**
	 * An authenticated search proxies the store service and returns its cards.
	 *
	 * @return void
	 */
	public function testAuthenticatedSearchProxiesStoreService(): void {
		$this->userSession->method('getUser')->willReturn($this->mockUser('alice'));
		// Key-aware: the search action reads `q` AND `kind` separately
		// (ADR-080 Decision 5). A blanket willReturn() would hand the same
		// value to both and quietly assert the wrong call shape.
		$this->request->method('getParam')->willReturnCallback(
			static fn (string $key) => $key === 'q' ? 'permits' : null
		);

		$cards = [['slug' => 'permit-tracker', 'title' => 'Permit Tracker']];
		$this->storeService->expects(self::once())
			->method('search')
			// ADR-080: discovery is parameterised by the app's StoreDescriptor,
			// so the query is the SECOND argument now, not the first.
			->with(self::anything(), 'permits', null)
			->willReturn(['outcome' => GenericStoreService::OUTCOME_OK, 'cards' => $cards]);

		$response = $this->controller()->search();

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		$data = $response->getData();
		self::assertSame(GenericStoreService::OUTCOME_OK, $data['outcome']);
		self::assertSame($cards, $data['cards']);

	}//end testAuthenticatedSearchProxiesStoreService()

	/**
	 * The search hands OpenRegister a descriptor built from a listing: the
	 * buildiq registry app, the application-template schema, the buildiq
	 * register and the card fields the gallery shows. Built the old flat way
	 * the constructor threw and every search answered "store unreachable".
	 *
	 * @return void
	 *
	 * @spec openspec/specs/openbuild-remote-template-store/spec.md
	 */
	public function testSearchDescriptorIsBuiltFromAListing(): void {
		$this->userSession->method('getUser')->willReturn($this->mockUser('alice'));
		$this->request->method('getParam')->willReturn(null);

		$seen = null;
		$this->storeService->expects(self::once())
			->method('search')
			->willReturnCallback(
				static function (StoreDescriptor $descriptor) use (&$seen): array {
					$seen = $descriptor;
					return ['outcome' => GenericStoreService::OUTCOME_OK, 'cards' => []];
				}
			);

		$response = $this->controller()->search();

		self::assertSame(GenericStoreService::OUTCOME_OK, $response->getData()['outcome']);
		self::assertInstanceOf(StoreDescriptor::class, $seen);
		self::assertSame('buildiq', $seen->appId);
		self::assertSame('application-template', $seen->schema);
		self::assertSame('buildiq', $seen->defaultRegister);
		self::assertSame('useCase', $seen->cardFields['useCase']);
		self::assertSame('screenshotUrl', $seen->cardFields['screenshotUrl']);
	}//end testSearchDescriptorIsBuiltFromAListing()

	/**
	 * An unresolvable slug (resolve → null) yields 404 and never
	 * delegates to the install seam.
	 *
	 * @return void
	 */
	public function testInstallUnresolvableSlugIsNotFound(): void {
		$this->userSession->method('getUser')->willReturn($this->mockUser('alice'));
		$this->request->method('getParam')
			->willReturnCallback(static function (string $key): ?string {
				return match ($key) {
					'name' => 'My Permits',
					'slug' => 'my-permits',
					default => null,
				};
			});

		$this->storeService->method('resolve')->willReturn(null);
		$this->appsController->expects(self::never())->method('installFromTemplateArray');

		$response = $this->controller()->install(templateSlug: 'permit-tracker');

		self::assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());

	}//end testInstallUnresolvableSlugIsNotFound()

	/**
	 * A store that throws while resolving is logged and reads as an unresolvable slug.
	 *
	 * @return void
	 */
	public function testInstallWhenTheStoreThrowsIsLoggedAndNotFound(): void {
		$this->userSession->method('getUser')->willReturn($this->mockUser(uid: 'alice'));
		$this->request->method('getParam')
			->willReturnCallback(static function (string $key): ?string {
				return match ($key) {
					'name' => 'My Permits',
					'slug' => 'my-permits',
					default => null,
				};
			});

		$this->storeService->method('resolve')->willThrowException(new \RuntimeException('catalogue down'));
		$this->logger->expects(self::once())->method('error')
			->with('Buildiq store: resolve failed for permit-tracker: catalogue down');
		$this->appsController->expects(self::never())->method('installFromTemplateArray');

		$response = $this->controller()->install(templateSlug: 'permit-tracker');

		self::assertSame(expected: Http::STATUS_NOT_FOUND, actual: $response->getStatus());
		self::assertSame(expected: 'template_not_found', actual: $response->getData()['error']);

	}//end testInstallWhenTheStoreThrowsIsLoggedAndNotFound()

	/**
	 * A resolvable slug delegates exactly once to the install seam with the
	 * resolved payload + body name/slug + owner UID, and returns its response.
	 *
	 * @return void
	 */
	public function testInstallHappyPathDelegatesToInstallSeam(): void {
		$this->userSession->method('getUser')->willReturn($this->mockUser('alice'));
		$this->request->method('getParam')
			->willReturnCallback(static function (string $key): ?string {
				return match ($key) {
					'name' => 'My Permits',
					'slug' => 'my-permits',
					default => null,
				};
			});

		$template = ['slug' => 'permit-tracker', 'manifest' => ['pages' => []]];
		$this->storeService->method('resolve')->with(self::anything(), 'permit-tracker')->willReturn($template);

		// The seam returns a {status, data} result; the controller wraps it.
		$this->appsController->expects(self::once())
			->method('installFromTemplateArray')
			->with(new TemplateInstall(template: $template, name: 'My Permits', newSlug: 'my-permits'), 'alice')
			->willReturn(['status' => Http::STATUS_CREATED, 'data' => ['uuid' => 'new-app', 'slug' => 'my-permits']]);

		$response = $this->controller()->install(templateSlug: 'permit-tracker');

		self::assertSame(Http::STATUS_CREATED, $response->getStatus());
		self::assertSame('new-app', $response->getData()['uuid']);

	}//end testInstallHappyPathDelegatesToInstallSeam()

	/**
	 * An invalid (non-kebab) template slug is rejected 400 before resolution.
	 *
	 * @return void
	 */
	public function testInstallInvalidSlugIsBadRequest(): void {
		$this->userSession->method('getUser')->willReturn($this->mockUser('alice'));
		$this->storeService->expects(self::never())->method('resolve');

		$response = $this->controller()->install(templateSlug: 'Not_Valid');

		self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());

	}//end testInstallInvalidSlugIsBadRequest()

	/**
	 * A missing name / invalid new slug body is rejected 400 before resolution.
	 *
	 * @return void
	 */
	public function testInstallMissingNameIsBadRequest(): void {
		$this->userSession->method('getUser')->willReturn($this->mockUser('alice'));
		$this->request->method('getParam')->willReturn(null);
		$this->storeService->expects(self::never())->method('resolve');

		$response = $this->controller()->install(templateSlug: 'permit-tracker');

		self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());

	}//end testInstallMissingNameIsBadRequest()
	/**
	 * The search answer names the catalogue by its host only: no scheme, path
	 * or token. A store that is not configured gets no `source` (REQ-BQRS-001, design D5).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-reuse-remote-store-section/specs/template-catalogue-ui/spec.md#requirement-the-app-store-shows-the-shared-catalogue-as-a-section-req-bqrs-001
	 */
	public function testTheSearchNamesTheCatalogueByItsHostOnly(): void {
		$this->userSession->method('getUser')->willReturn($this->mockUser('alice'));
		$this->request->method('getParam')->willReturn(null);
		$appConfig = $this->createMock(\OCP\IAppConfig::class);
		$appConfig->method('getValueString')->with('buildiq', 'registry_url', '')->willReturn('https://store.example.nl/x?token=y');
		$this->storeService->method('search')->willReturnOnConsecutiveCalls(
			['outcome' => GenericStoreService::OUTCOME_OK, 'cards' => []],
			['outcome' => GenericStoreService::OUTCOME_NOT_CONFIGURED, 'cards' => []],
			$this->throwException(new \RuntimeException('timeout talking to https://store.example.nl/x?token=y'))
		);
		$controller = new StoreController(
			request: $this->request,
			logger: $this->logger,
			userSession: $this->userSession,
			store: new StoreClient(storeService: $this->storeService, actionAuthorizer: $this->actionAuthorizer),
			appsController: $this->appsController,
			catalogue: new StoreCatalogue(appConfig: $appConfig)
		);

		$ok = $controller->search()->getData();
		$notConfigured = $controller->search()->getData();
		$unreachable = $controller->search()->getData();

		self::assertSame('store.example.nl', $ok['source']);
		self::assertArrayNotHasKey('source', $notConfigured);
		self::assertSame(['outcome' => GenericStoreService::OUTCOME_UNREACHABLE, 'cards' => [], 'source' => 'store.example.nl'], $unreachable);
		self::assertStringNotContainsString('token', json_encode([$ok, $unreachable]));
	}//end testTheSearchNamesTheCatalogueByItsHostOnly()

}//end class
