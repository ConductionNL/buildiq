<?php

/**
 * Unit tests for FormJourneyController.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/form-journey-for-a-bound-form/specs/journey-designer/spec.md#requirement-a-registration-form-can-be-authored-as-a-runnable-journey-req-bqfj-001
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Controller;

use OCA\Buildiq\Controller\FormJourneyController;
use OCA\Buildiq\Kernel\Contracts\FormJourneyAuthorInterface;
use OCP\AppFramework\Http;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use OutOfBoundsException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Tests for {@see FormJourneyController}.
 *
 * @covers \OCA\Buildiq\Controller\FormJourneyController
 *
 * @spec openspec/changes/form-journey-for-a-bound-form/specs/journey-designer/spec.md#requirement-a-registration-form-can-be-authored-as-a-runnable-journey-req-bqfj-001
 */
final class FormJourneyControllerTest extends TestCase {

	/**
	 * The author double.
	 *
	 * @var FormJourneyAuthorInterface&MockObject
	 */
	private FormJourneyAuthorInterface&MockObject $author;

	/**
	 * An administrator gets the reference; the destination travels to the author.
	 *
	 * @return void
	 */
	public function testAnAdministratorGetsTheJourneyRef(): void {
		$destination = ['register' => 'dossiq', 'schema' => 'request'];
		$controller  = $this->controller(uid: 'admin', admin: true, destination: $destination);
		$this->author->expects($this->once())->method('author')
			->with('f-1', $destination)
			->willReturn(['journeyRef' => 'j-1', 'journey' => ['id' => 'j-1'], 'findings' => []]);

		$response = $controller->author(id: 'f-1');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['journeyRef' => 'j-1', 'journey' => ['id' => 'j-1']], $response->getData());
	}//end testAnAdministratorGetsTheJourneyRef()

	/**
	 * No destination in the body is the form's own target.
	 *
	 * @return void
	 */
	public function testNoDestinationIsTheFormsOwnTarget(): void {
		$controller = $this->controller(uid: 'admin', admin: true, destination: null);
		$this->author->expects($this->once())->method('author')->with('f-1', [])
			->willReturn(['journeyRef' => 'j-1', 'journey' => [], 'findings' => []]);

		$this->assertSame(Http::STATUS_OK, $controller->author(id: 'f-1')->getStatus());
	}//end testNoDestinationIsTheFormsOwnTarget()

	/**
	 * A non-administrator is refused and nothing is authored; nobody signed in is 401.
	 *
	 * @return void
	 */
	public function testANonAdministratorIsRefused(): void {
		$controller = $this->controller(uid: 'editor', admin: false, destination: null);
		$this->author->expects($this->never())->method('author');
		$this->assertSame(Http::STATUS_FORBIDDEN, $controller->author(id: 'f-1')->getStatus());

		$controller = $this->controller(uid: null, admin: false, destination: null);
		$this->author->expects($this->never())->method('author');
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $controller->author(id: 'f-1')->getStatus());
	}//end testANonAdministratorIsRefused()

	/**
	 * A destination that is not an object is a bad request.
	 *
	 * @return void
	 */
	public function testADestinationThatIsNotAnObject(): void {
		$controller = $this->controller(uid: 'admin', admin: true, destination: 'dossiq');
		$this->author->expects($this->never())->method('author');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $controller->author(id: 'f-1')->getStatus());
	}//end testADestinationThatIsNotAnObject()

	/**
	 * An unknown form is 404; findings are 422; a failure is 500.
	 *
	 * @return void
	 */
	public function testRefusalsAndFailures(): void {
		$controller = $this->controller(uid: 'admin', admin: true, destination: null);
		$finding    = ['property' => 'locatie', 'code' => 'property-unknown', 'message' => 'No such property.'];
		$this->author->method('author')->willReturnOnConsecutiveCalls(
			$this->throwException(new OutOfBoundsException('none')),
			['journeyRef' => null, 'journey' => [], 'findings' => [$finding]],
			$this->throwException(new RuntimeException('database down'))
		);

		$this->assertSame(Http::STATUS_NOT_FOUND, $controller->author(id: 'nope')->getStatus());

		$refused = $controller->author(id: 'f-1');
		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $refused->getStatus());
		$this->assertSame([$finding], $refused->getData()['findings']);

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $controller->author(id: 'f-1')->getStatus());
	}//end testRefusalsAndFailures()

	/**
	 * The controller for this caller and body.
	 *
	 * @param string|null $uid         The caller, or null when nobody is signed in.
	 * @param bool        $admin       Whether the caller is an administrator.
	 * @param mixed       $destination The `destination` parameter.
	 *
	 * @return FormJourneyController The controller.
	 */
	private function controller(?string $uid, bool $admin, mixed $destination): FormJourneyController {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(static fn (string $key) => ($key === 'destination' ? $destination : null));

		$session = $this->createMock(IUserSession::class);
		$user    = null;
		if ($uid !== null) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
		}

		$session->method('getUser')->willReturn($user);

		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isAdmin')->willReturnCallback(static fn (string $id): bool => ($admin === true && $id === $uid));

		$this->author = $this->createMock(FormJourneyAuthorInterface::class);

		return new FormJourneyController(
			request: $request,
			author: $this->author,
			userSession: $session,
			groupManager: $groups,
			logger: $this->createMock(LoggerInterface::class),
		);
	}//end controller()
}//end class
