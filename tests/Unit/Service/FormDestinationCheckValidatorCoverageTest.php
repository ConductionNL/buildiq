<?php

/**
 * FormDestinationCheck when OpenRegister's validator cannot be had or answers oddly.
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

use OCA\Buildiq\Service\FormDestinationCheck;
use OCA\Buildiq\Service\RegistrationFormTargetSchemaReader;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The validator lookup's failures, and a validator answering something that is not a list.
 */
#[CoversClass(FormDestinationCheck::class)]
#[UsesClass(RegistrationFormTargetSchemaReader::class)]
class FormDestinationCheckValidatorCoverageTest extends TestCase {

	/**
	 * The check over a readable `case` schema and this container.
	 *
	 * @param ContainerInterface $container The container holding (or not) the validator.
	 * @param LoggerInterface    $logger    The logger.
	 *
	 * @return FormDestinationCheck
	 */
	private function check(ContainerInterface $container, LoggerInterface $logger): FormDestinationCheck {
		$schema = $this->createMock(Schema::class);
		$schema->method('getSlug')->willReturn('case');
		$register = $this->createMock(Register::class);
		$register->method('getSchemas')->willReturn([7]);
		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->method('find')->willReturn($register);
		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('find')->willReturn($schema);

		return new FormDestinationCheck(
			container: $container,
			schemas: new RegistrationFormTargetSchemaReader(
				registerMapper: $registerMapper,
				schemaMapper: $schemaMapper,
				logger: $this->createMock(LoggerInterface::class),
			),
			logger: $logger,
		);
	}//end check()

	/**
	 * A container that holds this value under the validator's id.
	 *
	 * @param mixed $validator The value.
	 *
	 * @return ContainerInterface
	 */
	private function containerHolding(mixed $validator): ContainerInterface {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturn(true);
		$container->method('get')->with(FormDestinationCheck::VALIDATOR)->willReturn($validator);
		return $container;
	}//end containerHolding()

	/**
	 * A container whose lookup throws leaves the form unchecked, with a warning.
	 *
	 * @return void
	 */
	public function testAValidatorLookupThatThrowsLeavesTheFormUnchecked(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturn(true);
		$container->method('get')->willThrowException(new RuntimeException('cannot build'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('warning')
			->with('Buildiq: OpenRegister form validator unavailable: cannot build', self::anything());

		$findings = $this->check($container, $logger)->check(register: 'dossiq', schema: 'case', mapping: []);

		self::assertSame([FormDestinationCheck::DESTINATION_UNCHECKED], array_column($findings, 'code'));
	}//end testAValidatorLookupThatThrowsLeavesTheFormUnchecked()

	/**
	 * A container entry that is no object, or an object without validate(), is no validator.
	 *
	 * @return void
	 */
	public function testAnEntryThatCannotValidateIsNoValidator(): void {
		foreach (['a string', new \stdClass()] as $entry) {
			$findings = $this->check($this->containerHolding($entry), $this->createMock(LoggerInterface::class))
				->check(register: 'dossiq', schema: 'case', mapping: []);

			self::assertSame([FormDestinationCheck::DESTINATION_UNCHECKED], array_column($findings, 'code'));
		}
	}//end testAnEntryThatCannotValidateIsNoValidator()

	/**
	 * A validator answering something other than an array gives no findings; in an array,
	 * entries that are not findings are dropped and the rest are re-indexed.
	 *
	 * @return void
	 */
	public function testOnlyArrayFindingsCount(): void {
		$validator = new class {
			/**
			 * Answers queued in order.
			 *
			 * @var array<int, mixed>
			 */
			public array $answers = [null, ['junk', ['code' => 'x'], 3]];

			/**
			 * The old OpenRegister signature.
			 *
			 * @param array<string, mixed> $mapping The mapping.
			 * @param object               $schema  The schema.
			 * @param array<string, mixed> $options The options.
			 *
			 * @return mixed
			 */
			public function validate(array $mapping, object $schema, array $options = []): mixed {
				return array_shift($this->answers);
			}
		};
		$check = $this->check($this->containerHolding($validator), $this->createMock(LoggerInterface::class));

		self::assertSame([], $check->check(register: 'dossiq', schema: 'case', mapping: []));
		self::assertSame([['code' => 'x']], $check->check(register: 'dossiq', schema: 'case', mapping: []));
	}//end testOnlyArrayFindingsCount()
}//end class
