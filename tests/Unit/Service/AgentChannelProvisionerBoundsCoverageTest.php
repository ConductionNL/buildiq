<?php

/**
 * Coverage tests for AgentChannelProvisioner: the per-channel bound and a
 * failing agent save.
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
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\AgentChannelProvisioner;
use OCA\Buildiq\Service\ChannelApplyReport;
use OCA\OpenRegister\Contract\ObjectEntityInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Bounds and failures of {@see AgentChannelProvisioner}.
 */
#[CoversClass(AgentChannelProvisioner::class)]
final class AgentChannelProvisionerBoundsCoverageTest extends TestCase {

	/**
	 * Agents past the 512 bound are reported truncated and never saved.
	 *
	 * @return void
	 */
	public function testAgentsPastTheBoundAreTruncated(): void {
		$agents = [];
		for ($i = 1; $i <= 514; $i++) {
			$agents['agent-' . $i] = ['name' => 'Agent ' . $i];
		}

		$objects = $this->createMock(ObjectServiceInterface::class);
		$savedUuids = [];
		$objects->expects(self::exactly(512))->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options) use (&$savedUuids): ObjectEntityInterface {
				$savedUuids[] = $options->uuid;
				self::assertSame('claims', $object['applicationSlug']);
				return $this->createMock(ObjectEntityInterface::class);
			}
		);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::exactly(2))->method('warning')
			->with('Buildiq channel apply: channel "agents" declared 514 items but the bound is 512 — the excess was NOT applied.');
		$report = $this->createMock(ChannelApplyReport::class);
		$report->expects(self::once())->method('declareChannel')->with('agents', 514);
		$report->expects(self::exactly(512))->method('recordCreated');
		$truncated = [];
		$report->expects(self::exactly(2))->method('recordTruncated')->willReturnCallback(
			static function (string $channel, string $item) use (&$truncated): void {
				$truncated[] = $channel . ':' . $item;
			}
		);

		(new AgentChannelProvisioner($objects, $logger))->apply($agents, 'claims', $report);

		self::assertSame(['agents:agents/agent-513', 'agents:agents/agent-514'], $truncated);
		self::assertSame('agent-512', end($savedUuids));
	}//end testAgentsPastTheBoundAreTruncated()

	/**
	 * A failing save is logged and recorded as failed with its message.
	 *
	 * @return void
	 */
	public function testAFailingSaveIsRecordedAsFailed(): void {
		$objects = $this->createMock(ObjectServiceInterface::class);
		$objects->method('saveObject')->willThrowException(new RuntimeException('schema missing'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('warning')
			->with('Buildiq channel apply: agent "agents/a-1" failed: schema missing');
		$report = $this->createMock(ChannelApplyReport::class);
		$report->expects(self::never())->method('recordCreated');
		$report->expects(self::once())->method('recordFailed')->with('agents', 'agents/a-1', 'schema missing');

		(new AgentChannelProvisioner($objects, $logger))->apply(['a-1' => ['name' => 'A']], 'claims', $report);
	}//end testAFailingSaveIsRecordedAsFailed()
}//end class
