<?php

/**
 * Tests for UserDeltaRecord.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Support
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

namespace OCA\Buildiq\Tests\Unit\Support;

use OCA\Buildiq\Support\UserDeltaLayer;
use OCA\Buildiq\Support\UserDeltaRecord;
use PHPUnit\Framework\TestCase;

/**
 * @spec openspec/specs/layered-app-deltas/spec.md
 */
class UserDeltaRecordTest extends TestCase {

	/**
	 * A create payload is a draft user-scoped version owned by the caller.
	 *
	 * @return void
	 */
	public function testCreateBuildsDraftUserVersion(): void {
		$base = ['kind' => 'application-version', 'id' => 'admin'];
		$out = UserDeltaRecord::forCreate(
			layer: new UserDeltaLayer(appUuid: 'u1', uid: 'Al.ice', delta: ['a' => 1], baseRef: $base),
			versionRegister: 'reg-app'
		);

		self::assertSame(expected: 'user-al-ice', actual: $out['slug']);
		self::assertSame(expected: 'user', actual: $out['scope']);
		self::assertSame(expected: 'Al.ice', actual: $out['owner']);
		self::assertSame(expected: 'draft', actual: $out['status']);
		self::assertSame(expected: 'u1', actual: $out['application']);
		self::assertSame(expected: 'reg-app', actual: $out['register']);
		self::assertSame(expected: ['a' => 1], actual: $out['manifestDelta']);
		self::assertSame(expected: $base, actual: $out['baseRef']);
	}//end testCreateBuildsDraftUserVersion()

	/**
	 * An update keeps the stored fields, swaps the delta and drops @self.
	 *
	 * @return void
	 */
	public function testUpdateReplacesDeltaAndDropsSelf(): void {
		$out = UserDeltaRecord::forUpdate(
			existing: ['name' => 'x', 'manifest' => ['k' => 1], '@self' => ['id' => 'z'], 'owner' => 'bob'],
			layer: new UserDeltaLayer(appUuid: 'u1', uid: 'alice', delta: ['d' => 2], baseRef: ['id' => 'b'])
		);

		self::assertSame(expected: 'x', actual: $out['name']);
		self::assertSame(expected: ['d' => 2], actual: $out['manifestDelta']);
		self::assertSame(expected: 'alice', actual: $out['owner']);
		self::assertSame(expected: 'user', actual: $out['scope']);
		self::assertArrayNotHasKey(key: '@self', array: $out);
		self::assertEquals(expected: (object)['k' => 1], actual: $out['manifest']);
	}//end testUpdateReplacesDeltaAndDropsSelf()

	/**
	 * An empty-after-sanitising uid falls back to `me`.
	 *
	 * @return void
	 */
	public function testSlugFallsBackForSymbolOnlyUid(): void {
		self::assertSame(expected: 'user-me', actual: UserDeltaRecord::slugFor(uid: '@@@'));
	}//end testSlugFallsBackForSymbolOnlyUid()
}//end class
