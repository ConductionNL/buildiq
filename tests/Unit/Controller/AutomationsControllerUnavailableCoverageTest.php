<?php

/**
 * AutomationsController unavailable-service coverage test.
 *
 * Without a run log the run endpoints answer 503; without the manual-run
 * service the manual endpoints answer 503; an anonymous caller is 401; an
 * unknown app is 404; a flow OpenRegister cannot start is 503; and a
 * production version recorded as a relation object still limits enabling to
 * owners.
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

use OCA\Buildiq\Controller\AutomationsController;
use OCA\Buildiq\Kernel\Contracts\AutomationCompilerServiceInterface;
use OCA\Buildiq\Kernel\Contracts\AutomationWriteServiceInterface;
use OCA\Buildiq\Kernel\Contracts\ConditionActionExecutorInterface;
use OCA\Buildiq\Service\Automation\ManualAutomationRun;
use OCA\Buildiq\Service\Automation\AutomationAccessGuard;
use OCA\Buildiq\Service\Automation\AutomationDryRun;
use OCA\Buildiq\Service\Automation\AutomationRecompiler;
use OCA\Buildiq\Service\CallerContext;
use OCA\Buildiq\Service\PermissionResolver;
use OCP\AppFramework\Http;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Covers AutomationsController's 401/404/503 answers and production-version parsing.
 */
#[CoversClass(\OCA\Buildiq\Controller\AutomationsController::class)]
#[UsesClass(\OCA\Buildiq\Service\CallerContext::class)]
#[UsesClass(\OCA\Buildiq\Service\PermissionResolver::class)]
#[UsesClass(\OCA\Buildiq\Service\AgentPlanStore::class)]
#[UsesClass(\OCA\Buildiq\Service\Automation\AutomationAccess::class)]
#[UsesClass(\OCA\Buildiq\Service\Automation\AutomationAccessGuard::class)]
#[UsesClass(\OCA\Buildiq\Service\Automation\AutomationDryRun::class)]
#[UsesClass(\OCA\Buildiq\Service\Automation\AutomationRecompiler::class)]
#[UsesClass(\OCA\Buildiq\Support\ErrorEnvelope::class)]
final class AutomationsControllerUnavailableCoverageTest extends TestCase {

	private const APPLICATION = [
		'id' => 'app-1',
		'slug' => 'permits',
		'productionVersion' => ['id' => 'v-prod', 'title' => 'Live'],
		'permissions' => ['owners' => ['user:olga'], 'editors' => ['user:eddie'], 'viewers' => ['user:clerk']],
	];

	private const AUTOMATION = [
		'id' => 'aut-1',
		'applicationSlug' => 'permits',
		'versionUuid' => 'v-prod',
		'enabled' => true,
		'trigger' => ['type' => 'manual', 'schema' => 'vergunning'],
		'provenance' => ['flowUuid' => 'flow-9'],
	];

	/**
	 * Request double.
	 *
	 * @var IRequest&MockObject
	 */
	private IRequest $request;

	/**
	 * Session double.
	 *
	 * @var IUserSession&MockObject
	 */
	private IUserSession $session;

	/**
	 * Write service double.
	 *
	 * @var AutomationWriteServiceInterface&MockObject
	 */
	private AutomationWriteServiceInterface $writes;

	/**
	 * Build the doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->request = $this->createMock(IRequest::class);
		$this->request->method('getParam')->willReturnCallback(
			static fn (string $key): mixed => ['app' => 'permits', 'object' => 'rec-42', 'schema' => 'vergunning'][$key] ?? null
		);
		$this->session = $this->createMock(IUserSession::class);
		$this->writes = $this->createMock(AutomationWriteServiceInterface::class);
		$this->writes->method('loadAutomation')->willReturnCallback(static fn (string $uuid): ?array => ($uuid === 'aut-1' ? self::AUTOMATION : null));
		$this->writes->method('loadApplication')->willReturnCallback(static fn (string $slug): ?array => ($slug === 'permits' ? self::APPLICATION : null));
	}//end setUp()

	/**
	 * The controller, with or without the manual-run service (never a run log).
	 *
	 * @param ManualAutomationRun|null $manualRuns The manual-run service.
	 *
	 * @return AutomationsController
	 */
	private function controller(?ManualAutomationRun $manualRuns=null): AutomationsController {
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('getUserGroups')->willReturn([]);
		$groups->method('isAdmin')->willReturn(false);
		$resolver = new PermissionResolver($groups, $this->createMock(LoggerInterface::class));

		$writeService = $this->writes;
		return new AutomationsController(
			request: $this->request,
			compiler: $this->createMock(AutomationCompilerServiceInterface::class),
			writeService: $writeService,
			guard: new AutomationAccessGuard(caller: new CallerContext(userSession: $this->session, groupManager: $groups, permissionResolver: $resolver), writeService: $writeService, logger: $this->createMock(LoggerInterface::class)),
			dryRunner: new AutomationDryRun(compiler: $this->createMock(AutomationCompilerServiceInterface::class), executor: $this->createMock(ConditionActionExecutorInterface::class), logger: $this->createMock(LoggerInterface::class)),
			recompiler: new AutomationRecompiler(compiler: $this->createMock(AutomationCompilerServiceInterface::class), writeService: $writeService),
			runs: null,
			manualRuns: $manualRuns
		);
	}//end controller()

