<?php

/**
 * Buildiq Settings Service
 *
 * Service for managing Buildiq application configuration and settings.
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
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Kernel\AppIdentity;
use OCA\Buildiq\Kernel\Contracts\SettingsServiceInterface;
use OCA\Buildiq\Service\Automation\ScriptStepSweep;
use OCA\Buildiq\Service\Connection\ConnectionReporter;
use OCP\App\IAppManager;
use OCP\Exceptions\AppConfigTypeConflictException;
use OCP\IAppConfig;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Service for managing Buildiq application configuration and settings.
 *
 * @spec openspec/specs/openbuild-remote-template-store/spec.md
 */
class SettingsService implements SettingsServiceInterface {

	/**
	 * Configuration keys managed by this service (plain read/write).
	 *
	 * @var array<string>
	 */
	private const CONFIG_KEYS = [
		'register',
		'registry_url',
		'registry_register',
	];

	/**
	 * Per-key default values. Keys absent here default to ''.
	 * `register` defaults to the app's own register, the one the repair step
	 * imports, so a fresh install shows it instead of an empty field.
	 * `registry_register` defaults to `buildiq` (the catalogue's register
	 * segment); `registry_url` defaults to '' so the store stays hidden until an
	 * admin configures it (the placeholder URL is only a UI hint, never stored).
	 *
	 * @var array<string, string>
	 */
	private const CONFIG_DEFAULTS = [
		'register' => ApplicationVersionService::REGISTER_SLUG,
		'registry_register' => 'buildiq',
	];

	/**
	 * Keys whose stored empty value also falls back to the default.
	 *
	 * Saving the admin form with the field cleared writes '', and an empty
	 * register points Buildiq nowhere. Reading that back as the app's own
	 * register keeps the field and the app in agreement.
	 *
	 * @var array<string>
	 */
	private const EMPTY_MEANS_DEFAULT = [
		'register',
	];

	/**
	 * Boolean config keys and their defaults. `allow_offline_apps` is the
	 * instance setting "Let apps work offline": while it is off no app gets an
	 * offline worker, whatever its manifest declares (pages-installable-offline-
	 * and-mobile, REQ-BQOM-002).
	 *
	 * @var array<string, bool>
	 */
	private const BOOL_KEYS = [
		'allow_offline_apps' => false,
	];

	/**
	 * Write-only config keys — accepted on update but NEVER returned by
	 * getSettings(). The remote registry read token lives here.
	 *
	 * @var array<string>
	 */
	private const SECRET_KEYS = [
		'registry_token',
	];

	/**
	 * Constructor for the SettingsService.
	 *
	 * @param IAppConfig $appConfig The app config interface
	 * @param IAppManager $appManager The app manager
	 * @param ContainerInterface $container The container
	 * @param CallerContext $caller The caller's session, group memberships and the shared permission matcher.
	 * @param LoggerInterface $logger The logger
	 * @param ConnectionReporter|null $connectionReporter Asks integriq to look again after a store save.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/adopt-connection-registry/specs/app-connections/spec.md#requirement-req-biq-conn-002-a-store-settings-save-asks-integriq-to-look-again
	 */
	public function __construct(
		private IAppConfig $appConfig,
		private IAppManager $appManager,
		private ContainerInterface $container,
		private CallerContext $caller,
		private LoggerInterface $logger,
		private ?ConnectionReporter $connectionReporter = null,
	) {
	}//end __construct()

	/**
	 * Check whether OpenRegister is installed and available.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-settings-and-observability/tasks.md#task-1
	 */
	#[\Override]
	public function isOpenRegisterAvailable(): bool {
		return $this->appManager->isInstalled('openregister');
	}//end isOpenRegisterAvailable()

	/**
	 * Whether the instance lets apps work offline ("Let apps work offline", off by default).
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/installable-offline-apps/spec.md#requirement-offline-is-the-administrators-choice-first-req-bqom-002
	 */
	#[\Override]
	public function offlineAppsAllowed(): bool {
		return $this->appConfig->getValueBool(AppIdentity::APP_ID, 'allow_offline_apps', self::BOOL_KEYS['allow_offline_apps']);
	}//end offlineAppsAllowed()

