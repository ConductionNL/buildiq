<?php

/**
 * Failure, fallback and normalisation branches of CopilotService.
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

use OCA\Buildiq\Exception\CopilotException;
use OCA\Buildiq\Mcp\BuildiqToolProvider;
use OCA\Buildiq\Service\AgentRunLogger;
use OCA\Buildiq\Service\ApplicationDeletionService;
use OCA\Buildiq\Service\Copilot\AgentKnowledgeReader;
use OCA\Buildiq\Service\Copilot\CopilotPlanTools;
use OCA\Buildiq\Service\Copilot\CopilotOptionalServices;
use OCA\Buildiq\Service\Copilot\CopilotPlanValidator;
use OCA\Buildiq\Service\Copilot\CopilotPromptBuilder;
use OCA\Buildiq\Service\Copilot\CopilotTextTask;
use OCA\Buildiq\Service\Copilot\ManifestStepApplier;
use OCA\Buildiq\Service\CopilotService;
use OCA\Buildiq\Service\PermissionResolver;
use OCA\Buildiq\Support\ApplicationStories;
use OCA\Buildiq\Service\ManifestDataBinding;
use OCA\Buildiq\Support\ManifestRoute;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\Buildiq\Support\SlugSearch;
use OCA\Buildiq\Tests\Support\FunctionShadow;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\AuditTrailMapper;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\TaskProcessing\IManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use RuntimeException;

/**
 * Branches of CopilotService the plan/execute tests do not reach.
 */
#[CoversClass(CopilotService::class)]
#[UsesClass(CopilotOptionalServices::class)]
#[UsesClass(CopilotException::class)]
#[UsesClass(PermissionResolver::class)]
#[UsesClass(CopilotPlanValidator::class)]
#[UsesClass(CopilotPromptBuilder::class)]
#[UsesClass(CopilotTextTask::class)]
#[UsesClass(AgentKnowledgeReader::class)]
#[UsesClass(ApplicationStories::class)]
#[UsesClass(ManifestDataBinding::class)]
#[UsesClass(ManifestRoute::class)]
#[UsesClass(ObjectRecord::class)]
#[UsesClass(SlugSearch::class)]
#[UsesClass(\OCA\Buildiq\Kernel\Values\VersionRegisterSlug::class)]
#[UsesClass(\OCA\Buildiq\Support\VersionBinding::class)]
class CopilotServiceBranchesCoverageTest extends TestCase {

	/**
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface&MockObject $objectService;

	/**
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * @var IUserManager&MockObject
	 */
	private IUserManager&MockObject $userManager;

	/**
	 * @var ApplicationDeletionService&MockObject
	 */
	private ApplicationDeletionService&MockObject $deletion;

	/**
	 * @var CopilotTextTask&MockObject
	 */
	private CopilotTextTask&MockObject $textTask;

	/**
	 * Shared doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->objectService = $this->createMock(ObjectServiceInterface::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->deletion = $this->createMock(ApplicationDeletionService::class);
		$this->textTask = $this->createMock(CopilotTextTask::class);
	}//end setUp()

	/**
	 * The service under test.
	 *
	 * @param AuditTrailMapper|null     $audit     The audit-trail mapper, if any.
	 * @param AgentKnowledgeReader|null $knowledge The knowledge reader, if any.
	 *
	 * @return CopilotService
	 */
	private function service(?AuditTrailMapper $audit = null, ?AgentKnowledgeReader $knowledge = null): CopilotService {
		$groups = $this->createMock(IGroupManager::class);
		$toolProvider = $this->createMock(BuildiqToolProvider::class);
		$toolProvider->method('getToolDescriptors')->willReturn([]);

		return new CopilotService(
			container: $this->createMock(ContainerInterface::class),
			logger: $this->logger,
			objectService: $this->objectService,
			userManager: $this->userManager,
			groupManager: $groups,
			permissionResolver: new PermissionResolver(groupManager: $groups, logger: $this->createMock(LoggerInterface::class)),
			toolProvider: $toolProvider,
			plan: new CopilotPlanTools(planValidator: new CopilotPlanValidator(), promptBuilder: new CopilotPromptBuilder(toolProvider: $toolProvider), appDeletionService: $this->deletion, agentRunLogger: $this->createMock(AgentRunLogger::class)),
			optional: new CopilotOptionalServices(auditTrailMapper: $audit, textTask: $this->textTask, knowledgeReader: $knowledge)
		);
	}//end service()

