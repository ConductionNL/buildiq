<?php

/**
 * Coverage tests for ApplicationVersionService: missing rows, guard limits, register strategies and clone fallbacks.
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
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\ApplicationVersionRemoval;
use OCA\Buildiq\Service\ApplicationVersionService;
use OCA\Buildiq\Service\AutomationCompilerService;
use OCA\Buildiq\Service\ReleaseTestGate;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\Buildiq\Support\ReleaseRecords;
use OCA\Buildiq\Support\ReleaseRequest;
use OCA\OpenRegister\Contract\ObjectEntityInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Service\RegisterService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Pins the edges of ApplicationVersionService the main tests leave out.
 */
#[CoversClass(ApplicationVersionService::class)]
#[UsesClass(ObjectRecord::class)]
#[UsesClass(ReleaseRequest::class)]
#[UsesClass(ReleaseRecords::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\OCA\Buildiq\Service\AutomationVersionCloner::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\OCA\Buildiq\Support\VersionBranch::class)]
class ApplicationVersionServiceEdgeCoverageTest extends TestCase {

	/**
	 * The logger double.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * The object service double.
	 *
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface&MockObject $objects;

	/**
	 * The register service double.
	 *
	 * @var RegisterService&MockObject
	 */
	private RegisterService&MockObject $registerService;

	/**
	 * The register mapper double.
	 *
	 * @var RegisterMapper&MockObject
	 */
	private RegisterMapper&MockObject $registerMapper;

	/**
	 * The automation compiler double.
	 *
	 * @var AutomationCompilerService&MockObject
	 */
	private AutomationCompilerService&MockObject $compiler;

	/**
	 * The service under test.
	 *
	 * @var ApplicationVersionService
	 */
	private ApplicationVersionService $service;

	/**
	 * Wire the doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->objects = $this->createMock(ObjectServiceInterface::class);
		$this->registerService = $this->createMock(RegisterService::class);
		$this->registerMapper = $this->createMock(RegisterMapper::class);
		$this->compiler = $this->createMock(AutomationCompilerService::class);
		$this->service = new ApplicationVersionService(
			logger: $this->logger,
			objectService: $this->objects,
			registerService: $this->registerService,
			registerMapper: $this->registerMapper,
			automationCompiler: $this->compiler,
			testGate: $this->createMock(ReleaseTestGate::class),
		);
	}//end setUp()

	/**
	 * A save without a manifest is passed through untouched.
	 *
	 * @return void
	 */
	public function testASaveWithoutAManifestIsUntouched(): void {
		self::assertSame(['semver' => ''], $this->service->onSave(current: null, next: ['semver' => '']));
		self::assertSame(['manifest' => 'x'], $this->service->onSave(current: ['semver' => '1.0.0'], next: ['manifest' => 'x']));
	}//end testASaveWithoutAManifestIsUntouched()

	/**
	 * A metadata-only edit with an empty semver keeps the current semver.
	 *
	 * @return void
	 */
	public function testAMetadataOnlyEditWithAnEmptySemverKeepsTheCurrentOne(): void {
		$manifest = ['version' => '1.0.0', 'pages' => []];
		$hash = $this->service->hashManifest(manifest: $manifest);

		$next = $this->service->onSave(
			current: ['manifestHash' => $hash, 'semver' => '1.2.3'],
			next: ['manifest' => $manifest, 'semver' => '']
		);

		self::assertSame('1.2.3', $next['semver']);
		self::assertSame($hash, $next['manifestHash']);
	}//end testAMetadataOnlyEditWithAnEmptySemverKeepsTheCurrentOne()

	/**
	 * A promotesTo chain longer than the guard's hop limit is refused as corrupted.
	 *
	 * @return void
	 */
	public function testAChainLongerThanTheHopLimitIsRefused(): void {
		$this->objects->method('find')->willReturnCallback(
			fn (string|int $id): ObjectEntityInterface => $this->entity(data: ['promotesTo' => $id . '-next'])
		);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('promotesTo chain exceeded 100 hops starting from target');
		$this->service->guardNoCycle(currentUuid: 'current', proposedTargetUuid: 'target');
	}//end testAChainLongerThanTheHopLimitIsRefused()

