<?php

/**
 * Buildiq RepoFile
 *
 * One file in a GitHub repository: the repository it lives in (coordinates,
 * ref and credential) and its repo-relative path.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Kernel\Values
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Kernel\Values;

/**
 * A repository and a repo-relative path in it.
 *
 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
 */
final class RepoFile {

	/**
	 * Constructor.
	 *
	 * @param RepoSource $source Owner, repo, ref and credential.
	 * @param string     $path   Repo-relative file path.
	 *
	 * @return void
	 */
	public function __construct(
		public readonly RepoSource $source,
		public readonly string $path,
	) {
	}//end __construct()
}//end class
