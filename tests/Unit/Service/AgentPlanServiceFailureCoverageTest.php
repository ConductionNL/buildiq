<?php

/**
 * Coverage tests for AgentPlanService: store failures, lookup failures and organisation scope.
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
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Kernel\Contracts\PermissionResolverInterface;
use OCA\Buildiq\Service\AgentPlanService;
use OCA\Buildiq\Service\AgentPlanSteps;
use OCA\Buildiq\Service\AgentPlanStore;
use OCA\Buildiq\Service\AppOrganisationGuard;
use OCA\Buildiq\Support\SlugSearch;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCP\IUser;
use OCP\Security\ICrypto;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Pins the refusals AgentPlanService returns when its store cannot save, when the
 * app lookup throws, and when the app is scoped to another organisation.
 */
#[CoversClass(AgentPlanService::class)]
#[UsesClass(AgentPlanSteps::class)]
#[UsesClass(AgentPlanStore::class)]
#[UsesClass(AppOrganisationGuard::class)]
#[UsesClass(SlugSearch::class)]
class AgentPlanServiceFailureCoverageTest extends TestCase {

	private const PLAN_ID = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';

	/**
	 * The store double.
	 *
	 * @var AgentPlanStore&MockObject
	 */
	private AgentPlanStore&MockObject $store;

	/**
	 * The object service double, for the app lookup.
	 *
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface&MockObject $objects;

	/**
	 * The role matcher double.
	 *
	 * @var PermissionResolverInterface&MockObject
	 */
	private PermissionResolverInterface&MockObject $resolver;

	/**
	 * The logger double.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * Fresh doubles per test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->store = $this->createMock(AgentPlanStore::class);
		$this->objects = $this->createMock(ObjectServiceInterface::class);
		$this->resolver = $this->createMock(PermissionResolverInterface::class);
		$this->resolver->method('resolveUserGroups')->willReturn([]);
		$this->logger = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * A plan the store cannot save is refused with plan_store_failed.
	 *
	 * @return void
	 */
	public function testSubmitReportsAStoreFailure(): void {
		$this->store->expects(self::once())->method('put')->willReturn(null);

		$result = $this->service()->submit(
			appSlug: 'my-app',
			steps: [['tool' => 'buildiq.upsertPage', 'arguments' => ['appSlug' => 'my-app', 'pageId' => 'p']]],
			userId: 'alice'
		);

		self::assertSame(['isError' => true, 'error' => 'plan_store_failed', 'message' => 'The plan could not be stored.'], $result);
	}//end testSubmitReportsAStoreFailure()

	/**
	 * A decision the store cannot save is refused with plan_store_failed.
	 *
	 * @return void
	 */
	public function testDecideReportsAStoreFailure(): void {
		$this->store->method('load')->willReturn(['uuid' => self::PLAN_ID, 'data' => $this->plan(status: 'pending')]);
		$this->store->expects(self::once())->method('put')
			->with(self::callback(static fn (array $data): bool => $data['status'] === 'rejected' && $data['decidedBy'] === 'alice'), self::PLAN_ID)
			->willReturn(null);
		$this->appsAre([['slug' => 'my-app', 'permissions' => ['owners' => ['user:alice']]]]);
		$this->resolver->method('matchesCaller')->willReturn(true);

		$result = $this->service()->decide(planId: self::PLAN_ID, approve: false, caller: $this->user(uid: 'alice'));

		self::assertSame(['isError' => true, 'error' => 'plan_store_failed', 'message' => 'The plan could not be updated.'], $result);
	}//end testDecideReportsAStoreFailure()

	/**
	 * show() of a plan that does not exist answers not_found.
	 *
	 * @return void
	 */
	public function testShowOfAMissingPlanIsNotFound(): void {
		$this->store->method('load')->willReturn(null);

		$result = $this->service()->show(planId: self::PLAN_ID, caller: $this->user(uid: 'alice'));

		self::assertSame(['isError' => true, 'error' => 'not_found', 'message' => 'No such plan.'], $result);
	}//end testShowOfAMissingPlanIsNotFound()

	/**
	 * A used step the store cannot record is refused with plan_store_failed.
	 *
	 * @return void
	 */
	public function testAuthorizeStepReportsAStoreFailure(): void {
		$approved = $this->approvedPlanData();
		$this->store = $this->createMock(AgentPlanStore::class);
		$this->store->method('load')->willReturn(['uuid' => self::PLAN_ID, 'data' => $approved]);
		$this->store->expects(self::once())->method('put')
			->with(self::callback(static fn (array $data): bool => $data['usedSteps'] === [0]), self::PLAN_ID)
			->willReturn(null);

		$result = $this->service()->authorizeStep(
			planId: self::PLAN_ID,
			toolId: 'buildiq.upsertPage',
			arguments: ['appSlug' => 'my-app', 'pageId' => 'overview', 'planId' => self::PLAN_ID],
			userId: 'alice'
		);

		self::assertSame(['isError' => true, 'error' => 'plan_store_failed', 'message' => 'The plan could not be updated.'], $result);
	}//end testAuthorizeStepReportsAStoreFailure()

	/**
	 * When the app lookup throws, the caller may not decide and a warning is logged.
	 *
	 * @return void
	 */
	public function testALookupFailureForbidsTheDecision(): void {
		$this->store->method('load')->willReturn(['uuid' => self::PLAN_ID, 'data' => $this->plan(status: 'pending')]);
		$this->store->expects(self::never())->method('put');
		$this->objects->method('searchObjectsBySlug')->willThrowException(new RuntimeException('db down'));
		$this->logger->expects(self::once())->method('warning')
			->with('Buildiq: resolving the app of an agent plan failed: db down');

		$result = $this->service()->decide(planId: self::PLAN_ID, approve: true, caller: $this->user(uid: 'alice'));

		self::assertSame('forbidden', $result['error']);
	}//end testALookupFailureForbidsTheDecision()

