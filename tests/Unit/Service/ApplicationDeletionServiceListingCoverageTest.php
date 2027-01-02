<?php

/**
 * Coverage tests for ApplicationDeletionService: failing listings and entity-shaped listing rows.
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

use JsonSerializable;
use OCA\Buildiq\Service\ApplicationDeletionRun;
use OCA\Buildiq\Service\ApplicationDeletionService;
use OCA\Buildiq\Service\ApplicationVersionService;
use OCA\Buildiq\Service\RegisterStore;
use OCA\Buildiq\Service\SchemaReferenceResolver;
use OCA\Buildiq\Service\VersionRegister;
use OCA\Buildiq\Service\VersionRegisterTeardown;
use OCA\Buildiq\Service\VersionSchemaLocator;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Service\RegisterService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Pins that a listing that throws is logged and orphaned rather than aborting
 * the teardown, and that entity-shaped rows are read through jsonSerialize().
 */
#[CoversClass(ApplicationDeletionService::class)]
#[UsesClass(ApplicationDeletionRun::class)]
#[UsesClass(RegisterStore::class)]
#[UsesClass(SchemaReferenceResolver::class)]
#[UsesClass(VersionRegister::class)]
#[UsesClass(VersionSchemaLocator::class)]
#[UsesClass(ObjectRecord::class)]
#[UsesClass(\OCA\Buildiq\Service\RegisterObjectPurger::class)]
class ApplicationDeletionServiceListingCoverageTest extends TestCase {

	/**
	 * The object service double.
	 *
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface&MockObject $objects;

	/**
	 * The register mapper double.
	 *
	 * @var RegisterMapper&MockObject
	 */
	private RegisterMapper&MockObject $registerMapper;

	/**
	 * The logger double.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * Every uuid deleteObject() was asked to delete.
	 *
	 * @var list<string>
	 */
	private array $deleted = [];

	/**
	 * Every error logged: [template, context].
	 *
	 * @var list<array{0:string,1:array<string,mixed>}>
	 */
	private array $errors = [];

	/**
	 * Wire the doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->deleted = [];
		$this->errors = [];
		$this->objects = $this->createMock(ObjectServiceInterface::class);
		$this->objects->method('deleteObject')->willReturnCallback(
			function (ObjectDeletion $deletion): bool {
				$this->deleted[] = $deletion->uuid;
				return true;
			}
		);
		$this->registerMapper = $this->createMock(RegisterMapper::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->logger->method('error')->willReturnCallback(
			function (string $message, array $context = []): void {
				$this->errors[] = [$message, $context];
			}
		);
	}//end setUp()

	/**
	 * When the version and route listings throw, both are logged and the Application itself is still deleted.
	 *
	 * @return void
	 */
	public function testFailingChildListingsAreLoggedAndTheAppIsStillDeleted(): void {
		$this->objects->method('findAll')->willThrowException(new RuntimeException('index down'));

		$orphaned = $this->service()->deleteApplication(appUuid: 'u-app', appSlug: 'demo');

		self::assertSame([], $orphaned);
		self::assertSame(['u-app'], $this->deleted);
		self::assertSame(
			[
				['schema' => ApplicationVersionService::APPLICATION_VERSION_SCHEMA, 'message' => 'index down'],
				['schema' => 'built-app-route', 'message' => 'index down'],
			],
			array_column($this->errors, 1)
		);
		self::assertSame('Buildiq: deleteApplication failed to query {schema}: {message}', $this->errors[0][0]);
	}//end testFailingChildListingsAreLoggedAndTheAppIsStillDeleted()

	/**
	 * Version rows that arrive as entities are read through jsonSerialize(); a row that serialises to no array is dropped.
	 *
	 * @return void
	 */
	public function testEntityShapedVersionRowsAreDeleted(): void {
		$this->objects->method('findAll')->willReturnCallback(
			function (array $config): array {
				if ($config['filters']['schema'] === ApplicationVersionService::APPLICATION_VERSION_SCHEMA) {
					return [$this->serialising(data: ['id' => 'v-entity']), $this->serialising(data: 'not-an-array'), ['id' => 'v-array']];
				}

				return [];
			}
		);

		$this->service()->deleteApplication(appUuid: 'u-app', appSlug: 'demo');

		self::assertSame(['v-entity', 'v-array', 'u-app'], $this->deleted);
	}//end testEntityShapedVersionRowsAreDeleted()

