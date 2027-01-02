<?php

/**
 * Unit test for the Application schema contract of the buildiq register.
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
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Settings;

use OCA\Buildiq\Service\RegisterConfigLoader;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The repair step merges `lib/Settings/register.d/*.json` onto the register
 * seed in file-name order and imports the result; OpenRegister validates a
 * saved object against the schema it imported. This test assembles the
 * register the same way and validates sample objects against the Application
 * and ApplicationVersion schemas, so a property that stops being optional, or
 * a shape rule that stops refusing, fails here.
 */
class ApplicationSchemaContractTest extends TestCase {
	/**
	 * The assembled register configuration.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $config = null;

	/**
	 * The register seed with every register.d fragment merged on, as the
	 * repair step assembles it.
	 *
	 * @return array<string, mixed>
	 */
	private static function config(): array {
		if (self::$config !== null) {
			return self::$config;
		}

		$root   = __DIR__ . '/../../../lib/Settings/';
		$config = json_decode((string)file_get_contents($root . 'openbuild_register.json'), true);
		$merge  = new ReflectionMethod(RegisterConfigLoader::class, 'deepMergeConfig');
		$merge->setAccessible(true);
		$fragments = glob($root . 'register.d/*.json');
		sort($fragments);
		foreach ($fragments as $file) {
			$fragment = json_decode((string)file_get_contents($file), true);
			if (is_array($fragment) === true) {
				$config = $merge->invoke(null, $config, $fragment);
			}
		}

		self::$config = $config;
		return $config;
	}//end config()

	/**
	 * One schema of the assembled register.
	 *
	 * @param string $name The schema key.
	 *
	 * @return array<string, mixed>
	 */
	private static function schema(string $name): array {
		return self::config()['components']['schemas'][$name];
	}//end schema()

	/**
	 * A schema without its `$ref` keywords. A `$ref` to another schema of the
	 * register is an OpenRegister relation, saved as the related object's id,
	 * not an embedded object, so it is not something to resolve here.
	 *
	 * @param mixed $node A schema node.
	 *
	 * @return mixed The node without `$ref`.
	 */
	private static function withoutRelations(mixed $node): mixed {
		if (is_array($node) === false) {
			return $node;
		}

		unset($node['$ref']);
		foreach ($node as $key => $child) {
			$node[$key] = self::withoutRelations(node: $child);
		}

		return $node;
	}//end withoutRelations()

	/**
	 * The validation errors of an object against a schema, keyed by path.
	 *
	 * @param string              $name   The schema key.
	 * @param array<string,mixed> $object The object.
	 *
	 * @return array<string, mixed> Empty when valid.
	 */
	private static function errors(string $name, array $object): array {
		$result = (new Validator())->validate(
			json_decode((string)json_encode($object)),
			json_decode((string)json_encode(self::withoutRelations(node: self::schema($name))))
		);
		if ($result->isValid() === true) {
			return [];
		}

		return (new ErrorFormatter())->format($result->error());
	}//end errors()

	/**
	 * A minimal valid Application.
	 *
	 * @param array<string,mixed> $extra Properties to add.
	 *
	 * @return array<string,mixed>
	 */
	private static function application(array $extra = []): array {
		return array_merge(['slug' => 'permit-tracker', 'name' => 'Permit tracker'], $extra);
	}//end application()

	/**
	 * A minimal valid ApplicationVersion.
	 *
	 * @param array<string,mixed> $extra Properties to add.
	 *
	 * @return array<string,mixed>
	 */
	private static function version(array $extra = []): array {
		return array_merge(
			[
				'name' => 'Development',
				'slug' => 'development',
				'manifest' => ['version' => '1.0.0', 'menu' => [], 'pages' => []],
				'register' => 'openbuild-permit-tracker-development',
				'semver' => '0.1.0',
				'status' => 'draft',
				'application' => '0b7d1f2e-4a5c-4e8f-9a1b-2c3d4e5f6a7b',
			],
			$extra
		);
	}//end version()

