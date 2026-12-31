<?php

/**
 * Tests for SetupController's dataset actions: skip, load, and the dataset
 * check on saveConfig.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Controller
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

namespace OCA\Buildiq\Tests\Unit\Controller;

use OCA\Buildiq\Controller\SetupController;
use OCA\Buildiq\Service\CallerContext;
use OCA\Buildiq\Service\DemoDataService;
use OCA\Buildiq\Service\PermissionResolver;
use OCA\Buildiq\Service\SettingsService;
use OCA\Buildiq\Service\SetupServices;
use OCA\Buildiq\Service\TemplateSeedService;
use OCP\AppFramework\Http;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

#[CoversClass(\OCA\Buildiq\Controller\SetupController::class)]
#[UsesClass(\OCA\Buildiq\Support\ImportedMessage::class)]
#[UsesClass(\OCA\Buildiq\Service\CallerContext::class)]
#[UsesClass(\OCA\Buildiq\Service\SetupServices::class)]
class SetupControllerDatasetActionTest extends TestCase {
	/**
	 * @var DemoDataService&MockObject
	 */
	private DemoDataService&MockObject $demoData;

	/**
	 * @var SettingsService&MockObject
	 */
	private SettingsService&MockObject $settings;

	/**
	 * What the controller wrote to app config, by key.
	 *
	 * @var array<string, string>
	 */
	private array $stored = [];

	/**
	 * Set up the shared doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->stored = [];
		$this->demoData = $this->createMock(DemoDataService::class);
		$this->demoData->method('listChoices')->willReturn([['id' => 'starter'], ['id' => 'none']]);
		$this->settings = $this->createMock(SettingsService::class);

	}//end setUp()

	/**
	 * Build the controller for an admin posting these parameters.
	 *
	 * @param array<string, mixed> $params Request parameters.
	 *
	 * @return SetupController
	 */
	private function controller(array $params = []): SetupController {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('root');
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);
		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('isAdmin')->willReturn(true);

		$request = $this->createMock(IRequest::class);
		$request->method('getParams')->willReturn($params);
		$request->method('getParam')->willReturnCallback(
			static fn (string $key, $default = null) => ($params[$key] ?? $default)
		);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = ''): string => ($this->stored[$key] ?? $default)
		);
		$appConfig->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value): bool {
				$this->stored[$key] = $value;

				return true;
			}
		);

		return new SetupController(
			request: $request,
			logger: $this->createMock(LoggerInterface::class),
			appConfig: $appConfig,
			caller: new CallerContext(
				userSession: $userSession,
				groupManager: $groupManager,
				permissionResolver: $this->createMock(PermissionResolver::class)
			),
			setup: new SetupServices(
				demoDataService: $this->demoData,
				settings: $this->settings,
				seedService: $this->createMock(TemplateSeedService::class)
			)
		);

	}//end controller()

	/**
	 * Declining the demo data records the decision and imports nothing.
	 *
	 * @return void
	 */
	public function testSkipRecordsTheDecisionAndImportsNothing(): void {
		$this->demoData->expects($this->never())->method('install');

		$response = $this->controller()->runAction('skip-demo-data');

		$this->assertTrue($response->getData()['success']);
		$this->assertSame('skipped', $this->stored['demo_data_decided']);
		$this->assertSame('none', $this->stored['demo_dataset']);

	}//end testSkipRecordsTheDecisionAndImportsNothing()

	/**
	 * A load imports once, then records the pick and that the step is done.
	 *
	 * @return void
	 */
	public function testLoadImportsThenRecordsThePick(): void {
		$this->demoData->expects($this->once())->method('install')->willReturn(['objects' => 3, 'declared' => 4, 'skipped' => 1]);

		$response = $this->controller(params: ['dataset' => 'starter'])->runAction('load-demo-data');

		$this->assertTrue($response->getData()['success']);
		$this->assertSame('Imported 3 of 4 demo object(s). 1 skipped: their schema is not installed on this instance.', $response->getData()['message']);
		$this->assertSame('installed', $this->stored['demo_data_decided']);
		$this->assertSame('starter', $this->stored['demo_dataset']);

	}//end testLoadImportsThenRecordsThePick()

	/**
	 * A failed import records nothing, so the step stays open.
	 *
	 * @return void
	 */
	public function testFailedLoadLeavesTheStepOpen(): void {
		$this->demoData->method('install')->willThrowException(new RuntimeException('register missing'));

		$response = $this->controller(params: ['dataset' => 'starter'])->runAction('load-demo-data');

		$this->assertFalse($response->getData()['success']);
		$this->assertSame('register missing', $response->getData()['message']);
		$this->assertSame([], $this->stored);

	}//end testFailedLoadLeavesTheStepOpen()

	/**
	 * An unknown action is a 404 that names it.
	 *
	 * @return void
	 */
	public function testUnknownActionIs404(): void {
		$response = $this->controller()->runAction('mystery');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame('Unknown setup action: mystery', $response->getData()['message']);

	}//end testUnknownActionIs404()

	/**
	 * An unknown dataset posted to saveConfig is a 400 and nothing is stored.
	 *
	 * @return void
	 */
	public function testSaveConfigRefusesAnUnknownDataset(): void {
		$this->settings->expects($this->never())->method('updateSettings');

		$response = $this->controller(params: ['demo_dataset' => 'bogus'])->saveConfig();

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame('No dataset is called "bogus".', $response->getData()['message']);
		$this->assertSame([], $this->stored);

	}//end testSaveConfigRefusesAnUnknownDataset()

	/**
	 * A known dataset is stored by the controller and kept out of the settings write.
	 *
	 * @return void
	 */
	public function testSaveConfigStoresAKnownDatasetApart(): void {
		$this->settings->expects($this->once())->method('updateSettings')->with(['registry_url' => 'https://example.test']);

		$response = $this->controller(params: ['demo_dataset' => 'starter', 'registry_url' => 'https://example.test', '_route' => 'x'])->saveConfig();

		$this->assertTrue($response->getData()['success']);
		$this->assertSame('starter', $this->stored['demo_dataset']);

	}//end testSaveConfigStoresAKnownDatasetApart()
}//end class
