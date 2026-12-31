<?php

/**
 * PermissionResolver::matchesCaller admin bypass tests.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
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
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\PermissionResolver;
use OCP\IGroupManager;
use OCP\IUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The admin bypass of matchesCaller applies only when it is explicitly allowed.
 */
#[CoversClass(PermissionResolver::class)]
final class PermissionResolverAdminBypassTest extends TestCase {

	/**
	 * Whether an NC admin who is in no bucket matches, for each bypass setting.
	 *
	 * @param bool|null $allowAdminBypass The bypass setting.
	 * @param bool      $expected         Whether the admin matches.
	 *
	 *
	 * @return void
	 */
	#[DataProvider('bypassSettings')]
	public function testAnAdminMatchesOnlyWhenTheBypassIsExplicitlyAllowed(?bool $allowAdminBypass, bool $expected): void {
		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('isAdmin')->with('root')->willReturn(true);
		$resolver = new PermissionResolver(groupManager: $groupManager, logger: $this->createMock(LoggerInterface::class));
		$caller = $this->createMock(IUser::class);
		$caller->method('getUID')->willReturn('root');

		$matches = $resolver->matchesCaller(
			['owners' => ['user:alice']],
			$caller,
			[],
			$allowAdminBypass,
			['owners']
		);

		self::assertSame($expected, $matches);
	}//end testAnAdminMatchesOnlyWhenTheBypassIsExplicitlyAllowed()

	/**
	 * A non-admin never gets the bypass, even when it is allowed.
	 *
	 * @return void
	 */
	public function testANonAdminNeverGetsTheBypass(): void {
		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('isAdmin')->willReturn(false);
		$resolver = new PermissionResolver(groupManager: $groupManager, logger: $this->createMock(LoggerInterface::class));
		$caller = $this->createMock(IUser::class);
		$caller->method('getUID')->willReturn('bob');

		self::assertFalse($resolver->matchesCaller(['owners' => ['user:alice']], $caller, [], true, ['owners']));
	}//end testANonAdminNeverGetsTheBypass()

	/**
	 * The bypass settings and what they mean for an admin.
	 *
	 * @return array<string, array{0: bool|null, 1: bool}>
	 */
	public static function bypassSettings(): array {
		return [
			'explicitly allowed' => [true, true],
			'explicitly refused' => [false, false],
			'not stated' => [null, false],
		];
	}//end bypassSettings()
}//end class
