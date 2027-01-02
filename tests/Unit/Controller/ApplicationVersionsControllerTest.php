<?php

/**
 * Unit tests for ApplicationVersionsController::release (spec
 * version-lifecycle-and-switcher / application-versions REQ-OBV-110).
 *
 * Covers the owner-only-no-admin-bypass authorisation on the release endpoint:
 *  - unauthenticated caller → 401
 *  - authenticated non-owner → 403 (admin power does NOT auto-grant release)
 *  - owner → 200, delegating to ApplicationVersionService::releaseVersion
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

use OCA\Buildiq\Controller\ApplicationVersionsController;
use OCA\Buildiq\Service\CallerGroups;
use OCA\Buildiq\Service\PageCodePolicy;
use OCA\Buildiq\Service\RegisterSchemaIds;
use OCA\Buildiq\Exception\ReleaseOverrideRefusedException;
use OCA\Buildiq\Exception\ReleaseTestsFailedException;
use OCA\Buildiq\Service\ApplicationVersionService;
use OCA\Buildiq\Support\ReleaseOverride;
use OCA\Buildiq\Support\ReleaseRequest;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for ApplicationVersionsController::release.
 */
class ApplicationVersionsControllerTest extends TestCase {
	/**
	 * @var IRequest&MockObject
	 */
	private IRequest&MockObject $request;

	/**
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface&MockObject $objectService;

	/**
	 * @var RegisterMapper&MockObject
	 */
	private RegisterMapper&MockObject $registerMapper;

	/**
	 * @var SchemaMapper&MockObject
	 */
	private SchemaMapper&MockObject $schemaMapper;

	/**
	 * @var IUserSession&MockObject
	 */
	private IUserSession&MockObject $userSession;

	/**
	 * @var IGroupManager&MockObject
	 */
	private IGroupManager&MockObject $groupManager;

	/**
	 * @var ApplicationVersionService&MockObject
	 */
	private ApplicationVersionService&MockObject $versionService;

	/**
	 * Controller under test.
	 */
	private ApplicationVersionsController $controller;

	/**
	 * Set up shared mocks + the SUT.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->request = $this->createMock(IRequest::class);
		$this->objectService = $this->createMock(ObjectServiceInterface::class);
		$this->registerMapper = $this->createMock(RegisterMapper::class);
		$this->schemaMapper = $this->createMock(SchemaMapper::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->versionService = $this->createMock(ApplicationVersionService::class);

		// Real entities — NC Db entities expose getId() via magic __call, which
		// PHPUnit cannot mock; construct them and set the id instead.
		$register = new Register();
		$register->setId(1);
		$this->registerMapper->method('find')->willReturn($register);

		$schema = new Schema();
		$schema->setId(2);
		$this->schemaMapper->method('find')->willReturn($schema);

		$this->controller = new ApplicationVersionsController(
			request: $this->request,
			logger: $this->createMock(LoggerInterface::class),
			objectService: $this->objectService,
			ids: new RegisterSchemaIds(registerMapper: $this->registerMapper, schemaMapper: $this->schemaMapper),
			caller: new CallerGroups(userSession: $this->userSession, groupManager: $this->groupManager),
			versionService: $this->versionService,
			auditTrailMapper: null,
		);
	}//end setUp()

	/**
	 * Build an IUser mock with the given UID.
	 *
	 * @param string $uid The user id.
	 *
	 * @return IUser&MockObject
	 */
	private function mockUser(string $uid): IUser&MockObject {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		return $user;
	}//end mockUser()

	/**
	 * Unauthenticated caller → 401.
	 *
	 * @return void
	 */
	public function testReleaseUnauthenticatedReturns401(): void {
		$this->userSession->method('getUser')->willReturn(null);

		$response = $this->controller->release('test23', 'draft-1');
		self::assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
	}//end testReleaseUnauthenticatedReturns401()

	/**
	 * Authenticated non-owner → 403; releaseVersion is never invoked.
	 *
	 * @return void
	 */
	public function testReleaseNonOwnerReturns403(): void {
		$this->userSession->method('getUser')->willReturn($this->mockUser('bob'));
		$this->groupManager->method('getUserGroups')->willReturn([]);

		// loadApplication → the app, owned by admin (not bob).
		$this->objectService->method('searchObjects')->willReturn(
			[['id' => 'app-uuid', 'slug' => 'test23', 'permissions' => ['owners' => ['user:admin']]]]
		);

		$this->versionService->expects(self::never())->method('releaseVersion');

		$response = $this->controller->release('test23', 'draft-1');
		self::assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}//end testReleaseNonOwnerReturns403()

