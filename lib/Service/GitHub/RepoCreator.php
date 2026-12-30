<?php

/**
 * Buildiq GitHub Repo Creator
 *
 * Creates the GitHub repository of an app or template through the credential
 * broker, reuses an existing one on an idempotent re-publish, tags it with the
 * shop's discovery topic and resolves its default branch.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service\GitHub
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service\GitHub;

use OCA\Buildiq\Kernel\Contracts\GitHubAppSyncServiceInterface;
use OCA\Buildiq\Kernel\Values\BrokerAccess;
use OCA\Buildiq\Kernel\Values\BrokeredRepo;
use OCA\Buildiq\Kernel\Values\PushTarget;

/**
 * Creates or reuses a GitHub repository through the broker and tags it for discovery.
 *
 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
 */
final class RepoCreator {
	/**
	 * The discovery topic set on a freshly created repo.
	 */
	private const DISCOVERY_TOPIC = 'buildiq-app';

	/**
	 * Constructor.
	 *
	 * @param BrokeredGitApi $git The GitHub calls, each sent through the credential broker.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly BrokeredGitApi $git,
	) {
	}//end __construct()

	/**
	 * Create (or reuse) a GitHub repo via the broker and tag it with the
	 * discovery topic — the shared create-repo mechanics used by both the app
	 * push (GitHubAppSyncService::ensureRepo) and the template publish (`publishTemplate`).
	 *
	 * @param BrokeredRepo $repo The org (empty = the credential user's account), repo name, visibility and access.
	 * @param bool $reuseExisting True reuses a 422 name-taken repo (idempotent); false surfaces unreachable (preserves push()).
	 *
	 * @return array{owner:string,name:string,branch:string}|array{outcome:string}
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 */
	public function create(BrokeredRepo $repo, bool $reuseExisting): array {
		$created = $this->git->json(request: self::createRequest(repo: $repo), access: $repo->access);
		if ($created['denied'] === true) {
			return ['outcome' => GitHubAppSyncServiceInterface::OUTCOME_BROKER_DENIED];
		}

		// A 422 means the repo name is already taken. On an idempotent
		// re-publish, reuse it: resolve the owner + default branch and push
		// an additive commit onto the existing repo.
		if ($created['ok'] === false && $reuseExisting === true && $created['status'] === 422) {
			return $this->reuseExistingRepo(repo: $repo->ownedBy(owner: trim($repo->target->org)));
		}

		return $this->createdRepo(repo: $repo, created: $created);
	}//end create()

	/**
	 * The broker request that creates the repo, under the org or else the credential user's account.
	 *
	 * @param BrokeredRepo $repo The org, repo name and visibility.
	 *
	 * @return array{method:string,path:string,body:array<string,mixed>}
	 *
	 * @spec openspec/changes/archive/2026-11-21-github-app-repo-format/specs/github-app-repo-format/spec.md
	 */
	private static function createRequest(BrokeredRepo $repo): array {
		$org = trim($repo->target->org);
		$createPath = '/user/repos';
		if ($org !== '') {
			$createPath = '/orgs/' . rawurlencode($org) . '/repos';
		}

		return ['method' => 'POST', 'path' => $createPath, 'body' => self::createBody(repo: $repo)];
	}//end createRequest()

	/**
	 * The body of the create request: the repo's name and the visibility the caller picked.
	 *
	 * The caller picks the visibility; only a PUBLIC repo can be discovered by
	 * the shop's anonymous catalogue search.
	 *
	 * @param BrokeredRepo $repo The repo name and visibility.
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/changes/archive/2026-11-21-github-app-repo-format/specs/github-app-repo-format/spec.md
	 */
	private static function createBody(BrokeredRepo $repo): array {
		return [
			'name' => $repo->target->repo,
			'private' => ($repo->target->visibility === 'private'),
			'visibility' => $repo->target->visibility,
			'auto_init' => true,
			'description' => 'Published from Buildiq',
		];
	}//end createBody()

