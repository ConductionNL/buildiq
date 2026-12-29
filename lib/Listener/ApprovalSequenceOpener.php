<?php

/**
 * ApprovalSequenceOpener: opens an approval task sequence for an automation.
 *
 * @category Listener
 * @package  OCA\Buildiq\Listener
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Listener;

use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Service\Task\ResolvedChain;
use OCA\OpenRegister\Service\Task\SequenceAnchor;
use OCA\OpenRegister\Service\Task\TaskSequenceService;
use OCP\IUserSession;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Compiles an automation's approval chain into a task template and opens a
 * task sequence for the fired object, reaching OpenRegister's task engine
 * lazily (see {@see AutomationApprovalTriggerListener}).
 *
 * @spec openspec/changes/archive/2026-07-23-automation-approval-steps/tasks.md#1.3
 */
class ApprovalSequenceOpener {
	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container    Resolves OpenRegister's task engine at call time.
	 * @param SchemaMapper       $schemaMapper Resolves a schema slug to its numeric id.
	 * @param IUserSession       $userSession  Current user session (requester identity).
	 * @param LoggerInterface    $logger       PSR logger.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly SchemaMapper $schemaMapper,
		private readonly IUserSession $userSession,
		private readonly LoggerInterface $logger,
	) {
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
	public function open(array $automation, string $objectUuid): bool {
		$toOpen = $this->sequenceToOpen(automation: $automation, objectUuid: $objectUuid);
		if ($toOpen === null) {
			return false;
		}

		return $this->provision(toOpen: $toOpen);
	}//end open()

	/**
	 * The chain and template to open a sequence with for the object, or null when there is nothing to open.
	 *
	 * Nothing opens when the automation names no chain, its template is unusable, or a sequence
	 * already exists for this object (v1 has no resubmission-cycle handling; that is the
	 * gate-listener's job for the BLOCKING approval-chains flow).
	 *
	 * @param array<string,mixed> $automation The matching Automation object.
	 * @param string              $objectUuid The fired object's uuid.
	 *
	 * @return array{chainName: string, template: array<string,mixed>, objectUuid: string}|null
	 *
	 * @spec openspec/changes/archive/2026-07-23-automation-approval-steps/tasks.md#1.3
	 */
	private function sequenceToOpen(array $automation, string $objectUuid): ?array {
		$chainName = $this->chainNameOf(automation: $automation);
		if ($chainName === '') {
			return null;
		}

		$template = $this->usableTemplate(automation: $automation, chainName: $chainName);
		if ($template === null || $this->alreadyInitialised(objectUuid: $objectUuid, templateId: (string)$template['templateId']) === true) {
			return null;
		}

		return ['chainName' => $chainName, 'template' => $template, 'objectUuid' => $objectUuid];
	}//end sequenceToOpen()

	/**
	 * Provision the task sequence; a failure is logged and leaves nothing waiting.
	 *
	 * @param array{chainName: string, template: array<string,mixed>, objectUuid: string} $toOpen The chain, template and object.
	 *
	 * @return bool True when the sequence was opened.
	 *
	 * @spec openspec/changes/archive/2026-07-23-automation-approval-steps/tasks.md#1.3
	 */
	private function provision(array $toOpen): bool {
		try {
			$this->sequenceService()->provision(
				chain: new ResolvedChain(template: $toOpen['template']),
				anchor: new SequenceAnchor(objectUuid: $toOpen['objectUuid'], requesterId: $this->userSession->getUser()?->getUID())
			);
			return true;
		} catch (Throwable $e) {
			$message = 'Buildiq: AutomationApprovalTriggerListener failed to open a task sequence for chain "' . $toOpen['chainName'] . '"'
				. ' on object "' . $toOpen['objectUuid'] . '": ' . $e->getMessage();
			$this->logger->error($message, ['exception' => $e]);
		}

		return false;
	}//end provision()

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
		$template = $this->resolveTemplate(schemaSlug: (string)($automation['trigger']['schema'] ?? ''), chainName: $chainName);
		if ($template === null) {
			return null;
		}

		if ((string)($template['templateId'] ?? '') === '') {
			$this->logger->warning('Buildiq: AutomationApprovalTriggerListener compiled a template with no id for chain "' . $chainName . '".');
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
	 * Compile the approval template for {@see open()}, logging (but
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
}//end class
