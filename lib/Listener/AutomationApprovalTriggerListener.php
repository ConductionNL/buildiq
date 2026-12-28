<?php

/**
 * Buildiq AutomationApprovalTriggerListener
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Trigger-fire half of the `approval` automation action (design.md Decision 1
 * / Decision 2 of automation-approval-steps). `AutomationCompilerService`
 * only writes the DEFINITION; opening an approval against a concretely fired
 * object is an imperative, per-event side effect that has no declarative
 * primitive of its own to piggy-back on — OR's own
 * `AnnotationNotificationListener` plays the equivalent role for the
 * notifications dialect, and the approval GATE listener exists only for the
 * (semantically different) BLOCKING gate-a-transition use case, not "start an
 * approval after an object-created/updated/deleted event or a non-blocking
 * lifecycle-transition side effect". This listener is the ADR-031 §Exceptions
 * imperative companion the same way `AutomationCleanupListener` is for
 * provenance-listed artifact removal.
 *
 * Subscribes to `ObjectCreatedEvent`, `ObjectUpdatedEvent`, `ObjectDeletedEvent`
 * and `ObjectTransitionedEvent`, scans the shared `buildiq` register's
 * `automation` objects for one whose `trigger` matches the fired event
 * (schema + trigger type, and — for a lifecycle transition — the transition
 * action name too), compiles the automation's `provenance.approvalChainName`
 * declaration into a task template, and opens a task SEQUENCE for the fired
 * object's uuid. Idempotency guard: a sequence already exists for
 * (templateId, objectUuid) is left alone — otherwise an
 * `object-updated`-triggered automation would open a fresh sequence on every
 * subsequent save of the same object.
 *
 * ⚠️ MIGRATED off the retired approval surface (openregister #3302,
 * flow-approval-consolidation). `ApprovalChain`, `ApprovalChainMapper`,
 * `ApprovalStepMapper` and `ApprovalService` no longer exist; an approval is an
 * ordered task sequence opened from a template compiled out of the schema's
 * `x-openregister-approval-chains` annotation. See `retired-approval-surface.json`
 * in OpenRegister for the full retired list.
 *
 * Never implements approval logic itself (ADR-022 consume-not-rebuild) — every
 * approval-domain decision (role/group check, separation of duties, sequence
 * advancement) stays inside OpenRegister's task engine.
 *
 * @category Listener
 * @package  OCA\Buildiq\Listener
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-07-23-automation-approval-steps/tasks.md#1.3
 * @spec openspec/specs/automation-designer/spec.md#requirement-automations-compile-deterministically-to-declarative-primitives-or-one-openregister-flow-req-bqar-001
 */

declare(strict_types=1);

namespace OCA\Buildiq\Listener;

use OCA\Buildiq\Service\AutomationRunLog;
use OCA\OpenRegister\Db\SchemaMapper;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IUserSession;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Initialises a compiled approval chain when its automation's trigger fires.
 *
 * @template-implements IEventListener<Event>
 *
 * @spec openspec/changes/archive/2026-07-23-automation-approval-steps/tasks.md#1.3
 */
class AutomationApprovalTriggerListener implements IEventListener {
	/**
	 * OpenRegister's object service, resolved at call time.
	 *
	 * @var LazyObjectService
	 */
	private readonly LazyObjectService $objects;

	/**
	 * Opens the approval sequence of a matching automation.
	 *
	 * @var ApprovalSequenceOpener
	 */
	private readonly ApprovalSequenceOpener $opener;

	/**
	 * The run log, built at use time.
	 *
	 * @var LazyRunLog
	 */
	private readonly LazyRunLog $runLogs;

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Resolves OpenRegister's object service lazily — see LazyObjectService,
	 *                                      which scans the `automation` register for matching triggers. The
	 *                                      interface cannot be constructor-injected here: a listener is built
	 *                                      during event dispatch, before OpenRegister's DI registrations are
	 *                                      guaranteed to be available.
	 * @param SchemaMapper $schemaMapper Resolves a schema slug to its numeric id.
	 * @param IUserSession $userSession Current user session (requester identity).
	 * @param LoggerInterface $logger PSR logger.
	 * @param AutomationRunLog|null $runLog Records each approval asked for as a waiting run; built at use time when not given.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		SchemaMapper $schemaMapper,
		private readonly IUserSession $userSession,
		private readonly LoggerInterface $logger,
		?AutomationRunLog $runLog = null,
	) {
		$this->objects = new LazyObjectService(container: $container);
		$this->runLogs = new LazyRunLog(container: $container, objects: $this->objects, logger: $logger, runLog: $runLog);
		$this->opener  = new ApprovalSequenceOpener(
			container: $container,
			schemaMapper: $schemaMapper,
			userSession: $userSession,
			logger: $logger
		);
	}//end __construct()

	/**
	 * Handle a dispatched object event, initialising every matching
	 * automation's compiled approval chain.
	 *
	 * @param Event $event Dispatched event.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-07-23-automation-approval-steps/tasks.md#1.3
	 * @spec openspec/specs/automation-designer/spec.md#requirement-automations-compile-deterministically-to-declarative-primitives-or-one-openregister-flow-req-bqar-001
	 * @SuppressWarnings(PHPMD.StaticAccess) FiredAutomationTrigger is a pure value read off the event.
	 */
	#[\Override]
	public function handle(Event $event): void {
		$fired = FiredAutomationTrigger::fromEvent(event: $event);
		if ($fired === null || $fired->isAddressable() === false) {
			return;
		}

		$objectUuid = $fired->objectUuid();
		$automations = $this->findMatchingAutomations(fired: $fired);

		foreach ($automations as $automation) {
			if ($this->opener->open(automation: $automation, objectUuid: $objectUuid) === true) {
				$this->runLogs->get()?->approvalRequested(
					automation: $automation,
					trigger: $fired->triggerType(),
					subject: ['schema' => $fired->schemaSlug(), 'uuid' => $objectUuid],
					actor: (string)($this->userSession->getUser()?->getUID() ?? '')
				);
			}
		}

	}//end handle()

	/**
	 * Scan the shared `buildiq` register's `automation` objects for every
	 * ENABLED automation whose `trigger` matches the fired event and whose
	 * `actions[]` includes a compiled `approval` action.
	 *
	 * @param FiredAutomationTrigger $fired The fired trigger.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function findMatchingAutomations(FiredAutomationTrigger $fired): array {
		try {
			// ADR-078 (gate-61): bounded, not unbounded — a real install's
			// configured automations number in the tens, never the thousands
			// this limit would need to matter; the bound exists to cap worst
			// case, not to reflect an expected count.
			$results = $this->objects->get()->findAll(
				config: ['filters' => FiredAutomationTrigger::AUTOMATION_FILTERS, 'limit' => 1000]
			);
		} catch (Throwable $e) {
			$this->logger->warning('Buildiq: AutomationApprovalTriggerListener could not scan automations: ' . $e->getMessage());
			return [];
		}

		return $fired->select(rows: $results, actionType: 'approval');
	}//end findMatchingAutomations()

}//end class
