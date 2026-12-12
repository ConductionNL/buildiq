<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Unit tests for how ReleaseTestGate reads the id of a stored test run whose entity has no uuid.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use DateTime;
use OCA\Buildiq\Service\AppTestSuiteService;
use OCA\Buildiq\Service\ReleaseTestGate;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Without a uuid on the entity, the id comes from its serialised `id`, `uuid` or `@self.id`.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */
#[CoversClass(ReleaseTestGate::class)]
final class ReleaseTestGateSavedIdCoverageTest extends TestCase {

	/**
	 * Serialised entity, expected run id.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: string}>
	 */
	public static function serialised(): array {
		return [
			'id' => [['id' => 'run-1', 'uuid' => 'other'], 'run-1'],
			'uuid' => [['uuid' => ' run-2 '], 'run-2'],
			'@self.id' => [['@self' => ['id' => 'run-3']], 'run-3'],
			'nothing' => [[], ''],
		];

	}//end serialised()

	/**
	 * A manual run stored as an entity without a uuid takes its id from the serialised object.
	 *
	 * @param array<string, mixed> $json     What the entity serialises to.
	 * @param string               $expected The run id.
	 *
	 * @return void
	 */
	#[DataProvider('serialised')]
	public function testRunIdFromSerialisedEntity(array $json, string $expected): void {
		$suite = $this->createMock(AppTestSuiteService::class);
		$suite->method('run')->willReturn(['passed' => 1, 'failed' => 0, 'skipped' => 0, 'checks' => []]);
		$entity = $this->createMock(ObjectEntity::class);
		$entity->method('getUuid')->willReturn(null);
		$entity->expects($this->once())->method('jsonSerialize')->willReturn($json);
		$objectService = $this->createMock(ObjectServiceInterface::class);
		$objectService->method('saveObject')->willReturn($entity);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new DateTime('2026-11-14T09:00:00+00:00'));

		$gate = new ReleaseTestGate(suite: $suite, objectService: $objectService, time: $time, logger: $this->createMock(LoggerInterface::class));
		$run = $gate->runManually(['id' => 'app-1'], ['id' => 'ver-1']);

		$this->assertSame($expected, $run['id']);
		$this->assertSame('manual', $run['trigger']);

	}//end testRunIdFromSerialisedEntity()

}//end class
