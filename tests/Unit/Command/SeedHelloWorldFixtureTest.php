<?php

/**
 * Unit tests for the buildiq:seed-hello-world-fixture command's HYBRID path.
 *
 * The hybrid example app is written as ONE create carrying a pre-minted
 * Application UUID, because the create/create/update shape it replaced was
 * rejected outright by HybridMetadataLockListener and therefore never seeded
 * anything. That failure was invisible for as long as it existed: the E2E job
 * had never run in CI, and global-setup.ts downgrades a seed failure to a
 * console warning.
 *
 * These tests assert the VALUES that reach the mapper, not the command's exit
 * code — an exit code of 0 is also what "already present, skipping" returns, so
 * it is not evidence that anything was written.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Command
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/unify-apps-with-app-type/specs/unified-app-model/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Command;

use OCA\Buildiq\Command\SeedHelloWorldFixture;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use OCP\AppFramework\Db\DoesNotExistException;
use Symfony\Component\Console\Tester\CommandTester;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;

/**
 * Tests for the SeedHelloWorldFixture occ command.
 */
class SeedHelloWorldFixtureTest extends TestCase {
	/**
	 * Mock OR object service.
	 *
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface&MockObject $objectService;

	/**
	 * Every saveObject() call the command made, in order.
	 *
	 * Each entry is `['data' => array, 'schema' => string, 'uuid' => ?string]`.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $saved = [];

	/**
	 * Every createFromArray() payload the register mapper received.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $createdRegisters = [];

	/**
	 * The schema lists handed to update(), one entry per call.
	 *
	 * @var array<int, array<int, mixed>>
	 */
	private array $updatedSchemaLists = [];

	/**
	 * The command under test, wired to the mocks.
	 *
	 * @var SeedHelloWorldFixture
	 */
	private SeedHelloWorldFixture $command;

	/**
	 * Wire the command so only the HYBRID branch runs.
	 *
	 * `applicationExists()` is made to answer true (the hello-world virtual app
	 * is already there) so `execute()` short-circuits straight to
	 * `seedHybridExample()`, and `hybridExists()` answers false so the hybrid is
	 * actually written. The two are distinguished by their query: only the
	 * hybrid probe carries an `appType` filter.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->wire(helloWorldAlreadyPresent: true);
	}//end setUp()

	/**
	 * Build the command against mocks, choosing which branch of `execute()`
	 * runs.
	 *
	 * @param bool $helloWorldAlreadyPresent When true the hello-world probes
	 *                                       answer "present", so `execute()`
	 *                                       short-circuits to the hybrid path.
	 *
	 * @param array<int, mixed>|null $versionRegisterSchemas Schema ids the
	 *                                       `openbuild-hello-world` register
	 *                                       lists, or null when that register
	 *                                       does not exist.
	 *
	 * @return void
	 */
	private function wire(bool $helloWorldAlreadyPresent, ?array $versionRegisterSchemas = null): void {
		$this->saved = [];
		$this->createdRegisters = [];
		$this->updatedSchemaLists = [];
		$this->objectService = $this->createMock(ObjectServiceInterface::class);
		$registerMapper = $this->createMock(RegisterMapper::class);
		$schemaMapper = $this->createMock(SchemaMapper::class);

		$register = $this->createMock(Register::class);
		$register->method('getId')->willReturn(1);

		// The per-version register: a real list the command can read and
		// extend, so the test sees the list it actually wrote.
		$versionSchemas = ($versionRegisterSchemas ?? []);
		$versionRegister = $this->createMock(Register::class);
		$versionRegister->method('getSchemas')->willReturnCallback(
			static function () use (&$versionSchemas): array {
				return $versionSchemas;
			}
		);
		$versionRegister->method('setSchemas')->willReturnCallback(
			static function ($schemas) use (&$versionSchemas, $versionRegister) {
				$versionSchemas = $schemas;
				return $versionRegister;
			}
		);

		$versionRegisterExists = ($versionRegisterSchemas !== null);
		$registerMapper->method('find')->willReturnCallback(
			static function (string|int $id) use ($register, $versionRegister, $versionRegisterExists) {
				if ($id === 'openbuild-hello-world') {
					if ($versionRegisterExists === false) {
						throw new DoesNotExistException('no register');
					}

					return $versionRegister;
				}

				return $register;
			}
		);
		$registerMapper->method('createFromArray')->willReturnCallback(
			function (array $object) use ($versionRegister) {
				$this->createdRegisters[] = $object;
				return $versionRegister;
			}
		);
		$registerMapper->method('update')->willReturnCallback(
			function ($entity) use (&$versionSchemas) {
				$this->updatedSchemaLists[] = $versionSchemas;
				return $entity;
			}
		);

		$schema = $this->createMock(Schema::class);
		$schema->method('getId')->willReturn(2);
		$schemaMapper->method('find')->willReturn($schema);

		$this->objectService->method('searchObjects')->willReturnCallback(
			static function (array $query = []) use ($helloWorldAlreadyPresent) {
				// The hybrid probe — nothing seeded yet.
				if (isset($query['appType']) === true) {
					return [];
				}

				// The hello-world virtual app / route probes.
				if ($helloWorldAlreadyPresent === true) {
					return [['uuid' => 'existing-hello-world']];
				}

				return [];
			}
		);

		$this->objectService->method('saveObject')->willReturnCallback(
			function (array|ObjectEntity $object, ObjectSaveOptions $options = new ObjectSaveOptions()): ObjectEntity {
				$extend = $options->extend ?? [];
				$register = $options->target->register;
				$schema = $options->target->schema;
				$uuid = $options->uuid;
				// The identifier the store hands back: the caller-supplied one
				// when the caller minted it, otherwise a deterministic stand-in
				// so a test can name it.
				$returned = ($uuid ?? 'store-minted-' . (count($this->saved) + 1));

				$this->saved[] = [
					'data' => $object,
					'schema' => $schema,
					'uuid' => $uuid,
					'returned' => $returned,
				];

				$entity = $this->createMock(ObjectEntity::class);
				$entity->method('getUuid')->willReturn($returned);

				return $entity;
			}
		);

		$this->command = new SeedHelloWorldFixture(
			$this->objectService,
			$registerMapper,
			$schemaMapper,
		);
	}//end wire()

