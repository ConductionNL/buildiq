<?php

/**
 * Unit tests for ApplicationVersionService.
 *
 * Covers spec REQ-OBV-102 (initial semver), REQ-OBV-103 (manifest-hash
 * auto-bump), REQ-OBV-104 (promotesTo cycle prevention), REQ-OBV-105
 * (productionVersion back-reference guard), and REQ-OBV-108 (strategy-aware
 * deletion).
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

use OCA\Buildiq\Exception\ReleaseTestsFailedException;
use OCA\Buildiq\Service\ApplicationVersionService;
use OCA\Buildiq\Service\ReleaseTestGate;
use OCA\Buildiq\Support\ReleaseOverride;
use OCA\Buildiq\Support\ReleaseRequest;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Service\RegisterService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use OCA\Buildiq\Tests\Support\LegacyObjectArgs;

/**
 * Tests for ApplicationVersionService.
 */
class ApplicationVersionServiceTest extends TestCase {
	/**
	 * Mock logger.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * Mock object service.
	 *
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface&MockObject $objectService;

	/**
	 * Mock register service.
	 *
	 * @var RegisterService&MockObject
	 */
	private RegisterService&MockObject $registerService;

	/**
	 * Mock register mapper.
	 *
	 * @var RegisterMapper&MockObject
	 */
	private RegisterMapper&MockObject $registerMapper;

	/**
	 * Mock test gate (lifecycle-release-test-gate).
	 *
	 * @var ReleaseTestGate&MockObject
	 */
	private ReleaseTestGate&MockObject $testGate;

	/**
	 * Service under test.
	 */
	private ApplicationVersionService $service;

	/**
	 * Set up shared mocks + the SUT.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->logger = $this->createMock(LoggerInterface::class);
		$this->objectService = $this->createMock(ObjectServiceInterface::class);
		$this->registerService = $this->createMock(RegisterService::class);
		$this->registerMapper = $this->createMock(RegisterMapper::class);
		$this->testGate = $this->createMock(ReleaseTestGate::class);

		$this->service = new ApplicationVersionService(
			logger: $this->logger,
			objectService: $this->objectService,
			registerService: $this->registerService,
			registerMapper: $this->registerMapper,
			automationCompiler: $this->createMock(\OCA\Buildiq\Service\AutomationCompilerService::class),
			testGate: $this->testGate,
		);
	}//end setUp()

	/**
	 * Canonicalisation must be deterministic: identical semantic content
	 * encoded with re-ordered keys produces the same canonical string.
	 *
	 * @return void
	 */
	public function testCanonicaliseManifestIsKeyOrderIndependent(): void {
		$manifest1 = ['version' => '1.0.0', 'menu' => [], 'pages' => [['type' => 'index', 'id' => 'Home']]];
		$manifest2 = ['pages' => [['id' => 'Home', 'type' => 'index']], 'menu' => [], 'version' => '1.0.0'];

		self::assertSame(
			$this->service->canonicaliseManifest(manifest: $manifest1),
			$this->service->canonicaliseManifest(manifest: $manifest2)
		);
	}//end testCanonicaliseManifestIsKeyOrderIndependent()

	/**
	 * SHA-256 hash is stable across runs and unique per content.
	 *
	 * @return void
	 */
	public function testHashManifestIsStableAndDistinct(): void {
		$hashA = $this->service->hashManifest(manifest: ['version' => '1.0.0']);
		$hashB = $this->service->hashManifest(manifest: ['version' => '2.0.0']);

		self::assertSame($hashA, $this->service->hashManifest(manifest: ['version' => '1.0.0']));
		self::assertNotSame($hashA, $hashB);
		self::assertSame(64, strlen($hashA));
	}//end testHashManifestIsStableAndDistinct()

	/**
	 * Patch bump arithmetic, including suffix stripping and error path.
	 *
	 * @return void
	 */
	public function testBumpPatchHappyPathsAndError(): void {
		self::assertSame('0.1.1', $this->service->bumpPatch(semver: '0.1.0'));
		self::assertSame('2.5.8', $this->service->bumpPatch(semver: '2.5.7'));
		self::assertSame('1.0.1', $this->service->bumpPatch(semver: '1.0.0-beta.5+build.7'));

		$this->expectException(RuntimeException::class);
		$this->service->bumpPatch(semver: 'not-a-semver');
	}//end testBumpPatchHappyPathsAndError()

