<?php

/**
 * Buildiq ManifestEntryFilter unit tests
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
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\ManifestEntryFilter;
use PHPUnit\Framework\TestCase;

/**
 * Menu and page filtering by `permission`.
 *
 * @spec openspec/specs/openbuild-runtime/spec.md#requirement-menu-items-and-pages-must-be-filterable-by-permission
 */
class ManifestEntryFilterTest extends TestCase {
	/**
	 * An entry without a permission is visible, one with a permission needs any of them.
	 *
	 * @return void
	 */
	public function testMenuEntriesNeedAnyListedPermission(): void {
		$manifest = [
			'menu' => [
				['id' => 'open'],
				['id' => 'staff', 'permission' => 'group:staff'],
				['id' => 'either', 'permission' => ['group:a', 'group:staff']],
				['id' => 'other', 'permission' => 'group:other'],
				'not-an-entry',
			],
		];

		$out = (new ManifestEntryFilter())->filter(manifest: $manifest, callerPermissions: ['group:staff']);

		$this->assertSame(['open', 'staff', 'either'], array_column($out['menu'], 'id'));
	}//end testMenuEntriesNeedAnyListedPermission()

	/**
	 * Children are filtered one level down.
	 *
	 * @return void
	 */
	public function testMenuChildrenAreFiltered(): void {
		$manifest = ['menu' => [['id' => 'p', 'children' => [['id' => 'c1'], ['id' => 'c2', 'permission' => 'group:x']]]]];

		$out = (new ManifestEntryFilter())->filter(manifest: $manifest, callerPermissions: []);

		$this->assertSame(['c1'], array_column($out['menu'][0]['children'], 'id'));
	}//end testMenuChildrenAreFiltered()

	/**
	 * A scoped dashboard the caller holds becomes the home page; others keep their order.
	 *
	 * @return void
	 */
	public function testAGroupDashboardIsPromotedToTheLandingPage(): void {
		$manifest = ['pages' => [
			['id' => 'default', 'type' => 'dashboard'],
			['id' => 'list', 'type' => 'index'],
			['id' => 'mine', 'type' => 'dashboard', 'permission' => 'group:staff'],
			['id' => 'theirs', 'type' => 'dashboard', 'permission' => 'group:other'],
		]];

		$filter = new ManifestEntryFilter();
		$held   = $filter->filter(manifest: $manifest, callerPermissions: ['group:staff']);
		$none   = $filter->filter(manifest: $manifest, callerPermissions: []);

		$this->assertSame(['mine', 'default', 'list'], array_column($held['pages'], 'id'));
		$this->assertSame(['default', 'list'], array_column($none['pages'], 'id'));
	}//end testAGroupDashboardIsPromotedToTheLandingPage()

	/**
	 * A manifest without menu or pages comes back unchanged.
	 *
	 * @return void
	 */
	public function testAManifestWithoutMenuOrPagesIsUnchanged(): void {
		$this->assertSame(['version' => '1'], (new ManifestEntryFilter())->filter(manifest: ['version' => '1'], callerPermissions: []));
	}//end testAManifestWithoutMenuOrPagesIsUnchanged()
}//end class
