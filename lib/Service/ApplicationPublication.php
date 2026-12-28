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
use OCA\Buildiq\Kernel\Contracts\VersionPromotionServiceInterface;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCP\IUser;
use Psr\Log\LoggerInterface;
use Throwable;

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
		private readonly LoggerInterface $logger,
		private readonly ObjectServiceInterface $objectService,
		private readonly PermissionResolverInterface $permissionResolver,
		private readonly ?ManifestResolverServiceInterface $manifests = null,
		private readonly ?ManifestFormDestinationsInterface $formDestinations = null,
	) {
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
	 * OpenRegister's `ObjectService::find()` documents `@throws Exception If
	 * the object is not found` — it does NOT return null on a miss. So the
	 * `$entity === null` branch below could never be the thing that made this
	 * method return null, and every caller's `if ($application === null)`
	 * 404 branch was unreachable: a missing Application escaped as an
	 * exception and surfaced as a 500 `internal_error` from the outer
	 * `catch (Throwable)` instead of the intended 404.
	 *
	 * Catching here is what makes the declared `?array` contract true. The
	 * cause is logged at debug level so a genuine provisioning fault (no
	 * `buildiq` register at all) is still traceable rather than silently
	 * flattened into "not found".
	 *
	 * @param string $uuid Application UUID.
	 *
	 * @return array<string,mixed>|null Normalised application array, or null when absent.
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 *
	 * @spec openspec/changes/forms-are-valid-against-their-destination/specs/form-destination-authoring/spec.md#requirement-every-buildiq-form-must-be-valid-against-its-destination-before-it-is-published
	 */
	public function loadApplication(string $uuid): ?array {
		try {
			$entity = $this->objectService->find(
				id: $uuid,
				options: new ObjectFindOptions(
					register: VersionPromotionServiceInterface::REGISTER_SLUG,
					schema: VersionPromotionServiceInterface::APPLICATION_SCHEMA
				)
			);
		} catch (Throwable $e) {
			$this->logger->debug(
				'Buildiq: Application {uuid} could not be loaded: {message}',
				['uuid' => $uuid, 'message' => $e->getMessage(), 'exception' => $e]
			);
			return null;
		}//end try

		if ($entity === null) {
			return null;
		}

		return ObjectRecord::toArray(object: $entity);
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

		$userGroups = $this->permissionResolver->resolveUserGroups($user);
		$allowed = $this->permissionResolver->matchesCaller(
			permissions: $permissions,
			caller: $user,
			userGroups: $userGroups,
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
