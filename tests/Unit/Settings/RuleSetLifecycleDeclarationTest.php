<?php

/**
 * Unit tests for the RuleSet lifecycle declared in the business-rules register fragment.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Settings
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-001-ruleset-schema-declaration-with-lifecycle
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Settings;

use PHPUnit\Framework\TestCase;

/**
 * The lifecycle is declared on the schema, so OpenRegister's engine enforces it.
 */
final class RuleSetLifecycleDeclarationTest extends TestCase {

	/**
	 * The RuleSet schema of the fragment.
	 *
	 * @return array<string,mixed>
	 */
	private static function ruleSet(): array {
		$raw = (string)file_get_contents(__DIR__ . '/../../../lib/Settings/register.d/10-business-rules.json');
		return json_decode($raw, true, flags: JSON_THROW_ON_ERROR)['components']['schemas']['RuleSet'];
	}//end ruleSet()

	/**
	 * The transitions that start in a state, as target lists keyed by transition name.
	 *
	 * @param string $state The state the transitions start from.
	 *
	 * @return array<string,string> Target state by transition name.
	 */
	private static function leaving(string $state): array {
		$out = [];
		foreach (self::ruleSet()['x-openregister-lifecycle']['transitions'] as $name => $transition) {
			if (in_array($state, $transition['from'], true) === true) {
				$out[$name] = $transition['to'];
			}
		}

		return $out;
	}//end leaving()

	/**
	 * A live rule set can only be retired: no transition leads it back to draft.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#scenario-disallowed-lifecycle-transition-rejected
	 */
	public function testAnActiveRuleSetCannotReturnToDraft(): void {
		$this->assertSame(['archive' => 'archived'], self::leaving('active'));
		$this->assertSame([], self::leaving('archived'));

		foreach (self::ruleSet()['x-openregister-lifecycle']['transitions'] as $transition) {
			if ($transition['to'] === 'draft') {
				$this->assertSame(['test'], $transition['from'], 'only a test rule set may reopen to draft');
			}
		}
	}//end testAnActiveRuleSetCannotReturnToDraft()

	/**
	 * A draft rule set moves to test, and a new one starts as a draft.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#scenario-test-state-transition-allowed
	 */
	public function testADraftRuleSetMayMoveToTest(): void {
		$lifecycle = self::ruleSet()['x-openregister-lifecycle'];

		$this->assertSame(['submit' => 'test'], self::leaving('draft'));
		$this->assertSame('status', $lifecycle['field']);
		$this->assertSame('draft', $lifecycle['initial']);
		$this->assertSame('draft', self::ruleSet()['properties']['status']['default']);
		$this->assertSame(['draft', 'test', 'active', 'archived'], self::ruleSet()['properties']['status']['enum']);
	}//end testADraftRuleSetMayMoveToTest()

}//end class
