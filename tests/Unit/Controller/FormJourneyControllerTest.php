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
 * @spec openspec/changes/archive/2026-11-29-form-journey-for-a-bound-form/specs/journey-designer/spec.md#requirement-a-registration-form-can-be-authored-as-a-runnable-journey-req-bqfj-001
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Controller;

use OCA\Buildiq\Controller\AdminAuthoringGuard;
use OCA\Buildiq\Controller\FormJourneyController;
use OCA\Buildiq\Kernel\Contracts\FormJourneyAuthorInterface;
use OCP\AppFramework\Http;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use OutOfBoundsException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Tests for {@see FormJourneyController}.
 *
 *
 * @spec openspec/changes/archive/2026-11-29-form-journey-for-a-bound-form/specs/journey-designer/spec.md#requirement-a-registration-form-can-be-authored-as-a-runnable-journey-req-bqfj-001
 */
#[CoversClass(\OCA\Buildiq\Controller\FormJourneyController::class)]
#[UsesClass(\OCA\Buildiq\Controller\AdminAuthoringGuard::class)]
#[UsesClass(\OCA\Buildiq\Controller\UnexpectedFailureAnswer::class)]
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

		$this->assertSame(expected: Http::STATUS_OK, actual: $response->getStatus());
		$this->assertSame(expected: ['journeyRef' => 'j-1', 'journey' => ['id' => 'j-1']], actual: $response->getData());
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

		$this->assertSame(expected: Http::STATUS_OK, actual: $controller->author(id: 'f-1')->getStatus());
	}//end testNoDestinationIsTheFormsOwnTarget()

	/**
	 * A non-administrator is refused and nothing is authored; nobody signed in is 401.
	 *
	 * @return void
	 */
	public function testANonAdministratorIsRefused(): void {
		$controller = $this->controller(uid: 'editor', admin: false, destination: null);
		$this->author->expects($this->never())->method('author');
		$this->assertSame(expected: Http::STATUS_FORBIDDEN, actual: $controller->author(id: 'f-1')->getStatus());

		$controller = $this->controller(uid: null, admin: false, destination: null);
		$this->author->expects($this->never())->method('author');
		$this->assertSame(expected: Http::STATUS_UNAUTHORIZED, actual: $controller->author(id: 'f-1')->getStatus());
	}//end testANonAdministratorIsRefused()

	/**
	 * A destination that is not an object is a bad request.
	 *
	 * @return void
	 */
	public function testADestinationThatIsNotAnObject(): void {
		$controller = $this->controller(uid: 'admin', admin: true, destination: 'dossiq');
		$this->author->expects($this->never())->method('author');

		$this->assertSame(expected: Http::STATUS_BAD_REQUEST, actual: $controller->author(id: 'f-1')->getStatus());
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
			$this->throwException(exception: new OutOfBoundsException('none')),
			['journeyRef' => null, 'journey' => [], 'findings' => [$finding]],
			$this->throwException(exception: new RuntimeException('database down'))
		);

		$this->assertSame(expected: Http::STATUS_NOT_FOUND, actual: $controller->author(id: 'nope')->getStatus());

		$refused = $controller->author(id: 'f-1');
		$this->assertSame(expected: Http::STATUS_UNPROCESSABLE_ENTITY, actual: $refused->getStatus());
		$this->assertSame(expected: [$finding], actual: $refused->getData()['findings']);

		$this->assertSame(expected: Http::STATUS_INTERNAL_SERVER_ERROR, actual: $controller->author(id: 'f-1')->getStatus());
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
		$request = $this->createMock(originalClassName: IRequest::class);
		$request->method('getParam')->willReturnCallback(static fn (string $key): mixed => self::paramOf(key: $key, destination: $destination));

		$session = $this->createMock(originalClassName: IUserSession::class);
		$user    = null;
		if ($uid !== null) {
			$user = $this->createMock(originalClassName: IUser::class);
			$user->method('getUID')->willReturn($uid);
		}

		$session->method('getUser')->willReturn($user);

		$groups = $this->createMock(originalClassName: IGroupManager::class);
		$groups->method('isAdmin')->willReturnCallback(static fn (string $id): bool => ($admin === true && $id === $uid));

		$this->author = $this->createMock(originalClassName: FormJourneyAuthorInterface::class);

		return new FormJourneyController(
			request: $request,
			author: $this->author,
			guard: new AdminAuthoringGuard(userSession: $session, groupManager: $groups),
			logger: $this->createMock(originalClassName: LoggerInterface::class),
		);
	}//end controller()

	/**
	 * The request parameter for a key: the destination, else nothing.
	 *
	 * @param string $key         The parameter name.
	 * @param mixed  $destination The `destination` parameter.
	 *
	 * @return mixed The value.
	 */
	private static function paramOf(string $key, mixed $destination): mixed {
		if ($key === 'destination') {
			return $destination;
		}

		return null;
	}//end paramOf()
}//end class
