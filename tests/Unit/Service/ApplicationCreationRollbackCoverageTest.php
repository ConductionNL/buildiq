<?php

/**
 * Rollback, locking and validation branches of ApplicationCreationService.
 *
 * Each creation step that fails rolls back what was made before it, in
 * reverse order, and reports a partial rollback with the orphans when a
 * rollback step itself fails.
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

use OCA\Buildiq\Service\Creation\VersionManifestContext;
use OCA\Buildiq\Exception\WizardCreationException;
use OCA\Buildiq\Support\ApplicationStories;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\Buildiq\Support\PageRegisterBinding;
use OCA\Buildiq\Service\AppOrganisationGuard;
use OCA\Buildiq\Service\ApplicationCreationService;
use OCA\Buildiq\Service\ApplicationVersionService;
use OCA\Buildiq\Service\AppStartSources;
use OCA\Buildiq\Service\ConnectedDatabaseReader;
use OCA\Buildiq\Service\DatabaseManifestBuilder;
use OCA\Buildiq\Service\RegisterStore;
use OCA\Buildiq\Service\SlugValidator;
use OCA\Buildiq\Service\SpreadsheetAppSource;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Kernel\Contracts\Value\LockRequest;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\UnlockRequest;
use OCA\OpenRegister\Service\RegisterService;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Rollback and guard branches of the wizard's creation flow.
 */
#[CoversClass(ApplicationCreationService::class)]
#[UsesClass(WizardCreationException::class)]
#[UsesClass(AppStartSources::class)]
#[UsesClass(DatabaseManifestBuilder::class)]
#[UsesClass(RegisterStore::class)]
#[UsesClass(SlugValidator::class)]
#[UsesClass(ApplicationStories::class)]
#[UsesClass(ObjectRecord::class)]
#[UsesClass(PageRegisterBinding::class)]
class ApplicationCreationRollbackCoverageTest extends TestCase {

	/**
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface&MockObject $objectService;

	/**
	 * @var RegisterService&MockObject
	 */
	private RegisterService&MockObject $registerService;

	/**
	 * @var RegisterMapper&MockObject
	 */
	private RegisterMapper&MockObject $registerMapper;

	/**
	 * @var SchemaMapper&MockObject
	 */
	private SchemaMapper&MockObject $schemaMapper;

	/**
	 * @var IUserSession&MockObject
	 */
	private IUserSession&MockObject $userSession;

	/**
	 * Every save: [schema, uuid-or-null, object].
	 *
	 * @var list<array{0:string,1:?string,2:array<string,mixed>}>
	 */
	private array $saves = [];

	/**
	 * Every deleted object uuid, in order.
	 *
	 * @var list<string>
	 */
	private array $deleted = [];

	/**
	 * Every register slug deleted through RegisterService, in order.
	 *
	 * @var list<string>
	 */
	private array $deletedRegisters = [];

	/**
	 * Decides whether one save fails: (schema, uuid, object) => ?\Throwable.
	 *
	 * @var \Closure|null
	 */
	private ?\Closure $saveFailure = null;

	/**
	 * Uuids whose delete fails.
	 *
	 * @var list<string>
	 */
	private array $undeletable = [];

	/**
	 * Register slugs whose delete fails.
	 *
	 * @var list<string>
	 */
	private array $undeletableRegisters = [];

	/**
	 * The uuid the Application save returns.
	 *
	 * @var string
	 */
	private string $appUuid = 'app-uuid';

