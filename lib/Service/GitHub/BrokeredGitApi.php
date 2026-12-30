<?php

/**
 * Buildiq Brokered Git API
 *
 * The GitHub REST and Git Data API calls of the owner round-trip, every one sent
 * through OpenRegister's credential broker so no token reaches Buildiq: a single
 * JSON call, the branch head, and the blob, tree, commit and ref steps of a push
 * that parents on the head and never forces.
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
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Sends GitHub calls through the credential broker and commits a file map to a branch.
 *
 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
 */
final class BrokeredGitApi {
	/**
	 * Constructor.
	 *
	 * @param CredentialBrokerClient $broker Sends the JSON calls through OpenRegister's credential broker.
	 * @param LoggerInterface $logger PSR logger (secret-free diagnostics only).
	 *
	 * @return void
	 */
	public function __construct(
		private readonly CredentialBrokerClient $broker,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Whether OpenRegister's credential broker is installed on this instance.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 */
	public function isAvailable(): bool {
		return $this->broker->isAvailable();
	}//end isAvailable()

	/**
	 * Resolve the current branch head commit + base tree (null when the branch is empty).
	 *
	 * @param BrokeredRepo $repo The repo and access.
	 * @param string $branch Target branch.
	 *
	 * @return array{commitSha:string,treeSha:string}|null
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 */
	public function resolveHead(BrokeredRepo $repo, string $branch): ?array {
		$base = $repo->target->repoPath();
		$ref = $this->json(
			request: ['method' => 'GET', 'path' => $base . '/git/ref/heads/' . rawurlencode($branch), 'body' => null],
			access: $repo->access
		);
		if ($ref['ok'] === false) {
			return null;
		}

		$commitSha = (string)($ref['data']['object']['sha'] ?? '');
		if ($commitSha === '') {
			return null;
		}

		$commit = $this->json(
			request: ['method' => 'GET', 'path' => $base . '/git/commits/' . rawurlencode($commitSha), 'body' => null],
			access: $repo->access
		);
		$treeSha = (string)($commit['data']['tree']['sha'] ?? '');

		return ['commitSha' => $commitSha, 'treeSha' => $treeSha];
	}//end resolveHead()

	/**
	 * Blob → tree → commit → ref, all broker-routed; parents on the head.
	 *
	 * @param FileCommit $commit The repository, branch and files.
	 * @param array{commitSha:string,treeSha:string}|null $head Current head, or null for an empty branch.
	 *
	 * @return array{outcome:string,commitSha?:string}
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 */
	public function commitTree(FileCommit $commit, ?array $head): array {
		$blobs = $this->createBlobs(commit: $commit);
		if (isset($blobs['outcome']) === true) {
			return $blobs;
		}

		$tree = $this->postTree(commit: $commit, treeBody: $this->treeBody(entries: $blobs['entries'], head: $head));
		if ($tree['ok'] === false) {
			return ['outcome' => $this->failureOutcome(result: $tree)];
		}

		$posted = $this->postCommit(commit: $commit, commitBody: $this->commitBody(treeSha: (string)($tree['data']['sha'] ?? ''), head: $head));
		if ($posted['ok'] === false) {
			return ['outcome' => $this->failureOutcome(result: $posted)];
		}

		$commitSha = (string)($posted['data']['sha'] ?? '');
		$refRequest = $this->moveRefRequest(commit: $commit, commitSha: $commitSha);
		if ($head === null) {
			$refRequest = $this->createRefRequest(commit: $commit, commitSha: $commitSha);
		}

		$refResult = $this->refOutcome(result: $this->json(request: $refRequest, access: $commit->repo->access));
		if ($refResult !== GitHubAppSyncServiceInterface::OUTCOME_OK) {
			return ['outcome' => $refResult];
		}

		return ['outcome' => GitHubAppSyncServiceInterface::OUTCOME_OK, 'commitSha' => $commitSha];
	}//end commitTree()

	/**
	 * Create one blob per file; the first refused or failed blob ends the run.
	 *
	 * @param FileCommit $commit The repository, branch and files.
	 *
	 * @return array{entries:array<int,array<string,string>>}|array{outcome:string}
	 */
	private function createBlobs(FileCommit $commit): array {
		$entries = [];
		foreach ($commit->files as $path => $contents) {
			$blob = $this->json(
				request: [
					'method' => 'POST',
					'path' => $commit->repo->target->repoPath() . '/git/blobs',
					'body' => ['content' => base64_encode($contents), 'encoding' => 'base64'],
				],
				access: $commit->repo->access
			);
			if ($blob['denied'] === true) {
				return ['outcome' => GitHubAppSyncServiceInterface::OUTCOME_BROKER_DENIED];
			}

			if ($blob['ok'] === false) {
				return ['outcome' => GitHubAppSyncServiceInterface::OUTCOME_UNREACHABLE];
			}

			$entries[] = ['path' => $path, 'mode' => '100644', 'type' => 'blob', 'sha' => (string)($blob['data']['sha'] ?? '')];
		}//end foreach

		return ['entries' => $entries];
	}//end createBlobs()

	/**
	 * The tree to post: the blobs, on top of the head's tree when there is one.
	 *
	 * @param array<int,array<string,string>> $entries The blob entries.
	 * @param array{commitSha:string,treeSha:string}|null $head Current head, or null for an empty branch.
	 *
	 * @return array<string,mixed>
	 */
	private function treeBody(array $entries, ?array $head): array {
		$body = ['tree' => $entries];
		if ($head !== null && $head['treeSha'] !== '') {
			$body['base_tree'] = $head['treeSha'];
		}

		return $body;
	}//end treeBody()

	/**
	 * The commit to post: the tree, parented on the head when there is one.
	 *
	 * @param string $treeSha The new tree SHA.
	 * @param array{commitSha:string,treeSha:string}|null $head Current head, or null for an empty branch.
	 *
	 * @return array<string,mixed>
	 */
	private function commitBody(string $treeSha, ?array $head): array {
		$body = ['message' => 'chore: publish from Buildiq', 'tree' => $treeSha];
		if ($head !== null && $head['commitSha'] !== '') {
			$body['parents'] = [$head['commitSha']];
		}

		return $body;
	}//end commitBody()

	/**
	 * Post the new tree.
	 *
	 * @param FileCommit $commit The repository, branch and files.
	 * @param array<string,mixed> $treeBody The tree.
	 *
	 * @return array{ok:bool,denied:bool,status:int,data:array<string,mixed>}
	 */
	private function postTree(FileCommit $commit, array $treeBody): array {
		return $this->json(
			request: ['method' => 'POST', 'path' => $commit->repo->target->repoPath() . '/git/trees', 'body' => $treeBody],
			access: $commit->repo->access
		);
	}//end postTree()

	/**
	 * Post the new commit.
	 *
	 * @param FileCommit $commit The repository, branch and files.
	 * @param array<string,mixed> $commitBody The commit.
	 *
	 * @return array{ok:bool,denied:bool,status:int,data:array<string,mixed>}
	 */
	private function postCommit(FileCommit $commit, array $commitBody): array {
		return $this->json(
			request: ['method' => 'POST', 'path' => $commit->repo->target->repoPath() . '/git/commits', 'body' => $commitBody],
			access: $commit->repo->access
		);
	}//end postCommit()

	/**
	 * The call that advances an existing branch, never by force.
	 *
	 * @param FileCommit $commit The repository, branch and files.
	 * @param string $commitSha The new commit SHA.
	 *
	 * @return array{method:string,path:string,body:array<string,mixed>}
	 */
	private function moveRefRequest(FileCommit $commit, string $commitSha): array {
		return [
			'method' => 'PATCH',
			'path' => $commit->repo->target->repoPath() . '/git/refs/heads/' . rawurlencode($commit->branch),
			'body' => ['sha' => $commitSha, 'force' => false],
		];
	}//end moveRefRequest()

	/**
	 * The call that creates the branch on an empty repository.
	 *
	 * @param FileCommit $commit The repository, branch and files.
	 * @param string $commitSha The new commit SHA.
	 *
	 * @return array{method:string,path:string,body:array<string,mixed>}
	 */
	private function createRefRequest(FileCommit $commit, string $commitSha): array {
		return [
			'method' => 'POST',
			'path' => $commit->repo->target->repoPath() . '/git/refs',
			'body' => ['ref' => 'refs/heads/' . $commit->branch, 'sha' => $commitSha],
		];
	}//end createRefRequest()

	/**
	 * The outcome of a ref call — a non-fast-forward yields push_conflict.
	 *
	 * @param array{ok:bool,denied:bool,status:int,data:array<string,mixed>} $result The broker result.
	 *
	 * @return string An outcome constant (`ok` / `push_conflict` / broker/transport error).
	 */
	private function refOutcome(array $result): string {
		if ($result['ok'] === true) {
			return GitHubAppSyncServiceInterface::OUTCOME_OK;
		}

		if ($result['denied'] === true) {
			return GitHubAppSyncServiceInterface::OUTCOME_BROKER_DENIED;
		}

		// A 422 on a non-force ref advance is a non-fast-forward (moved head).
		if ($result['status'] === 422) {
			return GitHubAppSyncServiceInterface::OUTCOME_PUSH_CONFLICT;
		}

		return GitHubAppSyncServiceInterface::OUTCOME_UNREACHABLE;
	}//end refOutcome()

	/**
	 * Route a single JSON call through the credential broker.
	 *
	 * @param array{method:string,path:string,body:array<string,mixed>|null} $request HTTP method, GitHub-relative path and optional JSON body.
	 * @param BrokerAccess $access The broker credential and its owner.
	 *
	 * @return array{ok:bool,denied:bool,status:int,data:array<string,mixed>}
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) TokenScrubber is a pure text function with no collaborators.
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 */
	public function json(array $request, BrokerAccess $access): array {
		try {
			$response = $this->broker->sendJson(request: $request, access: $access);
		} catch (Throwable $e) {
			// At `debug` this is invisible on any instance running a normal
			// loglevel, which leaves an operator with a bare 502 and nothing to
			// go on. The exception message is the whole diagnosis; log it.
			$this->logger->warning(
				'Buildiq GitHub sync: broker call failed for ' . self::callOf(request: $request)
				. ' — ' . get_class($e) . ': ' . TokenScrubber::scrub(message: $e->getMessage())
			);
			return ['ok' => false, 'denied' => true, 'status' => 0, 'data' => []];
		}//end try

		return $this->answerOf(request: $request, response: $response);
	}//end json()

	/**
	 * A broker response as json() returns it; a non-2xx status is logged with GitHub's own message.
	 *
	 * @param array{method:string,path:string,body:array<string,mixed>|null} $request  The call that was sent.
	 * @param array<string,mixed>                                            $response The broker's `status` and raw `body`.
	 *
	 * @return array{ok:bool,denied:bool,status:int,data:array<string,mixed>}
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) TokenScrubber is a pure text function with no collaborators.
	 */
	private function answerOf(array $request, array $response): array {
		$status = (int)($response['status'] ?? 0);
		$isOk   = ($status >= 200 && $status < 300);
		if ($isOk === false) {
			// GitHub's own message is precise and actionable ("Resource not
			// accessible by personal access token", "Not Found", a rate-limit
			// notice); discarding it and reporting only `github_unreachable`
			// sends the reader at the network instead of the real cause.
			$this->logger->warning(
				'Buildiq GitHub sync: ' . self::callOf(request: $request) . ' returned ' . $status
				. ' — ' . substr(TokenScrubber::scrub(message: (string)($response['body'] ?? '')), 0, 300)
			);
		}

		return ['ok' => $isOk, 'denied' => false, 'status' => $status, 'data' => self::bodyOf(response: $response)];
	}//end answerOf()

	/**
	 * A call's method and path, for a log line.
	 *
	 * @param array{method:string,path:string,body:array<string,mixed>|null} $request The call.
	 *
	 * @return string
	 */
	private static function callOf(array $request): string {
		return (string)$request['method'] . ' ' . (string)$request['path'];
	}//end callOf()

	/**
	 * A broker response's body decoded as a JSON object, or [] when it is none.
	 *
	 * @param array<string,mixed> $response The broker's response.
	 *
	 * @return array<string,mixed>
	 */
	private static function bodyOf(array $response): array {
		$decoded = json_decode((string)($response['body'] ?? ''), true);
		if (is_array($decoded) === false) {
			return [];
		}

		return $decoded;
	}//end bodyOf()

	/**
	 * Map a failed broker result to the right generic outcome (denied vs transport).
	 *
	 * @param array{ok:bool,denied:bool,status:int,data:array<string,mixed>} $result The broker result.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 */
	public function failureOutcome(array $result): string {
		if ($result['denied'] === true) {
			return GitHubAppSyncServiceInterface::OUTCOME_BROKER_DENIED;
		}

		// A 403 from GitHub is a permissions answer, not a transport failure.
		// The common case is a token without the `workflow` permission: the
		// generated scaffold ships `.github/workflows/*`, and GitHub refuses the
		// whole tree with "Resource not accessible by personal access token".
		// Reporting that as "unreachable" is what makes it hard to diagnose.
		if ($result['status'] === 403) {
			return GitHubAppSyncServiceInterface::OUTCOME_FORBIDDEN;
		}

		return GitHubAppSyncServiceInterface::OUTCOME_UNREACHABLE;
	}//end failureOutcome()
}//end class