	/**
	 * onSave on a CREATE defaults semver to 0.1.0 and stamps manifestHash.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-versions/spec.md#scenario-fresh-applicationversion-defaults-to-010
	 * @spec openspec/specs/application-versions/spec.md#scenario-create-returns-201-with-auto-defaulted-semver
	 */
	public function testOnSaveCreateDefaultsSemverAndStampsHash(): void {
		$next = ['manifest' => ['version' => '1.0.0', 'menu' => [], 'pages' => []]];

		$result = $this->service->onSave(current: null, next: $next);

		self::assertSame('0.1.0', $result['semver']);
		self::assertArrayHasKey('manifestHash', $result);
		self::assertSame(64, strlen($result['manifestHash']));
	}//end testOnSaveCreateDefaultsSemverAndStampsHash()

	/**
	 * A semver supplied at creation is kept: the default never overrides it.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-versions/spec.md#scenario-explicit-semver-at-creation-is-honoured
	 */
	public function testOnSaveCreateKeepsAnExplicitSemver(): void {
		$next = ['semver' => '2.5.0', 'manifest' => ['version' => '1.0.0', 'menu' => [], 'pages' => []]];

		$result = $this->service->onSave(current: null, next: $next);

		self::assertSame('2.5.0', $result['semver']);
	}//end testOnSaveCreateKeepsAnExplicitSemver()

	/**
	 * Metadata-only edit leaves semver + manifestHash untouched.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-versions/spec.md#scenario-metadata-only-change-does-not-bump
	 */
	public function testOnSaveMetadataOnlyEditDoesNotBump(): void {
		$manifest = ['version' => '1.0.0', 'menu' => [], 'pages' => []];
		$hash = $this->service->hashManifest(manifest: $manifest);

		$current = ['semver' => '0.2.3', 'manifestHash' => $hash, 'manifest' => $manifest];
		$next = ['semver' => '0.2.3', 'manifest' => $manifest, 'name' => 'New display name'];

		$result = $this->service->onSave(current: $current, next: $next);

		self::assertSame('0.2.3', $result['semver']);
		self::assertSame($hash, $result['manifestHash']);
	}//end testOnSaveMetadataOnlyEditDoesNotBump()

	/**
	 * A save that only sets the GitHub provenance fields keeps them and leaves
	 * the semver where it was: provenance is metadata, not a manifest change.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-versions/spec.md#scenario-saving-provenance-fields-round-trips-without-bumping-semver
	 */
	public function testOnSaveProvenanceOnlyEditKeepsSemver(): void {
		$manifest = ['version' => '1.0.0', 'menu' => [], 'pages' => [['id' => 'Home', 'type' => 'index']]];
		$hash = $this->service->hashManifest(manifest: $manifest);

		$current = ['semver' => '0.3.0', 'manifestHash' => $hash, 'manifest' => $manifest];
		$next = [
			'semver' => '0.3.0',
			'manifest' => $manifest,
			'commitSha' => '9f2c1e7a4b3d5f6e8a0b1c2d3e4f5a6b7c8d9e0f',
			'sourceRef' => 'refs/heads/main',
		];

		$result = $this->service->onSave(current: $current, next: $next);

		self::assertSame('0.3.0', $result['semver']);
		self::assertSame($hash, $result['manifestHash']);
		self::assertSame('9f2c1e7a4b3d5f6e8a0b1c2d3e4f5a6b7c8d9e0f', $result['commitSha']);
		self::assertSame('refs/heads/main', $result['sourceRef']);
	}//end testOnSaveProvenanceOnlyEditKeepsSemver()

	/**
	 * Manifest content change patch-bumps semver.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-versions/spec.md#scenario-manifest-content-change-bumps-patch
	 */
	public function testOnSaveManifestChangeBumpsPatch(): void {
		$oldManifest = ['version' => '1.0.0', 'menu' => [], 'pages' => []];
		$newManifest = ['version' => '1.0.0', 'menu' => [], 'pages' => [['id' => 'Home', 'type' => 'index']]];
		$oldHash = $this->service->hashManifest(manifest: $oldManifest);

		$current = ['semver' => '0.1.5', 'manifestHash' => $oldHash, 'manifest' => $oldManifest];
		$next = ['semver' => '0.1.5', 'manifest' => $newManifest];

		$result = $this->service->onSave(current: $current, next: $next);

		self::assertSame('0.1.6', $result['semver']);
		self::assertNotSame($oldHash, $result['manifestHash']);
		self::assertSame($this->service->hashManifest(manifest: $newManifest), $result['manifestHash']);
	}//end testOnSaveManifestChangeBumpsPatch()

