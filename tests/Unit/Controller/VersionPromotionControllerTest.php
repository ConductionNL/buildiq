<?php

/**
 * Unit tests for VersionPromotionController (spec buildiq-version-promotion).
 *
 * Exercises the endpoint contract: 200/422/400/409/403/500 mapping and the
 * IDOR-safe parent-uuid back-reference check (spec REQ-OBVP-007).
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

use OCA\Buildiq\Controller\VersionPromotionController;
use OCA\Buildiq\Exception\InvalidStrategyException;
use OCA\Buildiq\Exception\NoPromoteTargetException;
use OCA\Buildiq\Exception\PromotionFailedException;
use OCA\Buildiq\Exception\ReleaseOverrideRefusedException;
use OCA\Buildiq\Exception\ReleaseTestsFailedException;
use OCA\Buildiq\Exception\VersionLockedException;
use OCA\Buildiq\Service\PermissionResolver;
use OCA\Buildiq\Service\PromotionAccess;
use OCA\Buildiq\Service\PromotionFailureResponder;
use OCA\Buildiq\Service\VersionPromotionService;
use OCA\Buildiq\Support\ReleaseOverride;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\AppFramework\Http;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for VersionPromotionController.
 */
class VersionPromotionControllerTest extends TestCase {
	/**
	 * @var IRequest&MockObject
	 */
	private IRequest&MockObject $request;

	/**
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface&MockObject $objectService;

	/**
	 * @var IUserSession&MockObject
	 */
	private IUserSession&MockObject $userSession;

	/**
	 * @var VersionPromotionService&MockObject
	 */
	private VersionPromotionService&MockObject $promotionService;

	/**
	 * Controller under test.
	 */
	private VersionPromotionController $controller;

	/**
	 * Set up shared mocks + SUT.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->request = $this->createMock(IRequest::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->objectService = $this->createMock(ObjectServiceInterface::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->promotionService = $this->createMock(VersionPromotionService::class);

		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('getUserGroups')->willReturn([]);
		$permissionResolver = new PermissionResolver($groupManager, $this->createMock(LoggerInterface::class));

		$this->controller = new VersionPromotionController(
			request: $this->request,
			userSession: $this->userSession,
			promotionService: $this->promotionService,
			access: new PromotionAccess(
				logger: $this->logger,
				objectService: $this->objectService,
				permissionResolver: $permissionResolver
			),
			failures: new PromotionFailureResponder(logger: $this->logger),
		);
	}//end setUp()

	/**
	 * 401 when no session.
	 *
	 * @return void
	 */
	public function testReturns401WhenUnauthenticated(): void {
		$this->userSession->method('getUser')->willReturn(null);

		$response = $this->controller->promote(appUuid: 'u-app', versionUuid: 'u-ver');
		self::assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
	}//end testReturns401WhenUnauthenticated()

	/**
	 * 404 when Application is missing.
	 *
	 * @return void
	 */
	public function testReturns404WhenApplicationMissing(): void {
		$this->wireUser(uid: 'alice');
		$this->objectService->method('find')->willReturn(null);

		$response = $this->controller->promote(appUuid: 'u-app', versionUuid: 'u-ver');
		self::assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}//end testReturns404WhenApplicationMissing()

	/**
	 * 404 when source's `application` does not match URL appUuid (IDOR guard).
	 *
	 * @return void
	 */
	public function testReturns404OnApplicationMismatch(): void {
		$this->wireUser(uid: 'alice');

		$appEntity = $this->buildEntity(payload: ['id' => 'u-app', 'permissions' => ['owners' => ['user:alice']]]);
		$sourceEntity = $this->buildEntity(payload: ['id' => 'u-ver', 'application' => 'u-other-app']);

		$this->objectService
			->method('find')
			->willReturnOnConsecutiveCalls($appEntity, $sourceEntity);

		$response = $this->controller->promote(appUuid: 'u-app', versionUuid: 'u-ver');
		self::assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}//end testReturns404OnApplicationMismatch()

