<?php

/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Tests
 * @package  OCA\Buildiq\Tests\Unit\AppInfo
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

namespace OCA\Buildiq\Tests\Unit\AppInfo;

use OCA\Buildiq\AppInfo\AppHostPlumbing;
use OCA\OpenRegister\AppHost\Bootstrap;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;

/**
 * AppHostPlumbing adopts the AppHost with deep links off and wires buildiq's own deep-link listener.
 */
#[CoversClass(AppHostPlumbing::class)]
#[UsesClass(\OCA\Buildiq\AppInfo\OpenRegisterAutoloader::class)]
#[UsesClass(\OCA\Buildiq\Listener\ViewListenerRegistrar::class)]
class AppHostPlumbingTest extends RegistrationRecorder {
	public function testOptionsKeepDeepLinksOffAndObservabilityOn(): void {
		self::assertFalse(AppHostPlumbing::OPTIONS['deepLinks']);
		self::assertTrue(AppHostPlumbing::OPTIONS['observability']);
		self::assertSame(expected: 'OCA\\Buildiq', actual: AppHostPlumbing::OPTIONS['namespace']);
	}//end testOptionsKeepDeepLinksOffAndObservabilityOn()

	public function testRegisterWiresOneDeepLinkListenerWhenTheAppHostIsLoadable(): void {
		(new AppHostPlumbing())->register(context: $this->context());

		$deepLinks = array_filter(
			$this->argsOf(method: 'registerEventListener'),
			static fn (array $args): bool => $args[0] === 'OCA\\OpenRegister\\Event\\DeepLinkRegistrationEvent'
		);
		$expected = class_exists(Bootstrap::class) === true ? ['OCA\\Buildiq\\Listener\\BuiltAppDeepLinkListener'] : [];
		self::assertSame(expected: $expected, actual: array_values(array_column($deepLinks, 1)));
	}//end testRegisterWiresOneDeepLinkListenerWhenTheAppHostIsLoadable()
}//end class
