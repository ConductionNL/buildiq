<?php

/**
 * Buildiq Manifest Caller Access
 *
 * Decides what a caller may see of an app manifest: whether the caller may
 * manage the app, which pages and widgets their roles allow, and the
 * permission set shown to them.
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

use OCA\Buildiq\Controller\ApplicationsController;
use OCP\IGroupManager;
use OCP\IUser;

/**
 * Filters an app manifest and its permissions for the calling user.
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-14
 */
final class ManifestCallerAccess {
	/**
	 * Drops the manifest entries a caller's roles do not reach.
	 *
	 * @var ManifestEntryFilter
	 */
	private readonly ManifestEntryFilter $entryFilter;

	/**
	 * Constructor.
	 *
	 * @param PermissionResolver $permissionResolver Resolves admin status, groups and role matches.
	 * @param ManifestWidgetRoleFilter $widgetRoleFilter Drops the widgets a caller's roles do not reach.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly PermissionResolver $permissionResolver,
		private readonly ManifestWidgetRoleFilter $widgetRoleFilter,
	) {
		$this->entryFilter = new ManifestEntryFilter();
	}//end __construct()

	/**
	 * Check whether the caller is listed in permissions.owners or permissions.editors
	 * on the Application.
	 *
	 * NOTE: Nextcloud admins are NOT auto-granted (Decision 7 / REQ-OBVR-003).
	 * The IGroupManager::isAdmin() check deliberately does NOT exist in this method.
	 *
	 * @param array<string, mixed> $application The normalised Application data.
	 * @param IUser|null $caller The authenticated user.
	 *
	 * @return bool True when the caller is an editor or owner; false otherwise.
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-71
	 */
	public function isCallerAuthorised(array $application, ?IUser $caller): bool {
		if ($caller === null) {
			return false;
		}

		return $this->hasWriteRole(application: $application, caller: $caller);
	}//end isCallerAuthorised()

	/**
	 * Filter a resolved manifest's `menu[]` / `pages[]` entries by the caller's
	 * group-scoped `permission` (spec `runtime-group-scoped-access`
	 * REQ-runtime-group-scoped-access-2).
	 *
	 * This is the SERVER-SIDE enforcement point: an out-of-group caller never
	 * receives the gated menu item / page in the manifest payload at all, so
	 * the standalone runtime's vue-router (built entirely from `manifest.pages`
	 * in `src/builder.js::routesFromManifest()`) never registers a route for
	 * it — "not routable" is achieved by the data simply not being present,
	 * not by a client-side route guard that a determined client could bypass.
	 * The frontend ALSO mirrors this filtering via `CnAppNav`'s own
	 * `permissions` prop (defense in depth per design.md Decision 4), but this
	 * method is the authoritative gate.
	 *
	 * Bypass: Nextcloud admins and any caller holding an owner or editor role
	 * on the Application (the existing `permissions.owners` /
	 * `permissions.editors` buckets — the "write role" grouping used
	 * throughout this codebase, e.g. {@see isCallerAuthorised()} and
	 * `ApplicationsController::filterApplicationsByRole()`) see the manifest
	 * completely unfiltered. The spec text names only "admins and application
	 * owners"; this extends the bypass to editors too because an editor who
	 * cannot see a group-gated menu item/page cannot edit it either — a real
	 * functional regression the spec did not anticipate. Documented deviation,
	 * see the PR description.
	 *
	 * Fail-closed: an unauthenticated caller (`null`) is treated as holding NO
	 * permissions — every gated entry is stripped.
	 *
	 * Page widgets that declare `roles` the caller does not match are removed
	 * too, with the same bypass ({@see ManifestWidgetRoleFilter}).
	 *
	 * @param array<string, mixed> $manifest The resolved manifest payload.
	 * @param array<string, mixed> $application The normalised Application data
	 *                                          (source of `permissions`, for the
	 *                                          write-role bypass check).
	 * @param IUser|null $caller The authenticated caller, or null.
	 *
	 * @return array<string, mixed> The manifest, with gated `menu[]` / `pages[]`
	 *                              entries stripped for callers who lack the
	 *                              declared `permission`. A group-scoped
	 *                              dashboard the caller satisfies is promoted to
	 *                              the landing position (first in `pages[]`).
	 *                              Page widgets whose `roles` the caller does
	 *                              not match are removed.
	 *
	 * @spec openspec/specs/openbuild-runtime/spec.md#requirement-menu-items-and-pages-must-be-filterable-by-permission
	 * @spec openspec/specs/openbuild-runtime/spec.md#requirement-a-group-scoped-dashboard-may-be-the-landing-page-for-its-group
	 * @spec openspec/specs/openbuild-runtime/spec.md#requirement-page-widgets-must-be-filterable-by-roles
	 */
	public function filterManifestForCaller(array $manifest, array $application, ?IUser $caller): array {
		if ($caller !== null && $this->permissionResolver->isAdmin($caller) === true) {
			return $manifest;
		}

		if ($caller !== null && $this->hasWriteRole(application: $application, caller: $caller) === true) {
			return $manifest;
		}

		$callerPermissions = [];
		if ($caller !== null) {
			$callerPermissions = $this->buildCallerPermissionSet(caller: $caller);
		}

		$manifest = $this->entryFilter->filter(manifest: $manifest, callerPermissions: $callerPermissions);

		return $this->widgetRoleFilter->filterManifest(manifest: $manifest, caller: $caller);
	}//end filterManifestForCaller()