	/**
	 * A manifest saved with its keys in another order hashes the same, so the
	 * semver stays where it was.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-versions/spec.md#scenario-whitespace-only-manifest-change-does-not-bump
	 */
	public function testOnSaveReorderedManifestDoesNotBump(): void {
		$stored = ['version' => '1.0.0', 'menu' => [['id' => 'm', 'label' => 'Home']], 'pages' => [['id' => 'Home', 'type' => 'index']]];
		$reordered = ['pages' => [['type' => 'index', 'id' => 'Home']], 'menu' => [['label' => 'Home', 'id' => 'm']], 'version' => '1.0.0'];
		$current = ['semver' => '0.1.5', 'manifestHash' => $this->service->hashManifest(manifest: $stored), 'manifest' => $stored];

		$result = $this->service->onSave(current: $current, next: ['semver' => '0.1.5', 'manifest' => $reordered]);

		self::assertSame('0.1.5', $result['semver']);
		self::assertSame($current['manifestHash'], $result['manifestHash']);
	}//end testOnSaveReorderedManifestDoesNotBump()

	/**
	 * Cycle guard rejects an explicit self-loop.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-versions/spec.md#scenario-self-loop-is-rejected
	 */
	public function testGuardNoCycleRejectsSelfLoop(): void {
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessageMatches('/promotesTo/');
		$this->service->guardNoCycle(currentUuid: 'uuid-a', proposedTargetUuid: 'uuid-a');
	}//end testGuardNoCycleRejectsSelfLoop()

	/**
	 * Cycle guard rejects a self-loop written in another case or form of the same uuid.
	 *
	 * @return void
	 */
	public function testGuardNoCycleRejectsASelfLoopInAnotherForm(): void {
		$uuid = '0b7d1f2e-4a5c-4e8f-9a1b-2c3d4e5f6a7b';
		foreach (['0B7D1F2E-4A5C-4E8F-9A1B-2C3D4E5F6A7B', '0b7d1f2e4a5c4e8f9a1b2c3d4e5f6a7b', 'urn:uuid:' . $uuid, '{' . $uuid . '}'] as $variant) {
			try {
				$this->service->guardNoCycle(currentUuid: $uuid, proposedTargetUuid: $variant);
				self::fail($variant . ' must be refused as a self-loop');
			} catch (RuntimeException $e) {
				self::assertStringContainsString('cannot promote to itself', $e->getMessage());
			}
		}
	}//end testGuardNoCycleRejectsASelfLoopInAnotherForm()

	/**
	 * Cycle guard catches an indirect cycle that comes back in another case.
	 *
	 * @return void
	 */
	public function testGuardNoCycleDetectsAnIndirectCycleInAnotherCase(): void {
		$aEntity = $this->mockVersion(promotesTo: 'UUID-C');
		$this->objectService->method('find')
			->willReturnCallback(static fn (string|int $id): ?ObjectEntity => $id === 'uuid-a' ? $aEntity : null);

		$this->expectException(RuntimeException::class);
		$this->service->guardNoCycle(currentUuid: 'uuid-c', proposedTargetUuid: 'uuid-a');
	}//end testGuardNoCycleDetectsAnIndirectCycleInAnotherCase()

	/**
	 * Cycle guard accepts a null target (terminal version).
	 *
	 * @return void
	 */
	public function testGuardNoCycleAcceptsNullTarget(): void {
		$this->service->guardNoCycle(currentUuid: 'uuid-a', proposedTargetUuid: null);
		// No throw — test passes if we reach this point.
		self::assertTrue(true);
	}//end testGuardNoCycleAcceptsNullTarget()

