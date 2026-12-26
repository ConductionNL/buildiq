<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\DemoDataService;
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * DemoDataService::install with a dataset that declares no objects.
 */
#[CoversClass(DemoDataService::class)]
#[UsesClass(\OCA\Buildiq\Service\OpenRegisterAppImport::class)]
#[UsesClass(\OCA\Buildiq\Service\DemoImportTally::class)]
final class DemoDataServiceNoObjectsCoverageTest extends TestCase {

	/**
	 * Temp app dir.
	 *
	 * @var string
	 */
	private string $appDir;

	protected function setUp(): void {
		$this->appDir = sys_get_temp_dir() . '/buildiq-demo-noobj-' . uniqid();
		mkdir($this->appDir . '/lib/Settings', 0777, true);
	}

	protected function tearDown(): void {
		@unlink($this->appDir . '/lib/Settings/buildiq_mock_register.json');
		@rmdir($this->appDir . '/lib/Settings');
		@rmdir($this->appDir . '/lib');
		@rmdir($this->appDir);
	}

	/**
	 * A registers-and-schemas-only dataset passes the guard and imports, reporting zero objects.
	 *
	 * @return void
	 */
	public function testDatasetWithoutObjectsImportsSchemasOnly(): void {
		$data = [
			'x-openregister' => ['type' => 'mock', 'app' => 'buildiq'],
			'components' => [
				'registers' => ['buildiq' => ['schemas' => ['Thing']]],
				'schemas' => ['Thing' => ['type' => 'object']],
				'objects' => [],
			],
		];
		file_put_contents($this->appDir . '/lib/Settings/buildiq_mock_register.json', json_encode($data));

		$importer = new class {
			/**
			 * The data the importer was handed.
			 *
			 * @var array<string, mixed>|null
			 */
			public ?array $data = null;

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
				$this->data = $data;
				return ['registers' => ['r'], 'schemas' => ['s']];
			}
		};

		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getAppPath')->willReturn($this->appDir);
		$appManager->method('getAppVersion')->willReturn('1.0.0');
		$appManager->method('getInstalledApps')->willReturn(['openregister']);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($importer);

		$result = (new DemoDataService($appManager, $container, $this->createMock(LoggerInterface::class)))->install();

		self::assertSame(['objects' => 0, 'declared' => 0, 'skipped' => 0, 'registers' => 1, 'schemas' => 1], $result);
		self::assertSame([], $importer->data['components']['objects']);
	}
}
