<?php

/**
 * Buildiq App Repo Pusher
 *
 * The push half of the GitHub round-trip: serialises an app version or a template,
 * creates or reuses the repository, opens the version's branch and commits the file
 * map on top of its head (never a force overwrite; a moved head yields
 * `push_conflict`). Every call goes through OpenRegister's credential broker.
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
use OCA\Buildiq\Kernel\Values\AppPushRequest;
use OCA\Buildiq\Kernel\Values\BrokeredRepo;
use OCA\Buildiq\Service\AppRepoSerializer;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Commits an app version or a template to its GitHub repository through the broker.
 *
 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
 */
final class AppRepoPusher {
	/**
	 * The shape of a version's Git branch, as GitHubSyncController's REF_PATTERN
	 * (lifecycle-git-branches); `..` is refused separately.
	 */
	private const BRANCH_PATTERN = '/^(?!.*\.\.)[A-Za-z0-9._\/-]{1,255}$/';

	/**
	 * The GitHub calls, each sent through OpenRegister's credential broker.
	 *
	 * @var BrokeredGitApi
	 */
	private readonly BrokeredGitApi $git;

	/**
	 * Creates or reuses the repository and resolves its default branch.
	 *
	 * @var RepoCreator
	 */
	private readonly RepoCreator $repoCreator;

	/**
	 * Constructor.
	 *
	 * @param AppRepoSerializer $serializer Local → repo file map.
	 * @param AppSyncRecords $records The Application and ApplicationVersion reads and stamps.
	 * @param LoggerInterface $logger PSR logger (secret-free diagnostics only).
	 * @param ContainerInterface $container DI container, resolves the OpenRegister broker at call time.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly AppRepoSerializer $serializer,
		private readonly AppSyncRecords $records,
		LoggerInterface $logger,
		ContainerInterface $container,
	) {
		$this->git = new BrokeredGitApi(broker: new CredentialBrokerClient(container: $container), logger: $logger);
		$this->repoCreator = new RepoCreator(git: $this->git);
	}//end __construct()

	/**
	 * Whether OpenRegister's credential broker is installed on this instance.
	 *
	 * The caller checks this before push and publish; without the broker they
	 * answer broker_unavailable and never reach GitHub.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 */
	public function isBrokerAvailable(): bool {
		return $this->git->isAvailable();
	}//end isBrokerAvailable()

	/**
	 * A repo's default branch, through the broker when a credential is given, else `main`.
	 *
	 * @param BrokeredRepo $repo The repo and access.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 */
	public function defaultBranch(BrokeredRepo $repo): string {
		return $this->repoCreator->defaultBranch(repo: $repo);
	}//end defaultBranch()

	/**
	 * Serialize the chosen version and push it through the broker (non-destructive).
	 *
	 * @param array<string,mixed> $application The owner-gated Application object.
	 * @param AppPushRequest $request The version, the broker access and an optional repo to create.
	 *
	 * @return array<string,mixed> `{outcome, ...}` — outcome `ok` carries `commitSha`/`branch`/`repoUrl`.
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 */
	public function push(array $application, AppPushRequest $request): array {
		$version = $this->records->resolveVersion(application: $application, versionSlug: $request->versionSlug);
		if ($version === null) {
			return ['outcome' => 'version_not_found'];
		}

		$files = $this->serializer->serialize(application: $application, version: $version);

		$repo = $this->ensureRepo(application: $application, request: $request);
		if (isset($repo['outcome']) === true) {
			return $repo;
		}

		$push = ['version' => $version, 'repo' => $repo, 'files' => $files, 'access' => $request->access];
		return $this->commitVersion(application: $application, push: $push);
	}//end push()

	/**
	 * Commit a serialized version to its branch of the ensured repo and stamp the application on success.
	 *
	 * @param array<string,mixed> $application The owner-gated Application object.
	 * @param array<string,mixed> $push        `version`, the ensured `repo`, the serialized `files` and the broker `access`.
	 *
	 * @return array<string,mixed> `{outcome, ...}` — outcome `ok` carries `commitSha`/`branch`/`repoUrl`.
	 */
	private function commitVersion(array $application, array $push): array {
		$repo     = $push['repo'];
		$brokered = $this->repoCreator->found(found: $repo, access: $push['access']);
		$branch   = $this->versionBranch(application: $application, version: $push['version'], defaultBranch: $repo['branch']);
		$missing  = $this->ensureBranch(repo: $brokered, branch: $branch, defaultBranch: $repo['branch']);
		if ($missing !== null) {
			return ['outcome' => $missing];
		}

		$result = $this->commitFileMap(commit: new FileCommit(repo: $brokered, branch: $branch, files: $push['files']));
		if ($result['outcome'] === GitHubAppSyncServiceInterface::OUTCOME_OK) {
			$pushed = ['version' => $push['version'], 'repo' => $repo, 'sha' => (string)$result['commitSha']];
			$this->records->stampPushed(application: $application, pushed: $pushed);
		}

		return $result;
	}//end commitVersion()

