<?php

/**
 * WidgetDescriptorCollectorTest
 *
 * @category  Test
 * @package   OCA\Buildiq\Tests\Unit\Service
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\AppVisibilityResolver;
use OCA\Buildiq\Service\WidgetDescriptorCollector;
use OCA\Buildiq\Tests\Unit\Dashboard\WidgetDescriptorTest;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for {@see WidgetDescriptorCollector}. The placement shapes are covered through DashboardWidgetRegistrarTest.
 */
class WidgetDescriptorCollectorTest extends TestCase {
	/**
	 * The collector under test.
	 *
	 * @return WidgetDescriptorCollector
	 */
	private function collector(): WidgetDescriptorCollector {
		return new WidgetDescriptorCollector(
			visibility: new AppVisibilityResolver(),
			logger: $this->createMock(LoggerInterface::class)
		);
	}//end collector()

	/**
	 * One descriptor per promoted placement of an Application.
	 *
	 * @return void
	 */
	public function testOneDescriptorPerPromotedPlacement(): void {
		$descriptors = $this->collector()->collect(
			applications: [WidgetDescriptorTest::fixtureApplication(slug: 'pet-store', name: 'Pet Store')]
		);

		$this->assertSame(['open-cases', 'recent-cases'], array_map(static fn ($descriptor): string => $descriptor->entryId, $descriptors));
	}//end testOneDescriptorPerPromotedPlacement()

	/**
	 * An Application without a slug or a uuid contributes nothing.
	 *
	 * @return void
	 */
	public function testAnApplicationWithoutSlugOrUuidContributesNothing(): void {
		$application = WidgetDescriptorTest::fixtureApplication(slug: 'pet-store', name: 'Pet Store');

		$this->assertSame([], $this->collector()->collect(applications: [array_merge($application, ['slug' => ''])]));
		unset($application['uuid']);
		$this->assertSame([], $this->collector()->collect(applications: [$application]));
	}//end testAnApplicationWithoutSlugOrUuidContributesNothing()
}//end class
