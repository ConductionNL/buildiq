<?php

/**
 * Buildiq GitHubInstallFlow
 *
 * One shop install: validate the request, fetch and parse the repo, clone it through the shared install seam.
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

use OCA\Buildiq\Exception\AppRepoParseException;
use OCA\Buildiq\Kernel\Contracts\AppRepoParserInterface;
use OCA\Buildiq\Kernel\Contracts\GitHubCatalogServiceInterface;
use OCA\Buildiq\Kernel\Values\RepoSource;
use OCA\Buildiq\Service\TemplateInstall;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUser;

/**
 * Installs an app from a GitHub repository.
 *
 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
 */
class GitHubInstallFlow {
	/**
	 * Kebab-case slug pattern (matches the Application slug pattern).
	 */
	private const SLUG_PATTERN = '/^[a-z0-9][a-z0-9-]*[a-z0-9]$/';

	/**
	 * Safe GitHub owner/repo pattern.
	 */
	private const OWNER_REPO_PATTERN = '/^[A-Za-z0-9._-]{1,100}$/';

	/**
	 * Safe git-ref pattern.
	 */
	private const REF_PATTERN = '/^[A-Za-z0-9._\/-]{1,255}$/';

	/**
	 * Constructor.
	 *
	 * @param IRequest                      $request        The current HTTP request.
	 * @param GitHubCatalogServiceInterface $catalogService Fixed-host GitHub source.
	 * @param AppRepoParserInterface        $repoParser     Strict repo-file-map parser.
	 * @param ApplicationsController        $appsController Shared clone/install seam.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly IRequest $request,
		private readonly GitHubCatalogServiceInterface $catalogService,
		private readonly AppRepoParserInterface $repoParser,
		private readonly ApplicationsController $appsController,
	) {

	}//end __construct()

	/**
	 * Install a GitHub app: validate, fetch, strictly parse, reuse the clone seam.
	 *
	 * @param IUser|null $user The signed-in user, who becomes the app owner; null when nobody is.
	 *
	 * @return JSONResponse 201 with the new Application; 400/401/404/422 on failure.
	 *
 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
	 */
	public function install(?IUser $user): JSONResponse {
		if ($user === null) {
			return $this->error(code: 'unauthenticated', status: Http::STATUS_UNAUTHORIZED);
		}

		$source  = $this->requestedSource();
		$refusal = ($this->repoRefusal(source: $source) ?? $this->refRefusal(source: $source) ?? $this->namingRefusal());
		if ($refusal !== null) {
			return $refusal;
		}

		return $this->installFromRepo(source: $source, user: $user);

	}//end install()

	/**
	 * The repository the install request names: owner, repo, an optional ref
	 * (an empty ref means the default branch) and the optional credential.
	 *
	 * @return RepoSource The requested repository, not yet validated.
	 */
	private function requestedSource(): RepoSource {
		$refRaw = $this->request->getParam('ref');
		$ref = null;
		if (is_string($refRaw) === true && $refRaw !== '') {
			$ref = $refRaw;
		}

		return new RepoSource(
			owner: (string)($this->request->getParam('owner') ?? ''),
			repo: (string)($this->request->getParam('repo') ?? ''),
			ref: $ref,
			credentialId: (new GitHubRequestParams(request: $this->request))->credentialId()
		);
	}//end requestedSource()

	/**
	 * Refuse an owner or repo that fails its safe pattern, so no caller-supplied
	 * string reaches the outbound GitHub URL.
	 *
	 * @param RepoSource $source The requested repository.
	 *
	 * @return JSONResponse|null The 400 refusal, or null when owner and repo are safe.
	 */
	private function repoRefusal(RepoSource $source): ?JSONResponse {
		if (preg_match(self::OWNER_REPO_PATTERN, $source->owner) !== 1 || preg_match(self::OWNER_REPO_PATTERN, $source->repo) !== 1) {
			return $this->error(code: 'invalid_repo', status: Http::STATUS_BAD_REQUEST);
		}

		return null;
	}//end repoRefusal()

