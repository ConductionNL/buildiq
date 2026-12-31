<?php

/**
 * ApprovalSequenceOpenerTest
 *
 * @category  Test
 * @package   OCA\Buildiq\Tests\Unit\Listener
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Listener;

use OCA\Buildiq\Listener\ApprovalSequenceOpener;
use OCA\OpenRegister\Db\SchemaMapper;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Tests for {@see ApprovalSequenceOpener}: the refusals that open no sequence.
 * The opening itself is covered through AutomationApprovalTriggerListenerTest.
 */
final class ApprovalSequenceOpenerTest extends TestCase {
	/**
	 * The container the opener reaches OpenRegister through; it must stay untouched on a refusal.
	 *
	 * @var ContainerInterface&\PHPUnit\Framework\MockObject\MockObject
	 */
	private ContainerInterface $container;

	/**
	 * The schema mapper.
	 *
	 * @var SchemaMapper&\PHPUnit\Framework\MockObject\MockObject
	 */
	private SchemaMapper $schemaMapper;

	/**
	 * The logger.
	 *
	 * @var LoggerInterface&\PHPUnit\Framework\MockObject\MockObject
	 */
	private LoggerInterface $logger;

	/**
	 * Build the mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->container    = $this->createMock(ContainerInterface::class);
		$this->schemaMapper = $this->createMock(SchemaMapper::class);
		$this->logger       = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * The opener under test.
	 *
	 * @return ApprovalSequenceOpener
	 */
	private function opener(): ApprovalSequenceOpener {
		return new ApprovalSequenceOpener(
			container: $this->container,
			schemaMapper: $this->schemaMapper,
			userSession: $this->createMock(IUserSession::class),
			logger: $this->logger
		);
	}//end opener()

	/**
	 * An automation without an approval chain name opens nothing and reads no schema.
	 *
	 * @return void
	 */
	public function testAnAutomationWithoutAChainNameOpensNothing(): void {
		$this->schemaMapper->expects($this->never())->method('find');

		$this->assertFalse($this->opener()->open(automation: ['provenance' => []], objectUuid: 'o-1'));
		$this->assertFalse($this->opener()->open(automation: ['provenance' => 'text'], objectUuid: 'o-1'));
	}//end testAnAutomationWithoutAChainNameOpensNothing()

	/**
	 * A schema that cannot be loaded is logged and opens nothing.
	 *
	 * @return void
	 */
	public function testAnUnloadableSchemaIsLoggedAndOpensNothing(): void {
		$this->schemaMapper->method('find')->willThrowException(new \RuntimeException('gone'));
		$this->logger->expects($this->once())->method('warning')->with($this->stringContains('could not load schema "permit"'));
		$this->container->expects($this->never())->method('get');

		$automation = ['provenance' => ['approvalChainName' => 'chain-a'], 'trigger' => ['schema' => 'permit']];

		$this->assertFalse($this->opener()->open(automation: $automation, objectUuid: 'o-1'));
	}//end testAnUnloadableSchemaIsLoggedAndOpensNothing()
}//end class