	/**
	 * Wire the collaborators so a creation succeeds unless a test injects a failure.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->objectService = $this->createMock(ObjectServiceInterface::class);
		$this->registerService = $this->createMock(RegisterService::class);
		$this->registerMapper = $this->createMock(RegisterMapper::class);
		$this->schemaMapper = $this->createMock(SchemaMapper::class);
		$this->userSession = $this->createMock(IUserSession::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('admin');
		$this->userSession->method('getUser')->willReturn($user);

		$this->registerMapper->method('find')->willReturnCallback(static function (string|int $id): Register {
			$register = new Register();
			$register->setSlug((string)$id);
			return $register;
		});
		$this->registerMapper->method('createFromArray')->willReturnCallback(static function (array $fields): Register {
			$register = new Register();
			$register->setSlug((string)$fields['slug']);
			return $register;
		});
		$this->schemaMapper->method('find')->willReturnCallback(static function (string|int $id): Schema {
			$schema = new Schema();
			$schema->setSlug((string)$id);
			return $schema;
		});
		$this->schemaMapper->method('createFromArray')->willReturnCallback(static function (array $object): Schema {
			$schema = new Schema();
			$schema->setSlug((string)($object['slug'] ?? ''));
			return $schema;
		});

		$this->registerService->method('delete')->willReturnCallback(function (Register $register): Register {
			if (in_array($register->getSlug(), $this->undeletableRegisters, true) === true) {
				throw new RuntimeException('register busy');
			}

			$this->deletedRegisters[] = (string)$register->getSlug();
			return $register;
		});

		$this->objectService->method('searchObjects')->willReturn([]);
		$this->objectService->method('deleteObject')->willReturnCallback(function (ObjectDeletion $deletion): bool {
			if (in_array($deletion->uuid, $this->undeletable, true) === true) {
				throw new RuntimeException('cannot delete ' . $deletion->uuid);
			}

			$this->deleted[] = $deletion->uuid;
			return true;
		});
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options): ObjectEntity {
				$schema = (string)$options->target->schema;
				$uuid = $options->uuid;
				if ($this->saveFailure !== null) {
					$failure = ($this->saveFailure)($schema, $uuid, $object);
					if ($failure !== null) {
						throw $failure;
					}
				}

				$this->saves[] = [$schema, $uuid, $object];
				$id = match (true) {
					$uuid !== null => $uuid,
					$schema === ApplicationVersionService::APPLICATION_SCHEMA => $this->appUuid,
					$schema === ApplicationVersionService::APPLICATION_VERSION_SCHEMA => 'ver-' . $object['slug'],
					default => 'route-' . $object['slug'],
				};
				$entity = $this->createMock(ObjectEntity::class);
				$entity->method('jsonSerialize')->willReturn(['id' => $id, 'uuid' => $id]);
				return $entity;
			}
		);
	}//end setUp()

	/**
	 * The service under test.
	 *
	 * @param AppStartSources|null      $sources The starting points, if any.
	 * @param AppOrganisationGuard|null $guard   The organisation guard, if any.
	 *
	 * @return ApplicationCreationService
	 */
	private function service(?AppStartSources $sources = null, ?AppOrganisationGuard $guard = null): ApplicationCreationService {
		return new ApplicationCreationService(
			logger: $this->logger,
			store: new RegisterStore(
				objectService: $this->objectService,
				registerMapper: $this->registerMapper,
				schemaMapper: $this->schemaMapper
			),
			registerService: $this->registerService,
			userSession: $this->userSession,
			slugValidator: new SlugValidator(),
			sources: $sources,
			organisationGuard: $guard,
		);
	}//end service()

	/**
	 * Run a creation that must fail, and return its exception.
	 *
	 * @param array<string,mixed>             $payload The wizard payload.
	 * @param ApplicationCreationService|null $service The service, or the default one.
	 *
	 * @return WizardCreationException
	 */
	private function failingCreation(array $payload, ?ApplicationCreationService $service = null): WizardCreationException {
		try {
			($service ?? $this->service())->createApplication($payload);
		} catch (WizardCreationException $e) {
			return $e;
		}

		self::fail('Expected a WizardCreationException.');
	}//end failingCreation()

	/**
	 * A failure on saves of the given schema, for creates (uuid null) or updates.
	 *
	 * @param string $schema   The schema slug.
	 * @param bool   $isUpdate Whether to fail the update (uuid set) instead of the create.
	 * @param string $message  The failure message.
	 * @param string $slug     Only fail for an object with this slug ('' for any).
	 *
	 * @return void
	 */
	private function failSave(string $schema, bool $isUpdate, string $message, string $slug = ''): void {
		$this->saveFailure = static function (string $saveSchema, ?string $uuid, array $object) use ($schema, $isUpdate, $message, $slug): ?\Throwable {
			if ($saveSchema !== $schema || ($uuid !== null) !== $isUpdate) {
				return null;
			}

			if ($slug !== '' && ($object['slug'] ?? '') !== $slug) {
				return null;
			}

			return new RuntimeException($message);
		};
	}//end failSave()

