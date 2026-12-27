<?php

/**
 * Container binding of the top bar service
 *
 * @category  Service
 * @package   OCA\Buildiq\Service
 * @author    Conduction b.v. <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @version   GIT: <git_id>
 * @link      https://github.com/ConductionNL/buildiq
 *
 * @spec openspec/specs/app-composition-bindings/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Binds the top bar service.
 *
 * AppNavigationService takes the shared published-Application provider explicitly,
 * because its own constructor keeps the object service for the fallback path.
 *
 * @spec openspec/specs/app-composition-bindings/spec.md
 */
final class AppNavigationBinding {

	/**
	 * Bind AppNavigationService.
	 *
	 * @param IRegistrationContext $context The registration context
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-composition-bindings/spec.md
	 */
	public function register(IRegistrationContext $context): void {
		$context->registerService(
			AppNavigationService::class,
			static fn ($c): AppNavigationService => self::build(container: $c)
		);
	}//end register()

	/**
	 * Build the top bar service from the container.
	 *
	 * @param ContainerInterface $container The app container
	 *
	 * @return AppNavigationService
	 */
	private static function build(ContainerInterface $container): AppNavigationService {
		return new AppNavigationService(
			objectService: $container->get(ObjectServiceInterface::class),
			urlGenerator: $container->get('OCP\\IURLGenerator'),
			caller: $container->get(CallerContext::class),
			appConfig: $container->get('OCP\\IAppConfig'),
			logger: $container->get(LoggerInterface::class),
			published: new PublishedApps(
				applicationProvider: $container->get(PublishedApplicationProvider::class),
				visibilityResolver: $container->get(AppVisibilityResolver::class),
				organisationGuard: $container->get(AppOrganisationGuard::class)
			)
		);
	}//end build()
}//end class
