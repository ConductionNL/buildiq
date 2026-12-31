<?php

/**
 * Buildiq RuleBundlesTest
 *
 * Unit tests for RuleBundles: the active rule set of a slug, and the bundle of a
 * rule set resolved for another app.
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
 *
 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-007-per-tenant-isolation-and-multitenancy
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\RuleBundles;
use OCA\Buildiq\Service\RuleObjectReader;
use OCA\Buildiq\Service\RuleSetCacheManager;
use OCA\Buildiq\Service\StoredDecisionTables;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests RuleBundles.
 */
#[CoversClass(RuleBundles::class)]
class RuleBundlesTest extends TestCase {

	/**
	 * Reads rule-engine objects.
	 *
	 * @var RuleObjectReader&MockObject
	 */
	private RuleObjectReader&MockObject $reader;

	/**
	 * Reads a rule set's decision table.
	 *
	 * @var StoredDecisionTables&MockObject
	 */
	private StoredDecisionTables&MockObject $tables;

	/**
	 * The logger.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * The unit under test.
	 *
	 * @var RuleBundles
	 */
	private RuleBundles $bundles;

	/**
	 * Build the unit with mocked collaborators.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->reader = $this->createMock(RuleObjectReader::class);
		$this->tables = $this->createMock(StoredDecisionTables::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->bundles = new RuleBundles(
			reader: $this->reader,
			tables: $this->tables,
			cacheManager: $this->createMock(RuleSetCacheManager::class),
			logger: $this->logger,
		);

	}//end setUp()

	/**
	 * Exactly one active row with the slug is the active rule set.
	 *
	 * @return void
	 */
	public function testActiveRuleSetReturnsTheOnlyActiveRow(): void {
		$this->reader->method('findAsSystem')->willReturn(
			[
				['slug' => 'a', 'status' => 'draft'],
				['slug' => 'a', 'status' => 'active', 'version' => '2'],
				['slug' => 'b', 'status' => 'active'],
			]
		);
		$this->logger->expects($this->never())->method('warning');

		$this->assertSame(['slug' => 'a', 'status' => 'active', 'version' => '2'], $this->bundles->activeRuleSet(slug: 'a'));

	}//end testActiveRuleSetReturnsTheOnlyActiveRow()

	/**
	 * Two active rows with the slug give no rule set and a warning.
	 *
	 * @return void
	 */
	public function testActiveRuleSetIsNullAndWarnsWhenMoreThanOneIsActive(): void {
		$this->reader->method('findAsSystem')->willReturn(
			[
				['slug' => 'a', 'status' => 'active'],
				['slug' => 'a', 'status' => 'active'],
			]
		);
		$this->logger->expects($this->once())->method('warning');

		$this->assertNull($this->bundles->activeRuleSet(slug: 'a'));

	}//end testActiveRuleSetIsNullAndWarnsWhenMoreThanOneIsActive()

	/**
	 * No active row gives no rule set.
	 *
	 * @return void
	 */
	public function testActiveRuleSetIsNullWhenNoneIsActive(): void {
		$this->reader->method('findAsSystem')->willReturn([['slug' => 'a', 'status' => 'draft']]);

		$this->assertNull($this->bundles->activeRuleSet(slug: 'a'));

	}//end testActiveRuleSetIsNullWhenNoneIsActive()

	/**
	 * A resolved bundle keeps only the rules of the rule set's own organisation.
	 *
	 * @return void
	 */
	public function testResolvedBundleKeepsOnlyRulesOfTheSameOrganisation(): void {
		$ruleSet = ['slug' => 'a', '@self' => ['organisation' => 'org-1']];
		$own = ['id' => 'r1', '@self' => ['organisation' => 'org-1']];
		$other = ['id' => 'r2', '@self' => ['organisation' => 'org-2']];
		$this->reader->method('findAsSystem')->willReturn([$own, $other]);
		$this->tables->method('forRuleSet')->willReturn([['key' => 't']]);

		$bundle = $this->bundles->resolvedBundle(ruleSet: $ruleSet);

		$this->assertSame($ruleSet, $bundle['ruleSet']);
		$this->assertSame([$own], $bundle['conditionRules']);
		$this->assertSame([['key' => 't']], $bundle['decisionTables']);

	}//end testResolvedBundleKeepsOnlyRulesOfTheSameOrganisation()
}//end class