	/**
	 * Objects the schemas accept.
	 *
	 * @return array<string, array{0: string, 1: array<string,mixed>}>
	 */
	public static function accepted(): array {
		return [
			'icons at the top level' => ['Application', self::application(['icon' => ['ref' => 'app-icon.svg'], 'iconDark' => ['ref' => 'app-icon-dark.svg']])],
			'no icons' => ['Application', self::application()],
			'an icon inside the manifest' => ['ApplicationVersion', self::version(['manifest' => ['version' => '1.0.0', 'menu' => [], 'pages' => [], 'icon' => ['src' => 'x.svg']]])],
			'a permissions block' => ['Application', self::application(['permissions' => ['owners' => ['team-alpha'], 'editors' => ['qa-alpha'], 'viewers' => []]])],
			'one data register binding' => ['Application', self::application(['dataRegisters' => [['register' => 'spectr', 'label' => 'Spectr market intelligence data']]])],
			'two data register bindings' => ['Application', self::application(['dataRegisters' => [['register' => 'brp-personen'], ['register' => 'bag-adressen', 'label' => 'BAG adressen']]])],
			'a github linkage' => ['Application', self::application(['githubRepo' => ['owner' => 'conduction', 'name' => 'permit-tracker'], 'githubDefaultBranch' => 'main'])],
			'a version with baseRef and manifestDelta' => ['ApplicationVersion', self::version(['baseRef' => ['kind' => 'fleet-app', 'id' => 'opencatalogi'], 'manifestDelta' => ['pages' => [['id' => 'home', 'title' => 'Start']], '__order' => ['home']]])],
			'a version without delta fields' => ['ApplicationVersion', self::version()],
		];
	}//end accepted()

	/**
	 * The schema accepts the object.
	 *
	 * @param string              $name   The schema key.
	 * @param array<string,mixed> $object The object.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/openbuild-application-register/spec.md#scenario-application-with-valid-top-level-icon-fields-is-accepted
	 *
	 * @spec openspec/specs/openbuild-application-register/spec.md#scenario-application-without-icon-fields-is-still-accepted
	 *
	 * @spec openspec/specs/openbuild-application-register/spec.md#scenario-icon-inside-the-manifest-object-is-ignored
	 *
	 * @spec openspec/specs/openbuild-application-register/spec.md#scenario-application-without-dataregisters-is-still-accepted
	 *
	 * @spec openspec/specs/openbuild-application-register/spec.md#scenario-object-with-baseref-and-manifestdelta-is-accepted
	 *
	 * @spec openspec/specs/openbuild-application-register/spec.md#scenario-object-without-delta-fields-is-still-accepted
	 *
	 * @spec openspec/specs/app-icon-management/spec.md#scenario-application-with-top-level-icon-fields-validates-successfully
	 *
	 * @spec openspec/specs/app-icon-management/spec.md#scenario-application-without-icon-fields-validates-successfully
	 *
	 * @spec openspec/specs/openbuild-application-register/spec.md#scenario-saving-an-application-with-a-permissions-block-round-trips
	 *
	 * @spec openspec/specs/openbuild-application-register/spec.md#scenario-saving-an-application-with-a-dataregisters-binding-round-trips
	 *
	 * @spec openspec/specs/openbuild-application-register/spec.md#scenario-saving-an-application-with-multiple-bindings-round-trips
	 */
	#[DataProvider('accepted')]
	public function testTheSchemaAcceptsTheObject(string $name, array $object): void {
		$this->assertSame([], self::errors(name: $name, object: $object));
	}//end testTheSchemaAcceptsTheObject()

	/**
	 * Objects the schemas refuse, and the path the refusal names.
	 *
	 * @return array<string, array{0: string, 1: array<string,mixed>, 2: string}>
	 */
	public static function refused(): array {
		return [
			'an icon as a string' => ['Application', self::application(['icon' => 'inline-data-url']), '/icon'],
			'an icon without its ref' => ['Application', self::application(['icon' => ['name' => 'app-icon.svg']]), '/icon'],
			'a binding without a register' => ['Application', self::application(['dataRegisters' => [['label' => 'No slug given']]]), '/dataRegisters/0'],
			'a binding with an unknown key' => ['Application', self::application(['dataRegisters' => [['register' => 'spectr', 'readOnly' => true]]]), '/dataRegisters/0'],
			'a register slug that is not kebab-case' => ['Application', self::application(['dataRegisters' => [['register' => 'Not_A-Valid-Slug!']]]), '/dataRegisters/0/register'],
		];
	}//end refused()

