<?php

/**
 * Unit tests for DashboardInitialStatePublisher.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service\Dashboard
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\Dashboard;

use OCA\Buildiq\Kernel\Contracts\SettingsServiceInterface;
use OCA\Buildiq\Service\AppOrganisationGuard;
use OCA\Buildiq\Service\Dashboard\DashboardInitialStatePublisher;
use OCP\AppFramework\Services\IInitialState;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The publisher hands the page the caller's groups and the two instance switches.
 */
#[CoversClass(DashboardInitialStatePublisher::class)]
final class DashboardInitialStatePublisherTest extends TestCase {
	/**
	 * Published key => value pairs.
	 *
	 * @var array<string, mixed>
	 */
	private array $published = [];

	/**
	 * An initial state that records what is provided.
	 *
	 * @return IInitialState
	 */
	private function initialState(): IInitialState {
		$state = $this->createMock(IInitialState::class);
		$state->method('provideInitialState')->willReturnCallback(
			function (string $key, mixed $value): void {
				$this->published[$key] = $value;
			}
		);
		return $state;
	}//end initialState()

	/**
	 * The designer gets the caller's group ids, both switches as the settings say and the organisation scope.
	 *
	 * @return void
	 */
	public function testASignedInCallerGetsTheirGroupsAndTheSwitches(): void {
		$user = $this->createMock(IUser::class);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$admins = $this->createMock(IGroup::class);
		$admins->method('getGID')->willReturn('admin');
		$makers = $this->createMock(IGroup::class);
		$makers->method('getGID')->willReturn('makers');
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('getUserGroups')->with($user)->willReturn([$admins, $makers]);
		$settings = $this->createMock(SettingsServiceInterface::class);
		$settings->method('offlineAppsAllowed')->willReturn(true);
		$settings->method('scriptStepsAllowed')->willReturn(false);

		$guard = $this->createMock(AppOrganisationGuard::class);
		$guard->method('multitenancyOn')->willReturn(true);

		(new DashboardInitialStatePublisher(initialState: $this->initialState(), userSession: $session, groupManager: $groups, settings: $settings, organisationGuard: $guard))->publishForDesigner();

		self::assertSame(['currentUserGroups' => ['admin', 'makers'], 'offlineAppsAllowed' => true, 'scriptStepsAllowed' => false, 'organisationScopeAvailable' => true], $this->published);
	}//end testASignedInCallerGetsTheirGroupsAndTheSwitches()

	/**
	 * An anonymous caller gets no groups; unreadable or missing settings read off.
	 *
	 * @return void
	 */
	public function testAnAnonymousCallerAndUnreadableSettingsPublishNothingOn(): void {
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn(null);
		$settings = $this->createMock(SettingsServiceInterface::class);
		$settings->method('offlineAppsAllowed')->willThrowException(new RuntimeException(message: 'no config'));
		$settings->method('scriptStepsAllowed')->willThrowException(new RuntimeException(message: 'no config'));

		(new DashboardInitialStatePublisher(initialState: $this->initialState(), userSession: $session, groupManager: $this->createMock(IGroupManager::class), settings: $settings))->publishForDesigner();

		self::assertSame(['currentUserGroups' => [], 'offlineAppsAllowed' => false, 'scriptStepsAllowed' => false, 'organisationScopeAvailable' => false], $this->published);
	}//end testAnAnonymousCallerAndUnreadableSettingsPublishNothingOn()

	/**
	 * A standalone app gets only the groups and the offline switch, off without settings.
	 *
	 * @return void
	 */
	public function testTheRuntimeGetsOnlyGroupsAndOfflineOffWithoutSettings(): void {
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn(null);

		(new DashboardInitialStatePublisher(initialState: $this->initialState(), userSession: $session, groupManager: $this->createMock(IGroupManager::class)))->publishForRuntime();

		self::assertSame(['currentUserGroups' => [], 'offlineAppsAllowed' => false], $this->published);
	}//end testTheRuntimeGetsOnlyGroupsAndOfflineOffWithoutSettings()
}//end class