	/**
	 * Owner → 200, delegating to ApplicationVersionService::releaseVersion.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-versions/spec.md#scenario-owner-releases-a-draft-to-production
	 */
	public function testReleaseOwnerReturns200(): void {
		$this->userSession->method('getUser')->willReturn($this->mockUser('admin'));
		$this->groupManager->method('getUserGroups')->willReturn([]);

		$app = ['id' => 'app-uuid', 'slug' => 'test23', 'permissions' => ['owners' => ['user:admin']]];
		$version = ['id' => 'v-uuid', 'slug' => 'draft-1', 'application' => 'app-uuid', 'status' => 'draft'];

		// loadApplication queries with a `slug` filter; findVersionRowBySlug does not.
		$this->objectService->method('searchObjects')->willReturnCallback(
			static function (array $query) use ($app, $version): array {
				return isset($query['slug']) ? [$app] : [$version];
			}
		);

		$this->versionService->expects(self::once())
			->method('releaseVersion')
			->with('app-uuid', 'v-uuid')
			->willReturn(['productionVersion' => 'v-uuid', 'published' => 'v-uuid', 'archived' => null]);

		$response = $this->controller->release('test23', 'draft-1');
		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertSame('v-uuid', $response->getData()['productionVersion']);
	}//end testReleaseOwnerReturns200()

	/**
	 * The release passes the caller as publishedBy and the request's notes on,
	 * and ignores notes that are not a string (REQ-OBR-008a).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/openbuild-runtime/spec.md#scenario-history-panel-renders-snapshots
	 */
	public function testReleaseStampsTheCallerAndTheNotes(): void {
		$this->userSession->method('getUser')->willReturn($this->mockUser('admin'));
		$this->groupManager->method('getUserGroups')->willReturn([]);

		$app = ['id' => 'app-uuid', 'slug' => 'test23', 'permissions' => ['owners' => ['user:admin']]];
		$version = ['id' => 'v-uuid', 'slug' => 'draft-1', 'application' => 'app-uuid', 'status' => 'draft'];
		$this->objectService->method('searchObjects')->willReturnCallback(
			static function (array $query) use ($app, $version): array {
				return isset($query['slug']) ? [$app] : [$version];
			}
		);

		$notes = 'Adds the intake form';
		$this->request->method('getParam')->willReturnCallback(
			static function (string $key) use (&$notes) {
				return $key === 'notes' ? $notes : null;
			}
		);

		$calls = [];
		$this->versionService->expects(self::exactly(2))
			->method('releaseVersion')
			->willReturnCallback(
				static function (...$args) use (&$calls): array {
					$calls[] = $args;
					return ['productionVersion' => 'v-uuid', 'published' => 'v-uuid', 'archived' => null];
				}
			);

		self::assertSame(Http::STATUS_OK, $this->controller->release('test23', 'draft-1')->getStatus());
		$notes = ['not', 'a', 'string'];
		$this->controller->release('test23', 'draft-1');

		self::assertSame('admin', $calls[0][2]->publishedBy);
		self::assertSame('Adds the intake form', $calls[0][2]->notes);
		self::assertNull($calls[1][2]->notes);
	}//end testReleaseStampsTheCallerAndTheNotes()

	/**
	 * A failing test suite answers 422 with the stored run, so the release
	 * dialog can list the failed checks (lifecycle-release-test-gate REQ-BQRT-004).
	 *
	 * @return void
	 */
	public function testReleaseWithFailingTestsReturns422WithTheReport(): void {
		$this->wireOwnerRelease();
		$run = ['id' => 'run-1', 'failed' => 1, 'report' => [['kind' => 'structure', 'name' => 'permits: column kvkNumber', 'outcome' => 'failed', 'message' => 'No such property.']]];
		$this->versionService->method('releaseVersion')->willThrowException(new ReleaseTestsFailedException(run: $run));

		$response = $this->controller->release('test23', 'draft-1');

		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		self::assertSame('release_tests_failed', $response->getData()['error']);
		self::assertSame($run, $response->getData()['testRun']);
	}//end testReleaseWithFailingTestsReturns422WithTheReport()

	/**
	 * The owner's "release anyway" reaches the service as an owner's override
	 * with the reason from the body.
	 *
	 * @return void
	 */
	public function testReleaseHandsTheOwnersOverrideToTheService(): void {
		$this->wireOwnerRelease();
		$this->request->method('getParam')->willReturnCallback(
			static fn (string $key, mixed $default = null): mixed => ($key === 'override' ? ['reason' => 'Column removed on purpose'] : $default)
		);

		$this->versionService->expects(self::once())
			->method('releaseVersion')
			->with(
				'app-uuid',
				'v-uuid',
				self::callback(
					static fn (?ReleaseRequest $request): bool => $request?->override !== null
						&& $request->override->reason === 'Column removed on purpose'
						&& $request->override->userId === 'admin'
						&& $request->override->byOwner === true
				)
			)
			->willReturn(['productionVersion' => 'v-uuid', 'published' => 'v-uuid', 'archived' => null]);

		$response = $this->controller->release('test23', 'draft-1');
		self::assertSame(Http::STATUS_OK, $response->getStatus());
	}//end testReleaseHandsTheOwnersOverrideToTheService()