	/**
	 * Call a private method of the service.
	 *
	 * @param CopilotService $service The service.
	 * @param string         $method  The method name.
	 * @param mixed          ...$args The named arguments.
	 *
	 * @return mixed
	 */
	private static function call(CopilotService $service, string $method, mixed ...$args): mixed {
		$reflection = new ReflectionMethod(CopilotService::class, $method);
		return $reflection->invoke($service, ...$args);
	}//end call()

	/**
	 * Run a private method of the manifest step applier.
	 *
	 * @param ManifestStepApplier $applier The applier.
	 * @param string              $method  The private method name.
	 * @param mixed               ...$args The named arguments.
	 *
	 * @return mixed
	 */
	private static function callApplier(ManifestStepApplier $applier, string $method, mixed ...$args): mixed {
		$reflection = new ReflectionMethod(ManifestStepApplier::class, $method);
		return $reflection->invoke($applier, ...$args);
	}//end callApplier()

	/**
	 * Run a private method that must throw a CopilotException, and return it.
	 *
	 * @param CopilotService $service The service.
	 * @param string         $method  The method name.
	 * @param mixed          ...$args The named arguments.
	 *
	 * @return CopilotException
	 */
	private static function refusal(CopilotService $service, string $method, mixed ...$args): CopilotException {
		try {
			self::call($service, $method, ...$args);
		} catch (CopilotException $e) {
			return $e;
		}

		self::fail('Expected a CopilotException from ' . $method);
	}//end refusal()

	/**
	 * A provider whose task-type list throws reads as no provider; a manager-less server as unsupported.
	 *
	 * @return void
	 */
	public function testHealthWhenTheProviderListFails(): void {
		$manager = $this->createMock(IManager::class);
		$manager->method('getAvailableTaskTypes')->willThrowException(new RuntimeException('boom'));
		$this->textTask->method('manager')->willReturnOnConsecutiveCalls($manager, null);
		$this->logger->expects(self::once())->method('warning')->with('Buildiq Copilot: getAvailableTaskTypes failed: boom');

		$service = $this->service();
		self::assertSame(['available' => false, 'reason' => 'no_provider'], $service->health());
		self::assertSame(['available' => false, 'reason' => 'unsupported_server'], $service->health());
	}//end testHealthWhenTheProviderListFails()

	/**
	 * A plan request on a server without a task manager is a 503.
	 *
	 * @return void
	 */
	public function testRequestPlanWithoutManagerIsUnsupported(): void {
		$this->textTask->method('manager')->willReturn(null);

		$e = self::refusal($this->service(), 'requestPlanFromLlm', brief: 'x', appSlug: null, userId: 'u', promptContext: ['targetContext' => null]);

		self::assertSame('unsupported_server', $e->getErrorCode());
		self::assertSame(503, $e->getHttpStatus());
	}//end testRequestPlanWithoutManagerIsUnsupported()

	/**
	 * A transport failure is a 502 provider_error carrying the provider's message.
	 *
	 * @return void
	 */
	public function testRunPlanAttemptProviderFailure(): void {
		$this->textTask->method('run')->willThrowException(new RuntimeException('connection refused'));

		$e = self::refusal($this->service(), 'runPlanAttempt', manager: new \stdClass(), request: ['prompt' => 'p', 'userId' => 'u']);

		self::assertSame('provider_error', $e->getErrorCode());
		self::assertSame(502, $e->getHttpStatus());
		self::assertSame(['providerMessage' => 'connection refused'], $e->getContext());
	}//end testRunPlanAttemptProviderFailure()

	/**
	 * Fenced JSON is unwrapped; JSON without steps is not a plan.
	 *
	 * @return void
	 */
	public function testRunPlanAttemptParsesFencedJsonAndRefusesAStepless(): void {
		$this->textTask->method('run')->willReturnOnConsecutiveCalls(
			"```json\n{\"steps\": []}\n```",
			'{"summary": "x"}'
		);
		$service = $this->service();

		self::assertSame([['steps' => []], "```json\n{\"steps\": []}\n```", ''], self::call($service, 'runPlanAttempt', manager: new \stdClass(), request: ['prompt' => 'p', 'userId' => 'u']));
		self::assertSame(
			[null, '{"summary": "x"}', 'Decoded JSON is not a plan object with a "steps" array.'],
			self::call($service, 'runPlanAttempt', manager: new \stdClass(), request: ['prompt' => 'p', 'userId' => 'u'])
		);
	}//end testRunPlanAttemptParsesFencedJsonAndRefusesAStepless()

