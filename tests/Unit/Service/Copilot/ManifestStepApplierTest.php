<?php

/**
 * Buildiq ManifestStepApplierTest
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service\Copilot
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://buildiq.app
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\Copilot;

// phpcs:disable CustomSniffs.Functions.NamedParameters.RequireNamedParameters -- PHPUnit positional assertions.

use OCA\Buildiq\Exception\CopilotException;
use OCA\Buildiq\Service\Copilot\ManifestStepApplier;
use PHPUnit\Framework\TestCase;

/**
 * Pins how a planned step changes the predicted manifest and when the caps refuse it.
 */
final class ManifestStepApplierTest extends TestCase {

	/**
	 * A step for a tool that does not edit the manifest leaves the manifest as it was.
	 *
	 * @return void
	 */
	public function testAToolThatDoesNotEditTheManifestLeavesItAlone(): void {
		$manifest = ['pages' => [['id' => 'home']]];

		$result = (new ManifestStepApplier())->apply(step: ['tool' => 'buildiq.createApp', 'arguments' => []], manifest: $manifest);

		self::assertSame($manifest, $result);
	}//end testAToolThatDoesNotEditTheManifestLeavesItAlone()

	/**
	 * Too many menu items in the predicted manifest is refused as an invalid plan.
	 *
	 * @return void
	 */
	public function testTooManyMenuItemsAreRefusedAsAnInvalidPlan(): void {
		$manifest = ['menu' => array_fill(0, 31, ['id' => 'm'])];

		try {
			(new ManifestStepApplier())->assertWithinCaps(manifest: $manifest, pageId: '');
			self::fail('The cap was not enforced.');
		} catch (CopilotException $e) {
			self::assertSame('Manifest exceeds maximum of 30 menu items.', $e->getMessage());
			self::assertSame(422, $e->getHttpStatus());
		}
	}//end testTooManyMenuItemsAreRefusedAsAnInvalidPlan()

	/**
	 * A manifest within the caps passes without an exception.
	 *
	 * @return void
	 */
	public function testAManifestWithinTheCapsPasses(): void {
		(new ManifestStepApplier())->assertWithinCaps(manifest: ['menu' => [['id' => 'm']]], pageId: '');

		$this->addToAssertionCount(1);
	}//end testAManifestWithinTheCapsPasses()
}//end class