	/**
	 * Whether the instance lets app owners add script steps to automations ("Allow script steps", off by default).
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-12-05-logic-script-step/specs/automation-script-step/spec.md#requirement-the-composer-offers-a-script-step-req-bqss-001
	 */
	#[\Override]
	public function scriptStepsAllowed(): bool {
		return $this->appConfig->getValueBool(AppIdentity::APP_ID, ScriptStepSweep::SETTING, false);
	}//end scriptStepsAllowed()

	/**
	 * Retrieve all current settings.
	 *
	 * Returns a flat array containing all app config values plus metadata
	 * fields (openregisters, isAdmin) consumed by the frontend.
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-settings-and-observability/tasks.md#task-1
	 */
	#[\Override]
	public function getSettings(): array {
		$settings = [];
		foreach (self::CONFIG_KEYS as $key) {
			$default = (self::CONFIG_DEFAULTS[$key] ?? '');
			$value = $this->appConfig->getValueString(AppIdentity::APP_ID, $key, $default);
			if ($value === '' && in_array($key, self::EMPTY_MEANS_DEFAULT, true) === true) {
				$value = $default;
			}

			$settings[$key] = $value;
		}

		foreach (self::BOOL_KEYS as $key => $default) {
			$settings[$key] = $this->appConfig->getValueBool(AppIdentity::APP_ID, $key, $default);
		}

		$user = $this->caller->userSession->getUser();
		$isAdmin = ($user !== null && $this->caller->groupManager->isAdmin($user->getUID()));

		// Remote template store (buildiq-remote-template-store): expose a
		// token-presence flag + a storeConfigured flag, but NEVER the token value.
		$registryToken = $this->appConfig->getValueString(AppIdentity::APP_ID, 'registry_token', '');

		return array_merge(
			$settings,
			[
				'openregisters' => $this->isOpenRegisterAvailable(),
				'isAdmin' => $isAdmin,
				'registry_token_set' => ($registryToken !== ''),
				// `registry_url` is one of self::CONFIG_KEYS, so the loop above
				// always set it — the `?? ''` this replaces was unreachable.
				'storeConfigured' => (trim($settings['registry_url']) !== ''),
				// "Allow code on pages" (pages-custom-code, REQ-BQCC-005): off by
				// default, read as a boolean, the same read saveManifest() makes.
				PageCodeGuard::SETTING => $this->appConfig->getValueBool(AppIdentity::APP_ID, PageCodeGuard::SETTING, false),
				// "Allow script steps" (logic-script-step D3): off by default.
				ScriptStepSweep::SETTING => $this->appConfig->getValueBool(AppIdentity::APP_ID, ScriptStepSweep::SETTING, false),
				// The Health card of the admin page (admin-general-board-cards): when
				// Nextcloud's background jobs last ran. Admins only; 0 for anyone else.
				'last_cron' => $this->lastCronFor(isAdmin: $isAdmin),
			]
		);
	}//end getSettings()

	/**
	 * When Nextcloud's background jobs last ran, as a Unix timestamp.
	 *
	 * Nextcloud writes `core/lastcron` at the end of every cron run. Only an
	 * admin's settings carry it; anyone else, an unset key or a value of
	 * another type reads as 0 ("never").
	 *
	 * @param bool $isAdmin Whether the caller is a Nextcloud admin.
	 *
	 * @return int The timestamp, or 0.
	 *
	 * @spec openspec/changes/admin-general-board-cards/tasks.md#task-1.2
	 */
	private function lastCronFor(bool $isAdmin): int {
		if ($isAdmin === false) {
			return 0;
		}

		try {
			return max(0, $this->appConfig->getValueInt('core', 'lastcron', 0));
		} catch (AppConfigTypeConflictException) {
			return 0;
		}
	}//end lastCronFor()

