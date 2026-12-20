<?php

/**
 * Unit tests for AutomationApprovalTriggerListener.
 *
 * Covers automation-approval-steps task 1.3 / spec REQ-AUTD-004 scenario
 * "Trigger firing initialises an approval step": an object-created event
 * matching an enabled automation's `approval` action calls
 * `TaskSequenceService::provision()`; a non-matching event, a disabled
 * automation, and an already-initialised object are all no-ops.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Listener
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/automation-approval-steps/tasks.md#6.1
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Listener;

use OCA\Buildiq\Kernel\Contracts\AutomationRunRecorderInterface;
use OCA\Buildiq\Listener\AutomationApprovalTriggerListener;
use OCA\Buildiq\Service\AutomationRunLog;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Db\TaskSequenceMapper;
use OCA\OpenRegister\Event\ObjectCreatedEvent;
use OCA\OpenRegister\Kernel\Contracts\RegisterSchemaRef;
use OCA\OpenRegister\Service\ApprovalChainAnnotationInstaller;
use OCA\OpenRegister\Service\Lifecycle\TransitionMove;
use OCA\OpenRegister\Service\Task\ResolvedChain;
use OCA\OpenRegister\Service\Task\SequenceAnchor;
use OCA\OpenRegister\Service\Task\TaskSequenceService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/**
 * Tests for {@see AutomationApprovalTriggerListener}.
 */
final class AutomationApprovalTriggerListenerTest extends TestCase {
	/**
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface&MockObject $objectService;

	/**
	 * @var SchemaMapper&MockObject
	 */
	private SchemaMapper&MockObject $schemaMapper;

	/**
	 * @var ApprovalChainAnnotationInstaller&MockObject
	 */
	private ApprovalChainAnnotationInstaller&MockObject $annotationInstaller;

	/**
	 * @var TaskSequenceMapper&MockObject
	 */
	private TaskSequenceMapper&MockObject $sequenceMapper;

	/**
	 * @var TaskSequenceService&MockObject
	 */
	private TaskSequenceService&MockObject $sequenceService;

	/**
	 * Listener under test.
	 *
	 * @var AutomationApprovalTriggerListener
	 */
	private AutomationApprovalTriggerListener $listener;

	/**
	 * Set up mocks + SUT.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objectService = $this->createMock(ObjectServiceInterface::class);
		$this->schemaMapper = $this->createMock(SchemaMapper::class);
		$this->annotationInstaller = $this->createMock(ApprovalChainAnnotationInstaller::class);
		$this->sequenceMapper = $this->createMock(TaskSequenceMapper::class);
		$this->sequenceService = $this->createMock(TaskSequenceService::class);

		$userSession = $this->createMock(\OCP\IUserSession::class);
		$userSession->method('getUser')->willReturn(null);

		// The listener resolves OpenRegister's object service through the container
		// at USE time rather than injecting it — Nextcloud builds event listeners
		// from the SERVER container, which never carries an app's
		// registerServiceAlias(), so a constructor-injected interface cannot be
		// built at all. The mock is still an ObjectServiceInterface: only the
		// delivery route changed, not the contract under test.
		// Every OpenRegister collaborator now arrives through the container, so
		// the mock has to answer per class name rather than return one service
		// for anything asked of it.
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			function (string $id): object {
				return match ($id) {
					'OCA\\OpenRegister\\Service\\ApprovalChainAnnotationInstaller' => $this->annotationInstaller,
					'OCA\\OpenRegister\\Db\\TaskSequenceMapper' => $this->sequenceMapper,
					'OCA\\OpenRegister\\Service\\Task\\TaskSequenceService' => $this->sequenceService,
					default => $this->objectService,
				};
			}
		);

		$this->listener = new AutomationApprovalTriggerListener(
			$container,
			$this->schemaMapper,
			$userSession,
			new NullLogger(),
		);

	}//end setUp()

	/**
	 * Build a mock ObjectEntity carrying schema slug + uuid.
	 *
	 * @param string $schema The schema slug.
	 * @param string $uuid The object uuid.
	 *
	 * @return ObjectEntity&MockObject
	 */
	private function objectEntity(string $schema, string $uuid): ObjectEntity&MockObject {
		$entity = $this->createMock(ObjectEntity::class);
		$entity->method('getSchema')->willReturn($schema);
		$entity->method('getUuid')->willReturn($uuid);

		return $entity;
	}//end objectEntity()

