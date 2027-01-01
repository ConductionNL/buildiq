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

use OCA\Buildiq\AppInfo\CoreRegistration;
use OCA\Buildiq\Capabilities;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;

/**
 * CoreRegistration registers each part of the core surface where register() expects it.
 */
#[CoversClass(CoreRegistration::class)]
#[UsesClass(\OCA\Buildiq\Service\AppNavigationBinding::class)]
#[UsesClass(\OCA\Buildiq\Controller\ControllerRegistrar::class)]
#[UsesClass(\OCA\Buildiq\Integration\IntegrationRegistrar::class)]
#[UsesClass(\OCA\Buildiq\Mcp\McpRegistrar::class)]
#[UsesClass(\OCA\Buildiq\Middleware\MiddlewareRegistrar::class)]
#[UsesClass(\OCA\Buildiq\Repair\RepairRegistrar::class)]
#[UsesClass(\OCA\Buildiq\Service\ContractBindings::class)]
#[UsesClass(\OCA\Buildiq\Service\DashboardServiceBindings::class)]
#[UsesClass(\OCA\Buildiq\Service\ServiceRegistrar::class)]
#[UsesClass(\OCA\Buildiq\Settings\SettingsRegistrar::class)]
class CoreRegistrationTest extends RegistrationRecorder {
	public function testCapabilityRegistersOnlyTheCapability(): void {
		(new CoreRegistration())->capability(context: $this->context());

		self::assertSame(expected: [[Capabilities::class]], actual: $this->argsOf(method: 'registerCapability'));
		self::assertCount(expectedCount: 1, haystack: $this->calls);
	}//end testCapabilityRegistersOnlyTheCapability()

	public function testBeforeAppHostRegistersTheMiddlewareFirst(): void {
		(new CoreRegistration())->beforeAppHost(context: $this->context());

		self::assertSame(expected: 'registerMiddleware', actual: $this->calls[0]['method']);
		self::assertSame(expected: [], actual: $this->argsOf(method: 'registerCapability'));
	}//end testBeforeAppHostRegistersTheMiddlewareFirst()

	public function testAfterAppHostRegistersServicesAndTheAdminSettings(): void {
		(new CoreRegistration())->afterAppHost(context: $this->context());

		self::assertNotSame(expected: [], actual: $this->argsOf(method: 'registerService'));
		self::assertSame(expected: [], actual: $this->argsOf(method: 'registerMiddleware'));
		self::assertSame(expected: [], actual: $this->argsOf(method: 'registerCapability'));
	}//end testAfterAppHostRegistersServicesAndTheAdminSettings()

	public function testToolsRegistersSomethingButNoCapability(): void {
		(new CoreRegistration())->tools(context: $this->context());

		self::assertNotSame(expected: [], actual: $this->calls);
		self::assertSame(expected: [], actual: $this->argsOf(method: 'registerCapability'));
	}//end testToolsRegistersSomethingButNoCapability()
}//end class
