<?php

/**
 * Buildiq AutomationVersionCloner
 *
 * Copies the automations of one ApplicationVersion onto a freshly created one
 * and recompiles each copy there (automation-designer design.md Decision 6).
 * Split from ApplicationVersionService so that class stays within the
 * maintainability limits.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/automation-designer/spec.md#req-autd-009
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Kernel\Values\VersionBranch;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Clones a version's automations onto the version that branches from it.
 *
 * @spec openspec/specs/automation-designer/spec.md#req-autd-009
 */
class AutomationVersionCloner {

	/**
	 * The register the automations live in.
	 */
	private const REGISTER_SLUG = 'buildiq';

	/**
	 * Constructor.
	 *
	 * @param LoggerInterface $logger PSR logger for diagnostics
	 * @param ObjectServiceInterface $objectService OpenRegister object service
	 * @param AutomationCompilerService $automationCompiler Recompiles a cloned automation's artifacts
	 *
	 * @return void
	 */
	public function __construct(
		private readonly LoggerInterface $logger,
		private readonly ObjectServiceInterface $objectService,
		private readonly AutomationCompilerService $automationCompiler,
	) {
	}//end __construct()

	/**
	 * Clone every `automation` object belonging to a source ApplicationVersion
	 * onto a newly-created version (automation-designer design.md Decision 6).
	 *
	 * Each clone gets a fresh object uuid and is recompiled from scratch
	 * (fresh `aut-<uuid8>` rule-set slug when it compiles to the rules
	 * backend) so `promotesTo` chain members never share a mutable compiled
	 * artifact. A per-automation failure is logged and skipped — it must not
	 * abort the rest of the clone batch or the version-creation flow itself.
	 *
	 * @param string        $applicationSlug The owning Application's slug.
	 * @param VersionBranch $branch          The version branched from, and the new version.
	 *
	 * @return int The number of automations successfully cloned.
	 *
	 * @spec openspec/changes/archive/2026-07-11-automation-designer/tasks.md#2.6
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-009
	 */
	public function cloneToVersion(string $applicationSlug, VersionBranch $branch): int {
		if ($branch->isBranch() === false) {
			return 0;
		}

		$automations = $this->findAutomationsForVersion(applicationSlug: $applicationSlug, versionUuid: $branch->sourceVersionUuid);
		return $this->cloneAll(automations: $automations, newVersionUuid: $branch->newVersionUuid);
	}//end cloneToVersion()

	/**
	 * Clone each automation onto the new version; a failure is logged and skipped.
	 *
	 * @param array<int,array<string,mixed>> $automations    The source version's automations.
	 * @param string                         $newVersionUuid The freshly-created ApplicationVersion's uuid.
	 *
	 * @return int The number of automations successfully cloned.
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-009
	 */
	private function cloneAll(array $automations, string $newVersionUuid): int {
		$cloned = 0;
		foreach ($automations as $source) {
			try {
				$this->cloneOneAutomation(source: $source, newVersionUuid: $newVersionUuid);
				$cloned++;
			} catch (Throwable $e) {
				$sourceSlug = (string)($source['slug'] ?? '');
				$this->logger->error(
					'Buildiq: failed to clone automation "' . $sourceSlug . '" onto new version ' . $newVersionUuid . ': ' . $e->getMessage()
				);
			}
		}

		return $cloned;
	}//end cloneAll()

	/**
	 * Find every `automation` object for an Application scoped to one version.
	 *
	 * @param string $applicationSlug The owning Application's slug.
	 * @param string $versionUuid The ApplicationVersion uuid to filter on.
	 *
	 * @return array<int,array<string,mixed>>
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function findAutomationsForVersion(string $applicationSlug, string $versionUuid): array {
		try {
			$results = $this->objectService->findAll(
				config: [
					'filters' => [
						'register' => self::REGISTER_SLUG,
						'schema' => 'automation',
						'applicationSlug' => $applicationSlug,
						'versionUuid' => $versionUuid,
					],
				]
			);
		} catch (Throwable $e) {
			$this->logger->warning('Buildiq: cloneAutomationsToVersion lookup failed: ' . $e->getMessage());
			return [];
		}

		$normalised = [];
		foreach ($results as $row) {
			$normalised[] = ObjectRecord::toArray(object: $row);
		}

		return $normalised;
	}//end findAutomationsForVersion()

	/**
	 * Clone one automation object onto the new version and recompile it there.
	 *
	 * @param array<string,mixed> $source The source automation object.
	 * @param string $newVersionUuid The target ApplicationVersion uuid.
	 *
	 * @return void
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function cloneOneAutomation(array $source, string $newVersionUuid): void {
		$payload = $source;
		unset($payload['id'], $payload['uuid'], $payload['@self'], $payload['provenance']);
		$payload['versionUuid'] = $newVersionUuid;

		$created = $this->objectService->saveObject(
			object: $payload,
			options: new ObjectSaveOptions(target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: 'automation'))
		);
		$createdArray = ObjectRecord::toArray(object: $created);

		// Prefer the entity's own uuid (NC Entity's magic getUuid() — not
		// detectable via method_exists(), same reasoning as
		// JobOwnerImpersonator::impersonate()) since jsonSerialize()/getObject()
		// do not reliably merge the uuid into an `id` key on every OR entity shape.
		// `saveObject()` returns ObjectEntityInterface, so the `is_object()`
		// guard this replaces could never be false.
		$newUuid = '';
		try {
			$newUuid = (string)$created->getUuid();
		} catch (Throwable $e) {
			$newUuid = '';
		}

		if ($newUuid === '') {
			$newUuid = (string)($createdArray['id'] ?? $createdArray['uuid'] ?? '');
		}

		if ($newUuid === '') {
			$sourceSlug = (string)($source['slug'] ?? '');
			$this->logger->warning(
				'Buildiq: cloned automation "' . $sourceSlug . '" did not yield a new uuid — skipping recompile.'
			);
			return;
		}

		$createdArray['id'] = $newUuid;

		$plan = $this->automationCompiler->compile(automation: $createdArray);
		$provenance = $this->automationCompiler->apply(automation: $createdArray, plan: $plan, priorProvenance: []);

		$createdArray['provenance'] = $provenance;
		$this->objectService->saveObject(
			object: $createdArray,
			options: new ObjectSaveOptions(target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: 'automation'), uuid: $newUuid)
		);
	}//end cloneOneAutomation()

}//end class
