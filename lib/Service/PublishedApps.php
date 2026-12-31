<?php

/**
 * Buildiq Published Apps
 *
 * The shared read of published applications and the per-user visibility check order.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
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

namespace OCA\Buildiq\Service;

use OCA\OpenRegister\Contract\ObjectServiceInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The shared published-application read and visibility check order.
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-4
 */
final class PublishedApps {
	/**
	 * Constructor.
	 *
	 * @param PublishedApplicationProvider|null $applicationProvider Shared published-app read; null where the object service fallback applies.
	 * @param AppVisibilityResolver|null $visibilityResolver Shared visibility check order; null takes the default.
	 * @param AppOrganisationGuard|null $organisationGuard Hides another organisation's scoped app from the navigation; null hides every scoped app.
	 *
	 * @return void
	 */
	public function __construct(
		public readonly ?PublishedApplicationProvider $applicationProvider = null,
		public readonly ?AppVisibilityResolver $visibilityResolver = null,
		public readonly ?AppOrganisationGuard $organisationGuard = null,
	) {
	}//end __construct()

	/**
	 * The published Applications, null when the query fails (logged as a warning).
	 *
	 * Reads through the shared provider; when none was given one is built from the
	 * object service, so the query itself exists in exactly one place.
	 *
	 * @param ObjectServiceInterface $objectService The object service the fallback provider reads with.
	 * @param LoggerInterface        $logger        Logs a failed query.
	 *
	 * @return array<array<string,mixed>>|null The normalised Applications, or null when the query failed.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publish-widgets-to-nc-dashboard/specs/nc-dashboard-widgets/spec.md#requirement-published-applications-are-read-once-per-request
	 */
	public function applicationsOrNull(ObjectServiceInterface $objectService, LoggerInterface $logger): ?array {
		try {
			$provider = ($this->applicationProvider ?? new PublishedApplicationProvider(objectService: $objectService));
			return $provider->getPublishedApplications();
		} catch (Throwable $e) {
			$logger->warning('AppNavigationService: failed to query published applications: ' . $e->getMessage());
			return null;
		}
	}//end applicationsOrNull()
}//end class
