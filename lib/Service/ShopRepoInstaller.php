<?php

/**
 * Buildiq shop repository installer
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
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

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Controller\ApplicationsController;
use OCA\Buildiq\Exception\AppRepoParseException;
use OCA\Buildiq\Kernel\Contracts\AppRepoParserInterface;
use OCA\Buildiq\Kernel\Contracts\GitHubCatalogServiceInterface;
use OCA\Buildiq\Kernel\Values\RepoSource;
use OCP\AppFramework\Http;

/**
 * Fetches a GitHub repository, parses it strictly and clones it as a new app.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
 * @author   Conduction Development Team <dev@conduction.nl>
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link     https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
 */
final class ShopRepoInstaller {

	/**
	 * Constructor.
	 *
	 * @param GitHubCatalogServiceInterface $catalogService Fixed-host GitHub source.
	 * @param AppRepoParserInterface        $repoParser     Strict repo-file-map parser.
	 * @param ApplicationsController        $appsController Shared clone/install seam.
	 */
	public function __construct(
		private readonly GitHubCatalogServiceInterface $catalogService,
		private readonly AppRepoParserInterface $repoParser,
		private readonly ApplicationsController $appsController,
	) {
	}//end __construct()

	/**
	 * Install the repository as a new app owned by the acting user.
	 *
	 * @param RepoSource $source       The validated repository.
	 * @param string     $actingUserId The calling user, who becomes the app owner.
	 * @param string     $name         The new app's name.
	 * @param string     $newSlug      The new app's slug.
	 *
	 * @return array{data: array<string,mixed>, status: int} The install seam's answer, or the 404 (unreachable) / 422 (parse failure) refusal.
	 *
	 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
	 */
	public function install(RepoSource $source, string $actingUserId, string $name, string $newSlug): array {
		$files = $this->catalogService->fetchRepoFiles(source: $source, actingUserId: $actingUserId);
		if ($files === []) {
			return ['data' => ['error' => GitHubCatalogServiceInterface::OUTCOME_UNREACHABLE], 'status' => Http::STATUS_NOT_FOUND];
		}

		try {
			$template = $this->repoParser->parse(files: $files, repo: ['owner' => $source->owner, 'name' => $source->repo]);
		} catch (AppRepoParseException $e) {
			return ['data' => $e->toArray(), 'status' => Http::STATUS_UNPROCESSABLE_ENTITY];
		}

		$install = new TemplateInstall(template: $template, name: $name, newSlug: $newSlug);
		$unpinned = new RepoSource(owner: $source->owner, repo: $source->repo, ref: null, credentialId: $source->credentialId);

		return $this->appsController->installFromTemplateArray(install: $install, ownerUid: $actingUserId, source: $unpinned);
	}//end install()
}//end class
