<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Buildiq\Tests\Unit\Controller;

use OCA\Buildiq\Controller\SetupController;
use OCA\Buildiq\Service\CallerContext;
use OCA\Buildiq\Service\DemoDataService;
use OCA\Buildiq\Service\PermissionResolver;
use OCA\Buildiq\Service\SettingsService;
use OCA\Buildiq\Service\SetupServices;
use OCA\Buildiq\Service\TemplateSeedService;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * ADR-042 / ADR-111 — the example-data steps.
 *
 * 🔴 THIS FILE EXISTS BECAUSE DECLINING WAS UNSAYABLE. The app implemented a
 * `skip-demo-data` action and no manifest step could reach it: the only step
 * was the run-action that INSTALLS. So an operator who did not want example
 * data had no way to record that, the step stayed `done: false`, and CnAppRoot
 * reopened the wizard over every page until they imported data they did not
 * want.
 */
class SetupControllerDemoDataTest extends TestCase {
	private array $written = [];
	private array $config = [];
	private DemoDataService $demoData;
	private TemplateSeedService $seedService;
	private SettingsService $settings;

	protected function setUp(): void {
		$this->written = [];
		$this->config = [];
		$this->demoData = $this->createMock(DemoDataService::class);
		$this->seedService = $this->createMock(TemplateSeedService::class);
		$this->seedService->method('countSeeded')->willReturn(0);
		$this->settings = $this->createMock(SettingsService::class);
	}

	private function controller(array $params = []): SetupController {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')
			->willReturnCallback(function (string $app, string $key, string $default = ''): string {
				return ($this->config[$key] ?? $default);
			});
		$appConfig->method('setValueString')
			->willReturnCallback(function (string $app, string $key, string $value): bool {
				$this->written[$key] = $value;

				return true;
			});

		$request = $this->createMock(IRequest::class);
		$request->method('getParams')->willReturn($params);
		$request->method('getParam')
			->willReturnCallback(static fn (string $key, $default = null) => ($params[$key] ?? $default));

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('admin');
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);
		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('isAdmin')->willReturn(true);