	/**
	 * A lookup that throws, or a row without promotesTo, ends the walk without a cycle.
	 *
	 * @return void
	 */
	public function testAFailingLookupEndsTheCycleWalk(): void {
		$this->objects->expects(self::once())->method('find')->willThrowException(new RuntimeException('gone'));
		$this->logger->expects(self::once())->method('debug')
			->with(self::stringContains('cycle-check lookup for target failed (gone)'));

		$this->service->guardNoCycle(currentUuid: 'current', proposedTargetUuid: 'target');
	}//end testAFailingLookupEndsTheCycleWalk()

	/**
	 * A chain whose next row does not exist ends the walk without a cycle, after one lookup.
	 *
	 * @return void
	 */
	public function testAMissingRowEndsTheCycleWalk(): void {
		$this->objects->expects(self::once())->method('find')->with('target')->willReturn(null);
		$this->logger->expects(self::never())->method('debug');

		$this->service->guardNoCycle(currentUuid: 'current', proposedTargetUuid: 'target');
	}//end testAMissingRowEndsTheCycleWalk()

	/**
	 * A production version that does not exist cannot be assigned.
	 *
	 * @return void
	 */
	public function testOwnershipOfAMissingVersionIsRefused(): void {
		$this->objects->method('find')->willReturn(null);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('productionVersion uuid-v does not exist — cannot be assigned to Application uuid-app.');
		$this->service->guardProductionVersionOwnership(applicationUuid: 'uuid-app', proposedVersionUuid: 'uuid-v');
	}//end testOwnershipOfAMissingVersionIsRefused()

	/**
	 * A version without a back-reference is reported as belonging to "(unset)".
	 *
	 * @return void
	 */
	public function testOwnershipOfAVersionWithoutBackReferenceNamesUnset(): void {
		$this->objects->method('find')->willReturn($this->entity(data: []));

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('productionVersion uuid-v belongs to Application (unset), not uuid-app');
		$this->service->guardProductionVersionOwnership(applicationUuid: 'uuid-app', proposedVersionUuid: 'uuid-v');
	}//end testOwnershipOfAVersionWithoutBackReferenceNamesUnset()

	/**
	 * Release of a version whose Application does not exist is refused before any write.
	 *
	 * @return void
	 */
	public function testReleaseRefusesAMissingApplication(): void {
		$this->rows(rows: ['uuid-v' => ['application' => 'uuid-app']]);
		$this->objects->expects(self::never())->method('saveObject');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Application uuid-app does not exist.');
		$this->service->releaseVersion(applicationUuid: 'uuid-app', versionUuid: 'uuid-v');
	}//end testReleaseRefusesAMissingApplication()

	/**
	 * Release of a version that disappears after the ownership check is refused before any write.
	 *
	 * @return void
	 */
	public function testReleaseRefusesAVersionThatVanished(): void {
		$versionReads = 0;
		$this->objects->method('find')->willReturnCallback(
			function (string|int $id) use (&$versionReads): ?ObjectEntityInterface {
				if ($id === 'uuid-app') {
					return $this->entity(data: []);
				}

				$versionReads++;
				return $versionReads === 1 ? $this->entity(data: ['application' => 'uuid-app']) : null;
			}
		);
		$this->objects->expects(self::never())->method('saveObject');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('ApplicationVersion uuid-v does not exist.');
		$this->service->releaseVersion(applicationUuid: 'uuid-app', versionUuid: 'uuid-v');
	}//end testReleaseRefusesAVersionThatVanished()

