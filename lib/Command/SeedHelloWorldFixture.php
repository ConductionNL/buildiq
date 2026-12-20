<?php

/**
 * Buildiq SeedHelloWorldFixture Command
 *
 * Occ command that idempotently seeds the canonical hello-world virtual app
 * fixture used by the Playwright e2e suite.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Command
 * @package  OCA\Buildiq\Command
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

namespace OCA\Buildiq\Command;

use OCA\Buildiq\Kernel\Contracts\ApplicationVersionServiceInterface;
use OCA\Buildiq\Support\UuidV4;
use OCA\OpenRegister\Contract\ObjectEntityInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\AppFramework\Db\DoesNotExistException;
use stdClass;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Occ buildiq:seed-hello-world-fixture.
 *
 * Idempotently seeds the canonical `hello-world` virtual app used by the
 * Playwright e2e suite: one published Application with a productionVersion
 * carrying a menu+pages manifest, a BuiltAppRoute so the app resolves by
 * slug, and three sample `hello-message` objects rendered by the index page.
 *
 * This is a TEST/DEV fixture seeder, NOT a production repair step. The
 * `SeedHelloWorld` repair step was deliberately retired (commit 0a9553c)
 * during the green-field/versioned-model migration; production installs do
 * not seed hello-world. The e2e harness invokes this command explicitly so
 * the legacy hello-world specs have a deterministic fixture to run against.
 *
 * Re-running is a no-op once the BuiltAppRoute for `hello-world` exists.
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/specs/unified-app-model/spec.md
 */
class SeedHelloWorldFixture extends Command {
	/**
	 * Prefix of the PER-VERSION register the creation wizard provisions.
	 *
	 * Aliased to the canonical constant rather than re-declared: a second copy
	 * of this string is exactly the shape of the bug it exists to prevent.
	 * See ApplicationVersionServiceInterface::VERSION_REGISTER_PREFIX for why it is
	 * separate from REGISTER_SLUG and why it stays `openbuild-`.
	 *
	 * @var string
	 */
	private const VERSION_REGISTER_PREFIX = ApplicationVersionServiceInterface::VERSION_REGISTER_PREFIX;

	private const SEED_SLUG = 'hello-world';

	/**
	 * The card text on the Hello World app. Users read it, so it describes
	 * the app, not the test harness that seeds it.
	 */
	private const SEED_DESCRIPTION = 'Your first app: a list of messages, a detail page and a form, all built from one manifest.';

	/**
	 * Slug of the schema the Hello World pages and sample messages use.
	 */
	private const MESSAGE_SCHEMA = 'hello-message';

	private const VERSION_SLUG = 'production';

	private const SEMVER = '1.0.0';

	/**
	 * Slug/appId of the seeded HYBRID example app (unify-apps-with-app-type).
	 * Points at the OpenCatalogi fleet app; the delta is data-only and renders
	 * over that app's bundled manifest client-side, so it is harmless even when
	 * OpenCatalogi is not installed on this instance.
	 */
	private const HYBRID_SLUG = 'opencatalogi';

	/**
	 * The hello-world fixture's access block, granting the CI/dev admin owner
	 * rights on the seeded app.
	 *
	 * A CONSTANT, and repeated on EVERY write to the Application — this is the
	 * point of it, not an accident.
	 *
	 * OR's `saveObject()` update path is PUT-semantic, not PATCH:
	 * `SaveObject::fillMissingSchemaPropertiesWithNull()` sets every schema
	 * property absent from the payload to null. The fixture writes the
	 * Application once with its permissions and then writes it again purely to
	 * attach `productionVersion` — and that second, "partial" write silently
	 * NULLED the block the first had just set.
	 *
	 * The result was not a missing badge. `permissions` is what the frontend
	 * `useRole()` and the backend `PermissionResolver` both read, and an empty
	 * block denies everyone (`allowAdminBypass` is false), so the seeded app
	 * came out owned by NOBODY. Measured on run 31040914410, that one omission
	 * produced: a `readonly` manifest editor for the admin (REQ-OBR-005 x4,
	 * REQ-OBR-006b, REQ-OBR-008b), no owner-only Settings menu entry, a 403
	 * from the copilot execute endpoint ("You do not have owner or editor
	 * access to application 'hello-world'"), and seven automation scenarios
	 * whose edit modal never closed because the save 403'd — 14 failures, every
	 * one of which reads like a permissions bug in the product.
	 *
	 * Wizard-created apps set the same shape; only the seed, which runs in
	 * system context, has to state it.
	 *
	 * @var array<string, array<int, string>>
	 */
	private const SEED_PERMISSIONS = [
		'owners' => ['user:admin'],
		'editors' => [],
		'viewers' => [],
	];