	/**
	 * 403 for a viewer.
	 *
	 * @return void
	 */
	public function testReturns403ForViewer(): void {
		$this->wireUser(uid: 'viewer-bob');

		$appEntity = $this->buildEntity(payload: [
			'id' => 'u-app',
			'slug' => 'hello',
			'permissions' => [
				'owners' => ['user:alice'],
				'editors' => [],
				'viewers' => ['user:viewer-bob'],
			],
		]);
		$sourceEntity = $this->buildEntity(payload: ['id' => 'u-ver', 'application' => 'u-app']);

		$this->objectService
			->method('find')
			->willReturnOnConsecutiveCalls($appEntity, $sourceEntity);

		$response = $this->controller->promote(appUuid: 'u-app', versionUuid: 'u-ver');
		self::assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}//end testReturns403ForViewer()

	/**
	 * 403 for a user who has no role at all on the Application (REQ-OBVP-007 task 7.5).
	 *
	 * Distinct from viewer-403 (a viewer holds a role; promote still requires
	 * editor or owner) and admin-403 (admin bypass is deliberately disabled):
	 * here the caller is a plain authenticated user with NO entry in any of
	 * the three permission buckets.
	 *
	 * @return void
	 */
	public function testReturns403ForNonMember(): void {
		$this->wireUser(uid: 'eve-outsider');

		$appEntity = $this->buildEntity(payload: [
			'id' => 'u-app',
			'slug' => 'hello',
			'permissions' => [
				'owners' => ['user:alice'],
				'editors' => ['user:bob'],
				'viewers' => [],
			],
		]);
		$sourceEntity = $this->buildEntity(payload: ['id' => 'u-ver', 'application' => 'u-app']);

		$this->objectService
			->method('find')
			->willReturnOnConsecutiveCalls($appEntity, $sourceEntity);

		$response = $this->controller->promote(appUuid: 'u-app', versionUuid: 'u-ver');
		self::assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}//end testReturns403ForNonMember()

	/**
	 * 403 for a Nextcloud admin who is NOT in owners/editors (deliberate
	 * constraint per spec REQ-OBVP-007).
	 *
	 * @return void
	 */
	public function testReturns403ForNcAdminWithoutPerAppRole(): void {
		$this->wireUser(uid: 'admin');

		$appEntity = $this->buildEntity(payload: [
			'id' => 'u-app',
			'slug' => 'hello',
			'permissions' => [
				'owners' => ['user:alice'],
				'editors' => ['user:bob'],
			],
		]);
		$sourceEntity = $this->buildEntity(payload: ['id' => 'u-ver', 'application' => 'u-app']);

		$this->objectService
			->method('find')
			->willReturnOnConsecutiveCalls($appEntity, $sourceEntity);

		$response = $this->controller->promote(appUuid: 'u-app', versionUuid: 'u-ver');
		self::assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}//end testReturns403ForNcAdminWithoutPerAppRole()

	/**
	 * 422 on NoPromoteTargetException.
	 *
	 * @return void
	 */
	public function testReturns422OnNoPromoteTarget(): void {
		$this->wirePromoteCall(uid: 'alice');

		$this->promotionService
			->method('promote')
			->willThrowException(new NoPromoteTargetException());

		$response = $this->controller->promote(appUuid: 'u-app', versionUuid: 'u-ver');
		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		self::assertSame('no_promote_target', $response->getData()['error']);
	}//end testReturns422OnNoPromoteTarget()

	/**
	 * 400 on InvalidStrategyException.
	 *
	 * @return void
	 */
	public function testReturns400OnInvalidStrategy(): void {
		$this->wirePromoteCall(uid: 'alice');

		$this->promotionService
			->method('promote')
			->willThrowException(new InvalidStrategyException());

		$response = $this->controller->promote(appUuid: 'u-app', versionUuid: 'u-ver');
		self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		self::assertSame('invalid_strategy', $response->getData()['error']);
	}//end testReturns400OnInvalidStrategy()

