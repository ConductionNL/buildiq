<?php

/**
 * Unit tests for CopilotService (spec ai-copilot REQ-OBAIC-001..005).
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
 *
 * @spec openspec/changes/ai-copilot-prompt-to-app/specs/ai-copilot/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Exception\CopilotException;
use OCA\Buildiq\Mcp\BuildiqToolProvider;
use OCA\Buildiq\Service\AgentRunLogger;
use OCA\Buildiq\Service\ApplicationDeletionService;
use OCA\Buildiq\Service\Copilot\AgentKnowledgeReader;
use OCA\Buildiq\Service\Copilot\CopilotDocumentReader;
use OCA\Buildiq\Service\Copilot\CopilotPlanTools;
use OCA\Buildiq\Service\Copilot\CopilotOptionalServices;
use OCA\Buildiq\Service\Copilot\CopilotPlanValidator;
use OCA\Buildiq\Service\Copilot\CopilotPromptBuilder;
use OCA\Buildiq\Service\CopilotService;
use OCA\Buildiq\Service\PermissionResolver;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\AuditTrailMapper;
use OCA\OpenRegister\Db\AuditTrail\ObjectAuditEvent;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\ISynchronousProvider;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\TextToText;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Tests for CopilotService.
 */
class CopilotServiceTest extends TestCase {

	/**
	 * @var ContainerInterface&MockObject
	 */
	private ContainerInterface&MockObject $container;

	/**
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface&MockObject $objectService;

	/**
	 * @var IUserManager&MockObject
	 */
	private IUserManager&MockObject $userManager;

	/**
	 * @var IGroupManager&MockObject
	 */
	private IGroupManager&MockObject $groupManager;

	/**
	 * @var BuildiqToolProvider&MockObject
	 */
	private BuildiqToolProvider&MockObject $toolProvider;

	/**
	 * @var ApplicationDeletionService&MockObject
	 */
	private ApplicationDeletionService&MockObject $deletionService;

	/**
	 * @var IManager&MockObject
	 */
	private IManager&MockObject $taskManager;

	/**
	 * @var AgentRunLogger&MockObject
	 */
	private AgentRunLogger&MockObject $agentRunLogger;

	/**
	 * Set up shared mocks + the SUT.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->container = $this->createMock(ContainerInterface::class);
		$this->objectService = $this->createMock(ObjectServiceInterface::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->groupManager->method('isAdmin')->willReturn(false);
		$this->groupManager->method('getUserGroups')->willReturn([]);
		$this->toolProvider = $this->createMock(BuildiqToolProvider::class);
		$this->toolProvider->method('getToolDescriptors')->willReturn($this->descriptors());
		$this->deletionService = $this->createMock(ApplicationDeletionService::class);
		$this->taskManager = $this->createMock(IManager::class);
		$this->agentRunLogger = $this->createMock(AgentRunLogger::class);
	}//end setUp()

	/**
	 * Build the SUT with the shared mocks, real PermissionResolver + validator + prompt builder.
	 *
	 * @return CopilotService
	 */
	private function makeService(): CopilotService {
		$logger = $this->createMock(LoggerInterface::class);
		$permissionResolver = new PermissionResolver(groupManager: $this->groupManager, logger: $this->createMock(LoggerInterface::class));
		$planValidator = new CopilotPlanValidator();
		$promptBuilder = new CopilotPromptBuilder(toolProvider: $this->toolProvider);

		return new CopilotService(
			container: $this->container,
			logger: $logger,
			objectService: $this->objectService,
			userManager: $this->userManager,
			groupManager: $this->groupManager,
			permissionResolver: $permissionResolver,
			toolProvider: $this->toolProvider,
			plan: new CopilotPlanTools(planValidator: $planValidator, promptBuilder: $promptBuilder, appDeletionService: $this->deletionService, agentRunLogger: $this->agentRunLogger)
		);
	}//end makeService()

	/**
	 * Build the SUT with a caller-supplied group manager (so a test can make the
	 * actor an admin, which the shared setUp fixes to non-admin) and an optional
	 * audit-trail mapper. Used by the admin-bypass audit tests (#11-#5).
	 *
	 * @param IGroupManager $groupManager The group manager driving admin/role checks.
	 * @param AuditTrailMapper|null $auditMapper The audit-trail mapper (or null).
	 *
	 * @return CopilotService
	 */
	private function makeServiceWith(IGroupManager $groupManager, ?AuditTrailMapper $auditMapper): CopilotService {
		$permissionResolver = new PermissionResolver(groupManager: $groupManager, logger: $this->createMock(LoggerInterface::class));

		return new CopilotService(
			container: $this->container,
			logger: $this->createMock(LoggerInterface::class),
			objectService: $this->objectService,
			userManager: $this->userManager,
			groupManager: $groupManager,
			permissionResolver: $permissionResolver,
			toolProvider: $this->toolProvider,
			plan: new CopilotPlanTools(planValidator: new CopilotPlanValidator(), promptBuilder: new CopilotPromptBuilder(toolProvider: $this->toolProvider), appDeletionService: $this->deletionService, agentRunLogger: $this->agentRunLogger),
			optional: new CopilotOptionalServices(auditTrailMapper: $auditMapper)
		);
	}//end makeServiceWith()

	/**
	 * L2 / #11-#5: assertWriteRoleOnApp records an admin_bypass audit entry only
	 * for a GENUINE bypass — an admin with no owner/editor role on the app. An
	 * admin who also holds a real role is authorised, not bypassing, and must NOT
	 * produce a false compliance record.
	 *
	 * @return void
	 */
	public function testAdminBypassAuditedOnlyWhenAdminLacksRealRole(): void {
		$admin = $this->createMock(IUser::class);
		$admin->method('getUID')->willReturn('admin-user');
		$this->userManager->method('get')->with('admin-user')->willReturn($admin);

		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('isAdmin')->with('admin-user')->willReturn(true);
		$groupManager->method('getUserGroups')->willReturn([]);

		$entity = $this->createMock(ObjectEntity::class);
		$this->objectService->method('find')->willReturn($entity);

		// Genuine bypass: admin is NOT an owner/editor → audit MUST fire once.
		$genuineMapper = $this->createMock(AuditTrailMapper::class);
		$genuineMapper->expects($this->once())
			->method('recordObjectEvent')
			->with(
				$this->callback(
					callback: static fn (ObjectAuditEvent $event): bool => $event->object === $entity && $event->action === 'rbac.admin_bypass'
				)
			);

		$appBypass = ['slug' => 'my-app', 'uuid' => 'app-uuid-1', 'permissions' => ['owners' => ['user:someone-else'], 'editors' => [], 'viewers' => []]];
		$this->invokeAssertWriteRole($this->makeServiceWith($groupManager, $genuineMapper), $appBypass, 'admin-user');

		// Legitimate admin-owner: NOT a bypass → audit MUST NOT fire.
		$ownerMapper = $this->createMock(AuditTrailMapper::class);
		$ownerMapper->expects($this->never())->method('recordObjectEvent');

		$appOwner = ['slug' => 'my-app', 'uuid' => 'app-uuid-1', 'permissions' => ['owners' => ['user:admin-user'], 'editors' => [], 'viewers' => []]];
		$this->invokeAssertWriteRole($this->makeServiceWith($groupManager, $ownerMapper), $appOwner, 'admin-user');

	}//end testAdminBypassAuditedOnlyWhenAdminLacksRealRole()

	/**
	 * Reflection shim to drive the private assertWriteRoleOnApp() without the
	 * heavy public generate() path (LLM/task-manager wiring).
	 *
	 * @param CopilotService $service The service under test.
	 * @param array<string, mixed> $app The application data.
	 * @param string $userId The acting user UID.
	 *
	 * @return void
	 */
	private function invokeAssertWriteRole(CopilotService $service, array $app, string $userId): void {
		$method = new \ReflectionMethod(CopilotService::class, 'assertWriteRoleOnApp');
		$method->setAccessible(true);
		$method->invoke($service, $app, $userId);

	}//end invokeAssertWriteRole()

	/**
	 * Wire `objectService->find()` to resolve an `Agent` by id (agent-workspace).
	 *
	 * @param string $agentId The agent id/uuid.
	 * @param array<string, mixed> $agent The agent record to return (merged over sensible defaults).
	 *
	 * @return void
	 */
	private function wireAgent(string $agentId, array $agent = []): void {
		$record = array_merge(
			[
				'id' => $agentId,
				'applicationSlug' => 'tool-library',
				'name' => 'Page builder assistant',
				'instructions' => 'Be helpful.',
				'enabledTools' => ['buildiq.upsertPage'],
				'maxActionsPerRun' => 10,
			],
			$agent
		);

		$entity = $this->createMock(ObjectEntity::class);
		$entity->method('jsonSerialize')->willReturn($record);

		// `ObjectService::find()` has several interleaved optional params
		// (extend/files/register/schema/rbac/multitenancy) — CopilotService
		// calls it with named arguments, so match on the id only rather than
		// risk a brittle positional `with()` against defaulted params.
		$this->objectService->method('find')
			->willReturnCallback(
				static fn (string|int $id, mixed ...$rest): ?ObjectEntity => ((string)$id === $agentId) ? $entity : null
			);
	}//end wireAgent()