	/**
	 * Build a mock Schema with a fixed `getId()`.
	 *
	 * @param int $id The fixed id.
	 *
	 * @return Schema&MockObject
	 */
	private function schemaWithId(int $id): Schema&MockObject {
		$schema = $this->createMock(Schema::class);
		$schema->method('getId')->willReturn($id);

		return $schema;
	}//end schemaWithId()

	/**
	 * Build a compiled task template, as ApprovalChainAnnotationInstaller
	 * returns one.
	 *
	 * @param string $templateId The deterministic template id.
	 *
	 * @return array<string, mixed> The compiled template.
	 */
	private function templateFor(string $templateId): array {
		return [
			'templateId' => $templateId,
			'templateVersion' => 1,
			'name' => 'aut-route-permit-application-for-approval',
			'schemaId' => 42,
			'positions' => [['order' => 1, 'role' => 'permit-reviewers']],
		];
	}//end templateFor()

	/**
	 * A matching, enabled automation's compiled chain is initialised for
	 * the fired object's uuid.
	 *
	 * @return void
	 */
	public function testMatchingEnabledAutomationInitialisesChain(): void {
		$automation = [
			'enabled' => true,
			'trigger' => ['type' => 'object-created', 'schema' => 'permit-application'],
			'actions' => [['type' => 'approval', 'assigneeGroup' => 'permit-reviewers']],
			'provenance' => ['approvalChainName' => 'aut-route-permit-application-for-approval'],
		];

		$this->objectService->method('findAll')->willReturn([$automation]);

		$this->schemaMapper->method('find')->willReturn($this->schemaWithId(42));

		$template = $this->templateFor('tpl-permit-7');
		$this->annotationInstaller->method('compile')->willReturn($template);

		$this->sequenceMapper->method('findForAnchor')->willReturn([]);

		$this->sequenceService->expects($this->once())
			->method('provision')
			->with(
				self::callback(callback: static fn (ResolvedChain $chain): bool => $chain->template === $template && $chain->tierPositions === null),
				self::callback(callback: static fn (SequenceAnchor $anchor): bool => $anchor->objectUuid === 'object-uuid-1' && $anchor->requesterId === null)
			);

		$event = new ObjectCreatedEvent($this->objectEntity('permit-application', 'object-uuid-1'));
		$this->listener->handle($event);

	}//end testMatchingEnabledAutomationInitialisesChain()

	/**
	 * A disabled automation is never initialised.
	 *
	 * @return void
	 */
	public function testDisabledAutomationIsSkipped(): void {
		$automation = [
			'enabled' => false,
			'trigger' => ['type' => 'object-created', 'schema' => 'permit-application'],
			'actions' => [['type' => 'approval', 'assigneeGroup' => 'permit-reviewers']],
			'provenance' => ['approvalChainName' => 'aut-x'],
		];

		$this->objectService->method('findAll')->willReturn([$automation]);
		$this->sequenceService->expects($this->never())->method('provision');

		$event = new ObjectCreatedEvent($this->objectEntity('permit-application', 'object-uuid-1'));
		$this->listener->handle($event);

	}//end testDisabledAutomationIsSkipped()

