<?php

/**
 * AppTemplate Settings Service
 *
 * Service for managing AppTemplate application configuration and settings.
 *
 * @category Service
 * @package  OCA\AppTemplate\Service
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

namespace OCA\AppTemplate\Service;

use OCA\AppTemplate\AppInfo\Application;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IUserSession;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Service for managing AppTemplate application configuration and settings.
 */
class SettingsService {

	/**
	 * Configuration keys managed by this service.
	 *
	 * @var array<string>
	 */
	private const CONFIG_KEYS = [
		'register',
	];

	/**
	 * Constructor for the SettingsService.
	 *
	 * @param IAppConfig $appConfig The app config interface
	 * @param IAppManager $appManager The app manager
	 * @param ContainerInterface $container The container
	 * @param IGroupManager $groupManager The group manager
	 * @param IUserSession $userSession The user session
	 * @param LoggerInterface $logger The logger
	 *
	 * @return void
	 */
	public function __construct(
		private IAppConfig $appConfig,
		private IAppManager $appManager,
		private ContainerInterface $container,
		private IGroupManager $groupManager,
		private IUserSession $userSession,
		private LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Check whether OpenRegister is installed and available.
	 *
	 * @return bool
	 */
	public function isOpenRegisterAvailable(): bool {
		return $this->appManager->isInstalled('openregister');
	}//end isOpenRegisterAvailable()

	/**
	 * Retrieve all current settings.
	 *
	 * Returns a flat array containing all app config values plus metadata
	 * fields (openregisters, isAdmin) consumed by the frontend.
	 *
	 * @return array<string,mixed>
	 */
	public function getSettings(): array {
		$settings = [];
		foreach (self::CONFIG_KEYS as $key) {
			$settings[$key] = $this->appConfig->getValueString(Application::APP_ID, $key, '');
		}

		$user = $this->userSession->getUser();
		$isAdmin = ($user !== null && $this->groupManager->isAdmin($user->getUID()));

		return array_merge(
			$settings,
			[
				'openregisters' => $this->isOpenRegisterAvailable(),
				'isAdmin' => $isAdmin,
			]
		);
	}//end getSettings()

	/**
	 * Update settings with the provided data.
	 *
	 * @param array<string,mixed> $data The data to update
	 *
	 * @return array<string,mixed> The updated settings
	 */
	public function updateSettings(array $data): array {
		foreach (self::CONFIG_KEYS as $key) {
			if (isset($data[$key]) === true) {
				$this->appConfig->setValueString(Application::APP_ID, $key, (string)$data[$key]);
			}
		}

		return $this->getSettings();
	}//end updateSettings()

	/**
	 * Load configuration from app_template_register.json via OpenRegister.
	 *
	 * @param bool $force Force re-import even if already configured.
	 *
	 * @return array<string,mixed> Result with success flag, message, and version.
	 */
	public function loadConfiguration(bool $force = false): array {
		if ($this->isOpenRegisterAvailable() === false) {
			$this->logger->warning('AppTemplate: OpenRegister not available, skipping register initialization');
			return [
				'success' => false,
				'message' => 'OpenRegister is not installed or enabled.',
			];
		}

		try {
			$read = $this->readConfiguration();
			if (array_key_exists('data', $read) === false) {
				return $read;
			}

			return $this->importConfiguration(configData: $read['data'], force: $force);
		} catch (\Throwable $e) {
			$this->logger->error(
				'AppTemplate: configuration import failed',
				['exception' => $e->getMessage()]
			);
			return [
				'success' => false,
				'message' => $e->getMessage(),
			];
		}//end try
	}//end loadConfiguration()

	/**
	 * Read and parse app_template_register.json.
	 *
	 * @return array<string,mixed> `['data' => <parsed>]`, or the failure result (success false, message).
	 */
	private function readConfiguration(): array {
		$configPath = __DIR__ . '/../Settings/app_template_register.json';
		if (file_exists($configPath) === false) {
			return $this->failure(
				log: 'AppTemplate: app_template_register.json not found at ' . $configPath,
				message: 'Configuration file app_template_register.json not found.'
			);
		}

		$configContent = file_get_contents($configPath);
		if ($configContent === false) {
			return $this->failure(log: 'AppTemplate: failed to read app_template_register.json', message: 'Failed to read configuration file.');
		}

		return $this->decodeConfiguration(content: $configContent);
	}//end readConfiguration()

	/**
	 * Parse the configuration file's content.
	 *
	 * @param string $content The file content.
	 *
	 * @return array<string,mixed> `['data' => <parsed>]`, or the failure result.
	 */
	private function decodeConfiguration(string $content): array {
		$configData = json_decode($content, true);
		if (json_last_error() !== JSON_ERROR_NONE) {
			return $this->failure(
				log: 'AppTemplate: failed to parse app_template_register.json: ' . json_last_error_msg(),
				message: 'Failed to parse configuration file: ' . json_last_error_msg()
			);
		}

		return ['data' => $configData];
	}//end decodeConfiguration()

	/**
	 * Log an error and answer it as a failed load.
	 *
	 * @param string $log     The line to log.
	 * @param string $message The message to answer.
	 *
	 * @return array<string,mixed> The failure result.
	 */
	private function failure(string $log, string $message): array {
		$this->logger->error($log);
		return ['success' => false, 'message' => $message];
	}//end failure()

	/**
	 * Import the parsed configuration through OpenRegister.
	 *
	 * @param mixed $configData The parsed app_template_register.json.
	 * @param bool  $force      Force re-import even if already configured.
	 *
	 * @return array<string,mixed> Result with success flag, message, and version.
	 */
	private function importConfiguration(mixed $configData, bool $force): array {
		$configVersion = ($configData['info']['version'] ?? '0.0.0');

		$configurationService = $this->container->get('OCA\OpenRegister\Service\ConfigurationService');
		$result = (new OpenRegisterAppImport())->run(
			importer: $configurationService,
			import: ['appId' => Application::APP_ID, 'data' => $configData, 'version' => $configVersion, 'force' => $force]
		);

		return $this->importAnswer(result: $result);
	}//end importConfiguration()

	/**
	 * The load result for what the import returned.
	 *
	 * @param mixed $result The import's result.
	 *
	 * @return array<string,mixed> Result with success flag, message, and version.
	 */
	private function importAnswer(mixed $result): array {
		if (empty($result) === true) {
			return ['success' => false, 'message' => 'Import returned an empty result.'];
		}

		$this->logger->info('AppTemplate: register configuration imported successfully');
		return ['success' => true, 'message' => 'Configuration imported successfully.', 'version' => ($result['version'] ?? 'unknown')];
	}//end importAnswer()
}//end class
