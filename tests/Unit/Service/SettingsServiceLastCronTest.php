<?php

/**
 * Unit tests for the background-jobs reading SettingsService hands the admin page.
 *
 * Covers admin-general-board-cards task 1.2: the Health card shows when
 * Nextcloud's background jobs last ran. Only an admin's settings carry it.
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
use OCP\Exceptions\AppConfigTypeConflictException;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/**
 * Tests for `last_cron` in {@see SettingsService::getSettings()}.
 */
final class SettingsServiceLastCronTest extends TestCase {

	/**
	 * @var IAppConfig&MockObject
	 */
	private IAppConfig&MockObject $appConfig;

	/**
	 * Set up the app config mock.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->appConfig = $this->createMock(originalClassName: IAppConfig::class);
		$this->appConfig->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => $default
		);
		$this->appConfig->method('getValueBool')->willReturn(false);
	}//end setUp()

	/**
	 * Build the SUT with a signed-in user who is, or is not, an admin.
	 *
	 * @param bool $admin Whether the signed-in user is an admin.
	 *
	 * @return SettingsService
	 */
	private function sut(bool $admin): SettingsService {
		$user = $this->createMock(originalClassName: IUser::class);
		$user->method('getUID')->willReturn('alice');
		$userSession = $this->createMock(originalClassName: IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$groupManager = $this->createMock(originalClassName: IGroupManager::class);
		$groupManager->method('isAdmin')->willReturn($admin);

		$appManager = $this->createMock(originalClassName: IAppManager::class);
		$appManager->method('isInstalled')->willReturn(true);

		return new SettingsService(
			appConfig: $this->appConfig,
			appManager: $appManager,
			container: $this->createMock(originalClassName: ContainerInterface::class),
			caller: new CallerContext(
				userSession: $userSession,
				groupManager: $groupManager,
				permissionResolver: $this->createMock(originalClassName: PermissionResolver::class)
			),
			logger: new NullLogger(),
		);
	}//end sut()

	/**
	 * An admin gets the timestamp Nextcloud wrote at its last cron run.
	 *
	 * @return void
	 */
	public function testAnAdminGetsTheLastCronRun(): void {
		$this->appConfig->method('getValueInt')->willReturnCallback(
			static function (string $app, string $key, int $default = 0): int {
				self::assertSame(expected: 'core', actual: $app);
				self::assertSame(expected: 'lastcron', actual: $key);
				return 1764460800;
			}
		);

		$settings = $this->sut(admin: true)->getSettings();

		self::assertSame(expected: 1764460800, actual: $settings['last_cron']);
		self::assertTrue(condition: $settings['openregisters']);
	}//end testAnAdminGetsTheLastCronRun()

	/**
	 * Anyone else gets 0 and the value is never read.
	 *
	 * @return void
	 */
	public function testANonAdminGetsZero(): void {
		$this->appConfig->expects($this->never())->method('getValueInt');

		$settings = $this->sut(admin: false)->getSettings();

		self::assertSame(expected: 0, actual: $settings['last_cron']);
	}//end testANonAdminGetsZero()

	/**
	 * A value stored with another type reads as "never" instead of failing the page.
	 *
	 * @return void
	 */
	public function testATypeConflictReadsAsNever(): void {
		$this->appConfig->method('getValueInt')->willThrowException(new AppConfigTypeConflictException('type conflict'));

		$settings = $this->sut(admin: true)->getSettings();

		self::assertSame(expected: 0, actual: $settings['last_cron']);
	}//end testATypeConflictReadsAsNever()
}//end class
