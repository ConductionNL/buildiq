<?php

/**
 * FormDestinationCheck against OpenRegister main's validator, which takes a
 * FormDestination instead of a schema and an options array.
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

use OCA\Buildiq\Service\FormDestinationCheck;
use OCA\Buildiq\Service\RegistrationFormTargetSchemaReader;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Service\Form\FormDestination;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * The FormDestination form of the validator call, each test in its own
 * process so the stand-in FormDestination never leaks into the rest of the suite.
 *
 * phpcs:disable CustomSniffs.Functions.NamedParameters
 */
#[CoversClass(FormDestinationCheck::class)]
#[UsesClass(RegistrationFormTargetSchemaReader::class)]
final class FormDestinationCheckDestinationGapsTest extends TestCase {

	/**
	 * Load the stand-in FormDestination.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		require_once __DIR__ . '/../../Fixtures/OpenRegister/FormDestinationFake.php';
	}//end setUp()

	/**
	 * The check over a readable `case` schema, with this validator in the container.
	 *
	 * @param object $validator The validator.
	 * @param Schema $schema    The destination schema.
	 *
	 * @return FormDestinationCheck
	 */
	private function check(object $validator, Schema $schema): FormDestinationCheck {
		$schema->method('getSlug')->willReturn('case');
		$register = $this->createMock(Register::class);
		$register->method('getSchemas')->willReturn([7]);
		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->method('find')->willReturn($register);
		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('find')->willReturn($schema);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturn(true);
		$container->method('get')->with(FormDestinationCheck::VALIDATOR)->willReturn($validator);

		return new FormDestinationCheck(
			container: $container,
			schemas: new RegistrationFormTargetSchemaReader(
				registerMapper: $registerMapper,
				schemaMapper: $schemaMapper,
				logger: $this->createMock(LoggerInterface::class),
			),
			logger: $this->createMock(LoggerInterface::class),
		);
	}//end check()

	/**
	 * The schema and the audience (as a string, or null for an internal form) ride on a FormDestination.
	 *
	 * @return void
	 */
	#[RunInSeparateProcess]
	public function testTheValidatorIsGivenAFormDestination(): void {
		$validator = new class {
			/**
			 * The destinations it was given.
			 *
			 * @var list<FormDestination>
			 */
			public array $destinations = [];

			/**
			 * OpenRegister main's signature.
			 *
			 * @param array<string, mixed> $mapping     The mapping.
			 * @param FormDestination      $destination The destination.
			 *
			 * @return array<int, array<string, mixed>>
			 */
			public function validate(array $mapping, FormDestination $destination): array {
				$this->destinations[] = $destination;
				return [['code' => 'seen', 'fields' => array_keys($mapping['fields'] ?? [])]];
			}
		};
		$schema = $this->createMock(Schema::class);
		$check  = $this->check($validator, $schema);

		$public = $check->check(register: 'dossiq', schema: 'case', mapping: ['fields' => ['a' => 'b']], options: ['audience' => 'public']);
		$internal = $check->check(register: 'dossiq', schema: 'case', mapping: []);

		self::assertSame([['code' => 'seen', 'fields' => ['a']]], $public);
		self::assertSame([['code' => 'seen', 'fields' => []]], $internal);
		self::assertCount(2, $validator->destinations);
		self::assertSame($schema, $validator->destinations[0]->schema);
		self::assertSame('public', $validator->destinations[0]->audience);
		self::assertNull($validator->destinations[1]->audience);
	}//end testTheValidatorIsGivenAFormDestination()
}//end class
