<?php

/**
 * Unit tests for AdminAuthoringGuard: only a signed-in administrator reaches an authoring controller.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Controller;

// phpcs:disable CustomSniffs.Functions.NamedParameters.RequireNamedParameters -- PHPUnit positional assertions.

use OCA\Buildiq\Controller\AdminAuthoringGuard;
use OCA\Buildiq\Controller\AuthoringScope;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests for AdminAuthoringGuard.
 *
 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-004, REQ-OBRF-005)
 */
#[CoversClass(\OCA\Buildiq\Controller\AdminAuthoringGuard::class)]
#[UsesClass(\OCA\Buildiq\Controller\AuthoringScope::class)]
final class AdminAuthoringGuardTest extends TestCase {

	/**
	 * A guard whose session holds the given user, admin or not.
	 *
	 * @param string|null $uid     The signed-in user, null for nobody.
	 * @param bool        $isAdmin Whether that user is an administrator.
	 *
	 * @return AdminAuthoringGuard
	 */
	private function guard(?string $uid, bool $isAdmin=false): AdminAuthoringGuard {
		$session = $this->createMock(IUserSession::class);
		$user    = null;
		if ($uid !== null) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
		}

		$session->method('getUser')->willReturn($user);

		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isAdmin')->willReturnCallback(static fn (string $id): bool => ($id === $uid && $isAdmin));

		return new AdminAuthoringGuard(userSession: $session, groupManager: $groups);

	}//end guard()

	/**
	 * A request carrying the given register and schema parameters.
	 *
	 * @param array<string,string> $params The request parameters.
	 *
	 * @return IRequest
	 */
	private function request(array $params): IRequest {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(
			static fn (string $name, $default=null) => ($params[$name] ?? $default)
		);

		return $request;

	}//end request()

	/**
	 * Nobody signed in is refused with 401 before any admin check.
	 *
	 * @return void
	 */
	public function testNobodySignedInIsUnauthorised(): void {
		$refusal = $this->guard(uid: null)->refuseNonAdmin(forbiddenDetail: 'Admins only.');

		$this->assertInstanceOf(JSONResponse::class, $refusal);
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $refusal->getStatus());
		$this->assertSame('unauthenticated', $refusal->getData()['error']);

	}//end testNobodySignedInIsUnauthorised()

	/**
	 * A signed-in non-admin is refused with 403 and the caller's own sentence.
	 *
	 * @return void
	 */
	public function testASignedInNonAdminIsForbiddenWithTheGivenSentence(): void {
		$refusal = $this->guard(uid: 'alice')->refuseNonAdmin(forbiddenDetail: 'Only an administrator edits screens.');

		$this->assertInstanceOf(JSONResponse::class, $refusal);
		$this->assertSame(Http::STATUS_FORBIDDEN, $refusal->getStatus());
		$this->assertSame(
			['error' => 'forbidden', 'message' => 'Only an administrator edits screens.'],
			$refusal->getData()
		);

	}//end testASignedInNonAdminIsForbiddenWithTheGivenSentence()

	/**
	 * An administrator passes.
	 *
	 * @return void
	 */
	public function testAnAdministratorPasses(): void {
		$this->assertNull($this->guard(uid: 'root', isAdmin: true)->refuseNonAdmin(forbiddenDetail: 'Admins only.'));

	}//end testAnAdministratorPasses()

	/**
	 * An administrator naming a register and a schema gets that scope.
	 *
	 * @return void
	 */
	public function testAnAdministratorGetsTheScopeTheRequestNames(): void {
		$scope = $this->guard(uid: 'root', isAdmin: true)->adminScope(
			request: $this->request(params: ['register' => 'crm', 'schema' => 'contact']),
			forbiddenDetail: 'Admins only.'
		);

		$this->assertInstanceOf(AuthoringScope::class, $scope);
		$this->assertSame('crm', $scope->register);
		$this->assertSame('contact', $scope->schema);

	}//end testAnAdministratorGetsTheScopeTheRequestNames()

	/**
	 * A request without both register and schema is refused with 400.
	 *
	 * @return void
	 */
	public function testAScopeWithoutRegisterOrSchemaIsABadRequest(): void {
		$guard = $this->guard(uid: 'root', isAdmin: true);

		foreach ([['register' => 'crm'], ['schema' => 'contact'], ['register' => '', 'schema' => 'contact']] as $params) {
			$refusal = $guard->adminScope(request: $this->request(params: $params), forbiddenDetail: 'Admins only.');

			$this->assertInstanceOf(JSONResponse::class, $refusal);
			$this->assertSame(Http::STATUS_BAD_REQUEST, $refusal->getStatus());
			$this->assertSame('missing_scope', $refusal->getData()['error']);
		}

	}//end testAScopeWithoutRegisterOrSchemaIsABadRequest()

	/**
	 * A non-admin never gets a scope, even for a complete request.
	 *
	 * @return void
	 */
	public function testANonAdminGetsNoScope(): void {
		$refusal = $this->guard(uid: 'alice')->adminScope(
			request: $this->request(params: ['register' => 'crm', 'schema' => 'contact']),
			forbiddenDetail: 'Admins only.'
		);

		$this->assertInstanceOf(JSONResponse::class, $refusal);
		$this->assertSame(Http::STATUS_FORBIDDEN, $refusal->getStatus());

	}//end testANonAdminGetsNoScope()
}//end class
