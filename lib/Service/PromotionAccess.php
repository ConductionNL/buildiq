<?php

/**
 * Buildiq Promotion Access
 *
 * What a version promotion reads and checks before it runs: the parent Application and the
 * source ApplicationVersion, the caller's owner or editor role on the app, and whether a
 * release onto production needs an owner.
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
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-65
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Exception\InsufficientPermissionException;
use OCA\Buildiq\Kernel\Contracts\PermissionResolverInterface;
use OCA\Buildiq\Kernel\Contracts\VersionPromotionServiceInterface;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCP\IUser;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Loads what a promotion works on and checks who may promote it.
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-65
 */
final class PromotionAccess {
	/**
	 * Roles allowed to invoke promotion (spec REQ-OBVP-007).
	 *
	 * @var array<int,string>
	 */
	private const WRITE_ROLES = ['owners', 'editors'];

	/**
	 * The role allowed to promote onto production past failing tests (REQ-BQRT-004).
	 *
	 * @var array<int,string>
	 */
	private const OWNER_ROLES = ['owners'];

	/**
	 * Constructor.
	 *
	 * @param LoggerInterface $logger PSR logger
	 * @param ObjectServiceInterface $objectService OR object surface (load source + parent)
	 * @param PermissionResolverInterface $permissionResolver Shared permission-grammar resolver (H1 fix)
	 *
	 * @return void
	 */
	public function __construct(
		private readonly LoggerInterface $logger,
		private readonly ObjectServiceInterface $objectService,
		private readonly PermissionResolverInterface $permissionResolver,
	) {
	}//end __construct()

	/**
	 * Load the parent Application by UUID via OR's object service.
	 *
	 * `ObjectService::find()` throws when the object is not found rather than
	 * returning null, so without this catch the caller's `null` branch — the
	 * 404 — was unreachable and a missing Application became a 500.
	 *
	 * @param string $uuid Application UUID
	 *
	 * @return array<string,mixed>|null
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 *
	 * @spec openspec/specs/version-promotion/spec.md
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
	 * Load an ApplicationVersion by UUID via OR's object service.
	 *
	 * Same shape as {@see loadApplication()}: `ObjectService::find()` throws
	 * on a miss rather than returning null, so the caller's 404 branch only
	 * becomes reachable once that is caught here.
	 *
	 * @param string $uuid ApplicationVersion UUID
	 *
	 * @return array<string,mixed>|null
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 *
	 * @spec openspec/specs/version-promotion/spec.md
	 */
	public function loadVersion(string $uuid): ?array {
		try {
			$entity = $this->objectService->find(
				id: $uuid,
				options: new ObjectFindOptions(
					register: VersionPromotionServiceInterface::REGISTER_SLUG,
					schema: VersionPromotionServiceInterface::APPLICATION_VERSION_SCHEMA
				)
			);
		} catch (Throwable $e) {
			$this->logger->debug(
				'Buildiq: ApplicationVersion {uuid} could not be loaded: {message}',
				['uuid' => $uuid, 'message' => $e->getMessage(), 'exception' => $e]
			);
			return null;
		}//end try

		if ($entity === null) {
			return null;
		}

		return ObjectRecord::toArray(object: $entity);
	}//end loadVersion()

	/**
	 * Verify the calling user holds `owners` or `editors` role on the Application.
	 *
	 * Spec REQ-OBVP-007 — NC admins are NOT auto-granted. The check is
	 * performed in-controller (NOT via `#[AuthorizedAdminSetting]`) so it
	 * does not collide with the `#[NoAdminRequired]` annotation.
	 *
	 * @param array<string,mixed> $application Application data
	 * @param IUser $user Current Nextcloud user
	 *
	 * @return void
	 *
	 * @throws InsufficientPermissionException When the user lacks owner/editor role
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-65
	 */
	public function assertEditorOrOwner(array $application, IUser $user): void {
		$permissions = ($application['permissions'] ?? []);
		if (is_array($permissions) === false) {
			throw new InsufficientPermissionException(
				message: 'Application has no permissions block; no caller may promote.'
			);
		}

		// Use PermissionResolver for consistent grammar (H1 fix).
		// NC admin bypass is NOT applied here (spec REQ-OBVP-007 — allowAdminBypass:false).
		$userGroups = $this->permissionResolver->resolveUserGroups($user);
		$allowed = $this->permissionResolver->matchesCaller(
			permissions: $permissions,
			caller: $user,
			userGroups: $userGroups,
			allowAdminBypass: false,
			roles: self::WRITE_ROLES
		);

		if ($allowed === true) {
			return;
		}

		throw new InsufficientPermissionException(
			message: 'User ' . $user->getUID() . ' is not an owner or editor on Application '
				. (string)($application['slug'] ?? ($application['id'] ?? '?'))
		);
	}//end assertEditorOrOwner()

	/**
	 * Whether the calling user owns the Application: only an owner may release
	 * past failing tests (lifecycle-release-test-gate REQ-BQRT-004). NC admins
	 * are not auto-granted, as for the promotion itself.
	 *
	 * @param array<string,mixed> $application Application data
	 * @param IUser $user Current Nextcloud user
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/app-release-test-gate/spec.md#requirement-release-waits-for-a-green-suite-req-bqrt-004
	 */
	public function isOwner(array $application, IUser $user): bool {
		$permissions = ($application['permissions'] ?? []);
		if (is_array($permissions) === false) {
			return false;
		}

		return $this->permissionResolver->matchesCaller(
			permissions: $permissions,
			caller: $user,
			userGroups: $this->permissionResolver->resolveUserGroups($user),
			allowAdminBypass: false,
			roles: self::OWNER_ROLES
		);
	}//end isOwner()

	/**
	 * Whether a release onto production needs an owner the caller is not.
	 *
	 * @param array{application: array<string,mixed>, source: array<string,mixed>} $pair    The Application and the source version.
	 * @param bool                                                                 $byOwner Whether the caller owns the app.
	 *
	 * @return bool True when the caller may not release this version.
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) The flag is the caller's ownership, already resolved.
	 * @SuppressWarnings(PHPMD.StaticAccess) ProductionVersion is a pure check with no collaborators.
	 *
	 * @spec openspec/specs/app-release-test-gate/spec.md#requirement-release-waits-for-a-green-suite-req-bqrt-004
	 */
	public function releaseNeedsOwner(array $pair, bool $byOwner): bool {
		$toProduction = ProductionVersion::isProduction(application: $pair['application'], version: ($pair['source']['promotesTo'] ?? null));

		return $byOwner === false && $toProduction === true;
	}//end releaseNeedsOwner()
}//end class