	/**
	 * A successful dev-prod creation saves the app, both versions, wires dev → prod, points
	 * production, and publishes the route; it takes and releases the slug lock.
	 *
	 * @return void
	 */
	public function testSuccessfulCreationWiresChainAndReleasesLock(): void {
		$this->objectService->expects(self::once())->method('lockObject')
			->with(self::callback(static fn (LockRequest $r): bool => $r->identifier === 'createApp:my-app' && $r->advisory === true))
			->willReturn([]);
		$this->objectService->expects(self::once())->method('unlockObject')
			->with(self::callback(static fn (UnlockRequest $r): bool => $r->identifier === 'createApp:my-app' && $r->advisory === true));

		$uuid = $this->service()->createApplication(['name' => 'My App', 'slug' => 'my-app', 'preset' => 'dev-prod']);

		self::assertSame('app-uuid', $uuid);
		$version = ApplicationVersionService::APPLICATION_VERSION_SCHEMA;
		$app = ApplicationVersionService::APPLICATION_SCHEMA;
		self::assertSame(
			[[$app, null], [$version, null], [$version, null], [$version, 'ver-development'], [$app, 'app-uuid'], ['built-app-route', null]],
			array_map(static fn (array $save): array => [$save[0], $save[1]], $this->saves)
		);
		self::assertSame('ver-production', $this->saves[3][2]['promotesTo']);
		self::assertSame('ver-production', $this->saves[4][2]['productionVersion']);
		self::assertSame(['user:admin'], $this->saves[0][2]['permissions']['owners']);
		self::assertSame(['slug' => 'my-app', 'applicationUuid' => 'app-uuid'], $this->saves[5][2]);
	}//end testSuccessfulCreationWiresChainAndReleasesLock()

	/**
	 * A failing unlock is only logged: the created app's uuid still comes back.
	 *
	 * @return void
	 */
	public function testFailedUnlockIsLoggedNotThrown(): void {
		$this->objectService->method('unlockObject')->willThrowException(new RuntimeException('lock table gone'));
		$this->logger->expects(self::once())->method('warning')
			->with('Buildiq: failed to release slug lock createApp:my-app', ['exception' => 'lock table gone']);

		self::assertSame('app-uuid', $this->service()->createApplication(['name' => 'My App', 'slug' => 'my-app', 'preset' => 'single']));
	}//end testFailedUnlockIsLoggedNotThrown()

	/**
	 * A slug another request is creating is a conflict, refused before anything is saved.
	 *
	 * @return void
	 */
	public function testHeldSlugLockIsAConflict(): void {
		$this->objectService->method('lockObject')->willThrowException(new RuntimeException('locked'));
		$this->objectService->expects(self::never())->method('saveObject');
		$this->objectService->expects(self::never())->method('unlockObject');

		$e = $this->failingCreation(['name' => 'My App', 'slug' => 'my-app', 'preset' => 'single']);

		self::assertSame('app_slug_conflict', $e->getErrorCode());
		self::assertSame('validate', $e->getFailedAtStep());
		self::assertSame('none', $e->getRollbackStatus());
		self::assertSame('An Application with slug "my-app" is being created by another request.', $e->getMessage());
		self::assertSame('locked', $e->getPrevious()?->getMessage());
	}//end testHeldSlugLockIsAConflict()

	/**
	 * An empty slug takes no lock and is refused by validation.
	 *
	 * @return void
	 */
	public function testEmptySlugTakesNoLock(): void {
		$this->objectService->expects(self::never())->method('lockObject');
		$this->objectService->expects(self::never())->method('unlockObject');

		$e = $this->failingCreation(['name' => 'My App', 'preset' => 'single']);

		self::assertSame('validate', $e->getFailedAtStep());
	}//end testEmptySlugTakesNoLock()

	/**
	 * An Application saved without a uuid rolls back and fails at create-application.
	 *
	 * @return void
	 */
	public function testApplicationWithoutUuidFails(): void {
		$this->appUuid = '';

		$e = $this->failingCreation(['name' => 'My App', 'slug' => 'my-app', 'preset' => 'single']);

		self::assertSame('wizard_rollback', $e->getErrorCode());
		self::assertSame('create-application', $e->getFailedAtStep());
		self::assertSame('Application record was not assigned a UUID by OR.', $e->getMessage());
		self::assertSame('complete', $e->getRollbackStatus());
		self::assertNull($e->getPrevious());
		self::assertSame([], $this->deleted);
	}//end testApplicationWithoutUuidFails()

	/**
	 * A duplicate-key failure on the Application save is the slug conflict, not a rollback.
	 *
	 * @return void
	 */
	public function testDuplicateKeyOnApplicationSaveIsSlugConflict(): void {
		foreach (['Duplicate entry', 'duplicate key', 'violates unique constraint', 'UNIQUE failed'] as $message) {
			$this->failSave(schema: ApplicationVersionService::APPLICATION_SCHEMA, isUpdate: false, message: $message);

			$e = $this->failingCreation(['name' => 'My App', 'slug' => 'my-app', 'preset' => 'single']);

			self::assertSame('app_slug_conflict', $e->getErrorCode(), $message);
			self::assertSame(ApplicationCreationService::SLUG_TAKEN, $e->getMessage(), $message);
			self::assertSame('validate', $e->getFailedAtStep(), $message);
		}
	}//end testDuplicateKeyOnApplicationSaveIsSlugConflict()

