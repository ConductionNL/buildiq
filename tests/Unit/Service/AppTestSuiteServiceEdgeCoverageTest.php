<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\AppTestSuiteService;
use OCA\Buildiq\Service\RecordTestRunner;
use OCA\Buildiq\Service\RegistrationFormTargetSchemaReader;
use OCA\Buildiq\Service\RuleObjectReader;
use OCA\Buildiq\Service\RuleSetVersioningService;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * AppTestSuiteService: malformed manifests, an app without slug or id, and a
 * rule set whose test cases cannot be run.
 */
#[CoversClass(AppTestSuiteService::class)]
#[UsesClass(RegistrationFormTargetSchemaReader::class)]
#[UsesClass(RecordTestRunner::class)]
final class AppTestSuiteServiceEdgeCoverageTest extends TestCase {

	/**
	 * A version whose manifest is not an array, of an app without slug or id, runs no check.
	 *
	 * @return void
	 */
	public function testRunWithNonArrayManifestAndAnonymousAppIsEmpty(): void {
		$objects = $this->createMock(RuleObjectReader::class);
		$objects->expects($this->never())->method('findScoped');

		$result = $this->suite($objects, $this->createMock(RuleSetVersioningService::class))
			->run([], ['manifest' => 'not-a-manifest']);

		self::assertSame(['passed' => 0, 'failed' => 0, 'skipped' => 0, 'checks' => []], $result);
	}

	/**
	 * Non-array pages and menu items are skipped; the rest is still checked.
	 *
	 * @return void
	 */
	public function testStructureChecksSkipNonArrayPagesAndMenuItems(): void {
		$suite = $this->suite($this->createMock(RuleObjectReader::class), $this->createMock(RuleSetVersioningService::class));

		$checks = $suite->structureChecks([
			'pages' => ['junk', ['id' => 'home']],
			'menu' => [42, ['label' => 'Home', 'route' => 'home'], ['label' => 'Gone', 'route' => 'missing']],
		]);

		self::assertSame([
			['kind' => 'structure', 'name' => 'Menu item Home', 'outcome' => 'passed', 'message' => ''],
			['kind' => 'structure', 'name' => 'Menu item Gone', 'outcome' => 'failed', 'message' => 'Leads to "missing", which is no page of this version.'],
		], $checks);
	}

	/**
	 * An app without a slug reads no rule sets.
	 *
	 * @return void
	 */
	public function testRuleSetChecksWithoutSlugIsEmpty(): void {
		$objects = $this->createMock(RuleObjectReader::class);
		$objects->expects($this->never())->method('findScoped');

		self::assertSame([], $this->suite($objects, $this->createMock(RuleSetVersioningService::class))->ruleSetChecks(''));
	}

	/**
	 * A rule set whose test cases throw is one failed check, and the next rule set still runs.
	 *
	 * @return void
	 */
	public function testRuleSetWhoseCasesCannotRunIsFailed(): void {
		$objects = $this->createMock(RuleObjectReader::class);
		$objects->method('findScoped')->willReturnCallback(
			static function (string $schema, array $filters): array {
				if ($schema === 'rule-test-case') {
					return [['name' => 'case-of-' . $filters['ruleSetId']]];
				}

				return [
					['slug' => 'broken', 'ownerApp' => 'permits'],
					['slug' => 'fine', 'ownerApp' => 'permits'],
				];
			}
		);

		$versioning = $this->createMock(RuleSetVersioningService::class);
		$versioning->method('runTestGate')->willReturnCallback(
			static function (string $slug): array {
				if ($slug === 'broken') {
					throw new RuntimeException('engine down');
				}

				return [];
			}
		);

		$checks = $this->suite($objects, $versioning)->ruleSetChecks('permits');

		self::assertSame(['kind' => 'rule-set', 'name' => 'broken', 'outcome' => 'failed', 'message' => 'The test cases could not be run.'], $checks[0]);
		self::assertSame('passed', $checks[1]['outcome']);
		self::assertCount(2, $checks);
	}

	/**
	 * Build the suite.
	 *
	 * @param RuleObjectReader         $objects    The rule object reader.
	 * @param RuleSetVersioningService $versioning The versioning service.
	 *
	 * @return AppTestSuiteService
	 */
	private function suite(RuleObjectReader $objects, RuleSetVersioningService $versioning): AppTestSuiteService {
		return new AppTestSuiteService(
			new RegistrationFormTargetSchemaReader(
				registerMapper: $this->createMock(RegisterMapper::class),
				schemaMapper: $this->createMock(SchemaMapper::class),
				logger: $this->createMock(LoggerInterface::class)
			),
			$objects,
			$versioning
		);
	}
}
