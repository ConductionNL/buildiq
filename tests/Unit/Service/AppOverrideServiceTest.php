<?php

/**
 * Unit tests for AppOverrideService (unified hybrid-app store).
 *
 * Covers unify-apps-with-app-type (spec app-override-persistence +
 * unified-app-model): upsert-creates-a-hybrid-app, re-save-updates-the-version
 * -delta-in-place, delete-idempotent, delete-removes-app-and-version, plus the
 * unchanged delta-shape / app-blanking validation surface.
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
 * @spec openspec/changes/unify-apps-with-app-type/specs/app-override-persistence/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Kernel\Values\OverrideWriteContext;
use OCA\Buildiq\Service\AppOverrideDeltaValidator;
use OCA\Buildiq\Service\AppOverrideService;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use OCA\Buildiq\Tests\Support\LegacyObjectArgs;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;

/**
 * Tests for AppOverrideService on the unified app model.
 */
class AppOverrideServiceTest extends TestCase {
	/**
	 * Mock OR object service.
	 *
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface&MockObject $objectService;

	/**
	 * Mock logger.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * Mock app manager.
	 *
	 * @var IAppManager&MockObject
	 */
	private IAppManager&MockObject $appManager;

	/**
	 * Service under test.
	 */
	private AppOverrideService $service;

	/**
	 * Set up shared mocks + the SUT.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->objectService = $this->createMock(ObjectServiceInterface::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->appManager = $this->createMock(IAppManager::class);

		$this->service = new AppOverrideService(
			objectService: $this->objectService,
			logger: $this->logger,
			appManager: $this->appManager
		);

	}//end setUp()

	/**
	 * Upsert with no existing hybrid app creates the Application + delta-only
	 * version and returns the new applicationUuid.
	 *
	 * @return void
	 */
	public function testUpsertCreatesHybridAppWhenNone(): void {
		// findHybridApplication → no results.
		$this->objectService->method('searchObjectsBySlug')->willReturn([]);
		$this->appManager->method('getAppInfo')->willReturn(['name' => 'OpenCatalogi']);

		// saveObject is called 3×: Application, ApplicationVersion, Application(update).
		$appEntity = $this->mockEntity(['id' => 'app-1', 'slug' => 'opencatalogi', 'appType' => 'hybrid']);
		$versionEntity = $this->mockEntity(['id' => 'ver-1']);
		$this->objectService->expects(self::exactly(3))
			->method('saveObject')
			->willReturnOnConsecutiveCalls($appEntity, $versionEntity, $appEntity);

		$result = $this->service->upsert(
			override: ['appId' => 'opencatalogi', 'delta' => ['pages' => [['id' => 'home', 'title' => 'Start']]], 'baseRef' => null],
			updatedBy: 'alice'
		);

		self::assertSame('opencatalogi', $result['appId']);
		self::assertSame('alice', $result['updatedBy']);
		self::assertSame('app-1', $result['applicationUuid']);
		// The save time is an ISO-8601 timestamp with its offset.
		self::assertMatchesRegularExpression(
			pattern: '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/',
			string: (string)$result['updatedAt']
		);

	}//end testUpsertCreatesHybridAppWhenNone()

