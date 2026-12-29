<?php

/**
 * Buildiq Application Publication
 *
 * What publishing or unpublishing an Application reads and writes: the Application itself, the
 * destination findings of the forms a publish makes live, and the owner check.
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
 *
 * @spec openspec/changes/forms-are-valid-against-their-destination/specs/form-destination-authoring/spec.md#requirement-every-buildiq-form-must-be-valid-against-its-destination-before-it-is-published
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Exception\InsufficientPermissionException;
use OCA\Buildiq\Kernel\Contracts\ManifestFormDestinationsInterface;
use OCA\Buildiq\Kernel\Contracts\ManifestResolverServiceInterface;
use OCA\Buildiq\Kernel\Contracts\PermissionResolverInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCP\IUser;
use Psr\Log\LoggerInterface;

/**
 * Loads, checks and writes the Application a publish or unpublish works on.
 *
 * @spec openspec/changes/forms-are-valid-against-their-destination/specs/form-destination-authoring/spec.md#requirement-every-buildiq-form-must-be-valid-against-its-destination-before-it-is-published
 */
final class ApplicationPublication {
	/**
	 * Roles allowed to publish/unpublish — owners only (editors cannot publish).
	 *
	 * @var array<int,string>
	 */
	private const PUBLISH_ROLES = ['owners'];

	/**
	 * Loads the Application the way a promotion does.
	 *
	 * @var PromotionAccess
	 */
	private readonly PromotionAccess $access;

	/**
	 * Constructor.
	 *
	 * @param LoggerInterface $logger PSR logger
	 * @param ObjectServiceInterface $objectService OR object surface (load + save)
	 * @param PermissionResolverInterface $permissionResolver Shared permission-grammar resolver
	 * @param ManifestResolverServiceInterface|null $manifests Resolves the manifest a publish makes live
	 * @param ManifestFormDestinationsInterface|null $formDestinations Checks its form pages against their destinations
	 *
	 * @return void
	 */
	public function __construct(
		LoggerInterface $logger,
		ObjectServiceInterface $objectService,
		private readonly PermissionResolverInterface $permissionResolver,
		private readonly ?ManifestResolverServiceInterface $manifests = null,
		private readonly ?ManifestFormDestinationsInterface $formDestinations = null,
	) {
		$this->access = new PromotionAccess(
			logger: $logger,
			objectService: $objectService,
			permissionResolver: $permissionResolver
		);
	}//end __construct()

	/**
	 * The destination findings on the form pages of the manifest a publish makes live.
	 *
	 * @param array<string, mixed> $application The Application.
	 * @param IUser $user The publishing user.
	 *
	 * @return array<int, array<string, mixed>> The findings; empty when every form is accepted.
	 *
	 * @spec openspec/changes/forms-are-valid-against-their-destination/specs/form-destination-authoring/spec.md#requirement-every-buildiq-form-must-be-valid-against-its-destination-before-it-is-published
	 */
	public function formFindings(array $application, IUser $user): array {
		if ($this->manifests === null || $this->formDestinations === null) {
			return [];
		}

		$slug = (string)($application['slug'] ?? '');
		$manifest = null;
		if ($slug !== '') {
			$manifest = $this->manifests->resolve(appSlug: $slug, versionSlug: null, caller: $user);
		}

		if (is_array($manifest) === false) {
			$manifest = ($application['manifest'] ?? null);
		}

		if (is_array($manifest) === false) {
			return [];
		}

		return $this->formDestinations->findings(manifest: $manifest);
	}//end formFindings()

	/**
	 * Load the Application object by UUID.
	 *
	 * Delegates to {@see PromotionAccess::loadApplication()}, which turns a miss on OpenRegister's
	 * `ObjectService::find()` (it throws rather than returning null) into null and logs the cause.
	 *
	 * @param string $uuid Application UUID.
	 *
	 * @return array<string,mixed>|null Normalised application array, or null when absent.
	 *
	 * @spec openspec/changes/forms-are-valid-against-their-destination/specs/form-destination-authoring/spec.md#requirement-every-buildiq-form-must-be-valid-against-its-destination-before-it-is-published
	 */
	public function loadApplication(string $uuid): ?array {
		return $this->access->loadApplication(uuid: $uuid);
	}//end loadApplication()

	/**
	 * Assert the caller holds the `owners` role on the Application (admin bypass allowed).
	 *
	 * @param array<string,mixed> $application The Application object.
	 * @param IUser $user The calling user.
	 *
	 * @return void
	 *
	 * @throws InsufficientPermissionException When the caller is not an owner/admin.
	 *
	 * @spec openspec/changes/forms-are-valid-against-their-destination/specs/form-destination-authoring/spec.md#requirement-every-buildiq-form-must-be-valid-against-its-destination-before-it-is-published
	 */
	public function assertOwner(array $application, IUser $user): void {
		$permissions = ($application['permissions'] ?? []);
		if (is_array($permissions) === false) {
			$permissions = [];
		}

		$allowed = $this->permissionResolver->matchesCaller(
			permissions: $permissions,
			caller: $user,
			userGroups: $this->permissionResolver->resolveUserGroups($user),
			allowAdminBypass: true,
			roles: self::PUBLISH_ROLES
		);

		if ($allowed === true) {
			return;
		}

		throw new InsufficientPermissionException(
			message: 'User ' . $user->getUID() . ' is not an owner of Application '
				. (string)($application['slug'] ?? ($application['id'] ?? '?'))
		);
	}//end assertOwner()
}//end class