	/**
	 * Serialize a seeded template and publish it to GitHub as an `buildiq-app`
	 * repo (never-throw). The repo is created (or reused) via the broker, tagged
	 * with the discovery topic, then the template file map is tree-pushed — the
	 * SAME create-repo + topic + Git-Data mechanics `push()` uses, so the result
	 * is installable by AppRepoParser (round-trip).
	 *
	 * @param array<string,mixed> $template The seeded application-template object.
	 * @param BrokeredRepo $repo The org (empty = the credential user's account), repo name
	 *                           (empty = `openbuild-{template-slug}`), visibility and access.
	 *
	 * @return array<string,mixed> `{outcome, ...}` — outcome `ok` carries `repoUrl`/`commitSha`/`branch`.
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 */
	public function publishTemplate(array $template, BrokeredRepo $repo): array {
		$slug = trim((string)($template['slug'] ?? ''));
		if ($slug === '') {
			return ['outcome' => 'template_invalid'];
		}

		$files   = $this->serializer->serializeTemplate(template: $template);
		$created = $this->repoCreator->create(repo: $repo->named(name: self::templateRepoName(repo: $repo, slug: $slug)), reuseExisting: true);
		if (isset($created['outcome']) === true) {
			return $created;
		}

		return $this->commitFileMap(
			commit: new FileCommit(repo: $this->repoCreator->found(found: $created, access: $repo->access), branch: $created['branch'], files: $files)
		);
	}//end publishTemplate()

	/**
	 * The repo name a template is published to: the one asked for, else `openbuild-<slug>`.
	 *
	 * @param BrokeredRepo $repo The org, repo name, visibility and access.
	 * @param string       $slug The template's slug.
	 *
	 * @return string
	 */
	private static function templateRepoName(BrokeredRepo $repo, string $slug): string {
		$name = trim($repo->target->repo);
		if ($name === '') {
			return 'openbuild-' . $slug;
		}

		return $name;
	}//end templateRepoName()

	/**
	 * Resolve the branch head, blob→tree→commit→ref push a file map, and build
	 * the `{outcome, repoUrl, commitSha, branch}` result — the shared publish
	 * mechanics reused by `push()` and `publishTemplate()`.
	 *
	 * @param FileCommit $commit The repository, branch and files.
	 *
	 * @return array<string,mixed> `{outcome}` on failure; `{outcome:ok, repoUrl, commitSha, branch}` on success.
	 */
	private function commitFileMap(FileCommit $commit): array {
		$head = $this->git->resolveHead(repo: $commit->repo, branch: $commit->branch);

		$committed = $this->git->commitTree(commit: $commit, head: $head);
		if ($committed['outcome'] !== GitHubAppSyncServiceInterface::OUTCOME_OK) {
			return $committed;
		}

		return [
			'outcome' => GitHubAppSyncServiceInterface::OUTCOME_OK,
			'repoUrl' => 'https://github.com/' . $commit->repo->target->org . '/' . $commit->repo->target->repo,
			'commitSha' => (string)$committed['commitSha'],
			'branch' => $commit->branch,
		];
	}//end commitFileMap()

	/**
	 * The branch a version pushes to: its own `githubBranch`, or the default
	 * branch for the production version and for a version without one.
	 *
	 * @param array<string,mixed> $application   The Application object.
	 * @param array<string,mixed> $version       The version pushed.
	 * @param string              $defaultBranch The repository's default branch.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/archive/2026-11-24-lifecycle-git-branches/specs/app-version-branches/spec.md#requirement-each-version-pushes-to-its-own-branch-req-bqgb-002
	 */
	private function versionBranch(array $application, array $version, string $defaultBranch): string {
		$branch = trim((string)($version['githubBranch'] ?? ''));
		$isProduction = $this->records->uuidOf(object: $version) === (string)($application['productionVersion'] ?? '');
		if ($branch === '' || $isProduction === true || preg_match(self::BRANCH_PATTERN, $branch) !== 1) {
			return $defaultBranch;
		}

		return $branch;
	}//end versionBranch()

	/**
	 * Make a version branch that does not exist yet from the default branch head.
	 *
	 * @param BrokeredRepo $repo          The repository and access.
	 * @param string       $branch        The version's branch.
	 * @param string       $defaultBranch The repository's default branch.
	 *
	 * @return string|null Null when the branch is there (or is the default branch), else the failure outcome.
	 *
	 * @spec openspec/changes/archive/2026-11-24-lifecycle-git-branches/specs/app-version-branches/spec.md#requirement-each-version-pushes-to-its-own-branch-req-bqgb-002
	 */
	private function ensureBranch(BrokeredRepo $repo, string $branch, string $defaultBranch): ?string {
		if ($branch === $defaultBranch || $this->git->resolveHead(repo: $repo, branch: $branch) !== null) {
			return null;
		}

		$head = $this->git->resolveHead(repo: $repo, branch: $defaultBranch);
		if ($head === null) {
			// An empty repository: the first commit creates the branch itself.
			return null;
		}

		$created = $this->git->json(
			request: [
				'method' => 'POST',
				'path' => $repo->target->repoPath() . '/git/refs',
				'body' => ['ref' => 'refs/heads/' . $branch, 'sha' => $head['commitSha']],
			],
			access: $repo->access
		);
		if ($created['ok'] === false) {
			return $this->git->failureOutcome(result: $created);
		}

		return null;
	}//end ensureBranch()

	/**
	 * Ensure a linked repo exists — create it via the broker when unlinked.
	 *
	 * @param array<string,mixed> $application The Application object.
	 * @param AppPushRequest $request The broker access and an optional repo to create.
	 *
	 * @return array{owner:string,name:string,branch:string}|array{outcome:string}
	 */
	private function ensureRepo(array $application, AppPushRequest $request): array {
		if ($request->newRepo === null) {
			return $this->records->linkedRepo(application: $application);
		}

		$repo = $this->repoCreator->create(
			repo: new BrokeredRepo(target: $request->newRepo, access: $request->access),
			reuseExisting: false
		);
		if (isset($repo['outcome']) === true) {
			return $repo;
		}

		$application['githubRepo'] = ['owner' => $repo['owner'], 'name' => $repo['name']];
		$application['githubDefaultBranch'] = $repo['branch'];
		$this->records->saveApplication(application: $application);

		return $repo;
	}//end ensureRepo()
}//end class
