<?php

/**
 * Unit tests for the Application `flows` binding in the merged register.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Settings
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/app-composition-bindings/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Settings;

use OCA\Buildiq\Service\RegisterConfigLoader;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Validates application objects against the Application schema as OpenRegister imports it.
 */
#[CoversNothing]
class ApplicationFlowsBindingTest extends TestCase {

	/**
	 * The Application schema after the register.d overlays are merged.
	 *
	 * @return array<string, mixed>
	 */
	private static function application(): array {
		$dir = __DIR__ . '/../../../lib/Settings';
		$config = json_decode((string)file_get_contents($dir . '/openbuild_register.json'), true);
		$merge = new ReflectionMethod(RegisterConfigLoader::class, 'deepMergeConfig');
		$files = glob($dir . '/register.d/*.json');
		sort($files);
		foreach ($files as $file) {
			$config = $merge->invoke(null, $config, json_decode((string)file_get_contents($file), true));
		}

		return $config['components']['schemas']['Application'];

	}//end application()

	/**
	 * Whether an object validates against the Application schema.
	 *
	 * @param array<string, mixed> $object The application object.
	 *
	 * @return boolean
	 */
	private static function valid(array $object): bool {
		$schema = self::application();
		unset($schema['x-openregister-mcp'], $schema['x-openregister-validations']);

		return (new Validator())->validate(
			json_decode((string)json_encode($object)),
			json_decode((string)json_encode($schema))
		)->isValid();

	}//end valid()

	/**
	 * An application with a labelled flow binding validates, and the binding reads back unchanged.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-composition-bindings/spec.md#scenario-an-application-declares-the-flows-it-is-made-of
	 */
	public function testAnApplicationDeclaresItsFlows(): void {
		$flows = [['label' => 'Hydra sequencer', 'flow' => '00000000-0000-0000-0000-000000000000']];
		$object = ['slug' => 'hydra-console', 'name' => 'Hydra console', 'flows' => $flows];

		$this->assertTrue(self::valid($object));
		$this->assertSame($flows, json_decode((string)json_encode($object), true)['flows']);

	}//end testAnApplicationDeclaresItsFlows()

	/**
	 * An application stored before flows existed, with no `flows` property, still validates, and the
	 * schema neither requires `flows` nor supplies anything but an empty list as its default.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-composition-bindings/spec.md
	 */
	public function testAnApplicationWithoutFlowsStaysValidAndGetsNone(): void {
		$application = self::application();
		$object      = ['slug' => 'older-app', 'name' => 'Older app'];

		$this->assertTrue(self::valid($object));
		$this->assertNotContains('flows', $application['required'] ?? []);
		// The only default is the empty list: no binding is invented.
		$this->assertSame([], $application['properties']['flows']['default'] ?? []);
		$this->assertArrayNotHasKey('flows', $object);
	}//end testAnApplicationWithoutFlowsStaysValidAndGetsNone()

	/**
	 * A flow is bound by UUID: a numeric id and a value that is not UUID-shaped are refused.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-composition-bindings/spec.md#scenario-a-flow-is-addressed-by-uuid-so-it-can-travel
	 */
	public function testAFlowIsBoundByUuidOnly(): void {
		$app = static fn (mixed $flow): array => ['slug' => 'a-app', 'name' => 'A', 'flows' => [['flow' => $flow]]];

		$this->assertTrue(self::valid($app('6b14a1fd-0cab-40c0-a3e7-7fea3be29bdc')));
		$this->assertFalse(self::valid($app(42)), 'a numeric id resolves to another flow on another instance');
		$this->assertFalse(self::valid($app('42')));
		$this->assertFalse(self::valid($app('hydra-sequencer')));

	}//end testAFlowIsBoundByUuidOnly()

	/**
	 * Exactly one property binds flows, it names the Flow entity, and there is no agentFlows or agents property.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-composition-bindings/spec.md#scenario-the-schema-does-not-grow-a-second-flow-vocabulary
	 * @spec openspec/specs/app-composition-bindings/spec.md#scenario-an-agentic-flow-binds-through-the-same-property-as-any-other
	 * @spec openspec/specs/app-composition-bindings/spec.md#scenario-an-apps-agents-are-found-without-a-binding
	 */
	public function testOneFlowVocabularyAndNoAgentsProperty(): void {
		$properties = self::application()['properties'];
		$flowish = array_values(array_filter(array_keys($properties), static fn (string $name): bool => stripos($name, 'flow') !== false));

		$this->assertSame(['flows'], $flowish);
		$this->assertArrayNotHasKey('agents', $properties);
		$this->assertArrayNotHasKey('agentFlows', $properties);
		$this->assertStringContainsString('`Flow` ENTITY', $properties['flows']['items']['properties']['flow']['description']);
		$this->assertStringContainsString('hermiq.workload-step', $properties['flows']['items']['properties']['flow']['description']);

	}//end testOneFlowVocabularyAndNoAgentsProperty()

	/**
	 * A well-formed UUID that resolves to no flow does not make the application invalid: the schema checks shape, not existence.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-composition-bindings/spec.md#scenario-a-bound-flow-that-no-longer-exists-does-not-make-the-app-invalid
	 */
	public function testADanglingFlowUuidStillValidates(): void {
		$flow = self::application()['properties']['flows'];

		$this->assertTrue(self::valid(['slug' => 'a-app', 'name' => 'A', 'flows' => [['flow' => 'ffffffff-ffff-4fff-8fff-ffffffffffff']]]));
		$this->assertArrayNotHasKey('x-openregister-relation', $flow['items']['properties']['flow']);
		$this->assertArrayNotHasKey('$ref', $flow['items']['properties']['flow']);

	}//end testADanglingFlowUuidStillValidates()

	/**
	 * An application that predates `flows` validates without it: the property is optional, and the only default
	 * it declares is the empty list, never a binding. Whether even an empty list counts as "inventing a value" is
	 * not decided by this test.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-composition-bindings/spec.md#scenario-an-application-that-binds-no-flows-stays-valid
	 */
	public function testAnApplicationWithoutFlowsStaysValid(): void {
		$schema = self::application();

		$this->assertTrue(self::valid(['slug' => 'old-app', 'name' => 'Old app']));
		$this->assertNotContains('flows', $schema['required'] ?? []);
		$this->assertSame([], $schema['properties']['flows']['default'] ?? []);

	}//end testAnApplicationWithoutFlowsStaysValid()

	/**
	 * `flows` has the shape of `dataRegisters`: an array of objects with a `label` and exactly one
	 * required reference field (`register` there, `flow` here).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-composition-bindings/spec.md#scenario-the-new-binding-is-shaped-like-dataregisters
	 */
	public function testFlowsIsShapedLikeDataRegisters(): void {
		$properties = self::application()['properties'];
		$references = [];
		foreach (['dataRegisters', 'flows'] as $binding) {
			$property = $properties[$binding];
			$this->assertSame('array', $property['type'], $binding);
			$this->assertSame('object', $property['items']['type'], $binding);
			$this->assertArrayHasKey('label', $property['items']['properties'], $binding);
			$this->assertNotContains('label', $property['items']['required'], $binding);
			$this->assertCount(1, $property['items']['required'], $binding);
			$references[$binding] = $property['items']['required'][0];
		}

		$this->assertSame(['dataRegisters' => 'register', 'flows' => 'flow'], $references);

	}//end testFlowsIsShapedLikeDataRegisters()
}//end class