	/**
	 * A previous production that is missing, or still a draft, is not archived.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-versions/spec.md#scenario-releasing-when-the-previous-production-is-an-unpublished-draft
	 */
	public function testAPreviousProductionThatIsMissingOrDraftIsNotArchived(): void {
		foreach (['missing' => null, 'draft' => ['application' => 'uuid-app', 'status' => 'draft']] as $name => $previous) {
			$this->setUp();
			$rows = [
				'uuid-v' => ['application' => 'uuid-app'],
				'uuid-app' => ['productionVersion' => 'uuid-old'],
			];
			if ($previous !== null) {
				$rows['uuid-old'] = $previous;
			}

			$this->rows(rows: $rows);
			$saved = [];
			$this->objects->method('saveObject')->willReturnCallback(
				function (array $object) use (&$saved): ObjectEntityInterface {
					$saved[] = $object;
					return $this->entity(data: $object);
				}
			);

			$result = $this->service->releaseVersion(applicationUuid: 'uuid-app', versionUuid: 'uuid-v');

			self::assertNull($result['archived'], $name);
			self::assertCount(2, $saved, $name);
			self::assertSame('published', $saved[0]['status'], $name);
			self::assertSame('uuid-v', $saved[1]['productionVersion'], $name);
		}
	}//end testAPreviousProductionThatIsMissingOrDraftIsNotArchived()

	/**
	 * Deleting a version that does not exist is refused.
	 *
	 * @return void
	 */
	public function testDeletingAMissingVersionIsRefused(): void {
		$this->objects->method('find')->willReturn(null);
		$this->objects->expects(self::never())->method('deleteObject');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('ApplicationVersion uuid-v does not exist — nothing to delete.');
		$this->service->deleteVersion(versionUuid: 'uuid-v', strategy: ApplicationVersionService::STRATEGY_KEEP_REGISTER);
	}//end testDeletingAMissingVersionIsRefused()

	/**
	 * delete-now of a version with no parent Application drops its register.
	 *
	 * @return void
	 */
	public function testDeleteNowWithoutAnApplicationDropsTheRegister(): void {
		$this->rows(rows: ['uuid-v' => ['register' => 'reg-staging']]);
		$register = $this->createMock(Register::class);
		$this->registerMapper->expects(self::once())->method('find')->with('reg-staging')->willReturn($register);
		$this->registerService->expects(self::once())->method('delete')->with($register);
		$this->objects->expects(self::once())->method('deleteObject');

		$this->service->deleteVersion(versionUuid: 'uuid-v', strategy: ApplicationVersionService::STRATEGY_DELETE_NOW);
	}//end testDeleteNowWithoutAnApplicationDropsTheRegister()

	/**
	 * delete-now when the parent Application no longer exists drops the register.
	 *
	 * @return void
	 */
	public function testDeleteNowWithAMissingApplicationDropsTheRegister(): void {
		$this->rows(rows: ['uuid-v' => ['application' => 'uuid-app', 'register' => 'reg-staging']]);
		$register = $this->createMock(Register::class);
		$this->registerMapper->method('find')->willReturn($register);
		$this->registerService->expects(self::once())->method('delete')->with($register);
		$this->objects->expects(self::once())->method('deleteObject');

		$this->service->deleteVersion(versionUuid: 'uuid-v', strategy: ApplicationVersionService::STRATEGY_DELETE_NOW);
	}//end testDeleteNowWithAMissingApplicationDropsTheRegister()

	/**
	 * An Application embedding its production version reads that version's register directly.
	 *
	 * Called through reflection: the public path (deleteVersion) first runs
	 * assertNotProductionVersion, which casts the embedded array to string.
	 *
	 * @return void
	 */
	public function testAnEmbeddedProductionVersionSharesItsRegister(): void {
		$this->rows(rows: ['uuid-app' => ['productionVersion' => ['uuid' => 'uuid-prod', 'register' => 'reg-shared']]]);
		$removal = new ApplicationVersionRemoval($this->logger, $this->objects, $this->registerService, $this->registerMapper);
		$shared = new \ReflectionMethod(ApplicationVersionRemoval::class, 'registerSharedWithProduction');

		self::assertTrue($shared->invoke($removal, ['application' => 'uuid-app'], 'reg-shared'));
		self::assertFalse($shared->invoke($removal, ['application' => 'uuid-app'], 'reg-staging'));
	}//end testAnEmbeddedProductionVersionSharesItsRegister()

