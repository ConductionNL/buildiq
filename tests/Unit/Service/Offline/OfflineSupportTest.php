<?php

/**
 * Unit tests for the offline support group.
 *
 * @category Tests
 * @package  OCA\Buildiq\Tests\Unit\Service\Offline
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\Offline;

use OCA\Buildiq\Kernel\Contracts\SettingsServiceInterface;
use OCA\Buildiq\Service\Icon\SvgRasteriser;
use OCA\Buildiq\Service\Offline\OfflineSupport;
use OCA\Buildiq\Service\Offline\OfflineWorkerScript;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The group keeps what it is given and builds the defaults when given nothing.
 */
#[CoversClass(OfflineSupport::class)]
#[UsesClass(SvgRasteriser::class)]
#[UsesClass(OfflineWorkerScript::class)]
class OfflineSupportTest extends TestCase {

	/**
	 * With no arguments the group holds a rasteriser and a worker script and no settings.
	 *
	 * @return void
	 */
	public function testTheDefaultsBuildTheCollaborators(): void {
		$support = new OfflineSupport();

		$this->assertInstanceOf(SvgRasteriser::class, $support->rasteriser);
		$this->assertInstanceOf(OfflineWorkerScript::class, $support->workerScript);
		$this->assertNull($support->settings);
	}//end testTheDefaultsBuildTheCollaborators()

	/**
	 * Given collaborators are kept as they are, not replaced.
	 *
	 * @return void
	 */
	public function testGivenCollaboratorsAreKept(): void {
		$rasteriser = new SvgRasteriser();
		$settings   = $this->createMock(SettingsServiceInterface::class);
		$worker     = new OfflineWorkerScript();

		$support = new OfflineSupport(rasteriser: $rasteriser, settings: $settings, workerScript: $worker);

		$this->assertSame($rasteriser, $support->rasteriser);
		$this->assertSame($settings, $support->settings);
		$this->assertSame($worker, $support->workerScript);
	}//end testGivenCollaboratorsAreKept()
}//end class