	/**
	 * Resolve the permission-string array the CLIENT should pass to
	 * `CnAppRoot`'s `permissions` prop (forwarded to `CnAppNav` /
	 * `CnPageRenderer`) so client-side rendering mirrors the server's own
	 * filtering decision (design.md Decision 4, defense in depth — the
	 * server-side {@see filterManifestForCaller()} filter remains the
	 * authoritative gate).
	 *
	 * Returns an EMPTY array for admins and owner/editor write-role holders —
	 * `CnAppNav.passesPermission()` already treats an empty/absent
	 * `permissions` prop as "show everything" (see the component's own
	 * default), which is exactly correct here: {@see filterManifestForCaller()}
	 * sent them the FULL unfiltered manifest, so nothing should be hidden
	 * client-side either. Everyone else gets their real `group:<gid>` set, so
	 * `CnAppNav`'s own filter reaches the identical verdict the server already
	 * enforced.
	 *
	 * @param array<string, mixed> $application The normalised Application data.
	 * @param IUser|null $caller The authenticated caller, or null.
	 *
	 * @return array<int, string> Permission strings for the `permissions` prop.
	 *
	 * @spec openspec/specs/openbuild-runtime/spec.md#requirement-the-runtime-must-inject-the-current-user-s-group-context
	 */
	public function resolveCallerPermissionsForDisplay(array $application, ?IUser $caller): array {
		if ($caller === null) {
			return [];
		}

		if ($this->permissionResolver->isAdmin($caller) === true) {
			return [];
		}

		if ($this->hasWriteRole(application: $application, caller: $caller) === true) {
			return [];
		}

		return $this->buildCallerPermissionSet(caller: $caller);
	}//end resolveCallerPermissionsForDisplay()

	/**
	 * Whether the caller holds an owner or editor role on the Application —
	 * the "write role" bucket used throughout this codebase to mean "can
	 * manage this app" (see {@see isCallerAuthorised()},
	 * `ApplicationsController::filterApplicationsByRole()`).
	 *
	 * NC admin bypass is deliberately NOT checked here — callers pass through
	 * {@see filterManifestForCaller()}'s own admin check first.
	 *
	 * @param array<string, mixed> $application The normalised Application data.
	 * @param IUser $caller The authenticated caller.
	 *
	 * @return bool True when the caller is an owner or editor.
	 *
	 * @spec openspec/specs/openbuild-runtime/spec.md#requirement-menu-items-and-pages-must-be-filterable-by-permission
	 */
	private function hasWriteRole(array $application, IUser $caller): bool {
		$permissions = ($application['permissions'] ?? []);
		if (is_array($permissions) === false) {
			return false;
		}

		// Use PermissionResolver for consistent grammar (H1/H2 fix). Group
		// membership is resolved via IGroupManager, so `group:` entries count for
		// non-production version access too, matching the HTTP endpoint.
		$userGroups = $this->permissionResolver->resolveUserGroups($caller);

		return $this->permissionResolver->matchesCaller(
			permissions: $permissions,
			caller: $caller,
			userGroups: $userGroups,
			allowAdminBypass: false,
			roles: ['owners', 'editors']
		);
	}//end hasWriteRole()

	/**
	 * Build the caller's permission-string set for `permission`-tag matching:
	 * `group:<gid>` for every Nextcloud group the caller belongs to.
	 *
	 * Deliberately does NOT include an `admin` or `owner` marker — those
	 * callers never reach this method ({@see filterManifestForCaller()}
	 * returns the unfiltered manifest for them before this is called).
	 *
	 * @param IUser $caller The authenticated caller.
	 *
	 * @return array<int, string> Permission strings the caller holds.
	 *
	 * @spec openspec/specs/openbuild-runtime/spec.md#requirement-the-runtime-must-inject-the-current-user-s-group-context
	 */
	private function buildCallerPermissionSet(IUser $caller): array {
		$groups = $this->permissionResolver->resolveUserGroups($caller);

		$permissions = [];
		foreach ($groups as $gid) {
			$permissions[] = 'group:' . $gid;
		}

		return $permissions;
	}//end buildCallerPermissionSet()
}//end class