	/**
	 * Cycle guard catches an indirect cycle via promotesTo chain.
	 *
	 * Chain: A → B → C; saving C with promotesTo=A would close the loop.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-versions/spec.md#scenario-indirect-cycle-is-rejected
	 */
	public function testGuardNoCycleDetectsIndirectCycle(): void {
		// C.promotesTo = A. Walk: A → A.promotesTo (B), B → B.promotesTo (C).
		// Once cursor lands on C (== currentUuid), the guard throws.
		$aEntity = $this->mockVersion(promotesTo: 'uuid-b');
		$bEntity = $this->mockVersion(promotesTo: 'uuid-c');

		$this->objectService->method('find')
			->willReturnCallback(static function (string|int $id) use ($aEntity, $bEntity): ?ObjectEntity {
				return match ($id) {
					'uuid-a' => $aEntity,
					'uuid-b' => $bEntity,
					default => null,
				};
			});

		$this->expectException(RuntimeException::class);
		$this->service->guardNoCycle(currentUuid: 'uuid-c', proposedTargetUuid: 'uuid-a');
	}//end testGuardNoCycleDetectsIndirectCycle()

	/**
	 * Cycle guard accepts a valid linear chain extension.
	 *
	 * Chain: A → B; saving B.promotesTo = C (which has no promotesTo) is fine.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-versions/spec.md#scenario-valid-linear-extension-succeeds
	 */
	public function testGuardNoCycleAcceptsLinearExtension(): void {
		$cEntity = $this->mockVersion(promotesTo: null);

		$this->objectService->method('find')
			->willReturnCallback(static fn (string|int $id): ?ObjectEntity => $id === 'uuid-c' ? $cEntity : null);

		$this->service->guardNoCycle(currentUuid: 'uuid-b', proposedTargetUuid: 'uuid-c');
		self::assertTrue(true);
	}//end testGuardNoCycleAcceptsLinearExtension()

	/**
	 * productionVersion guard rejects a foreign ApplicationVersion.
	 *
	 * @return void
	 */
	public function testGuardProductionVersionOwnershipRejectsForeignVersion(): void {
		$foreignVersion = $this->mockVersion(application: 'uuid-other-app');
		$this->objectService->method('find')->willReturn($foreignVersion);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessageMatches('/back-reference mismatch/');
		$this->service->guardProductionVersionOwnership(
			applicationUuid: 'uuid-this-app',
			proposedVersionUuid: 'uuid-v'
		);
	}//end testGuardProductionVersionOwnershipRejectsForeignVersion()

	/**
	 * productionVersion guard accepts a back-referencing version.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-versions/spec.md#scenario-setting-productionversion-to-a-valid-version-succeeds
	 */
	public function testGuardProductionVersionOwnershipAcceptsValidVersion(): void {
		$validVersion = $this->mockVersion(application: 'uuid-this-app');
		$this->objectService->method('find')->willReturn($validVersion);

		$this->service->guardProductionVersionOwnership(
			applicationUuid: 'uuid-this-app',
			proposedVersionUuid: 'uuid-v'
		);
		self::assertTrue(true);
	}//end testGuardProductionVersionOwnershipAcceptsValidVersion()

	/**
	 * deleteVersion(unknown strategy) throws (controller maps to 400).
	 *
	 * @return void
	 */
	public function testDeleteVersionRejectsUnknownStrategy(): void {
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessageMatches('/Unknown deletion strategy/');
		$this->service->deleteVersion(versionUuid: 'uuid-v', strategy: 'bogus');
	}//end testDeleteVersionRejectsUnknownStrategy()

	/**
	 * deleteVersion refuses to delete an Application's production version.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-versions/spec.md#scenario-deleting-the-production-version-is-rejected
	 */
	public function testDeleteVersionRefusesProductionVersion(): void {
		$version = $this->mockVersion(application: 'uuid-app', register: 'openbuild-foo-prod', uuid: 'uuid-v');
		$application = $this->mockApplication(productionVersion: 'uuid-v');

		$this->objectService->method('find')
			->willReturnCallback(static function (string|int $id) use ($version, $application): ?ObjectEntity {
				return match ($id) {
					'uuid-v' => $version,
					'uuid-app' => $application,
					default => null,
				};
			});

		$this->registerService->expects(self::never())->method('delete');
		$this->registerMapper->expects(self::never())->method('update');
		$this->objectService->expects(self::never())->method('deleteObject');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessageMatches('/production version/');
		$this->service->deleteVersion(
			versionUuid: 'uuid-v',
			strategy: ApplicationVersionService::STRATEGY_DELETE_NOW
		);
	}//end testDeleteVersionRefusesProductionVersion()

