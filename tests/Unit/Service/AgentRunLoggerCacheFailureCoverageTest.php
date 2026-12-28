<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Unit tests for AgentRunLogger when the trace cache fails or holds a corrupt entry.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\AgentRunLogger;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\ICache;
use OCP\ICacheFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * A trace that cannot be kept yields no id; a corrupt cached trace reads as missing.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */
#[CoversClass(AgentRunLogger::class)]
#[UsesClass(ObjectRecord::class)]
final class AgentRunLoggerCacheFailureCoverageTest extends TestCase {

	/**
	 * A logger over the given cache.
	 *
	 * @param ICache                 $cache   The trace cache.
	 * @param LoggerInterface        $logger  The PSR logger.
	 * @param ObjectServiceInterface $objects The object service.
	 *
	 * @return AgentRunLogger
	 */
	private function runLogger(ICache $cache, LoggerInterface $logger, ObjectServiceInterface $objects): AgentRunLogger {
		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('createDistributed')->willReturn($cache);

		return new AgentRunLogger(objectService: $objects, logger: $logger, cacheFactory: $factory);

	}//end runLogger()

	/**
	 * A cache write that throws returns no trace id and logs a warning.
	 *
	 * @return void
	 */
	public function testTraceThatCannotBeKeptHasNoId(): void {
		$cache = $this->createMock(ICache::class);
		$cache->expects($this->once())->method('set')->willThrowException(new RuntimeException('redis gone'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')
			->with('Buildiq AgentRunLogger: could not keep the model steps of a plan: redis gone');

		$id = $this->runLogger($cache, $logger, $this->createMock(ObjectServiceInterface::class))
			->rememberTrace(agent: ['id' => 'agent-1'], userId: 'alice', trace: ['modelSteps' => []]);

		$this->assertSame('', $id);

	}//end testTraceThatCannotBeKeptHasNoId()

	/**
	 * A cached trace that is not a JSON object is removed and the run records its trace as missing.
	 *
	 * @return void
	 */
	public function testCorruptCachedTraceIsRemovedAndReadsAsMissing(): void {
		$traceId = str_repeat('ab', 16);
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturn('42');
		$cache->expects($this->once())->method('remove');
		$saved = [];
		$objects = $this->createMock(ObjectServiceInterface::class);
		$objects->method('saveObject')->willReturnCallback(
			function (array $object) use (&$saved): ObjectEntity {
				$saved = $object;
				$entity = $this->createMock(ObjectEntity::class);
				$entity->method('jsonSerialize')->willReturn($object);
				return $entity;
			}
		);

		$this->runLogger($cache, $this->createMock(LoggerInterface::class), $objects)->log(
			agent: ['id' => 'agent-1'],
			userId: 'alice',
			run: ['prompt' => 'p', 'plan' => [], 'toolCalls' => [], 'outcome' => 'applied', 'traceId' => $traceId]
		);

		$this->assertTrue($saved['traceMissing']);
		$this->assertSame([], $saved['modelSteps']);

	}//end testCorruptCachedTraceIsRemovedAndReadsAsMissing()

}//end class
