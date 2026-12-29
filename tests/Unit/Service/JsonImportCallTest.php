<?php

/**
 * JsonImportCallTest
 *
 * @category  Test
 * @package   OCA\Buildiq\Tests\Unit\Service
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\JsonImportCall;
use OCA\OpenRegister\Kernel\Contracts\RegisterInterface;
use OCA\OpenRegister\Kernel\Contracts\SchemaInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ImportRequest;
use OCP\IUser;
use PHPUnit\Framework\TestCase;

/**
 * Tests for {@see JsonImportCall}: it reads the form off the importer's own signature.
 * The whole import is covered through AppRecordsImporterTest.
 */
class JsonImportCallTest extends TestCase {
	/**
	 * An importer that takes an ImportRequest is called with one, carrying the file, register, schema and user.
	 *
	 * @return void
	 */
	public function testAnImportRequestImporterGetsOneRequest(): void {
		$register = $this->createMock(RegisterInterface::class);
		$schema   = $this->createMock(SchemaInterface::class);
		$user     = $this->createMock(IUser::class);
		$importer = new class {
			/**
			 * Echoes what it was asked.
			 *
			 * @param ImportRequest $request The import.
			 *
			 * @return array<string,mixed> The request's parts.
			 */
			public function importFromJson(ImportRequest $request): array {
				return [$request->filePath, $request->scope->register, $request->scope->schema, $request->scope->currentUser];
			}
		};

		$result = (new JsonImportCall())->run(target: ['importer' => $importer, 'register' => $register, 'user' => $user, 'schema' => $schema], path: '/tmp/x.json');

		$this->assertSame(['/tmp/x.json', $register, $schema, $user], $result);
	}//end testAnImportRequestImporterGetsOneRequest()

	/**
	 * An importer with the named-parameter form gets the file, register, schema and user as named arguments.
	 *
	 * @return void
	 */
	public function testANamedParameterImporterGetsNamedArguments(): void {
		$register = $this->createMock(RegisterInterface::class);
		$schema   = $this->createMock(SchemaInterface::class);
		$user     = $this->createMock(IUser::class);
		$importer = new class {
			/**
			 * Echoes what it was asked.
			 *
			 * @param string     $filePath    The file.
			 * @param mixed      $register    The register.
			 * @param mixed      $schema      The schema.
			 * @param IUser|null $currentUser The user.
			 *
			 * @return array<string,mixed> The arguments.
			 */
			public function importFromJson(string $filePath, mixed $register = null, mixed $schema = null, ?IUser $currentUser = null): array {
				return [$filePath, $register, $schema, $currentUser];
			}
		};

		$result = (new JsonImportCall())->run(target: ['importer' => $importer, 'register' => $register, 'user' => $user, 'schema' => $schema], path: '/tmp/y.json');

		$this->assertSame(['/tmp/y.json', $register, $schema, $user], $result);
	}//end testANamedParameterImporterGetsNamedArguments()
}//end class
