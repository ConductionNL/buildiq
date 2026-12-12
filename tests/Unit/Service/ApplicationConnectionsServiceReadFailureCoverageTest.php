<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\ApplicationConnectionsService;
use OCA\Buildiq\Service\FleetAppId;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * ApplicationConnectionsService::list when integriq's rows cannot be read,
 * and for a health row whose message and check time are not text.
 */
#[CoversClass(ApplicationConnectionsService::class)]
#[UsesClass(FleetAppId::class)]
#[UsesClass(ObjectRecord::class)]
final class ApplicationConnectionsServiceReadFailureCoverageTest extends TestCase {

	/**
	 * A failing read is logged and leaves every endpoint path as a bare source.
	 *
	 * @return void
	 */
	public function testReadFailureIsLoggedAndPathsStayBare(): void {
		$objects = $this->createMock(ObjectServiceInterface::class);
		$objects->method('findAll')->willThrowException(new RuntimeException('integriq down'));

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->exactly(3))->method('warning')
			->with($this->stringContains(': integriq down'));

		$service = new ApplicationConnectionsService($objects, $this->apps(), $logger);
		$result = $service->list('permits', ['pages' => [['config' => ['connector' => ['endpointPath' => '/kvk/']]]]]);

		self::assertFalse($result['healthNeedsIntegriq']);
		self::assertSame([[
			'kind' => 'source',
			'id' => 'kvk',
			'name' => 'kvk',
			'status' => null,
			'statusMessage' => null,
			'checkedAt' => null,
			'linkId' => null,
		]], $result['connections']);
	}

	/**
	 * A known status with a non-text message and an empty check time reports both as null.
	 *
	 * @return void
	 */
	public function testNonTextHealthFieldsAreNull(): void {
		$objects = $this->createMock(ObjectServiceInterface::class);
		$objects->method('findAll')->willReturnCallback(
			static fn (array $config): array => match ($config['filters']['schema']) {
				'app_connection' => [[
					'uuid' => 'int-1', 'app' => 'permits', 'title' => 'KvK',
					'status' => 'configured', 'statusMessage' => 42, 'checkedAt' => '',
				]],
				default => [],
			}
		);

		$service = new ApplicationConnectionsService($objects, $this->apps(), $this->createMock(LoggerInterface::class));
		$result = $service->list('permits', []);

		self::assertSame([[
			'kind' => 'integration',
			'id' => 'int-1',
			'name' => 'KvK',
			'status' => 'configured',
			'statusMessage' => null,
			'checkedAt' => null,
			'linkId' => 'int-1',
		]], $result['connections']);
	}

	/**
	 * An app manager with integriq installed and enabled.
	 *
	 * @return IAppManager
	 */
	private function apps(): IAppManager {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isInstalled')->willReturnCallback(static fn (string $app): bool => $app === 'integriq');
		$apps->method('isEnabledForUser')->willReturn(true);
		return $apps;
	}
}