	/**
	 * delete-now drops the per-version register via RegisterService.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-versions/spec.md#scenario-delete-now-drops-the-register-and-the-version-row
	 * @spec openspec/specs/application-versions/spec.md#scenario-delete-now-on-a-version-with-its-own-register-still-drops-it
	 */
	public function testDeleteVersionDeleteNowDropsRegister(): void {
		$version = $this->mockVersion(application: 'uuid-app', register: 'openbuild-foo-staging', uuid: 'uuid-v');
		$application = $this->mockApplication(productionVersion: 'uuid-prod');

		$this->objectService->method('find')
			->willReturnCallback(static function (string|int $id) use ($version, $application): ?ObjectEntity {
				return match ($id) {
					'uuid-v' => $version,
					'uuid-app' => $application,
					default => null,
				};
			});

		$register = $this->getMockBuilder(Register::class)
			->disableOriginalConstructor()
			->getMock();
		$this->registerMapper->method('find')->with('openbuild-foo-staging')->willReturn($register);

		$this->registerService->expects(self::once())->method('delete')->with($register);
		$this->objectService->expects(self::once())->method('deleteObject')->with(...LegacyObjectArgs::with(method: 'deleteObject', expected: [
				'uuid' => 'uuid-v',
			]));

		$this->service->deleteVersion(
			versionUuid: 'uuid-v',
			strategy: ApplicationVersionService::STRATEGY_DELETE_NOW
		);
	}//end testDeleteVersionDeleteNowDropsRegister()

	/**
	 * keep-register leaves the register untouched (no delete call).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-versions/spec.md#scenario-keep-register-drops-only-the-version-row
	 */
	public function testDeleteVersionKeepRegisterDoesNotDropRegister(): void {
		$version = $this->mockVersion(application: 'uuid-app', register: 'openbuild-foo-staging', uuid: 'uuid-v');
		$application = $this->mockApplication(productionVersion: 'uuid-prod');

		$this->objectService->method('find')
			->willReturnCallback(static function (string|int $id) use ($version, $application): ?ObjectEntity {
				return match ($id) {
					'uuid-v' => $version,
					'uuid-app' => $application,
					default => null,
				};
			});

		$this->registerService->expects(self::never())->method('delete');
		$this->objectService->expects(self::once())->method('deleteObject')->with(...LegacyObjectArgs::with(method: 'deleteObject', expected: [
				'uuid' => 'uuid-v',
			]));

		$this->service->deleteVersion(
			versionUuid: 'uuid-v',
			strategy: ApplicationVersionService::STRATEGY_KEEP_REGISTER
		);
	}//end testDeleteVersionKeepRegisterDoesNotDropRegister()

	/**
	 * orphan-grace stamps `orphanedAt` into the register's configuration and keeps the register.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-versions/spec.md#scenario-orphan-grace-flags-the-register-and-drops-the-version-row
	 */
	public function testDeleteVersionOrphanGraceStampsRegisterConfiguration(): void {
		$version = $this->mockVersion(application: 'uuid-app', register: 'openbuild-foo-staging', uuid: 'uuid-v');
		$application = $this->mockApplication(productionVersion: 'uuid-prod');

		$this->objectService->method('find')
			->willReturnCallback(static function (string|int $id) use ($version, $application): ?ObjectEntity {
				return match ($id) {
					'uuid-v' => $version,
					'uuid-app' => $application,
					default => null,
				};
			});

		$register = new Register();
		$register->setConfiguration(['schemas' => ['7' => ['magicMapping' => true]]]);
		$this->registerMapper->method('find')->with('openbuild-foo-staging')->willReturn($register);
		$this->registerMapper->expects(self::once())->method('update')->with($register);
		$this->registerService->expects(self::never())->method('delete');
		$this->objectService->expects(self::once())->method('deleteObject')->with(...LegacyObjectArgs::with(method: 'deleteObject', expected: [
				'uuid' => 'uuid-v',
			]));

		$this->service->deleteVersion(
			versionUuid: 'uuid-v',
			strategy: ApplicationVersionService::STRATEGY_ORPHAN_GRACE
		);

		$configuration = $register->getConfiguration();
		self::assertSame(expected: ['7' => ['magicMapping' => true]], actual: $configuration['schemas']);
		self::assertMatchesRegularExpression(pattern: '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', string: (string)($configuration['orphanedAt'] ?? ''));
	}//end testDeleteVersionOrphanGraceStampsRegisterConfiguration()

