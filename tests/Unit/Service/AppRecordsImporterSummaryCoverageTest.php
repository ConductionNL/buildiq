<?php

/**
 * AppRecordsImporter summary coverage test.
 *
 * The import summary may count with integers or with lists; anything else
 * counts as nothing, a summary that is not an array means nothing was taken,
 * and a companion schema that cannot be found is skipped while the others
 * still import.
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

use OCA\Buildiq\Service\AppRecordsImporter;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Kernel\Contracts\ObjectImporterInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ImportRequest;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

// The importer contract is only declared when this stub is loaded; without it the service reports import_unavailable.
require_once __DIR__ . '/../../stubs/openregister-import.stub.php';

/**
 * Covers AppRecordsImporter's summary counting and schema lookup.
 */
#[CoversClass(AppRecordsImporter::class)]
#[UsesClass(\OCA\Buildiq\Service\JsonImportCall::class)]
final class AppRecordsImporterSummaryCoverageTest extends TestCase {

	/**
	 * Schemas the importer was called for, by slug.
	 *
	 * @var list<string>
	 */
	private array $importedSlugs = [];

	/**
	 * The importer under a fixed answer.
	 *
	 * @param mixed $answer What importFromJson returns.
	 *
	 * @return AppRecordsImporter
	 */
	private function service(mixed $answer): AppRecordsImporter {
		$this->importedSlugs = [];
		$seen = function (string $slug): void {
			$this->importedSlugs[] = $slug;
		};
		$importer = new class($answer, $seen) {
			/**
			 * @param mixed    $answer The answer.
			 * @param \Closure $seen   Records the schema imported.
			 */
			public function __construct(private readonly mixed $answer, private readonly \Closure $seen) {
			}

			/**
			 * @param ImportRequest $request The import.
			 *
			 * @return mixed
			 */
			public function importFromJson(ImportRequest $request): mixed {
				($this->seen)((string)$request->scope->schema->getSlug());
				return $this->answer;
			}
		};

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(static function (string $id) use ($importer): object {
			self::assertSame(ObjectImporterInterface::class, $id);
			return $importer;
		});

		$registers = $this->createMock(RegisterMapper::class);
		$registers->method('find')->willReturn(new Register());

		$schemas = $this->createMock(SchemaMapper::class);
		$schemas->method('find')->willReturnCallback(
			static function (string|int $id): Schema {
				if ($id !== 8) {
					throw new RuntimeException('no schema');
				}

				$schema = new Schema();
				$schema->setSlug('zaak');
				return $schema;
			}
		);

		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturn($this->createMock(IUser::class));

		return new AppRecordsImporter($registers, $schemas, $users, $container);
	}//end service()

	/**
	 * Three zaak records.
	 *
	 * @return array<string, string>
	 */
	private static function files(): array {
		return ['data/zaak.jsonl' => "{\"a\":1}\n{\"a\":2}\n{\"a\":3}\n"];
	}//end files()

	/**
	 * The installed app, with one companion schema that no longer exists.
	 *
	 * @return array<string, mixed>
	 */
	private static function installed(): array {
		return ['owner' => 'sanne', 'register' => 'vergunningen', 'companionSchemas' => [99, 8]];
	}//end installed()

	/**
	 * Integer counts are taken as they are; a count that is neither int nor list is zero.
	 *
	 * @return void
	 */
	public function testIntegerCountsAreTakenAndOtherValuesCountZero(): void {
		$report = $this->service(['created' => 2, 'updated' => 'many'])->import(files: self::files(), installed: self::installed());

		$this->assertSame(['zaak'], $this->importedSlugs, 'The missing companion schema is skipped; the found one imports.');
		$this->assertSame(
			['imported' => 2, 'failed' => 1, 'schemas' => [['schema' => 'zaak', 'imported' => 2, 'failed' => 1, 'error' => 'records_refused']]],
			$report
		);
	}//end testIntegerCountsAreTakenAndOtherValuesCountZero()

	/**
	 * A summary that is not an array means none of the records were taken.
	 *
	 * @return void
	 */
	public function testANonArraySummaryImportsNothing(): void {
		$report = $this->service(['JSON' => 'done'])->import(files: self::files(), installed: self::installed());

		$this->assertSame(0, $report['imported']);
		$this->assertSame(3, $report['failed']);
		$this->assertSame('records_refused', $report['schemas'][0]['error']);
	}//end testANonArraySummaryImportsNothing()
}//end class
