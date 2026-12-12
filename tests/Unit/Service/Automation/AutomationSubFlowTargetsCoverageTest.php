<?php

/**
 * Coverage tests for AutomationSubFlowTargets.
 *
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service\Automation
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-24-logic-shared-flows-and-automations/specs/app-flow-bindings/spec.md#requirement-an-automation-can-call-another-req-bqsf-004
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\Automation;

use OCA\Buildiq\Service\Automation\AutomationRecords;
use OCA\Buildiq\Service\Automation\AutomationSubFlowTargets;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The automations a run-automation step names, read from buildiq's automation schema.
 */
#[CoversClass(AutomationSubFlowTargets::class)]
#[UsesClass(AutomationRecords::class)]
#[UsesClass(ObjectRecord::class)]
final class AutomationSubFlowTargetsCoverageTest extends TestCase {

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
	 * Each uuid is read from the buildiq automation schema; readable ones are shaped, others left out and logged.
	 *
	 * @return void
	 */
	public function testTargetsShapesReadableAndSkipsOthers(): void {
		$seen    = [];
		$objects = $this->createMock(ObjectServiceInterface::class);
		$objects->method('find')->willReturnCallback(
			static function (string $id, ObjectFindOptions $options) use (&$seen): ?ObjectEntity {
				$seen[] = [$id, $options->register, $options->schema];
				return match ($id) {
					'a-1' => self::entity([
						'slug' => 'check',
						'name' => 'Check',
						'applicationSlug' => 'permits',
						'shared' => true,
						'provenance' => ['flowUuid' => 'flow-7'],
					]),
					'a-2' => self::entity(['shared' => 1, 'provenance' => 'broken']),
					'missing' => null,
					default => throw new RuntimeException('no access'),
				};
			}
		);

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())
			->method('warning')
			->with('Buildiq: AutomationSubFlowTargets could not read automation "denied": no access');

		$targets = (new AutomationSubFlowTargets(objectService: $objects, logger: $logger))
			->targets(uuids: ['a-1', 'a-2', 'missing', 'denied']);

		self::assertSame(
			[
				'a-1' => [
					'slug' => 'check',
					'name' => 'Check',
					'applicationSlug' => 'permits',
					'shared' => true,
					'provenance' => ['flowUuid' => 'flow-7'],
				],
				'a-2' => [
					'slug' => '',
					'name' => '',
					'applicationSlug' => '',
					'shared' => false,
					'provenance' => [],
				],
			],
			$targets
		);
		self::assertSame(
			[
				['a-1', 'buildiq', 'automation'],
				['a-2', 'buildiq', 'automation'],
				['missing', 'buildiq', 'automation'],
				['denied', 'buildiq', 'automation'],
			],
			$seen
		);
	}//end testTargetsShapesReadableAndSkipsOthers()

	/**
	 * No uuids, no reads.
	 *
	 * @return void
	 */
	public function testNoUuidsReadsNothing(): void {
		$objects = $this->createMock(ObjectServiceInterface::class);
		$objects->expects($this->never())->method('find');

		self::assertSame([], (new AutomationSubFlowTargets(objectService: $objects, logger: $this->createMock(LoggerInterface::class)))->targets(uuids: []));
	}//end testNoUuidsReadsNothing()
}//end class