	/**
	 * release() publishes the chosen version, moves the production pointer, and
	 * archives the previous production (REQ-OBV-110): three saves, correct result.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-versions/spec.md#scenario-owner-releases-a-draft-to-production
	 */
	public function testReleaseVersionPublishesPointsAndArchivesPrevious(): void {
		$newVersion = $this->mockVersion(application: 'uuid-app', register: 'openbuild-foo-prod', uuid: 'uuid-new');
		$oldVersion = $this->mockVersion(application: 'uuid-app', register: 'openbuild-foo-prod', uuid: 'uuid-old', status: 'published');
		$application = $this->mockApplication(productionVersion: 'uuid-old');

		$this->objectService->method('find')
			->willReturnCallback(
				static function (string|int $id) use ($newVersion, $oldVersion, $application): ?ObjectEntity {
					return match ($id) {
						'uuid-new' => $newVersion,
						'uuid-old' => $oldVersion,
						'uuid-app' => $application,
						default => null,
					};
				}
			);

		// Exactly three saves: publish chosen + move pointer + archive previous.
		$this->objectService->expects(self::exactly(3))->method('saveObject')
			->willReturn($this->createMock(ObjectEntity::class));

		$result = $this->service->releaseVersion(applicationUuid: 'uuid-app', versionUuid: 'uuid-new');

		self::assertSame('uuid-new', $result['productionVersion']);
		self::assertSame('uuid-new', $result['published']);
		self::assertSame('uuid-old', $result['archived']);
	}//end testReleaseVersionPublishesPointsAndArchivesPrevious()

	/**
	 * release() stamps publishedAt, publishedBy and trimmed notes on the version
	 * it publishes, so the version-history panel can show them (REQ-OBR-008a).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/openbuild-runtime/spec.md#scenario-history-panel-renders-snapshots
	 */
	public function testReleaseVersionStampsThePublication(): void {
		$newVersion = $this->mockVersion(application: 'uuid-app', register: 'openbuild-foo-prod', uuid: 'uuid-new');
		$application = $this->mockApplication(productionVersion: '');
		$this->objectService->method('find')
			->willReturnCallback(
				static fn (string|int $id): ?ObjectEntity => match ($id) {
					'uuid-new' => $newVersion,
					'uuid-app' => $application,
					default => null,
				}
			);

		$saved = [];
		$this->objectService->method('saveObject')
			->willReturnCallback(
				function (array $object) use (&$saved): ObjectEntity {
					$saved[] = $object;
					return $this->createMock(ObjectEntity::class);
				}
			);

		$this->service->releaseVersion(
			applicationUuid: 'uuid-app',
			versionUuid: 'uuid-new',
			request: new ReleaseRequest(publishedBy: 'alice', notes: "  First release\n")
		);

		$published = $saved[0];
		self::assertSame('published', $published['status']);
		self::assertSame('alice', $published['publishedBy']);
		self::assertSame('First release', $published['notes']);
		self::assertMatchesRegularExpression(pattern: '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', string: (string)$published['publishedAt']);
		self::assertArrayNotHasKey('publishedAt', $saved[1]);
	}//end testReleaseVersionStampsThePublication()

