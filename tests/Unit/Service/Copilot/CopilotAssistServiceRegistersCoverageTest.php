<?php

/**
 * Buildiq CopilotAssistService register-resolution coverage tests.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service\Copilot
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

namespace OCA\Buildiq\Tests\Unit\Service\Copilot;

use OCA\Buildiq\Service\Copilot\CopilotAssistService;
use OCA\Buildiq\Service\Copilot\CopilotTextTask;
use OCA\Buildiq\Service\CopilotService;
use OCA\Buildiq\Service\FeelCellCondition;
use OCA\Buildiq\Service\FeelParser;
use OCA\Buildiq\Service\RegistrationFormTargetSchemaReader;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use RuntimeException;

/**
 * Which registers a field-mapping assist may read a target schema from.
 */
final class CopilotAssistServiceRegistersCoverageTest extends TestCase {

	/**
	 * Object service double.
	 *
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface&MockObject $objects;

	/**
	 * Build the doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objects = $this->createMock(ObjectServiceInterface::class);
	}//end setUp()

	/**
	 * Invoke a private method on a fresh service.
	 *
	 * @param string $name Method.
	 * @param array<int,mixed> $args Positional args.
	 *
	 * @return mixed
	 */
	private function call(string $name, array $args): mixed {
		$service = new CopilotAssistService(
			copilotService: $this->createMock(CopilotService::class),
			textTask: $this->createMock(CopilotTextTask::class),
			feelParser: new FeelParser(),
			cellCondition: new FeelCellCondition(),
			schemaReader: new RegistrationFormTargetSchemaReader(
				registerMapper: $this->createMock(RegisterMapper::class),
				schemaMapper: $this->createMock(SchemaMapper::class),
				logger: $this->createMock(LoggerInterface::class),
			),
			objectService: $this->objects,
		);

		return (new ReflectionMethod(CopilotAssistService::class, $name))->invokeArgs($service, $args);
	}//end call()

	/**
	 * Version registers come first (an unnamed one derived from its slug), then
	 * every data register binding, deduplicated; empty and non-array bindings are dropped.
	 *
	 * @return void
	 */
	public function testAppRegisterSlugsCombinesVersionAndDataRegisters(): void {
		$this->objects->expects(self::once())->method('searchObjectsBySlug')
			->with('buildiq', 'applicationVersion', ['application' => 'app-1'], true, false)
			->willReturn([
				['slug' => 'main', 'register' => 'openbuild-permits-main'],
				['slug' => 'next'],
			]);

		self::assertSame(
			['openbuild-permits-main', 'openbuild-permits-next', 'shared-data'],
			$this->call('appRegisterSlugs', [[
				'uuid' => 'app-1',
				'slug' => 'permits',
				'dataRegisters' => [['register' => 'shared-data'], 'not-a-binding', ['schema' => 'x'], ['register' => 'openbuild-permits-main']],
			]])
		);
	}//end testAppRegisterSlugsCombinesVersionAndDataRegisters()

	/**
	 * A failing version search yields no version registers rather than an error.
	 *
	 * @return void
	 */
	public function testAFailingVersionSearchYieldsNoVersions(): void {
		$this->objects->method('searchObjectsBySlug')->willThrowException(new RuntimeException('down'));

		self::assertSame([], $this->call('appVersions', [['id' => 'app-1']]));
	}//end testAFailingVersionSearchYieldsNoVersions()

	/**
	 * A count instead of rows yields no versions.
	 *
	 * @return void
	 */
	public function testACountInsteadOfRowsYieldsNoVersions(): void {
		$this->objects->method('searchObjectsBySlug')->willReturn(4);

		self::assertSame([], $this->call('appVersions', [['id' => 'app-1']]));
	}//end testACountInsteadOfRowsYieldsNoVersions()

	/**
	 * A context value that is not a string reads as empty; a string is trimmed.
	 *
	 * @return void
	 */
	public function testContextStringIgnoresNonStrings(): void {
		self::assertSame('', $this->call('contextString', [['targetSchema' => ['permit']], 'targetSchema']));
		self::assertSame('', $this->call('contextString', [['targetSchema' => 7], 'targetSchema']));
		self::assertSame('permit', $this->call('contextString', [['targetSchema' => '  permit '], 'targetSchema']));
	}//end testContextStringIgnoresNonStrings()
}//end class
