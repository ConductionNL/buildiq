<?php

/**
 * Buildiq GitHub Caller
 *
 * Who a GitHub request is made for: the session user and the optional broker credential.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Kernel
 * @package  OCA\Buildiq\Kernel\Values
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

namespace OCA\Buildiq\Kernel\Values;

/**
 * The session user (broker owner-guard identity) and the allowed `github` credential of one request.
 *
 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
 */
final class GitHubCaller {
	/**
	 * Constructor.
	 *
	 * @param string|null $actingUserId The session UID, or null.
	 * @param string|null $credentialId Optional allowed `github` credential UUID.
	 *
	 * @return void
	 */
	public function __construct(
		public readonly ?string $actingUserId,
		public readonly ?string $credentialId,
	) {
	}//end __construct()
}//end class
