<?php

/**
 * Tests for DocumentRecordAccess: the OpenRegister reads and writes of document generation.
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

use OCA\Buildiq\Service\DocumentRecordAccess;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Contract\ObjectEntityInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The owning Application of a document run and the attachment reference write.
 */
#[CoversClass(DocumentRecordAccess::class)]
final class DocumentRecordAccessTest extends TestCase {
	/**
	 * The object service double.
	 *
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface $objects;

	/**
	 * The logger double.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface $logger;

	/**
	 * The access under test.
	 *
	 * @var DocumentRecordAccess
	 */
	private DocumentRecordAccess $access;

	/**
	 * Build the access over doubles that resolve the register and schema ids.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objects = $this->createMock(ObjectServiceInterface::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$register = $this->createMock(Register::class);
		$register->method('getId')->willReturn(7);
		$schema = $this->createMock(Schema::class);
		$schema->method('getId')->willReturn(9);
		$registers = $this->createMock(RegisterMapper::class);
		$registers->method('find')->willReturn($register);
		$schemas = $this->createMock(SchemaMapper::class);
		$schemas->method('find')->willReturn($schema);

		$this->access = new DocumentRecordAccess(
			objectService: $this->objects,
			registerMapper: $registers,
			schemaMapper: $schemas,
			logger: $this->logger,
		);
	}//end setUp()

	/**
	 * The Application's id or uuid is returned, and the search names register, schema and slug.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/automation-document-action/spec.md
	 */
	public function testResolveApplicationUuidReadsTheIdBySlug(): void {
		$this->objects->expects(self::once())->method('searchObjects')->with(
			query: ['@self' => ['register' => 7, 'schema' => 9], 'slug' => 'hello']
		)->willReturn([['uuid' => 'uuid-1']]);

		self::assertSame('uuid-1', $this->access->resolveApplicationUuid(slug: 'hello'));
	}//end testResolveApplicationUuidReadsTheIdBySlug()

	/**
	 * An empty slug, a miss and a result without an id all answer null without a read where none is needed.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/automation-document-action/spec.md
	 */
	public function testResolveApplicationUuidAnswersNullWithoutAnId(): void {
		$this->objects->expects(self::exactly(2))->method('searchObjects')->willReturnOnConsecutiveCalls([], [['name' => 'no id']]);

		self::assertNull($this->access->resolveApplicationUuid(slug: ''));
		self::assertNull($this->access->resolveApplicationUuid(slug: 'none'));
		self::assertNull($this->access->resolveApplicationUuid(slug: 'no-id'));
	}//end testResolveApplicationUuidAnswersNullWithoutAnId()

	/**
	 * A failed read is logged as a warning and answers null.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/automation-document-action/spec.md
	 */
	public function testResolveApplicationUuidLogsAFailedRead(): void {
		$this->objects->method('searchObjects')->willThrowException(new RuntimeException('down'));
		$this->logger->expects(self::once())->method('warning');

		self::assertNull($this->access->resolveApplicationUuid(slug: 'hello'));
	}//end testResolveApplicationUuidLogsAFailedRead()

	/**
	 * The attachment reference is saved onto the object, and a failed save is logged, not raised.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/automation-document-action/spec.md
	 */
	public function testWriteAttachmentReferenceSavesTheRefAndSwallowsAFailure(): void {
		$calls = 0;
		$this->objects->expects(self::exactly(2))->method('saveObject')->willReturnCallback(
			function (array $object) use (&$calls): ObjectEntityInterface {
				self::assertSame(['generatedDocument' => ['ref' => 'file-5']], $object);
				$calls++;
				if ($calls === 2) {
					throw new RuntimeException('save failed');
				}

				return $this->createMock(ObjectEntityInterface::class);
			}
		);
		$this->logger->expects(self::once())->method('error');

		$this->access->writeAttachmentReference(schemaSlug: 'invoice', objectUuid: 'o-1', fileId: 'file-5');
		$this->access->writeAttachmentReference(schemaSlug: 'invoice', objectUuid: 'o-1', fileId: 'file-5');
	}//end testWriteAttachmentReferenceSavesTheRefAndSwallowsAFailure()
}//end class
