<?php

/**
 * Builds an ExportsController from the collaborators the export tests mock.
 *
 * @category Tests
 * @package  OCA\Buildiq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Controller;

use OCA\Buildiq\Controller\ExportsController;
use OCA\Buildiq\Kernel\Contracts\ExportArchiveStoreInterface;
use OCA\Buildiq\Kernel\Contracts\ExportJobServiceInterface;
use OCA\Buildiq\Service\AppOrganisationGuard;
use OCA\Buildiq\Service\ExportAccess;
use OCA\Buildiq\Service\ExportArchiveDownload;
use OCA\Buildiq\Service\ServerBundleWriter;
use OCP\App\IAppManager;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/**
 * The controller wired with a real ExportAccess and ExportArchiveDownload, so the
 * tests keep exercising the access checks through the routes.
 */
trait BuildsExportsController {

	/**
	 * An ExportsController over the given collaborators.
	 *
	 * @param IRequest                         $request   The request.
	 * @param ExportJobServiceInterface        $jobs      The job service.
	 * @param IUserSession                     $session   The session.
	 * @param ContainerInterface               $container The container the access checks read OpenRegister from.
	 * @param IGroupManager                    $groups    The group manager.
	 * @param ExportArchiveStoreInterface|null $archives  The archives kept in app data.
	 * @param AppOrganisationGuard|null        $guard     The organisation guard.
	 * @param ServerBundleWriter|null          $writer    The bundle writer, a default one when null.
	 *
	 * @return ExportsController
	 */
	private function exportsController(
		IRequest $request,
		ExportJobServiceInterface $jobs,
		IUserSession $session,
		ContainerInterface $container,
		IGroupManager $groups,
		?ExportArchiveStoreInterface $archives = null,
		?AppOrganisationGuard $guard = null,
		?ServerBundleWriter $writer = null,
	): ExportsController {
		$logger = new NullLogger();
		$access = new ExportAccess(userSession: $session, container: $container, logger: $logger, groupManager: $groups, organisationGuard: $guard);

		return new ExportsController(
			request: $request,
			exportJobService: $jobs,
			bundleWriter: ($writer ?? new ServerBundleWriter(appManager: $this->createMock(IAppManager::class))),
			logger: $logger,
			access: $access,
			downloads: new ExportArchiveDownload(access: $access, archives: $archives),
		);
	}//end exportsController()
}//end trait