	/**
	 * The organisation guard's default scope is written on both Application saves.
	 *
	 * @return void
	 */
	public function testOrganisationGuardScopesTheApplication(): void {
		$guard = $this->createMock(AppOrganisationGuard::class);
		$guard->method('defaultScope')->willReturn('organisation');

		$this->service(guard: $guard)->createApplication(['name' => 'My App', 'slug' => 'my-app', 'preset' => 'single']);

		$appSaves = array_values(array_filter($this->saves, static fn (array $s): bool => $s[0] === ApplicationVersionService::APPLICATION_SCHEMA));
		self::assertCount(2, $appSaves);
		foreach ($appSaves as $save) {
			self::assertSame('organisation', $save[2]['organisationScope']);
		}
	}//end testOrganisationGuardScopesTheApplication()

	/**
	 * A failed version create rolls back the earlier version, its register and the app.
	 *
	 * @return void
	 */
	public function testSecondVersionCreateFailureRollsBackEverythingBefore(): void {
		$this->failSave(schema: ApplicationVersionService::APPLICATION_VERSION_SCHEMA, isUpdate: false, message: 'version save broke', slug: 'production');
		$this->logger->expects(self::atLeastOnce())->method('error');

		$e = $this->failingCreation(['name' => 'My App', 'slug' => 'my-app', 'preset' => 'dev-prod']);

		self::assertSame('create-version-production', $e->getFailedAtStep());
		self::assertSame('version save broke', $e->getMessage());
		self::assertSame('complete', $e->getRollbackStatus());
		self::assertSame([], $e->getOrphanedResources());
		self::assertInstanceOf(RuntimeException::class, $e->getPrevious());
		self::assertSame([ApplicationVersionService::VERSION_REGISTER_PREFIX . 'my-app-development'], $this->deletedRegisters);
		self::assertSame(['ver-development', 'app-uuid'], $this->deleted);
	}//end testSecondVersionCreateFailureRollsBackEverythingBefore()

	/**
	 * A failed register provision fails at register-provision-<slug> and tears down its version.
	 *
	 * @return void
	 */
	public function testRegisterProvisionFailureRollsBack(): void {
		$this->registerMapper = $this->createMock(RegisterMapper::class);
		$this->registerMapper->method('createFromArray')->willThrowException(new RuntimeException('no register table'));
		$this->registerMapper->method('find')->willReturnCallback(static function (string|int $id): Register {
			if (str_starts_with((string)$id, ApplicationVersionService::VERSION_REGISTER_PREFIX) === true) {
				throw new RuntimeException('not found');
			}

			return new Register();
		});

		$e = $this->failingCreation(['name' => 'My App', 'slug' => 'my-app', 'preset' => 'single']);

		self::assertSame('register-provision-production', $e->getFailedAtStep());
		self::assertSame('no register table', $e->getMessage());
		// The register was tracked, could not be found to delete, so it is orphaned.
		self::assertSame('partial', $e->getRollbackStatus());
		self::assertSame([ApplicationVersionService::VERSION_REGISTER_PREFIX . 'my-app-production'], $e->getOrphanedResources());
		self::assertSame(['ver-production', 'app-uuid'], $this->deleted);
	}//end testRegisterProvisionFailureRollsBack()

	/**
	 * Seeded schemas are merged into the register's own list and saved.
	 *
	 * @return void
	 */
	public function testSeededSchemasAreAddedToTheRegister(): void {
		$register = $this->getMockBuilder(Register::class)->disableOriginalConstructor()
			->onlyMethods(['getSchemas', 'setSchemas'])->getMock();
		$register->method('getSchemas')->willReturn([42]);
		$register->expects(self::once())->method('setSchemas')
			->with(self::callback(static fn (array $ids): bool => $ids !== [] && $ids === array_values(array_unique($ids))));
		$this->registerMapper = $this->createMock(RegisterMapper::class);
		$this->registerMapper->method('createFromArray')->willReturn($register);
		$this->registerMapper->expects(self::once())->method('update')->with($register);
		$schema = $this->getMockBuilder(Schema::class)->disableOriginalConstructor()->onlyMethods(['getId'])->getMock();
		$schema->method('getId')->willReturn(42);
		$this->schemaMapper = $this->createMock(SchemaMapper::class);
		$this->schemaMapper->method('createFromArray')->willReturn($schema);

		self::assertSame('app-uuid', $this->service()->createApplication(['name' => 'My App', 'slug' => 'my-app', 'preset' => 'single']));
	}//end testSeededSchemasAreAddedToTheRegister()