	/**
	 * delete-now of a version without a register slug drops nothing and warns.
	 *
	 * @return void
	 */
	public function testDeleteNowWithoutARegisterSlugDropsNothing(): void {
		$this->rows(rows: ['uuid-v' => ['application' => 'uuid-app'], 'uuid-app' => ['productionVersion' => 'uuid-prod']]);
		$this->registerMapper->expects(self::never())->method('find');
		$this->registerService->expects(self::never())->method('delete');
		$this->logger->expects(self::once())->method('warning')
			->with('Buildiq: ApplicationVersion uuid-v has no register slug; nothing to drop.');
		$this->objects->expects(self::once())->method('deleteObject');

		$this->service->deleteVersion(versionUuid: 'uuid-v', strategy: ApplicationVersionService::STRATEGY_DELETE_NOW);
	}//end testDeleteNowWithoutARegisterSlugDropsNothing()

	/**
	 * delete-now whose register cannot be found warns and still deletes the version row.
	 *
	 * @return void
	 */
	public function testDeleteNowWithAnUnknownRegisterStillDeletesTheRow(): void {
		$this->rows(rows: ['uuid-v' => ['register' => 'reg-gone']]);
		$this->registerMapper->method('find')->willThrowException(new RuntimeException('not found'));
		$this->registerService->expects(self::never())->method('delete');
		$this->logger->expects(self::once())->method('warning')
			->with('Buildiq: register reg-gone not found while deleting ApplicationVersion uuid-v (not found) — continuing.');
		$this->objects->expects(self::once())->method('deleteObject');

		$this->service->deleteVersion(versionUuid: 'uuid-v', strategy: ApplicationVersionService::STRATEGY_DELETE_NOW);
	}//end testDeleteNowWithAnUnknownRegisterStillDeletesTheRow()

	/**
	 * orphan-grace without a register slug, or with an unknown register, flags nothing and warns.
	 *
	 * @return void
	 */
	public function testOrphanGraceWithoutAUsableRegisterFlagsNothing(): void {
		$this->rows(rows: ['uuid-v' => []]);
		$this->registerMapper->expects(self::never())->method('update');
		$this->logger->expects(self::once())->method('warning')
			->with('Buildiq: ApplicationVersion uuid-v has no register slug; nothing to orphan-flag.');
		$this->objects->expects(self::once())->method('deleteObject');
		$this->service->deleteVersion(versionUuid: 'uuid-v', strategy: ApplicationVersionService::STRATEGY_ORPHAN_GRACE);

		$this->setUp();
		$this->rows(rows: ['uuid-v' => ['register' => 'reg-gone']]);
		$this->registerMapper->method('find')->willThrowException(new RuntimeException('nope'));
		$this->registerMapper->expects(self::never())->method('update');
		$this->logger->expects(self::once())->method('warning')
			->with('Buildiq: register reg-gone not found while orphan-flagging for ApplicationVersion uuid-v (nope).');
		$this->objects->expects(self::once())->method('deleteObject');
		$this->service->deleteVersion(versionUuid: 'uuid-v', strategy: ApplicationVersionService::STRATEGY_ORPHAN_GRACE);
	}//end testOrphanGraceWithoutAUsableRegisterFlagsNothing()

	/**
	 * A failed automation lookup clones nothing and warns.
	 *
	 * @return void
	 */
	public function testAFailedAutomationLookupClonesNothing(): void {
		$this->objects->method('findAll')->willThrowException(new RuntimeException('down'));
		$this->objects->expects(self::never())->method('saveObject');
		$this->logger->expects(self::once())->method('warning')
			->with('Buildiq: cloneAutomationsToVersion lookup failed: down');

		self::assertSame(0, $this->service->cloneAutomationsToVersion(applicationSlug: 'app', sourceVersionUuid: 'v1', newVersionUuid: 'v2'));
	}//end testAFailedAutomationLookupClonesNothing()