	/**
	 * Sign a user in.
	 *
	 * @param string $uid The uid.
	 *
	 * @return void
	 */
	private function signIn(string $uid): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$this->session->method('getUser')->willReturn($user);
	}//end signIn()

	/**
	 * Assert an error envelope.
	 *
	 * @param int                                   $status   The status.
	 * @param string                                $code     The error code.
	 * @param \OCP\AppFramework\Http\JSONResponse   $response The response.
	 *
	 * @return void
	 */
	private function assertError(int $status, string $code, \OCP\AppFramework\Http\JSONResponse $response): void {
		$this->assertSame($status, $response->getStatus());
		$this->assertSame($code, $response->getData()['error']);
	}//end assertError()

	/**
	 * Without a run log, the run list and the summary answer 503.
	 *
	 * @return void
	 */
	public function testRunEndpointsWithoutARunLogAreUnavailable(): void {
		$this->signIn(uid: 'olga');
		$controller = $this->controller();

		$this->assertError(Http::STATUS_SERVICE_UNAVAILABLE, 'unavailable', $controller->runs(uuid: 'aut-1'));
		$this->assertError(Http::STATUS_SERVICE_UNAVAILABLE, 'unavailable', $controller->runsSummary());
	}//end testRunEndpointsWithoutARunLogAreUnavailable()

	/**
	 * Without the manual-run service, listing and running answer 503.
	 *
	 * @return void
	 */
	public function testManualEndpointsWithoutTheServiceAreUnavailable(): void {
		$this->signIn(uid: 'clerk');
		$controller = $this->controller();

		$this->assertError(Http::STATUS_SERVICE_UNAVAILABLE, 'unavailable', $controller->manual());
		$this->assertError(Http::STATUS_SERVICE_UNAVAILABLE, 'unavailable', $controller->run(uuid: 'aut-1'));
	}//end testManualEndpointsWithoutTheServiceAreUnavailable()

	/**
	 * An anonymous caller cannot list manual automations.
	 *
	 * @return void
	 */
	public function testAnAnonymousCallerCannotListManualAutomations(): void {
		$this->session->method('getUser')->willReturn(null);
		$manual = $this->createMock(ManualAutomationRun::class);
		$manual->expects($this->never())->method('listFor');

		$this->assertError(Http::STATUS_UNAUTHORIZED, 'unauthenticated', $this->controller(manualRuns: $manual)->manual());
	}//end testAnAnonymousCallerCannotListManualAutomations()

	/**
	 * Listing for an unknown app is 404.
	 *
	 * @return void
	 */
	public function testListingForAnUnknownAppIsNotFound(): void {
		$this->request = $this->createMock(IRequest::class);
		$this->request->method('getParam')->willReturnCallback(static fn (string $key): mixed => ($key === 'app' ? 'ghost' : null));
		$this->signIn(uid: 'clerk');
		$manual = $this->createMock(ManualAutomationRun::class);
		$manual->expects($this->never())->method('listFor');

		$response = $this->controller(manualRuns: $manual)->manual();

		$this->assertError(Http::STATUS_NOT_FOUND, 'not_found', $response);
		$this->assertSame('Application ghost not found', $response->getData()['detail'] ?? $response->getData()['message'] ?? null);
	}//end testListingForAnUnknownAppIsNotFound()

	/**
	 * A flow OpenRegister cannot start answers 503, after the record was checked.
	 *
	 * @return void
	 */
	public function testAFlowThatCannotStartIsUnavailable(): void {
		$this->signIn(uid: 'clerk');
		$subject = ['uuid' => 'rec-42', 'register' => 'r', 'schema' => 'vergunning'];
		$manual = $this->createMock(ManualAutomationRun::class);
		$manual->method('isRunnable')->willReturn(true);
		$manual->expects($this->once())->method('readableSubject')->with('rec-42', 'vergunning')->willReturn($subject);
		$manual->expects($this->once())->method('start')->with(self::AUTOMATION, $subject, 'clerk')->willReturn(null);

		$response = $this->controller(manualRuns: $manual)->run(uuid: 'aut-1');

		$this->assertError(Http::STATUS_SERVICE_UNAVAILABLE, 'unavailable', $response);
	}//end testAFlowThatCannotStartIsUnavailable()

	/**
	 * A production version stored as a relation object still makes enabling owner-only.
	 *
	 * @return void
	 */
	public function testAnEditorCannotEnableOnAProductionVersionGivenAsARelation(): void {
		$this->signIn(uid: 'eddie');
		$this->writes->expects($this->never())->method('compileRefusal');

		$this->assertError(Http::STATUS_FORBIDDEN, 'insufficient_permission', $this->controller()->enable(uuid: 'aut-1'));
	}//end testAnEditorCannotEnableOnAProductionVersionGivenAsARelation()
}//end class
