<?php

/**
 * Coverage tests for AppHealthService's storage and read failure branches.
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

use DateTimeImmutable;
use OCA\Buildiq\Service\AppHealthSamples;
use OCA\Buildiq\Service\AppHealthService;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Covers a sample that cannot be stored and samples that cannot be read.
 */
#[CoversClass(AppHealthService::class)]
final class AppHealthServiceFailureCoverageTest extends TestCase {

	public function testASampleThatCannotBeStoredIsLoggedAndNotCounted(): void {
		$objects = $this->createMock(ObjectServiceInterface::class);
		$calls   = 0;
		$saved   = $this->createMock(ObjectEntity::class);
		$objects->expects($this->exactly(2))->method('saveObject')->willReturnCallback(
			static function () use (&$calls, $saved) {
				$calls++;
				if ($calls === 1) {
					throw new RuntimeException('disk full');
				}

				return $saved;
			}
		);
		$samples = $this->createMock(AppHealthSamples::class);
		$samples->method('sanitise')->willReturn([['pageId' => 'a'], ['pageId' => 'b']]);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())
			->method('warning')
			->with('Buildiq: an app health sample could not be stored', ['exception' => 'disk full']);

		$this->assertSame(1, (new AppHealthService($objects, $samples, $logger))->record('app-1', 'v-1', []));
	}//end testASampleThatCannotBeStoredIsLoggedAndNotCounted()

	public function testUnreadableSamplesAggregateAsNone(): void {
		$objects = $this->createMock(ObjectServiceInterface::class);
		$objects->method('findAll')->willThrowException(new RuntimeException('db gone'));
		$samples = $this->createMock(AppHealthSamples::class);
		$samples->expects($this->once())->method('aggregate')->with([])->willReturn(['requests' => 0]);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())
			->method('warning')
			->with('Buildiq: app health samples could not be read', ['exception' => 'db gone']);

		$this->assertSame(
			['window' => '7d', 'requests' => 0],
			(new AppHealthService($objects, $samples, $logger))->computeHealth('app-1', 'v-1', '7d', new DateTimeImmutable('2026-12-07T00:00:00Z'))
		);
	}//end testUnreadableSamplesAggregateAsNone()
}//end class
