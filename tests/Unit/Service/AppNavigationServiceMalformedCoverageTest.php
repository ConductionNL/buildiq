<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\AppNavigationService;
use OCA\Buildiq\Service\AppOrganisationGuard;
use OCA\Buildiq\Service\AppVisibilityResolver;
use OCA\Buildiq\Service\CallerContext;
use OCA\Buildiq\Service\PermissionResolver;
use OCA\Buildiq\Service\PublishedApplicationProvider;
use OCA\Buildiq\Service\PublishedApps;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\INavigationManager;
use OCP\IURLGenerator;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * AppNavigationService::registerNavEntries with malformed published apps.
 */
#[CoversClass(AppNavigationService::class)]
#[UsesClass(AppOrganisationGuard::class)]
#[UsesClass(AppVisibilityResolver::class)]
#[UsesClass(CallerContext::class)]
#[UsesClass(PublishedApplicationProvider::class)]
#[UsesClass(PublishedApps::class)]
#[UsesClass(ObjectRecord::class)]
final class AppNavigationServiceMalformedCoverageTest extends TestCase {

	/**
	 * An app without a slug gets no entry; an app whose permissions are not a
	 * list gets an entry that nobody without a role sees.
	 *
	 * @return void
	 */
	public function testSluglessAppSkippedAndMalformedPermissionsHide(): void {
		$objects = $this->createMock(ObjectServiceInterface::class);
		$objects->method('findAll')->willReturn([
			['name' => 'No slug', 'status' => 'published'],
			['slug' => '', 'name' => 'Empty slug', 'status' => 'published'],
			['slug' => 'permits', 'name' => 'Permits', 'status' => 'published', 'permissions' => 'everyone'],
		]);

		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturn('/icon/permits.svg');
		$urls->method('linkToRoute')->willReturn('/apps/buildiq/builder/permits');

		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn(null);

		$entries = [];
		$nav = $this->createMock(INavigationManager::class);
		$nav->expects($this->once())->method('add')
			->willReturnCallback(static function (callable $entry) use (&$entries): void {
				$entries[] = $entry;
			});

		$service = new AppNavigationService(
			objectService: $objects,
			urlGenerator: $urls,
			caller: new CallerContext(
				userSession: $session,
				groupManager: $this->createMock(IGroupManager::class),
				permissionResolver: $this->createMock(PermissionResolver::class)
			),
			appConfig: $this->createMock(IAppConfig::class),
			logger: $this->createMock(LoggerInterface::class)
		);
		$service->registerNavEntries($nav);

		self::assertCount(1, $entries);
		$entry = ($entries[0])();
		self::assertSame(AppNavigationService::ENTRY_ID_PREFIX . 'permits', $entry['id']);
		self::assertSame('Permits', $entry['name']);
		self::assertFalse($entry['enabled']);
		self::assertSame('openbuild-hidden', $entry['type']);
	}
}