	/**
	 * The schema refuses the object and names the failing path.
	 *
	 * @param string              $name   The schema key.
	 * @param array<string,mixed> $object The object.
	 * @param string              $path   The JSON pointer the refusal names.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/openbuild-application-register/spec.md#scenario-top-level-icon-field-with-wrong-shape-is-rejected
	 *
	 * @spec openspec/specs/openbuild-application-register/spec.md#scenario-binding-missing-the-required-register-slug-is-rejected
	 *
	 * @spec openspec/specs/openbuild-application-register/spec.md#scenario-binding-with-an-unrecognised-sub-property-is-rejected
	 *
	 * @spec openspec/specs/openbuild-application-register/spec.md#scenario-register-slug-pattern-is-enforced
	 *
	 * @spec openspec/specs/app-icon-management/spec.md#scenario-icon-field-with-missing-ref-key-is-rejected
	 */
	#[DataProvider('refused')]
	public function testTheSchemaRefusesTheObject(string $name, array $object, string $path): void {
		$errors = self::errors(name: $name, object: $object);

		$this->assertNotSame([], $errors);
		$this->assertArrayHasKey($path, $errors, json_encode($errors));
	}//end testTheSchemaRefusesTheObject()

	/**
	 * permissions, dataRegisters, githubRepo and githubDefaultBranch are
	 * declared with their shapes and are not required, so an Application saved
	 * before they existed stays valid.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/openbuild-application-register/spec.md#scenario-schema-declares-the-permissions-property-after-install
	 *
	 * @spec openspec/specs/openbuild-application-register/spec.md#scenario-schema-declares-dataregisters-after-install
	 *
	 * @spec openspec/specs/openbuild-application-register/spec.md#scenario-schema-declares-the-github-linkage-fields-after-install
	 *
	 * @spec openspec/specs/openbuild-application-register/spec.md#scenario-legacy-application-without-linkage-fields-stays-valid
	 */
	public function testTheOptionalApplicationPropertiesAreDeclared(): void {
		$schema = self::schema('Application');

		$this->assertSame(['owners', 'editors', 'viewers'], array_keys($schema['properties']['permissions']['properties']));
		$this->assertSame('array', $schema['properties']['dataRegisters']['type']);
		$this->assertSame([], $schema['properties']['dataRegisters']['default'], 'an Application without bindings reads as an empty list');
		$this->assertSame(['owner', 'name'], $schema['properties']['githubRepo']['required']);
		$this->assertSame('string', $schema['properties']['githubDefaultBranch']['type']);
		foreach (['permissions', 'dataRegisters', 'githubRepo', 'githubDefaultBranch'] as $property) {
			$this->assertNotContains($property, $schema['required'], $property . ' must be omittable');
		}

		$this->assertSame([], self::errors(name: 'Application', object: ['slug' => 'hello-world', 'name' => 'Hello world']));
	}//end testTheOptionalApplicationPropertiesAreDeclared()

	/**
	 * The buildiq register lists the Application schema with the versioned
	 * model's properties, appType and baseRef among them, and no manifest blob
	 * of its own (that lives on the version).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/openbuild-application-register/spec.md#scenario-schema-is-available-after-install
	 */
	public function testTheApplicationSchemaIsListedWithTheVersionedModel(): void {
		$schema = self::schema('Application');

		$this->assertContains($schema['slug'], self::config()['components']['registers']['buildiq']['schemas']);
		foreach (['slug', 'name', 'appType', 'baseRef', 'productionVersion', 'permissions'] as $property) {
			$this->assertArrayHasKey($property, $schema['properties'], $property);
		}

		foreach (['manifest', 'version', 'currentVersion'] as $property) {
			$this->assertArrayNotHasKey($property, $schema['properties'], $property . ' belongs to ApplicationVersion');
		}
	}//end testTheApplicationSchemaIsListedWithTheVersionedModel()

	/**
	 * An Application created without appType reads as virtual: the schema
	 * defaults it, and the readers fall back to it.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/openbuild-application-register/spec.md#scenario-apptype-defaults-to-virtual-when-omitted
	 */
	public function testAppTypeDefaultsToVirtual(): void {
		$appType = self::schema('Application')['properties']['appType'];

		$this->assertSame('virtual', $appType['default']);
		$this->assertSame(['virtual', 'hybrid'], $appType['enum']);
		$this->assertNotContains('appType', self::schema('Application')['required']);
	}//end testAppTypeDefaultsToVirtual()

