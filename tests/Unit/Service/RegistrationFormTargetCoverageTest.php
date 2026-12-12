<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\AuthoredRowReader;
use OCA\Buildiq\Service\FormDestinationCheck;
use OCA\Buildiq\Service\RegistrationFormAuthoringService;
use OCA\Buildiq\Service\RegistrationFormTargetSchemaReader;
use OCA\Buildiq\Service\RegistrationFormTargetWarnings;
use OCA\Buildiq\Service\RegistrationFormValidator;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * RegistrationFormAuthoringService::targetFor and the malformed-entry skips
 * of RegistrationFormTargetWarnings::mappingOf.
 */
#[CoversClass(RegistrationFormAuthoringService::class)]
#[CoversClass(RegistrationFormTargetWarnings::class)]
#[UsesClass(RegistrationFormTargetSchemaReader::class)]
#[UsesClass(AuthoredRowReader::class)]
final class RegistrationFormTargetCoverageTest extends TestCase {

	/**
	 * targetFor reads the target schema's properties and the channel property's enum.
	 *
	 * @return void
	 */
	public function testTargetForReadsPropertiesAndChannels(): void {
		$schema = $this->createMock(Schema::class);
		$schema->method('getSlug')->willReturn('Melding');
		$schema->method('getProperties')->willReturn([
			'title' => ['type' => 'string'],
			'channel' => ['type' => 'string', 'enum' => ['web', 'phone', '', 3]],
		]);
		$register = $this->createMock(Register::class);
		$register->method('getSchemas')->willReturn([4]);
		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->method('find')->with('meldingen')->willReturn($register);
		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('find')->willReturn($schema);

		$reader = new RegistrationFormTargetSchemaReader(
			registerMapper: $registerMapper,
			schemaMapper: $schemaMapper,
			logger: $this->createMock(LoggerInterface::class)
		);
		$service = new RegistrationFormAuthoringService(
			objectService: $this->createMock(ObjectServiceInterface::class),
			appConfig: $this->createMock(IAppConfig::class),
			validator: new RegistrationFormValidator(),
			targetSchema: $reader,
			destination: new RegistrationFormTargetWarnings(check: $this->createMock(FormDestinationCheck::class))
		);

		self::assertSame(
			['properties' => ['title', 'channel'], 'channels' => ['web', 'phone'], 'note' => null],
			$service->targetFor('meldingen', 'melding', 'channel')
		);
		self::assertSame(
			['properties' => ['title', 'channel'], 'channels' => null, 'note' => null],
			$service->targetFor('meldingen', 'melding')
		);
	}

	/**
	 * Non-array fields and presets are skipped when the mapping is built.
	 *
	 * @return void
	 */
	public function testMappingOfSkipsNonArrayFieldsAndPresets(): void {
		$warnings = new RegistrationFormTargetWarnings(check: $this->createMock(FormDestinationCheck::class));

		$mapping = $warnings->mappingOf([
			'fields' => ['junk', ['name' => 'title', 'type' => 'text'], ['type' => 'nameless']],
			'presets' => ['junk', ['field' => 'status', 'value' => 'new'], ['value' => 'no field']],
		]);

		self::assertSame([
			'fields' => [['field' => 'title', 'property' => 'title', 'type' => 'text']],
			'fixed' => ['status' => 'new'],
		], $mapping);
	}
}
