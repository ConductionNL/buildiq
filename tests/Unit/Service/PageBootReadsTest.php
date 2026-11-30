<?php

/**
 * Tests for PageBootReads: the setup status and walkthrough preferences a
 * buildiq page carries as initial state.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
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
 * @spec openspec/specs/first-time-setup/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Controller\SetupController;
use OCA\Buildiq\Service\PageBootReads;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IUser;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * Tests for {@see PageBootReads}.
 */
class PageBootReadsTest extends TestCase {

	/**
	 * A user with this uid.
	 *
	 * @param string $uid The user id.
	 *
	 * @return IUser
	 */
	private function user(string $uid): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		return $user;
	}//end user()

	/**
	 * The service under test.
	 *
	 * @param bool $isAdmin Whether the user is an admin.
	 * @param ContainerInterface|null $container The container; a never-called one when null.
	 * @param array<string,string> $prefs Stored user values, by config key.
	 *
	 * @return PageBootReads
	 */
	private function reads(bool $isAdmin, ?ContainerInterface $container=null, array $prefs=[]): PageBootReads {
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isAdmin')->willReturn($isAdmin);
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturnCallback(
			static function (string $uid, string $app, string $key, $default='') use ($prefs) {
				return $prefs[$key] ?? $default;
			}
		);
		if ($container === null) {
			$container = $this->createMock(ContainerInterface::class);
			$container->expects($this->never())->method('get');
		}

		return new PageBootReads(container: $container, config: $config, groups: $groups);
	}//end reads()

	/**
	 * A non-admin gets the endpoint's 403 as `{ forbidden: true }`, without
	 * the setup controller being built.
	 *
	 * @return void
	 */
	public function testANonAdminReadsForbidden(): void {
		$this->assertSame(['forbidden' => true], $this->reads(isAdmin: false)->setupStatus(user: $this->user('jan')));
	}//end testANonAdminReadsForbidden()

	/**
	 * An admin gets the document the status endpoint answers.
	 *
	 * @return void
	 */
	public function testAnAdminReadsTheSetupReport(): void {
		$report = ['version' => 1, 'completed' => true, 'steps' => ['welcome' => ['done' => true]]];
		$setup = $this->createMock(SetupController::class);
		$setup->expects($this->once())->method('report')->willReturn($report);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->with(SetupController::class)->willReturn($setup);

		$this->assertSame($report, $this->reads(isAdmin: true, container: $container)->setupStatus(user: $this->user('admin')));
	}//end testAnAdminReadsTheSetupReport()

	/**
	 * When the report cannot be read the page carries none, so the browser
	 * asks the endpoint as before.
	 *
	 * @return void
	 */
	public function testAFailingReportIsLeftToTheBrowser(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willThrowException(new RuntimeException('no OpenRegister'));

		$this->assertNull($this->reads(isAdmin: true, container: $container)->setupStatus(user: $this->user('admin')));
	}//end testAFailingReportIsLeftToTheBrowser()

	/**
	 * The walkthrough preferences are read under the keys the preferences
	 * endpoint stores them (sanitised, `pref_` prefixed); unset reads null.
	 *
	 * @return void
	 */
	public function testWalkthroughPreferencesUseThePreferenceEndpointKeys(): void {
		$reads = $this->reads(isAdmin: false, prefs: ['pref_walkthroughcompletedversion' => '3']);

		$this->assertSame(['seen' => '3', 'progress' => null], $reads->walkthroughPreferences(user: $this->user('jan')));
	}//end testWalkthroughPreferencesUseThePreferenceEndpointKeys()
}//end class