	/**
	 * An override without a reason answers 400 with the refusal's code.
	 *
	 * @return void
	 */
	public function testReleaseOverrideWithoutAReasonReturns400(): void {
		$this->wireOwnerRelease();
		$this->versionService->method('releaseVersion')->willThrowException(
			new ReleaseOverrideRefusedException(errorCode: ReleaseOverrideRefusedException::REASON_REQUIRED, message: 'Releasing past failing tests needs a reason.')
		);

		$response = $this->controller->release('test23', 'draft-1');

		self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		self::assertSame('release_override_reason_required', $response->getData()['error']);
	}//end testReleaseOverrideWithoutAReasonReturns400()

	/**
	 * Wire `admin` as the owner of `test23`, with version `draft-1`.
	 *
	 * @return void
	 */
	private function wireOwnerRelease(): void {
		$this->userSession->method('getUser')->willReturn($this->mockUser('admin'));
		$this->groupManager->method('getUserGroups')->willReturn([]);

		$app = ['id' => 'app-uuid', 'slug' => 'test23', 'permissions' => ['owners' => ['user:admin']]];
		$version = ['id' => 'v-uuid', 'slug' => 'draft-1', 'application' => 'app-uuid', 'status' => 'draft'];
		$this->objectService->method('searchObjects')->willReturnCallback(
			static fn (array $query): array => (isset($query['slug']) === true ? [$app] : [$version])
		);
	}//end wireOwnerRelease()

	/**
	 * An absent OpenRegister register must be TRANSLATED, not propagated.
	 *
	 * `RegisterMapper::find()` throws DoesNotExistException when the register
	 * is missing — it does not return null. `release()` calls
	 * `loadApplication()` OUTSIDE any try/catch, so before the translation was
	 * added the exception escaped the controller entirely and Nextcloud's
	 * dispatcher turned it into a framework 500 with a stack trace on a
	 * `#[NoAdminRequired]` endpoint.
	 *
	 * This test fails (by raising) against that older behaviour, which is what
	 * makes it a regression test rather than a restatement.
	 *
	 * @return void
	 */
	public function testReleaseTranslatesMissingRegisterInsteadOfThrowing(): void {
		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->method('find')->willThrowException(
			new DoesNotExistException('register buildiq not found')
		);

		$controller = new ApplicationVersionsController(
			request: $this->request,
			logger: $this->createMock(LoggerInterface::class),
			objectService: $this->objectService,
			ids: new RegisterSchemaIds(registerMapper: $registerMapper, schemaMapper: $this->schemaMapper),
			caller: new CallerGroups(userSession: $this->userSession, groupManager: $this->groupManager),
			versionService: $this->versionService,
			auditTrailMapper: null,
		);

		$this->userSession->method('getUser')->willReturn($this->mockUser('admin'));

		$response = $controller->release('test23', 'draft-1');

		self::assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		self::assertSame('not_found', $response->getData()['error']);
	}//end testReleaseTranslatesMissingRegisterInsteadOfThrowing()

	/**
	 * The same translation on the read path: `show()` also calls its lookup
	 * helper outside a try/catch, so an absent SCHEMA must come back as a 404
	 * rather than escaping.
	 *
	 * @return void
	 */
	public function testShowTranslatesMissingSchemaInsteadOfThrowing(): void {
		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('find')->willThrowException(
			new DoesNotExistException('schema application-version not found')
		);

		$controller = new ApplicationVersionsController(
			request: $this->request,
			logger: $this->createMock(LoggerInterface::class),
			objectService: $this->objectService,
			ids: new RegisterSchemaIds(registerMapper: $this->registerMapper, schemaMapper: $schemaMapper),
			caller: new CallerGroups(userSession: $this->userSession, groupManager: $this->groupManager),
			versionService: $this->versionService,
			auditTrailMapper: null,
		);

		$this->userSession->method('getUser')->willReturn($this->mockUser('admin'));
		$this->groupManager->method('getUserGroups')->willReturn([]);
		$this->objectService->method('searchObjects')->willReturn(
			[['id' => 'app-uuid', 'slug' => 'test23', 'permissions' => ['owners' => ['user:admin']]]]
		);

		$response = $controller->show('test23', 'draft-1');

		self::assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}//end testShowTranslatesMissingSchemaInsteadOfThrowing()
}//end class