	/**
	 * Update settings with the provided data.
	 *
	 * @param array<string,mixed> $data The data to update
	 *
	 * After the write it asks integriq to resolve every connection whose keys
	 * the save wrote (adopt-connection-registry). That never throws, does
	 * nothing without integriq, and never changes the result.
	 *
	 * @return array<string,mixed> The updated settings
	 *
	 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-settings-and-observability/tasks.md#task-2
	 * @spec openspec/changes/adopt-connection-registry/specs/app-connections/spec.md#requirement-req-biq-conn-002-a-store-settings-save-asks-integriq-to-look-again
	 */
	#[\Override]
	public function updateSettings(array $data): array {
		$written = [
			...$this->writeConfigKeys(data: $data),
			...$this->writeBoolKeys(data: $data),
			...$this->writeSecretKeys(data: $data),
			...$this->writePageCodeSetting(data: $data),
			...$this->writeScriptStepSetting(data: $data),
		];

		$this->connectionReporter?->refreshFromSave(savedKeys: $written);

		return $this->getSettings();
	}//end updateSettings()

	/**
	 * Write the string settings the submission carries.
	 *
	 * @param array<string,mixed> $data The submitted settings.
	 *
	 * @return list<string> The keys written.
	 */
	private function writeConfigKeys(array $data): array {
		$written = [];
		foreach (self::CONFIG_KEYS as $key) {
			if (isset($data[$key]) === true) {
				$this->appConfig->setValueString(AppIdentity::APP_ID, $key, (string)$data[$key]);
				$written[] = $key;
			}
		}

		return $written;
	}//end writeConfigKeys()

	/**
	 * Write the boolean settings the submission carries.
	 *
	 * @param array<string,mixed> $data The submitted settings.
	 *
	 * @return list<string> The keys written.
	 */
	private function writeBoolKeys(array $data): array {
		$written = [];
		foreach (array_keys(self::BOOL_KEYS) as $key) {
			if (array_key_exists($key, $data) === true) {
				$this->appConfig->setValueBool(AppIdentity::APP_ID, $key, filter_var($data[$key], FILTER_VALIDATE_BOOLEAN));
				$written[] = $key;
			}
		}

		return $written;
	}//end writeBoolKeys()

	/**
	 * Write the write-only secrets (registry_token) the submission carries.
	 *
	 * An empty submitted value means "leave the stored token unchanged", so re-saving
	 * the form does not wipe a stored token (the form never receives the value back).
	 * `sensitive: true` makes Nextcloud encrypt it at rest and redact it from
	 * `occ config:app:get`, `occ config:list` and every support/status dump.
	 *
	 * @param array<string,mixed> $data The submitted settings.
	 *
	 * @return list<string> The keys written.
	 */
	private function writeSecretKeys(array $data): array {
		$written = [];
		foreach (self::SECRET_KEYS as $key) {
			if (isset($data[$key]) === true && (string)$data[$key] !== '') {
				$this->appConfig->setValueString(AppIdentity::APP_ID, $key, (string)$data[$key], sensitive: true);
				$written[] = $key;
			}
		}

		return $written;
	}//end writeSecretKeys()

	/**
	 * Write "Allow code on pages" when the submission carries it.
	 *
	 * @param array<string,mixed> $data The submitted settings.
	 *
	 * @return list<string> The key written, or none.
	 *
	 * @spec openspec/changes/archive/2026-11-24-pages-custom-code/tasks.md#t01
	 */
	private function writePageCodeSetting(array $data): array {
		if (array_key_exists(PageCodeGuard::SETTING, $data) === false) {
			return [];
		}

		$this->appConfig->setValueBool(AppIdentity::APP_ID, PageCodeGuard::SETTING, $this->isOn(value: $data[PageCodeGuard::SETTING]));

		return [PageCodeGuard::SETTING];
	}//end writePageCodeSetting()