	/**
	 * A release without a user or notes stamps only publishedAt, and over-long
	 * notes are cut to the schema's maxLength (REQ-OBR-008a).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/openbuild-runtime/spec.md#scenario-history-panel-renders-snapshots
	 */
	public function testReleaseVersionLeavesEmptyStampFieldsOutAndCapsNotes(): void {
		$newVersion = $this->mockVersion(application: 'uuid-app', register: 'openbuild-foo-prod', uuid: 'uuid-new');
		$application = $this->mockApplication(productionVersion: '');
		$this->objectService->method('find')
			->willReturnCallback(
				static fn (string|int $id): ?ObjectEntity => match ($id) {
					'uuid-new' => $newVersion,
					'uuid-app' => $application,
					default => null,
				}
			);

		$saved = [];
		$this->objectService->method('saveObject')
			->willReturnCallback(
				function (array $object) use (&$saved): ObjectEntity {
					$saved[] = $object;
					return $this->createMock(ObjectEntity::class);
				}
			);

		$this->service->releaseVersion(applicationUuid: 'uuid-app', versionUuid: 'uuid-new', request: new ReleaseRequest(publishedBy: '  '));
		self::assertArrayHasKey('publishedAt', $saved[0]);
		self::assertArrayNotHasKey('publishedBy', $saved[0]);
		self::assertArrayNotHasKey('notes', $saved[0]);

		$saved = [];
		$this->service->releaseVersion(
			applicationUuid: 'uuid-app',
			versionUuid: 'uuid-new',
			request: new ReleaseRequest(notes: str_repeat(string: 'é', times: ReleaseRequest::NOTES_MAX_LENGTH + 5))
		);
		self::assertSame(ReleaseRequest::NOTES_MAX_LENGTH, mb_strlen(string: $saved[0]['notes']));
	}//end testReleaseVersionLeavesEmptyStampFieldsOutAndCapsNotes()

	/**
	 * release() of a version that back-references a different Application is
	 * rejected by the productionVersion guard (REQ-OBV-110 — 422 at the caller).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-versions/spec.md#scenario-release-of-a-foreign-version-is-rejected
	 */
	public function testReleaseVersionRejectsForeignVersion(): void {
		$foreign = $this->mockVersion(application: 'uuid-other-app', uuid: 'uuid-v');
		$this->objectService->method('find')
			->willReturnCallback(static fn (string|int $id): ?ObjectEntity => ($id === 'uuid-v' ? $foreign : null));

		$this->objectService->expects(self::never())->method('saveObject');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessageMatches('/back-reference mismatch/');
		$this->service->releaseVersion(applicationUuid: 'uuid-app', versionUuid: 'uuid-v');
	}//end testReleaseVersionRejectsForeignVersion()

	/**
	 * release() runs the app's test suite on the chosen version before it writes,
	 * as a release, and hands the owner's override through (REQ-BQRT-004).
	 *
	 * @return void
	 */
	public function testReleaseRunsTheTestSuiteFirstAndPassesTheOverride(): void {
		$newVersion = $this->mockVersion(application: 'uuid-app', register: 'openbuild-foo-prod', uuid: 'uuid-new');
		$application = $this->mockApplication(productionVersion: '');
		$this->objectService->method('find')
			->willReturnCallback(
				static fn (string|int $id): ?ObjectEntity => match ($id) {
					'uuid-new' => $newVersion,
					'uuid-app' => $application,
					default => null,
				}
			);

		$override = new ReleaseOverride(reason: 'Column removed on purpose', userId: 'alice', byOwner: true);
		$order = [];
		$this->testGate->expects(self::once())->method('guard')
			->with(
				self::callback(static fn (array $app): bool => $app['id'] === 'uuid-app'),
				self::callback(static fn (array $version): bool => $version['id'] === 'uuid-new' && ($version['status'] ?? null) !== 'published'),
				ReleaseTestGate::TRIGGER_RELEASE,
				$override
			)
			->willReturnCallback(
				static function () use (&$order): array {
					$order[] = 'gate';
					return ['id' => 'run-1', 'failed' => 1, 'override' => ['user' => 'alice', 'reason' => 'Column removed on purpose']];
				}
			);
		$this->objectService->expects(self::exactly(2))->method('saveObject')
			->willReturnCallback(
				function () use (&$order): ObjectEntity {
					$order[] = 'save';
					return $this->createMock(ObjectEntity::class);
				}
			);

		$result = $this->service->releaseVersion(applicationUuid: 'uuid-app', versionUuid: 'uuid-new', request: new ReleaseRequest(override: $override));

		self::assertSame(['gate', 'save', 'save'], $order);
		self::assertSame('uuid-new', $result['productionVersion']);
		self::assertSame('run-1', $result['testRun']['id']);
	}//end testReleaseRunsTheTestSuiteFirstAndPassesTheOverride()

