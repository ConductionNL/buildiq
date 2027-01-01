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

use OCA\Buildiq\AppInfo\ListenerRegistration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;

/**
 * ListenerRegistration registers the domain listeners and the owner guard separately.
 */
#[CoversClass(ListenerRegistration::class)]
#[UsesClass(\OCA\Buildiq\Lifecycle\LifecycleRegistrar::class)]
#[UsesClass(\OCA\Buildiq\Listener\ApprovalListenerRegistrar::class)]
#[UsesClass(\OCA\Buildiq\Listener\DocumentListenerRegistrar::class)]
#[UsesClass(\OCA\Buildiq\Listener\ObjectGuardListenerRegistrar::class)]
#[UsesClass(\OCA\Buildiq\Listener\ViewListenerRegistrar::class)]
class ListenerRegistrationTest extends RegistrationRecorder {
	public function testListenersRegisterOnlyEventListeners(): void {
		(new ListenerRegistration())->listeners(context: $this->context());

		self::assertNotSame(expected: [], actual: $this->calls);
		self::assertSame(
			expected: ['registerEventListener'],
			actual: array_values(array_unique(array_column($this->calls, 'method')))
		);
	}//end testListenersRegisterOnlyEventListeners()

	public function testOwnerGuardRegistersNoEventListener(): void {
		(new ListenerRegistration())->ownerGuard(context: $this->context());

		self::assertNotSame(expected: [], actual: $this->calls);
		self::assertSame(expected: [], actual: $this->argsOf(method: 'registerEventListener'));
	}//end testOwnerGuardRegistersNoEventListener()
}//end class
