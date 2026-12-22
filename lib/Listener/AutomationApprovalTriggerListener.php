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
use OCA\Buildiq\Service\AutomationRunRecorder;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Service\Task\ResolvedChain;
use OCA\OpenRegister\Service\Task\SequenceAnchor;
use OCA\OpenRegister\Service\Task\TaskSequenceService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IUserSession;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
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
		private readonly SchemaMapper $schemaMapper,
		private readonly IUserSession $userSession,
		private readonly LoggerInterface $logger,
		private ?AutomationRunLog $runLog = null,
	) {
		$this->objects = new LazyObjectService(container: $container);
	}//end __construct()

	/**
	 * Resolve OpenRegister's approval-chain compiler, lazily.
	 *
	 * Same reasoning as {@see LazyObjectService}: a listener is built from the
	 * SERVER container during event dispatch, so an OpenRegister collaborator
	 * must be reached for at call time, never constructor-injected.
	 *
	 * That is not a style preference here — it is the fix for a real outage.
	 * This listener used to constructor-inject `ApprovalChainMapper`,
	 * `ApprovalStepMapper` and `ApprovalService`. OpenRegister retired all three
	 * in #3302, and because the listener is registered on ObjectCreatedEvent with
	 * NO register or schema filter, Nextcloud then failed to construct it on
	 * every object write in every app on the instance — a 403 with
	 * "Could not resolve ... ApprovalChainMapper", not merely a dead automation.
	 * Reaching lazily turns the next such retirement into a logged degradation.
	 *
	 * @return object The ApprovalChainAnnotationInstaller.
	 *
	 * @throws RuntimeException When OpenRegister is absent or predates the task engine.
	 */
	private function annotationInstaller(): object {
		return $this->openRegisterService(
			fqcn: 'OCA\OpenRegister\Service\ApprovalChainAnnotationInstaller'
		);
	}//end annotationInstaller()

	/**
	 * Resolve OpenRegister's task-sequence mapper, lazily.
	 *
	 * @return object The TaskSequenceMapper.
	 *
	 * @throws RuntimeException When OpenRegister is absent or predates the task engine.
	 */
	private function sequenceMapper(): object {
		return $this->openRegisterService(fqcn: 'OCA\OpenRegister\Db\TaskSequenceMapper');
	}//end sequenceMapper()

	/**
	 * Resolve OpenRegister's task-sequence service, lazily.
	 *
	 * @return TaskSequenceService The TaskSequenceService.
	 *
	 * @throws RuntimeException When OpenRegister is absent or predates the task engine.
	 */
	private function sequenceService(): TaskSequenceService {
		$service = $this->openRegisterService(fqcn: TaskSequenceService::class);
		assert($service instanceof TaskSequenceService);

		return $service;
	}//end sequenceService()

	/**
	 * Establish availability, then reach for one OpenRegister collaborator.
	 *
	 * ADR-083: ask class_exists() before reaching, so an instance without the
	 * app — or on an OpenRegister that predates the task engine — degrades with
	 * a logged message instead of a container fatal.
	 *
	 * @param string $fqcn The collaborator's fully-qualified class name.
	 *
	 * @return object The resolved collaborator.
	 *
	 * @throws RuntimeException When the class is not loadable on this instance.
	 */
	private function openRegisterService(string $fqcn): object {
		// Untestable in a unit test, exactly as LazyObjectService::get() documents:
		// the stub set declares these classes unconditionally, so class_exists()
		// is always true in this suite and the branch only ever fires on a real
		// instance genuinely missing OpenRegister's task engine.
		// @codeCoverageIgnoreStart
		if (class_exists($fqcn) === false) {
			throw new RuntimeException(
				'buildiq automation approvals require OpenRegister\'s task engine; "' . $fqcn . '" is not available on this instance.'
			);
		}
		// @codeCoverageIgnoreEnd

		$service = $this->container->get($fqcn);
		assert(is_object($service));

		return $service;
	}//end openRegisterService()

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
			if ($this->initializeFor(automation: $automation, objectUuid: $objectUuid) === true) {
				$this->runLog()?->approvalRequested(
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

	/**
	 * Initialise the automation's compiled approval chain for the fired
	 * object's uuid, unless a chain instance already exists for it
	 * (idempotency guard — an `object-updated`-triggered automation must not
	 * open a fresh task sequence on every subsequent save).
	 *
	 * @param array<string,mixed> $automation The matching Automation object.
	 * @param string $objectUuid The fired object's uuid.
	 *
	 * @return bool True when a sequence was opened, so the approval now waits.
	 *
	 * @spec openspec/changes/archive/2026-07-23-automation-approval-steps/tasks.md#1.3
	 * @spec openspec/specs/automation-designer/spec.md#requirement-automations-compile-deterministically-to-declarative-primitives-or-one-openregister-flow-req-bqar-001
	 */
	private function initializeFor(array $automation, string $objectUuid): bool {
		$chainName = $this->chainNameOf(automation: $automation);
		if ($chainName === '') {
			return false;
		}

		$template = $this->usableTemplate(automation: $automation, chainName: $chainName);
		if ($template === null) {
			return false;
		}

		// Already initialised for this object — do not open a second
		// sequence (v1 has no resubmission-cycle handling; that is the
		// gate-listener's job for the BLOCKING approval-chains flow,
		// out of this change's scope).
		if ($this->alreadyInitialised(objectUuid: $objectUuid, templateId: (string)$template['templateId']) === true) {
			return false;
		}

		$requesterId = $this->userSession->getUser()?->getUID();

		try {
			$this->sequenceService()->provision(
				chain: new ResolvedChain(template: $template),
				anchor: new SequenceAnchor(objectUuid: $objectUuid, requesterId: $requesterId)
			);
			return true;
		} catch (Throwable $e) {
			$message = 'Buildiq: AutomationApprovalTriggerListener failed to open a task sequence for chain "' . $chainName . '"'
				. ' on object "' . $objectUuid . '": ' . $e->getMessage();
			$this->logger->error($message, ['exception' => $e]);
		}

		return false;
	}//end initializeFor()

	/**
	 * The approval chain name an automation was compiled from, empty when none.
	 *
	 * @param array<string,mixed> $automation The automation object.
	 *
	 * @return string The chain name.
	 */
	private function chainNameOf(array $automation): string {
		$provenance = $automation['provenance'] ?? [];
		if (is_array($provenance) === false) {
			return '';
		}

		return (string)($provenance['approvalChainName'] ?? '');
	}//end chainNameOf()

	/**
	 * The compiled template of the chain, only when it carries an id.
	 *
	 * @param array<string,mixed> $automation The automation object.
	 * @param string              $chainName  The approval chain name.
	 *
	 * @return array<string,mixed>|null The template, or null (logged when it has no id).
	 */
	private function usableTemplate(array $automation, string $chainName): ?array {
		$template = $this->resolveTemplate(
			schemaSlug: (string)($automation['trigger']['schema'] ?? ''),
			chainName: $chainName
		);
		if ($template === null) {
			return null;
		}

		if ((string)($template['templateId'] ?? '') === '') {
			$this->logger->warning(
				'Buildiq: AutomationApprovalTriggerListener compiled a template with no id for chain "' . $chainName . '".'
			);
			return null;
		}

		return $template;
	}//end usableTemplate()

	/**
	 * Whether a task sequence already exists for the object and template.
	 *
	 * @param string $objectUuid The anchoring object uuid.
	 * @param string $templateId The template id.
	 *
	 * @return bool True when one exists; a failed lookup counts as none.
	 */
	private function alreadyInitialised(string $objectUuid, string $templateId): bool {
		try {
			return $this->sequenceMapper()->findForAnchor($objectUuid, $templateId) !== [];
		} catch (Throwable) {
			return false;
		}
	}//end alreadyInitialised()

	/**
	 * Compile the approval template for {@see initializeFor()}, logging (but
	 * never throwing) on any resolution failure.
	 *
	 * Since OpenRegister #3302 an approval chain is no longer a stored row. It is
	 * a declaration on the schema (`x-openregister-approval-chains`) that
	 * `ApprovalChainAnnotationInstaller::compile()` turns into a task template on
	 * demand — a pure function of the schema, so the same declaration always
	 * compiles to the same template id and provisioning stays idempotent.
	 *
	 * @param string $schemaSlug The automation's `trigger.schema`.
	 * @param string $chainName The `provenance.approvalChainName`.
	 *
	 * @return array<string, mixed>|null The compiled template, or null.
	 */
	private function resolveTemplate(string $schemaSlug, string $chainName): ?array {
		$schema = $this->findSchema(schemaSlug: $schemaSlug);
		if ($schema === null) {
			return null;
		}

		$template = $this->compileChain(schema: $schema, chainName: $chainName);
		if (is_array($template) === true) {
			return $template;
		}

		if ($template !== false) {
			$this->warnNoChain(schemaSlug: $schemaSlug, chainName: $chainName);
		}

		return null;
	}//end resolveTemplate()

	/**
	 * Log that the schema declares no approval chain of this name.
	 *
	 * @param string $schemaSlug The automation's `trigger.schema`.
	 * @param string $chainName  The `provenance.approvalChainName`.
	 *
	 * @return void
	 */
	private function warnNoChain(string $schemaSlug, string $chainName): void {
		$this->logger->warning(
			'Buildiq: AutomationApprovalTriggerListener found no approval chain "' . $chainName . '" declared on schema "'
			. $schemaSlug . '" — the automation may need recompiling.'
		);
	}//end warnNoChain()

	/**
	 * The trigger schema when it is stored (has an id); null, logged when it cannot be loaded.
	 *
	 * @param string $schemaSlug The automation's `trigger.schema`.
	 *
	 * @return Schema|null
	 */
	private function findSchema(string $schemaSlug): ?Schema {
		try {
			$schema = $this->schemaMapper->find($schemaSlug, _multitenancy: false);
			if ($schema->getId() === null) {
				return null;
			}

			return $schema;
		} catch (Throwable $e) {
			$this->logger->warning('Buildiq: AutomationApprovalTriggerListener could not load schema "' . $schemaSlug . '": ' . $e->getMessage());
			return null;
		}
	}//end findSchema()

	/**
	 * The approval chain compiled from the schema's annotation, or false when compiling threw.
	 *
	 * @param object $schema    The trigger schema.
	 * @param string $chainName The approval chain's name.
	 *
	 * @return mixed
	 */
	private function compileChain(object $schema, string $chainName): mixed {
		try {
			return $this->annotationInstaller()->compile($schema, $chainName);
		} catch (Throwable $e) {
			$this->logger->warning(
				'Buildiq: AutomationApprovalTriggerListener could not compile approval chain "' . $chainName . '": ' . $e->getMessage()
			);
			return false;
		}
	}//end compileChain()
	/**
	 * The run log, built at use time from the same lazily resolved object
	 * service: a listener cannot constructor-inject the recorder's published
	 * dependencies (see LazyObjectService). Null when it cannot be built.
	 *
	 * @return AutomationRunLog|null
	 *
	 * @spec openspec/specs/automation-designer/spec.md#requirement-every-run-of-an-automation-that-buildiq-dispatches-is-recorded-req-bqrl-001
	 */
	private function runLog(): ?AutomationRunLog {
		if ($this->runLog !== null) {
			return $this->runLog;
		}

		try {
			$objectService = $this->objects->get();
			$this->runLog  = new AutomationRunLog(
				recorder: new AutomationRunRecorder(objectService: $objectService, time: $this->container->get(ITimeFactory::class), logger: $this->logger),
				objectService: $objectService,
				logger: $this->logger
			);
		} catch (Throwable $e) {
			$this->logger->error('Buildiq: automation runs cannot be recorded: ' . $e->getMessage());
			return null;
		}

		return $this->runLog;
	}//end runLog()
}//end class
