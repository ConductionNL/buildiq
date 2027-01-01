<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Tests what of an app manifest the caller may see.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\ManifestCallerAccess;
use OCA\Buildiq\Service\ManifestEntryFilter;
use OCA\Buildiq\Service\ManifestWidgetRoleFilter;
use OCA\Buildiq\Service\PermissionResolver;
use OCP\IUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * An anonymous caller manages nothing and gets no permission set; an admin gets none either.
 */
#[CoversClass(ManifestCallerAccess::class)]
#[UsesClass(ManifestEntryFilter::class)]
class ManifestCallerAccessTest extends TestCase {
	/**
	 * Access over the given permission resolver.
	 *
	 * @param PermissionResolver $resolver The resolver.
	 *
	 * @return ManifestCallerAccess
	 */
	private function access(PermissionResolver $resolver): ManifestCallerAccess {
		return new ManifestCallerAccess(permissionResolver: $resolver, widgetRoleFilter: $this->createStub(type: ManifestWidgetRoleFilter::class));
	}//end access()

	/**
	 * Without a caller nobody manages the app and the permission set is empty, without asking the resolver.
	 *
	 * @return void
	 */
	public function testAnAnonymousCallerGetsNothing(): void {
		$resolver = $this->createMock(type: PermissionResolver::class);
		$resolver->expects($this->never())->method('isAdmin');
		$access = $this->access(resolver: $resolver);

		$this->assertFalse(condition: $access->isCallerAuthorised(application: ['owner' => 'alice'], caller: null));
		$this->assertSame(expected: [], actual: $access->resolveCallerPermissionsForDisplay(application: ['owner' => 'alice'], caller: null));
	}//end testAnAnonymousCallerGetsNothing()

	/**
	 * An admin sees the whole app, so no permission set is sent for display.
	 *
	 * @return void
	 */
	public function testAnAdminGetsNoPermissionSet(): void {
		$resolver = $this->createStub(type: PermissionResolver::class);
		$resolver->method('isAdmin')->willReturn(true);

		$this->assertSame(
			expected: [],
			actual: $this->access(resolver: $resolver)->resolveCallerPermissionsForDisplay(application: [], caller: $this->createStub(type: IUser::class))
		);
	}//end testAnAdminGetsNoPermissionSet()
}//end class
