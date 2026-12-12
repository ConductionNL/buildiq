<?php

/**
 * Coverage test for BuildiqToolProvider's plan-service resolution.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Mcp
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Mcp;

use OCA\Buildiq\Mcp\BuildiqToolProvider;
use OCA\Buildiq\Service\AgentPlanService;
use OCA\Buildiq\Service\AgentPlanSteps;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCP\IGroupManager;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * A container entry that is not an AgentPlanService counts as no plan store.
 */
#[CoversClass(BuildiqToolProvider::class)]
#[UsesClass(AgentPlanSteps::class)]
final class BuildiqToolProviderPlanServiceCoverageTest extends TestCase {

	/**
	 * A foreign object under the plan-service id refuses the write as plan approval unavailable, writing nothing.
	 *
	 * @return void
	 */
	public function testAForeignPlanServiceEntryRefusesTheWrite(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->with(AgentPlanService::class)->willReturn(new \stdClass());
		$objects = $this->createMock(ObjectServiceInterface::class);
		$objects->expects(self::never())->method(self::anything());

		$provider = new BuildiqToolProvider(
			userSession: $this->createMock(IUserSession::class),
			groupManager: $this->createMock(IGroupManager::class),
			container: $container,
			logger: $this->createMock(LoggerInterface::class),
			objectService: $objects
		);

		$result = $provider->invokeTool('buildiq.createApp', ['slug' => 'my-app', 'name' => 'My app', 'planId' => 'p-1']);

		self::assertTrue($result['isError']);
		self::assertSame('plan_required', $result['error']);
		self::assertStringContainsString('plan approval is not available on this instance', $result['message']);
	}//end testAForeignPlanServiceEntryRefusesTheWrite()
}//end class