	/**
	 * An app scoped to an organisation is hidden without a guard, and with a guard that says no.
	 *
	 * @return void
	 */
	public function testAnAppOfAnotherOrganisationCannotBeDecided(): void {
		$this->store->method('load')->willReturn(['uuid' => self::PLAN_ID, 'data' => $this->plan(status: 'pending')]);
		$this->store->expects(self::never())->method('put');
		$this->appsAre([['slug' => 'my-app', 'organisationScope' => 'org-b', 'permissions' => ['owners' => ['user:alice']]]]);
		$this->resolver->expects(self::never())->method('matchesCaller');

		self::assertSame('forbidden', $this->service()->decide(planId: self::PLAN_ID, approve: true, caller: $this->user(uid: 'alice'))['error']);

		$guard = $this->createMock(AppOrganisationGuard::class);
		$guard->expects(self::once())->method('canSee')->willReturn(false);
		self::assertSame('forbidden', $this->service(guard: $guard)->show(planId: self::PLAN_ID, caller: $this->user(uid: 'alice'))['error']);
	}//end testAnAppOfAnotherOrganisationCannotBeDecided()

	/**
	 * A scoped app the guard lets the caller see goes on to the role check.
	 *
	 * @return void
	 */
	public function testAScopedAppVisibleToTheCallerUsesTheRoleCheck(): void {
		$this->store->method('load')->willReturn(['uuid' => self::PLAN_ID, 'data' => $this->plan(status: 'approved')]);
		$this->appsAre([['slug' => 'my-app', 'organisationScope' => 'org-a', 'permissions' => ['owners' => ['user:alice']]]]);
		$guard = $this->createMock(AppOrganisationGuard::class);
		$guard->method('canSee')->willReturn(true);
		$this->resolver->expects(self::once())->method('matchesCaller')->willReturn(true);

		$shown = $this->service(guard: $guard)->show(planId: self::PLAN_ID, caller: $this->user(uid: 'alice'));

		self::assertSame(self::PLAN_ID, $shown['planId']);
	}//end testAScopedAppVisibleToTheCallerUsesTheRoleCheck()

	/**
	 * An app whose permissions are not a map lets nobody decide.
	 *
	 * @return void
	 */
	public function testAppPermissionsThatAreNotAMapForbid(): void {
		$this->store->method('load')->willReturn(['uuid' => self::PLAN_ID, 'data' => $this->plan(status: 'pending')]);
		$this->appsAre([['slug' => 'my-app', 'permissions' => 'owners']]);
		$this->resolver->expects(self::never())->method('matchesCaller');

		self::assertSame('forbidden', $this->service()->show(planId: self::PLAN_ID, caller: $this->user(uid: 'alice'))['error']);
	}//end testAppPermissionsThatAreNotAMapForbid()

	/**
	 * The data of a plan approved by alice, signed by the service itself.
	 *
	 * @return array<string,mixed>
	 */
	private function approvedPlanData(): array {
		$saved = null;
		$store = $this->createMock(AgentPlanStore::class);
		$store->method('load')->willReturn(['uuid' => self::PLAN_ID, 'data' => $this->plan(status: 'pending')]);
		$store->method('put')->willReturnCallback(
			static function (array $object) use (&$saved): string {
				$saved = $object;
				return self::PLAN_ID;
			}
		);
		$this->appsAre([['slug' => 'my-app', 'permissions' => ['owners' => ['user:alice']]]]);
		$this->resolver->method('matchesCaller')->willReturn(true);
		$this->store = $store;
		$this->service()->decide(planId: self::PLAN_ID, approve: true, caller: $this->user(uid: 'alice'));
		self::assertSame('approved', $saved['status']);
		return $saved;
	}//end approvedPlanData()

	/**
	 * Let the slug search return these apps.
	 *
	 * @param array<int,array<string,mixed>> $apps The apps.
	 *
	 * @return void
	 */
	private function appsAre(array $apps): void {
		$this->objects->method('searchObjectsBySlug')->willReturn($apps);
	}//end appsAre()

	/**
	 * A plan in a given status with one upsertPage step.
	 *
	 * @param string $status The status.
	 *
	 * @return array<string,mixed>
	 */
	private function plan(string $status): array {
		return [
			'appSlug' => 'my-app',
			'steps' => [['tool' => 'buildiq.upsertPage', 'arguments' => ['appSlug' => 'my-app', 'pageId' => 'overview']]],
			'status' => $status,
			'submittedBy' => 'alice',
			'usedSteps' => [],
		];
	}//end plan()

	/**
	 * A user double.
	 *
	 * @param string $uid The UID.
	 *
	 * @return IUser
	 */
	private function user(string $uid): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		return $user;
	}//end user()

	/**
	 * The service over the doubles.
	 *
	 * @param AppOrganisationGuard|null $guard The organisation guard, if any.
	 *
	 * @return AgentPlanService
	 */
	private function service(?AppOrganisationGuard $guard=null): AgentPlanService {
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('calculateHMAC')->willReturnCallback(static fn (string $message): string => hash_hmac('sha256', $message, 'secret', true));

		return new AgentPlanService(
			store: $this->store,
			objectService: $this->objects,
			permissionResolver: $this->resolver,
			crypto: $crypto,
			logger: $this->logger,
			organisationGuard: $guard
		);
	}//end service()
}//end class
