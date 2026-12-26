<?php

/**
 * DemoDataService when the shipped descriptor or the settings folder cannot be read.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\DemoDataService;
use OCA\Buildiq\Service\DemoImportTally;
use OCA\Buildiq\Service\OpenRegisterAppImport;
use OCA\Buildiq\Tests\Support\FunctionShadow;
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * A descriptor that exists but cannot be read, and a settings folder glob() cannot list.
 */
#[CoversClass(DemoDataService::class)]
#[UsesClass(OpenRegisterAppImport::class)]
#[UsesClass(DemoImportTally::class)]
final class DemoDataServiceUnreadableFilesTest extends TestCase {

	/**
	 * Temp app dir.
	 *
	 * @var string
	 */
	private string $appDir;

	/**
	 * The importer the container hands out; records what it was given.
	 *
	 * @var object
	 */
	private object $importer;

	protected function setUp(): void {
		$this->appDir = sys_get_temp_dir() . '/buildiq-demo-unreadable-' . uniqid();
		mkdir($this->appDir . '/lib/Settings', 0777, true);
		$data = [
			'x-openregister' => ['type' => 'mock', 'app' => 'buildiq'],
			'components' => [
				'registers' => ['buildiq' => ['schemas' => ['Thing']]],
				'schemas' => ['Thing' => ['type' => 'object']],
				'objects' => [['@self' => ['schema' => 'Thing'], 'name' => 'one']],
			],
		];
		file_put_contents($this->appDir . '/lib/Settings/buildiq_mock_register.json', json_encode($data));
		$this->importer = new class {
			/**
			 * How often the importer ran.
			 *
			 * @var int
			 */
			public int $calls = 0;

			/**
			 * Record the import.
			 *
			 * @param string               $appId   The app.
			 * @param array<string, mixed> $data    The data.
			 * @param string               $version The version.
			 * @param bool                 $force   Force.
			 *
			 * @return array<string, mixed>
			 */
			public function importFromApp(string $appId, array $data, string $version, bool $force): array {
				$this->calls++;
				return ['registers' => ['r'], 'schemas' => ['s'], 'objects' => ['o']];
			}
		};
	}//end setUp()

	protected function tearDown(): void {
		FunctionShadow::reset();
		@unlink($this->appDir . '/lib/Settings/buildiq_mock_register.json');
		@rmdir($this->appDir . '/lib/Settings');
		@rmdir($this->appDir . '/lib');
		@rmdir($this->appDir);
	}//end tearDown()

	/**
	 * The service over the temp app dir.
	 *
	 * @return DemoDataService
	 */
	private function service(): DemoDataService {
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getAppPath')->willReturn($this->appDir);
		$appManager->method('getAppVersion')->willReturn('1.0.0');
		$appManager->method('getInstalledApps')->willReturn(['openregister']);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($this->importer);

		return new DemoDataService($appManager, $container, $this->createMock(LoggerInterface::class));
	}//end service()

	/**
	 * Make file_get_contents() fail on the shipped descriptor only.
	 *
	 * @return void
	 */
	private function descriptorUnreadable(): void {
		$descriptor = $this->appDir . '/lib/Settings/buildiq_mock_register.json';
		FunctionShadow::override(
			'file_get_contents',
			static fn (array $args, callable $real): string|false => $args[0] === $descriptor ? false : $real(...$args)
		);
	}//end descriptorUnreadable()

	/**
	 * A readable descriptor is offered as example data with its object count.
	 *
	 * @return void
	 */
	public function testAReadableDescriptorIsOffered(): void {
		$ids = array_column($this->service()->listChoices(), 'objectCount', 'id');

		self::assertCount(2, $ids);
		self::assertContains(1, $ids);
	}//end testAReadableDescriptorIsOffered()

	/**
	 * A descriptor that exists but cannot be read offers only "None".
	 *
	 * @return void
	 */
	public function testAnUnreadableDescriptorOffersOnlyNone(): void {
		$this->descriptorUnreadable();

		$choices = $this->service()->listChoices();

		self::assertCount(1, $choices);
		self::assertSame(0, $choices[0]['objectCount']);
	}//end testAnUnreadableDescriptorOffersOnlyNone()

	/**
	 * Installing from a descriptor that cannot be read is refused before anything is imported.
	 *
	 * @return void
	 */
	public function testInstallingAnUnreadableDescriptorIsRefused(): void {
		$this->descriptorUnreadable();
		$service = $this->service();

		try {
			$service->install();
			self::fail('An unreadable descriptor must be refused.');
		} catch (RuntimeException $e) {
			self::assertStringStartsWith('The demo dataset could not be read: ', $e->getMessage());
		}

		self::assertSame(0, $this->importer->calls);
	}//end testInstallingAnUnreadableDescriptorIsRefused()

	/**
	 * A settings folder glob() cannot list declares no excluded schemas; the import still runs.
	 *
	 * @return void
	 */
	public function testAnUnlistableSettingsFolderDeclaresNothingAndStillImports(): void {
		$globbed = 0;
		FunctionShadow::override('glob', static function () use (&$globbed): bool {
			$globbed++;
			return false;
		});

		$result = $this->service()->install();

		self::assertSame(2, $globbed, 'both the base files and the register.d fragments are listed');
		self::assertSame(1, $this->importer->calls);
		self::assertSame(1, $result['declared']);
	}//end testAnUnlistableSettingsFolderDeclaresNothingAndStillImports()
}//end class