		return new SetupController(
			request: $request,
			logger: new NullLogger(),
			appConfig: $appConfig,
			caller: new CallerContext(
				userSession: $userSession,
				groupManager: $groupManager,
				permissionResolver: $this->createMock(PermissionResolver::class)
			),
			setup: new SetupServices(
				demoDataService: $this->demoData,
				settings: $this->settings,
				seedService: $this->seedService
			)
		);
	}

	/**
	 * @spec openspec/specs/first-time-setup/spec.md#scenario-the-status-ids-match-the-manifest
	 */
	public function testStatusReportsEveryManifestStepId(): void {
		$this->demoData->method('listChoices')->willReturn([]);

		$steps = $this->controller()->status()->getData()['steps'];

		// Absence is the defect this guards: a step the wizard is never told
		// about stays open and reopens the wizard. The ids come from the
		// manifest the wizard renders, not from a list kept here by hand.
		$manifest = json_decode((string)file_get_contents(__DIR__ . '/../../../src/manifest.json'), true);
		$declared = array_column($manifest['setup']['steps'], 'id');
		$reported = array_keys($steps);
		sort($declared);
		sort($reported);
		$this->assertSame($declared, $reported);
		$this->assertFalse($steps['demo-data']['done']);
	}

	public function testTheDatasetStepLoadsFromItsCardsAndSeedingLeftTheWizard(): void {
		$manifest = json_decode((string)file_get_contents(__DIR__ . '/../../../src/manifest.json'), true);
		$steps = array_column($manifest['setup']['steps'], null, 'id');

		$this->assertSame('load-demo-data', $steps['demo-data']['loadAction'] ?? null);
		$this->assertArrayNotHasKey('load-demo-data', $steps);
		$this->assertArrayNotHasKey('seed', $steps);
	}

	public function testSetupIsCompleteWithoutSeedingButSaysWhetherItRan(): void {
		$this->demoData->method('listChoices')->willReturn([]);

		$data = $this->controller()->status()->getData();

		$this->assertTrue($data['completed']);
		$this->assertFalse($data['templatesSeeded']);
	}

	public function testStatusSaysSoOnceTemplatesAreSeeded(): void {
		$this->seedService = $this->createMock(TemplateSeedService::class);
		$this->seedService->method('countSeeded')->willReturn(3);
		$this->demoData->method('listChoices')->willReturn([]);

		$data = $this->controller()->status()->getData();

		$this->assertTrue($data['templatesSeeded']);
	}

	public function testStatusCarriesTheOptionListTheChoiceStepReads(): void {
		// 🔴 THIS RESPONSE *IS* THE OPTION LIST. The step declares
		// `optionsSource: datasets` and carries no options of its own, so a
		// dataset missing here is a dataset nobody can pick.
		$this->demoData->method('listChoices')->willReturn([
			['id' => 'none', 'label' => 'None', 'description' => 'Nothing.', 'objectCount' => 0, 'icon' => 'CloseCircleOutline'],
			['id' => 'demo', 'label' => 'Example data', 'description' => 'Sample values.', 'objectCount' => 9, 'icon' => 'DatabaseOutline'],
		]);

		$data = $this->controller()->status()->getData();

		$this->assertSame(['none', 'demo'], array_column($data['datasets'], 'id'));
		$this->assertSame(9, $data['datasets'][1]['objectCount']);
	}

	public function testChoosingNoneClosesTheStepWithoutRunningAnything(): void {
		$this->demoData->method('listChoices')->willReturn([]);
		$this->config['demo_dataset'] = 'none';

		$steps = $this->controller()->status()->getData()['steps'];

		$this->assertTrue($steps['demo-data']['done']);
		$this->assertArrayNotHasKey('load-demo-data', $steps);
	}

	public function testTheChoiceIsStoredHereRatherThanHandedToTheSettingsService(): void {
		// The dataset is this controller's own key. Passing it through to
		// `updateSettings()` would make its acceptance somebody else's rule.
		$this->demoData->method('listChoices')->willReturn([
			['id' => 'demo', 'label' => 'Example data', 'description' => '', 'objectCount' => 1, 'icon' => ''],
		]);
		$this->settings->expects($this->once())
			->method('updateSettings')
			->with($this->logicalNot($this->arrayHasKey('demo_dataset')));

		$data = $this->controller(['demo_dataset' => 'demo'])->saveConfig()->getData();

		$this->assertTrue($data['success']);
		$this->assertSame('demo', $this->written['demo_dataset'] ?? null);
	}

	public function testAnUnknownDatasetIsRefusedRatherThanStored(): void {
		// Storing it would leave the load step pointing at nothing, so the
		// failure would surface one step later with no clue why.
		$this->demoData->method('listChoices')->willReturn([
			['id' => 'none', 'label' => 'None', 'description' => '', 'objectCount' => 0, 'icon' => ''],
		]);
		$this->settings->expects($this->never())->method('updateSettings');

		$response = $this->controller(['demo_dataset' => 'atlantis'])->saveConfig();

		$this->assertSame(400, $response->getStatus());
		$this->assertSame([], $this->written);
	}

	public function testSkippingClosesBOTHStepsOrTheWizardNeverCloses(): void {
		$response = $this->controller()->runAction('skip-demo-data');

		$this->assertTrue($response->getData()['success']);
		$this->assertSame('skipped', $this->written['demo_data_decided'] ?? null);
		$this->assertSame('none', $this->written['demo_dataset'] ?? null, 'skipping IS choosing none');
	}

	public function testLoadingWithoutAChoiceRefusesRatherThanGuessing(): void {
		// 🔴 NO SILENT DEFAULT. Importing because the operator clicked Run one
		// step early would plant example objects nobody asked for.
		$this->demoData->expects($this->never())->method('install');

		$response = $this->controller()->runAction('load-demo-data');

		$this->assertSame(400, $response->getStatus());
		$this->assertFalse($response->getData()['success']);
	}

	public function testChoosingNoneAndThenRunningImportsNothing(): void {
		$this->config['demo_dataset'] = 'none';
		$this->demoData->expects($this->never())->method('install');

		$data = $this->controller()->runAction('load-demo-data')->getData();

		$this->assertTrue($data['success']);
		$this->assertStringContainsString('No example data', $data['message']);
	}

	public function testTheLegacyActionStillImportsTheShippedDataset(): void {
		// `install-demo-data` was the id before the step asked WHICH dataset. A
		// runbook or script that still posts it must keep working, and it names
		// the shipped set by naming itself.
		$this->demoData->method('install')->willReturn(['objects' => 5, 'registers' => 1, 'schemas' => 2]);

		$data = $this->controller()->runAction('install-demo-data')->getData();

		$this->assertTrue($data['success']);
		$this->assertStringContainsString('5', $data['message']);
	}

	/**
	 * 🔴 THE OPERATOR SEES THE GAP. A message that names only the count it was
	 * handed cannot be told apart from a run that seeded everything, which is
	 * how "Demo data installed: 18 objects" hid 18 skipped objects on
	 * 2026-09-15.
	 *
	 * @spec openspec/specs/first-time-setup/spec.md#scenario-a-call-without-a-body-keeps-working
	 */
	public function testAPartialImportNamesWhatLandedAndWhatWasSkipped(): void {
		$this->config['demo_dataset'] = 'demo';
		$this->demoData->method('install')->willReturn(
			['objects' => 3, 'declared' => 18, 'skipped' => 15, 'registers' => 1, 'schemas' => 0]
		);

		$data = $this->controller()->runAction('load-demo-data')->getData();

		$this->assertTrue($data['success']);
		$this->assertStringContainsString('Imported 3 of 18', $data['message']);
		$this->assertStringContainsString('15 skipped', $data['message']);
	}

	public function testAFailedLoadIsReportedAndLeavesTheStepUNDECIDED(): void {
		// Recording the decision here would close the step for an operator who
		// asked for example data and received none.
		$this->config['demo_dataset'] = 'demo';
		$this->demoData->method('install')->willThrowException(new RuntimeException('OpenRegister is not installed.'));

		$response = $this->controller()->runAction('load-demo-data');

		$this->assertFalse($response->getData()['success']);
		$this->assertArrayNotHasKey('demo_data_decided', $this->written);
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private function choices(): array {
		return [
			['id' => 'none', 'label' => 'None', 'description' => '', 'objectCount' => 0, 'icon' => ''],
			['id' => 'demo', 'label' => 'Example data', 'description' => '', 'objectCount' => 5, 'icon' => ''],
		];
	}

	public function testTheCardPostsItsDatasetAndTheLoadRecordsTheChoice(): void {
		// The card's Load button posts `{ dataset }` to the step's
		// `loadAction`. Nothing was stored before: the card IS the choice.
		$this->demoData->method('listChoices')->willReturn($this->choices());
		$this->demoData->expects($this->once())->method('install')
			->willReturn(['objects' => 5, 'registers' => 1, 'schemas' => 2]);

		$data = $this->controller(['dataset' => 'demo'])->runAction('load-demo-data')->getData();

		$this->assertTrue($data['success']);
		$this->assertStringContainsString('5', $data['message']);
		$this->assertSame(['demo_dataset' => 'demo', 'demo_data_decided' => 'installed'], $this->written);
	}

	public function testAnUnknownPostedDatasetIsRefusedAndNothingLoads(): void {
		$this->config['demo_dataset'] = 'demo';
		$this->demoData->method('listChoices')->willReturn($this->choices());
		$this->demoData->expects($this->never())->method('install');

		$response = $this->controller(['dataset' => 'atlantis'])->runAction('load-demo-data');

		$this->assertSame(400, $response->getStatus());
		$this->assertStringContainsString('atlantis', $response->getData()['message']);
		$this->assertSame([], $this->written);
	}

	/**
	 * @spec openspec/specs/first-time-setup/spec.md#scenario-a-failed-load-leaves-the-step-open
	 */
	public function testAFailedCardLoadStoresNothing(): void {
		$this->demoData->method('listChoices')->willReturn($this->choices());
		$this->demoData->method('install')->willThrowException(new RuntimeException('OpenRegister is not installed.'));

		$data = $this->controller(['dataset' => 'demo'])->runAction('load-demo-data')->getData();

		$this->assertFalse($data['success']);
		$this->assertSame([], $this->written);
	}

	public function testTheSeedActionStillRunsForTheAdminPage(): void {
		$this->seedService->expects($this->once())->method('seed')
			->willReturn(['seeded' => 4, 'updated' => 0, 'skipped' => 0, 'errors' => []]);

		$data = $this->controller()->runAction('seed-templates')->getData();

		$this->assertTrue($data['success']);
		$this->assertStringContainsString('Seeded 4', $data['message']);
	}
}
