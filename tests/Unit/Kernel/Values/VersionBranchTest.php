<?php

/**
 * Unit tests for VersionBranch.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Kernel\Values
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Kernel\Values;

use OCA\Buildiq\Kernel\Values\VersionBranch;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A branch needs two named, different versions.
 */
#[CoversClass(VersionBranch::class)]
final class VersionBranchTest extends TestCase {
	/**
	 * Two named, different versions are a branch.
	 *
	 * @return void
	 */
	public function testDifferentNamedVersionsAreABranch(): void {
		self::assertTrue((new VersionBranch(sourceVersionUuid: 'old', newVersionUuid: 'new'))->isBranch());
	}//end testDifferentNamedVersionsAreABranch()

	/**
	 * A missing or repeated version is not.
	 *
	 * @return void
	 */
	public function testMissingOrRepeatedVersionIsNotABranch(): void {
		self::assertFalse((new VersionBranch(sourceVersionUuid: '', newVersionUuid: 'new'))->isBranch());
		self::assertFalse((new VersionBranch(sourceVersionUuid: 'old', newVersionUuid: ''))->isBranch());
		self::assertFalse((new VersionBranch(sourceVersionUuid: 'same', newVersionUuid: 'same'))->isBranch());
	}//end testMissingOrRepeatedVersionIsNotABranch()
}//end class
