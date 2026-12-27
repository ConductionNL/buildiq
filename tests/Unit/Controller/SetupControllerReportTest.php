<?php

/**
 * Tests for SetupController::report(): the setup status document, and the
 * completion stamp written only when it changes.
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
 *
 * @spec openspec/specs/first-time-setup/spec.md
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
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for {@see SetupController::report()}.
 */
class SetupControllerReportTest extends TestCase {

	/**
	 * The controller over an app config holding these values, signed in as an admin.
	 *
	 * @param array<string,string> $values Stored app config values, by key.
	 * @param array<int,array{0:string,1:string}> $writes Collects every write as [key, value].
	 *
	 * @return SetupController
	 */
	private function controller(array $values, array &$writes): SetupController {
		$appConfig = $this->createMock(originalClassName: IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default='') => $values[$key] ?? $default
		);
		$appConfig->method('setValueString')->willReturnCallback(
			static function (string $app, string $key, string $value) use (&$writes): bool {
				$writes[] = [$key, $value];
				return true;
			}
		);

		$user = $this->createMock(originalClassName: IUser::class);
		$user->method('getUID')->willReturn('admin');
		$session = $this->createMock(originalClassName: IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$groups = $this->createMock(originalClassName: IGroupManager::class);
		$groups->method('isAdmin')->willReturn(true);
		$seed = $this->createMock(originalClassName: TemplateSeedService::class);
		$seed->method('countSeeded')->willReturn(2);
		$demo = $this->createMock(originalClassName: DemoDataService::class);
		$demo->method('listChoices')->willReturn([]);

		return new SetupController(
			request: $this->createMock(originalClassName: IRequest::class),
			logger: $this->createMock(originalClassName: LoggerInterface::class),
			appConfig: $appConfig,
			caller: new CallerContext(
				userSession: $session,
				groupManager: $groups,
				permissionResolver: $this->createMock(originalClassName: PermissionResolver::class)
			),
			setup: new SetupServices(
				demoDataService: $demo,
				settings: $this->createMock(originalClassName: SettingsService::class),
				seedService: $seed
			)
		);
	}//end controller()

	/**
	 * The status endpoint answers exactly the report the page carries.
	 *
	 * @return void
	 */
	public function testStatusAnswersTheReport(): void {
		$writes = [];
		$controller = $this->controller(values: ['setup_completed_version' => '1', 'registry_url' => 'https://x'], writes: $writes);

		$response = $controller->status();

		$this->assertSame(expected: Http::STATUS_OK, actual: $response->getStatus());
		$this->assertSame(expected: $controller->report(), actual: $response->getData());
		$this->assertTrue(condition: $response->getData()['templatesSeeded']);
		$this->assertTrue(condition: $response->getData()['steps']['store']['done']);
	}//end testStatusAnswersTheReport()

	/**
	 * A fresh install gets the completion stamp on the first read.
	 *
	 * @spec openspec/specs/openbuild-first-time-setup/spec.md#healthy-instance-is-pre-satisfied-on-upgrade
	 *
	 * @return void
	 */
	public function testTheFirstReadStampsCompletion(): void {
		$writes = [];
		$report = $this->controller(values: [], writes: $writes)->report();

		$this->assertSame(expected: [['setup_completed_version', (string)$report['version']]], actual: $writes);
		$this->assertTrue(condition: $report['completed']);
		$this->assertTrue(condition: $report['templatesSeeded']);
	}//end testTheFirstReadStampsCompletion()

	/**
	 * Once stamped with the current version, a read writes nothing: the page
	 * render can carry the report on every load.
	 *
	 * @return void
	 */
	public function testAStampedInstallReadsWithoutWriting(): void {
		$writes = [];
		$probe = [];
		$version = (string)$this->controller(values: [], writes: $probe)->report()['version'];

		$this->controller(values: ['setup_completed_version' => $version], writes: $writes)->report();

		$this->assertSame(expected: [], actual: $writes);
	}//end testAStampedInstallReadsWithoutWriting()

	/**
	 * A wizard nobody closed reports `dismissed: false`, so CnAppRoot may still
	 * offer an open optional step once.
	 *
	 * @spec openspec/specs/openbuild-first-time-setup/spec.md#completed-setup-does-not-reappear
	 *
	 * @return void
	 */
	public function testAWizardNobodyClosedIsNotDismissed(): void {
		$writes = [];

		$report = $this->controller(values: ['setup_completed_version' => '1'], writes: $writes)->report();

		$this->assertFalse(condition: $report['dismissed']);
	}//end testAWizardNobodyClosedIsNotDismissed()

	/**
	 * Closing the wizard stores the setup version, and the report carries it,
	 * so the wizard stays closed in every browser while optional steps are open.
	 *
	 * @spec openspec/specs/openbuild-first-time-setup/spec.md#completed-setup-does-not-reappear
	 *
	 * @return void
	 */
	public function testClosingTheWizardIsReportedInEveryBrowser(): void {
		$writes = [];
		$probe = [];
		$version = (string)$this->controller(values: [], writes: $probe)->report()['version'];

		$response = $this->controller(values: ['setup_completed_version' => $version], writes: $writes)->runAction(actionId: 'dismiss-setup');

		$this->assertSame(expected: Http::STATUS_OK, actual: $response->getStatus());
		$this->assertTrue(condition: $response->getData()['success']);
		$this->assertSame(expected: [['setup_dismissed_version', $version]], actual: $writes);

		$report = $this->controller(values: ['setup_completed_version' => $version, 'setup_dismissed_version' => $version], writes: $probe)->report();

		$this->assertSame(expected: (int)$version, actual: $report['dismissed']);
		$this->assertFalse(condition: $report['steps']['store']['done']);
	}//end testClosingTheWizardIsReportedInEveryBrowser()

	/**
	 * A stored value that is not a version number is not read as a close.
	 *
	 * @return void
	 */
	public function testAGarbledCloseRecordIsNotADismissal(): void {
		$writes = [];

		$report = $this->controller(values: ['setup_completed_version' => '1', 'setup_dismissed_version' => 'yes'], writes: $writes)->report();

		$this->assertFalse(condition: $report['dismissed']);
	}//end testAGarbledCloseRecordIsNotADismissal()
}//end class