	/**
	 * On create, the hybrid Application's productionVersion is linked to the new
	 * version (regression: the `+` array-union kept the existing null key, so the
	 * link was silently dropped and the GET shim returned an empty delta).
	 *
	 * @return void
	 */
	public function testCreateLinksProductionVersion(): void {
		$this->objectService->method('searchObjectsBySlug')->willReturn([]);
		$this->appManager->method('getAppInfo')->willReturn(['name' => 'OpenCatalogi']);

		$appEntity = $this->mockEntity(['id' => 'app-1', 'slug' => 'opencatalogi', 'appType' => 'hybrid']);
		$versionEntity = $this->mockEntity(['id' => 'ver-1']);

		$savedObjects = [];
		$this->objectService->method('saveObject')
			->willReturnCallback(function ($object) use (&$savedObjects, $appEntity, $versionEntity) {
				// The object payload is always the first positional parameter of
				// saveObject(), regardless of named-argument call style.
				$savedObjects[] = $object;
				// 2nd call is the version create; 1st + 3rd are the Application.
				return (count($savedObjects) === 2) ? $versionEntity : $appEntity;
			});

		$this->service->upsert(
			override: ['appId' => 'opencatalogi', 'delta' => ['pages' => [['id' => 'home', 'title' => 'X']]], 'baseRef' => null],
			updatedBy: 'alice'
		);

		// The final saveObject (Application update) must carry productionVersion
		// = the version uuid, with the OR @self envelope stripped.
		$last = end($savedObjects);
		self::assertSame('ver-1', $last['productionVersion'] ?? null);
		self::assertArrayNotHasKey('@self', $last);

	}//end testCreateLinksProductionVersion()

	/**
	 * A system-context upsert writes all three records with OR RBAC bypassed.
	 *
	 * @return void
	 */
	public function testSystemContextUpsertBypassesRbacOnEveryWrite(): void {
		self::assertSame(expected: [false, false, false], actual: $this->rbacOfCreateWrites(context: OverrideWriteContext::System));

	}//end testSystemContextUpsertBypassesRbacOnEveryWrite()

	/**
	 * A session-context upsert (the default) keeps OR RBAC on for every write.
	 *
	 * @return void
	 */
	public function testSessionContextUpsertKeepsRbacOnEveryWrite(): void {
		self::assertSame(expected: [true, true, true], actual: $this->rbacOfCreateWrites(context: OverrideWriteContext::Session));

	}//end testSessionContextUpsertKeepsRbacOnEveryWrite()

