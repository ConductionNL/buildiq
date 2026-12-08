<?php

/**
 * Coverage tests for AppPageSettingsController: a failing store answers 500, an app without a uuid 404.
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
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Controller;

use OCA\Buildiq\Controller\AppPageSettingsController;
use OCA\Buildiq\Kernel\Contracts\PermissionResolverInterface;
use OCA\Buildiq\Service\AppChangeHistory;
use OCA\Buildiq\Service\AppPageSettingsAccess;
use OCA\Buildiq\Service\AppPageSettingsStore;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Pins the 500 answer and its log line when the store throws, and the 404 for an app without a uuid.
 */
#[CoversClass(AppPageSettingsController::class)]
#[CoversClass(AppPageSettingsAccess::class)]
#[UsesClass(AppChangeHistory::class)]
#[UsesClass(AppPageSettingsStore::class)]
#[UsesClass(ObjectRecord::class)]
final class AppPageSettingsControllerFailureCoverageTest extends TestCase {

	/**
	 * The logger double.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * Fresh logger per test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->logger = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * A read whose app config throws answers 500 and logs the read.
	 *
	 * @return void
	 */
	public function testAFailingReadAnswers500AndLogs(): void {
		$this->logger->expects(self::once())->method('error')->with(
			self::stringContains('could not {action} the settings'),
			self::callback(static fn (array $context): bool => $context['action'] === 'read' && $context['slug'] === 'permits' && $context['page'] === 'settings' && $context['message'] === 'config down')
		);

		$response = $this->controller(application: ['id' => 'app-uuid', 'permissions' => ['owners' => ['user:olaf']]])->show(appSlug: 'permits', pageId: 'settings');

		self::assertSame([500, ['error' => 'internal_error']], [$response->getStatus(), $response->getData()]);
	}//end testAFailingReadAnswers500AndLogs()

	/**
	 * A save whose app config throws answers 500 and logs the save.
	 *
	 * @return void
	 */
	public function testAFailingSaveAnswers500AndLogs(): void {
		$this->logger->expects(self::once())->method('error')->with(
			self::anything(),
			self::callback(static fn (array $context): bool => $context['action'] === 'save' && $context['message'] === 'config down')
		);

		$response = $this->controller(application: ['id' => 'app-uuid', 'permissions' => ['owners' => ['user:olaf']]])->update(appSlug: 'permits', pageId: 'settings');

		self::assertSame([500, ['error' => 'internal_error']], [$response->getStatus(), $response->getData()]);
	}//end testAFailingSaveAnswers500AndLogs()

	/**
	 * An app record without an id or uuid answers like an unknown app.
	 *
	 * @return void
	 */
	public function testAnAppWithoutAUuidIsNotFound(): void {
		$this->logger->expects(self::never())->method('error');

		$response = $this->controller(application: ['slug' => 'permits', 'permissions' => ['owners' => ['user:olaf']]])->show(appSlug: 'permits', pageId: 'settings');

		self::assertSame([404, ['error' => 'not_found']], [$response->getStatus(), $response->getData()]);
	}//end testAnAppWithoutAUuidIsNotFound()

	/**
	 * The controller for owner olaf over one app and an app config that throws.
	 *
	 * @param array<string,mixed> $application The app record.
	 *
	 * @return AppPageSettingsController
	 */
	private function controller(array $application): AppPageSettingsController {
		$objects = $this->createMock(ObjectServiceInterface::class);
		$objects->method('searchObjects')->willReturn([$application + ['slug' => 'permits']]);
		$register = new Register();
		$register->setId(1);
		$registers = $this->createMock(RegisterMapper::class);
		$registers->method('find')->willReturn($register);
		$schema = new Schema();
		$schema->setId(2);
		$schemas = $this->createMock(SchemaMapper::class);
		$schemas->method('find')->willReturn($schema);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('olaf');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		$resolver = $this->createMock(PermissionResolverInterface::class);
		$resolver->method('seesApplication')->willReturn(true);
		$resolver->method('resolveUserGroups')->willReturn([]);
		$resolver->method('matchesCaller')->willReturn(true);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willThrowException(new RuntimeException('config down'));
		$appConfig->method('setValueString')->willThrowException(new RuntimeException('config down'));

		$request = $this->createMock(IRequest::class);
		$request->method('getParams')->willReturn(['replyPeriod' => 7, 'appSlug' => 'permits', 'pageId' => 'settings']);

		return new AppPageSettingsController(
			request: $request,
			access: new AppPageSettingsAccess(
				userSession: $session,
				permissionResolver: $resolver,
				applications: new AppChangeHistory(objectService: $objects, registerMapper: $registers, schemaMapper: $schemas),
			),
			store: new AppPageSettingsStore(appConfig: $appConfig),
			logger: $this->logger,
		);
	}//end controller()
}//end class
