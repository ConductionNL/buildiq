<?php

/**
 * Coverage tests for AutomationRunRecorder's edge branches.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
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
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\AutomationRunPage;
use OCA\Buildiq\Service\AutomationRunRecorder;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Covers non-array provenance, a completion reason, failed prune deletes, unreadable runs and a missing start time.
 */
#[CoversClass(AutomationRunRecorder::class)]
#[UsesClass(AutomationRunPage::class)]
#[UsesClass(ObjectRecord::class)]
final class AutomationRunRecorderEdgeCoverageTest extends TestCase {

	private const NOW = 1794650400;

	/** @var ObjectServiceInterface&MockObject */
	private ObjectServiceInterface&MockObject $objects;

	/** @var LoggerInterface&MockObject */
	private LoggerInterface&MockObject $logger;

	protected function setUp(): void {
		$this->objects = $this->createMock(ObjectServiceInterface::class);
		$this->logger  = $this->createMock(LoggerInterface::class);
	}//end setUp()

	private function recorder(): AutomationRunRecorder {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(self::NOW);
		return new AutomationRunRecorder($this->objects, $time, $this->logger);
	}//end recorder()

	/**
	 * @param array<string,mixed> $payload
	 */
	private function entity(array $payload): ObjectEntity {
		$entity = new class() extends ObjectEntity {
			/** @var array<string,mixed> */
			public array $payload = [];

			public function jsonSerialize(): array {
				return $this->payload;
			}
		};
		$entity->payload = $payload;
		return $entity;
	}//end entity()

	public function testStartIgnoresNonArrayProvenance(): void {
		$run = $this->recorder()->start(
			automation: ['id' => 'aut-1', 'provenance' => 'sha256:loose'],
			trigger: 'schedule',
			subject: null,
			actor: ''
		);

		$this->assertSame('', $run['compiledHash']);
		$this->assertSame('schedule', $run['trigger']);
		$this->assertSame('system', $run['actor']);
	}//end testStartIgnoresNonArrayProvenance()

	public function testFinishWithoutStartTimeRecordsZeroDuration(): void {
		$saved = null;
		$this->objects->expects($this->once())->method('saveObject')->willReturnCallback(
			function (...$args) use (&$saved): ObjectEntity {
				$saved = $args['object'] ?? $args[0];
				return $this->entity(['@self' => ['id' => 'run-9']]);
			}
		);

		$this->assertSame('run-9', $this->recorder()->finish(run: ['automation' => 'aut-1'], outcome: 'succeeded'));
		$this->assertSame(0, $saved['durationMs']);
		$this->assertArrayNotHasKey('reason', $saved);
	}//end testFinishWithoutStartTimeRecordsZeroDuration()

	public function testCompleteStoresTheReason(): void {
		$this->objects->method('find')->willReturn(
			$this->entity(['@self' => ['id' => 'run-1'], 'automation' => 'aut-1', 'outcome' => 'waiting', 'startedAt' => gmdate(DATE_ATOM, self::NOW - 3), 'steps' => []])
		);
		$saved = null;
		$this->objects->expects($this->once())->method('saveObject')->willReturnCallback(
			function (...$args) use (&$saved): ObjectEntity {
				$saved = $args['object'] ?? $args[0];
				return $this->entity(['@self' => ['id' => 'run-1']]);
			}
		);

		$this->assertTrue($this->recorder()->complete('run-1', 'failed', [['action' => 'Mail', 'outcome' => 'failed', 'message' => 'x']], 'The flow failed.'));
		$this->assertSame('The flow failed.', $saved['reason']);
		$this->assertSame('failed', $saved['outcome']);
		$this->assertSame(3000, $saved['durationMs']);
	}//end testCompleteStoresTheReason()

	public function testCompleteRefusesARunThatCannotBeRead(): void {
		$this->objects->method('find')->willReturn(null);
		$this->objects->expects($this->never())->method('saveObject');
		$this->logger->expects($this->once())->method('warning')->with('Buildiq: no waiting automation run run-404 to complete');

		$this->assertFalse($this->recorder()->complete('run-404', 'succeeded', []));
	}//end testCompleteRefusesARunThatCannotBeRead()

	public function testPruneLogsARunThatCannotBeDeletedAndCountsTheRest(): void {
		$this->objects->method('findAll')->willReturn([
			['id' => 'old-1', 'startedAt' => '2020-01-01T00:00:00+00:00'],
			['id' => 'old-2', 'startedAt' => '2020-01-02T00:00:00+00:00'],
		]);
		$this->objects->expects($this->exactly(2))->method('deleteObject')->willReturnCallback(
			static function ($deletion): bool {
				if ($deletion->uuid === 'old-1') {
					throw new RuntimeException('locked');
				}

				return true;
			}
		);
		$this->logger->expects($this->once())
			->method('warning')
			->with('Buildiq: an automation run could not be deleted', ['uuid' => 'old-1', 'exception' => 'locked']);

		$this->assertSame(1, $this->recorder()->prune(self::NOW));
	}//end testPruneLogsARunThatCannotBeDeletedAndCountsTheRest()
}//end class