	/**
	 * Wire `userManager->get()` to resolve a uid to a real `IUser` mock —
	 * required whenever `assertWriteRoleOnApp()` is reached (any existing-app
	 * RBAC check), which every agent-scoped test wiring an EXISTING
	 * `applicationSlug` exercises.
	 *
	 * @param string $uid The uid to resolve.
	 *
	 * @return void
	 */
	private function wireCaller(string $uid): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$this->userManager->method('get')->with($uid)->willReturn($user);
	}//end wireCaller()

	/**
	 * Minimal tool catalogue mirroring the real descriptors closely enough for validation.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function descriptors(): array {
		return [
			[
				'id' => 'buildiq.createApp',
				'inputSchema' => [
					'type' => 'object',
					'properties' => [
						'slug' => ['type' => 'string', 'pattern' => '^[a-z0-9][a-z0-9-]*[a-z0-9]$', 'minLength' => 2, 'maxLength' => 48],
						'name' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 80],
					],
					'required' => ['slug', 'name'],
				],
			],
			[
				'id' => 'buildiq.upsertPage',
				'inputSchema' => [
					'type' => 'object',
					'properties' => [
						'appSlug' => ['type' => 'string'],
						'pageId' => ['type' => 'string'],
						'title' => ['type' => 'string'],
						'type' => ['type' => 'string', 'enum' => ['dashboard', 'index', 'detail', 'form']],
						'route' => ['type' => 'string'],
					],
					'required' => ['appSlug', 'pageId', 'title', 'type', 'route'],
				],
			],
			[
				'id' => 'buildiq.upsertMenuItem',
				'inputSchema' => [
					'type' => 'object',
					'properties' => [
						'appSlug' => ['type' => 'string'],
						'id' => ['type' => 'string'],
						'label' => ['type' => 'string'],
						'route' => ['type' => 'string'],
					],
					'required' => ['appSlug', 'id', 'label', 'route'],
				],
			],
			[
				'id' => 'buildiq.addWidget',
				'inputSchema' => [
					'type' => 'object',
					'properties' => [
						'appSlug' => ['type' => 'string'],
						'pageId' => ['type' => 'string'],
						'widgetType' => ['type' => 'string'],
					],
					'required' => ['appSlug', 'pageId', 'widgetType'],
				],
			],
			[
				'id' => 'buildiq.upsertSchema',
				'inputSchema' => [
					'type' => 'object',
					'properties' => [
						'appSlug' => ['type' => 'string'],
						'slug' => ['type' => 'string'],
						'title' => ['type' => 'string'],
						'properties' => ['type' => 'object'],
					],
					'required' => ['appSlug', 'slug', 'title', 'properties'],
				],
			],
		];
	}//end descriptors()

	/**
	 * Wire the container to resolve the mocked TaskProcessing manager.
	 *
	 * @return void
	 */
	private function wireTaskProcessingManager(): void {
		$this->container->method('get')
			->with('OCP\\TaskProcessing\\IManager')
			->willReturn($this->taskManager);
	}//end wireTaskProcessingManager()

	/**
	 * Wire `scheduleTask` to assign an id and `getTask` to return a completed task
	 * with the given output text.
	 *
	 * @param string $outputText The `output` text the "LLM" replies with.
	 *
	 * @return void
	 */
	private function wireSuccessfulLlmReply(string $outputText): void {
		$nextId = 1;
		$this->taskManager->method('scheduleTask')->willReturnCallback(
			function (Task $task) use (&$nextId): void {
				$task->setId($nextId++);
			}
		);

		$done = new Task(TextToText::ID, ['input' => 'x'], 'buildiq', 'alice');
		$done->setStatus(Task::STATUS_SUCCESSFUL);
		$done->setOutput(['output' => $outputText]);
		$this->taskManager->method('getTask')->willReturn($done);
	}//end wireSuccessfulLlmReply()

	// -------------------------------------------------------------------
	// health()
	// -------------------------------------------------------------------

	/**
	 * health() reports unsupported_server when the TaskProcessing manager cannot be resolved.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ai-copilot/spec.md#scenario-health-reports-503-without-a-provider
	 */
	public function testHealthReportsUnsupportedServerWhenManagerUnresolvable(): void {
		$this->container->method('get')->willThrowException(new \RuntimeException('no such service'));

		$service = $this->makeService();
		$health = $service->health();

		self::assertFalse($health['available']);
		self::assertSame('unsupported_server', $health['reason']);
	}//end testHealthReportsUnsupportedServerWhenManagerUnresolvable()

	/**
	 * health() reports no_provider when no TextToText task type is available.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ai-copilot/spec.md#scenario-health-reports-503-without-a-provider
	 */
	public function testHealthReportsNoProviderWhenTextToTextMissing(): void {
		$this->wireTaskProcessingManager();
		$this->taskManager->method('getAvailableTaskTypes')->willReturn(['some:other-type' => []]);

		$health = $this->makeService()->health();
		self::assertFalse($health['available']);
		self::assertSame('no_provider', $health['reason']);
	}//end testHealthReportsNoProviderWhenTextToTextMissing()

	/**
	 * health() reports available:true when a TextToText provider is configured.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ai-copilot/spec.md#scenario-health-reports-200-with-a-configured-provider
	 */
	public function testHealthReportsAvailableWhenProviderConfigured(): void {
		$this->wireTaskProcessingManager();
		$this->taskManager->method('getAvailableTaskTypes')->willReturn([TextToText::ID => []]);

		$health = $this->makeService()->health();
		self::assertTrue($health['available']);
	}//end testHealthReportsAvailableWhenProviderConfigured()

	// -------------------------------------------------------------------
	// plan()
	// -------------------------------------------------------------------

	/**
	 * plan() returns a validated plan on a well-formed LLM reply, and performs zero writes.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ai-copilot/spec.md#scenario-a-brief-yields-an-allow-listed-schema-valid-plan
	 */
	public function testPlanHappyPathPerformsZeroWrites(): void {
		$this->wireTaskProcessingManager();
		$this->taskManager->method('getAvailableTaskTypes')->willReturn([TextToText::ID => []]);
		$this->wireSuccessfulLlmReply(
			json_encode(
				[
					'summary' => 'A tool library',
					'steps' => [
						['tool' => 'buildiq.createApp', 'arguments' => ['slug' => 'tool-library', 'name' => 'Tool Library']],
					],
				]
			)
		);

		$this->objectService->expects(self::never())->method('saveObject');
		$this->toolProvider->expects(self::never())->method('invokeApprovedTool');

		$result = $this->makeService()->plan(brief: 'A tool library', appSlug: null, userId: 'alice');

		self::assertSame('A tool library', $result['summary']);
		self::assertCount(1, $result['steps']);
	}//end testPlanHappyPathPerformsZeroWrites()

	/**
	 * Unparsable LLM output twice in a row triggers exactly one repair retry then 422.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ai-copilot/spec.md#scenario-unparsable-output-gets-exactly-one-repair-retry
	 */
	public function testPlanRetriesExactlyOnceThenFails(): void {
		$this->wireTaskProcessingManager();
		$this->taskManager->method('getAvailableTaskTypes')->willReturn([TextToText::ID => []]);
		$this->wireSuccessfulLlmReply('not json, just prose');

		$this->taskManager->expects(self::exactly(2))->method('scheduleTask');

		$this->expectException(CopilotException::class);
		try {
			$this->makeService()->plan(brief: 'A tool library', appSlug: null, userId: 'alice');
		} catch (CopilotException $e) {
			self::assertSame('plan_invalid', $e->getErrorCode());
			self::assertSame(422, $e->getHttpStatus());
			throw $e;
		}
	}//end testPlanRetriesExactlyOnceThenFails()

	/**
	 * A synchronous provider is run INLINE (`runTask`), never handed to the
	 * background job, so the answer does not wait for the next cron run.
	 *
	 * Fails on the pre-2026-09-18 code, which always called `scheduleTask()`.
	 *
	 * @return void
	 */
	public function testPlanRunsASynchronousProviderInline(): void {
		$this->wireTaskProcessingManager();
		$this->taskManager->method('getAvailableTaskTypes')->willReturn([TextToText::ID => []]);
		$this->taskManager->method('getPreferredProvider')->willReturn($this->createMock(ISynchronousProvider::class));

		$done = new Task(TextToText::ID, ['input' => 'x'], 'buildiq', 'alice');
		$done->setStatus(Task::STATUS_SUCCESSFUL);
		$done->setOutput(
			[
				'output' => json_encode(
					[
						'summary' => 'A tool library',
						'steps' => [['tool' => 'buildiq.createApp', 'arguments' => ['slug' => 'tool-library', 'name' => 'Tool Library']]],
					]
				),
			]
		);

		$this->taskManager->expects(self::never())->method('scheduleTask');
		$this->taskManager->expects(self::once())->method('runTask')->willReturn($done);

		$result = $this->makeService()->plan(brief: 'A tool library', appSlug: null, userId: 'alice');

		self::assertSame('A tool library', $result['summary']);
	}//end testPlanRunsASynchronousProviderInline()

	/**
	 * A provider that fails (for instance because no model is configured behind
	 * it) is reported as a provider error, once, carrying the provider's own
	 * message. No repair round-trip: the model was never reached, so asking it
	 * again only doubles the wait.
	 *
	 * Fails on the pre-2026-09-18 code, which ran a second task and then
	 * answered 422 `plan_invalid` "rephrase your request".
	 *
	 * @return void
	 */
	public function testPlanReportsAProviderFailureOnceAndKeepsItsMessage(): void {
		$this->wireTaskProcessingManager();
		$this->taskManager->method('getAvailableTaskTypes')->willReturn([TextToText::ID => []]);
		$this->taskManager->method('getPreferredProvider')->willReturn($this->createMock(ISynchronousProvider::class));

		$failed = new Task(TextToText::ID, ['input' => 'x'], 'buildiq', 'alice');
		$failed->setStatus(Task::STATUS_FAILED);
		$failed->setErrorMessage('Chat provider is not configured.');

		$this->taskManager->expects(self::once())->method('runTask')->willReturn($failed);

		$this->expectException(CopilotException::class);
		try {
			$this->makeService()->plan(brief: 'A tool library', appSlug: null, userId: 'alice');
		} catch (CopilotException $e) {
			self::assertSame('provider_error', $e->getErrorCode());
			self::assertSame(502, $e->getHttpStatus());
			self::assertStringContainsString('Chat provider is not configured.', (string)($e->getContext()['providerMessage'] ?? ''));
			throw $e;
		}
	}//end testPlanReportsAProviderFailureOnceAndKeepsItsMessage()

	/**
	 * An asynchronous provider that nothing picks up: the request gives up,
	 * cancels the task it abandoned, and says a worker is missing rather than
	 * blaming the brief.
	 *
	 * The wait budget is passed in so the give-up path runs in milliseconds.
	 *
	 * @return void
	 */
	public function testAnUnpickedTaskIsGivenUpOnAndCancelled(): void {
		$scheduled = new Task(TextToText::ID, ['input' => 'x'], 'buildiq', 'alice');
		$scheduled->setId(42);
		$scheduled->setStatus(Task::STATUS_SCHEDULED);

		$this->taskManager->method('scheduleTask')->willReturnCallback(
			function (Task $task): void {
				$task->setId(42);
			}
		);
		$this->taskManager->method('getTask')->willReturn($scheduled);
		$this->taskManager->expects(self::once())->method('cancelTask')->with(42);

		$method = new \ReflectionMethod(CopilotService::class, 'runTextToTextTask');
		$method->setAccessible(true);

		$this->expectException(CopilotException::class);
		try {
			$method->invoke($this->makeService(), $this->taskManager, 'a prompt', 'alice', ['timeoutSeconds' => 0.05]);
		} catch (CopilotException $e) {
			self::assertSame('provider_error', $e->getErrorCode());
			self::assertStringContainsString('still waiting', (string)($e->getContext()['providerMessage'] ?? ''));
			throw $e;
		}
	}//end testAnUnpickedTaskIsGivenUpOnAndCancelled()

	/**
	 * A scheduled task with no id is a provider error, not a null dereference.
	 *
	 * @return void
	 */
	public function testATaskWithoutAnIdIsAProviderError(): void {
		$this->taskManager->method('scheduleTask');

		$method = new \ReflectionMethod(CopilotService::class, 'runTextToTextTask');
		$method->setAccessible(true);

		$this->expectException(CopilotException::class);
		try {
			$method->invoke($this->makeService(), $this->taskManager, 'a prompt', 'alice', ['timeoutSeconds' => 0.05]);
		} catch (CopilotException $e) {
			self::assertSame('provider_error', $e->getErrorCode());
			throw $e;
		}
	}//end testATaskWithoutAnIdIsAProviderError()

	/**
	 * A provider catalogue that cannot be read falls back to the scheduled
	 * path rather than failing the plan.
	 *
	 * @return void
	 */
	public function testAnUnreadableProviderCatalogueFallsBackToScheduling(): void {
		$this->wireTaskProcessingManager();
		$this->taskManager->method('getAvailableTaskTypes')->willReturn([TextToText::ID => []]);
		$this->taskManager->method('getPreferredProvider')->willThrowException(new \RuntimeException('catalogue unavailable'));
		$this->wireSuccessfulLlmReply(
			json_encode(
				[
					'summary' => 'A tool library',
					'steps' => [['tool' => 'buildiq.createApp', 'arguments' => ['slug' => 'tool-library', 'name' => 'Tool Library']]],
				]
			)
		);

		$this->taskManager->expects(self::never())->method('runTask');

		$result = $this->makeService()->plan(brief: 'A tool library', appSlug: null, userId: 'alice');

		self::assertSame('A tool library', $result['summary']);
	}//end testAnUnreadableProviderCatalogueFallsBackToScheduling()

	/**
	 * A plan for the version the user is editing lands on that version, even
	 * when the model leaves `versionSlug` out (the tools would otherwise
	 * default it to `development`, and the designer would show no change).
	 *
	 * Fails on the pre-2026-09-18 code, which had no version parameter.
	 *
	 * @return void
	 */
	public function testPlanSettlesEveryStepOnTheVersionBeingEdited(): void {
		$this->wireTaskProcessingManager();
		$this->taskManager->method('getAvailableTaskTypes')->willReturn([TextToText::ID => []]);
		$this->wireSuccessfulLlmReply(
			json_encode(
				[
					'summary' => 'Adds a repairs page',
					'steps' => [
						[
							'tool' => 'buildiq.upsertPage',
							'arguments' => [
								'appSlug' => 'bike-repairs',
								'pageId' => 'repairs',
								'title' => 'Repairs',
								'type' => 'index',
								'route' => '/repairs',
							],
						],
					],
				]
			)
		);

		$this->wireCaller(uid: 'alice');
		$this->objectService->method('searchObjectsBySlug')->willReturn(
			[
				['id' => 'app-1', 'slug' => 'bike-repairs', 'appType' => 'virtual', 'permissions' => ['owners' => ['user:alice']], 'manifest' => []],
			]
		);

		$result = $this->makeService()->plan(
			brief: 'Add a repairs page',
			appSlug: 'bike-repairs',
			userId: 'alice',
			options: ['agentId' => null, 'versionSlug' => 'production']
		);

		self::assertSame('production', $result['steps'][0]['arguments']['versionSlug']);
		self::assertArrayHasKey('bike-repairs@production', $result['manifests']);
	}//end testPlanSettlesEveryStepOnTheVersionBeingEdited()

	/**
	 * A version the model DID choose is left alone.
	 *
	 * @return void
	 */
	public function testPlanKeepsAVersionTheModelChose(): void {
		$this->wireTaskProcessingManager();
		$this->taskManager->method('getAvailableTaskTypes')->willReturn([TextToText::ID => []]);
		$this->wireSuccessfulLlmReply(
			json_encode(
				[
					'summary' => 'Adds a repairs page',
					'steps' => [
						[
							'tool' => 'buildiq.upsertPage',
							'arguments' => [
								'appSlug' => 'bike-repairs',
								'versionSlug' => 'development',
								'pageId' => 'repairs',
								'title' => 'Repairs',
								'type' => 'index',
								'route' => '/repairs',
							],
						],
					],
				]
			)
		);

		$this->wireCaller(uid: 'alice');
		$this->objectService->method('searchObjectsBySlug')->willReturn(
			[
				['id' => 'app-1', 'slug' => 'bike-repairs', 'appType' => 'virtual', 'permissions' => ['owners' => ['user:alice']], 'manifest' => []],
			]
		);

		$result = $this->makeService()->plan(
			brief: 'Add a repairs page to development',
			appSlug: 'bike-repairs',
			userId: 'alice',
			options: ['agentId' => null, 'versionSlug' => 'production']
		);

		self::assertSame('development', $result['steps'][0]['arguments']['versionSlug']);
	}//end testPlanKeepsAVersionTheModelChose()

	/**
	 * A step outside the allow-list is rejected with 422 plan_invalid.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ai-copilot/spec.md#scenario-a-step-outside-the-allow-list-is-rejected
	 */
	public function testPlanRejectsStepOutsideAllowList(): void {
		$this->wireTaskProcessingManager();
		$this->taskManager->method('getAvailableTaskTypes')->willReturn([TextToText::ID => []]);
		$this->wireSuccessfulLlmReply(
			json_encode(
				[
					'summary' => 'x',
					'steps' => [['tool' => 'buildiq.deleteApp', 'arguments' => []]],
				]
			)
		);

		$this->expectException(CopilotException::class);
		try {
			$this->makeService()->plan(brief: 'x', appSlug: null, userId: 'alice');
		} catch (CopilotException $e) {
			self::assertSame('plan_invalid', $e->getErrorCode());
			throw $e;
		}
	}//end testPlanRejectsStepOutsideAllowList()

	/**
	 * A hybrid target app is rejected before any LLM call is made.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ai-copilot/spec.md#scenario-a-hybrid-app-is-not-a-valid-target
	 */
	public function testPlanRejectsHybridTargetBeforeLlmCall(): void {
		$this->wireTaskProcessingManager();
		$this->taskManager->method('getAvailableTaskTypes')->willReturn([TextToText::ID => []]);
		$this->taskManager->expects(self::never())->method('scheduleTask');

		$this->objectService->method('searchObjectsBySlug')->willReturn(
			[
				['id' => 'app-1', 'slug' => 'installed-app', 'appType' => 'hybrid', 'permissions' => ['owners' => ['user:alice']]],
			]
		);

		$this->expectException(CopilotException::class);
		try {
			$this->makeService()->plan(brief: 'x', appSlug: 'installed-app', userId: 'alice');
		} catch (CopilotException $e) {
			self::assertSame('unsupported_target', $e->getErrorCode());
			self::assertSame(422, $e->getHttpStatus());
			throw $e;
		}
	}//end testPlanRejectsHybridTargetBeforeLlmCall()

	/**
	 * An unknown target app is rejected with 404 before any LLM call.
	 *
	 * @return void
	 */
	public function testPlanRejectsUnknownTargetApp(): void {
		$this->wireTaskProcessingManager();
		$this->taskManager->method('getAvailableTaskTypes')->willReturn([TextToText::ID => []]);
		$this->taskManager->expects(self::never())->method('scheduleTask');
		$this->objectService->method('searchObjectsBySlug')->willReturn([]);

		$this->expectException(CopilotException::class);
		try {
			$this->makeService()->plan(brief: 'x', appSlug: 'does-not-exist', userId: 'alice');
		} catch (CopilotException $e) {
			self::assertSame('not_found', $e->getErrorCode());
			self::assertSame(404, $e->getHttpStatus());
			throw $e;
		}
	}//end testPlanRejectsUnknownTargetApp()

	/**
	 * A viewer-only caller is denied (403) for a plan targeting an existing app.
	 *
	 * @return void
	 */
	public function testPlanDeniesViewerOnlyCaller(): void {
		$this->wireTaskProcessingManager();
		$this->taskManager->method('getAvailableTaskTypes')->willReturn([TextToText::ID => []]);
		$this->objectService->method('searchObjectsBySlug')->willReturn(
			[
				['id' => 'app-1', 'slug' => 'tool-library', 'permissions' => ['owners' => ['user:alice'], 'viewers' => ['user:bob']]],
			]
		);
		$bob = $this->createMock(IUser::class);
		$bob->method('getUID')->willReturn('bob');
		$this->userManager->method('get')->with('bob')->willReturn($bob);

		$this->expectException(CopilotException::class);
		try {
			$this->makeService()->plan(brief: 'x', appSlug: 'tool-library', userId: 'bob');
		} catch (CopilotException $e) {
			self::assertSame('forbidden', $e->getErrorCode());
			self::assertSame(403, $e->getHttpStatus());
			throw $e;
		}
	}//end testPlanDeniesViewerOnlyCaller()

	/**
	 * health() unavailable maps to a 503 CopilotException from plan().
	 *
	 * @return void
	 */
	public function testPlanThrows503WhenUnavailable(): void {
		$this->container->method('get')->willThrowException(new \RuntimeException('unavailable'));

		$this->expectException(CopilotException::class);
		try {
			$this->makeService()->plan(brief: 'x', appSlug: null, userId: 'alice');
		} catch (CopilotException $e) {
			self::assertSame(503, $e->getHttpStatus());
			throw $e;
		}
	}//end testPlanThrows503WhenUnavailable()

	/**
	 * Without a TextToText provider plan() refuses with the machine-readable `no_provider` 503 and never hands
	 * a task to Task Processing, so no request leaves the server.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/platform-properties/spec.md#scenario-no-provider-is-installed
	 */
	public function testPlanWithoutAProviderRefusesAndSchedulesNothing(): void {
		$this->wireTaskProcessingManager();
		$this->taskManager->method('getAvailableTaskTypes')->willReturn(['some:other-type' => []]);
		$this->taskManager->expects(self::never())->method('scheduleTask');
		$this->taskManager->expects(self::never())->method('runTask');

		try {
			$this->makeService()->plan(brief: 'A tool library', appSlug: null, userId: 'alice');
			self::fail('plan() must refuse when no TextToText provider is registered.');
		} catch (CopilotException $e) {
			self::assertSame(503, $e->getHttpStatus());
			self::assertSame('no_provider', $e->getErrorCode());
		}
	}//end testPlanWithoutAProviderRefusesAndSchedulesNothing()

	// -------------------------------------------------------------------
	// plan() — agent scoping (agent-workspace)
	// -------------------------------------------------------------------

	/**
	 * An agent-scoped plan step outside that agent's narrower enabledTools
	 * list is rejected — even though the tool IS in the bare eight-tool
	 * catalogue (agent-workspace spec "An agent's tool scope can never
	 * exceed the base copilot catalogue"). Also verifies exactly one
	 * AgentRun is logged with outcome `plan-rejected`.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ai-copilot/spec.md#scenario-an-agent-scoped-plan-step-outside-that-agents-narrower-list-is-rejected
	 */
	public function testPlanRejectsStepOutsideAgentsNarrowerAllowList(): void {
		$this->wireTaskProcessingManager();
		$this->taskManager->method('getAvailableTaskTypes')->willReturn([TextToText::ID => []]);
		$this->wireAgent(agentId: 'agent-1', agent: ['enabledTools' => ['buildiq.upsertPage']]);
		$this->wireCaller(uid: 'alice');
		$this->objectService->method('searchObjectsBySlug')->willReturn(
			[
				['id' => 'app-1', 'slug' => 'tool-library', 'permissions' => ['owners' => ['user:alice']]],
			]
		);
		// createApp IS in the base catalogue but NOT in this agent's enabledTools.
		$this->wireSuccessfulLlmReply(
			json_encode(
				[
					'summary' => 'x',
					'steps' => [['tool' => 'buildiq.createApp', 'arguments' => ['slug' => 'x', 'name' => 'X']]],
				]
			)
		);

		$this->agentRunLogger->expects(self::once())->method('log')
			->with(
				agent: self::callback(static fn (array $agent): bool => $agent['id'] === 'agent-1'),
				userId: 'alice',
				run: self::runLike(['prompt' => 'x', 'plan' => [], 'toolCalls' => [], 'outcome' => 'plan-rejected'])
			);

		$this->expectException(CopilotException::class);
		try {
			$this->makeService()->plan(brief: 'x', appSlug: null, userId: 'alice', options: ['agentId' => 'agent-1']);
		} catch (CopilotException $e) {
			self::assertSame('plan_invalid', $e->getErrorCode());
			throw $e;
		}
	}//end testPlanRejectsStepOutsideAgentsNarrowerAllowList()

	/**
	 * A plan whose step count exceeds the agent's `maxActionsPerRun` is
	 * rejected with 422 naming the violated cap (agent-workspace design.md
	 * Decision 4).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ai-copilot/spec.md#scenario-an-agent-scoped-plan-exceeding-maxactionsperrun-is-rejected
	 */
	public function testPlanRejectsWhenMaxActionsPerRunExceeded(): void {
		$this->wireTaskProcessingManager();
		$this->taskManager->method('getAvailableTaskTypes')->willReturn([TextToText::ID => []]);
		$this->wireAgent(agentId: 'agent-1', agent: ['enabledTools' => ['buildiq.upsertPage'], 'maxActionsPerRun' => 1]);
		$this->wireCaller(uid: 'alice');
		$this->objectService->method('searchObjectsBySlug')->willReturn(
			[
				['id' => 'app-1', 'slug' => 'tool-library', 'permissions' => ['owners' => ['user:alice']]],
			]
		);
		$this->wireSuccessfulLlmReply(
			json_encode(
				[
					'summary' => 'x',
					'steps' => [
						['tool' => 'buildiq.upsertPage', 'arguments' => ['appSlug' => 'tool-library', 'pageId' => 'a', 'title' => 'A', 'type' => 'index', 'route' => '/a']],
						['tool' => 'buildiq.upsertPage', 'arguments' => ['appSlug' => 'tool-library', 'pageId' => 'b', 'title' => 'B', 'type' => 'index', 'route' => '/b']],
					],
				]
			)
		);

		$this->agentRunLogger->expects(self::once())->method('log')
			->with(self::anything(), 'alice', self::runLike(['prompt' => 'x', 'plan' => [], 'toolCalls' => [], 'outcome' => 'plan-rejected']));

		$this->expectException(CopilotException::class);
		try {
			$this->makeService()->plan(brief: 'x', appSlug: null, userId: 'alice', options: ['agentId' => 'agent-1']);
		} catch (CopilotException $e) {
			self::assertSame('plan_invalid', $e->getErrorCode());
			self::assertStringContainsString('max_actions_per_run', $e->getMessage());
			throw $e;
		}
	}//end testPlanRejectsWhenMaxActionsPerRunExceeded()

	/**
	 * Execute re-checks the agent's `maxActionsPerRun` cap on the posted plan:
	 * a plan over the cap is refused before any step runs, and the agent's
	 * run log records the rejected plan with the original prompt.
	 *
	 * @return void
	 */
	public function testExecuteRejectsAPlanOverTheAgentsActionCap(): void {
		$this->wireAgent(agentId: 'agent-1', agent: ['enabledTools' => ['buildiq.upsertPage'], 'maxActionsPerRun' => 1]);
		$this->wireCaller(uid: 'alice');
		$plan = [
			'summary' => 'x',
			'steps' => [
				['tool' => 'buildiq.upsertPage', 'arguments' => ['appSlug' => 'tool-library', 'pageId' => 'a', 'title' => 'A', 'type' => 'index', 'route' => '/a']],
				['tool' => 'buildiq.upsertPage', 'arguments' => ['appSlug' => 'tool-library', 'pageId' => 'b', 'title' => 'B', 'type' => 'index', 'route' => '/b']],
			],
		];

		$this->objectService->expects(self::never())->method('saveObject');
		$this->agentRunLogger->expects(self::once())->method('log')
			->with(self::anything(), 'alice', self::runLike(['prompt' => 'the brief', 'plan' => 'is_array', 'toolCalls' => [], 'outcome' => 'plan-rejected']));

		try {
			$this->makeService()->execute(plan: $plan, userId: 'alice', options: ['agentId' => 'agent-1', 'prompt' => 'the brief']);
			self::fail('A plan over the cap must be refused.');
		} catch (CopilotException $e) {
			self::assertSame('plan_invalid', $e->getErrorCode());
			self::assertStringContainsString('max_actions_per_run', $e->getMessage());
		}
	}//end testExecuteRejectsAPlanOverTheAgentsActionCap()

	/**
	 * plan() throws 404 for an unknown agentId, before any LLM call is made.
	 *
	 * @return void
	 */
	public function testPlanRejectsUnknownAgent(): void {
		$this->wireTaskProcessingManager();
		$this->taskManager->method('getAvailableTaskTypes')->willReturn([TextToText::ID => []]);
		$this->taskManager->expects(self::never())->method('scheduleTask');
		$this->objectService->method('find')->willReturn(null);

		$this->expectException(CopilotException::class);
		try {
			$this->makeService()->plan(brief: 'x', appSlug: null, userId: 'alice', options: ['agentId' => 'does-not-exist']);
		} catch (CopilotException $e) {
			self::assertSame('not_found', $e->getErrorCode());
			self::assertSame(404, $e->getHttpStatus());
			throw $e;
		}
	}//end testPlanRejectsUnknownAgent()

	/**
	 * The bare (non-agent) copilot path never writes an AgentRun — bare-copilot-path
	 * regression (agent-workspace tasks.md 3.2).
	 *
	 * @return void
	 */
	public function testPlanBareCopilotPathNeverLogsAgentRun(): void {
		$this->wireTaskProcessingManager();
		$this->taskManager->method('getAvailableTaskTypes')->willReturn([TextToText::ID => []]);
		$this->wireSuccessfulLlmReply(
			json_encode(
				[
					'summary' => 'A tool library',
					'steps' => [['tool' => 'buildiq.createApp', 'arguments' => ['slug' => 'tool-library', 'name' => 'Tool Library']]],
				]
			)
		);

		$this->agentRunLogger->expects(self::never())->method('log');

		$result = $this->makeService()->plan(brief: 'A tool library', appSlug: null, userId: 'alice');
		self::assertSame('A tool library', $result['summary']);
	}//end testPlanBareCopilotPathNeverLogsAgentRun()

	// -------------------------------------------------------------------
	// execute() — agent scoping (agent-workspace)
	// -------------------------------------------------------------------

	/**
	 * A successful agent-scoped execute persists an AgentRun with outcome
	 * `applied` capturing every tool call's arguments and result
	 * (agent-workspace spec "Every agent run is transparently logged and reviewable").
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ai-copilot/spec.md#scenario-an-agent-scoped-execute-persists-a-transparent-run-record
	 */
	public function testExecuteLogsAppliedOutcomeForAgentScopedRun(): void {
		$this->wireAgent(agentId: 'agent-1', agent: ['enabledTools' => ['buildiq.upsertPage']]);
		$this->wireCaller(uid: 'alice');

		$plan = [
			'summary' => 'x',
			'steps' => [
				['tool' => 'buildiq.upsertPage', 'arguments' => ['appSlug' => 'tool-library', 'pageId' => 'home', 'title' => 'Home', 'type' => 'index', 'route' => '/']],
			],
		];

		$this->objectService->method('searchObjectsBySlug')->willReturn(
			[
				['id' => 'app-1', 'slug' => 'tool-library', 'permissions' => ['owners' => ['user:alice']]],
			]
		);
		$this->toolProvider->method('invokeApprovedTool')->willReturn(['success' => true, 'action' => 'created']);

		$this->agentRunLogger->expects(self::once())->method('log')
			->with(
				self::callback(static fn (array $agent): bool => $agent['id'] === 'agent-1'),
				'alice',
				self::runLike(
					[
						'prompt' => 'Add a home page',
						'plan' => $plan,
						'toolCalls' => static fn (array $calls): bool => count($calls) === 1 && $calls[0]['tool'] === 'buildiq.upsertPage',
						'outcome' => 'applied',
					]
				)
			);

		$result = $this->makeService()->execute(plan: $plan, userId: 'alice', options: ['agentId' => 'agent-1', 'prompt' => 'Add a home page']);
		self::assertCount(1, $result['results']);
	}//end testExecuteLogsAppliedOutcomeForAgentScopedRun()

	/**
	 * An agent-scoped execute that rolls back mid-plan still persists a
	 * transparent AgentRun, with outcome `rolled-back` (agent-workspace spec
	 * "An agent-scoped execute persists a transparent run record").
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ai-copilot/spec.md#scenario-an-agent-scoped-execute-persists-a-transparent-run-record
	 */
	public function testExecuteLogsRolledBackOutcomeForAgentScopedRun(): void {
		$this->wireAgent(agentId: 'agent-1', agent: ['enabledTools' => ['buildiq.upsertPage']]);
		$this->wireCaller(uid: 'alice');

		$plan = [
			'summary' => 'x',
			'steps' => [
				['tool' => 'buildiq.upsertPage', 'arguments' => ['appSlug' => 'tool-library', 'pageId' => 'home', 'title' => 'Home', 'type' => 'index', 'route' => '/']],
			],
		];

		$this->objectService->method('searchObjectsBySlug')->willReturn(
			[
				['id' => 'app-1', 'slug' => 'tool-library', 'permissions' => ['owners' => ['user:alice']]],
			]
		);
		$this->toolProvider->method('invokeApprovedTool')->willReturn(['isError' => true, 'error' => 'upsert_failed', 'message' => 'boom']);

		$this->agentRunLogger->expects(self::once())->method('log')
			->with(self::anything(), 'alice', self::runLike(['prompt' => 'x', 'plan' => $plan, 'outcome' => 'rolled-back']));

		$this->expectException(CopilotException::class);
		try {
			$this->makeService()->execute(plan: $plan, userId: 'alice', options: ['agentId' => 'agent-1', 'prompt' => 'x']);
		} catch (CopilotException $e) {
			self::assertSame('execution_failed', $e->getErrorCode());
			throw $e;
		}
	}//end testExecuteLogsRolledBackOutcomeForAgentScopedRun()

	/**
	 * execute() re-validates against the agent's narrower allow-list too —
	 * a step outside it is rejected and logged `plan-rejected` even at
	 * execute time (defence in depth against a stale client-side plan).
	 *
	 * @return void
	 */
	public function testExecuteRejectsStepOutsideAgentsAllowList(): void {
		$this->wireAgent(agentId: 'agent-1', agent: ['enabledTools' => ['buildiq.upsertPage']]);

		$plan = [
			'summary' => 'x',
			'steps' => [['tool' => 'buildiq.createApp', 'arguments' => ['slug' => 'x', 'name' => 'X']]],
		];

		$this->toolProvider->expects(self::never())->method('invokeApprovedTool');
		$this->agentRunLogger->expects(self::once())->method('log')
			->with(self::anything(), 'alice', self::runLike(['prompt' => 'x', 'plan' => $plan, 'toolCalls' => [], 'outcome' => 'plan-rejected']));

		$this->expectException(CopilotException::class);
		try {
			$this->makeService()->execute(plan: $plan, userId: 'alice', options: ['agentId' => 'agent-1', 'prompt' => 'x']);
		} catch (CopilotException $e) {
			self::assertSame('plan_invalid', $e->getErrorCode());
			throw $e;
		}
	}//end testExecuteRejectsStepOutsideAgentsAllowList()

	/**
	 * The bare (non-agent) copilot execute path never writes an AgentRun —
	 * bare-copilot-path regression (agent-workspace tasks.md 3.2).
	 *
	 * @return void
	 */
	public function testExecuteBareCopilotPathNeverLogsAgentRun(): void {
		$plan = [
			'summary' => 'x',
			'steps' => [['tool' => 'buildiq.createApp', 'arguments' => ['slug' => 'tool-library', 'name' => 'Tool Library']]],
		];
		$this->toolProvider->method('invokeApprovedTool')->willReturn(
			[
				'success' => true,
				'created' => true,
				'app' => ['uuid' => 'app-uuid-1', 'slug' => 'tool-library', 'name' => 'Tool Library'],
			]
		);

		$this->agentRunLogger->expects(self::never())->method('log');

		$result = $this->makeService()->execute(plan: $plan, userId: 'alice');
		self::assertCount(1, $result['results']);
	}//end testExecuteBareCopilotPathNeverLogsAgentRun()

	// -------------------------------------------------------------------
	// discard() (agent-workspace)
	// -------------------------------------------------------------------

	/**
	 * discard() persists an AgentRun with outcome `discarded` and an empty
	 * toolCalls list (agent-workspace spec "A discarded proposal is still logged").
	 *
	 * @return void
	 */
	public function testDiscardLogsDiscardedOutcome(): void {
		$this->wireAgent(agentId: 'agent-1');
		$this->wireCaller(uid: 'alice');
		$this->objectService->method('searchObjectsBySlug')->willReturn(
			[
				['id' => 'app-1', 'slug' => 'tool-library', 'permissions' => ['owners' => ['user:alice']]],
			]
		);

		$plan = ['summary' => 'x', 'steps' => [['tool' => 'buildiq.upsertPage', 'arguments' => []]]];

		$this->agentRunLogger->expects(self::once())->method('log')
			->with(
				self::callback(static fn (array $agent): bool => $agent['id'] === 'agent-1'),
				'alice',
				self::runLike(['prompt' => 'Add a page', 'plan' => $plan, 'toolCalls' => [], 'outcome' => 'discarded'])
			)
			->willReturn(['id' => 'run-1', 'outcome' => 'discarded']);

		$result = $this->makeService()->discard(agentId: 'agent-1', userId: 'alice', turn: ['prompt' => 'Add a page', 'plan' => $plan]);
		self::assertSame('discarded', $result['outcome']);
	}//end testDiscardLogsDiscardedOutcome()

	/**
	 * discard() denies a viewer-only caller against the agent's owning application.
	 *
	 * @return void
	 */
	public function testDiscardDeniesViewerOnlyCaller(): void {
		$this->wireAgent(agentId: 'agent-1');
		$this->objectService->method('searchObjectsBySlug')->willReturn(
			[
				['id' => 'app-1', 'slug' => 'tool-library', 'permissions' => ['owners' => ['user:alice'], 'viewers' => ['user:bob']]],
			]
		);
		$bob = $this->createMock(IUser::class);
		$bob->method('getUID')->willReturn('bob');
		$this->userManager->method('get')->with('bob')->willReturn($bob);

		$this->agentRunLogger->expects(self::never())->method('log');

		$this->expectException(CopilotException::class);
		try {
			$this->makeService()->discard(agentId: 'agent-1', userId: 'bob', turn: ['prompt' => 'x', 'plan' => []]);
		} catch (CopilotException $e) {
			self::assertSame('forbidden', $e->getErrorCode());
			throw $e;
		}
	}//end testDiscardDeniesViewerOnlyCaller()

	// -------------------------------------------------------------------
	// predictManifests()
	// -------------------------------------------------------------------

	/**
	 * predictManifests() applies upsertPage steps in memory and returns current+predicted.
	 *
	 * @return void
	 */
	public function testPredictManifestsComputesPredictedManifest(): void {
		$plan = [
			'summary' => 'x',
			'steps' => [
				['tool' => 'buildiq.createApp', 'arguments' => ['slug' => 'tool-library', 'name' => 'Tool Library']],
				['tool' => 'buildiq.upsertPage', 'arguments' => ['appSlug' => 'tool-library', 'pageId' => 'home', 'title' => 'Home', 'type' => 'index', 'route' => '/']],
			],
		];

		$manifests = $this->makeService()->predictManifests(plan: $plan, appSlug: null);

		self::assertArrayHasKey('tool-library@development', $manifests);
		self::assertCount(0, $manifests['tool-library@development']['current']['pages']);
		self::assertCount(1, $manifests['tool-library@development']['predicted']['pages']);
	}//end testPredictManifestsComputesPredictedManifest()

	/**
	 * A predicted addWidget step produces a widget the canonical validator
	 * accepts: non-empty id, title and type, plus the layout row that places
	 * it. Before this, the predictor appended `{type, config}`, so the review
	 * screen refused every plan that added a widget and told the user to
	 * rephrase their brief.
	 *
	 * @return void
	 */
	public function testPredictManifestsGivesEveryWidgetAnIdTitleAndPlacement(): void {
		$plan = [
			'summary' => 'x',
			'steps' => [
				['tool' => 'buildiq.createApp', 'arguments' => ['slug' => 'tool-library', 'name' => 'Tool Library']],
				['tool' => 'buildiq.upsertPage', 'arguments' => ['appSlug' => 'tool-library', 'pageId' => 'overview', 'title' => 'Overview', 'type' => 'dashboard', 'route' => '/']],
				['tool' => 'buildiq.addWidget', 'arguments' => ['appSlug' => 'tool-library', 'pageId' => 'overview', 'widgetType' => 'stat', 'widgetConfig' => ['register' => 'tool-library', 'schema' => 'loan']]],
				['tool' => 'buildiq.addWidget', 'arguments' => ['appSlug' => 'tool-library', 'pageId' => 'overview', 'widgetType' => 'stat', 'widgetId' => 'overdue-tools', 'title' => 'Overdue tools']],
			],
		];

		$manifests = $this->makeService()->predictManifests(plan: $plan, appSlug: null);
		$page = $manifests['tool-library@development']['predicted']['pages'][0];
		$widgets = $page['config']['widgets'];

		self::assertCount(2, $widgets);
		foreach ($widgets as $widget) {
			self::assertIsString($widget['id']);
			self::assertNotSame('', $widget['id'], 'every widget needs an id the validator accepts');
			self::assertIsString($widget['title']);
			self::assertNotSame('', $widget['title'], 'every widget needs a title the validator accepts');
			self::assertIsString($widget['type']);
			self::assertNotSame('', $widget['type']);
		}

		self::assertSame('overdue-tools', $widgets[1]['id'], 'an explicit widgetId is honoured');
		self::assertSame('Overdue tools', $widgets[1]['title']);
		self::assertSame(
			array_column($widgets, 'id'),
			array_column($page['config']['layout'], 'widgetId'),
			'each widget is placed on the grid, not merely stored'
		);
	}//end testPredictManifestsGivesEveryWidgetAnIdTitleAndPlacement()

	/**
	 * Predicting the same plan twice yields the same widget ids, so the
	 * manifest a user approves names the same widgets the executor writes.
	 *
	 * @return void
	 */
	public function testPredictedWidgetIdsAreStableAcrossRuns(): void {
		$plan = [
			'summary' => 'x',
			'steps' => [
				['tool' => 'buildiq.createApp', 'arguments' => ['slug' => 'tool-library', 'name' => 'Tool Library']],
				['tool' => 'buildiq.upsertPage', 'arguments' => ['appSlug' => 'tool-library', 'pageId' => 'overview', 'title' => 'Overview', 'type' => 'dashboard', 'route' => '/']],
				['tool' => 'buildiq.addWidget', 'arguments' => ['appSlug' => 'tool-library', 'pageId' => 'overview', 'widgetType' => 'stat', 'title' => 'Loans']],
				['tool' => 'buildiq.addWidget', 'arguments' => ['appSlug' => 'tool-library', 'pageId' => 'overview', 'widgetType' => 'stat', 'title' => 'Loans']],
			],
		];

		$first = $this->makeService()->predictManifests(plan: $plan, appSlug: null);
		$second = $this->makeService()->predictManifests(plan: $plan, appSlug: null);

		self::assertSame(
			array_column($first['tool-library@development']['predicted']['pages'][0]['config']['widgets'], 'id'),
			array_column($second['tool-library@development']['predicted']['pages'][0]['config']['widgets'], 'id')
		);
		self::assertSame(
			['loans', 'loans-2'],
			array_column($first['tool-library@development']['predicted']['pages'][0]['config']['widgets'], 'id')
		);
	}//end testPredictedWidgetIdsAreStableAcrossRuns()

	/**
	 * The plan the live copilot actually returned on 2026-09-18 predicts the
	 * manifest in `tests/Fixtures/copilot-real-plan-manifest.json`, which
	 * `tests/vitest/copilotRealPlan.spec.js` runs through the canonical
	 * validator. Against development that same plan predicted a manifest with
	 * 15 errors, so Confirm and create stayed disabled.
	 *
	 * @return void
	 */
	public function testARealPlanPredictsAManifestTheValidatorAccepts(): void {
		$plan = json_decode((string)file_get_contents(__DIR__ . '/../../Fixtures/copilot-real-plan.json'), true);
		$expected = json_decode(
			(string)file_get_contents(__DIR__ . '/../../Fixtures/copilot-real-plan-manifest.json'),
			true
		);

		$manifests = $this->makeService()->predictManifests(plan: ['summary' => 'x', 'steps' => $plan['steps']], appSlug: null);

		self::assertSame($expected, $manifests['tool-library@development']['predicted']);
	}//end testARealPlanPredictsAManifestTheValidatorAccepts()

	/**
	 * A predicted upsert replaces an existing entry case-insensitively, in place,
	 * and appends an unknown one, for pages and menu items alike.
	 *
	 * @return void
	 */
	public function testPredictedUpsertsReplaceCaseInsensitivelyInPlace(): void {
		$page = static fn (string $id, string $title): array => ['tool' => 'buildiq.upsertPage', 'arguments' => ['appSlug' => 'tool-library', 'pageId' => $id, 'title' => $title, 'type' => 'index', 'route' => '/' . strtolower($id)]];
		$item = static fn (string $id, string $label): array => ['tool' => 'buildiq.upsertMenuItem', 'arguments' => ['appSlug' => 'tool-library', 'id' => $id, 'label' => $label, 'route' => strtolower($id)]];
		$plan = [
			'summary' => 'x',
			'steps' => [
				['tool' => 'buildiq.createApp', 'arguments' => ['slug' => 'tool-library', 'name' => 'Tool Library']],
				$page('home', 'Home'), $page('about', 'About'), $page('HOME', 'Start'),
				$item('home', 'Home'), $item('about', 'About'), $item('About', 'Over ons'),
			],
		];

		$predicted = $this->makeService()->predictManifests(plan: $plan, appSlug: null)['tool-library@development']['predicted'];

		self::assertSame([['HOME', 'Start'], ['about', 'About']], array_map(static fn (array $p): array => [$p['id'], $p['title']], $predicted['pages']));
		$menu = [['id' => 'home', 'label' => 'Home', 'icon' => '', 'route' => 'home', 'order' => 100], ['id' => 'About', 'label' => 'Over ons', 'icon' => '', 'route' => 'about', 'order' => 100]];
		self::assertSame($menu, $predicted['menu']);
	}//end testPredictedUpsertsReplaceCaseInsensitivelyInPlace()

	/**
	 * predictManifests() throws when the predicted manifest exceeds the pages cap.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ai-copilot/spec.md#scenario-a-cap-busting-plan-is-rejected-server-side
	 */
	public function testPredictManifestsThrowsOnCapViolation(): void {
		$existingPages = [];
		for ($i = 0; $i < 100; $i++) {
			$existingPages[] = ['id' => 'p' . $i, 'route' => '/' . $i, 'type' => 'index', 'title' => 'P' . $i, 'config' => []];
		}

		$this->objectService->method('searchObjectsBySlug')->willReturnCallback(
			function (string $register, string $schema, array $filters) use ($existingPages): array {
				if ($schema === 'built-app') {
					return [['id' => 'app-1', 'slug' => 'tool-library', 'permissions' => []]];
				}

				return [['id' => 'ver-1', 'slug' => 'development', 'application' => 'app-1', 'manifest' => ['version' => '1.0.0', 'menu' => [], 'pages' => $existingPages]]];
			}
		);

		$plan = [
			'summary' => 'x',
			'steps' => [
				['tool' => 'buildiq.upsertPage', 'arguments' => ['appSlug' => 'tool-library', 'pageId' => 'one-more', 'title' => 'One more', 'type' => 'index', 'route' => '/one-more']],
			],
		];

		$this->expectException(CopilotException::class);
		try {
			$this->makeService()->predictManifests(plan: $plan, appSlug: 'tool-library');
		} catch (CopilotException $e) {
			self::assertSame('plan_invalid', $e->getErrorCode());
			self::assertStringContainsString('100 pages', $e->getMessage());
			throw $e;
		}
	}//end testPredictManifestsThrowsOnCapViolation()

	// -------------------------------------------------------------------
	// execute()
	// -------------------------------------------------------------------

	/**
	 * execute() dispatches steps in order (createApp first) through invokeTool
	 * and returns ordered per-step results on success.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ai-copilot/spec.md#scenario-a-successful-plan-applies-every-step-and-reports-per-step-results
	 */
	public function testExecuteDispatchesInOrderAndReturnsResults(): void {
		$plan = [
			'summary' => 'x',
			'steps' => [
				['tool' => 'buildiq.upsertPage', 'arguments' => ['appSlug' => 'tool-library', 'pageId' => 'home', 'title' => 'Home', 'type' => 'index', 'route' => '/']],
				['tool' => 'buildiq.createApp', 'arguments' => ['slug' => 'tool-library', 'name' => 'Tool Library']],
			],
		];

		$invokedOrder = [];
		$this->toolProvider->method('invokeApprovedTool')->willReturnCallback(
			function (string $tool) use (&$invokedOrder): array {
				$invokedOrder[] = $tool;
				if ($tool === 'buildiq.createApp') {
					return ['success' => true, 'created' => true, 'app' => ['uuid' => 'app-uuid-1', 'slug' => 'tool-library', 'name' => 'Tool Library']];
				}

				return ['success' => true, 'action' => 'created'];
			}
		);

		$result = $this->makeService()->execute(plan: $plan, userId: 'alice');

		self::assertSame(['buildiq.createApp', 'buildiq.upsertPage'], $invokedOrder);
		self::assertCount(2, $result['results']);
	}//end testExecuteDispatchesInOrderAndReturnsResults()

	/**
	 * A mid-plan isError step result rolls back every snapshot and deletes the created app.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ai-copilot/spec.md#scenario-a-mid-plan-failure-rolls-everything-back
	 */
	public function testExecuteRollsBackOnMidPlanFailure(): void {
		$plan = [
			'summary' => 'x',
			'steps' => [
				['tool' => 'buildiq.createApp', 'arguments' => ['slug' => 'tool-library', 'name' => 'Tool Library']],
				['tool' => 'buildiq.upsertPage', 'arguments' => ['appSlug' => 'tool-library', 'pageId' => 'home', 'title' => 'Home', 'type' => 'index', 'route' => '/']],
			],
		];

		$this->toolProvider->method('invokeApprovedTool')->willReturnCallback(
			function (string $tool): array {
				if ($tool === 'buildiq.createApp') {
					return ['success' => true, 'created' => true, 'app' => ['uuid' => 'app-uuid-1', 'slug' => 'tool-library', 'name' => 'Tool Library']];
				}

				return ['isError' => true, 'error' => 'upsert_failed', 'message' => 'boom'];
			}
		);

		// deleteData: TRUE. Everything under a plan-created app was made by this
		// same plan, so there is no user data to spare; with it false the app
		// row went and its registers and schemas stayed behind. Measured on the
		// live instance on 2026-09-18: a plan that failed on step 13 left
		// `openbuild-tool-library-development`,
		// `openbuild-tool-library-production` and four schemas with no app to
		// reach them by, against a spec that says a failed plan leaves no
		// plan-created state behind.
		$this->deletionService->expects(self::once())
			->method('deleteApplicationAndData')
			->with(appUuid: 'app-uuid-1', appSlug: 'tool-library')
			->willReturn([]);

		$this->expectException(CopilotException::class);
		try {
			$this->makeService()->execute(plan: $plan, userId: 'alice');
		} catch (CopilotException $e) {
			self::assertSame('execution_failed', $e->getErrorCode());
			self::assertSame(1, $e->getStepIndex());
			self::assertSame(422, $e->getHttpStatus());
			throw $e;
		}
	}//end testExecuteRollsBackOnMidPlanFailure()

	/**
	 * A rolled-back plan says what it removed and what it could not, by name.
	 * The names come from the plan itself, so nothing here is a guess about
	 * which app on the instance was the failed one.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ai-copilot/spec.md#scenario-a-mid-plan-failure-rolls-everything-back
	 */
	public function testRollbackReportsWhatItRemovedAndWhatItCouldNot(): void {
		$plan = [
			'summary' => 'x',
			'steps' => [
				['tool' => 'buildiq.createApp', 'arguments' => ['slug' => 'tool-library', 'name' => 'Tool Library']],
				['tool' => 'buildiq.upsertPage', 'arguments' => ['appSlug' => 'tool-library', 'pageId' => 'home', 'title' => 'Home', 'type' => 'index', 'route' => '/']],
			],
		];

		$this->toolProvider->method('invokeApprovedTool')->willReturnCallback(
			function (string $tool): array {
				if ($tool === 'buildiq.createApp') {
					return ['success' => true, 'created' => true, 'app' => ['uuid' => 'app-uuid-1', 'slug' => 'tool-library', 'name' => 'Tool Library']];
				}

				return ['isError' => true, 'error' => 'upsert_failed', 'message' => 'boom'];
			}
		);

		$this->deletionService->method('deleteApplicationAndData')
			->willReturn(['register openbuild-tool-library-production']);

		try {
			$this->makeService()->execute(plan: $plan, userId: 'alice');
			self::fail('execute() should have thrown');
		} catch (CopilotException $e) {
			$rollback = $e->getContext()['rollback'] ?? null;
			self::assertIsArray($rollback, 'the 422 body should carry a rollback report');
			self::assertSame('tool-library', $rollback['deletedApp']);
			self::assertSame(['register openbuild-tool-library-production'], $rollback['orphaned']);
			self::assertSame([], $rollback['restoreFailures']);
		}
	}//end testRollbackReportsWhatItRemovedAndWhatItCouldNot()

	/**
	 * A page's bare route is rooted before it reaches the handler, and a menu
	 * item's is left exactly as written.
	 *
	 * Measured on the live instance on 2026-09-18: the plan's `borrow-tool`
	 * menu item targets a page whose route is `/loans/new`, so rooting it to
	 * `/borrow-tool` matched no page and the entry vanished from the
	 * navigation, while the bare `borrow-tool` is that page's id and resolves.
	 * The two keys are spelt the same and mean different things.
	 *
	 * @return void
	 */
	public function testAPageRouteIsRootedAndAMenuTargetIsNot(): void {
		$plan = [
			'summary' => 'x',
			'steps' => [
				['tool' => 'buildiq.createApp', 'arguments' => ['slug' => 'tool-library', 'name' => 'Tool Library']],
				['tool' => 'buildiq.upsertMenuItem', 'arguments' => ['appSlug' => 'tool-library', 'versionSlug' => 'development', 'id' => 'overview', 'label' => 'Overview', 'route' => 'overview', 'order' => 0]],
				['tool' => 'buildiq.upsertPage', 'arguments' => ['appSlug' => 'tool-library', 'versionSlug' => 'development', 'pageId' => 'tools', 'title' => 'Tools', 'type' => 'index', 'route' => 'tools']],
			],
		];

		$seen = [];
		$this->toolProvider->method('invokeApprovedTool')->willReturnCallback(
			function (string $tool, array $args) use (&$seen): array {
				$seen[$tool] = $args;
				if ($tool === 'buildiq.createApp') {
					return ['success' => true, 'created' => true, 'app' => ['uuid' => 'app-uuid-1', 'slug' => 'tool-library', 'name' => 'Tool Library']];
				}

				return ['success' => true, 'action' => 'created'];
			}
		);

		$this->makeService()->execute(plan: $plan, userId: 'alice');

		self::assertSame('overview', $seen['buildiq.upsertMenuItem']['route'], 'a menu target names a page id');
		self::assertSame('/tools', $seen['buildiq.upsertPage']['route'], 'a page route is a path');
	}//end testAPageRouteIsRootedAndAMenuTargetIsNot()

	/**
	 * A form whose `submitHandler` names one of the plan's own schemas is
	 * pointed at that collection instead, so the form posts somewhere.
	 *
	 * Measured on the live instance on 2026-09-18: the plan's "Borrow a tool"
	 * page carried `"submitHandler": "loan"`, which is the schema it had just
	 * asked upsertSchema for and not a handler anyone registered. The page
	 * rendered `CnFormPage: handler "loan" not registered` and Submit posted
	 * nothing. The same page with its schema named posted 201 Created.
	 *
	 * @return void
	 */
	public function testAFormHandlerNamingThePlansOwnSchemaBecomesItsBinding(): void {
		$plan = [
			'summary' => 'x',
			'steps' => [
				['tool' => 'buildiq.createApp', 'arguments' => ['slug' => 'tool-library', 'name' => 'Tool Library']],
				['tool' => 'buildiq.upsertSchema', 'arguments' => ['appSlug' => 'tool-library', 'versionSlug' => 'development', 'slug' => 'loan', 'title' => 'Loan', 'properties' => ['member' => ['type' => 'string']]]],
				['tool' => 'buildiq.upsertPage', 'arguments' => ['appSlug' => 'tool-library', 'versionSlug' => 'development', 'pageId' => 'borrow-tool', 'title' => 'Borrow a tool', 'type' => 'form', 'route' => '/loans/new', 'config' => ['fields' => [['key' => 'member', 'label' => 'Member', 'type' => 'string']], 'submitHandler' => 'loan']]],
			],
		];

		$seen = [];
		$this->toolProvider->method('invokeApprovedTool')->willReturnCallback(
			function (string $tool, array $args) use (&$seen): array {
				$seen[$tool] = $args;
				if ($tool === 'buildiq.createApp') {
					return ['success' => true, 'created' => true, 'app' => ['uuid' => 'app-uuid-1', 'slug' => 'tool-library', 'name' => 'Tool Library']];
				}

				return ['success' => true, 'action' => 'created'];
			}
		);

		$this->makeService()->execute(plan: $plan, userId: 'alice');

		$config = $seen['buildiq.upsertPage']['config'];
		self::assertArrayNotHasKey('submitHandler', $config, 'a schema name is not a handler');
		self::assertSame('tool-library-development-loan', $config['schema']);
		self::assertSame('openbuild-tool-library-development', $config['register']);
	}//end testAFormHandlerNamingThePlansOwnSchemaBecomesItsBinding()

	/**
	 * A submitHandler naming something this plan did not create is left
	 * exactly as it is: a registered handler is none of this code's business.
	 *
	 * @return void
	 */
	public function testAHandlerThePlanDidNotAuthorIsLeftAlone(): void {
		$plan = [
			'summary' => 'x',
			'steps' => [
				['tool' => 'buildiq.createApp', 'arguments' => ['slug' => 'tool-library', 'name' => 'Tool Library']],
				['tool' => 'buildiq.upsertPage', 'arguments' => ['appSlug' => 'tool-library', 'versionSlug' => 'development', 'pageId' => 'contact', 'title' => 'Contact', 'type' => 'form', 'route' => '/contact', 'config' => ['fields' => [['key' => 'body', 'label' => 'Body', 'type' => 'string']], 'submitHandler' => 'sendSupportMail']]],
			],
		];

		$seen = [];
		$this->toolProvider->method('invokeApprovedTool')->willReturnCallback(
			function (string $tool, array $args) use (&$seen): array {
				$seen[$tool] = $args;
				if ($tool === 'buildiq.createApp') {
					return ['success' => true, 'created' => true, 'app' => ['uuid' => 'app-uuid-1', 'slug' => 'tool-library', 'name' => 'Tool Library']];
				}

				return ['success' => true, 'action' => 'created'];
			}
		);

		$this->makeService()->execute(plan: $plan, userId: 'alice');

		self::assertSame('sendSupportMail', $seen['buildiq.upsertPage']['config']['submitHandler']);
		self::assertArrayNotHasKey('schema', $seen['buildiq.upsertPage']['config']);
	}//end testAHandlerThePlanDidNotAuthorIsLeftAlone()

	/**
	 * A field the plan's own schema declares required is rendered required.
	 *
	 * Measured on the live instance on 2026-09-19: the generated "Borrow a
	 * tool" form showed no asterisk on `member`, let the user submit it empty,
	 * and OpenRegister answered 400. The schema step had said
	 * `required: ["member"]` all along; nothing carried it onto the page.
	 *
	 * @return void
	 */
	public function testAFieldTheSchemaDeclaresRequiredIsMarkedRequiredOnTheForm(): void {
		$plan = [
			'summary' => 'x',
			'steps' => [
				['tool' => 'buildiq.createApp', 'arguments' => ['slug' => 'tool-library', 'name' => 'Tool Library']],
				['tool' => 'buildiq.upsertSchema', 'arguments' => ['appSlug' => 'tool-library', 'versionSlug' => 'development', 'slug' => 'loan', 'title' => 'Loan', 'properties' => ['member' => ['type' => 'string'], 'note' => ['type' => 'string']], 'required' => ['member']]],
				['tool' => 'buildiq.upsertPage', 'arguments' => ['appSlug' => 'tool-library', 'versionSlug' => 'development', 'pageId' => 'borrow-tool', 'title' => 'Borrow a tool', 'type' => 'form', 'route' => '/loans/new', 'config' => ['schema' => 'loan', 'fields' => [['key' => 'member', 'label' => 'Member', 'type' => 'string'], ['key' => 'note', 'label' => 'Note', 'type' => 'string']]]]],
			],
		];

		$seen = [];
		$this->toolProvider->method('invokeApprovedTool')->willReturnCallback(
			function (string $tool, array $args) use (&$seen): array {
				$seen[$tool] = $args;
				if ($tool === 'buildiq.createApp') {
					return ['success' => true, 'created' => true, 'app' => ['uuid' => 'app-uuid-1', 'slug' => 'tool-library', 'name' => 'Tool Library']];
				}

				return ['success' => true, 'action' => 'created'];
			}
		);

		$this->makeService()->execute(plan: $plan, userId: 'alice');

		$fields = $seen['buildiq.upsertPage']['config']['fields'];
		self::assertTrue($fields[0]['validation']['required'], 'the schema declares member required');
		self::assertArrayNotHasKey('validation', $fields[1], 'a property the schema left optional gains nothing');
	}//end testAFieldTheSchemaDeclaresRequiredIsMarkedRequiredOnTheForm()

	/**
	 * A `required` the plan stated itself is a decision, not an omission, so
	 * it survives in either direction.
	 *
	 * Without this the fill-in would overwrite `false` with `true` and the
	 * page would contradict the plan the user approved on the review screen.
	 *
	 * @return void
	 */
	public function testARequiredFlagThePlanStatedIsLeftAlone(): void {
		$plan = [
			'summary' => 'x',
			'steps' => [
				['tool' => 'buildiq.createApp', 'arguments' => ['slug' => 'tool-library', 'name' => 'Tool Library']],
				['tool' => 'buildiq.upsertSchema', 'arguments' => ['appSlug' => 'tool-library', 'versionSlug' => 'development', 'slug' => 'loan', 'title' => 'Loan', 'properties' => ['member' => ['type' => 'string']], 'required' => ['member']]],
				['tool' => 'buildiq.upsertPage', 'arguments' => ['appSlug' => 'tool-library', 'versionSlug' => 'development', 'pageId' => 'borrow-tool', 'title' => 'Borrow a tool', 'type' => 'form', 'route' => '/loans/new', 'config' => ['schema' => 'loan', 'fields' => [['key' => 'member', 'label' => 'Member', 'type' => 'string', 'validation' => ['required' => false, 'message' => 'Optional here']]]]]],
			],
		];

		$seen = [];
		$this->toolProvider->method('invokeApprovedTool')->willReturnCallback(
			function (string $tool, array $args) use (&$seen): array {
				$seen[$tool] = $args;
				if ($tool === 'buildiq.createApp') {
					return ['success' => true, 'created' => true, 'app' => ['uuid' => 'app-uuid-1', 'slug' => 'tool-library', 'name' => 'Tool Library']];
				}

				return ['success' => true, 'action' => 'created'];
			}
		);

		$this->makeService()->execute(plan: $plan, userId: 'alice');

		$field = $seen['buildiq.upsertPage']['config']['fields'][0];
		self::assertFalse($field['validation']['required'], 'the plan said optional and meant it');
		self::assertSame('Optional here', $field['validation']['message'], 'the rest of the block survives');
	}//end testARequiredFlagThePlanStatedIsLeftAlone()

	/**
	 * A form naming a schema this plan did not author gains no requirements:
	 * this code only ever reads what the plan itself declared.
	 *
	 * @return void
	 */
	public function testAFormOnAForeignSchemaGainsNoRequirements(): void {
		$plan = [
			'summary' => 'x',
			'steps' => [
				['tool' => 'buildiq.createApp', 'arguments' => ['slug' => 'tool-library', 'name' => 'Tool Library']],
				['tool' => 'buildiq.upsertPage', 'arguments' => ['appSlug' => 'tool-library', 'versionSlug' => 'development', 'pageId' => 'borrow-tool', 'title' => 'Borrow a tool', 'type' => 'form', 'route' => '/loans/new', 'config' => ['schema' => 'loan', 'fields' => [['key' => 'member', 'label' => 'Member', 'type' => 'string']]]]],
			],
		];

		$seen = [];
		$this->toolProvider->method('invokeApprovedTool')->willReturnCallback(
			function (string $tool, array $args) use (&$seen): array {
				$seen[$tool] = $args;
				if ($tool === 'buildiq.createApp') {
					return ['success' => true, 'created' => true, 'app' => ['uuid' => 'app-uuid-1', 'slug' => 'tool-library', 'name' => 'Tool Library']];
				}

				return ['success' => true, 'action' => 'created'];
			}
		);

		$this->makeService()->execute(plan: $plan, userId: 'alice');

		self::assertArrayNotHasKey('validation', $seen['buildiq.upsertPage']['config']['fields'][0]);
	}//end testAFormOnAForeignSchemaGainsNoRequirements()

	/**
	 * A page config naming the short schema slug the model asked upsertSchema
	 * for reaches the handler pointed at this version's own register and its
	 * namespaced schema. Without this the created app opened with every list
	 * page and every KPI card empty (buildiq#75, on the copilot path).
	 *
	 * @return void
	 */
	public function testAShortSchemaSlugReachesTheHandlerBoundToThisVersion(): void {
		$plan = [
			'summary' => 'x',
			'steps' => [
				['tool' => 'buildiq.createApp', 'arguments' => ['slug' => 'tool-library', 'name' => 'Tool Library']],
				['tool' => 'buildiq.upsertPage', 'arguments' => ['appSlug' => 'tool-library', 'versionSlug' => 'development', 'pageId' => 'loans', 'title' => 'Loans', 'type' => 'index', 'route' => '/loans', 'config' => ['register' => 'loan', 'schema' => 'loan']]],
				['tool' => 'buildiq.addWidget', 'arguments' => ['appSlug' => 'tool-library', 'versionSlug' => 'development', 'pageId' => 'overview', 'widgetType' => 'stat', 'widgetId' => 'loans-open', 'title' => 'Open loans', 'widgetConfig' => ['register' => 'loan', 'schema' => 'loan', 'aggregate' => 'count']]],
			],
		];

		$seen = [];
		$this->toolProvider->method('invokeApprovedTool')->willReturnCallback(
			function (string $tool, array $args) use (&$seen): array {
				$seen[$tool] = $args;
				if ($tool === 'buildiq.createApp') {
					return ['success' => true, 'created' => true, 'app' => ['uuid' => 'app-uuid-1', 'slug' => 'tool-library', 'name' => 'Tool Library']];
				}

				return ['success' => true, 'action' => 'created'];
			}
		);

		$this->makeService()->execute(plan: $plan, userId: 'alice');

		self::assertSame('openbuild-tool-library-development', $seen['buildiq.upsertPage']['config']['register']);
		self::assertSame('tool-library-development-loan', $seen['buildiq.upsertPage']['config']['schema']);
		self::assertSame('openbuild-tool-library-development', $seen['buildiq.addWidget']['widgetConfig']['register']);
		self::assertSame('tool-library-development-loan', $seen['buildiq.addWidget']['widgetConfig']['schema']);
	}//end testAShortSchemaSlugReachesTheHandlerBoundToThisVersion()

	/**
	 * A page and a widget an approved plan puts on a register the app binds in
	 * `dataRegisters` keep that register and its schema, while a page on the
	 * app's own data is still pointed at this version's register (REQ-BQDB-004,
	 * buildiq#991). Goes through execute() with the real ManifestDataBinding.
	 *
	 * @return void
	 */
	public function testAPageOnABoundDataRegisterKeepsItsRegisterAndSchema(): void {
		$this->wireCaller(uid: 'alice');
		$this->objectService->method('searchObjectsBySlug')->willReturnCallback(
			static function (string $register, string $schema, array $filters): array {
				if ($schema === 'built-app') {
					return [
						[
							'id' => 'app-1',
							'slug' => 'vergunningen',
							'permissions' => ['owners' => ['user:alice']],
							'dataRegisters' => [['register' => 'permits-db', 'label' => 'Permits database']],
						],
					];
				}

				return [['id' => 'ver-1', 'slug' => 'development', 'application' => 'app-1', 'manifest' => ['version' => '1.0.0', 'menu' => [], 'pages' => []]]];
			}
		);

		$plan = [
			'summary' => 'x',
			'steps' => [
				['tool' => 'buildiq.upsertPage', 'arguments' => ['appSlug' => 'vergunningen', 'versionSlug' => 'development', 'pageId' => 'permits', 'title' => 'Permits', 'type' => 'index', 'route' => '/permits', 'config' => ['register' => 'permits-db', 'schema' => 'permits']]],
				['tool' => 'buildiq.upsertPage', 'arguments' => ['appSlug' => 'vergunningen', 'versionSlug' => 'development', 'pageId' => 'notes', 'title' => 'Notes', 'type' => 'index', 'route' => '/notes', 'config' => ['register' => 'note', 'schema' => 'note']]],
				['tool' => 'buildiq.addWidget', 'arguments' => ['appSlug' => 'vergunningen', 'versionSlug' => 'development', 'pageId' => 'overview', 'widgetType' => 'stat', 'widgetId' => 'permits-open', 'title' => 'Open permits', 'widgetConfig' => ['register' => 'permits-db', 'schema' => 'permits', 'aggregate' => 'count']]],
			],
		];

		$seen = [];
		$this->toolProvider->method('invokeApprovedTool')->willReturnCallback(
			function (string $tool, array $args) use (&$seen): array {
				$seen[] = ['tool' => $tool, 'args' => $args];

				return ['success' => true, 'action' => 'created'];
			}
		);

		$this->makeService()->execute(plan: $plan, userId: 'alice');

		$pages = array_values(array_filter($seen, static fn (array $call): bool => $call['tool'] === 'buildiq.upsertPage'));
		$widgets = array_values(array_filter($seen, static fn (array $call): bool => $call['tool'] === 'buildiq.addWidget'));
		self::assertCount(2, $pages);
		self::assertCount(1, $widgets);

		// The bound data register and the schema beside it are left alone.
		self::assertSame('permits-db', $pages[0]['args']['config']['register']);
		self::assertSame('permits', $pages[0]['args']['config']['schema']);
		self::assertSame('permits-db', $widgets[0]['args']['widgetConfig']['register']);
		self::assertSame('permits', $widgets[0]['args']['widgetConfig']['schema']);

		// The app's own data is still bound to this version, as before.
		self::assertSame('openbuild-vergunningen-development', $pages[1]['args']['config']['register']);
		self::assertSame('vergunningen-development-note', $pages[1]['args']['config']['schema']);
	}//end testAPageOnABoundDataRegisterKeepsItsRegisterAndSchema()

	/**
	 * execute() denies a viewer-only caller against an existing app (403) and runs no step.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ai-copilot/spec.md#scenario-a-viewer-cannot-execute-against-someone-elses-app
	 */
	public function testExecuteDeniesViewerOnlyCaller(): void {
		$this->objectService->method('searchObjectsBySlug')->willReturn(
			[
				['id' => 'app-1', 'slug' => 'tool-library', 'permissions' => ['owners' => ['user:alice'], 'viewers' => ['user:bob']]],
			]
		);
		$bob = $this->createMock(IUser::class);
		$bob->method('getUID')->willReturn('bob');
		$this->userManager->method('get')->with('bob')->willReturn($bob);

		$this->toolProvider->expects(self::never())->method('invokeApprovedTool');

		$plan = [
			'summary' => 'x',
			'steps' => [
				['tool' => 'buildiq.upsertPage', 'arguments' => ['appSlug' => 'tool-library', 'pageId' => 'home', 'title' => 'Home', 'type' => 'index', 'route' => '/']],
			],
		];

		$this->expectException(CopilotException::class);
		try {
			$this->makeService()->execute(plan: $plan, userId: 'bob');
		} catch (CopilotException $e) {
			self::assertSame('forbidden', $e->getErrorCode());
			self::assertSame(403, $e->getHttpStatus());
			throw $e;
		}
	}//end testExecuteDeniesViewerOnlyCaller()

	/**
	 * execute() runs a createApp-only plan without any existing-app RBAC check
	 * (the caller becomes owner of the created app — REQ-OBAIC-005).
	 *
	 * @return void
	 */
	public function testExecuteCreateAppOnlyRequiresNoExistingAppRole(): void {
		$this->objectService->expects(self::never())->method('searchObjectsBySlug');

		$this->toolProvider->method('invokeApprovedTool')->willReturn(
			[
				'success' => true,
				'created' => true,
				'app' => ['uuid' => 'app-uuid-1', 'slug' => 'tool-library', 'name' => 'Tool Library'],
			]
		);

		$plan = [
			'summary' => 'x',
			'steps' => [
				['tool' => 'buildiq.createApp', 'arguments' => ['slug' => 'tool-library', 'name' => 'Tool Library']],
			],
		];

		$result = $this->makeService()->execute(plan: $plan, userId: 'anyone');
		self::assertCount(1, $result['results']);
	}//end testExecuteCreateAppOnlyRequiresNoExistingAppRole()
	// -------------------------------------------------------------------
	// plan() — model steps of an agent turn (ai-agents-knowledge-and-run-trace)
	// -------------------------------------------------------------------

	/**
	 * A repaired plan keeps both model calls: the first with the parse error as its
	 * refusal, the second successful, and the plan returns the trace id the run
	 * will look them up by (REQ-BQAG-004).
	 *
	 * @return void
	 */
	public function testARepairedAgentPlanKeepsBothModelSteps(): void {
		$this->wireTaskProcessingManager();
		$this->taskManager->method('getAvailableTaskTypes')->willReturn([TextToText::ID => []]);
		$this->wireAgent(agentId: 'agent-1');
		$this->wireCaller(uid: 'alice');
		$this->objectService->method('searchObjectsBySlug')->willReturn(
			[
				['id' => 'app-1', 'slug' => 'tool-library', 'permissions' => ['owners' => ['user:alice']]],
			]
		);

		$nextId = 1;
		$this->taskManager->method('scheduleTask')->willReturnCallback(
			function (Task $task) use (&$nextId): void {
				$task->setId($nextId++);
			}
		);
		$broken = new Task(TextToText::ID, ['input' => 'x'], 'buildiq', 'alice');
		$broken->setStatus(Task::STATUS_SUCCESSFUL);
		$broken->setOutput(['output' => 'Sure! Here is your plan: {steps: oops']);
		$valid = new Task(TextToText::ID, ['input' => 'x'], 'buildiq', 'alice');
		$valid->setStatus(Task::STATUS_SUCCESSFUL);
		$valid->setOutput(
			[
				'output' => json_encode(
					[
						'summary' => 'Add a page',
						'steps' => [['tool' => 'buildiq.upsertPage', 'arguments' => ['appSlug' => 'tool-library', 'pageId' => 'a', 'title' => 'A', 'type' => 'index', 'route' => '/a']]],
					]
				),
			]
		);
		$this->taskManager->method('getTask')->willReturnOnConsecutiveCalls($broken, $valid);

		$kept = null;
		$this->agentRunLogger->expects(self::once())->method('rememberTrace')
			->willReturnCallback(
				function (array $agent, string $userId, array $trace) use (&$kept): string {
					self::assertSame('agent-1', $agent['id']);
					self::assertSame('alice', $userId);
					$kept = $trace;
					return 'trace-1';
				}
			);
		$this->agentRunLogger->expects(self::never())->method('log');

		$result = $this->makeService()->plan(brief: 'x', appSlug: null, userId: 'alice', options: ['agentId' => 'agent-1']);

		self::assertSame('trace-1', $result['traceId']);
		self::assertSame(['plan', 'repair'], array_column($kept['modelSteps'], 'kind'));
		self::assertSame([1, 2], array_column($kept['modelSteps'], 'attempt'));
		self::assertSame(['repair-needed', 'successful'], array_column($kept['modelSteps'], 'status'));
		self::assertNotSame('', $kept['modelSteps'][0]['refusal'], 'the parse error that caused the repair');
		self::assertSame('', $kept['modelSteps'][1]['refusal']);
		self::assertSame('Sure! Here is your plan: {steps: oops', $kept['modelSteps'][0]['output']);
		self::assertSame('core:text2text', $kept['modelSteps'][0]['taskType']);
		self::assertGreaterThan(0, $kept['modelSteps'][0]['promptChars']);
		self::assertSame([], $kept['knowledgeUsed']);
		self::assertSame(array_sum(array_column($kept['modelSteps'], 'durationMs')), $kept['durationMs']);
	}//end testARepairedAgentPlanKeepsBothModelSteps()

	/**
	 * A plan rejected in the same request hands its steps to the run directly.
	 *
	 * @return void
	 */
	public function testARejectedAgentPlanLogsTheStepsInHand(): void {
		$this->wireTaskProcessingManager();
		$this->taskManager->method('getAvailableTaskTypes')->willReturn([TextToText::ID => []]);
		$this->wireAgent(agentId: 'agent-1', agent: ['enabledTools' => ['buildiq.upsertPage']]);
		$this->wireCaller(uid: 'alice');
		$this->objectService->method('searchObjectsBySlug')->willReturn(
			[
				['id' => 'app-1', 'slug' => 'tool-library', 'permissions' => ['owners' => ['user:alice']]],
			]
		);
		$this->wireSuccessfulLlmReply(
			json_encode(['summary' => 'x', 'steps' => [['tool' => 'buildiq.createApp', 'arguments' => ['slug' => 'x', 'name' => 'X']]]])
		);

		$this->agentRunLogger->expects(self::never())->method('rememberTrace');
		$this->agentRunLogger->expects(self::once())->method('log')
			->with(
				self::anything(),
				'alice',
				self::runLike(
					[
						'prompt' => 'x',
						'plan' => [],
						'toolCalls' => [],
						'outcome' => 'plan-rejected',
						'trace' => static fn (array $trace): bool => array_column($trace['modelSteps'], 'status') === ['successful'],
					]
				)
			);

		$this->expectException(CopilotException::class);
		$this->makeService()->plan(brief: 'x', appSlug: null, userId: 'alice', options: ['agentId' => 'agent-1']);
	}//end testARejectedAgentPlanLogsTheStepsInHand()

	/**
	 * The bare copilot keeps no trace and returns no trace id.
	 *
	 * @return void
	 */
	public function testTheBareCopilotKeepsNoTrace(): void {
		$this->wireTaskProcessingManager();
		$this->taskManager->method('getAvailableTaskTypes')->willReturn([TextToText::ID => []]);
		$this->wireSuccessfulLlmReply(
			json_encode(['summary' => 'x', 'steps' => [['tool' => 'buildiq.createApp', 'arguments' => ['slug' => 'tool-library', 'name' => 'Tool Library']]]])
		);
		$this->agentRunLogger->expects(self::never())->method('rememberTrace');

		$result = $this->makeService()->plan(brief: 'x', appSlug: null, userId: 'alice');

		self::assertArrayNotHasKey('traceId', $result);
	}//end testTheBareCopilotKeepsNoTrace()

	// -------------------------------------------------------------------
	// plan() — an agent's knowledge (ai-agents-knowledge-and-run-trace)
	// -------------------------------------------------------------------

	/**
	 * Build the SUT with a given knowledge reader.
	 *
	 * @param AgentKnowledgeReader $reader The knowledge reader.
	 *
	 * @return CopilotService
	 */
	private function makeServiceWithKnowledge(AgentKnowledgeReader $reader): CopilotService {
		return new CopilotService(
			container: $this->container,
			logger: $this->createMock(LoggerInterface::class),
			objectService: $this->objectService,
			userManager: $this->userManager,
			groupManager: $this->groupManager,
			permissionResolver: new PermissionResolver(groupManager: $this->groupManager, logger: $this->createMock(LoggerInterface::class)),
			toolProvider: $this->toolProvider,
			plan: new CopilotPlanTools(planValidator: new CopilotPlanValidator(), promptBuilder: new CopilotPromptBuilder(toolProvider: $this->toolProvider), appDeletionService: $this->deletionService, agentRunLogger: $this->agentRunLogger),
			optional: new CopilotOptionalServices(knowledgeReader: $reader)
		);
	}//end makeServiceWithKnowledge()

	/**
	 * An agent's plan prompt carries its knowledge after its instructions and
	 * before the brief, and the trace names the files used (REQ-BQAG-002).
	 *
	 * @return void
	 */
	public function testAnAgentPlanReadsItsKnowledgeAfterItsInstructions(): void {
		$this->wireTaskProcessingManager();
		$this->taskManager->method('getAvailableTaskTypes')->willReturn([TextToText::ID => []]);
		$this->wireAgent(agentId: 'agent-1', agent: ['knowledge' => [['fileName' => 'huisstijl-formulieren.md']]]);
		$this->wireCaller(uid: 'alice');
		$this->objectService->method('searchObjectsBySlug')->willReturn(
			[
				['id' => 'app-1', 'slug' => 'tool-library', 'permissions' => ['owners' => ['user:alice']]],
			]
		);

		$prompts = [];
		$nextId = 1;
		$this->taskManager->method('scheduleTask')->willReturnCallback(
			function (Task $task) use (&$nextId, &$prompts): void {
				$prompts[] = (string)($task->getInput()['input'] ?? '');
				$task->setId($nextId++);
			}
		);
		$done = new Task(TextToText::ID, ['input' => 'x'], 'buildiq', 'alice');
		$done->setStatus(Task::STATUS_SUCCESSFUL);
		$done->setOutput(
			[
				'output' => json_encode(
					[
						'summary' => 'Add a page',
						'steps' => [['tool' => 'buildiq.upsertPage', 'arguments' => ['appSlug' => 'tool-library', 'pageId' => 'a', 'title' => 'A', 'type' => 'index', 'route' => '/a']]],
					]
				),
			]
		);
		$this->taskManager->method('getTask')->willReturn($done);

		$reader = $this->createMock(AgentKnowledgeReader::class);
		$reader->expects(self::once())->method('read')
			->with(self::callback(static fn (array $agent): bool => ($agent['id'] ?? null) === 'agent-1'))
			->willReturn([['fileName' => 'huisstijl-formulieren.md', 'text' => 'Field labels are in sentence case.']]);

		$kept = null;
		$this->agentRunLogger->method('rememberTrace')->willReturnCallback(
			function (array $agent, string $userId, array $trace) use (&$kept): string {
				$kept = $trace;
				return 'trace-1';
			}
		);

		$this->makeServiceWithKnowledge(reader: $reader)->plan(brief: 'Add a contact form', appSlug: null, userId: 'alice', options: ['agentId' => 'agent-1']);

		self::assertCount(1, $prompts);
		$prompt = $prompts[0];
		$instructions = strpos($prompt, 'Be helpful.');
		$knowledge = strpos($prompt, "--- huisstijl-formulieren.md ---\nField labels are in sentence case.");
		$brief = strpos($prompt, "User brief:\nAdd a contact form");
		self::assertIsInt($instructions);
		self::assertIsInt($knowledge);
		self::assertIsInt($brief);
		self::assertTrue($instructions < $knowledge && $knowledge < $brief, 'instructions, then knowledge, then the brief');
		self::assertSame(['huisstijl-formulieren.md'], $kept['knowledgeUsed']);
	}//end testAnAgentPlanReadsItsKnowledgeAfterItsInstructions()

	/**
	 * A caller without owner or editor access to the agent's app gets no plan,
	 * and the agent's knowledge is never read for them (REQ-BQAG-002).
	 *
	 * @return void
	 */
	public function testACallerWithoutAppAccessGetsNoPlanAndNoKnowledge(): void {
		$this->wireTaskProcessingManager();
		$this->taskManager->method('getAvailableTaskTypes')->willReturn([TextToText::ID => []]);
		$this->wireAgent(agentId: 'agent-1', agent: ['knowledge' => [['fileName' => 'huisstijl-formulieren.md']]]);
		$this->wireCaller(uid: 'bob');
		$this->objectService->method('searchObjectsBySlug')->willReturn(
			[
				['id' => 'app-1', 'slug' => 'tool-library', 'permissions' => ['owners' => ['user:alice'], 'viewers' => ['user:bob']]],
			]
		);
		$this->taskManager->expects(self::never())->method('scheduleTask');

		$reader = $this->createMock(AgentKnowledgeReader::class);
		$reader->expects(self::never())->method('read');

		try {
			$this->makeServiceWithKnowledge(reader: $reader)->plan(brief: 'x', appSlug: null, userId: 'bob', options: ['agentId' => 'agent-1']);
			self::fail('A viewer must get no plan.');
		} catch (CopilotException $e) {
			self::assertSame('forbidden', $e->getErrorCode());
			self::assertSame(403, $e->getHttpStatus());
		}
	}//end testACallerWithoutAppAccessGetsNoPlanAndNoKnowledge()

	// -------------------------------------------------------------------
	// plan() with a requirements document (ai-copilot-documents-and-code-help REQ-BQCH-005)
	// -------------------------------------------------------------------

	/**
	 * The SUT with a document reader over a user folder that holds the given files for alice.
	 *
	 * @param array<int, File> $files File id => file.
	 *
	 * @return CopilotService
	 */
	private function makeServiceWithDocuments(array $files): CopilotService {
		$folder = $this->createMock(Folder::class);
		$folder->method('getById')->willReturnCallback(
			static fn (int $id): array => (isset($files[$id]) === true ? [$files[$id]] : [])
		);
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->with('alice')->willReturn($folder);

		$logger = $this->createMock(LoggerInterface::class);

		return new CopilotService(
			container: $this->container,
			logger: $logger,
			objectService: $this->objectService,
			userManager: $this->userManager,
			groupManager: $this->groupManager,
			permissionResolver: new PermissionResolver(groupManager: $this->groupManager, logger: $logger),
			toolProvider: $this->toolProvider,
			plan: new CopilotPlanTools(planValidator: new CopilotPlanValidator(), promptBuilder: new CopilotPromptBuilder(toolProvider: $this->toolProvider), appDeletionService: $this->deletionService, agentRunLogger: $this->agentRunLogger),
			optional: new CopilotOptionalServices(documentReader: new CopilotDocumentReader(rootFolder: $root))
		);
	}//end makeServiceWithDocuments()

	/**
	 * A file with this name, mimetype and text.
	 *
	 * @param string $name     The file name.
	 * @param string $mimetype The mimetype.
	 * @param string $text     The content.
	 *
	 * @return File&MockObject
	 */
	private function documentFile(string $name, string $mimetype, string $text): File&MockObject {
		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn($name);
		$file->method('getMimetype')->willReturn($mimetype);
		$file->method('getSize')->willReturn(strlen($text));
		$file->method('getContent')->willReturn($text);
		$file->method('isReadable')->willReturn(true);
		return $file;
	}//end documentFile()

	/**
	 * The plan reads the document as the user, puts its text in the prompt, accepts an empty brief and names the file.
	 *
	 * @return void
	 */
	public function testPlanReadsADocumentIntoThePrompt(): void {
		$this->wireTaskProcessingManager();
		$this->taskManager->method('getAvailableTaskTypes')->willReturn([TextToText::ID => []]);
		$prompts = [];
		$this->taskManager->method('scheduleTask')->willReturnCallback(
			function (Task $task) use (&$prompts): void {
				$prompts[] = $task->getInput()['input'];
				$task->setId(1);
			}
		);
		$done = new Task(TextToText::ID, ['input' => 'x'], 'buildiq', 'alice');
		$done->setStatus(Task::STATUS_SUCCESSFUL);
		$done->setOutput(['output' => json_encode(['summary' => 'Garden permits', 'steps' => [['tool' => 'buildiq.createApp', 'arguments' => ['slug' => 'tuin', 'name' => 'Tuin']]]])]);
		$this->taskManager->method('getTask')->willReturn($done);

		$service = $this->makeServiceWithDocuments([42 => $this->documentFile('Eisen tuinvergunning.md', 'application/octet-stream', "# Eisen\nAanvragers volgen hun aanvraag.")]);
		$result = $service->plan(brief: '', appSlug: null, userId: 'alice', options: ['documentFileId' => 42]);

		self::assertSame(['fileId' => 42, 'name' => 'Eisen tuinvergunning.md'], $result['document']);
		self::assertCount(1, $prompts);
		self::assertStringContainsString("Requirements document \"Eisen tuinvergunning.md\":\n# Eisen\nAanvragers volgen hun aanvraag.", $prompts[0]);
		self::assertStringContainsString('Build the app this requirements document describes.', $prompts[0]);
	}//end testPlanReadsADocumentIntoThePrompt()

	/**
	 * A file the user cannot read is 404 and no text task is scheduled.
	 *
	 * @return void

	 * @spec openspec/specs/ai-copilot/spec.md#scenario-someone-elses-file-is-not-read
	 */
	public function testPlanAnswers404ForAnUnreadableDocument(): void {
		$this->wireTaskProcessingManager();
		$this->taskManager->method('getAvailableTaskTypes')->willReturn([TextToText::ID => []]);
		$this->taskManager->expects(self::never())->method('scheduleTask');

		try {
			$this->makeServiceWithDocuments([])->plan(brief: 'An app', appSlug: null, userId: 'alice', options: ['documentFileId' => 999]);
			self::fail('An unreadable document must be refused.');
		} catch (CopilotException $e) {
			self::assertSame(404, $e->getHttpStatus());
			self::assertSame('not_found', $e->getErrorCode());
			self::assertSame('The document could not be found.', $e->getMessage());
		}
	}//end testPlanAnswers404ForAnUnreadableDocument()

	/**
	 * A type that cannot be read yet is refused naming the accepted types, before the model.
	 *
	 * @return void

	 * @spec openspec/specs/ai-copilot/spec.md#scenario-a-pdf-is-refused-naming-the-types-that-work
	 */
	public function testPlanRefusesAnUnsupportedDocumentType(): void {
		$this->wireTaskProcessingManager();
		$this->taskManager->method('getAvailableTaskTypes')->willReturn([TextToText::ID => []]);
		$this->taskManager->expects(self::never())->method('scheduleTask');

		try {
			$this->makeServiceWithDocuments([7 => $this->documentFile('Eisen.pdf', 'application/pdf', '%PDF')])
				->plan(brief: 'An app', appSlug: null, userId: 'alice', options: ['documentFileId' => 7]);
			self::fail('A PDF must be refused until OpenRegister serves its text.');
		} catch (CopilotException $e) {
			self::assertSame(422, $e->getHttpStatus());
			self::assertSame('unsupported_document', $e->getErrorCode());
			self::assertStringContainsString('plain text (.txt) or Markdown (.md)', $e->getMessage());
		}
	}//end testPlanRefusesAnUnsupportedDocumentType()

	/**
	 * A document over 60,000 characters is refused naming the limit, never cut.
	 *
	 * @return void

	 * @spec openspec/specs/ai-copilot/spec.md#scenario-a-long-document-is-refused-not-cut
	 */
	public function testPlanRefusesAnOversizedDocument(): void {
		$this->wireTaskProcessingManager();
		$this->taskManager->method('getAvailableTaskTypes')->willReturn([TextToText::ID => []]);
		$this->taskManager->expects(self::never())->method('scheduleTask');

		try {
			$this->makeServiceWithDocuments([8 => $this->documentFile('Eisen.txt', 'text/plain', str_repeat('é', 60001))])
				->plan(brief: 'An app', appSlug: null, userId: 'alice', options: ['documentFileId' => 8]);
			self::fail('An oversized document must be refused.');
		} catch (CopilotException $e) {
			self::assertSame(422, $e->getHttpStatus());
			self::assertSame('document_too_long', $e->getErrorCode());
			self::assertStringContainsString('60,000 characters', $e->getMessage());
			self::assertSame(['maxCharacters' => 60000], $e->getContext());
		}
	}//end testPlanRefusesAnOversizedDocument()

	/**
	 * Without a document an empty brief is still refused.
	 *
	 * @return void
	 */
	public function testPlanStillRefusesAnEmptyBriefWithoutADocument(): void {
		$this->wireTaskProcessingManager();
		$this->taskManager->method('getAvailableTaskTypes')->willReturn([TextToText::ID => []]);

		$this->expectExceptionMessage('Brief must be between 1 and 2000 characters.');

		$this->makeServiceWithDocuments([])->plan(brief: '', appSlug: null, userId: 'alice');
	}//end testPlanStillRefusesAnEmptyBriefWithoutADocument()

	/**
	 * The plan answer carries the validated stories; a story pointing at a non-page step is 422.
	 *
	 * @return void
	 */
	public function testPlanCarriesItsStoriesAndRefusesABadOne(): void {
		$this->wireTaskProcessingManager();
		$this->taskManager->method('getAvailableTaskTypes')->willReturn([TextToText::ID => []]);
		$story = ['id' => 's1', 'role' => 'a member', 'goal' => 'borrow a tool', 'servedBy' => [0]];
		$this->wireSuccessfulLlmReply(
			json_encode(
				[
					'summary' => 'A tool library',
					'stories' => [$story],
					'steps' => [['tool' => 'buildiq.createApp', 'arguments' => ['slug' => 'tool-library', 'name' => 'Tool Library']]],
				]
			)
		);

		try {
			$this->makeService()->plan(brief: 'A tool library', appSlug: null, userId: 'alice');
			self::fail('A story served by a createApp step must be refused.');
		} catch (CopilotException $e) {
			self::assertSame('plan_invalid', $e->getErrorCode());
			self::assertSame('Story 0: servedBy 0 does not point at a schema or page step.', $e->getMessage());
		}
	}//end testPlanCarriesItsStoriesAndRefusesABadOne()

	/**
	 * A plan without stories answers an empty list.
	 *
	 * @return void
	 */
	public function testAPlanWithoutStoriesAnswersAnEmptyList(): void {
		$this->wireTaskProcessingManager();
		$this->taskManager->method('getAvailableTaskTypes')->willReturn([TextToText::ID => []]);
		$this->wireSuccessfulLlmReply(json_encode(['summary' => 'x', 'steps' => [['tool' => 'buildiq.createApp', 'arguments' => ['slug' => 'tool-library', 'name' => 'Tool Library']]]]));

		self::assertSame([], $this->makeService()->plan(brief: 'x', appSlug: null, userId: 'alice')['stories']);
	}//end testAPlanWithoutStoriesAnswersAnEmptyList()

	/**
	 * A plan's stories reach the createApp step with each servedBy index named, and the answer keeps them.
	 *
	 * @return void
	 */
	public function testTheCreateAppStepCarriesTheNamedStories(): void {
		$this->wireTaskProcessingManager();
		$this->taskManager->method('getAvailableTaskTypes')->willReturn([TextToText::ID => []]);
		$story = ['id' => 's1', 'role' => 'a member', 'goal' => 'see the tools', 'servedBy' => [1]];
		$this->wireSuccessfulLlmReply(
			json_encode(
				[
					'summary' => 'A tool library',
					'stories' => [$story],
					'steps' => [
						['tool' => 'buildiq.createApp', 'arguments' => ['slug' => 'tool-library', 'name' => 'Tool Library']],
						['tool' => 'buildiq.upsertPage', 'arguments' => ['appSlug' => 'tool-library', 'pageId' => 'tools', 'title' => 'Tools', 'type' => 'index', 'route' => '/tools']],
					],
				]
			)
		);

		$result = $this->makeService()->plan(brief: 'A tool library', appSlug: null, userId: 'alice');

		self::assertSame([$story], $result['stories']);
		self::assertSame(
			[['id' => 's1', 'role' => 'a member', 'goal' => 'see the tools', 'servedBy' => [['kind' => 'page', 'id' => 'tools', 'title' => 'Tools']]]],
			$result['steps'][0]['arguments']['stories']
		);
		self::assertArrayNotHasKey('stories', $result['steps'][1]['arguments']);
	}//end testTheCreateAppStepCarriesTheNamedStories()
	/**
	 * A matcher for the `run` array handed to AgentRunLogger::log(): every given key must hold
	 * (a callable value is called with the key's value, anything else must be identical).
	 *
	 * @param array<string, mixed> $expected The keys the run must carry.
	 *
	 * @return \PHPUnit\Framework\Constraint\Callback
	 */
	private static function runLike(array $expected): \PHPUnit\Framework\Constraint\Callback {
		return self::callback(
			static function (array $run) use ($expected): bool {
				foreach ($expected as $key => $want) {
					$have = ($run[$key] ?? null);
					$ok = (is_callable($want) === true) ? (bool)$want($have) : $have === $want;
					if ($ok === false) {
						return false;
					}
				}

				return true;
			}
		);
	}//end runLike()

}//end class
