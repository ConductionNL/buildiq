<?php

/**
 * PageLayoutFrozenBase coverage test.
 *
 * The frozen base of an override is built from whole layouts for everyone
 * only: the layout its baseRef names leads, then the schema-wide layout, then
 * the one for its type value, each at most once.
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

use OCA\Buildiq\Service\PageLayoutFrozenBase;
use OCA\Buildiq\Service\PageLayoutLayerStack;
use OCP\IGroupManager;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * Covers PageLayoutFrozenBase::layersFor().
 */
#[CoversClass(PageLayoutFrozenBase::class)]
#[UsesClass(PageLayoutLayerStack::class)]
final class PageLayoutFrozenBaseCoverageTest extends TestCase {

	private const SCHEMA_WIDE = ['id' => 'l-wide', 'typeProperty' => '', 'typeValue' => ''];

	private const TYPED = ['id' => 'l-typed', 'typeProperty' => 'kind', 'typeValue' => 'permit'];

	private const OTHER_TYPE = ['id' => 'l-other', 'typeProperty' => 'kind', 'typeValue' => 'subsidy'];

	private const PATCH = ['id' => 'l-patch', 'typeProperty' => 'kind', 'typeValue' => 'permit', 'layoutDelta' => ['x' => 1]];

	private const GROUP_ONLY = ['id' => 'l-group', 'typeProperty' => '', 'typeValue' => '', 'audience' => ['kind' => 'group', 'ref' => 'admin']];

	/**
	 * The service over a real layer stack.
	 *
	 * @return PageLayoutFrozenBase
	 */
	private function frozenBase(): PageLayoutFrozenBase {
		return new PageLayoutFrozenBase(
			layers: new PageLayoutLayerStack(
				userSession: $this->createMock(IUserSession::class),
				groupManager: $this->createMock(IGroupManager::class)
			)
		);
	}//end frozenBase()

	/**
	 * The named base leads, then schema-wide, then the typed layout; patches and group layouts never count.
	 *
	 * @return void
	 */
	public function testTheNamedBaseLeadsThenSchemaWideThenTyped(): void {
		$layers = $this->frozenBase()->layersFor(
			published: [self::GROUP_ONLY, self::PATCH, self::OTHER_TYPE, self::TYPED, self::SCHEMA_WIDE],
			override: ['baseRef' => 'l-other', 'typeProperty' => 'kind', 'typeValue' => 'permit']
		);

		$this->assertSame(['l-other', 'l-wide', 'l-typed'], array_column($layers, 'id'));
	}//end testTheNamedBaseLeadsThenSchemaWideThenTyped()

	/**
	 * A layer named as base and matching the type is listed once.
	 *
	 * @return void
	 */
	public function testANamedBaseThatIsAlsoTheTypedLayoutIsListedOnce(): void {
		$layers = $this->frozenBase()->layersFor(
			published: [self::TYPED, self::SCHEMA_WIDE],
			override: ['baseRef' => 'l-typed', 'typeProperty' => 'kind', 'typeValue' => 'permit']
		);

		$this->assertSame(['l-typed', 'l-wide'], array_column($layers, 'id'));
	}//end testANamedBaseThatIsAlsoTheTypedLayoutIsListedOnce()

	/**
	 * A baseRef naming no whole layout for everyone adds nothing; a patch cannot be named.
	 *
	 * @return void
	 */
	public function testABaseRefNamingAPatchOrNothingIsIgnored(): void {
		$frozen = $this->frozenBase();

		$this->assertSame(
			['l-wide'],
			array_column($frozen->layersFor(published: [self::PATCH, self::SCHEMA_WIDE], override: ['baseRef' => 'l-patch']), 'id')
		);
		$this->assertSame(
			['l-wide'],
			array_column($frozen->layersFor(published: [self::SCHEMA_WIDE], override: ['baseRef' => 'missing']), 'id')
		);
	}//end testABaseRefNamingAPatchOrNothingIsIgnored()

	/**
	 * Without a full type scope no typed layout is chosen, and no matching type means none.
	 *
	 * @return void
	 */
	public function testATypedLayoutNeedsBothTypePropertyAndValue(): void {
		$frozen = $this->frozenBase();

		$this->assertSame([], $frozen->layersFor(published: [self::TYPED], override: ['typeProperty' => 'kind']));
		$this->assertSame([], $frozen->layersFor(published: [self::TYPED], override: ['typeProperty' => 'kind', 'typeValue' => 'other']));
		$this->assertSame(['l-typed'], array_column($frozen->layersFor(published: [self::OTHER_TYPE, self::TYPED], override: ['typeProperty' => 'kind', 'typeValue' => 'permit']), 'id'));
	}//end testATypedLayoutNeedsBothTypePropertyAndValue()
}//end class
