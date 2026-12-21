<?php

/**
 * Unit tests for CopilotPromptBuilder (spec `ai-copilot`, agent-workspace
 * design.md Decision 1 — narrowed tool catalogue + instructions prefix).
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service\Copilot
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-07-24-agent-workspace/specs/ai-copilot/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\Copilot;

use OCA\Buildiq\Mcp\BuildiqToolProvider;
use OCA\Buildiq\Service\Copilot\CopilotPromptBuilder;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Tests for CopilotPromptBuilder.
 */
class CopilotPromptBuilderTest extends TestCase {

	/**
	 * @var BuildiqToolProvider&MockObject
	 */
	private BuildiqToolProvider&MockObject $toolProvider;

	/**
	 * Set up shared mocks + the SUT dependency.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->toolProvider = $this->createMock(BuildiqToolProvider::class);
		$this->toolProvider->method('getToolDescriptors')->willReturn(
			[
				['id' => 'buildiq.createApp', 'description' => 'Create app', 'inputSchema' => ['type' => 'object']],
				['id' => 'buildiq.upsertPage', 'description' => 'Upsert page', 'inputSchema' => ['type' => 'object']],
			]
		);
	}//end setUp()

	/**
	 * With no override, build() embeds the FULL tool catalogue (bare copilot, unchanged).
	 *
	 * @return void
	 */
	public function testBuildEmbedsFullCatalogueByDefault(): void {
		$builder = new CopilotPromptBuilder(toolProvider: $this->toolProvider);
		$prompt = $builder->build(brief: 'x');

		self::assertStringContainsString('buildiq.createApp', $prompt);
		self::assertStringContainsString('buildiq.upsertPage', $prompt);
	}//end testBuildEmbedsFullCatalogueByDefault()

	/**
	 * A narrowed `toolDescriptors` override embeds ONLY the narrowed set —
	 * the excluded tool never appears in the prompt sent to the LLM
	 * (agent-workspace design.md Decision 1).
	 *
	 * @return void
	 */
	public function testBuildEmbedsOnlyNarrowedCatalogueWhenGiven(): void {
		$builder = new CopilotPromptBuilder(toolProvider: $this->toolProvider);
		$prompt = $builder->build(
			brief: 'x',
			toolDescriptors: [['id' => 'buildiq.upsertPage', 'description' => 'Upsert page', 'inputSchema' => ['type' => 'object']]]
		);

		self::assertStringContainsString('buildiq.upsertPage', $prompt);
		self::assertStringNotContainsString('buildiq.createApp', $prompt);
	}//end testBuildEmbedsOnlyNarrowedCatalogueWhenGiven()

	/**
	 * An `instructionsPrefix` is prefixed onto the prompt when given.
	 *
	 * @return void
	 */
	public function testBuildPrefixesInstructionsWhenGiven(): void {
		$builder = new CopilotPromptBuilder(toolProvider: $this->toolProvider);
		$prompt = $builder->build(brief: 'x', instructionsPrefix: 'Never touch existing schemas.');

		self::assertStringContainsString('Never touch existing schemas.', $prompt);
		self::assertStringStartsWith('Agent instructions', $prompt);
	}//end testBuildPrefixesInstructionsWhenGiven()

	/**
	 * With no `instructionsPrefix`, the prompt carries no agent-instructions
	 * section (bare copilot, unchanged).
	 *
	 * @return void
	 */
	public function testBuildOmitsInstructionsSectionByDefault(): void {
		$builder = new CopilotPromptBuilder(toolProvider: $this->toolProvider);
		$prompt = $builder->build(brief: 'x');

		self::assertStringNotContainsString('Agent instructions', $prompt);
	}//end testBuildOmitsInstructionsSectionByDefault()

