<?php

/**
 * Unit tests for the copilot's two collaborator groups.
 *
 * @category Tests
 * @package  OCA\Buildiq\Tests\Unit\Service\Copilot
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\Copilot;

use OCA\Buildiq\Kernel\Contracts\BuildiqToolProviderInterface;
use OCA\Buildiq\Service\AgentRunLogger;
use OCA\Buildiq\Service\ApplicationDeletionService;
use OCA\Buildiq\Service\Copilot\AgentKnowledgeReader;
use OCA\Buildiq\Service\Copilot\CopilotOptionalServices;
use OCA\Buildiq\Service\Copilot\CopilotPlanTools;
use OCA\Buildiq\Service\Copilot\CopilotPlanValidator;
use OCA\Buildiq\Service\Copilot\CopilotPromptBuilder;
use OCA\Buildiq\Service\Copilot\CopilotTextTask;
use OCA\OpenRegister\Db\AuditTrailMapper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * Each group keeps what it is given; the optional group holds nothing by default.
 */
#[CoversClass(CopilotPlanTools::class)]
#[CoversClass(CopilotOptionalServices::class)]
#[UsesClass(CopilotPlanValidator::class)]
#[UsesClass(CopilotPromptBuilder::class)]
class CopilotGroupsTest extends TestCase {

	/**
	 * The plan tools keep the four collaborators they were built with.
	 *
	 * @return void
	 */
	public function testThePlanToolsKeepTheirMembers(): void {
		$validator = new CopilotPlanValidator();
		$builder   = new CopilotPromptBuilder(toolProvider: $this->createMock(BuildiqToolProviderInterface::class));
		$deletion  = $this->createMock(ApplicationDeletionService::class);
		$logger    = $this->createMock(AgentRunLogger::class);

		$tools = new CopilotPlanTools(planValidator: $validator, promptBuilder: $builder, appDeletionService: $deletion, agentRunLogger: $logger);

		$this->assertSame($validator, $tools->planValidator);
		$this->assertSame($builder, $tools->promptBuilder);
		$this->assertSame($deletion, $tools->appDeletionService);
		$this->assertSame($logger, $tools->agentRunLogger);
	}//end testThePlanToolsKeepTheirMembers()

	/**
	 * The optional group holds nothing by default and keeps what it is given.
	 *
	 * @return void
	 */
	public function testTheOptionalGroupIsEmptyByDefaultAndKeepsItsMembers(): void {
		$empty = new CopilotOptionalServices();
		$this->assertNull($empty->auditTrailMapper);
		$this->assertNull($empty->textTask);
		$this->assertNull($empty->documentReader);
		$this->assertNull($empty->knowledgeReader);

		$audit   = $this->createMock(AuditTrailMapper::class);
		$task    = $this->createMock(CopilotTextTask::class);
		$reader  = $this->createMock(AgentKnowledgeReader::class);
		$group   = new CopilotOptionalServices(auditTrailMapper: $audit, textTask: $task, knowledgeReader: $reader);

		$this->assertSame($audit, $group->auditTrailMapper);
		$this->assertSame($task, $group->textTask);
		$this->assertSame($reader, $group->knowledgeReader);
		$this->assertNull($group->documentReader);
	}//end testTheOptionalGroupIsEmptyByDefaultAndKeepsItsMembers()
}//end class