	/**
	 * A failed promotesTo wiring rolls back both versions, registers and the app, in reverse order.
	 *
	 * @return void
	 */
	public function testChainWiringFailureRollsBack(): void {
		$this->failSave(schema: ApplicationVersionService::APPLICATION_VERSION_SCHEMA, isUpdate: true, message: 'wire broke');

		$e = $this->failingCreation(['name' => 'My App', 'slug' => 'my-app', 'preset' => 'dev-prod']);

		self::assertSame('wire-chain-development-to-production', $e->getFailedAtStep());
		self::assertSame('complete', $e->getRollbackStatus());
		$prefix = ApplicationVersionService::VERSION_REGISTER_PREFIX;
		self::assertSame([$prefix . 'my-app-production', $prefix . 'my-app-development'], $this->deletedRegisters);
		self::assertSame(['ver-production', 'ver-development', 'app-uuid'], $this->deleted);
	}//end testChainWiringFailureRollsBack()

	/**
	 * A version saved without a uuid is skipped by the chain wiring.
	 *
	 * @return void
	 */
	public function testVersionWithoutUuidIsNotWired(): void {
		$this->objectService = $this->createMock(ObjectServiceInterface::class);
		$this->objectService->method('searchObjects')->willReturn([]);
		$wired = [];
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options) use (&$wired): ObjectEntity {
				$schema = (string)$options->target->schema;
				if ($schema === ApplicationVersionService::APPLICATION_VERSION_SCHEMA && $options->uuid !== null) {
					$wired[] = $object;
				}

				$id = 'app-uuid';
				if ($schema === ApplicationVersionService::APPLICATION_VERSION_SCHEMA) {
					$id = '';
				}

				$entity = $this->createMock(ObjectEntity::class);
				$entity->method('jsonSerialize')->willReturn(['id' => $id]);
				return $entity;
			}
		);

		self::assertSame('app-uuid', $this->service()->createApplication(['name' => 'My App', 'slug' => 'my-app', 'preset' => 'dev-prod']));
		self::assertSame([], $wired);
	}//end testVersionWithoutUuidIsNotWired()

	/**
	 * A failed productionVersion save fails at set-production-version.
	 *
	 * @return void
	 */
	public function testProductionVersionFailureRollsBack(): void {
		$this->failSave(schema: ApplicationVersionService::APPLICATION_SCHEMA, isUpdate: true, message: 'pointer broke');

		$e = $this->failingCreation(['name' => 'My App', 'slug' => 'my-app', 'preset' => 'single']);

		self::assertSame('set-production-version', $e->getFailedAtStep());
		self::assertSame('pointer broke', $e->getMessage());
		self::assertSame(['ver-production', 'app-uuid'], $this->deleted);
	}//end testProductionVersionFailureRollsBack()

	/**
	 * A failed route publish fails at publish-route; undeletable objects and registers are
	 * reported as orphans with their prefixes and the rollback is partial.
	 *
	 * @return void
	 */
	public function testRoutePublishFailureWithFailingRollbackIsPartial(): void {
		$this->failSave(schema: 'built-app-route', isUpdate: false, message: 'route broke');
		$this->undeletable = ['ver-production', 'app-uuid'];
		$prefix = ApplicationVersionService::VERSION_REGISTER_PREFIX;
		$this->undeletableRegisters = [$prefix . 'my-app-production'];

		$e = $this->failingCreation(['name' => 'My App', 'slug' => 'my-app', 'preset' => 'single']);

		self::assertSame('publish-route', $e->getFailedAtStep());
		self::assertSame('partial', $e->getRollbackStatus());
		self::assertSame(
			[$prefix . 'my-app-production', 'version:ver-production', 'application:app-uuid'],
			$e->getOrphanedResources()
		);
	}//end testRoutePublishFailureWithFailingRollbackIsPartial()

	/**
	 * A route saved without a uuid is not tracked, so a later failure deletes nothing for it.
	 *
	 * @return void
	 */
	public function testRouteWithoutUuidIsNotTracked(): void {
		$this->saveFailure = static fn (string $schema, ?string $uuid, array $object): ?\Throwable => null;
		$this->objectService = $this->createMock(ObjectServiceInterface::class);
		$this->objectService->method('searchObjects')->willReturn([]);
		$this->objectService->method('saveObject')->willReturnCallback(function (array $object, ObjectSaveOptions $options): ObjectEntity {
			$entity = $this->createMock(ObjectEntity::class);
			$id = ((string)$options->target->schema === 'built-app-route') ? '' : 'x-' . ($object['slug'] ?? 'app');
			$entity->method('jsonSerialize')->willReturn(['id' => $id]);
			return $entity;
		});

		self::assertSame('x-my-app', $this->service()->createApplication(['name' => 'My App', 'slug' => 'my-app', 'preset' => 'single']));
	}//end testRouteWithoutUuidIsNotTracked()

	/**
	 * A custom chain without versions, with a non-list versions value, or with non-array entries is refused.
	 *
	 * @return void
	 */
	public function testCustomChainWithoutUsableVersionsIsRefused(): void {
		foreach ([['versions' => 'nope'], ['versions' => ['x', 3]], []] as $extra) {
			$e = $this->failingCreation(['name' => 'My App', 'slug' => 'my-app', 'preset' => 'custom'] + $extra);

			self::assertSame('validate', $e->getFailedAtStep());
			self::assertSame('At least one version is required.', $e->getMessage());
		}

		self::assertSame([], $this->saves);
	}//end testCustomChainWithoutUsableVersionsIsRefused()

	/**
	 * An application without a name is refused at validation, before its slug is looked at.
	 *
	 * @return void
	 */
	public function testApplicationWithoutANameIsRefused(): void {
		$e = $this->failingCreation(['name' => '', 'slug' => 'my-app', 'preset' => 'custom']);

		self::assertSame('validate', $e->getFailedAtStep());
		self::assertSame('validation_error', $e->getErrorCode());
		self::assertSame('Application name must not be empty.', $e->getMessage());
		self::assertSame([], $this->saves);
	}//end testApplicationWithoutANameIsRefused()

	/**
	 * A version without a name, or with a bad slug, is refused at validation.
	 *
	 * @return void
	 */
	public function testBadVersionDefinitionIsRefused(): void {
		$e = $this->failingCreation(['name' => 'A', 'slug' => 'my-app', 'preset' => 'custom', 'versions' => [['name' => '', 'slug' => 'dev']]]);
		self::assertSame('Version name must not be empty.', $e->getMessage());
		self::assertSame('validation_error', $e->getErrorCode());

		$e = $this->failingCreation(['name' => 'A', 'slug' => 'my-app', 'preset' => 'custom', 'versions' => [['name' => 'Dev', 'slug' => 'Bad Slug!']]]);
		self::assertSame('validate', $e->getFailedAtStep());
		self::assertNotSame('', $e->getMessage());
		self::assertSame([], $this->saves);
	}//end testBadVersionDefinitionIsRefused()

	/**
	 * An existing app with the slug is a conflict; a broken uniqueness check is a hard failure.
	 *
	 * @return void
	 */
	public function testSlugUniquenessCheck(): void {
		$this->objectService = $this->createMock(ObjectServiceInterface::class);
		$this->objectService->method('searchObjects')->willReturn([['slug' => 'my-app']]);
		$e = $this->failingCreation(['name' => 'A', 'slug' => 'my-app', 'preset' => 'single']);
		self::assertSame('app_slug_conflict', $e->getErrorCode());
		self::assertSame(ApplicationCreationService::SLUG_TAKEN, $e->getMessage());

		$this->objectService = $this->createMock(ObjectServiceInterface::class);
		$this->objectService->method('searchObjects')->willThrowException(new RuntimeException('db down'));
		$this->objectService->expects(self::never())->method('saveObject');
		$e = $this->failingCreation(['name' => 'A', 'slug' => 'my-app', 'preset' => 'single']);
		self::assertSame('slug_check_failed', $e->getErrorCode());
		self::assertSame('Could not verify slug uniqueness: db down', $e->getMessage());
		self::assertSame('none', $e->getRollbackStatus());
	}//end testSlugUniquenessCheck()

	/**
	 * A database whose pages cannot be built rolls back the Application at build-database-manifest.
	 *
	 * @return void
	 */
	public function testDatabaseManifestFailureRollsBack(): void {
		$databases = $this->createMock(ConnectedDatabaseReader::class);
		$databases->method('read')->willReturn(['register' => 'permits-db', 'label' => 'Permits', 'writable' => false, 'schemas' => []]);
		$builder = $this->createMock(DatabaseManifestBuilder::class);
		$builder->method('build')->willThrowException(new \InvalidArgumentException('no tables'));

		$e = $this->failingCreation(
			['name' => 'A', 'slug' => 'my-app', 'preset' => 'single', 'fromDatabase' => ['register' => 'permits-db', 'schemas' => ['permits']]],
			$this->service(sources: new AppStartSources(databases: $databases, databaseManifests: $builder))
		);

		self::assertSame('build-database-manifest', $e->getFailedAtStep());
		self::assertSame('no tables', $e->getMessage());
		self::assertSame(['app-uuid'], $this->deleted);
	}//end testDatabaseManifestFailureRollsBack()

	/**
	 * The file block that is read by the spreadsheet source.
	 *
	 * @return array<string,mixed>
	 */
	private static function readFile(): array {
		return [
			'name' => 'permits.csv',
			'format' => 'csv',
			'extension' => 'csv',
			'bytes' => "a\n1\n",
			'columns' => ['a'],
			'schema' => ['slug' => 'permits', 'title' => 'Permits', 'properties' => ['a' => ['type' => 'string']]],
		];
	}//end readFile()

	/**
	 * A spreadsheet source mock that reads the permits file.
	 *
	 * @return SpreadsheetAppSource&MockObject
	 */
	private function spreadsheets(): SpreadsheetAppSource&MockObject {
		$spreadsheets = $this->createMock(SpreadsheetAppSource::class);
		$spreadsheets->method('read')->willReturn(self::readFile());
		return $spreadsheets;
	}//end spreadsheets()

	/**
	 * Database and spreadsheet together are refused before anything is saved.
	 *
	 * @return void
	 */
	public function testDatabaseAndFileTogetherAreRefused(): void {
		$databases = $this->createMock(ConnectedDatabaseReader::class);
		$databases->method('read')->willReturn(['register' => 'permits-db', 'label' => 'Permits', 'writable' => false, 'schemas' => []]);

		$e = $this->failingCreation(
			[
				'name' => 'A',
				'slug' => 'my-app',
				'preset' => 'single',
				'fromDatabase' => ['register' => 'permits-db', 'schemas' => ['permits']],
				'fromFile' => ['name' => 'p.csv', 'content' => 'YQ=='],
			],
			$this->service(sources: new AppStartSources(databases: $databases, spreadsheets: $this->spreadsheets()))
		);

		self::assertSame('validate', $e->getFailedAtStep());
		self::assertSame('Start from a database or from a spreadsheet, not both.', $e->getMessage());
		self::assertSame([], $this->saves);
	}//end testDatabaseAndFileTogetherAreRefused()

	/**
	 * A spreadsheet whose pages cannot be built rolls back at build-file-manifest.
	 *
	 * @return void
	 */
	public function testFileManifestFailureRollsBack(): void {
		$builder = $this->createMock(DatabaseManifestBuilder::class);
		$builder->method('build')->willThrowException(new RuntimeException('bad header'));

		$e = $this->failingCreation(
			['name' => 'A', 'slug' => 'my-app', 'preset' => 'single', 'fromFile' => ['name' => 'p.csv', 'content' => 'YQ==']],
			$this->service(sources: new AppStartSources(databaseManifests: $builder, spreadsheets: $this->spreadsheets()))
		);

		self::assertSame('build-file-manifest', $e->getFailedAtStep());
		self::assertSame('bad header', $e->getMessage());
		self::assertSame(['app-uuid'], $this->deleted);
	}//end testFileManifestFailureRollsBack()

	/**
	 * A failing undo and an undeletable schema are orphans; a schema that is gone is skipped.
	 *
	 * @return void
	 */
	public function testFileRollbackReportsUndoAndSchemaOrphans(): void {
		$spreadsheets = $this->spreadsheets();
		$spreadsheets->method('import')->willReturn(['created' => 0, 'errors' => [['error' => ' row 2 bad ']], 'importJobId' => 'job-1']);
		$spreadsheets->expects(self::once())->method('undo')->with('job-1')->willReturn(false);
		$this->schemaMapper = $this->createMock(SchemaMapper::class);
		$this->schemaMapper->method('createFromArray')->willReturn(new Schema());
		$this->schemaMapper->method('find')->willReturnCallback(static function (string|int $slug): Schema {
			$schema = new Schema();
			$schema->setSlug((string)$slug);
			return $schema;
		});
		$this->schemaMapper->method('delete')->willThrowException(new RuntimeException('schema in use'));

		$e = $this->failingCreation(
			['name' => 'A', 'slug' => 'my-app', 'preset' => 'single', 'fromFile' => ['name' => 'p.csv', 'content' => 'YQ==']],
			$this->service(sources: new AppStartSources(spreadsheets: $spreadsheets))
		);

		self::assertSame('import-file', $e->getFailedAtStep());
		self::assertSame('The file could not be imported: 1 row(s) were refused. row 2 bad', $e->getMessage());
		self::assertSame('partial', $e->getRollbackStatus());
		self::assertSame(['import:job-1', 'schema:my-app-production-permits'], $e->getOrphanedResources());
	}//end testFileRollbackReportsUndoAndSchemaOrphans()

	/**
	 * A schema the rollback cannot find any more is skipped, not orphaned.
	 *
	 * @return void
	 */
	public function testFileRollbackSkipsAMissingSchema(): void {
		$spreadsheets = $this->spreadsheets();
		$spreadsheets->method('import')->willThrowException(new RuntimeException('importer down'));
		$spreadsheets->expects(self::never())->method('undo');
		$this->schemaMapper = $this->createMock(SchemaMapper::class);
		$this->schemaMapper->method('createFromArray')->willReturn(new Schema());
		$lookups = 0;
		$this->schemaMapper->method('find')->willReturnCallback(static function (string|int $slug) use (&$lookups): Schema {
			if ($slug === 'my-app-production-permits') {
				$lookups++;
			}

			if ($lookups > 1) {
				throw new RuntimeException('gone');
			}

			return new Schema();
		});
		$this->schemaMapper->expects(self::never())->method('delete');

		$e = $this->failingCreation(
			['name' => 'A', 'slug' => 'my-app', 'preset' => 'single', 'fromFile' => ['name' => 'p.csv', 'content' => 'YQ==']],
			$this->service(sources: new AppStartSources(spreadsheets: $spreadsheets))
		);

		self::assertSame('import-file', $e->getFailedAtStep());
		self::assertSame('The file could not be imported: importer down', $e->getMessage());
		self::assertSame('complete', $e->getRollbackStatus());
	}//end testFileRollbackSkipsAMissingSchema()

	/**
	 * substituteVersionContext leaves a manifest without pages alone and skips non-array pages.
	 *
	 * @return void
	 */
	public function testSubstituteVersionContextSkipsWhatIsNotAPage(): void {
		$service = $this->service();
		self::assertSame(['menu' => []], (new VersionManifestContext())->substituteVersionContext(manifest: ['menu' => []], registerSlug: 'r', schemaSlugPrefix: 'p-'));
		self::assertSame(['pages' => 'x'], (new VersionManifestContext())->substituteVersionContext(manifest: ['pages' => 'x'], registerSlug: 'r', schemaSlugPrefix: 'p-'));

		$result = (new VersionManifestContext())->substituteVersionContext(
			manifest: ['pages' => ['loose', ['id' => 'NoConfig'], ['id' => 'P', 'config' => ['register' => '{registerSlug}', 'schema' => 's']]]],
			registerSlug: 'r',
			schemaSlugPrefix: 'p-'
		);
		self::assertSame('loose', $result['pages'][0]);
		self::assertSame(['id' => 'NoConfig'], $result['pages'][1]);
		self::assertSame(['register' => 'r', 'schema' => 'p-s'], $result['pages'][2]['config']);
	}//end testSubstituteVersionContextSkipsWhatIsNotAPage()

	/**
	 * Without a session user the Application is owned by `user:unknown`.
	 *
	 * @return void
	 */
	public function testNoSessionUserOwnsAsUnknown(): void {
		$this->userSession = $this->createMock(IUserSession::class);
		$this->userSession->method('getUser')->willReturn(null);

		$this->service()->createApplication(['name' => 'My App', 'slug' => 'my-app', 'preset' => 'single']);

		self::assertSame(['user:unknown'], $this->saves[0][2]['permissions']['owners']);
	}//end testNoSessionUserOwnsAsUnknown()

	/**
	 * On an OpenRegister whose LockRequest has no advisory field the slug lock asks
	 * for a plain lock, which OpenRegister turns into an advisory one when no object
	 * matches the key; with the field it asks for the advisory lock directly.
	 *
	 * @return void
	 */
	public function testTheSlugLockAsksForAdvisoryOnlyWhereOpenRegisterSupportsIt(): void {
		$build = new \ReflectionMethod(ApplicationCreationService::class, 'slugLockRequest');

		$legacy = $build->invoke(null, 'createApp:my-app', false);
		self::assertSame('createApp:my-app', $legacy->identifier);
		self::assertSame('buildiq.createApplication', $legacy->process);
		self::assertSame(10, $legacy->duration);
		self::assertFalse($legacy->advisory);

		$current = $build->invoke(null, 'createApp:my-app', true);
		self::assertTrue($current->advisory);
	}//end testTheSlugLockAsksForAdvisoryOnlyWhereOpenRegisterSupportsIt()
}//end class
