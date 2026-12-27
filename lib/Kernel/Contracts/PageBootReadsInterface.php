<?php

/**
 * Contract of PageBootReads
 *
 * The reads a buildiq page would otherwise fire in its boot burst, answered
 * while the page itself renders so they travel as initial state.
 *
 * @category  Kernel
 * @package   OCA\Buildiq\Kernel\Contracts
 * @author    Conduction b.v. <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @version   GIT: <git_id>
 * @link      https://github.com/ConductionNL/buildiq
 *
 * @spec openspec/specs/first-time-setup/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Kernel\Contracts;

use OCP\IUser;

/**
 * Contract of PageBootReads.
 *
 * @category Kernel
 * @package  OCA\Buildiq\Kernel\Contracts
 * @author   Conduction b.v. <info@conduction.nl>
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link     https://github.com/ConductionNL/buildiq
 *
 * @spec exclude Structural contract, no functional requirement.
 */
interface PageBootReadsInterface {

	/**
	 * The per-user preference the walkthrough stores its last-seen version
	 * under (`manifest.walkthrough.completionConfigKey`); its progress lives
	 * under the same key with `-progress`.
	 *
	 * @var string
	 */
	public const WALKTHROUGH_KEY = 'walkthrough_completed_version';

	/**
	 * The document `GET /api/setup/status` answers this user: the status for
	 * an admin, `{ forbidden: true }` for anyone else (the endpoint's 403).
	 * Null when it cannot be read now, so the page asks the endpoint as before.
	 *
	 * @param IUser $user The signed-in user.
	 *
	 * @return array<string,mixed>|null
	 *
	 * @spec openspec/specs/first-time-setup/spec.md
	 */
	public function setupStatus(IUser $user): ?array;

	/**
	 * The two walkthrough preferences, `{ seen, progress }`, each the stored
	 * value `GET /api/preferences/{key}` answers (a string, or null when unset).
	 *
	 * @param IUser $user The signed-in user.
	 *
	 * @return array{seen: ?string, progress: ?string}
	 *
	 * @spec openspec/specs/openbuild-walkthrough-editor/spec.md
	 */
	public function walkthroughPreferences(IUser $user): array;

	/**
	 * Every preference the user stored for buildiq, in the shape nextcloud-vue
	 * reads from the page: `{values: {<stored key>: <value>}}`, each key as
	 * `GET /api/preferences/{key}` stores it (`pref_` stripped). A key never
	 * set is absent; `values` is always a JSON object, an empty one too.
	 *
	 * @param IUser $user The signed-in user.
	 *
	 * @return array{values: object}
	 *
	 * @spec openspec/specs/frontend-foundation/spec.md
	 */
	public function userPreferences(IUser $user): array;
}//end interface