	/**
	 * Create a hybrid app under a context and return the RBAC flag of each save.
	 *
	 * @param OverrideWriteContext $context The context to upsert under.
	 *
	 * @return array<int, mixed> The RBAC flag of each saveObject call, in order.
	 */
	private function rbacOfCreateWrites(OverrideWriteContext $context): array {
		$this->objectService->method('searchObjectsBySlug')->willReturn([]);
		$this->appManager->method('getAppInfo')->willReturn(['name' => 'OpenCatalogi']);

		$flags = [];
		$appEntity = $this->mockEntity(['id' => 'app-1', 'slug' => 'opencatalogi', 'appType' => 'hybrid']);
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object, ...$rest) use (&$flags, $appEntity) {
				$rest = array_slice(LegacyObjectArgs::positional(method: 'saveObject', args: [$object, ...$rest]), 1);
				$flags[] = $rest[4];
				return $appEntity;
			}
		);

		$this->service->upsert(
			override: ['appId' => 'opencatalogi', 'delta' => ['pages' => []], 'baseRef' => null],
			updatedBy: 'alice',
			context: $context
		);

		return $flags;
	}//end rbacOfCreateWrites()

	/**
	 * Re-saving an existing hybrid app updates its production version delta in
	 * place (one saveObject on the version, no second Application created).
	 *
	 * @return void
	 */
	public function testUpsertUpdatesExistingHybridVersionInPlace(): void {
		$existingApp = $this->mockEntity(
			['id' => 'app-1', 'slug' => 'pipelinq', 'appType' => 'hybrid', 'productionVersion' => 'ver-1']
		);
		$this->objectService->method('searchObjectsBySlug')->willReturn([$existingApp]);

		$existingVersion = $this->mockEntity(['id' => 'ver-1', 'manifestDelta' => []]);
		$this->objectService->method('find')->willReturn($existingVersion);

		// Exactly one saveObject — the version delta update (uuid reused). The
		// uuid travels in the ObjectSaveOptions; match it there.
		$this->objectService->expects(self::once())
			->method('saveObject')
			->with(...LegacyObjectArgs::with(method: 'saveObject', expected: [
					'object' => self::anything(),
					'uuid' => 'ver-1',
				]))
			->willReturn($existingVersion);

		$result = $this->service->upsert(
			override: ['appId' => 'pipelinq', 'delta' => ['menu' => [['id' => 'a', 'label' => 'A']]], 'baseRef' => null],
			updatedBy: 'bob'
		);

		self::assertSame('bob', $result['updatedBy']);
		self::assertSame('app-1', $result['applicationUuid']);

	}//end testUpsertUpdatesExistingHybridVersionInPlace()

	/**
	 * The first save of an appId creates exactly one hybrid Application keyed
	 * by that appId and one delta-only version carrying the supplied delta.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-override-persistence/spec.md#saving-an-override-persists-a-single-hybrid-application-keyed-by-appid
	 *
	 * @spec openspec/specs/app-override-persistence/spec.md#authenticated-save-creates-or-updates-the-hybrid-application
	 */
	public function testFirstSaveCreatesOneHybridApplicationAndADeltaVersion(): void {
		$this->objectService->method('searchObjectsBySlug')->willReturn([]);
		$this->appManager->method('getAppInfo')->willReturn(['name' => 'OpenCatalogi']);
		$saved = [];
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object) use (&$saved): ObjectEntity {
				$saved[] = $object;
				return $this->mockEntity(['id' => count($saved) === 2 ? 'ver-1' : 'app-1']);
			}
		);
		$delta = ['pages' => [['id' => 'home', 'title' => 'Start']]];

		$this->service->upsert(override: ['appId' => 'opencatalogi', 'delta' => $delta, 'baseRef' => null], updatedBy: 'alice');

		self::assertCount(3, $saved, 'create the Application, create its version, link the version');
		self::assertSame('hybrid', $saved[0]['appType']);
		self::assertSame('opencatalogi', $saved[0]['slug']);
		self::assertSame('opencatalogi', $saved[0]['baseRef']['id']);
		self::assertSame($delta, $saved[1]['manifestDelta']);
		self::assertSame('app-1', $saved[1]['application']);
		self::assertSame('app-1', $saved[2]['id'], 'the third save updates the same Application');
		self::assertSame('ver-1', $saved[2]['productionVersion']);
	}//end testFirstSaveCreatesOneHybridApplicationAndADeltaVersion()

	/**
	 * Re-saving an appId that has a hybrid Application writes the new delta
	 * onto its production version and creates nothing.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-override-persistence/spec.md#re-saving-the-same-appid-updates-the-existing-hybrid-application
	 *
	 * @spec openspec/specs/app-override-persistence/spec.md#authenticated-save-creates-or-updates-the-hybrid-application
	 */
	public function testResaveWritesTheDeltaOntoTheProductionVersion(): void {
		$existingApp = $this->mockEntity(
			['id' => 'app-1', 'slug' => 'pipelinq', 'appType' => 'hybrid', 'productionVersion' => 'ver-1']
		);
		$this->objectService->method('searchObjectsBySlug')->willReturn([$existingApp]);
		$existingVersion = $this->mockEntity(['id' => 'ver-1', 'manifestDelta' => ['menu' => []]]);
		$this->objectService->method('find')->willReturn($existingVersion);
		$saved = [];
		$this->objectService->method('saveObject')->willReturnCallback(
			static function (array $object) use (&$saved, $existingVersion): ObjectEntity {
				$saved[] = $object;
				return $existingVersion;
			}
		);
		$delta = ['menu' => [['id' => 'a', 'label' => 'A']]];

		$result = $this->service->upsert(override: ['appId' => 'pipelinq', 'delta' => $delta, 'baseRef' => null], updatedBy: 'bob');

		self::assertCount(1, $saved);
		self::assertSame('ver-1', $saved[0]['id']);
		self::assertSame($delta, $saved[0]['manifestDelta']);
		self::assertSame('app-1', $result['applicationUuid']);
	}//end testResaveWritesTheDeltaOntoTheProductionVersion()

	/**
	 * Delete with no existing hybrid app is idempotent (no deleteObject call).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-override-persistence/spec.md#delete-of-a-non-existent-override-is-idempotent
	 */
	public function testDeleteIsIdempotentWhenNoRecord(): void {
		$this->objectService->method('searchObjectsBySlug')->willReturn([]);
		$this->objectService->expects(self::never())->method('deleteObject');

		$this->service->delete(appId: 'neverhadone');

		self::assertTrue(true);

	}//end testDeleteIsIdempotentWhenNoRecord()

	/**
	 * Delete removes both the hybrid Application and its production version.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-override-persistence/spec.md#delete-clears-the-hybrid-application-override
	 */
	public function testDeleteRemovesHybridAppAndVersion(): void {
		$existingApp = $this->mockEntity(
			['id' => 'app-1', 'slug' => 'decidesk', 'appType' => 'hybrid', 'productionVersion' => 'ver-1']
		);
		$this->objectService->method('searchObjectsBySlug')->willReturn([$existingApp]);

		$existingVersion = $this->mockEntity(['id' => 'ver-1']);
		$this->objectService->method('find')->willReturn($existingVersion);

		$deleted = [];
		$this->objectService->expects(self::exactly(2))
			->method('deleteObject')
			->willReturnCallback(static function (ObjectDeletion $deletion) use (&$deleted): void {
				$uuid = $deletion->uuid;
				$deleted[] = $uuid;
			});

		$this->service->delete(appId: 'decidesk');

		self::assertContains('ver-1', $deleted);
		self::assertContains('app-1', $deleted);

	}//end testDeleteRemovesHybridAppAndVersion()

	/**
	 * findByAppId returns the production version's manifestDelta for a hybrid app.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/openbuild-application-register/spec.md#appoverride-schema-is-absent-after-migration
	 */
	public function testFindByAppIdReturnsVersionDelta(): void {
		$app = $this->mockEntity(
			['id' => 'app-1', 'slug' => 'opencatalogi', 'appType' => 'hybrid', 'productionVersion' => 'ver-1']
		);
		$this->objectService->method('searchObjectsBySlug')->willReturn([$app]);

		$version = $this->mockEntity(['id' => 'ver-1', 'manifestDelta' => ['pages' => [['id' => 'home', 'title' => 'X']]]]);
		$this->objectService->method('find')->willReturn($version);

		$record = $this->service->findByAppId(appId: 'opencatalogi');

		self::assertNotNull($record);
		self::assertSame('opencatalogi', $record['appId']);
		self::assertSame([['id' => 'home', 'title' => 'X']], $record['manifestDelta']['pages']);

	}//end testFindByAppIdReturnsVersionDelta()

	/**
	 * findByAppId returns null when no hybrid app exists for the appId.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-override-persistence/spec.md#delete-clears-the-hybrid-application-override
	 */
	public function testFindByAppIdReturnsNullWhenNone(): void {
		$this->objectService->method('searchObjectsBySlug')->willReturn([]);

		self::assertNull($this->service->findByAppId(appId: 'somefleetapp'));

	}//end testFindByAppIdReturnsNullWhenNone()

	/**
	 * A whole-manifest / list-shaped body is rejected by validateDeltaShape.
	 *
	 * @return void
	 */
	public function testValidateDeltaShapeRejectsListShapedBody(): void {
		$violations = (new AppOverrideDeltaValidator())->validateDeltaShape(delta: ['a', 'b', 'c']);
		self::assertNotEmpty($violations);

	}//end testValidateDeltaShapeRejectsListShapedBody()

	/**
	 * A page/widget entry missing an id is a violation.
	 *
	 * @return void
	 */
	public function testValidateDeltaShapeRejectsEntryMissingId(): void {
		$violations = (new AppOverrideDeltaValidator())->validateDeltaShape(
			delta: ['pages' => [['title' => 'no id here']]]
		);
		self::assertNotEmpty($violations);

	}//end testValidateDeltaShapeRejectsEntryMissingId()

	/**
	 * A valid keyed delta passes validation (no violations).
	 *
	 * @return void
	 */
	public function testValidateDeltaShapeAcceptsValidDelta(): void {
		$violations = (new AppOverrideDeltaValidator())->validateDeltaShape(
			delta: [
				'pages' => [
					['id' => 'home', 'title' => 'Renamed'],
					['id' => 'old', '$op' => 'remove'],
					'__order' => ['home', 'about'],
				],
			]
		);
		self::assertSame([], $violations);

	}//end testValidateDeltaShapeAcceptsValidDelta()

	/**
	 * An empty delta is not app-blanking (no-op passthrough).
	 *
	 * @return void
	 */
	public function testWouldBlankAppFalseForEmptyDelta(): void {
		self::assertFalse((new AppOverrideDeltaValidator())->wouldBlankApp(delta: []));

	}//end testWouldBlankAppFalseForEmptyDelta()

	/**
	 * A delta that removes every page and leaves an empty menu blanks the app.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-override-persistence/spec.md#app-blanking-delta-is-rejected
	 */
	public function testWouldBlankAppTrueWhenAllPagesRemovedAndMenuEmptied(): void {
		$delta = [
			'pages' => [['id' => 'home', '$op' => 'remove']],
			'menu' => [],
		];
		self::assertTrue((new AppOverrideDeltaValidator())->wouldBlankApp(delta: $delta));

	}//end testWouldBlankAppTrueWhenAllPagesRemovedAndMenuEmptied()

	/**
	 * A new hybrid app keeps a caller baseRef only when it names a non-blank id;
	 * otherwise it links the fleet app itself, so the Application never breaks
	 * the register's `hybrid-requires-baseRef` validation.
	 *
	 * @param string|null $baseRef The caller's JSON-encoded baseRef.
	 * @param array<string,mixed> $expected The baseRef stored on the Application.
	 *
	 * @return void
	 */
	#[DataProvider('baseRefs')]
	public function testCreatedHybridAppCarriesABaseRefId(?string $baseRef, array $expected): void {
		$this->objectService->method('searchObjectsBySlug')->willReturn([]);
		$this->appManager->method('getAppInfo')->willReturn(['name' => 'OpenCatalogi']);

		$saved = [];
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object) use (&$saved): ObjectEntity {
				$saved[] = $object;
				return $this->mockEntity(['id' => 'row-' . count($saved)]);
			}
		);

		$this->service->upsert(override: ['appId' => 'opencatalogi', 'delta' => [], 'baseRef' => $baseRef], updatedBy: 'alice');

		self::assertSame($expected, $saved[0]['baseRef']);
	}//end testCreatedHybridAppCarriesABaseRefId()

	/**
	 * Caller baseRefs and the baseRef the new Application gets.
	 *
	 * @return array<string, array{0: string|null, 1: array<string,mixed>}>
	 */
	public static function baseRefs(): array {
		$fleet = ['kind' => 'fleet-app', 'id' => 'opencatalogi'];

		return [
			'none' => [null, $fleet],
			'empty string' => ['', $fleet],
			'not json' => ['files', $fleet],
			'kind only' => ['{"kind":"fleet-app"}', $fleet],
			'id null' => ['{"id":null}', $fleet],
			'id empty' => ['{"kind":"fleet-app","id":""}', $fleet],
			'id whitespace' => ['{"id":"  "}', $fleet],
			'id not a string' => ['{"id":5}', $fleet],
			'id set, kind defaulted' => ['{"id":"files","version":"1.2"}', ['id' => 'files', 'version' => '1.2', 'kind' => 'fleet-app']],
			'id and kind set' => ['{"kind":"fleet-app","id":"files"}', ['kind' => 'fleet-app', 'id' => 'files']],
		];
	}//end baseRefs()

	/**
	 * Build a mock ObjectEntity whose jsonSerialize returns the given array.
	 *
	 * @param array<string, mixed> $data The serialised object data.
	 *
	 * @return ObjectEntity&MockObject
	 */
	private function mockEntity(array $data): ObjectEntity&MockObject {
		$entity = $this->createMock(ObjectEntity::class);
		$entity->method('jsonSerialize')->willReturn($data);

		return $entity;
	}//end mockEntity()
}//end class
