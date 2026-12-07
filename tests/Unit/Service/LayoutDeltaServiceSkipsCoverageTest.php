<?php

/**
 * Buildiq LayoutDeltaService skip-branch coverage tests.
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

use OCA\Buildiq\Service\KeyedListMerger;
use OCA\Buildiq\Service\LayoutDeltaService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * Top-level order keys, top-level removals, and what orphan detection ignores.
 */
#[CoversClass(LayoutDeltaService::class)]
#[UsesClass(KeyedListMerger::class)]
final class LayoutDeltaServiceSkipsCoverageTest extends TestCase {

	/**
	 * A top-level `__order` is not written into the layout, and a top-level
	 * remove marker deletes the key.
	 *
	 * @return void
	 */
	public function testMergeIgnoresTopLevelOrderAndHonoursTopLevelRemove(): void {
		$merged = (new LayoutDeltaService())->merge(
			base: ['header' => ['title' => 'Permit'], 'taskList' => ['enabled' => true], 'footer' => 'x'],
			delta: [
				LayoutDeltaService::ORDER_KEY => ['header'],
				'taskList' => ['$op' => LayoutDeltaService::REMOVE_MARKER],
				'gone' => ['$op' => LayoutDeltaService::REMOVE_MARKER],
				'footer' => 'y',
			]
		);

		self::assertSame(['header' => ['title' => 'Permit'], 'footer' => 'y'], $merged);
	}//end testMergeIgnoresTopLevelOrderAndHonoursTopLevelRemove()

	/**
	 * Only keyed-list patches that are maps can orphan; order keys and integer
	 * ids inside a patch are not ids.
	 *
	 * @return void
	 */
	public function testOrphanedPathsSkipsWhatCannotOrphan(): void {
		$orphans = (new LayoutDeltaService())->orphanedPaths(
			base: ['tabs' => [['id' => 'details']], 'widgets' => [['id' => 'map']]],
			delta: [
				LayoutDeltaService::ORDER_KEY => ['tabs'],
				'header' => ['missing' => ['title' => 'x']],
				'widgets' => 'not-a-patch',
				'tabs' => [
					LayoutDeltaService::ORDER_KEY => ['details', 'ghost'],
					0 => ['title' => 'int key'],
					'details' => ['title' => 'Details'],
					'ghost' => ['title' => 'Ghost'],
				],
			]
		);

		self::assertSame(['tabs.ghost'], $orphans);
	}//end testOrphanedPathsSkipsWhatCannotOrphan()
}//end class
