<?php

/**
 * Unit tests for the values a new RuleSet gets from the business-rules register fragment.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Settings
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2027 Conduction B.V.
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2027 Conduction B.V.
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
 * A RuleSet posted without a status is created from the schema's declared defaults.
 */
final class RuleSetCreationDefaultsTest extends TestCase {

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
	 * The object OpenRegister builds from a body with only a slug, a name and a description.
	 *
	 * OpenRegister fills every property the body leaves out with its declared default.
	 *
	 * @param array<string,mixed> $body The posted body.
	 *
	 * @return array<string,mixed>
	 */
	private static function created(array $body): array {
		$object = $body;
		foreach (self::ruleSet()['properties'] as $name => $property) {
			if (array_key_exists($name, $object) === false) {
				$object[$name] = ($property['default'] ?? null);
			}
		}

		return $object;
	}//end created()

	/**
	 * A RuleSet posted without a status starts as a draft that was never activated.
	 *
	 * The scenario names the version `0.0.0`; the schema declares `1.0.0`, which is asserted here
	 * as declared (spec drift, recorded on the scenario).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#valid-ruleset-created-in-draft-state
	 */
	public function testARuleSetWithoutAStatusIsCreatedAsANeverActivatedDraft(): void {
		$schema = self::ruleSet();
		$object = self::created(['slug' => 'loan-eligibility', 'name' => 'loan-eligibility', 'description' => 'Who may borrow']);

		$this->assertSame(['slug', 'name'], $schema['required'], 'status is not required, so a body without it is valid');
		$this->assertSame('draft', $object['status']);
		$this->assertSame('draft', $schema['x-openregister-lifecycle']['initial']);
		$this->assertSame('status', $schema['x-openregister-lifecycle']['field']);
		$this->assertNull($object['activatedOn'], 'a new rule set has no activation time');
		$this->assertSame('1.0.0', $object['version']);
		$this->assertSame('loan-eligibility', $object['name']);
	}//end testARuleSetWithoutAStatusIsCreatedAsANeverActivatedDraft()
}//end class
