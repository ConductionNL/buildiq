<?php

/**
 * Coverage tests for PageLayoutLayerStack's base-ref, organisation-failure and schema-wide branches.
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

use OCA\Buildiq\Service\FeelCellCondition;
use OCA\Buildiq\Service\PageLayoutLayerStack;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * Covers PageLayoutLayerStack edge branches and FeelCellCondition's boolean cells.
 */
#[CoversClass(PageLayoutLayerStack::class)]
#[CoversClass(FeelCellCondition::class)]
final class PageLayoutLayerStackEdgeCoverageTest extends TestCase {

	private function stack(?ContainerInterface $container = null): PageLayoutLayerStack {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('anne');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isInGroup')->willReturn(false);

		return new PageLayoutLayerStack($session, $groups, $container);
	}//end stack()

	public function testNarrowestOverridesBaseRefIsLaidFirstEvenWhenTheBaseIsNotForTheCaller(): void {
		$base     = ['id' => 'base-1', 'audience' => ['kind' => 'group', 'ref' => 'elsewhere']];
		$override = ['id' => 'mine', 'audience' => ['kind' => 'user', 'ref' => 'anne'], 'baseRef' => 'base-1'];

		$this->assertSame([$base, $override], $this->stack()->orderLayers([$base, $override], []));
	}//end testNarrowestOverridesBaseRefIsLaidFirstEvenWhenTheBaseIsNotForTheCaller()

	public function testABaseThatIsAlsoTheSchemaWideLayerIsLaidOnce(): void {
		$base     = ['id' => 'base-1'];
		$override = ['id' => 'mine', 'audience' => ['kind' => 'user', 'ref' => 'anne'], 'baseRef' => 'base-1'];

		$this->assertSame([$base, $override], $this->stack()->orderLayers([$base, $override], []));
	}//end testABaseThatIsAlsoTheSchemaWideLayerIsLaidOnce()

	public function testTheUserLayerIsTheNarrowestAndItsBaseOpensTheStack(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('anne');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isInGroup')->willReturn(true);
		$stack = new PageLayoutLayerStack($session, $groups, null);
		$base1 = ['id' => 'base-1'];
		$base2 = ['id' => 'base-2'];
		$mine  = ['id' => 'mine', 'audience' => ['kind' => 'user', 'ref' => 'anne'], 'baseRef' => 'base-1'];
		$staff = ['id' => 'staff', 'audience' => ['kind' => 'group', 'ref' => 'staff'], 'baseRef' => 'base-2'];

		// The user layer is the narrowest, so its base opens the stack.
		$this->assertSame([$base1, $staff, $mine], $stack->orderLayers([$base1, $base2, $staff, $mine], []));
	}//end testTheUserLayerIsTheNarrowestAndItsBaseOpensTheStack()

	public function testEveryoneAudienceAlwaysIncludesTheCaller(): void {
		$this->assertTrue($this->stack()->callerIsIn(['kind' => 'everyone']));
	}//end testEveryoneAudienceAlwaysIncludesTheCaller()

	public function testOrganisationLookupFailureMeansNotInTheOrganisation(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willThrowException(new RuntimeException('no mapper'));

		$this->assertFalse($this->stack($container)->callerIsIn(['kind' => 'organisation', 'ref' => 'org-1']));
	}//end testOrganisationLookupFailureMeansNotInTheOrganisation()

	public function testSchemaWideOfWithOnlyTypedOrDeltaLayersIsNull(): void {
		$this->assertNull(
			$this->stack()->schemaWideOf([
				['typeValue' => 'permit'],
				['typeValue' => '', 'layoutDelta' => ['add' => []]],
			])
		);
		$this->assertSame(['typeValue' => ''], $this->stack()->schemaWideOf([['typeValue' => 'x'], ['typeValue' => '']]));
	}//end testSchemaWideOfWithOnlyTypedOrDeltaLayersIsNull()

	public function testBooleanCellsAreReadAsTheirFeelLiterals(): void {
		$condition = new FeelCellCondition();
		$this->assertTrue($condition->isValid(raw: true));
		$this->assertTrue($condition->isValid(raw: false));

		$source = new \ReflectionMethod(FeelCellCondition::class, 'source');
		$this->assertSame('true', $source->invoke($condition, true));
		$this->assertSame('false', $source->invoke($condition, false));
	}//end testBooleanCellsAreReadAsTheirFeelLiterals()
}//end class