	/**
	 * Write "Allow script steps" when the submission carries it, and disable
	 * every automation holding a script step when it goes from on to off.
	 *
	 * @param array<string,mixed> $data The submitted settings.
	 *
	 * @return list<string> The key written, or none.
	 *
	 * @spec openspec/changes/archive/2026-12-05-logic-script-step/specs/automation-script-step/spec.md#requirement-the-script-runs-only-in-the-code-runner-req-bqss-003
	 */
	private function writeScriptStepSetting(array $data): array {
		if (array_key_exists(ScriptStepSweep::SETTING, $data) === false) {
			return [];
		}

		$wasOn = $this->appConfig->getValueBool(AppIdentity::APP_ID, ScriptStepSweep::SETTING, false);
		$isOn  = $this->isOn(value: $data[ScriptStepSweep::SETTING]);
		$this->appConfig->setValueBool(AppIdentity::APP_ID, ScriptStepSweep::SETTING, $isOn);
		if ($wasOn === true && $isOn === false) {
			$counts = $this->container->get(ScriptStepSweep::class)->disableAll();
			$this->logger->info('Buildiq: script steps turned off; disabled ' . $counts['disabled'] . ' automation(s), ' . $counts['failed'] . ' failed.');
		}

		return [ScriptStepSweep::SETTING];
	}//end writeScriptStepSetting()

	/**
	 * Whether a submitted toggle value means "on".
	 *
	 * A JSON body carries a boolean; a form or query string carries "true",
	 * "1" or "on". Anything else, including null, is off.
	 *
	 * @param mixed $value The submitted value.
	 *
	 * @return bool True when the value means on.
	 *
	 * @spec openspec/changes/archive/2026-11-24-pages-custom-code/tasks.md#t01
	 */
	private function isOn(mixed $value): bool {
		if (is_bool($value) === true) {
			return $value;
		}

		if (is_scalar($value) === false) {
			return false;
		}

		return in_array(strtolower(trim((string)$value)), ['true', '1', 'on'], true);
	}//end isOn()

	/**
	 * Load configuration from openbuild_register.json via OpenRegister.
	 *
	 * Idempotent — relies on OR's ConfigurationService::importFromApp to
	 * detect already-imported state and short-circuit. Call
	 * reloadConfiguration() to force a re-import.
	 *
	 * @return array<string,mixed> Result with success flag, message, and version.
	 *
	 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-settings-and-observability/tasks.md#task-3
	 */
	public function loadConfiguration(): array {
		return $this->doLoadConfiguration(force: false);
	}//end loadConfiguration()

	/**
	 * Force a re-import of openbuild_register.json via OpenRegister, ignoring
	 * any cached or already-imported state.
	 *
	 * Used by the InitializeSettings repair step and the admin "Reload" action.
	 *
	 * @return array<string,mixed> Result with success flag, message, and version.
	 *
	 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-25-settings-and-observability/tasks.md#task-3
	 */
	#[\Override]
	public function reloadConfiguration(): array {
		return $this->doLoadConfiguration(force: true);
	}//end reloadConfiguration()

	/**
	 * Shared implementation of the configuration import — private so the
	 * boolean flag never reaches the public API.
	 *
	 * @param bool $force Whether to force re-import.
	 *
	 * @return array<string,mixed>
	 */
	private function doLoadConfiguration(bool $force): array {
		if ($this->isOpenRegisterAvailable() === false) {
			$this->logger->warning('Buildiq: OpenRegister not available, skipping register initialization');
			return self::failure(message: 'OpenRegister is not installed or enabled.');
		}

		return (new RegisterConfigLoader(container: $this->container, logger: $this->logger))->load(force: $force);
	}//end doLoadConfiguration()

	/**
	 * A failed configuration-load result.
	 *
	 * @param string $message The failure message.
	 *
	 * @return array{success:false,message:string}
	 */
	private static function failure(string $message): array {
		return [
			'success' => false,
			'message' => $message,
		];
	}//end failure()

}//end class