	/**
	 * buildRepairPrompt() also honours the narrowed catalogue + instructions prefix.
	 *
	 * @return void
	 */
	public function testBuildRepairPromptHonoursNarrowingAndInstructions(): void {
		$builder = new CopilotPromptBuilder(toolProvider: $this->toolProvider);
		$prompt = $builder->buildRepairPrompt(
			brief: 'x',
			previous: ['output' => 'not json', 'error' => 'syntax error'],
			context: ['toolDescriptors' => [['id' => 'buildiq.upsertPage', 'description' => 'Upsert page', 'inputSchema' => ['type' => 'object']]], 'instructionsPrefix' => 'Be concise.']
		);

		self::assertStringContainsString('buildiq.upsertPage', $prompt);
		self::assertStringNotContainsString('buildiq.createApp', $prompt);
		self::assertStringContainsString('Be concise.', $prompt);
	}//end testBuildRepairPromptHonoursNarrowingAndInstructions()

	/**
	 * Knowledge files follow the instructions, in the order given, before the
	 * output contract and the brief (REQ-BQAG-002).
	 *
	 * @return void
	 */
	public function testBuildPlacesKnowledgeAfterTheInstructionsInOrder(): void {
		$builder = new CopilotPromptBuilder(toolProvider: $this->toolProvider);
		$knowledge = [
			['fileName' => 'huisstijl-formulieren.md', 'text' => "Field labels are in sentence case.\n\n"],
			['fileName' => 'tone.txt', 'text' => 'Write plainly.'],
		];
		$knowing = $builder->withKnowledge(knowledge: $knowledge);
		$prompt = $knowing->build(brief: 'Add a contact form', instructionsPrefix: 'Be concise.');
		$repair = $knowing->buildRepairPrompt(brief: 'Add a contact form', previous: ['output' => 'oops', 'error' => 'Syntax error'], context: ['instructionsPrefix' => 'Be concise.']);

		foreach ([$prompt, $repair] as $text) {
			$instructions = strpos($text, 'Be concise.');
			$first = strpos($text, "--- huisstijl-formulieren.md ---\nField labels are in sentence case.\n--- tone.txt ---");
			$second = strpos($text, "--- tone.txt ---\nWrite plainly.\n--- end of knowledge ---");
			$contract = strpos($text, 'You are the Buildiq copilot.');
			$brief = strpos($text, "User brief:\nAdd a contact form");

			self::assertIsInt($instructions);
			self::assertIsInt($first);
			self::assertIsInt($second);
			self::assertTrue($instructions < $first && $first < $second && $second < $contract && $contract < $brief, 'instructions, knowledge in order, contract, brief');
		}
	}//end testBuildPlacesKnowledgeAfterTheInstructionsInOrder()

	/**
	 * Without knowledge the prompt carries no knowledge section.
	 *
	 * @return void
	 */
	public function testBuildOmitsKnowledgeSectionWithoutFiles(): void {
		$builder = new CopilotPromptBuilder(toolProvider: $this->toolProvider);

		self::assertStringNotContainsString('Agent knowledge', $builder->withKnowledge(knowledge: [])->build(brief: 'x'));
		self::assertSame($builder->build(brief: 'x'), $builder->withKnowledge(knowledge: null)->build(brief: 'x'));
	}//end testBuildOmitsKnowledgeSectionWithoutFiles()

	/**
	 * withKnowledge() returns a copy and leaves the shared builder without knowledge.
	 *
	 * @return void
	 */
	public function testWithKnowledgeLeavesTheBuilderUnchanged(): void {
		$builder = new CopilotPromptBuilder(toolProvider: $this->toolProvider);
		$knowing = $builder->withKnowledge(knowledge: [['fileName' => 'tone.txt', 'text' => 'Write plainly.']]);

		self::assertNotSame($builder, $knowing);
		self::assertStringContainsString('--- tone.txt ---', $knowing->build(brief: 'x'));
		self::assertStringNotContainsString('Agent knowledge', $builder->build(brief: 'x'));
	}//end testWithKnowledgeLeavesTheBuilderUnchanged()
}//end class
