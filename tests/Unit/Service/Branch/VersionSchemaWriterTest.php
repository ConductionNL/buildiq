<?php

/**
 * Unit tests for VersionSchemaWriter: the breaking changes a merge would make, and a register that is no version.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service\Branch
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-24-lifecycle-git-branches/tasks.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\Branch;

use OCA\Buildiq\Service\Branch\VersionSchemaWriter;
use OCA\Buildiq\Service\Branch\VersionState;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * A merge that removes a schema or a field, changes a field's type or makes a
 * field required names each breaking change in one plain sentence.
 */
#[CoversClass(\OCA\Buildiq\Service\Branch\VersionSchemaWriter::class)]
#[UsesClass(\OCA\Buildiq\Service\Branch\VersionState::class)]
class VersionSchemaWriterTest extends TestCase {

	/**
	 * A writer over mapper mocks that must never be called.
	 *
	 * @return VersionSchemaWriter
	 */
	private function writer(): VersionSchemaWriter {
		$registers = $this->createMock(originalClassName: RegisterMapper::class);
		$schemas   = $this->createMock(originalClassName: SchemaMapper::class);

		return new VersionSchemaWriter(
			registerMapper: $registers,
			schemaMapper: $schemas,
			state: new VersionState(registerMapper: $registers, schemaMapper: $schemas),
		);
	}//end writer()

	/**
	 * Every kind of breaking change, in schema and property order.
	 *
	 * @return void
	 */
	public function testEachBreakingChangeIsNamed(): void {
		$current = [
			'meeting' => [
				'properties' => ['title' => ['type' => 'string'], 'room' => ['type' => 'string'], 'seats' => ['type' => 'integer']],
				'required'   => ['title'],
			],
			'vote'    => ['properties' => ['choice' => ['type' => 'string']]],
		];
		$merged  = [
			'meeting' => [
				'properties' => ['title' => ['type' => 'string'], 'seats' => ['type' => 'string'], 'date' => ['type' => 'string']],
				'required'   => ['title', 'date'],
			],
		];

		$this->assertSame(
			expected: [
				'The field "meeting.room" is removed.',
				'The field "meeting.seats" changes type.',
				'The field "meeting.date" becomes required.',
				'The schema "vote" is removed.',
			],
			actual: $this->writer()->breakingChanges(current: $current, merged: $merged)
		);
	}//end testEachBreakingChangeIsNamed()

	/**
	 * Adding schemas, fields and optional fields breaks nothing.
	 *
	 * @return void
	 */
	public function testAdditionsBreakNothing(): void {
		$current = ['meeting' => ['properties' => ['title' => ['type' => 'string']], 'required' => ['title']]];
		$merged  = [
			'meeting' => ['properties' => ['title' => ['type' => 'string'], 'room' => ['type' => 'string']], 'required' => ['title']],
			'vote'    => ['properties' => []],
		];

		$this->assertSame(expected: [], actual: $this->writer()->breakingChanges(current: $current, merged: $merged));
	}//end testAdditionsBreakNothing()

	/**
	 * A register that is no version is not written to.
	 *
	 * @return void
	 */
	public function testARegisterThatIsNoVersionIsNotWritten(): void {
		$registers = $this->createMock(originalClassName: RegisterMapper::class);
		$registers->expects(self::never())->method('find');
		$schemas = $this->createMock(originalClassName: SchemaMapper::class);
		$schemas->expects(self::never())->method('createFromArray');
		$writer = new VersionSchemaWriter(
			registerMapper: $registers,
			schemaMapper: $schemas,
			state: new VersionState(registerMapper: $registers, schemaMapper: $schemas),
		);

		$writer->write(version: ['register' => 'decidiq'], schemas: ['meeting' => ['title' => 'Meeting']]);
	}//end testARegisterThatIsNoVersionIsNotWritten()

	/**
	 * An existing schema is updated field by field: a field the schema does not
	 * have is skipped, and when the mapper hands back no schema the updated one is
	 * listed on the register.
	 *
	 * @return void
	 */
	public function testAnExistingSchemaIsUpdatedAndUnknownFieldsSkipped(): void {
		$prefix   = \OCA\Buildiq\Kernel\Contracts\ApplicationVersionServiceInterface::VERSION_REGISTER_PREFIX;
		$slug     = $prefix . 'decidiq-v2';
		$existing = new \OCA\OpenRegister\Db\Schema();
		$existing->setId(5);
		$existing->setSlug('decidiq-v2-meeting');
		$existing->setTitle('Meeting');
		$register = new \OCA\OpenRegister\Db\Register();
		$register->setSchemas([5]);

		$registers = $this->createMock(originalClassName: RegisterMapper::class);
		$registers->method('find')->willReturn($register);
		$registers->expects(self::once())->method('update')->with($register)->willReturnArgument(0);
		$schemas = $this->createMock(originalClassName: SchemaMapper::class);
		$schemas->method('find')->willReturn($existing);
		$schemas->expects(self::never())->method('createFromArray');
		$schemas->expects(self::once())->method('update')->with($existing)->willReturn(new \OCA\OpenRegister\Db\Register());

		$writer = new VersionSchemaWriter(
			registerMapper: $registers,
			schemaMapper: $schemas,
			state: new VersionState(registerMapper: $registers, schemaMapper: $schemas),
		);
		$writer->write(version: ['register' => $slug], schemas: ['meeting' => ['title' => 'Vergadering', 'noSuchField' => true]]);

		self::assertSame(expected: 'Vergadering', actual: $existing->getTitle());
		self::assertSame(expected: 'decidiq-v2-meeting', actual: $existing->getSlug());
		self::assertSame(expected: [5], actual: $register->getSchemas());
	}//end testAnExistingSchemaIsUpdatedAndUnknownFieldsSkipped()
}//end class
