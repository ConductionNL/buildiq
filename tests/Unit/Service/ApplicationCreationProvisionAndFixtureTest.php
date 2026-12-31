<?php

/**
 * Register provisioning without seed schemas, and the wizard fixture loader's refusals.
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

use OCA\Buildiq\Exception\WizardCreationException;
use OCA\Buildiq\Service\ApplicationCreationService;
use OCA\Buildiq\Service\RegisterStore;
use OCA\Buildiq\Service\SlugValidator;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Service\RegisterService;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use OCA\Buildiq\Tests\Support\FunctionShadow;

/**
 * Pins provisionRegister()'s no-schema path and loadWizardFixture()'s errors.
 */
#[CoversClass(ApplicationCreationService::class)]
#[UsesClass(WizardCreationException::class)]
#[UsesClass(RegisterStore::class)]
class ApplicationCreationProvisionAndFixtureTest extends TestCase {

	/**
	 * Fixture files this test wrote, removed again in tearDown().
	 *
	 * @var list<string>
	 */
	private array $tempFixtures = [];

	/**
	 * @var RegisterMapper&MockObject
	 */
	private RegisterMapper&MockObject $registerMapper;

	/**
	 * @var SchemaMapper&MockObject
	 */
	private SchemaMapper&MockObject $schemaMapper;

	/**
	 * The service under test.
	 *
	 * @var ApplicationCreationService
	 */
	private ApplicationCreationService $service;

	/**
	 * Wire the service over mapper doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->registerMapper = $this->createMock(RegisterMapper::class);
		$this->schemaMapper = $this->createMock(SchemaMapper::class);
		$this->service = new ApplicationCreationService(
			logger: $this->createMock(LoggerInterface::class),
			store: new RegisterStore(
				objectService: $this->createMock(ObjectServiceInterface::class),
				registerMapper: $this->registerMapper,
				schemaMapper: $this->schemaMapper
			),
			registerService: $this->createMock(RegisterService::class),
			userSession: $this->createMock(IUserSession::class),
			slugValidator: new SlugValidator(),
		);
	}//end setUp()

	/**
	 * Remove any fixture file the test wrote.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		FunctionShadow::reset();
		foreach ($this->tempFixtures as $path) {
			if (file_exists($path) === true) {
				unlink($path);
			}
		}

		parent::tearDown();
	}//end tearDown()

	/**
	 * A version without seed schemas creates its register and never rewrites it.
	 *
	 * @return void
	 */
	public function testProvisionRegisterWithoutSchemasCreatesTheRegisterOnly(): void {
		$created = [];
		$this->registerMapper->expects($this->once())->method('createFromArray')->willReturnCallback(
			static function (array $fields) use (&$created): Register {
				$created[] = $fields;
				return new Register();
			}
		);
		$this->registerMapper->expects($this->never())->method('update');
		$this->schemaMapper->expects($this->never())->method('createFromArray');

		$this->invoke(
			method: 'provisionRegister',
			args: [['registerSlug' => 'permits-v1', 'appSlug' => 'permits', 'slug' => 'v1', 'schemas' => []]]
		);

		self::assertSame('permits-v1', $created[0]['slug']);
		self::assertSame([], $created[0]['schemas']);
	}//end testProvisionRegisterWithoutSchemasCreatesTheRegisterOnly()

	/**
	 * A fixture that does not exist is refused with the load step named.
	 *
	 * @return void
	 */
	public function testMissingFixtureIsRefused(): void {
		try {
			$this->invoke(method: 'loadWizardFixture', args: [['name' => 'cov-unit-7-absent', 'shape' => 'object']]);
			self::fail('A missing fixture must be refused.');
		} catch (WizardCreationException $e) {
			self::assertSame('load-default-cov-unit-7-absent', $e->getFailedAtStep());
			self::assertSame('wizard_rollback', $e->getErrorCode());
			self::assertSame('none', $e->getRollbackStatus());
			self::assertStringStartsWith('Default cov-unit-7-absent fixture not found at ', $e->getMessage());
		}
	}//end testMissingFixtureIsRefused()

	/**
	 * A fixture that decodes to a scalar is refused, naming the expected shape.
	 *
	 * @return void
	 */
	public function testScalarFixtureIsRefused(): void {
		$name = 'cov-unit-7-scalar-' . getmypid();
		$path = __DIR__ . '/../../../lib/Resources/wizard/default-' . $name . '.json';
		$this->tempFixtures[] = $path;
		file_put_contents($path, '"just a string"');

		try {
			$this->invoke(method: 'loadWizardFixture', args: [['name' => $name, 'shape' => 'array']]);
			self::fail('A scalar fixture must be refused.');
		} catch (WizardCreationException $e) {
			self::assertSame('load-default-' . $name, $e->getFailedAtStep());
			self::assertSame('Default ' . $name . ' fixture is not a JSON array.', $e->getMessage());
			self::assertSame('none', $e->getRollbackStatus());
		}
	}//end testScalarFixtureIsRefused()

	/**
	 * Invoke a private service step.
	 *
	 * @param string            $method The method.
	 * @param array<int, mixed> $args   Its positional arguments.
	 *
	 * @return mixed
	 */
	private function invoke(string $method, array $args): mixed {
		$parts = ['loadWizardFixture' => ['fixtures', 'load'], 'provisionRegister' => ['registers', 'provisionRegister']];
		[$property, $name] = $parts[$method];
		$part = (new \ReflectionProperty($this->service, $property))->getValue($this->service);

		return $part->$name(...$args);
	}//end invoke()

	/**
	 * A fixture that exists but cannot be read is refused with the load step named.
	 *
	 * @return void
	 */
	public function testUnreadableFixtureIsRefused(): void {
		FunctionShadow::override(
			'file_get_contents',
			static fn (array $args, callable $real): string|false => str_ends_with((string)$args[0], '/default-manifest.json') ? false : $real(...$args)
		);

		try {
			$this->invoke(method: 'loadWizardFixture', args: [['name' => 'manifest', 'shape' => 'object']]);
			self::fail('An unreadable fixture must be refused.');
		} catch (WizardCreationException $e) {
			self::assertSame('load-default-manifest', $e->getFailedAtStep());
			self::assertSame('wizard_rollback', $e->getErrorCode());
			self::assertSame('none', $e->getRollbackStatus());
			self::assertSame('Could not read default manifest fixture.', $e->getMessage());
		}
	}//end testUnreadableFixtureIsRefused()
}//end class
