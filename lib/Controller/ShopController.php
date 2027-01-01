<?php

/**
 * Buildiq ShopController
 *
 * HTTP surface for the GitHub shop source (github-shop-catalogue), kept distinct
 * from the OR-registry StoreController so each source's contract stays isolated.
 * Two endpoints, both `#[NoAdminRequired]` with an in-body 401 guard (browsing +
 * installing is any-authenticated-user, identical to the local + registry installs;
 * an instance-shared read has no per-object IDOR surface):
 *   - GET  /api/shop/github/search  — search `topic:buildiq-app` repos (cards).
 *   - POST /api/shop/github/install — fetch a repo, strictly parse it via
 *            github-app-repo-format's AppRepoParser, and clone it locally through
 *            the shared ApplicationsController::installFromTemplateArray seam.
 *
 * The install caller becomes the new app's owner. A repo that fails the strict
 * all-or-nothing parse yields a generic-but-actionable 4xx carrying the parser's
 * error code + offending file path (ADR-005-safe) with nothing created; the raw
 * GitHub body and any token are never surfaced.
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

use OCA\Buildiq\Kernel\AppIdentity;
use OCA\Buildiq\Kernel\Contracts\AppRepoParserInterface;
use OCA\Buildiq\Kernel\Contracts\GitHubCatalogServiceInterface;
use OCA\Buildiq\Kernel\Contracts\GitHubShopSearchInterface;
use OCA\Buildiq\Service\GitHub\CredentialBrokerClient;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Controller for the GitHub shop search + install endpoints.
 *
 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
 */
class ShopController extends Controller {
	/**
	 * Constructor.
	 *
	 * @param IRequest $request The current HTTP request.
	 * @param IUserSession $userSession Current NC user session.
	 * @param GitHubCatalogServiceInterface $catalogService Fixed-host GitHub source.
	 * @param AppRepoParserInterface $repoParser Strict repo-file-map parser (change 1).
	 * @param ApplicationsController $appsController Shared clone/install seam.
	 * @param GitHubShopSearchInterface $shopSearch Shapes the GitHub search's answer and reports its outcome.
	 * @param CredentialBrokerClient|null $brokerClient Names the caller's own github credential for the search.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/adopt-connection-registry/specs/app-connections/spec.md#requirement-req-biq-conn-003-buildiq-reports-what-its-connection-calls-met
	 */
	public function __construct(
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly GitHubCatalogServiceInterface $catalogService,
		private readonly AppRepoParserInterface $repoParser,
		private readonly ApplicationsController $appsController,
		private readonly GitHubShopSearchInterface $shopSearch,
		private readonly ?CredentialBrokerClient $brokerClient=null,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * Search GitHub for `topic:buildiq-app` repos.
	 *
	 * Login-required (in-body 401 guard). Returns the normalised cards plus a
	 * `brokerCredentialAvailable` / `rateLimited` hint; never exposes the raw
	 * GitHub body or any token.
	 *
	 * The outcome is also reported to integriq's connection registry, at most
	 * once an hour while it stays the same (adopt-connection-registry). The
	 * report never changes the response.
	 *
	 * @return JSONResponse 200 with `{outcome, cards, brokerCredentialAvailable, rateLimited}`; 401 anonymous.
	 *
	 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
	 * @spec openspec/changes/adopt-connection-registry/specs/app-connections/spec.md#requirement-req-biq-conn-003-buildiq-reports-what-its-connection-calls-met
	 */
	#[NoAdminRequired]
	public function githubSearch(): JSONResponse {
		$flow = new GitHubShopSearchFlow(
			request: $this->request,
			catalogService: $this->catalogService,
			shopSearch: $this->shopSearch,
			brokerClient: $this->brokerClient
		);

		return $flow->search(user: $this->userSession->getUser());

	}//end githubSearch()

	/**
	 * Install a GitHub app: fetch → strictly parse → reuse the clone seam.
	 *
	 * Login-required (in-body 401 guard). Validates `owner`/`repo`/`ref` against
	 * safe patterns and `slug` against the kebab-case Application pattern, fetches
	 * the repo file map, parses it strictly (all-or-nothing), and hands the parsed
	 * template array (with the user-supplied name + slug) to the shared install
	 * seam. The caller becomes the app owner.
	 *
	 * @return JSONResponse 201 with the new Application; 400/401/404/422 on failure.
	 *
	 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
	 *
	 * @no-admin-idor-exempt Addresses no buildiq-owned object: the slug identifies a
	 *   template in an EXTERNAL catalogue (the configured store registry / a GitHub
	 *   repo), so there is nothing of another tenant's to reach by guessing it. The
	 *   install path CREATES a new app owned by the calling user rather than reading
	 *   an existing one.
	 */
	#[NoAdminRequired]
	public function githubInstall(): JSONResponse {
		$flow = new GitHubInstallFlow(
			request: $this->request,
			catalogService: $this->catalogService,
			repoParser: $this->repoParser,
			appsController: $this->appsController
		);

		return $flow->install(user: $this->userSession->getUser());

	}//end githubInstall()
}//end class