	/**
	 * Mints the UUIDs objects are created with.
	 *
	 * @var UuidV4
	 */
	private readonly UuidV4 $uuids;

	/**
	 * Constructor.
	 *
	 * @param ObjectServiceInterface $objectService OpenRegister object service.
	 * @param RegisterMapper $registerMapper OpenRegister register mapper.
	 * @param SchemaMapper $schemaMapper OpenRegister schema mapper.
	 */
	public function __construct(
		private readonly ObjectServiceInterface $objectService,
		private readonly RegisterMapper $registerMapper,
		private readonly SchemaMapper $schemaMapper,
	) {
		parent::__construct();
		$this->uuids = new UuidV4();
	}//end __construct()

	/**
	 * Configure the command name and description.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/github-app-repo-format/spec.md
	 */
	#[\Override]
	protected function configure(): void {
		$this->setName(name: 'buildiq:seed-hello-world-fixture')
			->setDescription(description: 'Seed the hello-world virtual app fixture for the e2e suite (idempotent; test/dev only).');
	}//end configure()

	/**
	 * Execute the command.
	 *
	 * @param InputInterface $input The command input.
	 * @param OutputInterface $output The command output.
	 *
	 * @return int Command exit code.
	 *
	 * @spec openspec/specs/unified-app-model/spec.md
	 */
	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		try {
			$this->seed(register: ApplicationVersionServiceInterface::REGISTER_SLUG, output: $output);
			return Command::SUCCESS;
		} catch (Throwable $e) {
			$output->writeln('<error>Failed to seed hello-world fixture: ' . $e->getMessage() . '</error>');
			return Command::FAILURE;
		}//end try
	}//end execute()

	/**
	 * Seed the virtual app unless it is already there, then the version register and the hybrid example.
	 *
	 * The guard is on the Application object (survives disable/enable), not just
	 * the built-app-route (cleared on disable): otherwise re-seeding accumulates
	 * duplicate hello-world apps that make loadApplication() 404 on the ambiguous
	 * slug. Installs seeded before the version register existed have the app but
	 * no register, and re-running the seed is how they get one.
	 *
	 * @param string          $register The register the records live in.
	 * @param OutputInterface $output   The command output.
	 *
	 * @return void
	 */
	private function seed(string $register, OutputInterface $output): void {
		$present = ($this->applicationExists(register: $register) === true || $this->routeExists(register: $register) === true);
		$applicationUuid = null;
		if ($present === true) {
			$output->writeln('<info>hello-world fixture already present — skipping the virtual app.</info>');
		}

		if ($present === false) {
			$applicationUuid = $this->createVirtualApp(register: $register);
		}

		$this->ensureVersionRegister(output: $output);
		if ($applicationUuid !== null) {
			$output->writeln('<info>Seeded hello-world fixture (application ' . $applicationUuid . ').</info>');
		}

		// Also seed the hybrid example app (unify-apps-with-app-type).
		$this->seedHybridExample(register: $register, output: $output);
	}//end seed()

	/**
	 * Create the Hello World application, its published version, route and sample messages.
	 *
	 * @param string $register The register the records live in.
	 *
	 * @return string The new application's UUID.
	 */
	private function createVirtualApp(string $register): string {
		$schema = ApplicationVersionServiceInterface::APPLICATION_SCHEMA;

		// 1. Application (no productionVersion yet, set after the version exists).
		$applicationUuid = $this->create(register: $register, schema: $schema, data: $this->applicationData())->getUuid();

		// 2. Published version carrying the manifest.
		$versionSchema = ApplicationVersionServiceInterface::APPLICATION_VERSION_SCHEMA;
		$versionData = $this->versionData(applicationUuid: $applicationUuid);
		$versionUuid = $this->create(register: $register, schema: $versionSchema, data: $versionData)->getUuid();

		// 3. Point the Application at its production version.
		$this->create(register: $register, schema: $schema, data: $this->applicationData(productionVersion: $versionUuid), uuid: $applicationUuid);

		// 4. BuiltAppRoute so getManifest()/resolveApplicationBySlug() resolve the slug.
		$this->create(register: $register, schema: 'built-app-route', data: ['slug' => self::SEED_SLUG, 'applicationUuid' => $applicationUuid]);

		// 5. Three sample messages rendered by the index page.
		foreach ($this->buildSampleMessages() as $message) {
			$this->create(register: $register, schema: 'hello-message', data: $message);
		}

		return $applicationUuid;
	}//end createVirtualApp()

	/**
	 * The Hello World application record.
	 *
	 * `permissions` is part of every write on purpose, DO NOT TRIM IT: OR's
	 * saveObject() is PUT-semantic and nulls every property it omits, so the
	 * write that only sets the production pointer must repeat it. See the
	 * SEED_PERMISSIONS docblock for what that cost. The admin user is granted
	 * owner rights so automation ops (compile/enable/dry-run, WRITE_ROLES
	 * ['owners','editors']) are permitted.
	 *
	 * @param string|null $productionVersion The version UUID to point at, when it exists.
	 *
	 * @return array<string, mixed>
	 */
	private function applicationData(?string $productionVersion = null): array {
		$data = [
			'slug' => self::SEED_SLUG,
			'name' => 'Hello World',
			'description' => self::SEED_DESCRIPTION,
			'permissions' => self::SEED_PERMISSIONS,
		];
		if ($productionVersion !== null) {
			$data['productionVersion'] = $productionVersion;
		}

		return $data;
	}//end applicationData()

	/**
	 * The published Hello World version record.
	 *
	 * @param string $applicationUuid The application it belongs to.
	 *
	 * @return array<string, mixed>
	 */
	private function versionData(string $applicationUuid): array {
		return [
			'name' => self::SEMVER,
			'slug' => self::VERSION_SLUG,
			'manifest' => $this->buildManifest(),
			// NOT the register slug, see VERSION_REGISTER_PREFIX.
			'register' => self::VERSION_REGISTER_PREFIX . self::SEED_SLUG,
			'semver' => self::SEMVER,
			'status' => 'published',
			'application' => $applicationUuid,
		];
	}//end versionData()

	/**
	 * Make sure the per-version register the Hello World version names exists
	 * and lists the `hello-message` schema.
	 *
	 * The version has always pointed at `openbuild-hello-world`, but nothing
	 * created that register. Every per-app surface that resolves the app's
	 * register (the Schemas page, `GET /api/registers/openbuild-hello-world/schemas`)
	 * therefore answered 404, and Hello World showed no schemas at all. The
	 * wizard provisions this register for every app it creates; the seed has
	 * to do the same for the one app it writes by hand.
	 *
	 * The schema is SHARED with the `buildiq` register, not copied: the
	 * manifest pages and the sample messages keep reading `buildiq`, so no
	 * existing data moves. Re-running is a no-op once the register exists and
	 * lists the schema.
	 *
	 * @param OutputInterface $output The command output.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/openbuild-schema-designer/spec.md
	 */
	private function ensureVersionRegister(OutputInterface $output): void {
		$registerSlug = self::VERSION_REGISTER_PREFIX . self::SEED_SLUG;
		$schemaId = $this->schemaMapper->find(self::MESSAGE_SCHEMA, _multitenancy: false)->getId();
		$register = $this->findOrCreateRegister(slug: $registerSlug, output: $output);

		$schemas = (array)$register->getSchemas();
		$listed = array_map(static fn ($id): string => (string)$id, $schemas);
		if (in_array((string)$schemaId, $listed, true) === true) {
			return;
		}

		$schemas[] = $schemaId;
		$register->setSchemas(array_values($schemas));
		$this->registerMapper->update($register);
		$output->writeln('<info>Added the ' . self::MESSAGE_SCHEMA . ' schema to register ' . $registerSlug . '.</info>');
	}//end ensureVersionRegister()

	/**
	 * The per-version register of the Hello World app, created when it does not exist.
	 *
	 * @param string          $slug   The register slug.
	 * @param OutputInterface $output The command output.
	 *
	 * @return Register
	 */
	private function findOrCreateRegister(string $slug, OutputInterface $output): Register {
		try {
			return $this->registerMapper->find($slug, _multitenancy: false);
		} catch (DoesNotExistException) {
			$register = $this->registerMapper->createFromArray($this->registerFields(slug: $slug));
			$output->writeln('<info>Created register ' . $slug . '.</info>');

			return $register;
		}
	}//end findOrCreateRegister()

	/**
	 * The fields of the empty per-version register of the Hello World app.
	 *
	 * @param string $slug The register slug.
	 *
	 * @return array<string, mixed>
	 */
	private function registerFields(string $slug): array {
		return [
			'slug' => $slug,
			'title' => 'Buildiq — ' . self::SEED_SLUG . ' (' . self::VERSION_SLUG . ')',
			'description' => 'Per-version schema namespace for Buildiq app `' . self::SEED_SLUG . '`.',
			'version' => '0.1.0',
			'schemas' => [],
		];
	}//end registerFields()

	/**
	 * Idempotently seed one HYBRID example app (unify-apps-with-app-type): a
	 * hybrid Application(appType:hybrid, slug=opencatalogi) + a delta-only
	 * production ApplicationVersion carrying a small manifestDelta. The delta is
	 * served raw by the /api/app-overrides/{appId} shim and merged client-side
	 * over the OpenCatalogi fleet app's bundled manifest, so it is harmless even
	 * when OpenCatalogi is not installed. Re-running is a no-op once the hybrid
	 * Application exists.
	 *
	 * @param string $register The buildiq register slug.
	 * @param OutputInterface $output The command output.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/unified-app-model/spec.md
	 */
	private function seedHybridExample(string $register, OutputInterface $output): void {
		if ($this->hybridExists(register: $register) === true) {
			$output->writeln('<info>hybrid example already present — nothing to do.</info>');
			return;
		}

		$baseRef = ['kind' => 'fleet-app', 'id' => self::HYBRID_SLUG];

		// The Application UUID is minted HERE rather than taken from a first
		// create, so the whole hybrid app is written in exactly ONE create.
		//
		// WHY — read before restoring the create/create/update shape.
		//
		// HybridMetadataLockListener USED TO lock slug, name, description AND
		// productionVersion on a hybrid app, and it fires on ObjectUpdatingEvent
		// only: "a hybrid app is created with its locked identity, which is
		// allowed". The previous shape created the Application, created the
		// version, then UPDATED the Application to attach productionVersion —
		// an update touching two locked fields at once. It was rejected with
		//
		// "A hybrid app's description is read-only — it mirrors the installed
		// Nextcloud app it customizes."
		//
		// (description first only because it came first in LOCKED_FIELDS; the
		// update dropped it under PUT semantics, and productionVersion was
		// locked too). So the hybrid example could never be seeded once that
		// listener shipped. Nothing said so: globalSetup swallows a seed failure
		// as a warning, and the E2E job had never run in CI at all. It surfaced
		// the first time it did — run 31029961494.
		//
		// Both of those locks have since been removed as defects in their own
		// right — `productionVersion` because the canonical spec REQUIRES a
		// hybrid app to point at its delta version, and `description` because
		// OR's PUT-semantic saveObject delivers an unmentioned field as null,
		// which the lock read as a deliberate edit. See
		// HybridMetadataLockListener::LOCKED_FIELDS. The single-create shape is
		// kept anyway: it is one write instead of three, and it does not depend
		// on which fields the listener happens to guard today.
		//
		// Creating the version first requires the parent UUID up front, which is
		// why it is minted. The forward reference is safe: OR only validates a
		// relation target's existence for `$ref` properties carrying
		// `validateReference`, and ApplicationVersion.application is an
		// `x-openregister-relation` with neither.
		$applicationUuid = $this->uuid4();

		$schema = ApplicationVersionServiceInterface::APPLICATION_SCHEMA;
		$versionData = $this->hybridVersionData(applicationUuid: $applicationUuid, baseRef: $baseRef);
		$versionSchema = ApplicationVersionServiceInterface::APPLICATION_VERSION_SCHEMA;
		$versionUuid = $this->create(register: $register, schema: $versionSchema, data: $versionData)->getUuid();

		// One create, carrying the full locked identity + the production
		// pointer. `uuid:` names an object that does not exist yet, which OR
		// resolves to a CREATE with that identifier (SaveObject falls through
		// to handleObjectCreation when the lookup finds nothing), so no
		// ObjectUpdatingEvent is dispatched and the metadata lock is satisfied
		// by construction rather than bypassed.
		$data = $this->hybridApplicationData(baseRef: $baseRef, versionUuid: $versionUuid);
		$this->create(register: $register, schema: $schema, data: $data, uuid: $applicationUuid);

		$output->writeln('<info>Seeded hybrid example app (application ' . $applicationUuid . ').</info>');
	}//end seedHybridExample()

	/**
	 * The delta-only production version of the hybrid example app.
	 *
	 * The register is the per-version one, NOT the app's register (see
	 * VERSION_REGISTER_PREFIX). Same coupling as the hello-world version; this
	 * one is reached only when the hybrid example is seeded, so it survived the
	 * first fix.
	 *
	 * @param string               $applicationUuid The UUID minted for the hybrid Application.
	 * @param array<string,string> $baseRef         The fleet app the delta layers over.
	 *
	 * @return array<string, mixed>
	 */
	private function hybridVersionData(string $applicationUuid, array $baseRef): array {
		return [
			'name' => 'Production',
			'slug' => self::VERSION_SLUG,
			'manifest' => (object)[],
			'manifestDelta' => ['pages' => ['Publications' => ['title' => 'Open Data']]],
			'baseRef' => $baseRef,
			'register' => self::VERSION_REGISTER_PREFIX . self::HYBRID_SLUG,
			'semver' => '0.1.0',
			'status' => 'published',
			'application' => $applicationUuid,
		];
	}//end hybridVersionData()

	/**
	 * The hybrid example Application: its full locked identity and the production pointer.
	 *
	 * @param array<string,string> $baseRef     The fleet app it customizes.
	 * @param string               $versionUuid The production version.
	 *
	 * @return array<string, mixed>
	 */
	private function hybridApplicationData(array $baseRef, string $versionUuid): array {
		return [
			'slug' => self::HYBRID_SLUG,
			'name' => 'OpenCatalogi',
			'description' => 'Seeded hybrid example — a local layout customization layered over the installed OpenCatalogi app.',
			'appType' => 'hybrid',
			'baseRef' => $baseRef,
			'productionVersion' => $versionUuid,
		];
	}//end hybridApplicationData()

	/**
	 * Generate a UUIDv4.
	 *
	 * The seeder needs the parent Application's UUID BEFORE the object exists
	 * (see seedHybridExample()). Minted by {@see UuidV4}, the generator
	 * ExportJobService uses too, which needs no service dependency.
	 *
	 * @return string UUIDv4 in canonical 8-4-4-4-12 form.
	 *
	 * @spec openspec/specs/unified-app-model/spec.md
	 */
	private function uuid4(): string {
		return $this->uuids->generate();
	}//end uuid4()

	/**
	 * Whether the hybrid example Application already exists.
	 *
	 * @param string $register The buildiq register slug.
	 *
	 * @return bool True when the hybrid example is already present.
	 */
	private function hybridExists(string $register): bool {
		$registerId = $this->registerMapper->find($register, _multitenancy: false)->getId();
		$appSchema = $this->schemaMapper->find(
			ApplicationVersionServiceInterface::APPLICATION_SCHEMA,
			_multitenancy: false
		)->getId();
		$apps = $this->objectService->searchObjects(
			['@self' => ['register' => $registerId, 'schema' => $appSchema], 'slug' => self::HYBRID_SLUG, 'appType' => 'hybrid'],
			_rbac: false,
			_multitenancy: false
		);
		return empty($apps) === false;
	}//end hybridExists()

	/**
	 * Create an object with RBAC + multitenancy disabled. The command runs
	 * via occ as the system (Anonymous) user, so the normal per-user write
	 * guards must be bypassed for this system-seed operation.
	 *
	 * @param string $register The register slug.
	 * @param string $schema The schema slug.
	 * @param array<string, mixed> $data The object data.
	 * @param string|null $uuid Optional UUID to update an existing object.
	 *
	 * @return ObjectEntityInterface The saved object.
	 */
	private function create(string $register, string $schema, array $data, ?string $uuid = null): ObjectEntityInterface {
		return $this->objectService->saveObject(
			$data,
			new ObjectSaveOptions(
				target: new ObjectFindTarget(register: $register, schema: $schema),
				uuid: $uuid
			),
			_rbac: false,
			_multitenancy: false
		);
	}//end create()

	/**
	 * Whether a BuiltAppRoute for the hello-world slug already exists.
	 *
	 * @param string $register The register slug.
	 *
	 * @return bool True when the route already exists.
	 */
	private function routeExists(string $register): bool {
		// OR's searchObjects `@self` filter matches on numeric register/schema
		// IDs, not slugs (mirrors ApplicationsController::resolveApplicationBySlug).
		$registerId = $this->registerMapper->find($register, _multitenancy: false)->getId();
		$routeSchema = $this->schemaMapper->find('built-app-route', _multitenancy: false)->getId();
		$routes = $this->objectService->searchObjects(
			['@self' => ['register' => $registerId, 'schema' => $routeSchema], 'slug' => self::SEED_SLUG],
			_rbac: false,
			_multitenancy: false
		);
		return empty($routes) === false;
	}//end routeExists()

	/**
	 * Whether the hello-world Application object already exists in the register.
	 *
	 * Unlike routeExists(), an Application object survives an app disable/enable
	 * cycle (the built-app-route registration does not). Guarding the seed on the
	 * Application's existence is what keeps re-running truly idempotent: without
	 * it, every disable/enable + re-seed created a NEW duplicate hello-world
	 * Application, and loadApplication() (which resolves a single object by slug)
	 * then 404s on the ambiguous set.
	 *
	 * @param string $register The Buildiq register slug.
	 *
	 * @return bool True when a hello-world Application object already exists.
	 */
	private function applicationExists(string $register): bool {
		$registerId = $this->registerMapper->find($register, _multitenancy: false)->getId();
		$appSchema = $this->schemaMapper->find(ApplicationVersionServiceInterface::APPLICATION_SCHEMA, _multitenancy: false)->getId();
		$apps = $this->objectService->searchObjects(
			['@self' => ['register' => $registerId, 'schema' => $appSchema], 'slug' => self::SEED_SLUG],
			_rbac: false,
			_multitenancy: false
		);
		return empty($apps) === false;
	}//end applicationExists()

	/**
	 * The canonical hello-world manifest — index + detail + form pages over
	 * the seeded `hello-message` schema in the shared `buildiq` register.
	 *
	 * @return array<string, mixed>
	 */
	private function buildManifest(): array {
		$reg = ApplicationVersionServiceInterface::REGISTER_SLUG;
		return [
			'version' => self::SEMVER,
			'dependencies' => ['openregister'],
			'menu' => [
				['id' => 'Messages', 'label' => 'Messages', 'icon' => 'icon-comment', 'route' => 'Messages', 'order' => 1],
			],
			'pages' => [
				[
					'id' => 'Messages',
					'route' => '/',
					'type' => 'index',
					'title' => 'Messages',
					'config' => ['register' => $reg, 'schema' => 'hello-message', 'columns' => ['title', 'body', '@self.created']],
				],
				$this->buildMessageDetailPage(registerSlug: $reg),
				$this->messageCreatePage(registerSlug: $reg),
			],
		];
	}//end buildManifest()

	/**
	 * The create-message form page.
	 *
	 * @param string $registerSlug Register the form writes to.
	 *
	 * @return array<string, mixed>
	 */
	private function messageCreatePage(string $registerSlug): array {
		return [
			'id' => 'MessageCreate',
			'route' => '/messages/new',
			'type' => 'form',
			'title' => 'New message',
			'config' => [
				'register' => $registerSlug,
				'schema' => 'hello-message',
				'mode' => 'create',
				// `fields[]` is REQUIRED for a form page:
				// validateManifest() rejects a form page whose config has
				// no non-empty fields[] with "form pages must declare a
				// non-empty fields[] array" (manifest-form-page-type
				// REQ-MFPT-*). Each entry needs key + label + a type from
				// the closed enum (boolean|number|string|enum|password|json).
				//
				// Omitting it meant the SEEDED example app shipped a
				// manifest that fails the app's own validator, and because
				// the page designer gates Save on `validatorErrors.length
				// === 0`, "Save & open preview" was permanently DISABLED
				// for hello-world — nobody could save any page edit to the
				// one app every new user starts from. It also blocked three
				// page-editor-coverage specs, which reached Save and found
				// it disabled for a page they had configured correctly.
				//
				// Mirrors the index page's columns and the sample messages,
				// which both use `title` + `body`.
				'fields' => $this->messageFormFields(),
				'submitEndpoint' => '/index.php/apps/openregister/api/objects/' . $registerSlug . '/hello-message',
			],
		];
	}//end messageCreatePage()

	/**
	 * The fields of the create-message form: a title and a body.
	 *
	 * @return array<int, array<string, string>>
	 */
	private function messageFormFields(): array {
		return [
			['key' => 'title', 'label' => 'Title', 'type' => 'string'],
			['key' => 'body', 'label' => 'Body', 'type' => 'string'],
		];
	}//end messageFormFields()

	/**
	 * The `MessageDetail` page, with its body grid EJECTED on purpose.
	 *
	 * ⚠️ AN AUTO-BODY DETAIL PAGE LOSES ITS DATA WIDGET ON A LOST RACE.
	 *
	 * A `type: detail` page with no widgets/layout takes nc-vue's auto-body
	 * path. `CnDetailPage` fires `Promise.all([fetchObject(), fetchSchema()])`,
	 * but `shouldRenderAutoBody` flips as soon as the OBJECT lands — it does
	 * not wait for the schema — the watcher materialises the grid EXACTLY
	 * ONCE, and `materializeAutoBody()` DROPS the Data widget when
	 * `currentSchema` is still null. Nothing rebuilds it when the schema
	 * arrives, and `fetchSchema` fails silently, so there is no error state
	 * either: the page renders its header and "Related" and simply has no data
	 * on it.
	 *
	 * Measured in CI (job 95207190738, playwright-traces): the object response
	 * completed at 16.171 s and the schema at 16.181 s — ten milliseconds
	 * apart, object first — and the captured page snapshot has no Data widget.
	 * That is the whole of the builder-host "detail page must render the seeded
	 * body text" failure. It passes on a developer box because the schema
	 * usually wins the race.
	 *
	 * Ejecting the default grid takes the explicit-grid path instead
	 * (`hasGridLayout` wins over the auto-body), where the widget's schema
	 * arrives through `CnPageRenderer`'s read-through detail context and fills
	 * in reactively. The shape below is byte-for-byte nc-vue's own
	 * `defaultDetailGrid()`, which is also exactly what Buildiq's edit button
	 * writes the moment anyone edits this page — so this changes no pixels, it
	 * only removes the race.
	 *
	 * The underlying nc-vue defect is NOT fixed by this: any other auto-body
	 * detail page still has it.
	 *
	 * @param string $registerSlug Register the page and its Data widget read from.
	 *
	 * @return array<string, mixed> The manifest page definition.
	 *
	 * @spec openspec/specs/openbuild-page-designer/spec.md
	 */
	private function buildMessageDetailPage(string $registerSlug): array {
		return [
			'id' => 'MessageDetail',
			'route' => '/messages/:id',
			'type' => 'detail',
			'title' => 'Message',
			'config' => [
				'register' => $registerSlug,
				'schema' => 'hello-message',
				'widgets' => $this->messageDetailWidgets(registerSlug: $registerSlug),
				'layout' => $this->messageDetailLayout(),
			],
		];
	}//end buildMessageDetailPage()

	/**
	 * The widgets of the message detail page: the data grid and the related list.
	 *
	 * @param string $registerSlug Register the Data widget reads from.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function messageDetailWidgets(string $registerSlug): array {
		return [$this->detailDataWidget(registerSlug: $registerSlug), $this->detailRelatedWidget()];
	}//end messageDetailWidgets()

	/**
	 * The detail page's Data widget over the seeded schema.
	 *
	 * @param string $registerSlug Register the widget reads from.
	 *
	 * @return array<string, mixed>
	 */
	private function detailDataWidget(string $registerSlug): array {
		return [
			'id' => 'data',
			'widgetId' => 'data',
			'type' => 'data',
			'title' => 'Data',
			'content' => [
				'register' => $registerSlug,
				'schema' => 'hello-message',
				'columns' => 3,
				'overrides' => new stdClass(),
			],
		];
	}//end detailDataWidget()

	/**
	 * The detail page's Related widget.
	 *
	 * @return array<string, mixed>
	 */
	private function detailRelatedWidget(): array {
		return [
			'id' => 'related',
			'widgetId' => 'related',
			'type' => 'related',
			'title' => 'Related',
			'content' => ['title' => '', 'groups' => []],
		];
	}//end detailRelatedWidget()

	/**
	 * The grid placement of the message detail page's widgets.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function messageDetailLayout(): array {
		return [
			['id' => 'data', 'widgetId' => 'data', 'gridX' => 0, 'gridY' => 0, 'gridWidth' => 12, 'gridHeight' => 6, 'showTitle' => false],
			['id' => 'related', 'widgetId' => 'related', 'gridX' => 0, 'gridY' => 6, 'gridWidth' => 12, 'gridHeight' => 5, 'showTitle' => false],
		];
	}//end messageDetailLayout()

	/**
	 * The three sample HelloMessage objects rendered by the index page.
	 *
	 * @return array<int, array<string, string>>
	 */
	private function buildSampleMessages(): array {
		return [
			[
				'title' => 'Welcome to Buildiq',
				'body' => 'This message is rendered by your first virtual app — built from a JSON manifest stored in OpenRegister.',
			],
			[
				'title' => 'Edit me',
				'body' => 'Open the Buildiq shell, find hello-world, and edit its manifest to change what you see here.',
			],
			[
				'title' => 'Built from a manifest',
				'body' => 'Everything here — menu, pages, columns, form — came from a JSON manifest. No PHP was written for hello-world.',
			],
		];
	}//end buildSampleMessages()
}//end class