	/**
	 * The prompt, user and app slug of the request reach the text task unchanged.
	 *
	 * @return void
	 */
	public function testRunPlanAttemptForwardsTheRequestToTheTextTask(): void {
		$manager = new \stdClass();
		$this->textTask->expects(self::once())->method('run')
			->with($manager, 'the prompt', 'alice', ['appSlug' => 'my-app'])
			->willReturn('{"steps": []}');

		self::call($this->service(), 'runPlanAttempt', manager: $manager, request: ['prompt' => 'the prompt', 'userId' => 'alice', 'appSlug' => 'my-app']);
	}//end testRunPlanAttemptForwardsTheRequestToTheTextTask()

	/**
	 * A non-Copilot failure becomes a logged 422 execution_failed with the rollback report.
	 *
	 * @return void
	 */
	public function testDispatchFailureWrapsAnUnexpectedError(): void {
		$this->logger->expects(self::once())->method('error');
		$cause = new RuntimeException('db');

		$e = self::call($this->service(), 'dispatchFailure', error: $cause, rollback: ['deletedApp' => 'x']);

		self::assertSame('execution_failed', $e->getErrorCode());
		self::assertSame(422, $e->getHttpStatus());
		self::assertSame(['rollback' => ['deletedApp' => 'x']], $e->getContext());
		self::assertSame($cause, $e->getPrevious());
	}//end testDispatchFailureWrapsAnUnexpectedError()

	/**
	 * Without a document reader a picked document is not found.
	 *
	 * @return void
	 */
	public function testReadDocumentWithoutReaderIsNotFound(): void {
		$e = self::refusal($this->service(), 'readDocument', fileId: 7, userId: 'u');

		self::assertSame('not_found', $e->getErrorCode());
		self::assertSame(404, $e->getHttpStatus());
	}//end testReadDocumentWithoutReaderIsNotFound()

	/**
	 * An agent lookup that throws is the same as no agent: 404.
	 *
	 * @return void
	 */
	public function testRequireAgentWhenLookupThrows(): void {
		$this->objectService->method('find')->willThrowException(new RuntimeException('gone'));

		$e = self::refusal($this->service(), 'requireAgent', agentId: 'a-1');

		self::assertSame(404, $e->getHttpStatus());
	}//end testRequireAgentWhenLookupThrows()

	/**
	 * A caller that does not resolve to a user is refused a write.
	 *
	 * @return void
	 */
	public function testWriteRoleWithoutUserIsForbidden(): void {
		$this->userManager->method('get')->willReturn(null);

		$e = self::refusal($this->service(), 'assertWriteRoleOnApp', app: ['slug' => 'a'], userId: 'ghost');

		self::assertSame('forbidden', $e->getErrorCode());
		self::assertSame(403, $e->getHttpStatus());
	}//end testWriteRoleWithoutUserIsForbidden()

	/**
	 * The admin-bypass record falls back to the log when the object cannot be found, when there
	 * is no audit mapper, and logs critically when the audit write fails.
	 *
	 * @return void
	 */
	public function testAdminBypassRecordFallbacks(): void {
		$app = ['slug' => 'my-app', 'uuid' => 'app-1'];

		$this->objectService->method('find')->willThrowException(new RuntimeException('no'));
		$audit = $this->createMock(AuditTrailMapper::class);
		$audit->expects(self::never())->method('recordObjectEvent');
		$this->logger->expects(self::once())->method('info')->with('Buildiq Copilot: rbac.admin_bypass', self::anything());
		self::call($this->service(audit: $audit), 'recordCopilotBypass', app: $app, userId: 'admin');
	}//end testAdminBypassRecordFallbacks()

