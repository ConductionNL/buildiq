<?php

/**
 * Buildiq Initialize Settings Repair Step
 *
 * Repair step that initializes Buildiq register and schemas on install/upgrade.
 *
 * @category Repair
 * @package  OCA\Buildiq\Repair
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Repair;

use OCA\Buildiq\Kernel\Contracts\SettingsServiceInterface;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Log\LoggerInterface;

/**
 * Repair step that initializes Buildiq configuration via SettingsService.
 */
class InitializeSettings implements IRepairStep {
	/**
	 * Constructor for InitializeSettings.
	 *
	 * @param SettingsServiceInterface $settingsService The settings service
	 * @param LoggerInterface $logger The logger interface
	 *
	 * @return void
	 */
	public function __construct(
		private SettingsServiceInterface $settingsService,
		private LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Get the name of this repair step.
	 *
	 * @return string
	 */
	#[\Override]
	public function getName(): string {
		return 'Initialize Buildiq register and schemas via ConfigurationService';
	}//end getName()

	/**
	 * Run the repair step to initialize Buildiq configuration.
	 *
	 * @param IOutput $output The output interface for progress reporting
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-settings-and-observability/tasks.md#task-4
	 */
	#[\Override]
	public function run(IOutput $output): void {
		$output->info('Initializing Buildiq configuration...');

		if ($this->settingsService->isOpenRegisterAvailable() === false) {
			$output->warning(
				'OpenRegister is not installed or enabled. Skipping auto-configuration.'
			);
			$this->logger->warning(
				'Buildiq: OpenRegister not available, skipping register initialization'
			);
			return;
		}

		try {
			$this->reportImport(output: $output, result: $this->settingsService->reloadConfiguration());
		} catch (\Throwable $e) {
			$output->warning('Could not auto-configure Buildiq: ' . $e->getMessage());
			$this->logger->error(
				'Buildiq initialization failed',
				['exception' => $e->getMessage()]
			);
		}//end try
	}//end run()

	/**
	 * Report the outcome of the configuration import.
	 *
	 * @param IOutput $output The output interface for progress reporting
	 * @param array<string,mixed> $result The reloadConfiguration result
	 *
	 * @return void
	 */
	private function reportImport(IOutput $output, array $result): void {
		if ($result['success'] === true) {
			$version = ($result['version'] ?? 'unknown');
			$output->info(
				'Buildiq configuration imported successfully (version: ' . $version . ')'
			);
			return;
		}

		$message = ($result['message'] ?? 'unknown error');
		$output->warning(
			'Buildiq configuration import issue: ' . $message
		);
	}//end reportImport()
}//end class
