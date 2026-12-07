<?php

/**
 * Coverage tests for TemplateSeedService fixture validation and slug lookup branches.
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

use OCA\Buildiq\Service\TemplateSeedService;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Covers findBySlug's object / scalar / throwing results and validateFixture rejections.
 */
#[CoversClass(TemplateSeedService::class)]
class TemplateSeedServiceLookupCoverageTest extends TestCase {

	/** @var LoggerInterface&MockObject */
	private LoggerInterface&MockObject $logger;

	/** @var IAppManager&MockObject */
	private IAppManager&MockObject $appManager;

	/** @var ObjectServiceInterface&MockObject */
	private ObjectServiceInterface&MockObject $objectService;

	/** @var string|null */
	private ?string $appRoot = null;

	protected function setUp(): void {
		parent::setUp();
		$this->logger        = $this->createMock(LoggerInterface::class);
		$this->appManager    = $this->createMock(IAppManager::class);
		$this->objectService = $this->createMock(ObjectServiceInterface::class);
	}//end setUp()

	protected function tearDown(): void {
		if ($this->appRoot !== null) {
			$dir = $this->appRoot . '/lib/Settings/templates';
			foreach (glob($dir . '/*.json') ?: [] as $file) {
				@unlink($file);
			}

			@rmdir($dir);
			@rmdir($this->appRoot . '/lib/Settings');
			@rmdir($this->appRoot . '/lib');
			@rmdir($this->appRoot);
		}

		parent::tearDown();
	}//end tearDown()

	private function service(): TemplateSeedService {
		return new TemplateSeedService($this->logger, $this->appManager, $this->objectService);
	}//end service()

	/**
	 * Write one fixture (for permit-tracker) into a temp app root.
	 *
	 * @param array<string,mixed> $fixture The fixture body.
	 */
	private function withFixture(array $fixture): void {
		$this->appRoot = sys_get_temp_dir() . '/buildiq-tss-' . bin2hex(random_bytes(4));
		mkdir($this->appRoot . '/lib/Settings/templates', 0777, true);
		file_put_contents($this->appRoot . '/lib/Settings/templates/permit-tracker.json', json_encode($fixture));
		$this->appManager->method('getAppPath')->willReturn($this->appRoot);
	}//end withFixture()

	/**
	 * @return array<string,mixed>
	 */
	private function validFixture(): array {
		return [
			'slug'        => 'permit-tracker',
			'title'       => 'Permit tracker',
			'description' => 'd',
			'useCase'     => 'u',
			'category'    => 'field-work',
			'manifest'    => ['pages' => []],
			'version'     => '1.0.0',
		];
	}//end validFixture()

	public function testCountSeededAcceptsJsonSerializableObjectResult(): void {
		$object = new class implements \JsonSerializable {
			public function jsonSerialize(): mixed {
				return ['slug' => 'x'];
			}
		};
		$this->objectService->method('findAll')->willReturn([$object]);

		$this->assertSame(4, $this->service()->countSeeded());
	}//end testCountSeededAcceptsJsonSerializableObjectResult()

	public function testCountSeededTreatsNonArraySerialisationAsAbsent(): void {
		$object = new class implements \JsonSerializable {
			public function jsonSerialize(): mixed {
				return 'not-an-array';
			}
		};
		$this->objectService->method('findAll')->willReturn([$object]);

		$this->assertSame(0, $this->service()->countSeeded());
	}//end testCountSeededTreatsNonArraySerialisationAsAbsent()

	public function testCountSeededTreatsScalarResultAsAbsent(): void {
		$this->objectService->method('findAll')->willReturn(['just-a-string']);

		$this->assertSame(0, $this->service()->countSeeded());
	}//end testCountSeededTreatsScalarResultAsAbsent()

	public function testCountSeededTreatsLookupFailureAsAbsentAndLogs(): void {
		$this->objectService->method('findAll')->willThrowException(new RuntimeException('db down'));
		$this->logger->expects($this->exactly(4))
			->method('warning')
			->with(
				'Buildiq: template lookup failed — treating as absent',
				$this->callback(static fn (array $ctx): bool => $ctx['exception'] === 'db down' && in_array($ctx['slug'], TemplateSeedService::TEMPLATE_SLUGS, true))
			);

		$this->assertSame(0, $this->service()->countSeeded());
	}//end testCountSeededTreatsLookupFailureAsAbsentAndLogs()

	public function testSeedRejectsFixtureMissingRequiredField(): void {
		$fixture = $this->validFixture();
		unset($fixture['useCase']);
		$this->withFixture($fixture);
		$this->objectService->expects($this->never())->method('saveObject');

		$result = $this->service()->seed();

		$this->assertContains('Template "permit-tracker" missing required field: useCase', $result['errors']);
		$this->assertSame(0, $result['seeded']);
	}//end testSeedRejectsFixtureMissingRequiredField()

	public function testSeedRejectsManifestWithoutPages(): void {
		$fixture             = $this->validFixture();
		$fixture['manifest'] = ['menu' => []];
		$this->withFixture($fixture);
		$this->objectService->expects($this->never())->method('saveObject');

		$result = $this->service()->seed();

		$this->assertContains('Template "permit-tracker" manifest is missing pages.', $result['errors']);
	}//end testSeedRejectsManifestWithoutPages()

	public function testSeedSkipsSeededRowWhenFixtureVersionCastsToEmpty(): void {
		$fixture            = $this->validFixture();
		$fixture['version'] = false;
		$this->withFixture($fixture);
		$this->objectService->method('findAll')->willReturnCallback(
			static fn (array $config): array => $config['filters']['slug'] === 'permit-tracker'
				? [['id' => 'u-1', 'slug' => 'permit-tracker', 'isSeeded' => true, 'version' => '0.1.0']]
				: []
		);
		$this->objectService->expects($this->never())->method('saveObject');

		$result = $this->service()->seed();

		$this->assertSame(1, $result['skipped']);
		$this->assertSame(0, $result['updated']);
	}//end testSeedSkipsSeededRowWhenFixtureVersionCastsToEmpty()
}//end class