	/**
	 * A failing audit-trail write is logged as critical, not thrown.
	 *
	 * @return void
	 */
	public function testAdminBypassAuditWriteFailureIsCritical(): void {
		$this->objectService->method('find')->willReturn($this->createMock(ObjectEntity::class));
		$audit = $this->createMock(AuditTrailMapper::class);
		$audit->method('recordObjectEvent')->willThrowException(new RuntimeException('audit down'));
		$this->logger->expects(self::once())->method('critical')
			->with('Buildiq Copilot: rbac.admin_bypass audit-trail write failed', self::callback(static fn (array $c): bool => $c['exception'] === 'audit down'));
		$this->logger->expects(self::never())->method('info');

		self::call($this->service(audit: $audit), 'recordCopilotBypass', app: ['slug' => 'my-app', 'uuid' => 'app-1'], userId: 'admin');
	}//end testAdminBypassAuditWriteFailureIsCritical()

	/**
	 * The baseline manifest is empty for an unknown app or an unknown version, and the stored one otherwise.
	 *
	 * @return void
	 */
	public function testBaselineManifestLookups(): void {
		$empty = ['version' => '1.0.0', 'menu' => [], 'pages' => []];
		$this->objectService->method('searchObjectsBySlug')->willReturnOnConsecutiveCalls(
			[],
			[['uuid' => 'app-1', 'slug' => 'a']],
			[],
			[['uuid' => 'app-1', 'slug' => 'a']],
			[['slug' => 'development', 'manifest' => ['pages' => [['id' => 'p']]]]]
		);
		$service = $this->service();

		self::assertSame($empty, self::call($service, 'loadBaselineManifest', appSlug: null, versionSlug: 'development'));
		self::assertSame($empty, self::call($service, 'loadBaselineManifest', appSlug: 'a', versionSlug: 'development'));
		self::assertSame($empty, self::call($service, 'loadBaselineManifest', appSlug: 'a', versionSlug: 'development'));
		self::assertSame(['pages' => [['id' => 'p']]], self::call($service, 'loadBaselineManifest', appSlug: 'a', versionSlug: 'development'));
	}//end testBaselineManifestLookups()

	/**
	 * The manifest caps: size, menu items and widgets on the touched page.
	 *
	 * @return void
	 */
	public function testManifestCaps(): void {
		$service = new ManifestStepApplier();

		self::assertSame('Manifest exceeds maximum size of 256 KB.', self::callApplier($service, 'manifestCapViolation', manifest: ['blob' => str_repeat('x', 262145)], pageId: ''));
		self::assertSame('Manifest exceeds maximum of 30 menu items.', self::callApplier($service, 'manifestCapViolation', manifest: ['menu' => array_fill(0, 31, ['id' => 'm'])], pageId: ''));

		$pages = ['pages' => ['nope', ['id' => 'Other'], ['id' => 'Home', 'config' => ['widgets' => array_fill(0, 51, ['type' => 'kpi'])]]]];
		self::assertSame('Page exceeds maximum of 50 widgets.', self::callApplier($service, 'manifestCapViolation', manifest: $pages, pageId: 'home'));
		self::assertNull(self::callApplier($service, 'manifestCapViolation', manifest: $pages, pageId: 'other'));
	}//end testManifestCaps()

	/**
	 * Steps are ordered createApp first, promoteVersion last, the rest in between.
	 *
	 * @return void
	 */
	public function testOrderStepsPutsPromotionLast(): void {
		$steps = [
			['tool' => 'buildiq.promoteVersion', 'n' => 1],
			['tool' => 'buildiq.upsertPage', 'n' => 2],
			['tool' => 'buildiq.createApp', 'n' => 3],
		];

		$ordered = self::call($this->service(), 'orderSteps', steps: $steps);

		self::assertSame([3, 2, 1], array_column($ordered, 'n'));
	}//end testOrderStepsPutsPromotionLast()