	/**
	 * 409 on VersionLockedException with lockedBy + expiresAt forwarded.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/version-promotion/spec.md#scenario-409-returned-on-lock-contention
	 */
	public function testReturns409OnVersionLocked(): void {
		$this->wirePromoteCall(uid: 'alice');

		$this->promotionService
			->method('promote')
			->willThrowException(
				new VersionLockedException(
					lockedBy: 'bob',
					expiresAt: '2026-05-15T12:00:00Z'
				)
			);

		$response = $this->controller->promote(appUuid: 'u-app', versionUuid: 'u-ver');
		self::assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$body = $response->getData();
		self::assertSame('version_locked', $body['error']);
		self::assertSame('bob', $body['lockedBy']);
		self::assertSame('2026-05-15T12:00:00Z', $body['expiresAt']);
	}//end testReturns409OnVersionLocked()

	/**
	 * 500 on PromotionFailedException with strategy + message forwarded.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/version-promotion/spec.md#scenario-failure-during-data-copy-archives-the-target
	 * @spec openspec/specs/version-promotion/spec.md#scenario-ors-schema-import-failure-triggers-on-failure-flow
	 */
	public function testReturns500OnPromotionFailed(): void {
		$this->wirePromoteCall(uid: 'alice');

		$this->promotionService
			->method('promote')
			->willThrowException(
				new PromotionFailedException(
					strategy: VersionPromotionService::STRATEGY_START_WITH_SOURCE_DATA,
					message: 'OR migration boom'
				)
			);

		$response = $this->controller->promote(appUuid: 'u-app', versionUuid: 'u-ver');
		self::assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		$body = $response->getData();
		self::assertSame('promotion_failed', $body['error']);
		self::assertSame(VersionPromotionService::STRATEGY_START_WITH_SOURCE_DATA, $body['strategy']);
		self::assertSame('OR migration boom', $body['message']);
	}//end testReturns500OnPromotionFailed()

	/**
	 * 200 happy-path: owner promotes, service returns updated target.
	 *
	 * @return void
	 */
	public function testReturns200WithUpdatedTargetForOwner(): void {
		$this->wirePromoteCall(uid: 'alice');

		$updated = [
			'id' => 'u-tgt',
			'semver' => '1.5.0',
			'status' => 'published',
		];

		$this->promotionService
			->method('promote')
			->willReturn($updated);

		$response = $this->controller->promote(appUuid: 'u-app', versionUuid: 'u-ver');
		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertSame($updated, $response->getData());
	}//end testReturns200WithUpdatedTargetForOwner()

	/**
	 * 200 happy-path: editor (not owner) also succeeds.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/version-promotion/spec.md#scenario-editor-succeeds
	 */
	public function testReturns200ForEditor(): void {
		$this->wireUser(uid: 'editor-eve');

		$appEntity = $this->buildEntity(payload: [
			'id' => 'u-app',
			'slug' => 'hello',
			'permissions' => [
				'owners' => ['user:alice'],
				'editors' => ['user:editor-eve'],
			],
		]);
		$sourceEntity = $this->buildEntity(payload: ['id' => 'u-ver', 'application' => 'u-app']);

		$this->objectService
			->method('find')
			->willReturnOnConsecutiveCalls($appEntity, $sourceEntity);

		$this->request->method('getParam')->willReturn('migrate-existing-data');
		$this->promotionService
			->method('promote')
			->willReturn(['id' => 'u-tgt', 'semver' => '1.5.0', 'status' => 'published']);

		$response = $this->controller->promote(appUuid: 'u-app', versionUuid: 'u-ver');
		self::assertSame(Http::STATUS_OK, $response->getStatus());
	}//end testReturns200ForEditor()

	/**
	 * An editor who promotes a draft onto the production version is refused
	 * and nothing is promoted: releasing is an owner's (REQ-BQCV-027).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/version-lifecycle-ui/spec.md#requirement-a-change-goes-live-only-when-an-owner-releases-it-req-bqcv-027
	 */
	public function testAnEditorPromotingOntoProductionIsRefused(): void {
		$this->wireUser(uid: 'editor-eve');
		$this->objectService
			->method('find')
			->willReturnOnConsecutiveCalls(...$this->productionPromotion());
		$this->promotionService->expects($this->never())->method('promote');

		$response = $this->controller->promote(appUuid: 'u-app', versionUuid: 'u-draft');

		self::assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		self::assertSame('buildiq.rbac.owner_required', $response->getData()['error']);
	}//end testAnEditorPromotingOntoProductionIsRefused()

