<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\PermissionResolver;
use OCP\IGroupManager;
use OCP\IUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * PermissionResolver::matchesCaller with malformed role buckets and principals.
 */
#[CoversClass(PermissionResolver::class)]
final class PermissionResolverMalformedCoverageTest extends TestCase {

	/**
	 * A non-list bucket and non-string or empty principals are ignored; a valid
	 * principal in another bucket still matches.
	 *
	 * @return void
	 */
	public function testMalformedBucketsAndPrincipalsAreIgnored(): void {
		$resolver = new PermissionResolver($this->createMock(IGroupManager::class), $this->createMock(LoggerInterface::class));
		$caller = $this->createMock(IUser::class);
		$caller->method('getUID')->willReturn('alice');

		$permissions = [
			'owners' => 'alice',
			'editors' => [42, '', null, ['alice'], 'group:staff'],
		];

		self::assertFalse($resolver->matchesCaller($permissions, $caller, ['other'], false, ['owners', 'editors']));
		self::assertTrue($resolver->matchesCaller($permissions, $caller, ['staff'], false, ['owners', 'editors']));
		self::assertFalse($resolver->matchesCaller(['owners' => 'alice'], $caller, ['alice'], false, ['owners']));
	}
}
