<?php

/**
 * Unit tests for AutomationRecompiler.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service\Automation
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\Automation;

use OCA\Buildiq\Exception\UnsupportedAutomationShapeException;
use OCA\Buildiq\Kernel\Contracts\AutomationCompilerServiceInterface;
use OCA\Buildiq\Kernel\Contracts\AutomationWriteServiceInterface;
use OCA\Buildiq\Service\Automation\AutomationRecompiler;
use OCA\Buildiq\Service\Automation\ScriptSteps;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * A recompile saves the new provenance, keeps the script author, and answers a refused combination as 422.
 */
#[CoversClass(AutomationRecompiler::class)]
#[UsesClass(UnsupportedAutomationShapeException::class)]
#[UsesClass(\OCA\Buildiq\Service\AgentPlanStore::class)]
#[UsesClass(\OCA\Buildiq\Support\ErrorEnvelope::class)]
final class AutomationRecompilerTest extends TestCase {

	/**
	 * The saved automation carries the applied provenance plus the prior script author.
	 *
	 * @return void
	 */
	public function testRecompileSavesProvenanceAndKeepsTheScriptAuthor(): void {
		$compiler = $this->createMock(AutomationCompilerServiceInterface::class);
		$compiler->method('compile')->willReturn(['plan' => true]);
		$compiler->method('apply')->willReturn(['hash' => 'new']);
		$writes = $this->createMock(AutomationWriteServiceInterface::class);
		$writes->expects(self::once())->method('saveCompiled')->with(
			self::callback(static fn (array $a): bool => $a['provenance'] === ['hash' => 'new', ScriptSteps::AUTHOR_KEY => 'ann']),
			'abc'
		)->willReturn(['saved' => true]);

		$response = (new AutomationRecompiler(compiler: $compiler, writeService: $writes))->recompile(
			automation: ['id' => 'abc', 'provenance' => ['hash' => 'old', ScriptSteps::AUTHOR_KEY => 'ann']]
		);

		self::assertSame(200, $response->getStatus());
		self::assertSame(['saved' => true], $response->getData());
	}//end testRecompileSavesProvenanceAndKeepsTheScriptAuthor()

	/**
	 * Without a prior provenance the compiler applies against an empty one, and the uuid falls back to `uuid`.
	 *
	 * @return void
	 */
	public function testRecompileWithoutProvenanceAppliesAgainstAnEmptyOne(): void {
		$compiler = $this->createMock(AutomationCompilerServiceInterface::class);
		$compiler->method('compile')->willReturn(['plan' => true]);
		$compiler->expects(self::once())->method('apply')->with(self::anything(), ['plan' => true], [])->willReturn(['hash' => 'new']);
		$writes = $this->createMock(AutomationWriteServiceInterface::class);
		$writes->expects(self::once())->method('saveCompiled')->with(
			self::callback(static fn (array $a): bool => $a['provenance'] === ['hash' => 'new']),
			'u-2'
		)->willReturn(['saved' => true]);

		$response = (new AutomationRecompiler(compiler: $compiler, writeService: $writes))->recompile(
			automation: ['uuid' => 'u-2', 'provenance' => 'not an array']
		);

		self::assertSame(200, $response->getStatus());
	}//end testRecompileWithoutProvenanceAppliesAgainstAnEmptyOne()

	/**
	 * A combination the compiler refuses is a 422 with its error code, and nothing is saved.
	 *
	 * @return void
	 */
	public function testRefusedCombinationIsA422AndNothingIsSaved(): void {
		$compiler = $this->createMock(AutomationCompilerServiceInterface::class);
		$compiler->method('compile')->willThrowException(new UnsupportedAutomationShapeException('no AI node'));
		$writes = $this->createMock(AutomationWriteServiceInterface::class);
		$writes->expects(self::never())->method('saveCompiled');

		$response = (new AutomationRecompiler(compiler: $compiler, writeService: $writes))->recompile(automation: ['id' => 'abc']);

		self::assertSame(422, $response->getStatus());
		self::assertSame(['error' => 'unsupported_automation_combination', 'detail' => 'no AI node'], $response->getData());
	}//end testRefusedCombinationIsA422AndNothingIsSaved()
}//end class
