<?php

/**
 * UserDeltaLayer: one user's manifest delta on a hybrid app, as one value.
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
 * The application, owner, delta and base of a user-scoped version, passed to UserDeltaRecord as one value.
 *
 * @spec openspec/specs/layered-app-deltas/spec.md
 */
final class UserDeltaLayer {

	/**
	 * Constructor.
	 *
	 * @param string $appUuid The hybrid Application uuid.
	 * @param string $uid The owning user UID.
	 * @param array<string, mixed> $delta The keyed manifest delta.
	 * @param array<string, string> $baseRef The base the delta layers on.
	 *
	 * @spec openspec/specs/layered-app-deltas/spec.md
	 */
	public function __construct(
		public readonly string $appUuid,
		public readonly string $uid,
		public readonly array $delta,
		public readonly array $baseRef
	) {
	}//end __construct()
}//end class