	/**
	 * When the created entity's getUuid() throws, the uuid comes from its serialised id and the clone is recompiled.
	 *
	 * @return void
	 */
	public function testACloneFallsBackToTheSerialisedId(): void {
		$this->objects->method('findAll')->willReturn([['id' => 'src', 'slug' => 'auto', 'versionUuid' => 'v1']]);
		$created = $this->createMock(ObjectEntityInterface::class);
		$created->method('getUuid')->willThrowException(new RuntimeException('no uuid'));
		$created->method('jsonSerialize')->willReturn(['id' => 'new-uuid', 'slug' => 'auto', 'versionUuid' => 'v2']);
		$uuids = [];
		$this->objects->method('saveObject')->willReturnCallback(
			static function (array $object, $options) use ($created, &$uuids): ObjectEntityInterface {
				$uuids[] = $options->uuid;
				return $created;
			}
		);
		$this->compiler->expects(self::once())->method('compile')
			->with(self::callback(static fn (array $a): bool => $a['id'] === 'new-uuid'))
			->willReturn(['plan']);
		$this->compiler->method('apply')->willReturn(['ruleSetSlug' => 'aut-new']);

		self::assertSame(1, $this->service->cloneAutomationsToVersion(applicationSlug: 'app', sourceVersionUuid: 'v1', newVersionUuid: 'v2'));
		self::assertSame([null, 'new-uuid'], $uuids);
	}//end testACloneFallsBackToTheSerialisedId()

	/**
	 * A clone that yields no uuid at all is not recompiled, and a warning names it.
	 *
	 * @return void
	 */
	public function testACloneWithoutAUuidIsNotRecompiled(): void {
		$this->objects->method('findAll')->willReturn([['id' => 'src', 'slug' => 'auto', 'versionUuid' => 'v1']]);
		$created = $this->createMock(ObjectEntityInterface::class);
		$created->method('getUuid')->willReturn(null);
		$created->method('jsonSerialize')->willReturn(['slug' => 'auto']);
		$this->objects->expects(self::once())->method('saveObject')->willReturn($created);
		$this->compiler->expects(self::never())->method('compile');
		$this->logger->expects(self::once())->method('warning')
			->with('Buildiq: cloned automation "auto" did not yield a new uuid — skipping recompile.');

		self::assertSame(1, $this->service->cloneAutomationsToVersion(applicationSlug: 'app', sourceVersionUuid: 'v1', newVersionUuid: 'v2'));
	}//end testACloneWithoutAUuidIsNotRecompiled()

	/**
	 * describeRegister() is empty for no register, else the register's slug.
	 *
	 * @return void
	 */
	public function testDescribeRegister(): void {
		$register = $this->createMock(Register::class);
		$register->method('getSlug')->willReturn('reg-a');

		self::assertSame('', $this->service->describeRegister(register: null));
		self::assertSame('reg-a', $this->service->describeRegister(register: $register));
	}//end testDescribeRegister()

	/**
	 * Let find() return these rows by id, null for any other.
	 *
	 * @param array<string,array<string,mixed>> $rows The rows.
	 *
	 * @return void
	 */
	private function rows(array $rows): void {
		$this->objects->method('find')->willReturnCallback(
			fn (string|int $id): ?ObjectEntityInterface => isset($rows[$id]) === true ? $this->entity(data: $rows[$id]) : null
		);
	}//end rows()

	/**
	 * An object entity double serialising to the data.
	 *
	 * @param array<string,mixed> $data The data.
	 *
	 * @return ObjectEntityInterface
	 */
	private function entity(array $data): ObjectEntityInterface {
		$entity = $this->createMock(ObjectEntityInterface::class);
		$entity->method('jsonSerialize')->willReturn($data);
		$entity->method('getObject')->willReturn($data);
		return $entity;
	}//end entity()
}//end class
