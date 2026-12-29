<?php

/**
 * AdminAuthoringGuard unit test.
 *
 * The admin authoring guard answers 401 without a session and 403 for a
 * non-admin, and gives an admin the register and schema they named, or a 400
 * when either is missing.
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
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Controller;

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

#[CoversClass(AdminAuthoringGuard::class)]
#[UsesClass(AuthoringScope::class)]
final class AdminAuthoringGuardTest extends TestCase {

	/**
	 * A guard whose caller is signed in as $uid (null: nobody), an admin or not.
	 *
	 * @param string|null $uid     The caller's uid, or null for no session.
	 * @param bool        $isAdmin Whether the caller is an admin.
	 *
	 * @return AdminAuthoringGuard
	 */
	private function guard(?string $uid, bool $isAdmin = false): AdminAuthoringGuard {
		$session = $this->createMock(IUserSession::class);
		$user = null;
		if ($uid !== null) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
		}

		$session->method('getUser')->willReturn($user);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isAdmin')->willReturnCallback(static fn (string $asked): bool => $asked === $uid && $isAdmin);

		return new AdminAuthoringGuard(userSession: $session, groupManager: $groups);
	}//end guard()

	/**
	 * A request carrying these register and schema parameters.
	 *
	 * @param array<string,string> $params The parameters.
	 *
	 * @return IRequest
	 */
	private function request(array $params): IRequest {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(static fn (string $key, mixed $default = null): mixed => ($params[$key] ?? $default));

		return $request;
	}//end request()

	/**
	 * Nobody signed in gets a 401 asking to sign in.
	 *
	 * @return void
	 */
	public function testNoSessionIsUnauthenticated(): void {
		$refusal = $this->guard(uid: null)->refuseNonAdmin(forbiddenDetail: 'Admins only.');

		$this->assertInstanceOf(JSONResponse::class, $refusal);
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $refusal->getStatus());
		$this->assertSame(['error' => 'unauthenticated', 'message' => 'Sign in first.'], $refusal->getData());
	}//end testNoSessionIsUnauthenticated()

	/**
	 * A signed-in non-admin gets a 403 carrying the caller's detail.
	 *
	 * @return void
	 */
	public function testANonAdminIsForbiddenWithTheDetail(): void {
		$refusal = $this->guard(uid: 'sanne')->refuseNonAdmin(forbiddenDetail: 'Only admins edit rules.');

		$this->assertSame(Http::STATUS_FORBIDDEN, $refusal->getStatus());
		$this->assertSame(['error' => 'forbidden', 'message' => 'Only admins edit rules.'], $refusal->getData());
	}//end testANonAdminIsForbiddenWithTheDetail()

	/**
	 * An admin is not refused.
	 *
	 * @return void
	 */
	public function testAnAdminIsNotRefused(): void {
		$this->assertNull($this->guard(uid: 'admin', isAdmin: true)->refuseNonAdmin(forbiddenDetail: 'x'));
	}//end testAnAdminIsNotRefused()

	/**
	 * A non-admin is refused before the scope is read.
	 *
	 * @return void
	 */
	public function testAdminScopeRefusesANonAdminFirst(): void {
		$answer = $this->guard(uid: 'sanne')->adminScope(
			request: $this->request(params: ['register' => 'crm', 'schema' => 'lead']),
			forbiddenDetail: 'No.'
		);

		$this->assertInstanceOf(JSONResponse::class, $answer);
		$this->assertSame(Http::STATUS_FORBIDDEN, $answer->getStatus());
	}//end testAdminScopeRefusesANonAdminFirst()

	/**
	 * An admin naming register and schema gets that scope.
	 *
	 * @return void
	 */
	public function testAdminScopeGivesTheNamedScope(): void {
		$scope = $this->guard(uid: 'admin', isAdmin: true)->adminScope(
			request: $this->request(params: ['register' => 'crm', 'schema' => 'lead']),
			forbiddenDetail: 'No.'
		);

		$this->assertInstanceOf(AuthoringScope::class, $scope);
		$this->assertSame('crm', $scope->register);
		$this->assertSame('lead', $scope->schema);
	}//end testAdminScopeGivesTheNamedScope()

	/**
	 * An admin leaving out the register or the schema gets a 400 asking for both.
	 *
	 * @return void
	 */
	public function testAdminScopeWithoutRegisterOrSchemaIsABadRequest(): void {
		$guard = $this->guard(uid: 'admin', isAdmin: true);

		foreach ([['register' => 'crm'], ['schema' => 'lead'], ['register' => '', 'schema' => 'lead']] as $params) {
			$answer = $guard->adminScope(request: $this->request(params: $params), forbiddenDetail: 'No.');

			$this->assertInstanceOf(JSONResponse::class, $answer);
			$this->assertSame(Http::STATUS_BAD_REQUEST, $answer->getStatus());
			$this->assertSame(['error' => 'missing_scope', 'message' => 'Name the register and the schema.'], $answer->getData());
		}
	}//end testAdminScopeWithoutRegisterOrSchemaIsABadRequest()
}//end class