	/**
	 * An automation on a DIFFERENT schema is never initialised.
	 *
	 * @return void
	 */
	public function testNonMatchingSchemaIsSkipped(): void {
		$automation = [
			'enabled' => true,
			'trigger' => ['type' => 'object-created', 'schema' => 'some-other-schema'],
			'actions' => [['type' => 'approval', 'assigneeGroup' => 'permit-reviewers']],
			'provenance' => ['approvalChainName' => 'aut-x'],
		];

		$this->objectService->method('findAll')->willReturn([$automation]);
		$this->sequenceService->expects($this->never())->method('provision');

		$event = new ObjectCreatedEvent($this->objectEntity('permit-application', 'object-uuid-1'));
		$this->listener->handle($event);

	}//end testNonMatchingSchemaIsSkipped()

	/**
	 * Idempotency guard: an object that already has a step for the compiled
	 * chain is NOT re-initialised.
	 *
	 * @return void
	 */
	public function testAlreadyInitialisedObjectIsSkipped(): void {
		$automation = [
			'enabled' => true,
			'trigger' => ['type' => 'object-updated', 'schema' => 'permit-application'],
			'actions' => [['type' => 'approval', 'assigneeGroup' => 'permit-reviewers']],
			'provenance' => ['approvalChainName' => 'aut-x'],
		];

		$this->objectService->method('findAll')->willReturn([$automation]);

		$this->schemaMapper->method('find')->willReturn($this->schemaWithId(42));
		$this->annotationInstaller->method('compile')->willReturn($this->templateFor('tpl-permit-7'));

		// A sequence already exists for (templateId, objectUuid) — the dedupe key
		// the retired (chainId, objectUuid) pair became.
		$this->sequenceMapper->method('findForAnchor')->willReturn([new \stdClass()]);

		$this->sequenceService->expects($this->never())->method('provision');

		$event = new \OCA\OpenRegister\Event\ObjectUpdatedEvent($this->objectEntity('permit-application', 'object-uuid-1'));
		$this->listener->handle($event);

	}//end testAlreadyInitialisedObjectIsSkipped()

	/**
	 * A lifecycle-transition event matches only an automation declaring the
	 * SAME transition action name.
	 *
	 * @return void
	 */
	public function testLifecycleTransitionMatchesOnTransitionName(): void {
		$automation = [
			'enabled' => true,
			'trigger' => ['type' => 'lifecycle-transition', 'schema' => 'permit', 'transition' => 'activate'],
			'actions' => [['type' => 'approval', 'assigneeGroup' => 'ops']],
			'provenance' => ['approvalChainName' => 'aut-activate-needs-approval'],
		];

		$this->objectService->method('findAll')->willReturn([$automation]);

		$this->schemaMapper->method('find')->willReturn($this->schemaWithId(9));
		$this->annotationInstaller->method('compile')->willReturn($this->templateFor('tpl-transition-1'));
		$this->sequenceMapper->method('findForAnchor')->willReturn([]);

		$this->sequenceService->expects($this->once())->method('provision');

		$entity = $this->objectEntity('permit', 'object-uuid-9');
		$event = new \OCA\OpenRegister\Event\ObjectTransitionedEvent(
			object: $entity,
			move: new TransitionMove(action: 'activate', from: 'draft', to: 'active'),
			scope: new RegisterSchemaRef(register: 'buildiq', schema: 'permit'),
		);
		$this->listener->handle($event);

	}//end testLifecycleTransitionMatchesOnTransitionName()
	/**
	 * A chain the schema does not declare compiles to null, and nothing is opened.
	 *
	 * This is the path that used to be "the mapper found no row". It matters
	 * because the listener must not treat an undeclared chain as a reason to
	 * provision an empty sequence.
	 *
	 * @return void
	 */
	public function testUndeclaredChainOpensNoSequence(): void {
		$automation = [
			'enabled' => true,
			'trigger' => ['type' => 'object-created', 'schema' => 'permit-application'],
			'actions' => [['type' => 'approval', 'assigneeGroup' => 'permit-reviewers']],
			'provenance' => ['approvalChainName' => 'aut-not-declared'],
		];

		$this->objectService->method('findAll')->willReturn([$automation]);
		$this->schemaMapper->method('find')->willReturn($this->schemaWithId(42));
		$this->annotationInstaller->method('compile')->willReturn(null);

		$this->sequenceService->expects($this->never())->method('provision');

		$logger = $this->createMock(\Psr\Log\LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			'Buildiq: AutomationApprovalTriggerListener found no approval chain "aut-not-declared" declared on schema "permit-application"'
			. ' — the automation may need recompiling.'
		);

		$this->listenerWithLogger($logger)->handle(
			new ObjectCreatedEvent($this->objectEntity('permit-application', 'object-uuid-1'))
		);

	}//end testUndeclaredChainOpensNoSequence()