	/**
	 * The LAST write to the hello-world Application still carries its
	 * permissions block.
	 *
	 * This is the field-preservation assertion, and it is the whole point of the
	 * test. OR's `saveObject()` update path is PUT-semantic —
	 * `fillMissingSchemaPropertiesWithNull()` nulls every schema property the
	 * payload omits — so the write whose only intent is to attach
	 * `productionVersion` will silently wipe `permissions` unless it repeats it.
	 *
	 * An empty permissions block denies everyone (`allowAdminBypass` is false),
	 * which is indistinguishable, from a spec's side, from the product refusing
	 * an owner: the manifest editor renders `readonly`, the owner-only Settings
	 * entry is absent, and the copilot execute endpoint answers 403. Asserting
	 * only the field the write MEANT to change would pass on the broken code.
	 *
	 * @return void
	 */
	public function testThePointerUpdateDoesNotWipeTheApplicationPermissions(): void {
		$this->wire(helloWorldAlreadyPresent: false);

		$tester = new CommandTester($this->command);
		$this->assertSame(Command::SUCCESS, $tester->execute([]));

		$applicationWrites = array_values(
			array_filter(
				$this->saved,
				static fn (array $call): bool => $call['schema'] === 'built-app'
					&& ($call['data']['slug'] ?? null) === 'hello-world'
			)
		);

		$this->assertGreaterThanOrEqual(
			2,
			count($applicationWrites),
			'the fixture writes the Application, then updates it with the production pointer'
		);

		$last = end($applicationWrites)['data'];

		$this->assertSame(
			['user:admin'],
			$last['permissions']['owners'] ?? null,
			'the production-pointer write must carry the permissions block forward — '
			. 'OR nulls every schema property a partial update omits, and an empty '
			. 'permissions block denies everyone'
		);
		$this->assertArrayHasKey(
			'productionVersion',
			$last,
			'the update this test guards is the one that attaches the production pointer'
		);
	}//end testThePointerUpdateDoesNotWipeTheApplicationPermissions()

