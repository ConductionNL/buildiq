<?php

/**
 * Unit tests for SettingsService.
 *
 * Covers REQ-OBS-001 (settings read returns config + metadata),
 * REQ-OBS-002 (update persists only whitelisted keys),
 * REQ-OBS-003 (load/reload configuration idempotent / force).
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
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

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\CallerContext;
use OCA\Buildiq\Service\PermissionResolver;
use OCA\Buildiq\Service\SettingsService;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/**
 * Tests for {@see SettingsService}.
 */
final class SettingsServiceTest extends TestCase {

	/**
	 * @var IAppConfig&MockObject
	 */
	private IAppConfig&MockObject $appConfig;

	/**
	 * @var IAppManager&MockObject
	 */
	private IAppManager&MockObject $appManager;

	/**
	 * @var ContainerInterface&MockObject
	 */
	private ContainerInterface&MockObject $container;

	/**
	 * @var IGroupManager&MockObject
	 */
	private IGroupManager&MockObject $groupManager;

	/**
	 * @var IUserSession&MockObject
	 */
	private IUserSession&MockObject $userSession;

	/**
	 * Set up shared mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->appManager = $this->createMock(IAppManager::class);
		$this->container = $this->createMock(ContainerInterface::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->userSession = $this->createMock(IUserSession::class);
	}//end setUp()

	/**
	 * Build the SUT with the shared mocks.
	 *
	 * @return SettingsService
	 */
	private function sut(): SettingsService {
		return new SettingsService(
			appConfig: $this->appConfig,
			appManager: $this->appManager,
			container: $this->container,
			caller: new CallerContext(
				userSession: $this->userSession,
				groupManager: $this->groupManager,
				permissionResolver: $this->createMock(PermissionResolver::class)
			),
			logger: new NullLogger(),
		);
	}//end sut()

	/**
	 * REQ-OBS-001 — getSettings() returns CONFIG_KEYS values plus metadata.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/settings-and-observability/spec.md#scenario-authenticated-read
	 */
	public function testGetSettingsReturnsConfigKeysAndMetadata(): void {
		$this->appConfig->method('getValueString')->willReturn('my-register');
		$this->appManager->method('isInstalled')->with('openregister')->willReturn(true);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$this->userSession->method('getUser')->willReturn($user);
		$this->groupManager->method('isAdmin')->with('alice')->willReturn(true);

		$settings = $this->sut()->getSettings();

		self::assertArrayHasKey('register', $settings);
		self::assertSame('my-register', $settings['register']);
		self::assertTrue($settings['openregisters']);
		self::assertTrue($settings['isAdmin']);
	}//end testGetSettingsReturnsConfigKeysAndMetadata()

	/**
	 * A fresh install has no stored register: the setting reads as the app's
	 * own `buildiq` register, as the admin tutorial promises, not as ''.
	 *
	 * @return void
	 */
	public function testGetSettingsDefaultsRegisterToTheAppRegisterWhenUnset(): void {
		// Behave like IAppConfig on an absent key: hand back the default.
		$this->appConfig->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => $default
		);
		$this->appManager->method('isInstalled')->willReturn(true);
		$this->userSession->method('getUser')->willReturn(null);

		$settings = $this->sut()->getSettings();