	/**
	 * A compiled template with no id opens nothing.
	 *
	 * The template id is the dedupe key. Provisioning against an empty one would
	 * make findForAnchor() match nothing on every subsequent save, so an
	 * object-updated automation would open a fresh sequence each time — the
	 * exact duplicate-spawning this listener guards against.
	 *
	 * @return void
	 */
	public function testTemplateWithoutAnIdOpensNoSequence(): void {
		$automation = [
			'enabled' => true,
			'trigger' => ['type' => 'object-created', 'schema' => 'permit-application'],
			'actions' => [['type' => 'approval', 'assigneeGroup' => 'permit-reviewers']],
			'provenance' => ['approvalChainName' => 'aut-route-permit-application-for-approval'],
		];

		$this->objectService->method('findAll')->willReturn([$automation]);
		$this->schemaMapper->method('find')->willReturn($this->schemaWithId(42));
		$this->annotationInstaller->method('compile')->willReturn(['positions' => []]);

		$this->sequenceService->expects($this->never())->method('provision');

		$this->listener->handle(
			new ObjectCreatedEvent($this->objectEntity('permit-application', 'object-uuid-1'))
		);

	}//end testTemplateWithoutAnIdOpensNoSequence()

	/**
	 * A throwing compiler is logged, not propagated.
	 *
	 * An event listener that lets an exception escape breaks the WRITE that
	 * fired it. That is precisely how the retired-class removal took out object
	 * creation instance-wide, so the degradation is worth asserting rather than
	 * assuming.
	 *
	 * @return void
	 */
	public function testCompilerFailureDoesNotBreakTheWrite(): void {
		$automation = [
			'enabled' => true,
			'trigger' => ['type' => 'object-created', 'schema' => 'permit-application'],
			'actions' => [['type' => 'approval', 'assigneeGroup' => 'permit-reviewers']],
			'provenance' => ['approvalChainName' => 'aut-route-permit-application-for-approval'],
		];

		$this->objectService->method('findAll')->willReturn([$automation]);
		$this->schemaMapper->method('find')->willReturn($this->schemaWithId(42));
		$this->annotationInstaller->method('compile')
			->willThrowException(new \RuntimeException('task engine unavailable'));

		$this->sequenceService->expects($this->never())->method('provision');

		$logger = $this->createMock(\Psr\Log\LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			'Buildiq: AutomationApprovalTriggerListener could not compile approval chain "aut-route-permit-application-for-approval": task engine unavailable'
		);

		$this->listenerWithLogger($logger)->handle(
			new ObjectCreatedEvent($this->objectEntity('permit-application', 'object-uuid-1'))
		);

	}//end testCompilerFailureDoesNotBreakTheWrite()

	/**
	 * A throwing provisioner is logged, not propagated — same reasoning.
	 *
	 * @return void
	 */
	public function testProvisionFailureDoesNotBreakTheWrite(): void {
		$automation = [
			'enabled' => true,
			'trigger' => ['type' => 'object-created', 'schema' => 'permit-application'],
			'actions' => [['type' => 'approval', 'assigneeGroup' => 'permit-reviewers']],
			'provenance' => ['approvalChainName' => 'aut-route-permit-application-for-approval'],
		];

		$this->objectService->method('findAll')->willReturn([$automation]);
		$this->schemaMapper->method('find')->willReturn($this->schemaWithId(42));
		$this->annotationInstaller->method('compile')->willReturn($this->templateFor('tpl-permit-7'));
		$this->sequenceMapper->method('findForAnchor')->willReturn([]);
		$this->sequenceService->method('provision')
			->willThrowException(new \RuntimeException('sequence store down'));

		$this->listener->handle(
			new ObjectCreatedEvent($this->objectEntity('permit-application', 'object-uuid-1'))
		);

		$this->addToAssertionCount(1);

	}//end testProvisionFailureDoesNotBreakTheWrite()

