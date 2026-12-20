<?php

/**
 * Buildiq AutomationCleanupListener
 *
 * Listens for OpenRegister's `ObjectDeletedEvent` on `automation` rows and
 * removes exactly the provenance-listed compiled artifacts (design.md
 * Decision 4 / spec REQ-AUTD-005). Automation object CRUD — including
 * delete — stays on OR REST per ADR-022 (no `AutomationsController` delete
 * route; the redundant-controller gate would flag a pass-through), so the
 * post-delete artifact cleanup is realized as the imperative companion to
 * that declarative delete, exactly mirroring the established
 * `ProductionVersionGuardListener` / `HybridMetadataLockListener` pattern
 * (ADR-031 §Exceptions(1) — cross-cutting cleanup OR's per-row engine
 * cannot perform on its own).
 *
 * A cleanup failure is logged (never re-thrown — the automation object is
 * already gone by the time this event fires) so it surfaces as an
 * operational gap rather than silently leaking orphaned artifacts.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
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
 * @spec openspec/changes/archive/2026-07-11-automation-designer/tasks.md#2.2
 * @spec openspec/specs/automation-designer/spec.md#req-autd-005
 */

declare(strict_types=1);

namespace OCA\Buildiq\Listener;

use OCA\Buildiq\Kernel\Contracts\AutomationCompilerServiceInterface;
use OCA\Buildiq\Kernel\Contracts\ListenerSlugContractInterface;
use OCA\Buildiq\Kernel\Contracts\ObjectSchemaSlugResolverInterface;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Event\ObjectDeletedEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Post-delete artifact cleanup for `automation` rows.
 *
 * @template-implements IEventListener<Event>
 */
class AutomationCleanupListener implements IEventListener {
	/**
	 * Constructor.
	 *
	 * @param LoggerInterface $logger PSR logger for diagnostics.
	 * @param AutomationCompilerServiceInterface $compiler Owns the artifact-removal logic.
	 * @param ObjectSchemaSlugResolverInterface $slugs Resolves the event's schema id to a slug.
	 * @param ListenerSlugContractInterface $contract Gates the corrected comparison.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly LoggerInterface $logger,
		private readonly AutomationCompilerServiceInterface $compiler,
		private readonly ObjectSchemaSlugResolverInterface $slugs,
		private readonly ListenerSlugContractInterface $contract,
	) {
	}//end __construct()

	/**
	 * Handle a delete event, removing the automation's compiled artifacts
	 * when the deleted row is an `automation` object.
	 *
	 * @param Event $event Dispatched event.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/automation-designer/spec.md
	 */
	#[\Override]
	public function handle(Event $event): void {
		$automation = $this->deletedAutomation(event: $event);
		if ($automation === null) {
			return;
		}

		$provenance = $automation['provenance'] ?? [];
		if (is_array($provenance) === false) {
			$provenance = [];
		}

		try {
			$this->compiler->remove(automation: $automation, provenance: $provenance);
		} catch (Throwable $e) {
			$this->logRemovalFailure(automation: $automation, failure: $e);
		}
	}//end handle()

	/**
	 * Log that a deleted automation's compiled artifacts could not be removed.
	 *
	 * @param array<string, mixed> $automation The deleted automation.
	 * @param Throwable $failure What the removal threw.
	 *
	 * @return void
	 */
	private function logRemovalFailure(array $automation, Throwable $failure): void {
		$slug = (string)($automation['slug'] ?? '');
		$this->logger->error(
			'Buildiq: AutomationCleanupListener failed to remove compiled artifacts for deleted automation "' . $slug . '": ' . $failure->getMessage(),
			['exception' => $failure]
		);
	}//end logRemovalFailure()

	/**
	 * The deleted automation's data, or null when the event is not the delete of
	 * a buildiq `automation` object or the cleanup is still gated off.
	 *
	 * @param Event $event Dispatched event.
	 *
	 * @return array<string, mixed>|null
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function deletedAutomation(Event $event): ?array {
		if (($event instanceof ObjectDeletedEvent) === false) {
			return null;
		}

		$entity = $event->getObject();

		// GATED ON PURPOSE — see ListenerSlugContract.
		//
		// extractSchemaSlug() returned the schema's numeric id and compared it
		// to the slug 'automation', so this cleanup has never once run and
		// every deleted automation has left its compiled artifacts behind. The
		// comparison below is correct; enabling it starts DELETING those
		// artifacts on automation delete, which is the desired behaviour but is
		// still a behaviour change on a path that has never executed.
		if ($this->contract->isEnabled() === false) {
			return null;
		}

		// The register is checked as well as the schema: `automation` is not a
		// unique slug on this instance (two schemas carry it), so matching on
		// the schema slug alone would delete artifacts for another app's rows.
		$schemaSlug = AutomationCompilerServiceInterface::AUTOMATION_SCHEMA;
		if ($this->slugs->isBuildiqSchema(entity: $entity, schemaSlug: $schemaSlug) === false) {
			return null;
		}

		return ObjectRecord::entityData(entity: $entity);
	}//end deletedAutomation()
}//end class
