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
	 * @param UserDeltaLayer $layer The application, owner, delta and base.
	 * @param string $versionRegister The per-version register slug.
	 *
	 * @return array<string, mixed> The object to save.
	 *
	 * @spec openspec/specs/layered-app-deltas/spec.md
	 */
	public static function forCreate(UserDeltaLayer $layer, string $versionRegister): array {
		return [
			'name' => 'Mijn weergave',
			'slug' => self::slugFor(uid: $layer->uid),
			'scope' => 'user',
			'owner' => $layer->uid,
			'manifest' => (object)[],
			'manifestDelta' => $layer->delta,
			'baseRef' => $layer->baseRef,
			'register' => $versionRegister,
			'semver' => '0.1.0',
			'status' => 'draft',
			'application' => $layer->appUuid,
		];
	}//end forCreate()

	/**
	 * Payload that replaces the delta on an existing user-scoped version.
	 *
	 * @param array<string, mixed> $existing The stored version.
	 * @param UserDeltaLayer $layer The owner, delta and base to write (its application is the stored one's).
	 *
	 * @return array<string, mixed> The object to save.
	 *
	 * @spec openspec/specs/layered-app-deltas/spec.md
	 */
	public static function forUpdate(array $existing, UserDeltaLayer $layer): array {
		$existing['manifestDelta'] = $layer->delta;
		$existing['manifest'] = (object)($existing['manifest'] ?? []);
		$existing['scope'] = 'user';
		$existing['owner'] = $layer->uid;
		$existing['baseRef'] = $layer->baseRef;
		unset($existing['@self']);

		return $existing;
	}//end forUpdate()

	/**
	 * Maintainer summary of one user-scoped version row, or null when it belongs to another app or has no owner.
	 *
	 * Never carries the delta body: a maintainer manages presence, not other users' customizations.
	 *
	 * @param array<string, mixed> $row The stored version.
	 * @param array{application: string, version: string} $ids The hybrid Application uuid the row must belong to, and the row's own uuid.
	 *
	 * @return array<string, mixed>|null `{ owner, versionUuid, semver, status, updatedAt }`.
	 *
	 * @spec openspec/specs/application-delta-layers-ui/spec.md
	 */
	public static function summary(array $row, array $ids): ?array {
		$owner = (string)($row['owner'] ?? '');
		if ((string)($row['application'] ?? '') !== $ids['application'] || $owner === '') {
			return null;
		}

		return [
			'owner' => $owner,
			'versionUuid' => $ids['version'],
			'semver' => ($row['semver'] ?? null),
			'status' => ($row['status'] ?? null),
			'updatedAt' => self::updatedOf(row: $row),
		];
	}//end summary()

	/**
	 * When a stored row was last updated, from its `@self` block.
	 *
	 * @param array<string, mixed> $row The stored version.
	 *
	 * @return mixed The `updated` timestamp, or null when the row has none.
	 *
	 * @spec openspec/specs/application-delta-layers-ui/spec.md
	 */
	private static function updatedOf(array $row): mixed {
		$self = ($row['@self'] ?? []);
		if (is_array($self) === false) {
			return null;
		}

		return ($self['updated'] ?? null);
	}//end updatedOf()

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
