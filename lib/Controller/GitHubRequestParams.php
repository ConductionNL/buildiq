<?php

/**
 * Buildiq GitHubRequestParams
 *
 * The request parameters the GitHub-backed search and install endpoints read the
 * same way: the free-text search query and the optional broker credential.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Controller
 * @package  OCA\Buildiq\Controller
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

namespace OCA\Buildiq\Controller;

use OCP\IRequest;

/**
 * Reads the shared GitHub request parameters.
 *
 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
 */
final class GitHubRequestParams {

	/**
	 * Read the shared parameters of one request.
	 *
	 * @param IRequest $request The current HTTP request.
	 */
	public function __construct(private readonly IRequest $request) {
	}//end __construct()

	/**
	 * The `q` search parameter, or null when it is not a string.
	 *
	 * @return string|null The search query.
	 *
	 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
	 */
	public function searchQuery(): ?string {
		$query = $this->request->getParam('q');
		if (is_string($query) === false) {
			return null;
		}

		return $query;
	}//end searchQuery()

	/**
	 * The optional `credentialId` parameter (broker upgrade), or null when absent or empty.
	 *
	 * @return string|null The credential UUID.
	 *
	 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
	 */
	public function credentialId(): ?string {
		$credentialId = $this->request->getParam('credentialId');
		if (is_string($credentialId) === true && $credentialId !== '') {
			return $credentialId;
		}

		return null;
	}//end credentialId()
}//end class
