<?php

/**
 * Tests for AgentRunReader: the agent, app and run-history reads behind the agents controller.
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

use OCA\Buildiq\Service\AgentRunReader;
use OCA\Buildiq\Service\RegisterStore;
use OCA\OpenRegister\Contract\ObjectEntityInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Pins that a run list holds only the asked agent's runs, newest first, that a missing agent or
 * app reads as null, and that a missing register is not turned into an empty history.
 */
#[CoversClass(\OCA\Buildiq\Service\AgentRunReader::class)]
#[UsesClass(\OCA\Buildiq\Service\RegisterStore::class)]
#[UsesClass(\OCA\Buildiq\Support\ObjectRecord::class)]
class AgentRunReaderTest extends TestCase {

	private ObjectServiceInterface&MockObject $objectService;

	private RegisterMapper&MockObject $registerMapper;

	private SchemaMapper&MockObject $schemaMapper;

	private AgentRunReader $reader;

	/**
	 * Build the reader over mocked OpenRegister services.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->objectService = $this->createMock(ObjectServiceInterface::class);
		$this->registerMapper = $this->createMock(RegisterMapper::class);
		$this->schemaMapper = $this->createMock(SchemaMapper::class);
		$this->reader = new AgentRunReader(
			store: new RegisterStore(
				objectService: $this->objectService,
				registerMapper: $this->registerMapper,
				schemaMapper: $this->schemaMapper
			)
		);
	}//end setUp()

	/**
	 * Only the asked agent's runs come back, newest first.
	 *
	 * @return void
	 */
	public function testRunsForAgentFiltersAndSortsNewestFirst(): void {
		$register = $this->createMock(Register::class);
		$register->method('getId')->willReturn(1);
		$schema = $this->createMock(Schema::class);
		$schema->method('getId')->willReturn(2);
		$this->registerMapper->method('find')->willReturn($register);
		$this->schemaMapper->method('find')->willReturn($schema);
		$this->objectService->method('searchObjects')->willReturn(
			[
				['agentId' => 'a1', 'createdAt' => '2026-01-01', 'n' => 'old'],
				['agentId' => 'a2', 'createdAt' => '2026-03-01', 'n' => 'other'],
				['agentId' => 'a1', 'createdAt' => '2026-02-01', 'n' => 'new'],
			]
		);

		$runs = $this->reader->runsForAgent(agentUuid: 'a1');

		$this->assertSame(['new', 'old'], array_column($runs, 'n'));
	}//end testRunsForAgentFiltersAndSortsNewestFirst()

	/**
	 * A missing register travels to the caller instead of reading as an empty history.
	 *
	 * @return void
	 */
	public function testRunsForAgentPropagatesAMissingRegister(): void {
		$this->registerMapper->method('find')->willThrowException(new RuntimeException('no register'));

		$this->expectException(RuntimeException::class);
		$this->reader->runsForAgent(agentUuid: 'a1');
	}//end testRunsForAgentPropagatesAMissingRegister()

	/**
	 * An agent the object service cannot find, or fails on, reads as null.
	 *
	 * @return void
	 */
	public function testLoadAgentReadsNullWhenMissingOrFailing(): void {
		$this->objectService->method('find')->willReturnOnConsecutiveCalls(null, $this->throwException(new RuntimeException('boom')));

		$this->assertNull($this->reader->loadAgent(uuid: 'a1'));
		$this->assertNull($this->reader->loadAgent(uuid: 'a2'));
	}//end testLoadAgentReadsNullWhenMissingOrFailing()

	/**
	 * An empty app slug is not looked up at all.
	 *
	 * @return void
	 */
	public function testLoadApplicationSkipsAnEmptySlug(): void {
		$this->objectService->expects($this->never())->method('find');

		$this->assertNull($this->reader->loadApplication(slug: ''));
	}//end testLoadApplicationSkipsAnEmptySlug()

	/**
	 * A found app comes back as its array.
	 *
	 * @return void
	 */
	public function testLoadApplicationReturnsTheRecord(): void {
		$entity = $this->createMock(ObjectEntityInterface::class);
		$entity->method('jsonSerialize')->willReturn(['slug' => 'demo', 'name' => 'Demo']);
		$this->objectService->method('find')->willReturn($entity);

		$this->assertSame('Demo', $this->reader->loadApplication(slug: 'demo')['name']);
	}//end testLoadApplicationReturnsTheRecord()
}//end class