	/**
	 * The owner releases the same draft onto production.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/version-lifecycle-ui/spec.md#requirement-a-change-goes-live-only-when-an-owner-releases-it-req-bqcv-027
	 */
	public function testTheOwnerPromotesOntoProduction(): void {
		$this->wireUser(uid: 'alice');
		$this->objectService
			->method('find')
			->willReturnOnConsecutiveCalls(...$this->productionPromotion());
		$this->request->method('getParam')->willReturn('migrate-existing-data');
		$this->promotionService->expects($this->once())->method('promote')->willReturn(['id' => 'u-prod', 'semver' => '1.3.0']);

		$response = $this->controller->promote(appUuid: 'u-app', versionUuid: 'u-draft');

		self::assertSame(Http::STATUS_OK, $response->getStatus());
	}//end testTheOwnerPromotesOntoProduction()

	/**
	 * An app whose production version is u-prod, and a draft that promotes onto it.
	 *
	 * @return array<int,mixed> The Application and the draft, as `find` answers them.
	 */
	private function productionPromotion(): array {
		return [
			$this->buildEntity(payload: [
				'id' => 'u-app',
				'slug' => 'hello',
				'productionVersion' => 'u-prod',
				'permissions' => [
					'owners' => ['user:alice'],
					'editors' => ['user:editor-eve'],
				],
			]),
			$this->buildEntity(payload: ['id' => 'u-draft', 'application' => 'u-app', 'promotesTo' => 'u-prod']),
		];
	}//end productionPromotion()

	/**
	 * A promotion onto production whose tests fail answers 422 with the run
	 * (lifecycle-release-test-gate REQ-BQRT-004).
	 *
	 * @return void
	 */
	public function testReturns422WithTheReportWhenTheTestsFail(): void {
		$this->wirePromoteCall(uid: 'alice');
		$run = ['id' => 'run-1', 'failed' => 2, 'report' => []];
		$this->promotionService->method('promote')->willThrowException(new ReleaseTestsFailedException(run: $run));

		$response = $this->controller->promote(appUuid: 'u-app', versionUuid: 'u-ver');

		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		self::assertSame('release_tests_failed', $response->getData()['error']);
		self::assertSame($run, $response->getData()['testRun']);
	}//end testReturns422WithTheReportWhenTheTestsFail()

	/**
	 * The owner's override reaches the service as an owner's.
	 *
	 * @return void
	 */
	public function testTheOwnersOverrideIsHandedOnAsTheOwners(): void {
		$this->wireUser(uid: 'alice');
		$this->wireApplication();
		$this->wireParams(override: ['reason' => 'Hotfix']);

		$this->promotionService->expects(self::once())->method('promote')
			->with(
				self::anything(),
				'migrate-existing-data',
				self::callback(static fn (?ReleaseOverride $o): bool => $o !== null && $o->byOwner === true && $o->reason === 'Hotfix' && $o->userId === 'alice')
			)
			->willReturn(['id' => 'u-tgt']);

		$response = $this->controller->promote(appUuid: 'u-app', versionUuid: 'u-ver');
		self::assertSame(Http::STATUS_OK, $response->getStatus());
	}//end testTheOwnersOverrideIsHandedOnAsTheOwners()

	/**
	 * An editor's override is handed on as not the owner's, and its refusal answers 403.
	 *
	 * @return void
	 */
	public function testAnEditorsOverrideIsRefusedWith403(): void {
		$this->wireUser(uid: 'editor-eve');
		$this->wireApplication();
		$this->wireParams(override: ['reason' => 'Looks fine']);

		$this->promotionService->expects(self::once())->method('promote')
			->with(self::anything(), 'migrate-existing-data', self::callback(static fn (?ReleaseOverride $o): bool => $o !== null && $o->byOwner === false))
			->willThrowException(
				new ReleaseOverrideRefusedException(errorCode: ReleaseOverrideRefusedException::NOT_OWNER, message: 'Only an owner of the app may release past failing tests.')
			);

		$response = $this->controller->promote(appUuid: 'u-app', versionUuid: 'u-ver');

		self::assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		self::assertSame('release_override_not_owner', $response->getData()['error']);
	}//end testAnEditorsOverrideIsRefusedWith403()

