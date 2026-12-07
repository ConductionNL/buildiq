<?php

/**
 * Coverage tests for ExportJobService: mergeJobFields() against an absent,
 * incomplete or failing object service, a non-array stored object, and
 * runAsJobOwner() delegation.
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

use OCA\Buildiq\Service\ExportJobService;
use OCA\Buildiq\Service\ExportRequestSanitiser;
use OCA\Buildiq\Service\JobOwnerImpersonator;
use OCA\Buildiq\Support\UuidV4;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Merge and owner paths of {@see ExportJobService}.
 */
#[CoversClass(ExportJobService::class)]
#[UsesClass(ExportRequestSanitiser::class)]
#[UsesClass(UuidV4::class)]
final class ExportJobServiceMergeCoverageTest extends TestCase {

	private LoggerInterface&MockObject $logger;

	private JobOwnerImpersonator&MockObject $impersonator;

	/**
	 * Wire the mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->impersonator = $this->createMock(JobOwnerImpersonator::class);
	}//end setUp()

	/**
	 * The service, with the container answering the given object service.
	 *
	 * @param object $objectService The object service the container hands out.
	 *
	 * @return ExportJobService
	 */
	private function service(object $objectService): ExportJobService {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturn(true);
		$container->method('get')->willReturn($objectService);

		return new ExportJobService(
			container: $container,
			jobList: $this->createMock(IJobList::class),
			logger: $this->logger,
			jobOwnerImpersonator: $this->impersonator
		);
	}//end service()

	/**
	 * An object service with find() answering $found (a Throwable is thrown) and a recorded saveObject().
	 *
	 * @param mixed $found What find() answers.
	 *
	 * @return object
	 */
	private static function objectService(mixed $found): object {
		return new class ($found) {
			public array $saves = [];

			public function __construct(private mixed $found) {
			}

			public function find(string $id): mixed {
				if ($this->found instanceof \Throwable) {
					throw $this->found;
				}

				return $this->found;
			}

			public function saveObject(array $object, mixed $options = null): void {
				$this->saves[] = $object;
			}
		};
	}//end objectService()

	/**
	 * An object service without find() is left alone.
	 *
	 * @return void
	 */
	public function testMergeSkipsAnObjectServiceWithoutFind(): void {
		$incomplete = new class {
			public int $saves = 0;

			public function saveObject(): void {
				$this->saves++;
			}
		};
		$this->logger->expects(self::never())->method('warning');

		$this->service($incomplete)->mergeJobFields('job-1', ['fileName' => 'x.csv']);

		self::assertSame(0, $incomplete->saves);
	}//end testMergeSkipsAnObjectServiceWithoutFind()

	/**
	 * A job that is not found is not written.
	 *
	 * @return void
	 */
	public function testMergeSkipsAMissingJob(): void {
		$objects = self::objectService(null);
		$this->logger->expects(self::never())->method('warning');

		$this->service($objects)->mergeJobFields('job-1', ['fileName' => 'x.csv']);

		self::assertSame([], $objects->saves);
	}//end testMergeSkipsAMissingJob()

	/**
	 * A failing lookup is logged, never thrown.
	 *
	 * @return void
	 */
	public function testMergeLogsAFailingLookup(): void {
		$objects = self::objectService(new RuntimeException('db down'));
		$this->logger->expects(self::once())->method('warning')
			->with('Buildiq export: mergeJobFields failed on job job-1: db down');

		$this->service($objects)->mergeJobFields('job-1', ['fileName' => 'x.csv']);

		self::assertSame([], $objects->saves);
	}//end testMergeLogsAFailingLookup()

	/**
	 * A stored object whose payload is not an array loads as no job.
	 *
	 * @return void
	 */
	public function testLoadJobOfANonArrayPayloadIsNull(): void {
		$entity = new class {
			public function getObject(): string {
				return 'corrupt';
			}
		};

		self::assertNull($this->service(self::objectService($entity))->loadJob('job-1'));
	}//end testLoadJobOfANonArrayPayloadIsNull()

	/**
	 * Running as the job owner delegates to the impersonator with the job uuid and returns its result.
	 *
	 * @return void
	 */
	public function testRunAsJobOwnerDelegatesToTheImpersonator(): void {
		$work = static fn (): string => 'done';
		$this->impersonator->expects(self::once())->method('runAsOwner')
			->with('job-9', $work)
			->willReturn('owner-result');

		self::assertSame('owner-result', $this->service(self::objectService(null))->runAsJobOwner('job-9', $work));
	}//end testRunAsJobOwnerDelegatesToTheImpersonator()
}//end class