	/**
	 * status is a plain draft, published, archived enum that defaults to
	 * draft, and no states or transitions block sits behind it.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/openbuild-application-register/spec.md#scenario-application-status-is-a-plain-enum-without-a-state-machine
	 */
	public function testStatusIsAPlainEnumWithoutAStateMachine(): void {
		$schema = self::schema('Application');

		$this->assertSame(['draft', 'published', 'archived'], $schema['properties']['status']['enum']);
		$this->assertSame('draft', $schema['properties']['status']['default']);
		$lifecycle = ($schema['x-openregister-lifecycle'] ?? []);
		$this->assertArrayNotHasKey('states', $lifecycle);
		$this->assertArrayNotHasKey('transitions', $lifecycle);
	}//end testStatusIsAPlainEnumWithoutAStateMachine()

	/**
	 * productionVersion is an optional relation to an ApplicationVersion of
	 * the same Application.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/openbuild-application-register/spec.md#scenario-schema-declares-productionversion-as-an-optional-relation
	 */
	public function testProductionVersionIsAnOptionalRelation(): void {
		$schema   = self::schema('Application');
		$property = $schema['properties']['productionVersion'];

		$this->assertSame('ApplicationVersion', $property['$ref']);
		$this->assertSame('uuid', $property['format']);
		$this->assertSame(['application' => '@objectId'], $property['x-relation-filter']);
		$this->assertNotContains('productionVersion', $schema['required']);
	}//end testProductionVersionIsAnOptionalRelation()

	/**
	 * The register no longer carries an AppOverride schema: overrides are
	 * hybrid Applications.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/openbuild-application-register/spec.md#scenario-appoverride-schema-is-absent-after-migration
	 */
	public function testTheRegisterHasNoAppOverrideSchema(): void {
		$config = self::config();

		$this->assertArrayNotHasKey('AppOverride', $config['components']['schemas']);
		foreach ($config['components']['registers']['buildiq']['schemas'] as $slug) {
			$this->assertNotSame('app-override', strtolower((string)preg_replace('/(?<!^)[A-Z]/', '-$0', (string)$slug)));
		}

		$this->assertContains('hybrid', self::schema('Application')['properties']['appType']['enum']);
	}//end testTheRegisterHasNoAppOverrideSchema()

	/**
	 * A permissions block with a key other than owners, editors and viewers is
	 * refused, and the error names the unknown property under permissions.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/openbuild-application-register/spec.md#scenario-saving-with-extra-properties-is-rejected
	 */
	public function testAPermissionsBlockWithAnUnknownKeyIsRefused(): void {
		$errors = self::errors(name: 'Application', object: self::application(['permissions' => ['owners' => ['x'], 'admins' => ['y']]]));

		$this->assertNotSame([], $errors);
		$this->assertStringContainsString('permissions', implode(' ', array_keys($errors)), json_encode($errors));
	}//end testAPermissionsBlockWithAnUnknownKeyIsRefused()

	/**
	 * On the version, baseRef names what the delta extends (a template,
	 * another Buildiq app or a fleet app) with an optional version pin, and
	 * manifestDelta is an open object for the keyed delta.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/openbuild-application-register/spec.md#scenario-the-two-properties-carry-the-delta-contracts-shape
	 */
	public function testTheDeltaPropertiesCarryTheContractShape(): void {
		$properties = self::schema('ApplicationVersion')['properties'];

		$this->assertSame('object', $properties['baseRef']['type']);
		foreach (['template', 'buildiq-app', 'fleet-app'] as $kind) {
			$this->assertContains($kind, $properties['baseRef']['properties']['kind']['enum']);
		}

		$this->assertSame('string', $properties['baseRef']['properties']['id']['type']);
		$this->assertArrayHasKey('manifestVersion', $properties['baseRef']['properties'], 'the optional pin to a base version');
		$this->assertSame('object', $properties['manifestDelta']['type']);
		$this->assertTrue($properties['manifestDelta']['additionalProperties']);
		$this->assertArrayHasKey('manifest', $properties, 'the blob stays for legacy and standalone apps');
	}//end testTheDeltaPropertiesCarryTheContractShape()
}//end class