	/**
	 * A register whose object listing throws is orphaned as register-objects, and the teardown goes on.
	 *
	 * @return void
	 */
	public function testAFailingRegisterListingOrphansItsObjects(): void {
		$register = new Register();
		$register->setSchemas([7]);
		$this->registerMapper->method('find')->willReturn($register);
		$this->objects->method('findAll')->willReturnCallback(
			static function (array $config): array {
				$schema = $config['filters']['schema'];
				if ($schema === ApplicationVersionService::APPLICATION_VERSION_SCHEMA) {
					return [['id' => 'v1', 'register' => 'reg-demo']];
				}

				if ($schema === 'built-app-route') {
					return [];
				}

				throw new RuntimeException('cannot list');
			}
		);

		$orphaned = $this->service()->deleteApplicationAndData(appUuid: 'u-app', appSlug: 'demo');

		self::assertContains('register-objects:reg-demo', $orphaned);
		self::assertSame(['v1', 'u-app'], $this->deleted);
		self::assertContains(['slug' => 'reg-demo', 'schema' => '7', 'message' => 'cannot list'], array_column($this->errors, 1));
	}//end testAFailingRegisterListingOrphansItsObjects()

	/**
	 * Purged rows without an id are skipped; an entity's `@self.id` is used; a scalar row is skipped.
	 *
	 * @return void
	 */
	public function testPurgeReadsIdsFromEntitiesAndSkipsRowsWithout(): void {
		$register = new Register();
		$register->setSchemas([7]);
		$this->registerMapper->method('find')->willReturn($register);
		$round = 0;
		$this->objects->method('findAll')->willReturnCallback(
			function (array $config) use (&$round): array {
				$schema = $config['filters']['schema'];
				if ($schema === ApplicationVersionService::APPLICATION_VERSION_SCHEMA) {
					return [['id' => 'v1', 'register' => 'reg-demo']];
				}

				if ($schema === 'built-app-route') {
					return [];
				}

				$round++;
				if ($round > 1) {
					return [];
				}

				return [
					['@self' => []],
					$this->serialising(data: ['@self' => ['id' => 'obj-entity']]),
					$this->serialising(data: 'scalar'),
					'just-a-string',
				];
			}
		);

		$orphaned = $this->service()->deleteApplicationAndData(appUuid: 'u-app', appSlug: 'demo');

		self::assertSame([], $orphaned);
		self::assertSame(['obj-entity', 'v1', 'u-app'], $this->deleted);
		self::assertSame(2, $round);
	}//end testPurgeReadsIdsFromEntitiesAndSkipsRowsWithout()

	/**
	 * An object whose jsonSerialize() returns the given value.
	 *
	 * @param mixed $data The serialised value.
	 *
	 * @return JsonSerializable
	 */
	private function serialising(mixed $data): JsonSerializable {
		return new class($data) implements JsonSerializable {
			/**
			 * Constructor.
			 *
			 * @param mixed $data The serialised value.
			 */
			public function __construct(private readonly mixed $data) {
			}

			/**
			 * The serialised value.
			 *
			 * @return mixed
			 */
			public function jsonSerialize(): mixed {
				return $this->data;
			}
		};
	}//end serialising()

	/**
	 * The service over the doubles.
	 *
	 * @return ApplicationDeletionService
	 */
	private function service(): ApplicationDeletionService {
		$schemaMapper = $this->createMock(SchemaMapper::class);

		return new ApplicationDeletionService(
			store: new RegisterStore(objectService: $this->objects, registerMapper: $this->registerMapper, schemaMapper: $schemaMapper),
			teardown: new VersionRegisterTeardown(
				registerMapper: $this->registerMapper,
				schemaMapper: $schemaMapper,
				registerService: $this->createMock(RegisterService::class),
				schemaReferences: new SchemaReferenceResolver(registerMapper: $this->registerMapper, schemaMapper: $schemaMapper),
				logger: $this->logger,
			),
			schemaLocator: new VersionSchemaLocator(registerMapper: $this->registerMapper, schemaMapper: $schemaMapper, logger: $this->logger),
			logger: $this->logger,
		);
	}//end service()
}//end class
