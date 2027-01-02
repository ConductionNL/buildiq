<?php

/**
 * Buildiq ReadsAppOverrideRequests
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Support
 * @package  OCA\Buildiq\Support
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/app-override-persistence/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Support;

use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;

/**
 * The request reading of AppOverrideController: the stored delta a caller is served, whether the caller maintains
 * the app, the keyed delta body and base reference of a write, and the delta's validation.
 *
 * The using class provides `$request`, `$userSession`, `$permissionResolver` and `$appOverrideService`, and an
 * `error(code, status, detail)` method that builds the error response.
 *
 * @spec openspec/specs/app-override-persistence/spec.md
 */
trait ReadsAppOverrideRequests {
	/**
	 * Load the delta a `get()` call asked for.
	 *
	 * Extracted from {@see self::get()} so the raw-admin and layered paths read
	 * as an early return rather than an else branch. `?scope=admin` yields the
	 * RAW shared admin delta; the default yields the layered resolution
	 * (admin ⊕ the caller's own delta), which for an anonymous caller is
	 * exactly the admin delta.
	 *
	 * @param string $appId The fleet app id.
	 * @param bool $rawAdmin True for `?scope=admin`.
	 *
	 * @return array<string, mixed>|null The record, or null when no override exists.
	 */
	private function loadDelta(string $appId, bool $rawAdmin): ?array {
		if ($rawAdmin === true) {
			return $this->appOverrideService->findByAppId(appId: $appId);
		}

		$user = $this->userSession->getUser();
		$uid = null;
		if ($user !== null) {
			$uid = (string)$user->getUID();
		}

		return $this->appOverrideService->resolveLayeredDelta(appId: $appId, uid: $uid);
	}//end loadDelta()

	/**
	 * Whether the caller may view all user overrides of the app: with a
	 * `permissions` block an owner/editor (or an admin), without one only the
	 * audited NC-admin escape hatch.
	 *
	 * Fail-closed: false without a signed-in user.
	 *
	 * @param string $appId The fleet app id.
	 *
	 * @return bool
	 */
	private function maintains(string $appId): bool {
		$caller = $this->userSession->getUser();
		$permissions = $this->permissionsBlock(appId: $appId);
		if ($caller === null || $permissions === []) {
			return $caller !== null && $this->permissionResolver->isAdmin(caller: $caller);
		}

		return $this->permissionResolver->matchesCaller(
			permissions: $permissions,
			caller: $caller,
			userGroups: $this->permissionResolver->resolveUserGroups(user: $caller),
			allowAdminBypass: true,
			roles: ['owners', 'editors']
		);
	}//end maintains()

	/**
	 * The app's `permissions` block, or [] when it has none.
	 *
	 * @param string $appId The fleet app id.
	 *
	 * @return array<array-key, mixed>
	 */
	private function permissionsBlock(string $appId): array {
		$application = $this->appOverrideService->findHybridApplication(appId: $appId);
		$permissions = ($application['permissions'] ?? []);
		if (is_array($permissions) === false) {
			return [];
		}

		return $permissions;
	}//end permissionsBlock()

	/**
	 * Run the delta-shape + non-blank guards (design D4).
	 *
	 * Returns null when the delta passes both guards, or a 422 JSONResponse
	 * (malformed shape or app-blanking) when it does not.
	 *
	 * @param array<string, mixed> $delta The candidate delta body.
	 *
	 * @return JSONResponse|null Null on pass; 422 JSONResponse on rejection.
	 *
	 * @spec openspec/specs/app-override-persistence/spec.md
	 */
	private function validateDelta(array $delta): ?JSONResponse {
		$violations = $this->appOverrideService->validateDeltaShape(delta: $delta);
		if ($violations !== []) {
			return new JSONResponse(
				data: ['error' => 'invalid_delta', 'violations' => $violations],
				statusCode: Http::STATUS_UNPROCESSABLE_ENTITY
			);
		}

		// An empty delta is the valid "no customization yet" state — it leaves
		// the fleet app's bundled manifest untouched (the merge is a no-op) and
		// is how the wizard creates a fresh hybrid app shell. Only a non-empty
		// delta can app-blank, so skip the blank guard for an empty delta.
		if ($delta === []) {
			return null;
		}

		if ($this->appOverrideService->wouldBlankApp(delta: $delta) === true) {
			return $this->error(
				code: 'app_blanking_delta',
				status: Http::STATUS_UNPROCESSABLE_ENTITY,
				detail: 'delta resolves to a manifest with no renderable pages or menu'
			);
		}

		return null;
	}//end validateDelta()

	/**
	 * Read the optional `baseRef` provenance note from the request, JSON-encoded.
	 *
	 * Returns a JSON string (whether the client sent a JSON string or a decoded
	 * object), or null when absent. The value is non-load-bearing (design D5).
	 *
	 * @return string|null The JSON-encoded baseRef, or null when absent.
	 */
	private function readBaseRef(): ?string {
		$raw = $this->request->getParam('baseRef');
		if (is_string($raw) === true && $raw !== '') {
			return $raw;
		}

		if (is_array($raw) === true) {
			$encoded = json_encode($raw);
			if (is_string($encoded) === true) {
				return $encoded;
			}
		}

		return null;
	}//end readBaseRef()

	/**
	 * Read and validate the PUT body as a keyed delta object.
	 *
	 * Returns the delta array, or null when the body is not a plain object
	 * (e.g. a JSON list, a scalar, or `null`). The framework merges JSON body
	 * params into the request param bag; the `appId` route param is excluded so
	 * it does not leak into the delta.
	 *
	 * @return array<string, mixed>|null The delta object, or null when the body is not a keyed delta.
	 */
	private function readDeltaBody(): ?array {
		$params = $this->request->getParams();

		// Strip routing / framework keys so they do not pollute the delta.
		unset($params['appId'], $params['baseRef'], $params['_route']);

		// A keyed delta is an associative object (or empty). A list-shaped body
		// (a whole-manifest POST mistake) is rejected.
		if ($params !== [] && array_is_list($params) === true) {
			return null;
		}

		return $params;
	}//end readDeltaBody()
}//end trait
