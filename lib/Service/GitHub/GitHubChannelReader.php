<?php

/**
 * Buildiq GitHubChannelReader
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
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service\GitHub;

use OCA\Buildiq\Kernel\Values\GitHubCaller;
use OCA\Buildiq\Kernel\Values\RepoFile;
use OCA\Buildiq\Kernel\Values\RepoSource;
use OCA\Buildiq\Service\AppRepoParser;
use Psr\Log\LoggerInterface;

/**
 * Reads the app-repo-format-v2 channel files of a GitHub app repository.
 *
 * @spec openspec/changes/archive/2026-10-07-app-repo-format-v2/specs/github-app-repo-format/spec.md#requirement-a-published-repository-carries-the-app-s-whole-configuration
 */
class GitHubChannelReader {
	/**
	 * Maximum app-repo-format-v2 channel blobs fetched for one install.
	 *
	 * Sized above a real v2 artefact — buildiq-hydra carries 94 skills across
	 * ~750 blobs — while still bounding a hostile repository's ability to turn
	 * one install into an unbounded fan-out of contents-API calls. Truncation is
	 * logged, never silent.
	 *
	 * @var int
	 */
	private const MAX_CHANNEL_FILES = 2048;
	/**
	 * The tree prefixes the channel fetch downloads, one per channel the parser reads.
	 *
	 * App-repo-format-flow-agent-export: AppRepoParser::parseChannels() read the flows
	 * and agents channels before this allowlist named them, the exact "parser can read
	 * it, fetch never downloaded it" defect fetchChannelFiles() warns about. Confirmed
	 * live: a repo publishing flows/<uuid>.json and agents/<uuid>.json pulled back with
	 * both channels declared 0 until these two entries were added.
	 *
	 * @var array<int,string>
	 */
	private const CHANNEL_PREFIXES = [
		AppRepoParser::DATA_REGISTERS_PREFIX,
		AppRepoParser::CONNECTORS_PREFIX,
		AppRepoParser::AUTOMATIONS_PREFIX,
		AppRepoParser::SKILLS_PREFIX,
		AppRepoParser::FLOWS_PREFIX,
		AppRepoParser::AGENTS_PREFIX,
	];

	/**
	 * Constructor.
	 *
	 * @param GitHubTransport $transport The GitHub GET, brokered or anonymous.
	 * @param GitHubRepoReader $reader Reads one file of the repository.
	 * @param LoggerInterface $logger PSR logger (secret-free diagnostics only).
	 *
	 * @return void
	 */
	public function __construct(
		private readonly GitHubTransport $transport,
		private readonly GitHubRepoReader $reader,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()
	/**
	 * Fetch every blob under the app-repo-format-v2 channel prefixes.
	 *
	 * Uses ONE recursive tree call rather than a contents-API walk per directory:
	 * a v2 repo can carry hundreds of entries (94 skills is ~750 blobs), and a
	 * per-directory listing would multiply the round trips before a single file
	 * is read.
	 *
	 * Bounded, and truncation is logged rather than silent — an install that
	 * quietly drops half an app is the failure this format exists to prevent.
	 *
	 * @param RepoSource $source Owner, repo, ref and credential.
	 * @param string|null $actingUserId The session UID, or null.
	 *
	 * @return array<string,string> The `path => contents` map for the v2 channels.
	 *
	 * @spec openspec/changes/archive/2026-10-07-app-repo-format-v2/specs/github-app-repo-format/spec.md#requirement-a-published-repository-carries-the-app-s-whole-configuration
	 */
	public function fetchChannelFiles(RepoSource $source, ?string $actingUserId): array {
		$files = [];
		$truncated = false;

		foreach ($this->fetchTreeEntries(source: $source, actingUserId: $actingUserId) as $entry) {
			if ($this->isChannelBlob(entry: $entry) === false) {
				continue;
			}

			if (count($files) >= self::MAX_CHANNEL_FILES) {
				$truncated = true;
				continue;
			}

			$path = (string)$entry['path'];
			$contents = $this->reader->fetchFileContents(file: new RepoFile(source: $source, path: $path), actingUserId: $actingUserId);
			if ($contents !== null) {
				$files[$path] = $contents;
			}
		}//end foreach

		if ($truncated === true) {
			$this->logger->warning(
				'Buildiq: v2 channel fetch truncated — the installed app will be INCOMPLETE.',
				['owner' => $source->owner, 'repo' => $source->repo, 'limit' => self::MAX_CHANNEL_FILES]
			);
		}

		return $files;
	}//end fetchChannelFiles()
	/**
	 * The entries of the repo's recursive tree.
	 *
	 * @param RepoSource $source Owner, repo, ref and credential.
	 * @param string|null $actingUserId The session UID, or null.
	 *
	 * @return array<mixed> The tree entries; empty when the tree cannot be read.
	 */
	private function fetchTreeEntries(RepoSource $source, ?string $actingUserId): array {
		$treeRef = ($source->ref ?? '');
		if ($treeRef === '') {
			$treeRef = 'HEAD';
		}

		$result = $this->transport->get(
			path: '/repos/' . rawurlencode($source->owner) . '/' . rawurlencode($source->repo)
				. '/git/trees/' . rawurlencode($treeRef) . '?recursive=1',
			caller: new GitHubCaller(actingUserId: $actingUserId, credentialId: $source->credentialId)
		);
		if ($result['ok'] === false) {
			return [];
		}

		$tree = $this->reader->decodedField(json: $result['body'], key: 'tree');
		if (is_array($tree) === false) {
			return [];
		}

		return $tree;
	}//end fetchTreeEntries()
	/**
	 * Whether a tree entry is a blob under one of the channel prefixes.
	 *
	 * @param mixed $entry The tree entry.
	 *
	 * @return bool
	 */
	private function isChannelBlob(mixed $entry): bool {
		if (is_array($entry) === false || (string)($entry['type'] ?? '') !== 'blob') {
			return false;
		}

		$path = (string)($entry['path'] ?? '');
		if ($path === '' || str_contains($path, '..') === true) {
			return false;
		}

		foreach (self::CHANNEL_PREFIXES as $prefix) {
			if (str_starts_with($path, $prefix) === true) {
				return true;
			}
		}

		return false;
	}//end isChannelBlob()
}//end class