		self::assertSame('buildiq', $settings['register']);
	}//end testGetSettingsDefaultsRegisterToTheAppRegisterWhenUnset()

	/**
	 * A register saved as '' (the form submitted with the field cleared) also
	 * reads back as the app's own register.
	 *
	 * @return void
	 */
	public function testGetSettingsTreatsAStoredEmptyRegisterAsTheDefault(): void {
		$this->appConfig->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => ($key === 'register') ? '' : $default
		);
		$this->appManager->method('isInstalled')->willReturn(true);
		$this->userSession->method('getUser')->willReturn(null);

		$settings = $this->sut()->getSettings();

		self::assertSame('buildiq', $settings['register']);
		// Other keys keep their plain semantics: an empty registry_url stays empty.
		self::assertSame('', $settings['registry_url']);
	}//end testGetSettingsTreatsAStoredEmptyRegisterAsTheDefault()

	/**
	 * REQ-OBS-001 — isAdmin is false when no user is signed in.
	 *
	 * @return void
	 */
	public function testGetSettingsIsAdminFalseWhenUnauthenticated(): void {
		$this->appConfig->method('getValueString')->willReturn('');
		$this->appManager->method('isInstalled')->willReturn(false);
		$this->userSession->method('getUser')->willReturn(null);

		$settings = $this->sut()->getSettings();

		self::assertFalse($settings['isAdmin']);
		self::assertFalse($settings['openregisters']);
	}//end testGetSettingsIsAdminFalseWhenUnauthenticated()

	/**
	 * REQ-OBS-002 — updateSettings() persists only CONFIG_KEYS (whitelisted).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/settings-and-observability/spec.md#scenario-persist-a-known-key
	 */
	public function testUpdateSettingsPersistsOnlyWhitelistedKeys(): void {
		$this->appConfig->expects(self::once())
			->method('setValueString')
			->with(self::anything(), 'register', 'buildiq');

		$this->appConfig->method('getValueString')->willReturn('buildiq');
		$this->appManager->method('isInstalled')->willReturn(false);
		$this->userSession->method('getUser')->willReturn(null);

		$result = $this->sut()->updateSettings(['register' => 'buildiq', 'unknown_key' => 'ignored']);

		self::assertSame('buildiq', $result['register']);
	}//end testUpdateSettingsPersistsOnlyWhitelistedKeys()

	/**
	 * A saved registry URL is stored in the buildiq app config and read back by getSettings().
	 *
	 * @return void
	 *
	 * @spec openspec/specs/openbuild-remote-template-store/spec.md#scenario-saving-a-registry-url-persists-it-as-an-app-config-value
	 */
	public function testASavedRegistryUrlIsStoredAndReadBack(): void {
		$stored = [];
		$this->appConfig->method('setValueString')->willReturnCallback(
			static function (string $app, string $key, string $value) use (&$stored): bool {
				$stored[$app][$key] = $value;
				return true;
			}
		);
		$this->appConfig->method('getValueString')->willReturnCallback(
			static function (string $app, string $key, string $default='') use (&$stored): string {
				return $stored[$app][$key] ?? $default;
			}
		);
		$this->appManager->method('isInstalled')->willReturn(false);
		$this->userSession->method('getUser')->willReturn(null);

		$this->sut()->updateSettings(['registry_url' => 'https://store.example.org']);

		self::assertSame('https://store.example.org', $stored['buildiq']['registry_url'] ?? null);
		$settings = $this->sut()->getSettings();
		self::assertSame('https://store.example.org', $settings['registry_url']);
		self::assertTrue($settings['storeConfigured']);
	}//end testASavedRegistryUrlIsStoredAndReadBack()

	/**
	 * REQ-OBS-002 — updateSettings() ignores keys not in CONFIG_KEYS.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/settings-and-observability/spec.md#scenario-unknown-key-ignored
	 */
	public function testUpdateSettingsIgnoresUnknownKeys(): void {
		$this->appConfig->expects(self::never())->method('setValueString');

		$this->appConfig->method('getValueString')->willReturn('');
		$this->appManager->method('isInstalled')->willReturn(false);
		$this->userSession->method('getUser')->willReturn(null);

		$this->sut()->updateSettings(['unknown' => 'value', 'anotherUnknown' => 'val2']);
	}//end testUpdateSettingsIgnoresUnknownKeys()

	/**
	 * REQ-OBS-003 — loadConfiguration() returns failure when OpenRegister absent.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/settings-and-observability/spec.md#scenario-openregister-absent
	 */
	public function testLoadConfigurationFailsWhenOpenRegisterAbsent(): void {
		$this->appManager->method('isInstalled')->willReturn(false);
		$this->container->expects(self::never())->method('get');

		$result = $this->sut()->loadConfiguration();

		self::assertFalse($result['success']);
		self::assertStringContainsString('OpenRegister', $result['message']);
	}//end testLoadConfigurationFailsWhenOpenRegisterAbsent()

	/**
	 * REQ-OBS-003 — reloadConfiguration() calls importFromApp with force:true.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/settings-and-observability/spec.md#scenario-forced-reload
	 */
	public function testReloadConfigurationCallsImportWithForceTrue(): void {
		$this->appManager->method('isInstalled')->willReturn(true);

		$calls = [];
		$configService = new class($calls) {
			/**
			 * @param array<int,bool> $calls Collects force arguments.
			 */
			public function __construct(
				private array &$calls,
			) {
			}//end __construct()

			/**
			 * @param string $appId App identifier.
			 * @param array<string,mixed> $data Config data.
			 * @param string $version Version string.
			 * @param bool $force Force flag.
			 *
			 * @return array<string,mixed>
			 */
			public function importFromApp(string $appId, array $data, string $version, bool $force): array {
				$this->calls[] = $force;
				return ['version' => '1.0.0'];
			}//end importFromApp()
		};

		$this->container->method('get')->willReturn($configService);

		$result = $this->sut()->reloadConfiguration();

		// The bundled register file ships with the app, so the import runs.
		self::assertTrue($result['success']);
		self::assertSame([true], $calls, 'reloadConfiguration must pass force:true');
	}//end testReloadConfigurationCallsImportWithForceTrue()

	/**
	 * REQ-BQOM-002 — "Let apps work offline" is off unless an admin switched it on, and is saved as a boolean.
	 *
	 * @return void
	 */
	public function testOfflineAppsAreOffByDefaultAndSavedAsABoolean(): void {
		$stored = [];
		$this->appConfig->method('getValueString')->willReturn('');
		$this->appConfig->method('getValueBool')->willReturnCallback(
			static function (string $app, string $key, bool $default = false) use (&$stored): bool {
				return ($stored[$key] ?? $default);
			}
		);
		$this->appConfig->method('setValueBool')->willReturnCallback(
			static function (string $app, string $key, bool $value) use (&$stored): bool {
				$stored[$key] = $value;
				return true;
			}
		);
		$this->appManager->method('isInstalled')->willReturn(false);
		$this->userSession->method('getUser')->willReturn(null);

		$service = $this->sut();
		self::assertFalse($service->offlineAppsAllowed());
		self::assertFalse($service->getSettings()['allow_offline_apps']);

		$result = $service->updateSettings(['allow_offline_apps' => 'true']);
		self::assertSame(['allow_offline_apps' => true], $stored);
		self::assertTrue($result['allow_offline_apps']);
		self::assertTrue($service->offlineAppsAllowed());

		$service->updateSettings(['allow_offline_apps' => false]);
		self::assertFalse($service->offlineAppsAllowed());

		// A save that does not name the setting leaves it as it is.
		$service->updateSettings(['allow_offline_apps' => true]);
		$service->updateSettings(['register' => 'buildiq']);
		self::assertTrue($service->offlineAppsAllowed());
	}//end testOfflineAppsAreOffByDefaultAndSavedAsABoolean()
}//end class
