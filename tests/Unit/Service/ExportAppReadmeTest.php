<?php

/**
 * Unit tests for ExportAppReadme.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @SPDX-License-Identifier: EUPL-1.2
 * @SPDX-FileCopyrightText:  2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\AppContentBundleRun;
use OCA\Buildiq\Service\ExportAppReadme;
use PHPUnit\Framework\TestCase;

/**
 * The README says what the exported app is, what the archive holds and how to use it.
 */
final class ExportAppReadmeTest extends TestCase {
	private const SUMMARY = ['pages' => 3, 'menu' => 2, 'schemas' => 4, 'records' => 7];

	/**
	 * The title is the app's name, followed by its description and the exported version.
	 *
	 * @return void
	 */
	public function testIntroNamesTheAppItsDescriptionAndVersion(): void {
		$text = (new ExportAppReadme())->text(
			run: self::bundleRun(application: ['name' => 'Demo things', 'slug' => 'demo', 'description' => '  Tracks demo things.  '], semver: '1.2.0'),
			summary: self::SUMMARY
		);

		self::assertStringStartsWith("# Demo things\n\nTracks demo things.\n\nExported from Buildiq, version 1.2.0.\n", $text);
	}//end testIntroNamesTheAppItsDescriptionAndVersion()

	/**
	 * Without a name the slug is the title, and without a description that paragraph is left out.
	 *
	 * @return void
	 */
	public function testIntroFallsBackToTheSlugAndSkipsAnEmptyDescription(): void {
		$text = (new ExportAppReadme())->text(run: self::bundleRun(application: ['slug' => 'demo'], semver: '0.1.0'), summary: self::SUMMARY);

		self::assertStringStartsWith("# demo\n\nExported from Buildiq, version 0.1.0.\n", $text);
	}//end testIntroFallsBackToTheSlugAndSkipsAnEmptyDescription()

	/**
	 * An application with neither name nor slug is called a Buildiq app.
	 *
	 * @return void
	 */
	public function testIntroHasADefaultTitle(): void {
		$text = (new ExportAppReadme())->text(run: self::bundleRun(application: [], semver: '0.1.0'), summary: self::SUMMARY);

		self::assertStringStartsWith('# Buildiq app', $text);
	}//end testIntroHasADefaultTitle()

	/**
	 * The contents section counts the pages, menu items, schemas and records.
	 *
	 * @return void
	 */
	public function testContentsCountWhatWasWritten(): void {
		$text = (new ExportAppReadme())->text(run: self::bundleRun(application: ['name' => 'X'], semver: '1.0.0'), summary: self::SUMMARY);

		self::assertStringContainsString("- `manifest.json`: the app's 3 pages and 2 menu items.", $text);
		self::assertStringContainsString('- `schemas/`: 4 schemas, one file each.', $text);
		self::assertStringContainsString('- `data/`: 7 records, one JSON line per record.', $text);
		self::assertStringNotContainsString('No records.', $text);
	}//end testContentsCountWhatWasWritten()

	/**
	 * With no records the README says how to include them.
	 *
	 * @return void
	 */
	public function testNoRecordsSaysHowToIncludeThem(): void {
		$summary = ['pages' => 0, 'menu' => 0, 'schemas' => 1, 'records' => 0];
		$text = (new ExportAppReadme())->text(run: self::bundleRun(application: ['name' => 'X'], semver: '1.0.0'), summary: $summary);

		self::assertStringContainsString('- No records. Export again with seed data switched on to include them.', $text);
		self::assertStringNotContainsString('`data/`', $text);
	}//end testNoRecordsSaysHowToIncludeThem()

	/**
	 * The usage section names the import button and the occ command, and the text ends on a blank line.
	 *
	 * @return void
	 */
	public function testUsageNamesTheImportButtonAndCommand(): void {
		$text = (new ExportAppReadme())->text(run: self::bundleRun(application: ['name' => 'X'], semver: '1.0.0'), summary: self::SUMMARY);

		self::assertStringContainsString('## Use it', $text);
		self::assertStringContainsString('choose "Import app"', $text);
		self::assertStringContainsString('`occ buildiq:app:import <archive> --owner=<uid>`', $text);
		self::assertStringEndsWith("the records along.\n", $text);
	}//end testUsageNamesTheImportButtonAndCommand()

	/**
	 * A bundle run for an application at a version.
	 *
	 * @param array<string,mixed> $application The exported application.
	 * @param string              $semver      The exported version.
	 *
	 * @return AppContentBundleRun
	 */
	private static function bundleRun(array $application, string $semver): AppContentBundleRun {
		$run              = new AppContentBundleRun(rootDir: '/tmp/readme', appId: 'demo', semver: $semver);
		$run->application = $application;
		return $run;
	}//end bundleRun()
}//end class
