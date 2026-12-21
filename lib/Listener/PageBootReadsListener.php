<?php

/**
 * Buildiq PageBootReadsListener
 *
 * While buildiq's own page (the `index` template) renders for a signed-in
 * user, carries the shell's boot reads as initial state: the setup status
 * (`setup_status`), the walkthrough preferences (`walkthrough_preferences`)
 * and every stored preference (`user_preferences`, the saved-view menu and
 * list columns among them). nextcloud-vue reads them before it would ask
 * `GET /api/setup/status` and `GET /api/preferences/{key}`, so those requests
 * leave the page's first burst. Anything that cannot be read now is left out and the browser asks
 * as before.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Listener
 * @package  OCA\Buildiq\Listener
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

namespace OCA\Buildiq\Listener;

use OCA\Buildiq\Kernel\AppIdentity;
use OCA\Buildiq\Kernel\Contracts\PageBootReadsInterface;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IUser;
use OCP\IUserSession;

/**
 * Carries the boot reads on buildiq's page.
 *
 * @spec openspec/specs/first-time-setup/spec.md
 *
 * @template-implements IEventListener<Event>
 */
class PageBootReadsListener implements IEventListener {

	/**
	 * The template buildiq's SPA renders (DashboardController::page()).
	 *
	 * @var string
	 */
	private const PAGE_TEMPLATE = 'index';

	/**
	 * Constructor
	 *
	 * @param IInitialState $initialState Buildiq's initial-state writer.
	 * @param IUserSession $userSession The signed-in user.
	 * @param PageBootReadsInterface $bootReads Answers the boot reads.
	 *
	 * @spec openspec/specs/first-time-setup/spec.md
	 */
	public function __construct(
		private readonly IInitialState $initialState,
		private readonly IUserSession $userSession,
		private readonly PageBootReadsInterface $bootReads,
	) {
	}//end __construct()

	/**
	 * Provide the boot reads when buildiq's page renders.
	 *
	 * @param Event $event The template-rendering event.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/first-time-setup/spec.md
	 * @spec openspec/specs/openbuild-walkthrough-editor/spec.md
	 * @spec openspec/specs/frontend-foundation/spec.md
	 */
	#[\Override]
	public function handle(Event $event): void {
		if (($event instanceof BeforeTemplateRenderedEvent) === false || $event->isLoggedIn() === false) {
			return;
		}

		$response = $event->getResponse();
		if ($response->getApp() !== AppIdentity::APP_ID || $response->getTemplateName() !== self::PAGE_TEMPLATE) {
			return;
		}

		$user = $this->userSession->getUser();
		if ($user === null) {
			return;
		}

		$this->provideBootReads(user: $user);
	}//end handle()

	/**
	 * Provide the boot reads of this user as initial state.
	 *
	 * @param IUser $user The signed-in user.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/first-time-setup/spec.md
	 * @spec openspec/specs/frontend-foundation/spec.md
	 */
	private function provideBootReads(IUser $user): void {
		$this->initialState->provideInitialState(
			key: 'walkthrough_preferences',
			data: $this->bootReads->walkthroughPreferences(user: $user)
		);
		$this->initialState->provideInitialState(
			key: 'user_preferences',
			data: $this->bootReads->userPreferences(user: $user)
		);
		$status = $this->bootReads->setupStatus(user: $user);
		if ($status !== null) {
			$this->initialState->provideInitialState(key: 'setup_status', data: $status);
		}
	}//end provideBootReads()
}//end class
