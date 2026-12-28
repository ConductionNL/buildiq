<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Tests the small carrier values that had no test of their own: the app id,
 * an authoring scope, a promoted placement and a widget's source and host page.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 *
 * phpcs:disable CustomSniffs.Functions.NamedParameters
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Kernel;

use OCA\Buildiq\AppInfo\Application;
use OCA\Buildiq\Controller\AuthoringScope;
use OCA\Buildiq\Kernel\AppIdentity;
use OCA\Buildiq\Kernel\Values\WidgetApplication;
use OCA\Buildiq\Service\PromotedPlacement;
use OCA\Buildiq\Service\WidgetHostPage;
use OCA\Buildiq\Service\WidgetSource;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Each carrier keeps what it was given, and the app id is the one info.xml declares.
 */
#[CoversClass(\OCA\Buildiq\Kernel\AppIdentity::class)]
#[CoversClass(\OCA\Buildiq\Controller\AuthoringScope::class)]
#[CoversClass(\OCA\Buildiq\Service\PromotedPlacement::class)]
#[CoversClass(\OCA\Buildiq\Service\WidgetSource::class)]
#[CoversClass(\OCA\Buildiq\Service\WidgetHostPage::class)]
#[CoversClass(\OCA\Buildiq\Kernel\Values\WidgetApplication::class)]
final class CarrierValuesTest extends TestCase {

	/**
	 * The app id is the id info.xml declares, and Application uses the same one.
	 *
	 * @return void
	 */
	public function testTheAppIdIsTheOneInfoXmlDeclares(): void {
		$info = simplexml_load_string((string)file_get_contents(__DIR__ . '/../../../appinfo/info.xml'));
		self::assertNotFalse($info);
		self::assertSame((string)$info->id, AppIdentity::APP_ID);
		self::assertSame('buildiq', AppIdentity::APP_ID);
		self::assertSame(AppIdentity::APP_ID, Application::APP_ID);
	}//end testTheAppIdIsTheOneInfoXmlDeclares()

	/**
	 * An authoring scope names its register and schema.
	 *
	 * @return void
	 */
	public function testAnAuthoringScopeKeepsRegisterAndSchema(): void {
		$scope = new AuthoringScope(register: 'buildiq', schema: 'journey');

		self::assertSame('buildiq', $scope->register);
		self::assertSame('journey', $scope->schema);
	}//end testAnAuthoringScopeKeepsRegisterAndSchema()

	/**
	 * A promoted placement keeps its entry, its id and the roles it is shown to.
	 *
	 * @return void
	 */
	public function testAPromotedPlacementKeepsEntryIdAndRoles(): void {
		$entry = ['id' => 'nav-permits', 'label' => 'Permits'];
		$placement = new PromotedPlacement(entry: $entry, entryId: 'nav-permits', roles: ['owners', 'editors']);

		self::assertSame($entry, $placement->entry);
		self::assertSame('nav-permits', $placement->entryId);
		self::assertSame(['owners', 'editors'], $placement->roles);
	}//end testAPromotedPlacementKeepsEntryIdAndRoles()

	/**
	 * A widget's host page keeps its source, whose application and principals stay as given.
	 *
	 * @return void
	 */
	public function testAWidgetHostPageKeepsItsSourceAndRoute(): void {
		$application = new WidgetApplication(uuid: 'app-1', slug: 'permits', name: 'Permits');
		$source = new WidgetSource(application: $application, principals: ['group:team-a', 'user:alice']);
		$page = new WidgetHostPage(source: $source, route: '/permits/overview');

		self::assertSame($source, $page->source);
		self::assertSame('/permits/overview', $page->route);
		self::assertSame($application, $page->source->application);
		self::assertSame('permits', $page->source->application->slug);
		self::assertSame(['group:team-a', 'user:alice'], $page->source->principals);
	}//end testAWidgetHostPageKeepsItsSourceAndRoute()
}//end class
