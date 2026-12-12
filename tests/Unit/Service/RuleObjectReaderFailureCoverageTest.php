<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Unit tests for RuleObjectReader when the register lookup fails or the search answers a count.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\RuleObjectReader;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * A failed register lookup and a non-list search result both read as no rows.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */
#[CoversClass(RuleObjectReader::class)]
final class RuleObjectReaderFailureCoverageTest extends TestCase {

	/**
	 * A register lookup that throws is logged, cached as unresolvable, and no search runs.
	 *
	 * @return void
	 */
	public function testRegisterLookupFailureReadsAsNoRows(): void {
		$objectService = $this->createMock(ObjectServiceInterface::class);
		$objectService->expects($this->never())->method('searchObjects');
		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->expects($this->once())->method('find')->willThrowException(new RuntimeException('db down'));
		$logger = $this->createMock(LoggerInterface::class);
		$messages = [];
		$logger->method('warning')->willReturnCallback(
			static function (string $message, array $context = []) use (&$messages): void {
				$messages[] = [$message, $context];
			}
		);

		$reader = new RuleObjectReader($objectService, $registerMapper, $this->createMock(SchemaMapper::class), $logger);

		$this->assertSame([], $reader->findScoped('rule-set', []));
		$this->assertSame([], $reader->findAsSystem('rule-set', []));
		$this->assertSame(
			['Buildiq: could not resolve the rule-engine register or schema', ['schema' => 'rule-set', 'exception' => 'db down']],
			$messages[0]
		);
		$this->assertCount(2, $messages);

	}//end testRegisterLookupFailureReadsAsNoRows()

	/**
	 * A search answering a count instead of a list reads as no rows.
	 *
	 * @return void
	 */
	public function testCountResultReadsAsNoRows(): void {
		$register = new Register();
		$register->setId(7);
		$register->setSchemas([101]);
		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->method('find')->willReturn($register);
		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('findIdsBySlugs')->willReturn(['rule-set' => ['101']]);
		$objectService = $this->createMock(ObjectServiceInterface::class);
		$objectService->expects($this->once())->method('searchObjects')
			->with(['@self' => ['register' => 7, 'schema' => 101]], true, true)
			->willReturn(3);

		$reader = new RuleObjectReader($objectService, $registerMapper, $schemaMapper, $this->createMock(LoggerInterface::class));

		$this->assertSame([], $reader->findScoped('rule-set', []));

	}//end testCountResultReadsAsNoRows()

}//end class
