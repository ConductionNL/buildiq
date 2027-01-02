<?php

/**
 * Coverage tests for VersionPromotionService: wipe/copy row shapes, failure
 * persistence and lock handling.
 *
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Exception\PromotionFailedException;
use OCA\Buildiq\Exception\VersionLockedException;
use OCA\Buildiq\Exception\VersionPromotionException;
use OCA\Buildiq\Service\RegisterRowReader;
use OCA\Buildiq\Service\ReleaseTestGate;
use OCA\Buildiq\Service\Promotion\ProductionPromotionGuard;
use OCA\Buildiq\Service\Promotion\PromotionFailureRecorder;
use OCA\Buildiq\Service\Promotion\PromotionRowShape;
use OCA\Buildiq\Service\Promotion\RegisterRowCopier;
use OCA\Buildiq\Service\Promotion\VersionRecordStore;
use OCA\Buildiq\Service\VersionPromotionService;
use OCA\Buildiq\Service\VersionSchemaCarrier;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Promotion paths the scenario tests do not reach.
 */
#[CoversClass(VersionPromotionService::class)]
#[UsesClass(PromotionFailedException::class)]
#[UsesClass(VersionLockedException::class)]
#[UsesClass(VersionPromotionException::class)]
#[UsesClass(\OCA\Buildiq\Exception\InvalidStrategyException::class)]
final class VersionPromotionServiceGapsCoverageTest extends TestCase {

	private LoggerInterface&MockObject $logger;

	private ObjectServiceInterface&MockObject $objects;

	private RegisterMapper&MockObject $registers;

	private VersionSchemaCarrier&MockObject $carrier;

	private RegisterRowReader&MockObject $rows;

	/**
	 * Versions and applications the object service finds, by id.
	 *
	 * @var array<string, array<string,mixed>>
	 */
	private array $stored = [];

