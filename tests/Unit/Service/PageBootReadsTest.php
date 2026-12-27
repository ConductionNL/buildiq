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
		$user = $this->createMock(originalClassName: IUser::class);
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
		$groups = $this->createMock(originalClassName: IGroupManager::class);
		$groups->method('isAdmin')->willReturn($isAdmin);
		$config = $this->createMock(originalClassName: IConfig::class);
		$config->method('getUserValue')->willReturnCallback(
			static function (string $uid, string $app, string $key, $default='') use ($prefs) {
				return $prefs[$key] ?? $default;
			}
		);
		$config->method('getUserKeys')->willReturn(array_keys($prefs));
		if ($container === null) {
			$container = $this->createMock(originalClassName: ContainerInterface::class);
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
		$this->assertSame(expected: ['forbidden' => true], actual: $this->reads(isAdmin: false)->setupStatus(user: $this->user(uid: 'jan')));
	}//end testANonAdminReadsForbidden()

	/**
	 * An admin gets the document the status endpoint answers.
	 *
	 * @return void
	 */
	public function testAnAdminReadsTheSetupReport(): void {
		$report = ['version' => 1, 'completed' => true, 'steps' => ['welcome' => ['done' => true]]];
		$setup = $this->createMock(originalClassName: SetupController::class);
		$setup->expects($this->once())->method('report')->willReturn($report);
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->with(SetupController::class)->willReturn($setup);

		$this->assertSame(expected: $report, actual: $this->reads(isAdmin: true, container: $container)->setupStatus(user: $this->user(uid: 'admin')));
	}//end testAnAdminReadsTheSetupReport()

	/**
	 * When the report cannot be read the page carries none, so the browser
	 * asks the endpoint as before.
	 *
	 * @return void
	 */
	public function testAFailingReportIsLeftToTheBrowser(): void {
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willThrowException(new RuntimeException('no OpenRegister'));

		$this->assertNull(actual: $this->reads(isAdmin: true, container: $container)->setupStatus(user: $this->user(uid: 'admin')));
	}//end testAFailingReportIsLeftToTheBrowser()

	/**
	 * The walkthrough preferences are read under the keys the preferences
	 * endpoint stores them (sanitised, `pref_` prefixed); unset reads null.
	 *
	 * @return void
	 */
	public function testWalkthroughPreferencesUseThePreferenceEndpointKeys(): void {
		$reads = $this->reads(isAdmin: false, prefs: ['pref_walkthroughcompletedversion' => '3']);

		$this->assertSame(expected: ['seen' => '3', 'progress' => null], actual: $reads->walkthroughPreferences(user: $this->user(uid: 'jan')));
	}//end testWalkthroughPreferencesUseThePreferenceEndpointKeys()

	/**
	 * Every stored `pref_` value travels under its stored key; empty values
	 * and other user values stay home.
	 *
	 * @return void
	 */
	public function testUserPreferencesCarryEveryStoredPreference(): void {
		$reads = $this->reads(
			isAdmin: false,
			prefs: [
				'pref_cnsavedviewmenu' => '[{"id":"a"}]',
				'pref_columnsapps'     => '["name"]',
				'pref_emptyone'        => '',
				'unrelated'            => 'x',
			]
		);

		$this->assertEquals(
			expected: ['values' => (object) ['cnsavedviewmenu' => '[{"id":"a"}]', 'columnsapps' => '["name"]']],
			actual: $reads->userPreferences(user: $this->user(uid: 'jan'))
		);
	}//end testUserPreferencesCarryEveryStoredPreference()

	/**
	 * Nothing stored still carries a JSON object, since the library answers
	 * only from an object.
	 *
	 * @return void
	 */
	public function testNothingStoredCarriesAnEmptyObject(): void {
		$carried = $this->reads(isAdmin: false)->userPreferences(user: $this->user(uid: 'jan'));

		$this->assertSame(expected: '{}', actual: json_encode($carried['values']));
	}//end testNothingStoredCarriesAnEmptyObject()
}//end class
