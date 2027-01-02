<?php

/**
 * The manifest endpoint's route and auth posture.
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

use OCA\Buildiq\Controller\ApplicationsController;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Reads appinfo/routes.php and the controller method it names (ADR-016).
 */
class ManifestEndpointRouteTest extends TestCase {

	/**
	 * The manifest URL is routed to getManifest, open to any signed-in user and to nobody else.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/openbuild-runtime/spec.md#scenario-the-endpoint-is-routed-for-any-signed-in-user
	 */
	public function testTheManifestEndpointIsRoutedForAnySignedInUser(): void {
		$routes = require __DIR__ . '/../../../appinfo/routes.php';
		$matches = array_values(array_filter(
			$routes['routes'],
			static fn (array $route): bool => $route['url'] === '/api/applications/{slug}/manifest' && $route['verb'] === 'GET'
		));

		self::assertCount(expectedCount: 1, haystack: $matches);
		self::assertSame(expected: 'applications#getManifest', actual: $matches[0]['name']);

		$method = new ReflectionMethod(ApplicationsController::class, 'getManifest');
		self::assertCount(expectedCount: 1, haystack: $method->getAttributes(NoAdminRequired::class));
		self::assertCount(expectedCount: 0, haystack: $method->getAttributes(PublicPage::class));
	}//end testTheManifestEndpointIsRoutedForAnySignedInUser()
}//end class