	/**
	 * The rollback skips snapshots without a version, reports a restore that fails, and reports
	 * the created app as orphaned when its delete fails.
	 *
	 * @return void
	 */
	public function testRollbackReportsWhatResisted(): void {
		$this->objectService->expects(self::once())->method('saveObject')
			->with(
				['slug' => 'development', 'manifest' => ['pages' => []]],
				self::callback(static fn (ObjectSaveOptions $o): bool => $o->uuid === 'v-1')
			)
			->willThrowException(new RuntimeException('locked'));
		$this->deletion->method('deleteApplicationAndData')->willThrowException(new RuntimeException('nope'));
		$this->logger->expects(self::exactly(2))->method('error');

		$report = self::call(
			$this->service(),
			'rollback',
			snapshots: [
				['appSlug' => 'a', 'versionSlug' => 'production', 'version' => null, 'manifest' => null],
				['appSlug' => 'a', 'versionSlug' => 'development', 'version' => ['uuid' => 'v-1', 'id' => 'v-1', 'slug' => 'development'], 'manifest' => ['pages' => []]],
			],
			dispatch: ['createdAppUuid' => 'app-9', 'createdAppSlug' => 'new-app']
		);

		self::assertSame(['deletedApp' => '', 'restoreFailures' => ['a@development'], 'orphaned' => ['application new-app']], $report);
	}//end testRollbackReportsWhatResisted()

	/**
	 * A snapshot of an existing version keeps its manifest for the rollback;
	 * a version that is not there snapshots no manifest.
	 *
	 * @return void
	 */
	public function testASnapshotKeepsTheVersionsManifest(): void {
		$version = ['uuid' => 'v-1', 'id' => 'v-1', 'slug' => 'development', 'manifest' => ['pages' => [['id' => 'home']]]];
		$this->objectService->method('searchObjectsBySlug')->willReturnOnConsecutiveCalls(
			[['id' => 'app-1', 'uuid' => 'app-1', 'slug' => 'a']],
			[$version],
			[]
		);

		self::assertSame(
			['appSlug' => 'a', 'versionSlug' => 'development', 'version' => $version, 'manifest' => ['pages' => [['id' => 'home']]]],
			self::call($this->service(), 'snapshotOf', appSlug: 'a', versionSlug: 'development')
		);
		self::assertSame(
			['appSlug' => 'b', 'versionSlug' => 'development', 'version' => null, 'manifest' => null],
			self::call($this->service(), 'snapshotOf', appSlug: 'b', versionSlug: 'development')
		);
	}//end testASnapshotKeepsTheVersionsManifest()

	/**
	 * Stories attach to the createApp step; a plan with stories but no createApp is unchanged.
	 *
	 * @return void
	 */
	public function testStoriesWithoutCreateAppLeaveThePlanAlone(): void {
		$plan = ['stories' => [['role' => 'r', 'goal' => 'g']], 'steps' => [['tool' => 'buildiq.upsertPage', 'arguments' => []]]];

		self::assertSame($plan, self::call($this->service(), 'attachStoriesToCreateApp', plan: $plan));
	}//end testStoriesWithoutCreateAppLeaveThePlanAlone()

	/**
	 * The target version fills only version-scoped steps that name none.
	 *
	 * @return void
	 */
	public function testApplyTargetVersionSkipsOtherTools(): void {
		$plan = ['steps' => [
			['tool' => 'buildiq.createApp', 'arguments' => ['slug' => 'a']],
			['tool' => 'buildiq.upsertPage', 'arguments' => ['appSlug' => 'a']],
			['tool' => 'buildiq.upsertPage', 'arguments' => ['appSlug' => 'a', 'versionSlug' => 'production']],
		]];

		$result = self::call($this->service(), 'applyTargetVersion', plan: $plan, versionSlug: 'staging');

		self::assertSame(['slug' => 'a'], $result['steps'][0]['arguments']);
		self::assertSame('staging', $result['steps'][1]['arguments']['versionSlug']);
		self::assertSame('production', $result['steps'][2]['arguments']['versionSlug']);
	}//end testApplyTargetVersionSkipsOtherTools()