	/**
	 * The created repo's owner and default branch, tagged with the discovery topic, or unreachable.
	 *
	 * @param BrokeredRepo        $repo    The repo that was asked for.
	 * @param array<string,mixed> $created The broker's answer to the create request.
	 *
	 * @return array{owner:string,name:string,branch:string}|array{outcome:string}
	 *
	 * @spec openspec/changes/archive/2026-11-21-github-app-repo-format/specs/github-app-repo-format/spec.md
	 */
	private function createdRepo(BrokeredRepo $repo, array $created): array {
		$owner = (string)($created['data']['owner']['login'] ?? '');
		if ($owner === '') {
			$owner = trim($repo->target->org);
		}

		if ($created['ok'] === false || $owner === '') {
			return ['outcome' => GitHubAppSyncServiceInterface::OUTCOME_UNREACHABLE];
		}

		$this->setDiscoveryTopic(repo: $repo->ownedBy(owner: $owner));

		return ['owner' => $owner, 'name' => $repo->target->repo, 'branch' => (string)($created['data']['default_branch'] ?? 'main')];
	}//end createdRepo()

	/**
	 * Resolve an existing repo's owner + default branch for an idempotent
	 * re-publish, and re-assert the discovery topic.
	 *
	 * @param BrokeredRepo $repo The org (empty = the credential user's account), repo name and access.
	 *
	 * @return array{owner:string,name:string,branch:string}|array{outcome:string}
	 */
	private function reuseExistingRepo(BrokeredRepo $repo): array {
		$owner = $repo->target->org;
		if ($owner === '') {
			$user = $this->git->json(request: ['method' => 'GET', 'path' => '/user', 'body' => null], access: $repo->access);
			$owner = (string)($user['data']['login'] ?? '');
		}

		if ($owner === '') {
			return ['outcome' => GitHubAppSyncServiceInterface::OUTCOME_UNREACHABLE];
		}

		$owned = $repo->ownedBy(owner: $owner);
		$branch = $this->defaultBranch(repo: $owned);

		$this->setDiscoveryTopic(repo: $owned);

		return ['owner' => $owner, 'name' => $repo->target->repo, 'branch' => $branch];
	}//end reuseExistingRepo()

	/**
	 * Set the shop discovery topic on a repo (best-effort; failure is non-fatal).
	 *
	 * @param BrokeredRepo $repo The repo and access.
	 *
	 * @return void
	 */
	private function setDiscoveryTopic(BrokeredRepo $repo): void {
		$this->git->json(
			request: [
				'method' => 'PUT',
				'path' => $repo->target->repoPath() . '/topics',
				'body' => ['names' => [self::DISCOVERY_TOPIC]],
			],
			access: $repo->access
		);
	}//end setDiscoveryTopic()

	/**
	 * Resolve a repo's default branch (via the broker, else the stored/default).
	 *
	 * @param BrokeredRepo $repo The repo and access (empty credential = none).
	 *
	 * @return string The default branch (falls back to `main`).
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 */
	public function defaultBranch(BrokeredRepo $repo): string {
		if ($repo->access->credentialId !== '' && $this->git->isAvailable() === true) {
			$found = $this->git->json(
				request: ['method' => 'GET', 'path' => $repo->target->repoPath(), 'body' => null],
				access: $repo->access
			);
			$branch = (string)($found['data']['default_branch'] ?? '');
			if ($found['ok'] === true && $branch !== '') {
				return $branch;
			}
		}

		return 'main';
	}//end defaultBranch()

	/**
	 * The repository the broker found or created, under the access that found it.
	 *
	 * @param array{owner:string,name:string,branch:string} $found The repo's owner, name and branch.
	 * @param BrokerAccess $access The broker credential and its owner.
	 *
	 * @return BrokeredRepo
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 */
	public function found(array $found, BrokerAccess $access): BrokeredRepo {
		return new BrokeredRepo(target: new PushTarget(org: $found['owner'], repo: $found['name']), access: $access);
	}//end found()
}//end class
