<?php

/**
 * Buildiq GitHubShopSearchFlow
 *
 * One shop search: the query, the GitHub call and the answer built from its outcome.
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

use OCA\Buildiq\Kernel\Contracts\GitHubCatalogServiceInterface;
use OCA\Buildiq\Kernel\Contracts\GitHubShopSearchInterface;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUser;
use Throwable;

/**
 * Searches GitHub for the apps the shop lists.
 *
 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
 */
class GitHubShopSearchFlow {

	/**
	 * Constructor.
	 *
	 * @param IRequest                      $request        The current HTTP request.
	 * @param GitHubCatalogServiceInterface $catalogService Fixed-host GitHub source.
	 * @param GitHubShopSearchInterface     $shopSearch     Shapes the GitHub search's answer and reports its outcome.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly IRequest $request,
		private readonly GitHubCatalogServiceInterface $catalogService,
		private readonly GitHubShopSearchInterface $shopSearch,
	) {

	}//end __construct()

	/**
	 * Search GitHub for `topic:buildiq-app` repos.
	 *
	 * @param IUser|null $user The signed-in user, null when nobody is.
	 *
	 * @return JSONResponse 200 with `{outcome, cards, brokerCredentialAvailable, rateLimited}`; 401 anonymous.
	 *
 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
	 */
	public function search(?IUser $user): JSONResponse {
		if ($user === null) {
			return new JSONResponse(data: ['error' => 'unauthenticated'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		$params = new GitHubRequestParams(request: $this->request);

		try {
			$result = $this->catalogService->search(
				query: $params->searchQuery(),
				actingUserId: $user->getUID(),
				credentialId: $params->credentialId()
			);
		} catch (Throwable $e) {
			return new JSONResponse(data: $this->shopSearch->failed(error: $e), statusCode: Http::STATUS_OK);
		}

		return new JSONResponse(data: $this->shopSearch->answered(result: $result), statusCode: Http::STATUS_OK);

	}//end search()
}//end class