	/**
	 * The hybrid app is written as ONE create, and its production pointer and
	 * description are both part of it.
	 *
	 * The create/create/update shape this replaced sent `description` and
	 * `productionVersion` in an UPDATE, which is the only event
	 * HybridMetadataLockListener fires on. Asserting on the number of
	 * Application writes and on `uuid` being non-null is what distinguishes a
	 * create from an update here — `saveObject()` resolves a `uuid:` naming a
	 * non-existent object to a create, so a single Application write with a
	 * uuid is a create by construction.
	 *
	 * @return void
	 */
	public function testHybridAppIsWrittenAsASingleCreateCarryingItsProductionPointer(): void {
		$tester = new CommandTester($this->command);
		$this->assertSame(Command::SUCCESS, $tester->execute([]));

		$applicationWrites = array_values(
			array_filter(
				$this->saved,
				static fn (array $call): bool => $call['schema'] === 'built-app'
			)
		);
		$versionWrites = array_values(
			array_filter(
				$this->saved,
				static fn (array $call): bool => $call['schema'] === 'applicationVersion'
			)
		);

		$this->assertCount(
			1,
			$applicationWrites,
			'the hybrid Application must be written exactly once — a second write '
			. 'is an UPDATE, and an update is what HybridMetadataLockListener rejects'
		);
		$this->assertCount(1, $versionWrites, 'exactly one delta ApplicationVersion is seeded');

		$application = $applicationWrites[0]['data'];
		$version = $versionWrites[0]['data'];

		$this->assertSame('hybrid', $application['appType']);
		$this->assertSame('opencatalogi', $application['slug']);
		$this->assertArrayHasKey(
			'description',
			$application,
			'description belongs in the create, not in a follow-up update'
		);
		$this->assertSame(
			$versionWrites[0]['returned'],
			$application['productionVersion'],
			'the Application must point at the delta version that was just created'
		);
	}//end testHybridAppIsWrittenAsASingleCreateCarryingItsProductionPointer()

	/**
	 * The hybrid example's delta version is published, layers over the fleet app
	 * it customizes and carries the one-page delta.
	 *
	 * @return void
	 */
	public function testTheHybridVersionIsAPublishedDeltaOverTheFleetApp(): void {
		$tester = new CommandTester($this->command);
		$this->assertSame(Command::SUCCESS, $tester->execute([]));

		$writes = array_values(array_filter($this->saved, static fn (array $call): bool => $call['schema'] === 'applicationVersion'));
		$applications = array_values(array_filter($this->saved, static fn (array $call): bool => $call['schema'] === 'built-app'));
		$version = $writes[0]['data'];
		$baseRef = ['kind' => 'fleet-app', 'id' => 'opencatalogi'];

		$this->assertSame('published', $version['status']);
		$this->assertSame($baseRef, $version['baseRef']);
		$this->assertSame($baseRef, $applications[0]['data']['baseRef']);
		$this->assertSame(['pages' => ['Publications' => ['title' => 'Open Data']]], $version['manifestDelta']);

	}//end testTheHybridVersionIsAPublishedDeltaOverTheFleetApp()

	/**
	 * The forward reference between the two writes is consistent, and the
	 * Application UUID is a real RFC-4122 v4.
	 *
	 * The version is written BEFORE the Application exists and names it by UUID,
	 * so a malformed or non-matching identifier would leave the delta version
	 * pointing at nothing — a shape that reads, from the outside, exactly like a
	 * hybrid app with no delta at all.
	 *
	 * @return void
	 */
	public function testTheMintedApplicationUuidIsAValidV4AndIsWhatTheVersionPointsAt(): void {
		$tester = new CommandTester($this->command);
		$tester->execute([]);

		$applicationWrites = array_values(
			array_filter(
				$this->saved,
				static fn (array $call): bool => $call['schema'] === 'built-app'
			)
		);
		$versionWrites = array_values(
			array_filter(
				$this->saved,
				static fn (array $call): bool => $call['schema'] === 'applicationVersion'
			)
		);

		$applicationUuid = $applicationWrites[0]['uuid'];

		$this->assertMatchesRegularExpression(
			'/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
			(string)$applicationUuid,
			'the minted identifier must be a canonical UUIDv4 — variant and version nibbles included'
		);
		$this->assertSame(
			$applicationUuid,
			$versionWrites[0]['data']['application'],
			'the delta version must name the same Application the create writes'
		);
	}//end testTheMintedApplicationUuidIsAValidV4AndIsWhatTheVersionPointsAt()

