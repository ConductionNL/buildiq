<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Tests the wizard's fixture reads.

 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\Creation;

use OCA\Buildiq\Exception\WizardCreationException;
use OCA\Buildiq\Service\Creation\WizardFixtures;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The default manifest is an object, the default schemas a list; a missing fixture is refused.
 */
#[CoversClass(WizardFixtures::class)]
#[UsesClass(WizardCreationException::class)]
class WizardFixturesTest extends TestCase {
	/**
	 * Both shipped fixtures decode to arrays of the right shape.
	 *
	 * @return void
	 */
	public function testTheShippedFixturesDecode(): void {
		$fixtures = new WizardFixtures();

		$manifest = $fixtures->load(fixture: ['name' => 'manifest', 'shape' => 'object']);
		$schemas = $fixtures->load(fixture: ['name' => 'schemas', 'shape' => 'array']);

		$this->assertArrayHasKey(key: 'pages', array: $manifest);
		$this->assertTrue(condition: array_is_list($schemas));
		$this->assertNotSame(expected: [], actual: $schemas);
	}//end testTheShippedFixturesDecode()

	/**
	 * A fixture that does not exist is refused at its load step, with nothing to roll back.
	 *
	 * @return void
	 */
	public function testAMissingFixtureIsRefused(): void {
		try {
			(new WizardFixtures())->load(fixture: ['name' => 'no-such-fixture', 'shape' => 'object']);
			$this->fail(message: 'A missing fixture must be refused.');
		} catch (WizardCreationException $e) {
			$this->assertSame(expected: 'load-default-no-such-fixture', actual: $e->getFailedAtStep());
			$this->assertSame(expected: 'none', actual: $e->getRollbackStatus());
		}
	}//end testAMissingFixtureIsRefused()
}//end class
