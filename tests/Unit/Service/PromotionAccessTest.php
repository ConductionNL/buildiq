<?php

/**
 * Tests for PromotionAccess: the role checks and the owner rule of a version promotion.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;


use OCA\Buildiq\Exception\InsufficientPermissionException;
use OCA\Buildiq\Kernel\Contracts\PermissionResolverInterface;
use OCA\Buildiq\Service\PromotionAccess;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCP\IUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * Pins who may promote, when a release needs an owner, and that a missing app or version reads as null.
 */
#[CoversClass(\OCA\Buildiq\Service\PromotionAccess::class)]
#[UsesClass(\OCA\Buildiq\Service\ProductionVersion::class)]
#[UsesClass(\OCA\Buildiq\Exception\VersionPromotionException::class)]
#[UsesClass(\OCA\Buildiq\Exception\InsufficientPermissionException::class)]
class PromotionAccessTest extends TestCase {

	private ObjectServiceInterface&MockObject $objectService;

	private PermissionResolverInterface&MockObject $resolver;

	private PromotionAccess $access;

	/**
	 * Build the access over mocked collaborators.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->objectService = $this->createMock(ObjectServiceInterface::class);
		$this->resolver = $this->createMock(PermissionResolverInterface::class);
		$this->access = new PromotionAccess(logger: new NullLogger(), objectService: $this->objectService, permissionResolver: $this->resolver);
	}//end setUp()

	/**
	 * Only a non-owner promoting onto production needs an owner.
	 *
	 * @return void
	 */
	public function testReleaseNeedsAnOwnerOnlyOntoProduction(): void {
		$application = ['productionVersion' => 'v-prod'];

		$this->assertTrue($this->access->releaseNeedsOwner(pair: ['application' => $application, 'source' => ['promotesTo' => 'v-prod']], byOwner: false));
		$this->assertFalse($this->access->releaseNeedsOwner(pair: ['application' => $application, 'source' => ['promotesTo' => 'v-prod']], byOwner: true));
		$this->assertFalse($this->access->releaseNeedsOwner(pair: ['application' => $application, 'source' => ['promotesTo' => 'v-other']], byOwner: false));
	}//end testReleaseNeedsAnOwnerOnlyOntoProduction()

	/**
	 * An app without a permissions block lets nobody promote and has no owner.
	 *
	 * @return void
	 */
	public function testAppWithoutPermissionsAllowsNobody(): void {
		$user = $this->createMock(IUser::class);

		$this->assertFalse($this->access->isOwner(application: ['permissions' => 'none'], user: $user));
		$this->expectException(InsufficientPermissionException::class);
		$this->access->assertEditorOrOwner(application: ['permissions' => 'none'], user: $user);
	}//end testAppWithoutPermissionsAllowsNobody()

	/**
	 * A caller the resolver does not match is refused with the app named.
	 *
	 * @return void
	 */
	public function testNonMatchingCallerIsRefused(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('bob');
		$this->resolver->method('resolveUserGroups')->willReturn([]);
		$this->resolver->method('matchesCaller')->willReturn(false);

		$this->expectException(InsufficientPermissionException::class);
		$this->expectExceptionMessage('bob');
		$this->access->assertEditorOrOwner(application: ['slug' => 'demo', 'permissions' => []], user: $user);
	}//end testNonMatchingCallerIsRefused()

	/**
	 * A caller the resolver matches passes the check.
	 *
	 * @return void
	 */
	public function testMatchingCallerPasses(): void {
		$user = $this->createMock(IUser::class);
		$this->resolver->method('resolveUserGroups')->willReturn([]);
		$this->resolver->method('matchesCaller')->willReturn(true);

		$this->access->assertEditorOrOwner(application: ['permissions' => []], user: $user);
		$this->assertTrue($this->access->isOwner(application: ['permissions' => []], user: $user));
	}//end testMatchingCallerPasses()

	/**
	 * An app or version the object service cannot find reads as null instead of failing.
	 *
	 * @return void
	 */
	public function testMissingRecordsReadAsNull(): void {
		$this->objectService->method('find')->willThrowException(new RuntimeException('not found'));

		$this->assertNull($this->access->loadApplication(uuid: 'a'));
		$this->assertNull($this->access->loadVersion(uuid: 'v'));
	}//end testMissingRecordsReadAsNull()
}//end class