	/**
	 * Mock the collaborators; find() answers from $stored.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->logger    = $this->createMock(LoggerInterface::class);
		$this->objects   = $this->createMock(ObjectServiceInterface::class);
		$this->registers = $this->createMock(RegisterMapper::class);
		$this->carrier   = $this->createMock(VersionSchemaCarrier::class);
		$this->rows      = $this->createMock(RegisterRowReader::class);
		$this->carrier->method('carrySchemas')->willReturn(['schemaIds' => ['src-schema' => 'tgt-schema']]);
		$this->registers->method('find')->willReturn(new Register());
		$this->stored = [
			'app-1' => ['id' => 'app-1', 'productionVersion' => 'v-prod'],
			'v-tgt' => ['id' => 'v-tgt', 'register' => 'tgt-reg', 'semver' => '1.0.0'],
		];
		$this->objects->method('find')->willReturnCallback(function (string|int $id): ?ObjectEntity {
			if (isset($this->stored[$id]) === false) {
				return null;
			}

			if ($this->stored[$id] === ['throw' => true]) {
				throw new RuntimeException('unreadable');
			}

			return self::entity($this->stored[$id]);
		});
	}//end setUp()

	/**
	 * An entity carrying the payload.
	 *
	 * @param array<string,mixed> $payload The payload.
	 *
	 * @return ObjectEntity
	 */
	private static function entity(array $payload): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setObject($payload);
		return $entity;
	}//end entity()

	/**
	 * The service under test.
	 *
	 * @return VersionPromotionService
	 */
	private function service(): VersionPromotionService {
		$store = new VersionRecordStore(objectService: $this->objects, logger: $this->logger, rows: new PromotionRowShape(logger: $this->logger));
		return new VersionPromotionService(
			schemaCarrier: $this->carrier,
			store: $store,
			copier: new RegisterRowCopier(objectService: $this->objects, registerMapper: $this->registers, rowReader: $this->rows, rows: new PromotionRowShape(logger: $this->logger)),
			guard: new ProductionPromotionGuard(store: $store, testGate: $this->createMock(ReleaseTestGate::class)),
			failures: new PromotionFailureRecorder(logger: $this->logger, store: $store),
		);
	}//end service()

	/**
	 * A source version.
	 *
	 * @param array<string,mixed> $over Overrides.
	 *
	 * @return array<string,mixed>
	 */
	private static function source(array $over = []): array {
		return array_merge(['id' => 'v-src', 'application' => 'app-1', 'promotesTo' => 'v-tgt', 'register' => 'src-reg'], $over);
	}//end source()

	/**
	 * Empty-start on a target without a register wipes nothing; a failing unlock is only a warning.
	 *
	 * @return void
	 */
	public function testEmptyStartWithoutRegisterAndUnlockFailure(): void {
		$this->stored['v-tgt'] = ['id' => 'v-tgt', 'semver' => '1.0.0', 'manifest' => ['version' => 'old']];
		$this->rows->expects($this->never())->method('rowsInRegister');
		$this->objects->expects($this->never())->method('deleteObject');
		$this->carrier->expects($this->never())->method('rewriteManifestWiring');
		$this->objects->method('unlockObject')->willThrowException(new RuntimeException('gone'));
		$this->logger->expects($this->once())->method('warning')
			->with('Buildiq: failed to release lock on target v-tgt: gone');
		$this->objects->expects($this->once())->method('saveObject')
			->with($this->callback(static fn (array $o): bool => $o['status'] === 'published' && $o['semver'] === '1.0.0' && $o['manifest'] === ['version' => 'old']))
			->willReturnCallback(static fn (array $o): ObjectEntity => self::entity($o));

		$result = $this->service()->promote(source: self::source(['register' => '']), strategy: VersionPromotionService::STRATEGY_EMPTY_START);

		self::assertSame('published', $result['status']);
	}//end testEmptyStartWithoutRegisterAndUnlockFailure()

	/**
	 * The wipe reads uuids from arrays, getUuid(), jsonSerialize(), and skips rows without one.
	 *
	 * @return void
	 */
	public function testWipeReadsUuidFromEveryRowShape(): void {
		$withUuid = self::entity([]);
		$withUuid->setUuid('r-entity');
		$serialisable = new class() implements \JsonSerializable {
			/**
			 * @return array<string,string>
			 */
			public function jsonSerialize(): array {
				return ['uuid' => 'r-json'];
			}//end jsonSerialize()
		};
		$this->rows->method('rowsInRegister')->willReturn([
			['uuid' => 'r-array'],
			['title' => 'no id'],
			$withUuid,
			$serialisable,
			new \stdClass(),
		]);
		$deleted = [];
		$this->objects->method('deleteObject')->willReturnCallback(static function (ObjectDeletion $d) use (&$deleted): bool {
			$deleted[] = $d->uuid;
			return true;
		});
		$this->objects->method('saveObject')->willReturnCallback(static fn (array $o): ObjectEntity => self::entity($o));

		$this->service()->promote(source: self::source(), strategy: VersionPromotionService::STRATEGY_EMPTY_START);

		self::assertSame(['r-array', 'r-entity', 'r-json'], $deleted);
	}//end testWipeReadsUuidFromEveryRowShape()

	/**
	 * Copying skips a source without a register, and a source with no rows copies nothing.
	 *
	 * @return void
	 */
	public function testCopySkipsWithoutRegisterOrRows(): void {
		$this->rows->method('rowsInRegister')->willReturn([]);
		$this->objects->expects($this->exactly(2))->method('saveObject')
			->with($this->callback(static fn (array $o): bool => $o['id'] === 'v-tgt'))
			->willReturnCallback(static fn (array $o): ObjectEntity => self::entity($o));
		$this->objects->expects($this->never())->method('deleteObject');
		$service = $this->service();

		$service->promote(source: self::source(['register' => '']), strategy: VersionPromotionService::STRATEGY_START_WITH_SOURCE_DATA);
		$service->promote(source: self::source(), strategy: VersionPromotionService::STRATEGY_START_WITH_SOURCE_DATA);
	}//end testCopySkipsWithoutRegisterOrRows()

	/**
	 * Copied rows are normalised from arrays, getObject() and nothing; the schema comes from @self or getSchema().
	 *
	 * @return void
	 */
	public function testCopyNormalisesRowShapes(): void {
		$throwingSchema = new class() {
			/**
			 * @return array<string,string>
			 */
			public function getObject(): array {
				return ['title' => 'inner'];
			}//end getObject()

			/**
			 * @return string
			 */
			public function getSchema(): string {
				throw new RuntimeException('no schema');
			}//end getSchema()
		};
		$schemaHint = new class() {
			/**
			 * @return string
			 */
			public function getSchema(): string {
				return 'src-schema';
			}//end getSchema()
		};
		// Source rows on the first read; the target is already empty on the wipe read.
		$this->rows->method('rowsInRegister')->willReturnOnConsecutiveCalls(
			[],
			[
				['id' => 'r1', 'uuid' => 'r1', '@self' => ['schema' => 'src-schema'], 'title' => 'a'],
				$throwingSchema,
				$schemaHint,
			]
		);
		$this->logger->expects($this->once())->method('debug')->with('Buildiq: extractSchemaSlug fallthrough: no schema');
		$copies = [];
		$this->objects->method('saveObject')->willReturnCallback(
			static function (array $o, ObjectSaveOptions $options) use (&$copies): ObjectEntity {
				if (($o['id'] ?? null) !== 'v-tgt') {
					$copies[] = [$o, $options->target->register, $options->target->schema];
				}

				return self::entity($o);
			}
		);

		$this->service()->promote(source: self::source(), strategy: VersionPromotionService::STRATEGY_START_WITH_SOURCE_DATA);

		self::assertSame(
			[
				[['title' => 'a'], 'tgt-reg', 'tgt-schema'],
				[['title' => 'inner'], 'tgt-reg', null],
				[[], 'tgt-reg', 'tgt-schema'],
			],
			$copies
		);
	}//end testCopyNormalisesRowShapes()

	/**
	 * A failing strategy archives the target (resetting a malformed _self) and reports the failure.
	 *
	 * @return void
	 */
	public function testFailureArchivesTarget(): void {
		$this->stored['v-tgt'] = ['id' => 'v-tgt', '_self' => 'broken'];
		$this->carrier = $this->createMock(VersionSchemaCarrier::class);
		$this->carrier->method('carrySchemas')->willThrowException(new RuntimeException('carry failed'));
		$this->objects->expects($this->once())->method('saveObject')
			->with($this->callback(static fn (array $o): bool => $o['status'] === 'archived'
				&& array_keys($o['_self']) === ['promotionFailedAt']))
			->willReturnCallback(static fn (array $o): ObjectEntity => self::entity($o));

		try {
			$this->service()->promote(source: self::source(), strategy: VersionPromotionService::STRATEGY_MIGRATE_EXISTING_DATA);
			self::fail('No PromotionFailedException');
		} catch (PromotionFailedException $e) {
			self::assertSame('carry failed', $e->getMessage());
		}
	}//end testFailureArchivesTarget()

	/**
	 * When the archived flip cannot be persisted it is logged, and the original failure still surfaces.
	 *
	 * @return void
	 */
	public function testFailureWhosePersistFailsIsLogged(): void {
		$this->carrier = $this->createMock(VersionSchemaCarrier::class);
		$this->carrier->method('carrySchemas')->willThrowException(new RuntimeException('carry failed'));
		$this->objects->method('saveObject')->willThrowException(new RuntimeException('disk full'));
		$messages = [];
		$this->logger->method('error')->willReturnCallback(static function (string $m) use (&$messages): void {
			$messages[] = $m;
		});

		$this->expectException(PromotionFailedException::class);
		try {
			$this->service()->promote(source: self::source(), strategy: VersionPromotionService::STRATEGY_MIGRATE_EXISTING_DATA);
		} finally {
			self::assertSame(
				[
					'Buildiq: promotion failed (strategy migrate-existing-data, target v-tgt): carry failed',
					'Buildiq: failed to persist archived flip for target v-tgt: disk full',
				],
				$messages
			);
		}
	}//end testFailureWhosePersistFailsIsLogged()

	/**
	 * A lock that cannot be taken reports no holder when the target cannot be re-read or has no lock.
	 *
	 * @return void
	 */
	public function testLockedWithoutLockMetadata(): void {
		$this->objects->method('lockObject')->willThrowException(new RuntimeException('locked'));
		$this->objects->expects($this->never())->method('saveObject');
		$service = $this->service();

		// The target cannot be found at all, so there is no @self.locked to read.
		unset($this->stored['v-tgt']);
		try {
			$service->promote(source: self::source(), strategy: VersionPromotionService::STRATEGY_EMPTY_START);
			self::fail('No VersionLockedException');
		} catch (VersionLockedException $e) {
			self::assertNull($e->getLockedBy());
			self::assertNull($e->getExpiresAt());
		}
	}//end testLockedWithoutLockMetadata()

	/**
	 * A target that cannot be re-read for its lock is logged at debug and reports no holder.
	 *
	 * @return void
	 */
	public function testLockLookupFailure(): void {
		$calls = 0;
		$this->objects = $this->createMock(ObjectServiceInterface::class);
		$this->objects->method('find')->willReturnCallback(function (string|int $id) use (&$calls): ObjectEntity {
			if ($id === 'v-tgt' && ++$calls > 1) {
				throw new RuntimeException('unreadable');
			}

			return self::entity($this->stored[$id]);
		});
		$this->objects->method('lockObject')->willThrowException(new RuntimeException('locked'));
		$this->logger->expects($this->once())->method('debug')->with('Buildiq: lock lookup for v-tgt failed: unreadable');

		try {
			$this->service()->promote(source: self::source(), strategy: VersionPromotionService::STRATEGY_EMPTY_START);
			self::fail('No VersionLockedException');
		} catch (VersionLockedException $e) {
			self::assertNull($e->getLockedBy());
		}
	}//end testLockLookupFailure()

	/**
	 * A strategy that fails inside promote() surfaces as the PromotionFailedException
	 * runStrategy() raised, not wrapped a second time, and the target lock is still released.
	 *
	 * @return void
	 */
	public function testAFailedStrategyIsRethrownAndTheLockReleased(): void {
		$this->stored['v-tgt'] = ['id' => 'v-tgt', 'semver' => '1.0.0'];
		$this->carrier = $this->createMock(VersionSchemaCarrier::class);
		$this->carrier->method('carrySchemas')->willThrowException(new RuntimeException('carry failed'));
		$saved = [];
		$this->objects->method('saveObject')->willReturnCallback(static function (array $object) use (&$saved): ObjectEntity {
			$saved[] = $object;
			return self::entity($object);
		});
		// One failure, handled once: a second wrap would log and archive again.
		$this->logger->expects($this->once())->method('error');
		$this->objects->expects($this->once())->method('lockObject');
		$this->objects->expects($this->once())->method('unlockObject');

		try {
			$this->service()->promote(self::source(), VersionPromotionService::STRATEGY_EMPTY_START);
			self::fail('No PromotionFailedException');
		} catch (PromotionFailedException $e) {
			self::assertSame('carry failed', $e->getMessage());
			self::assertSame(RuntimeException::class, get_class($e->getPrevious()));
			self::assertSame('carry failed', $e->getPrevious()->getMessage());
		}

		self::assertCount(1, $saved);
		self::assertSame('archived', $saved[0]['status']);
	}//end testAFailedStrategyIsRethrownAndTheLockReleased()

	/**
	 * A strategy runStrategy() has no branch for fails the promotion: the
	 * target is archived and the caller gets a PromotionFailedException.
	 *
	 * @return void
	 */
	public function testAnUnhandledStrategyFailsThePromotion(): void {
		$saved = [];
		$this->objects->method('saveObject')->willReturnCallback(function (array $object) use (&$saved): ObjectEntity {
			$saved[] = $object;
			return self::entity($object);
		});

		$run = new \ReflectionMethod(VersionPromotionService::class, 'runStrategy');
		try {
			$run->invoke($this->service(), 'bogus', self::source(), ['id' => 'v-tgt']);
			self::fail('No PromotionFailedException');
		} catch (PromotionFailedException $e) {
			self::assertInstanceOf(\OCA\Buildiq\Exception\InvalidStrategyException::class, $e->getPrevious());
			self::assertStringContainsString('Unhandled strategy "bogus"', $e->getMessage());
		}

		self::assertCount(1, $saved);
		self::assertSame('archived', $saved[0]['status']);
	}//end testAnUnhandledStrategyFailsThePromotion()
}//end class