	/**
	 * Normalisation leaves non-array steps and arguments alone, binds a form to the schema its
	 * submitHandler names (dropping the handler when the page already names one), fills required
	 * fields only when the config has a field list, and treats an empty versionSlug as development.
	 *
	 * @return void
	 */
	public function testNormalisePlanEdgeCases(): void {
		$this->objectService->method('searchObjectsBySlug')->willReturn([]);
		$plan = ['steps' => [
			'not-a-step',
			['tool' => 'buildiq.upsertPage', 'arguments' => 'not-args'],
			['tool' => 'buildiq.upsertSchema', 'arguments' => ['slug' => '', 'appSlug' => 'a']],
			['tool' => 'buildiq.upsertSchema', 'arguments' => ['slug' => 'Loan', 'appSlug' => 'a', 'versionSlug' => '', 'required' => ['member', ' ', 3]]],
			['tool' => 'buildiq.upsertPage', 'arguments' => ['appSlug' => 'a', 'versionSlug' => '', 'type' => 'form', 'route' => '/f', 'config' => ['submitHandler' => 'loan', 'schema' => 'loan']]],
			['tool' => 'buildiq.upsertPage', 'arguments' => ['appSlug' => 'a', 'type' => 'form', 'route' => '/g', 'config' => ['submitHandler' => 'loan', 'fields' => [['key' => 'member'], ['key' => 'x']]]]],
		]];

		$result = self::call($this->service(), 'normalisePlan', plan: $plan);
		$steps = $result['steps'];

		self::assertSame('not-a-step', $steps[0]);
		self::assertSame('not-args', $steps[1]['arguments']);
		$first = $steps[4]['arguments']['config'];
		self::assertArrayNotHasKey('submitHandler', $first);
		self::assertStringEndsWith('loan', $first['schema']);
		$second = $steps[5]['arguments']['config'];
		self::assertArrayNotHasKey('submitHandler', $second);
		self::assertStringEndsWith('loan', $second['schema']);
		self::assertSame(['required' => true], $second['fields'][0]['validation']);
		self::assertArrayNotHasKey('validation', $second['fields'][1]);
	}//end testNormalisePlanEdgeCases()

	/**
	 * A binding step without array arguments names no app, so no app is looked up for it.
	 *
	 * @return void
	 */
	public function testBindingStepWithoutArgumentsNamesNoApp(): void {
		$this->objectService->expects(self::never())->method('searchObjectsBySlug');

		self::assertSame([], self::call($this->service(), 'dataRegistersByApp', steps: [['tool' => 'buildiq.addWidget', 'arguments' => 'x']]));
	}//end testBindingStepWithoutArgumentsNamesNoApp()

	/**
	 * Knowledge retrieval is whatever the knowledge reader reports.
	 *
	 * @return void
	 */
	public function testKnowledgeRetrievalFollowsTheReader(): void {
		$reader = $this->createMock(AgentKnowledgeReader::class);
		$reader->method('retrievalAvailable')->willReturnOnConsecutiveCalls(true, false);
		$service = $this->service(knowledge: $reader);

		self::assertTrue($service->knowledgeRetrieval());
		self::assertFalse($service->knowledgeRetrieval());
	}//end testKnowledgeRetrievalFollowsTheReader()

	protected function tearDown(): void {
		FunctionShadow::reset();
		parent::tearDown();
	}//end tearDown()

	/**
	 * On a server without the TaskProcessing manager interface the copilot is unsupported, before any manager is asked for.
	 *
	 * @return void
	 */
	public function testHealthWithoutTheTaskProcessingInterfaceIsUnsupported(): void {
		FunctionShadow::override(
			'interface_exists',
			static fn (array $args, callable $real): bool => $args[0] === 'OCP\\TaskProcessing\\IManager' ? false : $real(...$args)
		);
		$this->textTask->expects(self::never())->method('manager');

		self::assertSame(['available' => false, 'reason' => 'unsupported_server'], $this->service()->health());
	}//end testHealthWithoutTheTaskProcessingInterfaceIsUnsupported()

	/**
	 * An authored schema is keyed by the version its step names, and by `development` when the step names none or an empty one.
	 *
	 * @return void
	 */
	public function testAuthoredSchemasAreKeyedByTheirStepVersion(): void {
		$steps = [
			['tool' => 'buildiq.upsertSchema', 'arguments' => ['slug' => 'Case', 'appSlug' => 'crm', 'versionSlug' => 'production']],
			['tool' => 'buildiq.upsertSchema', 'arguments' => ['slug' => 'lead', 'appSlug' => 'crm', 'versionSlug' => '']],
			['tool' => 'buildiq.upsertSchema', 'arguments' => ['slug' => 'note', 'appSlug' => 'crm']],
		];

		$slugs = self::call($this->service(), 'authoredSchemaSlugs', $steps);

		self::assertSame(['case'], array_keys($slugs['crm@production']));
		self::assertSame(['lead', 'note'], array_keys($slugs['crm@development']));
	}//end testAuthoredSchemasAreKeyedByTheirStepVersion()
}//end class
