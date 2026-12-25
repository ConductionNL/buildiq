<?php

/**
 * Tests for PageBootReadsListener: buildiq's page carries the setup status
 * and the walkthrough preferences as initial state.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Listener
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

namespace OCA\Buildiq\Tests\Unit\Listener;

use ArrayObject;
use OCA\Buildiq\Kernel\Contracts\PageBootReadsInterface;
use OCA\Buildiq\Listener\PageBootReadsListener;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\Event;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * Tests for {@see PageBootReadsListener}.
 */
class PageBootReadsListenerTest extends TestCase {

	/**
	 * Run the listener on an event and return what it published.
	 *
	 * @param Event $event The event.
	 * @param array<string,mixed>|null $status What the setup status read answers.
	 *
	 * @return ArrayObject<string,mixed> The published initial state, by key.
	 */
	private function publishedFor(Event $event, ?array $status=['completed' => true]): ArrayObject {
		$published = new ArrayObject();
		$initialState = $this->createMock(originalClassName: IInitialState::class);
		$initialState->method('provideInitialState')->willReturnCallback(
			static function (string $key, $data) use ($published): void {
				$published[$key] = $data;
			}
		);
		$session = $this->createMock(originalClassName: IUserSession::class);
		$session->method('getUser')->willReturn($this->createMock(originalClassName: IUser::class));
		$boot = $this->createMock(originalClassName: PageBootReadsInterface::class);
		$boot->method('walkthroughPreferences')->willReturn(['seen' => '2', 'progress' => null]);
		$boot->method('setupStatus')->willReturn($status);
		$boot->method('userPreferences')->willReturn(['values' => (object) ['cnsavedviewmenu' => '[]']]);

		$listener = new PageBootReadsListener(initialState: $initialState, userSession: $session, bootReads: $boot);
		$listener->handle(event: $event);

		return $published;
	}//end publishedFor()

	/**
	 * Buildiq's page carries both boot reads.
	 *
	 * @return void
	 */
	public function testBuildiqsPageCarriesTheBootReads(): void {
		$event = new BeforeTemplateRenderedEvent(loggedIn: true, response: new TemplateResponse(appName: 'buildiq', templateName: 'index'));

		$published = $this->publishedFor(event: $event);

		$this->assertSame(expected: ['seen' => '2', 'progress' => null], actual: $published['walkthrough_preferences']);
		$this->assertSame(expected: ['completed' => true], actual: $published['setup_status']);
		$this->assertEquals(expected: ['values' => (object) ['cnsavedviewmenu' => '[]']], actual: $published['user_preferences']);
	}//end testBuildiqsPageCarriesTheBootReads()

	/**
	 * A setup status that cannot be read now is left to the browser.
	 *
	 * @return void
	 */
	public function testAnUnreadableStatusIsLeftOut(): void {
		$event = new BeforeTemplateRenderedEvent(loggedIn: true, response: new TemplateResponse(appName: 'buildiq', templateName: 'index'));

		$published = $this->publishedFor(event: $event, status: null);

		$this->assertTrue(condition: isset($published['walkthrough_preferences']));
		$this->assertFalse(condition: isset($published['setup_status']));
	}//end testAnUnreadableStatusIsLeftOut()

	/**
	 * Other apps' pages, buildiq's other templates, anonymous renders and
	 * other events carry nothing.
	 *
	 * @return void
	 */
	public function testOtherRendersCarryNothing(): void {
		$events = [
			new BeforeTemplateRenderedEvent(loggedIn: true, response: new TemplateResponse(appName: 'files', templateName: 'index')),
			new BeforeTemplateRenderedEvent(loggedIn: true, response: new TemplateResponse(appName: 'buildiq', templateName: 'builder')),
			new BeforeTemplateRenderedEvent(loggedIn: false, response: new TemplateResponse(appName: 'buildiq', templateName: 'index')),
			new Event(),
		];

		foreach ($events as $event) {
			$this->assertSame(expected: [], actual: $this->publishedFor(event: $event)->getArrayCopy());
		}
	}//end testOtherRendersCarryNothing()

	/**
	 * A logged-in render without a session user carries nothing.
	 *
	 * @return void
	 */
	public function testARenderWithoutASessionUserCarriesNothing(): void {
		$initialState = $this->createMock(originalClassName: IInitialState::class);
		$initialState->expects($this->never())->method('provideInitialState');
		$session = $this->createMock(originalClassName: IUserSession::class);
		$session->method('getUser')->willReturn(null);
		$boot = $this->createMock(originalClassName: PageBootReadsInterface::class);
		$boot->expects($this->never())->method('walkthroughPreferences');

		$listener = new PageBootReadsListener(initialState: $initialState, userSession: $session, bootReads: $boot);
		$event    = new BeforeTemplateRenderedEvent(loggedIn: true, response: new TemplateResponse(appName: 'buildiq', templateName: 'index'));
		$listener->handle(event: $event);
	}//end testARenderWithoutASessionUserCarriesNothing()
}//end class