	/**
	 * A failing suite stops the release before anything is written: the version
	 * stays a draft and the production pointer does not move (REQ-BQRT-004).
	 *
	 * @return void
	 */
	public function testAFailingSuiteStopsTheReleaseAndWritesNothing(): void {
		$newVersion = $this->mockVersion(application: 'uuid-app', register: 'openbuild-foo-prod', uuid: 'uuid-new');
		$application = $this->mockApplication(productionVersion: 'uuid-old');
		$this->objectService->method('find')
			->willReturnCallback(
				static fn (string|int $id): ?ObjectEntity => match ($id) {
					'uuid-new' => $newVersion,
					'uuid-app' => $application,
					default => null,
				}
			);
		$this->testGate->method('guard')
			->willThrowException(new ReleaseTestsFailedException(run: ['id' => 'run-2', 'failed' => 1, 'report' => []]));

		$this->objectService->expects(self::never())->method('saveObject');

		$this->expectException(ReleaseTestsFailedException::class);
		$this->service->releaseVersion(applicationUuid: 'uuid-app', versionUuid: 'uuid-new');
	}//end testAFailingSuiteStopsTheReleaseAndWritesNothing()

	/**
	 * delete-now on a draft whose register is SHARED with production must NOT drop
	 * the register (REQ-OBV-111) — it is downgraded to keep-register semantics.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-versions/spec.md#scenario-delete-now-on-a-production-shared-draft-does-not-drop-the-register
	 */
	public function testDeleteNowOnProductionSharedRegisterDoesNotDrop(): void {
		$version = $this->mockVersion(application: 'uuid-app', register: 'openbuild-foo-prod', uuid: 'uuid-v');
		$production = $this->mockVersion(application: 'uuid-app', register: 'openbuild-foo-prod', uuid: 'uuid-prod');
		$application = $this->mockApplication(productionVersion: 'uuid-prod');

		$this->objectService->method('find')
			->willReturnCallback(
				static function (string|int $id) use ($version, $production, $application): ?ObjectEntity {
					return match ($id) {
						'uuid-v' => $version,
						'uuid-prod' => $production,
						'uuid-app' => $application,
						default => null,
					};
				}
			);

		// Shared register → delete-now downgraded → register is NOT dropped.
		$this->registerService->expects(self::never())->method('delete');
		$this->objectService->expects(self::once())->method('deleteObject')->with(...LegacyObjectArgs::with(method: 'deleteObject', expected: [
				'uuid' => 'uuid-v',
			]));

		$this->service->deleteVersion(
			versionUuid: 'uuid-v',
			strategy: ApplicationVersionService::STRATEGY_DELETE_NOW
		);
	}//end testDeleteNowOnProductionSharedRegisterDoesNotDrop()

	/**
	 * Build a mock ObjectEntity standing in for an ApplicationVersion row.
	 *
	 * @param string|null $promotesTo Optional promotesTo target UUID
	 * @param string|null $application Optional parent Application UUID
	 * @param string|null $register Optional per-version register slug
	 * @param string|null $uuid Optional own UUID
	 * @param string|null $status Optional lifecycle status
	 *
	 * @return ObjectEntity&MockObject
	 */
	private function mockVersion(
		?string $promotesTo = null,
		?string $application = null,
		?string $register = null,
		?string $uuid = null,
		?string $status = null,
	): ObjectEntity&MockObject {
		$entity = $this->createMock(ObjectEntity::class);
		$payload = [];
		if ($promotesTo !== null) {
			$payload['promotesTo'] = $promotesTo;
		}

		if ($application !== null) {
			$payload['application'] = $application;
		}

		if ($register !== null) {
			$payload['register'] = $register;
		}

		if ($uuid !== null) {
			$payload['id'] = $uuid;
		}

		if ($status !== null) {
			$payload['status'] = $status;
		}

		$entity->method('jsonSerialize')->willReturn($payload);
		return $entity;
	}//end mockVersion()

	/**
	 * Build a mock ObjectEntity standing in for an Application row.
	 *
	 * @param string|null $productionVersion Optional productionVersion UUID
	 *
	 * @return ObjectEntity&MockObject
	 */
	private function mockApplication(?string $productionVersion = null): ObjectEntity&MockObject {
		$entity = $this->createMock(ObjectEntity::class);
		$payload = [];
		if ($productionVersion !== null) {
			$payload['productionVersion'] = $productionVersion;
		}

		$entity->method('jsonSerialize')->willReturn($payload);
		return $entity;
	}//end mockApplication()
}//end class
