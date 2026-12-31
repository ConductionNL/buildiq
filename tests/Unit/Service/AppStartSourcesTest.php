<?php

/**
 * AppStartSources unit test.
 *
 * The app-start sources hand out the manifest builder they were given, or a
 * fresh one when none was given.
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

use OCA\Buildiq\Service\AppStartSources;
use OCA\Buildiq\Service\DatabaseManifestBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AppStartSources::class)]
#[UsesClass(DatabaseManifestBuilder::class)]
final class AppStartSourcesTest extends TestCase {

	/**
	 * A given manifest builder is the one handed out.
	 *
	 * @return void
	 */
	public function testManifestsReturnsTheGivenBuilder(): void {
		$builder = new DatabaseManifestBuilder();

		$this->assertSame($builder, (new AppStartSources(databaseManifests: $builder))->manifests());
	}//end testManifestsReturnsTheGivenBuilder()

	/**
	 * Without one, a fresh builder is made, and the other sources stay absent.
	 *
	 * @return void
	 */
	public function testManifestsFallsBackToAFreshBuilder(): void {
		$sources = new AppStartSources();

		$this->assertInstanceOf(DatabaseManifestBuilder::class, $sources->manifests());
		$this->assertNull($sources->databaseManifests);
		$this->assertNull($sources->databases);
		$this->assertNull($sources->spreadsheets);
	}//end testManifestsFallsBackToAFreshBuilder()
}//end class