	/**
	 * Refuse a ref that fails its safe pattern; no ref means the default branch.
	 *
	 * @param RepoSource $source The requested repository.
	 *
	 * @return JSONResponse|null The 400 refusal, or null when the ref is absent or safe.
	 */
	private function refRefusal(RepoSource $source): ?JSONResponse {
		if ($source->ref !== null && preg_match(self::REF_PATTERN, $source->ref) !== 1) {
			return $this->error(code: 'invalid_ref', status: Http::STATUS_BAD_REQUEST);
		}

		return null;
	}//end refRefusal()

	/**
	 * Refuse a request without a name or with a slug that is not kebab-case.
	 *
	 * @return JSONResponse|null The 400 refusal, or null when name and slug are usable.
	 */
	private function namingRefusal(): ?JSONResponse {
		$name = (string)($this->request->getParam('name') ?? '');
		$newSlug = (string)($this->request->getParam('slug') ?? '');
		if ($name === '' || preg_match(self::SLUG_PATTERN, $newSlug) !== 1) {
			return $this->error(
				code: 'invalid_request',
				status: Http::STATUS_BAD_REQUEST,
				detail: 'name and kebab-case slug required'
			);
		}

		return null;
	}//end namingRefusal()

	/**
	 * Fetch and parse the repository, then clone it through the shared install
	 * seam with the caller as owner.
	 *
	 * @param RepoSource $source The validated repository.
	 * @param IUser $user The calling user, who becomes the app owner.
	 *
	 * @return JSONResponse The install seam's answer, or the 404/422 refusal.
	 */
	private function installFromRepo(RepoSource $source, IUser $user): JSONResponse {
		$template = $this->fetchTemplate(source: $source, actingUserId: $user->getUID());
		if ($template instanceof JSONResponse) {
			return $template;
		}

		$install = new TemplateInstall(
			template: $template,
			name: (string)($this->request->getParam('name') ?? ''),
			newSlug: (string)($this->request->getParam('slug') ?? '')
		);
		$unpinned = new RepoSource(owner: $source->owner, repo: $source->repo, ref: null, credentialId: $source->credentialId);
		$result = $this->appsController->installFromTemplateArray(install: $install, ownerUid: $user->getUID(), source: $unpinned);

		return new JSONResponse(data: $result['data'], statusCode: $result['status']);
	}//end installFromRepo()

	/**
	 * Fetch the repository's file map and parse it strictly (all-or-nothing).
	 *
	 * @param RepoSource $source The validated repository.
	 * @param string $actingUserId The user the fetch acts for.
	 *
	 * @return array<string,mixed>|JSONResponse The parsed template, or a 404 (unreachable) / 422 (parse failure).
	 */
	private function fetchTemplate(RepoSource $source, string $actingUserId): array|JSONResponse {
		$files = $this->catalogService->fetchRepoFiles(source: $source, actingUserId: $actingUserId);
		if ($files === []) {
			return $this->error(code: GitHubCatalogServiceInterface::OUTCOME_UNREACHABLE, status: Http::STATUS_NOT_FOUND);
		}

		try {
			return $this->repoParser->parse(files: $files, repo: ['owner' => $source->owner, 'name' => $source->repo]);
		} catch (AppRepoParseException $e) {
			return new JSONResponse(data: $e->toArray(), statusCode: Http::STATUS_UNPROCESSABLE_ENTITY);
		}
	}//end fetchTemplate()

	/**
	 * Build a uniform error JSONResponse.
	 *
	 * @param string $code The error code.
	 * @param int $status The HTTP status code.
	 * @param string|null $detail Optional detail message.
	 *
	 * @return JSONResponse
	 */
	private function error(string $code, int $status, ?string $detail = null): JSONResponse {
		$body = ['error' => $code];
		if ($detail !== null) {
			$body['detail'] = $detail;
		}

		return new JSONResponse(data: $body, statusCode: $status);
	}//end error()
}//end class
