<?php

/**
 * Buildiq Seed Application Templates Repair Step
 *
 * Idempotent repair step that seeds the four Conduction-curated
 * ApplicationTemplate records on install. Modelled on the canonical
 * SeedHelloWorld.php pattern from chain spec #1 (bootstrap-buildiq).
 *
 * Loads four JSON fixtures from lib/Settings/templates/ and writes them
 * into OpenRegister via the standard ObjectService. Per-slug existence
 * guard makes re-runs no-ops. Validation failure on any fixture fails
 * the repair step loudly (REQ-OBTC-009).
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Repair
 * @package  OCA\Buildiq\Repair
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-54
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-57
 */

declare(strict_types=1);

namespace OCA\Buildiq\Repair;

use OCA\Buildiq\Kernel\Contracts\TemplateSeedServiceInterface;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use RuntimeException;

/**
 * Seed Conduction-curated ApplicationTemplate records.
 *
 * Thin wrapper over {@see TemplateSeedService}: the create-missing-never-
 * overwrite seeding logic is shared with the first-time-setup action endpoint
 * (ADR-042). This step reports the resulting counts and preserves its
 * loud-fail contract (REQ-OBTC-009) by re-raising when the service collects
 * any error.
 *
 * @spec openspec/changes/archive/2026-11-28-openbuild-first-time-setup/tasks.md#task-12
 */
class SeedApplicationTemplates implements IRepairStep {
	/**
	 * Constructor for SeedApplicationTemplates.
	 *
	 * @param TemplateSeedServiceInterface $seedService The shared idempotent seeding service.
	 *
	 * @return void
	 */
	public function __construct(
		private TemplateSeedServiceInterface $seedService,
	) {
	}//end __construct()

	/**
	 * Get the name of this repair step.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/archive/2026-11-28-openbuild-first-time-setup/tasks.md#task-12
	 */
	#[\Override]
	public function getName(): string {
		return 'Seed Conduction-curated Buildiq ApplicationTemplate records';
	}//end getName()

	/**
	 * Run the repair step — delegate to the shared seed service and report.
	 *
	 * @param IOutput $output The output interface for progress reporting
	 *
	 * @return void
	 *
	 * @throws RuntimeException When the service collects any seeding error (loud-fail, REQ-OBTC-009).
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-54
	 * @spec openspec/changes/archive/2026-11-28-openbuild-first-time-setup/tasks.md#task-12
	 */
	#[\Override]
	public function run(IOutput $output): void {
		$output->info('Seeding ApplicationTemplate records...');

		$result = $this->seedService->seed();

		if (($result['deferred'] ?? false) === true) {
			// Register/schema not provisioned yet (install ordering) — the
			// service deferred instead of failing so a fresh install can
			// complete; the next `occ maintenance:repair` seeds the templates.
			$output->warning(
				'Buildiq register/schema not available yet — deferring template seeding '
				. '(completes on the next repair once the register exists).'
			);
			return;
		}

		if (empty($result['errors']) === false) {
			$this->failOn(output: $output, errors: $result['errors']);
		}

		$output->info(
			'Buildiq template seeding complete. New: ' . $result['seeded']
			. ', updated: ' . $result['updated'] . ', skipped: ' . $result['skipped']
		);
	}//end run()

	/**
	 * Report every seeding error, then fail the repair step.
	 *
	 * Preserves the pre-refactor loud-fail contract: a validation or write
	 * failure must fail the repair step, not pass silently.
	 *
	 * @param IOutput $output Output channel for progress.
	 * @param array<int, string> $errors The seeding errors.
	 *
	 * @return never
	 *
	 * @throws RuntimeException Always.
	 */
	private function failOn(IOutput $output, array $errors): never {
		foreach ($errors as $error) {
			$output->warning($error);
		}

		throw new RuntimeException(
			'Buildiq template seeding failed: ' . implode('; ', $errors)
		);
	}//end failOn()
}//end class