	/**
	 * No `override` in the body hands on none.
	 *
	 * @return void
	 */
	public function testNoOverrideInTheBodyHandsOnNone(): void {
		$this->wireUser(uid: 'alice');
		$this->wireApplication();
		$this->wireParams(override: null);

		$this->promotionService->expects(self::once())->method('promote')
			->with(self::anything(), 'migrate-existing-data', null)
			->willReturn(['id' => 'u-tgt']);

		$response = $this->controller->promote(appUuid: 'u-app', versionUuid: 'u-ver');
		self::assertSame(Http::STATUS_OK, $response->getStatus());
	}//end testNoOverrideInTheBodyHandsOnNone()

	/**
	 * `u-app` owned by alice, edited by editor-eve, with source `u-ver`.
	 *
	 * @return void
	 */
	private function wireApplication(): void {
		$appEntity = $this->buildEntity(payload: [
			'id' => 'u-app',
			'slug' => 'hello',
			'permissions' => [
				'owners' => ['user:alice'],
				'editors' => ['user:editor-eve'],
			],
		]);
		$sourceEntity = $this->buildEntity(payload: ['id' => 'u-ver', 'application' => 'u-app']);

		$this->objectService->method('find')->willReturnOnConsecutiveCalls($appEntity, $sourceEntity);
	}//end wireApplication()

	/**
	 * The request body: strategy migrate-existing-data and this override.
	 *
	 * @param mixed $override The `override` parameter.
	 *
	 * @return void
	 */
	private function wireParams(mixed $override): void {
		$this->request->method('getParam')->willReturnCallback(
			static fn (string $key, mixed $default = null): mixed => match ($key) {
				'strategy' => 'migrate-existing-data',
				'override' => $override,
				default => $default,
			}
		);
	}//end wireParams()

	/**
	 * Wire a successful auth + load path with `alice` as the owner.
	 *
	 * @param string $uid Acting user UID
	 *
	 * @return void
	 */
	private function wirePromoteCall(string $uid): void {
		$this->wireUser(uid: $uid);

		$appEntity = $this->buildEntity(payload: [
			'id' => 'u-app',
			'slug' => 'hello',
			'permissions' => [
				'owners' => ['user:alice'],
				'editors' => [],
			],
		]);
		$sourceEntity = $this->buildEntity(payload: ['id' => 'u-ver', 'application' => 'u-app']);

		$this->objectService
			->method('find')
			->willReturnOnConsecutiveCalls($appEntity, $sourceEntity);

		$this->request->method('getParam')->willReturn('start-with-source-data');
	}//end wirePromoteCall()

	/**
	 * Wire a Nextcloud user with the given UID into the session mock.
	 *
	 * @param string $uid UID
	 *
	 * @return IUser&MockObject
	 */
	private function wireUser(string $uid): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$this->userSession->method('getUser')->willReturn($user);
		return $user;
	}//end wireUser()

	/**
	 * Build an ObjectEntity carrying a JSON payload.
	 *
	 * @param array<string,mixed> $payload Inner payload
	 *
	 * @return ObjectEntity
	 */
	private function buildEntity(array $payload): ObjectEntity {
		$entity = new class() extends ObjectEntity {
			/**
			 * @var array<string,mixed>
			 */
			public array $payload = [];

			/**
			 * @return array<string,mixed>
			 */
			public function jsonSerialize(): array {
				return $this->payload;
			}

			/**
			 * @return array<string,mixed>
			 */
			public function getObject(): array {
				return $this->payload;
			}
		};

		$entity->payload = $payload;
		return $entity;
	}//end buildEntity()
}//end class
