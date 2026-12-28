<?php

/**
 * Edit-guard branches of FormDestinationController.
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
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Controller;

use OCA\Buildiq\Controller\FormDestinationController;
use OCA\Buildiq\Service\CallerContext;
use OCA\Buildiq\Service\LiveVersionWriteGuard;
use OCA\Buildiq\Service\ManifestFormDestinations;
use OCA\Buildiq\Service\ManifestResolverService;
use OCA\Buildiq\Service\PermissionResolver;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Covers the anonymous caller, the missing slug, the unknown app and a malformed permissions block.
 */
#[CoversClass(FormDestinationController::class)]
#[UsesClass(CallerContext::class)]
#[UsesClass(LiveVersionWriteGuard::class)]
final class FormDestinationControllerGapsTest extends TestCase {

	/**
	 * The application lookup.
	 *
	 * @var ManifestResolverService&MockObject
	 */
	private ManifestResolverService&MockObject $applications;

	/**
	 * The permission resolver.
	 *
	 * @var PermissionResolver&MockObject
	 */
	private PermissionResolver&MockObject $permissions;

	/**
	 * The destination check.
	 *
	 * @var ManifestFormDestinations&MockObject
	 */
	private ManifestFormDestinations&MockObject $destinations;

	/**
	 * Fresh collaborators per test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->applications = $this->createMock(originalClassName: ManifestResolverService::class);
		$this->permissions  = $this->createMock(originalClassName: PermissionResolver::class);
		$this->destinations = $this->createMock(originalClassName: ManifestFormDestinations::class);
	}//end setUp()

	/**
	 * Nobody signed in is refused without looking the app up.
	 *
	 * @return void
	 */
	public function testAnAnonymousCallerIsRefused(): void {
		$this->applications->expects($this->never())->method('findApplication');
		$this->destinations->expects($this->never())->method('findings');

		self::assertSame(expected: 403, actual: $this->controller(appSlug: 'demo', signedIn: false)->check()->getStatus());
	}//end testAnAnonymousCallerIsRefused()

	/**
	 * A blank app slug is refused without looking the app up.
	 *
	 * @return void
	 */
	public function testABlankAppSlugIsRefused(): void {
		$this->applications->expects($this->never())->method('findApplication');

		self::assertSame(expected: 403, actual: $this->controller(appSlug: '   ', signedIn: true)->check()->getStatus());
	}//end testABlankAppSlugIsRefused()

	/**
	 * An app that does not exist yet may be checked by an admin only.
	 *
	 * @param bool $isAdmin Whether the caller is an admin.
	 * @param int  $status  The expected status.
	 *
	 * @return void
	 */
	#[DataProvider('adminCases')]
	public function testAnUnknownAppIsCheckableByAnAdminOnly(bool $isAdmin, int $status): void {
		$this->applications->method('findApplication')->with('draft')->willReturn(null);
		$this->permissions->expects($this->once())->method('isAdmin')->willReturn($isAdmin);
		$this->permissions->expects($this->never())->method('matchesCaller');
		$this->destinations->method('findings')->willReturn([]);

		self::assertSame(expected: $status, actual: $this->controller(appSlug: 'draft', signedIn: true)->check()->getStatus());
	}//end testAnUnknownAppIsCheckableByAnAdminOnly()

	/**
	 * Admin and non-admin cases.
	 *
	 * @return array<string, array{0: bool, 1: int}>
	 */
	public static function adminCases(): array {
		return [
			'admin'     => [true, 200],
			'non-admin' => [false, 403],
		];
	}//end adminCases()

	/**
	 * A permissions block that is not a list is matched as an empty one.
	 *
	 * @return void
	 */
	public function testAMalformedPermissionsBlockIsMatchedAsEmpty(): void {
		$this->applications->method('findApplication')->willReturn(['slug' => 'demo', 'permissions' => 'owners']);
		$this->permissions->method('resolveUserGroups')->willReturn(['staff']);
		$this->permissions->expects($this->once())->method('matchesCaller')
			->with([], $this->isInstanceOf(className: IUser::class), ['staff'], true, ['owners', 'editors'])
			->willReturn(false);

		self::assertSame(expected: 403, actual: $this->controller(appSlug: 'demo', signedIn: true)->check()->getStatus());
	}//end testAMalformedPermissionsBlockIsMatchedAsEmpty()

	/**
	 * A well-formed permissions block is matched as the app declares it.
	 *
	 * @return void
	 */
	public function testAPermissionsListIsMatchedAsDeclared(): void {
		$declared = [['principal' => 'group:staff', 'role' => 'editors']];
		$this->applications->method('findApplication')->willReturn(['slug' => 'demo', 'permissions' => $declared]);
		$this->permissions->method('resolveUserGroups')->willReturn(['staff']);
		$this->permissions->expects($this->once())->method('matchesCaller')
			->with($declared, $this->isInstanceOf(className: IUser::class), ['staff'], true, ['owners', 'editors'])
			->willReturn(false);

		self::assertSame(expected: 403, actual: $this->controller(appSlug: 'demo', signedIn: true)->check()->getStatus());
	}//end testAPermissionsListIsMatchedAsDeclared()

	/**
	 * The controller over a request for this app slug.
	 *
	 * @param string $appSlug  The posted app slug.
	 * @param bool   $signedIn Whether a user is signed in.
	 *
	 * @return FormDestinationController
	 */
	private function controller(string $appSlug, bool $signedIn): FormDestinationController {
		$request = $this->createMock(originalClassName: IRequest::class);
		$request->method('getParam')->willReturnCallback(
			static fn (string $key, mixed $default = null): mixed => match ($key) {
				'manifest' => ['pages' => []],
				'appSlug' => $appSlug,
				default => $default,
			}
		);

		$user = null;
		if ($signedIn === true) {
			$user = $this->createMock(originalClassName: IUser::class);
			$user->method('getUID')->willReturn('alice');
		}

		$session = $this->createMock(originalClassName: IUserSession::class);
		$session->method('getUser')->willReturn($user);

		return new FormDestinationController(
			appName: 'buildiq',
			request: $request,
			destinations: $this->destinations,
			applications: $this->applications,
			caller: new CallerContext(
				userSession: $session,
				groupManager: $this->createMock(originalClassName: IGroupManager::class),
				permissionResolver: $this->permissions
			),
			logger: $this->createMock(originalClassName: LoggerInterface::class),
		);
	}//end controller()
}//end class