	/**
	 * Build a listener whose logger is a mock, so a test can assert what is logged.
	 *
	 * @param \Psr\Log\LoggerInterface $logger The logger to inject.
	 *
	 * @return AutomationApprovalTriggerListener
	 */
	private function listenerWithLogger(\Psr\Log\LoggerInterface $logger): AutomationApprovalTriggerListener {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			fn (string $id): object => match ($id) {
				'OCA\\OpenRegister\\Service\\ApprovalChainAnnotationInstaller' => $this->annotationInstaller,
				'OCA\\OpenRegister\\Db\\TaskSequenceMapper' => $this->sequenceMapper,
				'OCA\\OpenRegister\\Service\\Task\\TaskSequenceService' => $this->sequenceService,
				default => $this->objectService,
			}
		);

		$userSession = $this->createMock(\OCP\IUserSession::class);
		$userSession->method('getUser')->willReturn(null);

		return new AutomationApprovalTriggerListener($container, $this->schemaMapper, $userSession, $logger);
	}//end listenerWithLogger()

	/**
	 * A matching automation carrying the given provenance.
	 *
	 * @param mixed $provenance The provenance value.
	 *
	 * @return array<string, mixed> The automation row.
	 */
	private function automationWithProvenance(mixed $provenance): array {
		return [
			'enabled' => true,
			'trigger' => ['type' => 'object-created', 'schema' => 'permit-application'],
			'actions' => [['type' => 'approval', 'assigneeGroup' => 'permit-reviewers']],
			'provenance' => $provenance,
		];
	}//end automationWithProvenance()

	/**
	 * An event that is not an object event never scans automations.
	 *
	 * @return void
	 */
	public function testUnrelatedEventScansNothing(): void {
		$this->objectService->expects($this->never())->method('findAll');
		$this->sequenceService->expects($this->never())->method('provision');

		$this->listener->handle(new \OCP\EventDispatcher\Event());

	}//end testUnrelatedEventScansNothing()

	/**
	 * A failing automation scan is logged as a warning and opens nothing.
	 *
	 * @return void
	 */
	public function testAutomationScanFailureIsLoggedAndOpensNothing(): void {
		$this->objectService->method('findAll')->willThrowException(new \RuntimeException('register offline'));
		$this->schemaMapper->expects($this->never())->method('find');
		$this->sequenceService->expects($this->never())->method('provision');

		$logger = $this->createMock(\Psr\Log\LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			'Buildiq: AutomationApprovalTriggerListener could not scan automations: register offline'
		);

		$this->listenerWithLogger($logger)->handle(
			new ObjectCreatedEvent($this->objectEntity('permit-application', 'object-uuid-1'))
		);

	}//end testAutomationScanFailureIsLoggedAndOpensNothing()

	/**
	 * A non-array provenance counts as no chain name: nothing is resolved.
	 *
	 * @return void
	 */
	public function testNonArrayProvenanceResolvesNothing(): void {
		$this->objectService->method('findAll')->willReturn([$this->automationWithProvenance('aut-x')]);
		$this->schemaMapper->expects($this->never())->method('find');
		$this->sequenceService->expects($this->never())->method('provision');

		$this->listener->handle(
			new ObjectCreatedEvent($this->objectEntity('permit-application', 'object-uuid-1'))
		);

	}//end testNonArrayProvenanceResolvesNothing()

	/**
	 * An empty approval chain name resolves nothing.
	 *
	 * @return void
	 */
	public function testEmptyChainNameResolvesNothing(): void {
		$this->objectService->method('findAll')->willReturn(
			[$this->automationWithProvenance(['approvalChainName' => ''])]
		);
		$this->schemaMapper->expects($this->never())->method('find');
		$this->sequenceService->expects($this->never())->method('provision');

		$this->listener->handle(
			new ObjectCreatedEvent($this->objectEntity('permit-application', 'object-uuid-1'))
		);

	}//end testEmptyChainNameResolvesNothing()

	/**
	 * A failing schema lookup is logged and nothing is compiled or opened.
	 *
	 * @return void
	 */
	public function testSchemaLookupFailureIsLoggedAndOpensNothing(): void {
		$this->objectService->method('findAll')->willReturn(
			[$this->automationWithProvenance(['approvalChainName' => 'aut-x'])]
		);
		$this->schemaMapper->expects($this->once())->method('find')
			->with('permit-application', self::anything(), self::anything(), false)
			->willThrowException(new \RuntimeException('no such schema'));
		$this->annotationInstaller->expects($this->never())->method('compile');
		$this->sequenceService->expects($this->never())->method('provision');

		$logger = $this->createMock(\Psr\Log\LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			'Buildiq: AutomationApprovalTriggerListener could not load schema "permit-application": no such schema'
		);

		$this->listenerWithLogger($logger)->handle(
			new ObjectCreatedEvent($this->objectEntity('permit-application', 'object-uuid-1'))
		);

	}//end testSchemaLookupFailureIsLoggedAndOpensNothing()

	/**
	 * A failing dedupe lookup is treated as "no existing sequence": the chain is
	 * still provisioned for the object.
	 *
	 * @return void
	 */
	public function testDedupeLookupFailureStillProvisions(): void {
		$this->objectService->method('findAll')->willReturn(
			[$this->automationWithProvenance(['approvalChainName' => 'aut-x'])]
		);
		$this->schemaMapper->method('find')->willReturn($this->schemaWithId(42));
		$template = $this->templateFor('tpl-permit-7');
		$this->annotationInstaller->method('compile')->willReturn($template);
		$this->sequenceMapper->expects($this->once())->method('findForAnchor')
			->with('object-uuid-1', 'tpl-permit-7')
			->willThrowException(new \RuntimeException('sequence table missing'));

		$this->sequenceService->expects($this->once())
			->method('provision')
			->with(
				self::callback(callback: static fn (ResolvedChain $chain): bool => $chain->template === $template),
				self::callback(callback: static fn (SequenceAnchor $anchor): bool => $anchor->objectUuid === 'object-uuid-1')
			);

		$this->listener->handle(
			new ObjectCreatedEvent($this->objectEntity('permit-application', 'object-uuid-1'))
		);

	}//end testDedupeLookupFailureStillProvisions()

	/**
	 * An approval that was asked for is a waiting run with the step "approval requested"; one that opened no sequence is not recorded.
	 *
	 * @return void
	 */
	public function testAnOpenedApprovalIsRecordedAsAWaitingRun(): void {
		$calls    = new \stdClass();
		$calls->list = [];
		$recorder = $this->createMock(AutomationRunRecorderInterface::class);
		$recorder->method('start')->willReturnCallback(
			static function (array $automation, string $trigger, ?array $subject, string $actor) use ($calls): array {
				$calls->list[] = ['start', $trigger, $subject, $actor];
				return [];
			}
		);
		$recorder->method('step')->willReturnCallback(
			static function (array $run, string $action, string $outcome, string $message = '') use ($calls): array {
				$calls->list[] = ['step', $action, $outcome];
				return $run;
			}
		);
		$recorder->method('finish')->willReturnCallback(
			static function (array $run, string $outcome, ?string $reason = null) use ($calls): string {
				$calls->list[] = ['finish', $outcome];
				return 'run-1';
			}
		);

		$this->objectService->method('findAll')->willReturn(
			[
				[
					'enabled' => true,
					'trigger' => ['type' => 'object-created', 'schema' => 'permit-application'],
					'actions' => [['type' => 'approval', 'assigneeGroup' => 'permit-reviewers']],
					'provenance' => ['approvalChainName' => 'aut-route-permit-application-for-approval'],
				],
			]
		);
		$this->schemaMapper->method('find')->willReturn($this->schemaWithId(42));
		$this->annotationInstaller->method('compile')->willReturn($this->templateFor('tpl-permit-7'));
		$this->sequenceMapper->method('findForAnchor')->willReturnOnConsecutiveCalls([], [['id' => 'open']]);

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			fn (string $id): object => match ($id) {
				'OCA\\OpenRegister\\Service\\ApprovalChainAnnotationInstaller' => $this->annotationInstaller,
				'OCA\\OpenRegister\\Db\\TaskSequenceMapper' => $this->sequenceMapper,
				'OCA\\OpenRegister\\Service\\Task\\TaskSequenceService' => $this->sequenceService,
				default => $this->objectService,
			}
		);
		$userSession = $this->createMock(\OCP\IUserSession::class);
		$userSession->method('getUser')->willReturn(null);
		$listener = new AutomationApprovalTriggerListener(
			$container,
			$this->schemaMapper,
			$userSession,
			new NullLogger(),
			new AutomationRunLog(recorder: $recorder, objectService: $this->objectService, logger: new NullLogger())
		);

		$listener->handle(new ObjectCreatedEvent($this->objectEntity('permit-application', 'object-uuid-1')));
		$listener->handle(new ObjectCreatedEvent($this->objectEntity('permit-application', 'object-uuid-1')));

		$this->assertSame(
			[
				['start', 'object-created', ['schema' => 'permit-application', 'uuid' => 'object-uuid-1'], ''],
				['step', 'approval requested', 'waiting'],
				['finish', 'waiting'],
			],
			$calls->list
		);

	}//end testAnOpenedApprovalIsRecordedAsAWaitingRun()

	/**
	 * Without an injected run log, the listener builds one from the container and records the opened approval.
	 *
	 * @return void
	 */
	public function testTheRunLogIsBuiltFromTheContainerAndRecordsTheApproval(): void {
		$this->objectService->method('findAll')->willReturn(
			[$this->automationWithProvenance(['approvalChainName' => 'aut-x'])]
		);
		$this->schemaMapper->method('find')->willReturn($this->schemaWithId(42));
		$this->annotationInstaller->method('compile')->willReturn($this->templateFor('tpl-permit-7'));
		$this->sequenceMapper->method('findForAnchor')->willReturnOnConsecutiveCalls([], [['id' => 'open']]);
		$this->objectService->expects($this->atLeastOnce())->method('saveObject');

		$time = $this->createMock(\OCP\AppFramework\Utility\ITimeFactory::class);
		$time->method('getTime')->willReturn(1765000000);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			fn (string $id): object => match ($id) {
				'OCA\\OpenRegister\\Service\\ApprovalChainAnnotationInstaller' => $this->annotationInstaller,
				'OCA\\OpenRegister\\Db\\TaskSequenceMapper' => $this->sequenceMapper,
				'OCA\\OpenRegister\\Service\\Task\\TaskSequenceService' => $this->sequenceService,
				\OCP\AppFramework\Utility\ITimeFactory::class => $time,
				default => $this->objectService,
			}
		);
		$userSession = $this->createMock(\OCP\IUserSession::class);
		$userSession->method('getUser')->willReturn(null);
		$logger = $this->createMock(\Psr\Log\LoggerInterface::class);
		$logger->expects($this->never())->method('error');
		$listener = new AutomationApprovalTriggerListener($container, $this->schemaMapper, $userSession, $logger);

		$listener->handle(new ObjectCreatedEvent($this->objectEntity('permit-application', 'object-uuid-1')));

	}//end testTheRunLogIsBuiltFromTheContainerAndRecordsTheApproval()
}//end class
