<?php

/**
 * Unit tests for AutomationAccessGuard.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service\Automation
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\Automation;

use OCA\Buildiq\Kernel\Contracts\AutomationWriteServiceInterface;
use OCA\Buildiq\Service\Automation\AutomationAccess;
use OCA\Buildiq\Service\Automation\AutomationAccessGuard;
use OCA\Buildiq\Service\CallerContext;
use OCA\Buildiq\Service\PermissionResolver;
use OCA\Buildiq\Support\ErrorEnvelope;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The guard answers 401, 404, 403 and 500 before the action runs, and runs it only for a permitted caller.
 */
#[CoversClass(AutomationAccessGuard::class)]
#[UsesClass(AutomationAccess::class)]
#[UsesClass(ErrorEnvelope::class)]
#[UsesClass(\OCA\Buildiq\Service\AgentPlanStore::class)]
#[UsesClass(\OCA\Buildiq\Service\CallerContext::class)]
final class AutomationAccessGuardTest extends TestCase {

	/**
	 * Build a guard for a caller.
	 *
	 * @param IUser|null                      $user   The signed-in user.
	 * @param AutomationWriteServiceInterface $writes The write service.
	 * @param bool                            $allow  Whether the permission matcher says yes.
	 *
	 * @return AutomationAccessGuard
	 */
	private function guard(?IUser $user, AutomationWriteServiceInterface $writes, bool $allow = true): AutomationAccessGuard {
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$resolver = $this->createMock(PermissionResolver::class);
		$resolver->method('resolveUserGroups')->willReturn([]);
		$resolver->method('matchesCaller')->willReturn($allow);

		return new AutomationAccessGuard(
			caller: new CallerContext(userSession: $session, groupManager: $this->createMock(IGroupManager::class), permissionResolver: $resolver),
			writeService: $writes,
			logger: $this->createMock(LoggerInterface::class)
		);
	}//end guard()

	/**
	 * A user object with a uid.
	 *
	 * @return IUser
	 */
	private function user(): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('ann');

		return $user;
	}//end user()

	/**
	 * Nobody signed in is a 401 and the action never runs.
	 *
	 * @return void
	 */
	public function testNobodySignedInIsUnauthorised(): void {
		$guard = $this->guard(user: null, writes: $this->createMock(AutomationWriteServiceInterface::class));

		$response = $guard->guarded(access: new AutomationAccess(uuid: 'u', roles: ['owners'], productionRoles: null), action: static fn (array $a) => self::fail('ran'));

		self::assertSame(401, $response->getStatus());
		self::assertFalse($guard->isSignedIn());
		self::assertSame('', $guard->actorId());
	}//end testNobodySignedInIsUnauthorised()

	/**
	 * An unknown automation and an unknown application are each a 404.
	 *
	 * @return void
	 */
	public function testMissingAutomationOrApplicationIsNotFound(): void {
		$writes = $this->createMock(AutomationWriteServiceInterface::class);
		$writes->method('loadAutomation')->willReturnOnConsecutiveCalls(null, ['applicationSlug' => 'app']);
		$writes->method('loadApplication')->willReturn(null);
		$guard = $this->guard(user: $this->user(), writes: $writes);

		$first  = $guard->guarded(access: new AutomationAccess(uuid: 'u', roles: [], productionRoles: null), action: static fn (array $a) => self::fail('ran'));
		$second = $guard->guarded(access: new AutomationAccess(uuid: 'u', roles: [], productionRoles: null), action: static fn (array $a) => self::fail('ran'));

		self::assertSame('Automation u not found', $first->getData()['detail']);
		self::assertSame('Application app not found', $second->getData()['detail']);
		self::assertSame(404, $second->getStatus());
	}//end testMissingAutomationOrApplicationIsNotFound()

	/**
	 * A caller without the role gets a 403 and the action never runs.
	 *
	 * @return void
	 */
	public function testCallerWithoutTheRoleIsForbidden(): void {
		$writes = $this->createMock(AutomationWriteServiceInterface::class);
		$writes->method('loadAutomation')->willReturn(['applicationSlug' => 'app']);
		$writes->method('loadApplication')->willReturn(['permissions' => []]);
		$guard = $this->guard(user: $this->user(), writes: $writes, allow: false);

		$response = $guard->guarded(access: new AutomationAccess(uuid: 'u', roles: ['owners'], productionRoles: null), action: static fn (array $a) => self::fail('ran'));

		self::assertSame(403, $response->getStatus());
	}//end testCallerWithoutTheRoleIsForbidden()

	/**
	 * A permitted caller runs the action with the automation, and a thrown error is a 500.
	 *
	 * @return void
	 */
	public function testPermittedCallerRunsTheActionAndAFailureIsA500(): void {
		$writes = $this->createMock(AutomationWriteServiceInterface::class);
		$writes->method('loadAutomation')->willReturn(['applicationSlug' => 'app', 'versionUuid' => 'v1']);
		$writes->method('loadApplication')->willReturn(['permissions' => [], 'productionVersion' => ['id' => 'v1']]);
		$guard = $this->guard(user: $this->user(), writes: $writes);

		$ok  = $guard->guarded(access: new AutomationAccess(uuid: 'u', roles: ['editors'], productionRoles: ['owners']), action: static fn (array $a) => new \OCP\AppFramework\Http\JSONResponse(['slug' => $a['applicationSlug']]));
		$bad = $guard->guarded(access: new AutomationAccess(uuid: 'u', roles: ['editors'], productionRoles: null), action: static fn (array $a) => throw new RuntimeException('boom'));

		self::assertSame(['slug' => 'app'], $ok->getData());
		self::assertSame(500, $bad->getStatus());
		self::assertSame('ann', $guard->actorId());
	}//end testPermittedCallerRunsTheActionAndAFailureIsA500()


	/**
	 * guardedFor() guards the automation with that uuid as guarded() does: it loads that
	 * automation and runs the action with it, and refuses nobody signed in.
	 *
	 * @return void
	 */
	public function testGuardedForGuardsTheAutomationWithThatUuid(): void {
		$writes = $this->createMock(AutomationWriteServiceInterface::class);
		$writes->expects(self::once())->method('loadAutomation')->with('auto-1')->willReturn(['applicationSlug' => 'app', 'versionUuid' => 'v1']);
		$writes->method('loadApplication')->willReturn(['permissions' => [], 'productionVersion' => ['id' => 'v1']]);
		$guard = $this->guard(user: $this->user(), writes: $writes);

		$ok = $guard->guardedFor(access: ['uuid' => 'auto-1', 'roles' => ['editors'], 'productionRoles' => ['owners']], action: static fn (array $a) => new \OCP\AppFramework\Http\JSONResponse(['slug' => $a['applicationSlug']]));
		self::assertSame(['slug' => 'app'], $ok->getData());

		$anonymous = $this->guard(user: null, writes: $this->createMock(AutomationWriteServiceInterface::class));
		self::assertSame(401, $anonymous->guardedFor(access: ['uuid' => 'auto-1', 'roles' => ['owners'], 'productionRoles' => null], action: static fn (array $a) => self::fail('ran'))->getStatus());
	}//end testGuardedForGuardsTheAutomationWithThatUuid()
}//end class
