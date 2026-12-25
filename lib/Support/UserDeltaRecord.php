<?php

/**
 * UserDeltaRecord: builds the ApplicationVersion payload of a user-scoped delta.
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
 * @spec openspec/specs/layered-app-deltas/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Support;

/**
 * Pure payload builder for a user's own delta version (create or update) and its maintainer summary.
 *
 * @spec openspec/specs/layered-app-deltas/spec.md
 */
final class UserDeltaRecord {

	/**
	 * Payload for a brand-new user-scoped version.
	 *
	 * @param string $appId The kebab-case app id.
	 * @param string $appUuid The hybrid Application uuid.
	 * @param string $uid The owning user UID.
	 * @param array<string, mixed> $delta The keyed manifest delta.
	 * @param array<string, string> $baseRef The base the delta layers on.
	 * @param string $versionRegister The per-version register slug.
	 *
	 * @return array<string, mixed> The object to save.
	 *
	 * @spec openspec/specs/layered-app-deltas/spec.md
	 */
	public static function forCreate(
		string $appId,
		string $appUuid,
		string $uid,
		array $delta,
		array $baseRef,
		string $versionRegister
	): array {
		return [
			'name' => 'Mijn weergave',
			'slug' => self::slugFor(uid: $uid),
			'scope' => 'user',
			'owner' => $uid,
			'manifest' => (object)[],
			'manifestDelta' => $delta,
			'baseRef' => $baseRef,
			'register' => $versionRegister,
			'semver' => '0.1.0',
			'status' => 'draft',
			'application' => $appUuid,
		];
	}//end forCreate()

	/**
	 * Payload that replaces the delta on an existing user-scoped version.
	 *
	 * @param array<string, mixed> $existing The stored version.
	 * @param string $uid The owning user UID.
	 * @param array<string, mixed> $delta The keyed manifest delta.
	 * @param array<string, string> $baseRef The base the delta layers on.
	 *
	 * @return array<string, mixed> The object to save.
	 *
	 * @spec openspec/specs/layered-app-deltas/spec.md
	 */
	public static function forUpdate(array $existing, string $uid, array $delta, array $baseRef): array {
		$existing['manifestDelta'] = $delta;
		$existing['manifest'] = (object)($existing['manifest'] ?? []);
		$existing['scope'] = 'user';
		$existing['owner'] = $uid;
		$existing['baseRef'] = $baseRef;
		unset($existing['@self']);

		return $existing;
	}//end forUpdate()

	/**
	 * Maintainer summary of one user-scoped version row, or null when it belongs to another app or has no owner.
	 *
	 * Never carries the delta body: a maintainer manages presence, not other users' customizations.
	 *
	 * @param array<string, mixed> $row The stored version.
	 * @param string $appUuid The hybrid Application uuid the row must belong to.
	 * @param string $versionUuid The row's own uuid.
	 *
	 * @return array<string, mixed>|null `{ owner, versionUuid, semver, status, updatedAt }`.
	 *
	 * @spec openspec/specs/application-delta-layers-ui/spec.md
	 */
	public static function summary(array $row, string $appUuid, string $versionUuid): ?array {
		if ((string)($row['application'] ?? '') !== $appUuid) {
			return null;
		}

		$owner = (string)($row['owner'] ?? '');
		if ($owner === '') {
			return null;
		}

		$self = ($row['@self'] ?? []);
		$updatedAt = null;
		if (is_array($self) === true) {
			$updatedAt = ($self['updated'] ?? null);
		}

		return [
			'owner' => $owner,
			'versionUuid' => $versionUuid,
			'semver' => ($row['semver'] ?? null),
			'status' => ($row['status'] ?? null),
			'updatedAt' => $updatedAt,
		];
	}//end summary()

	/**
	 * URL-safe per-user version slug (`user-<sanitised-uid>`).
	 *
	 * @param string $uid The owning user UID.
	 *
	 * @return string The kebab-case slug.
	 *
	 * @spec openspec/specs/layered-app-deltas/spec.md
	 */
	public static function slugFor(string $uid): string {
		$safe = strtolower((string)preg_replace('/[^a-z0-9]+/i', '-', $uid));
		$safe = trim($safe, '-');
		if ($safe === '') {
			$safe = 'me';
		}

		return 'user-' . $safe;
	}//end slugFor()
}//end class
