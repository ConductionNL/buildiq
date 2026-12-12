<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Unit tests for SpreadsheetAppSource's size and column limits and an unresolvable importer.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use InvalidArgumentException;
use OCA\Buildiq\Service\SpreadsheetAppSource;
use OCA\Buildiq\Service\SpreadsheetHeaderReader;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Kernel\Contracts\ObjectImporterInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

// OpenRegister's import contract; guarded, so a real OpenRegister beside the tests wins.
require_once __DIR__ . '/../../stubs/openregister-import.stub.php';

/**
 * A file one byte over the limit, too many columns, a nameless file and a container that cannot resolve the importer.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */
#[CoversClass(SpreadsheetAppSource::class)]
#[UsesClass(SpreadsheetHeaderReader::class)]
final class SpreadsheetAppSourceLimitsCoverageTest extends TestCase {

	/**
	 * A file whose base64 passes the length check but decodes one byte over the limit is refused.
	 *
	 * @return void
	 */
	public function testDecodedFileOneByteOverTheLimitIsRefused(): void {
		$source = new SpreadsheetAppSource(container: $this->createMock(ContainerInterface::class));

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('The file is larger than 10 MB.');

		$source->read(['name' => 'big.csv', 'content' => base64_encode(str_repeat('a', SpreadsheetAppSource::MAX_BYTES + 1))]);

	}//end testDecodedFileOneByteOverTheLimitIsRefused()

	/**
	 * A header row with more columns than allowed is refused.
	 *
	 * @return void
	 */
	public function testTooManyColumnsAreRefused(): void {
		$header = array_map(static fn (int $i): string => 'c' . $i, range(1, SpreadsheetAppSource::MAX_COLUMNS + 1));

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('The file has more than 200 columns.');

		SpreadsheetAppSource::checkedColumns($header);

	}//end testTooManyColumnsAreRefused()

	/**
	 * Exactly the maximum number of columns is accepted.
	 *
	 * @return void
	 */
	public function testMaximumColumnsAreAccepted(): void {
		$header = array_map(static fn (int $i): string => 'c' . $i, range(1, SpreadsheetAppSource::MAX_COLUMNS));

		$this->assertCount(SpreadsheetAppSource::MAX_COLUMNS, SpreadsheetAppSource::checkedColumns($header));

	}//end testMaximumColumnsAreAccepted()

	/**
	 * A file name without a stem titles the schema "Records".
	 *
	 * @return void
	 */
	public function testNamelessFileIsTitledRecords(): void {
		$schema = SpreadsheetAppSource::schemaFor('.csv', ['Naam']);

		$this->assertSame('Records', $schema['title']);
		$this->assertSame('Naam', $schema['configuration']['objectNameField']);

	}//end testNamelessFileIsTitledRecords()

	/**
	 * A container that throws for the importer makes undo answer false and import refuse.
	 *
	 * @return void
	 */
	public function testUnresolvableImporterFailsUndoAndImport(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->expects($this->exactly(2))->method('get')
			->with(ObjectImporterInterface::class)
			->willThrowException(new RuntimeException('not bound'));
		$source = new SpreadsheetAppSource(container: $container);

		$this->assertFalse($source->undo('job-1'));

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('OpenRegister\'s import is not available on this instance.');
		$source->import(['bytes' => 'a', 'extension' => 'csv', 'format' => 'csv'], new Register(), new Schema(), null);

	}//end testUnresolvableImporterFailsUndoAndImport()

}//end class