	/**
	 * Two runs mint two different identifiers.
	 *
	 * A constant would make the seeder non-idempotent in the worst way: the
	 * second run's version would attach to the first run's Application.
	 *
	 * @return void
	 */
	public function testEachRunMintsADistinctApplicationUuid(): void {
		(new CommandTester($this->command))->execute([]);
		$first = $this->saved;

		$this->saved = [];
		(new CommandTester($this->command))->execute([]);

		$firstUuid = array_values(
			array_filter($first, static fn (array $c): bool => $c['schema'] === 'built-app')
		)[0]['uuid'];
		$secondUuid = array_values(
			array_filter($this->saved, static fn (array $c): bool => $c['schema'] === 'built-app')
		)[0]['uuid'];

		$this->assertNotSame($firstUuid, $secondUuid);
	}//end testEachRunMintsADistinctApplicationUuid()
	/**
	 * A fresh seed creates the register its version names, and lists the
	 * hello-message schema in it.
	 *
	 * Before this, the version pointed at `openbuild-hello-world` and nothing
	 * created it, so the Schemas page for Hello World asked OpenRegister for a
	 * register that did not exist and showed nothing.
	 *
	 * @return void
	 */
	public function testAFreshSeedCreatesTheVersionRegisterWithTheMessageSchema(): void {
		$this->wire(helloWorldAlreadyPresent: false, versionRegisterSchemas: null);

		$tester = new CommandTester($this->command);
		$this->assertSame(Command::SUCCESS, $tester->execute([]));

		$this->assertCount(1, $this->createdRegisters, 'exactly one register is created');
		$this->assertSame('openbuild-hello-world', $this->createdRegisters[0]['slug']);

		$version = array_values(
			array_filter(
				$this->saved,
				static fn (array $call): bool => $call['schema'] === 'applicationVersion'
					&& ($call['data']['application'] ?? null) !== null
					&& ($call['data']['slug'] ?? null) === 'production'
					&& isset($call['data']['baseRef']) === false
			)
		)[0]['data'];
		$this->assertSame(
			$this->createdRegisters[0]['slug'],
			$version['register'],
			'the register created is the one the version names'
		);

		// The schema mapper answers id 2 for every slug in this wiring.
		$this->assertSame([[2]], $this->updatedSchemaLists, 'the hello-message schema is listed in the new register');
	}//end testAFreshSeedCreatesTheVersionRegisterWithTheMessageSchema()

	/**
	 * An install that already has Hello World but no register gets one when
	 * the seed runs again. That is how the dev instance, seeded before this
	 * step existed, is repaired.
	 *
	 * @return void
	 */
	public function testReRunningOnAnExistingAppCreatesTheMissingRegister(): void {
		$this->wire(helloWorldAlreadyPresent: true, versionRegisterSchemas: null);

		$tester = new CommandTester($this->command);
		$this->assertSame(Command::SUCCESS, $tester->execute([]));

		$this->assertCount(1, $this->createdRegisters);
		$this->assertSame('openbuild-hello-world', $this->createdRegisters[0]['slug']);
		$this->assertSame([[2]], $this->updatedSchemaLists);
	}//end testReRunningOnAnExistingAppCreatesTheMissingRegister()

	/**
	 * A register that already lists the schema is left alone: no create, no
	 * update.
	 *
	 * @return void
	 */
	public function testAnExistingRegisterListingTheSchemaIsLeftAlone(): void {
		$this->wire(helloWorldAlreadyPresent: true, versionRegisterSchemas: ['2']);

		$tester = new CommandTester($this->command);
		$this->assertSame(Command::SUCCESS, $tester->execute([]));

		$this->assertSame([], $this->createdRegisters);
		$this->assertSame([], $this->updatedSchemaLists);
	}//end testAnExistingRegisterListingTheSchemaIsLeftAlone()

	/**
	 * An existing register that lacks the schema gets it added, and keeps
	 * whatever it listed before.
	 *
	 * @return void
	 */
	public function testAnExistingRegisterWithoutTheSchemaGetsItAdded(): void {
		$this->wire(helloWorldAlreadyPresent: true, versionRegisterSchemas: [7]);

		(new CommandTester($this->command))->execute([]);

		$this->assertSame([], $this->createdRegisters);
		$this->assertSame([[7, 2]], $this->updatedSchemaLists);
	}//end testAnExistingRegisterWithoutTheSchemaGetsItAdded()

	/**
	 * The Hello World card shows the Application description, so it reads as
	 * text for a user, not as a note about the test harness.
	 *
	 * @return void
	 */
	public function testTheApplicationDescriptionIsUserFacingText(): void {
		$this->wire(helloWorldAlreadyPresent: false);

		(new CommandTester($this->command))->execute([]);

		$descriptions = array_map(
			static fn (array $call): string => (string)($call['data']['description'] ?? ''),
			array_filter(
				$this->saved,
				static fn (array $call): bool => $call['schema'] === 'built-app'
					&& ($call['data']['slug'] ?? null) === 'hello-world'
			)
		);

		$this->assertNotEmpty($descriptions);
		foreach ($descriptions as $description) {
			$this->assertStringNotContainsStringIgnoringCase('e2e', $description);
			$this->assertStringNotContainsStringIgnoringCase('fixture', $description);
			$this->assertStringNotContainsString('—', $description);
		}
	}//end testTheApplicationDescriptionIsUserFacingText()
}//end class
