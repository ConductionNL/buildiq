<?php

/**
 * Unit tests for PageLayoutLayerStack.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * Which published page layouts apply to one object and caller, and in which
 * order they are merged: the base, the schema-wide and typed layouts for
 * everyone, then the audience overrides from the widest to the narrowest and
 * the caller's own override last.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\PageLayoutLayerStack;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the order and reach of the layers one caller sees.
 */
class PageLayoutLayerStackTest extends TestCase {

	/**
	 * A stack for a caller; a null uid is a caller with no account.
	 *
	 * @param string|null        $uid    The caller's user id.
	 * @param array<int, string> $groups The groups the caller is in.
	 *
	 * @return PageLayoutLayerStack
	 */
	private function stackFor(?string $uid, array $groups = []): PageLayoutLayerStack {
		$session = $this->createMock(IUserSession::class);
		if ($uid !== null) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
			$session->method('getUser')->willReturn($user);
		}

		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('isInGroup')->willReturnCallback(
			static fn (string $who, string $group): bool => in_array($group, $groups, true)
		);

		return new PageLayoutLayerStack(userSession: $session, groupManager: $groupManager);
	}//end stackFor()

	/**
	 * The ids of the ordered layers.
	 *
	 * @param array<int, array<string, mixed>> $layers The layers.
	 *
	 * @return array<int, string>
	 */
	private static function ids(array $layers): array {
		return array_map(static fn (array $layer): string => (string)$layer['id'], $layers);
	}//end ids()

	/**
	 * A layout without an audience reaches everyone.
	 *
	 * @return void
	 */
	public function testALayoutWithoutAnAudienceIsForEveryone(): void {
		$stack = $this->stackFor(uid: 'alice');

		self::assertSame(['kind' => 'everyone', 'ref' => ''], $stack->audienceOf(layout: ['id' => 'a']));
		self::assertSame(['kind' => 'everyone', 'ref' => ''], $stack->audienceOf(layout: ['audience' => ['kind' => '']]));
		self::assertSame(['kind' => 'group', 'ref' => 'staff'], $stack->audienceOf(layout: ['audience' => ['kind' => 'group', 'ref' => 'staff']]));
	}//end testALayoutWithoutAnAudienceIsForEveryone()

	/**
	 * Schema-wide comes first, then the layout typed for this object, and a typed layout for another value is left out.
	 *
	 * @return void
	 */
	public function testSchemaWideThenTheTypedLayoutForThisObject(): void {
		$published = [
			['id' => 'typed-b', 'typeProperty' => 'kind', 'typeValue' => 'b'],
			['id' => 'typed-a', 'typeProperty' => 'kind', 'typeValue' => 'a'],
			['id' => 'wide'],
		];

		$layers = $this->stackFor(uid: 'alice')->orderLayers(published: $published, object: ['kind' => 'a']);

		self::assertSame(['wide', 'typed-a'], self::ids(layers: $layers));
	}//end testSchemaWideThenTheTypedLayoutForThisObject()

	/**
	 * Audience overrides run from the organisation to the group, and the caller's own override comes last.
	 *
	 * @return void
	 */
	public function testAudienceOverridesAreRankedAndTheUsersOwnComesLast(): void {
		$published = [
			['id' => 'wide'],
			['id' => 'mine', 'audience' => ['kind' => 'user', 'ref' => 'alice']],
			['id' => 'staff', 'audience' => ['kind' => 'group', 'ref' => 'staff']],
			['id' => 'portal', 'audience' => ['kind' => 'portal']],
			['id' => 'team', 'audience' => ['kind' => 'team', 'ref' => 't']],
		];

		$layers = $this->stackFor(uid: 'alice', groups: ['staff', 't'])->orderLayers(published: $published, object: []);

		self::assertSame(['wide', 'team', 'staff', 'portal', 'mine'], self::ids(layers: $layers));
	}//end testAudienceOverridesAreRankedAndTheUsersOwnComesLast()

	/**
	 * Overrides for a group the caller is not in, or for another user, do not apply.
	 *
	 * @return void
	 */
	public function testOverridesForOtherAudiencesAreLeftOut(): void {
		$published = [
			['id' => 'wide'],
			['id' => 'others', 'audience' => ['kind' => 'user', 'ref' => 'bob']],
			['id' => 'admins', 'audience' => ['kind' => 'group', 'ref' => 'admin']],
			['id' => 'no-ref', 'audience' => ['kind' => 'group', 'ref' => '']],
		];

		$layers = $this->stackFor(uid: 'alice', groups: ['staff'])->orderLayers(published: $published, object: []);

		self::assertSame(['wide'], self::ids(layers: $layers));
	}//end testOverridesForOtherAudiencesAreLeftOut()

	/**
	 * A caller with no account sees only the portal layer, never a group or user layer.
	 *
	 * @return void
	 */
	public function testACallerWithoutAnAccountSeesOnlyThePortalLayer(): void {
		$published = [
			['id' => 'wide'],
			['id' => 'portal', 'audience' => ['kind' => 'portal']],
			['id' => 'staff', 'audience' => ['kind' => 'group', 'ref' => 'staff']],
		];

		$layers = $this->stackFor(uid: null)->orderLayers(published: $published, object: []);

		self::assertSame(['wide', 'portal'], self::ids(layers: $layers));
	}//end testACallerWithoutAnAccountSeesOnlyThePortalLayer()

	/**
	 * The narrowest layer's base reference is put first, when it names a published layout, even one typed for another value.
	 *
	 * @return void
	 */
	public function testTheNarrowestLayersBaseComesFirst(): void {
		$published = [
			['id' => 'wide'],
			['id' => 'base', 'typeProperty' => 'kind', 'typeValue' => 'z'],
			['id' => 'mine', 'baseRef' => 'base', 'audience' => ['kind' => 'user', 'ref' => 'alice']],
			['id' => 'dangling', 'baseRef' => 'missing', 'audience' => ['kind' => 'user', 'ref' => 'bob']],
		];

		$layers = $this->stackFor(uid: 'alice')->orderLayers(published: $published, object: ['kind' => 'a']);

		self::assertSame(['base', 'wide', 'mine'], self::ids(layers: $layers));
	}//end testTheNarrowestLayersBaseComesFirst()

	/**
	 * An override typed for a value the object does not have is dropped.
	 *
	 * @return void
	 */
	public function testAnOverrideTypedForAnotherValueIsDropped(): void {
		$stack = $this->stackFor(uid: 'alice');
		$overrides = [['id' => 'untyped'], ['id' => 'a', 'typeProperty' => 'kind', 'typeValue' => 'a'], ['id' => 'b', 'typeProperty' => 'kind', 'typeValue' => 'b']];

		self::assertSame(['untyped', 'b'], self::ids(layers: $stack->keepThoseForThisObject(overrides: $overrides, object: ['kind' => 'b'])));
	}//end testAnOverrideTypedForAnotherValueIsDropped()

	/**
	 * The organisation audience needs a matching active organisation, which a stack without one never has.
	 *
	 * @return void
	 */
	public function testAnOrganisationAudienceNeedsAnActiveOrganisation(): void {
		self::assertFalse($this->stackFor(uid: 'alice')->callerIsIn(audience: ['kind' => 'organisation', 'ref' => 'org-1']));
		self::assertTrue($this->stackFor(uid: 'alice')->callerIsIn(audience: ['kind' => 'everyone']));
	}//end testAnOrganisationAudienceNeedsAnActiveOrganisation()

	/**
	 * A layer is described by its id, name, audience and type value, and only the patchable keys are kept.
	 *
	 * @return void
	 */
	public function testALayerIsDescribedAndOnlyItsPatchableKeysAreKept(): void {
		$stack = $this->stackFor(uid: 'alice');
		$layer = ['id' => 'x', 'name' => 'Case', 'typeValue' => 'a', 'header' => ['t'], 'secret' => 1, 'audience' => ['kind' => 'group', 'ref' => 'staff']];

		self::assertSame(
			['id' => 'x', 'name' => 'Case', 'audience' => ['kind' => 'group', 'ref' => 'staff'], 'typeValue' => 'a'],
			$stack->describeLayer(layer: $layer)
		);
		self::assertSame(['id' => 'x', 'name' => 'Case', 'typeValue' => 'a', 'header' => ['t']], $stack->patchableOf(layout: $layer));
	}//end testALayerIsDescribedAndOnlyItsPatchableKeysAreKept()

	/**
	 * The schema-wide layer is the first one with no type value and no delta.
	 *
	 * @return void
	 */
	public function testTheSchemaWideLayerHasNoTypeValueAndNoDelta(): void {
		$stack = $this->stackFor(uid: 'alice');

		self::assertSame(
			['id' => 'c'],
			$stack->schemaWideOf(layers: [['id' => 'a', 'typeValue' => 'x'], ['id' => 'b', 'layoutDelta' => []], ['id' => 'c']])
		);
		self::assertNull($stack->schemaWideOf(layers: [['id' => 'a', 'typeValue' => 'x']]));
	}//end testTheSchemaWideLayerHasNoTypeValueAndNoDelta()
}//end class
