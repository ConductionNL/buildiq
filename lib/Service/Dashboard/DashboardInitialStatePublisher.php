<?php

/**
 * Buildiq dashboard initial state publisher
 *
 * Publishes the facts the dashboard page hands its frontend through
 * `IInitialState` that do not depend on the page: the caller's group ids,
 * whether apps may work offline, whether app owners may add script steps and
 * whether the organisation scope is offered.
 * Taken out of DashboardController so the controller stays under phpmd's
 * parameter limit.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service\Dashboard
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/installable-offline-apps/spec.md#requirement-offline-is-the-administrators-choice-first-req-bqom-002
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service\Dashboard;

use OCA\Buildiq\Kernel\Contracts\SettingsServiceInterface;
use OCA\Buildiq\Service\AppOrganisationGuard;
use OCP\AppFramework\Services\IInitialState;
use OCP\IGroupManager;
use OCP\IUserSession;
use Throwable;

/**
 * Publishes the dashboard's caller- and instance-level initial state.
 *
 * @spec openspec/specs/installable-offline-apps/spec.md#requirement-offline-is-the-administrators-choice-first-req-bqom-002
 */
final class DashboardInitialStatePublisher {
	/**
	 * Constructor.
	 *
	 * @param IInitialState                 $initialState The page's initial state.
	 * @param IUserSession                  $userSession  The caller.
	 * @param IGroupManager                 $groupManager Reads the caller's groups.
	 * @param SettingsServiceInterface|null $settings     The instance settings; none, both switches read off.
	 * @param AppOrganisationGuard|null     $organisationGuard Tells whether OpenRegister's multitenancy is on.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly IInitialState $initialState,
		private readonly IUserSession $userSession,
		private readonly IGroupManager $groupManager,
		private readonly ?SettingsServiceInterface $settings=null,
		private readonly ?AppOrganisationGuard $organisationGuard=null,
	) {
	}//end __construct()

	/**
	 * Publish what a standalone app needs: the caller's group ids and whether
	 * apps may work offline.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/installable-offline-apps/spec.md#requirement-offline-is-the-administrators-choice-first-req-bqom-002
	 */
	public function publishForRuntime(): void {
		$this->publishCurrentUserGroups();
		$this->initialState->provideInitialState('offlineAppsAllowed', $this->offlineAllowed());
	}//end publishForRuntime()

	/**
	 * Publish what the designer needs: the runtime facts, whether app owners
	 * may add script steps and whether the organisation scope is offered (only
	 * while OpenRegister's multitenancy is on, REQ-BQOS-001).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-05-logic-script-step/specs/automation-script-step/spec.md#requirement-the-composer-offers-a-script-step-req-bqss-001
	 */
	public function publishForDesigner(): void {
		$this->publishForRuntime();
		$this->initialState->provideInitialState('scriptStepsAllowed', $this->scriptStepsAllowed());
		$this->initialState->provideInitialState(
			'organisationScopeAvailable',
			$this->organisationGuard?->multitenancyOn() === true
		);
	}//end publishForDesigner()

	/**
	 * Publish the caller's Nextcloud group ids; none for an anonymous caller.
	 *
	 * @return void
	 */
	private function publishCurrentUserGroups(): void {
		$user = $this->userSession->getUser();
		if ($user === null) {
			$this->initialState->provideInitialState('currentUserGroups', []);
			return;
		}

		$gids = [];
		foreach ($this->groupManager->getUserGroups($user) as $group) {
			$gids[] = $group->getGID();
		}

		$this->initialState->provideInitialState('currentUserGroups', $gids);
	}//end publishCurrentUserGroups()

	/**
	 * Whether apps may work offline; off when the setting cannot be read.
	 *
	 * @return bool
	 */
	private function offlineAllowed(): bool {
		try {
			return $this->settings?->offlineAppsAllowed() === true;
		} catch (Throwable) {
			return false;
		}
	}//end offlineAllowed()

	/**
	 * Whether app owners may add script steps; off when the setting cannot be read.
	 *
	 * @return bool
	 */
	private function scriptStepsAllowed(): bool {
		try {
			return $this->settings?->scriptStepsAllowed() === true;
		} catch (Throwable) {
			return false;
		}
	}//end scriptStepsAllowed()
}//end class
