<?php

/**
 * Buildiq GitHubRepoReader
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

/**
 * Reads files, trees and commits of one GitHub app repository.
 *
 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
 */
class GitHubRepoReader {
	/**
	 * Safe owner/repo pattern (GitHub allows alnum, `-`, `_`, `.`).
	 */
	private const OWNER_REPO_PATTERN = '/^[A-Za-z0-9._-]{1,100}$/';
	/**
	 * Safe ref pattern (branch/tag/sha; no path traversal / spaces).
	 */
	private const REF_PATTERN = '/^[A-Za-z0-9._\/-]{1,255}$/';

	/**
	 * Constructor.
	 *
	 * @param GitHubTransport $transport The GitHub GET, brokered or anonymous.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly GitHubTransport $transport,
	) {
	}//end __construct()
	/**
	 * Resolve the exact commit SHA a ref points at (for pull provenance).
	 *
	 * @param RepoSource $source Owner, repo and ref (branch/tag/sha, pattern-validated), and the optional allowed `github` credential.
	 * @param string|null $actingUserId The session UID (broker identity), or null.
	 *
	 * @return string|null The resolved commit SHA, or null when unresolvable.
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 */
	public function resolveCommitSha(RepoSource $source, ?string $actingUserId): ?string {
		if ($this->validRepo(source: $source) === false || (string)$source->ref === '') {
			return null;
		}

		$path = '/repos/' . rawurlencode($source->owner) . '/' . rawurlencode($source->repo) . '/commits/' . rawurlencode((string)$source->ref);
		$result = $this->transport->get(path: $path, caller: new GitHubCaller(actingUserId: $actingUserId, credentialId: $source->credentialId));
		if ($result['ok'] === false) {
			return null;
		}

		$sha = (string)$this->decodedField(json: $result['body'], key: 'sha');
		if ($sha === '') {
			return null;
		}

		return $sha;
	}//end resolveCommitSha()
	/**
	 * Fetch the repo file map (`path => contents`) AppRepoParser::parse expects:
	 * `openbuild-app.json`, `manifest.json`, and every `schemas/*.json`.
	 *
	 * @param RepoSource $source Owner, repo and ref (pattern-validated), and the optional allowed `github` credential.
	 * @param string|null $actingUserId The session UID (broker identity), or null.
	 *
	 * @return array<string,string> The file map (may be empty when the repo is unreachable).
	 *
	 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
	 */
	public function fetchRepoFiles(RepoSource $source, ?string $actingUserId): array {
		if ($this->validRepo(source: $source) === false) {
			return [];
		}

		$rootPaths = [AppRepoParser::DESCRIPTOR_FILE, AppRepoParser::MANIFEST_FILE];
		$files     = $this->fetchAll(files: self::repoFiles(source: $source, paths: $rootPaths), actingUserId: $actingUserId);
		$schemas   = $this->listSchemaFiles(source: $source, actingUserId: $actingUserId);

		return array_merge($files, $this->fetchAll(files: self::repoFiles(source: $source, paths: $schemas), actingUserId: $actingUserId));
	}//end fetchRepoFiles()
	/**
	 * The repo files at the given paths of one source.
	 *
	 * @param RepoSource        $source The repository.
	 * @param array<int,string> $paths  Repo-relative paths.
	 *
	 * @return array<int,RepoFile>
	 */
	private static function repoFiles(RepoSource $source, array $paths): array {
		return array_map(static fn (string $path): RepoFile => new RepoFile(source: $source, path: $path), $paths);
	}//end repoFiles()
	/**
	 * Fetch each file's contents, keyed by its path; unreadable files are left out.
	 *
	 * @param array<int,RepoFile> $files        The files to fetch, in order.
	 * @param string|null         $actingUserId The session UID (broker identity), or null.
	 *
	 * @return array<string,string>
	 */
	private function fetchAll(array $files, ?string $actingUserId): array {
		$contents = [];
		foreach ($files as $file) {
			$body = $this->fetchFileContents(file: $file, actingUserId: $actingUserId);
			if ($body !== null) {
				$contents[$file->path] = $body;
			}
		}

		return $contents;
	}//end fetchAll()
	/**
	 * Decode a JSON object body; null when it is not valid JSON or not an object.
	 *
	 * @param string $json The response body.
	 *
	 * @return array<string,mixed>|null
	 *
	 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
	 */
	public function decodeObject(string $json): ?array {
		$decoded = json_decode($json, true);
		if (is_array($decoded) === false || array_is_list($decoded) === true) {
			return null;
		}

		return $decoded;
	}//end decodeObject()
	/**
	 * One field of a JSON object body; null when the body is not an object or lacks the field.
	 *
	 * @param string $json The response body.
	 * @param string $key The field to read.
	 *
	 * @return mixed
	 *
	 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
	 */
	public function decodedField(string $json, string $key): mixed {
		return ($this->decodeObject(json: $json) ?? [])[$key] ?? null;
	}//end decodedField()
	/**
	 * GET a repo path through the contents API on the source's ref and decode the JSON body.
	 *
	 * @param RepoFile    $file         The source (owner, repo, ref and credential) and the repo-relative path.
	 * @param string|null $actingUserId The session UID (broker identity), or null.
	 *
	 * @return array<mixed>|null The decoded body, or null when the call failed or the body is not JSON.
	 */
	private function getDecoded(RepoFile $file, ?string $actingUserId): ?array {
		$caller = new GitHubCaller(actingUserId: $actingUserId, credentialId: $file->source->credentialId);
		$result = $this->transport->get(path: self::contentsPath(file: $file), caller: $caller);
		if ($result['ok'] === false) {
			return null;
		}

		$decoded = json_decode($result['body'], true);
		if (is_array($decoded) === false) {
			return null;
		}

		return $decoded;
	}//end getDecoded()
	/**
	 * The contents-API path of a repo file, on the source's ref when it names one.
	 *
	 * @param RepoFile $file The source (owner, repo, ref) and the repo-relative path.
	 *
	 * @return string The API path.
	 */
	private static function contentsPath(RepoFile $file): string {
		$source = $file->source;
		$path   = '/repos/' . rawurlencode($source->owner) . '/' . rawurlencode($source->repo) . '/contents/'
			. implode('/', array_map('rawurlencode', explode('/', $file->path)));
		if ($source->ref !== null && $source->ref !== '') {
			$path .= '?ref=' . rawurlencode($source->ref);
		}

		return $path;
	}//end contentsPath()
	/**
	 * List `schemas/*.json` paths via the contents API directory listing.
	 *
	 * @param RepoSource $source Owner, repo, ref and credential.
	 * @param string|null $actingUserId The session UID (broker identity), or null.
	 *
	 * @return array<int,string> Repo-relative `schemas/<slug>.json` paths.
	 */
	private function listSchemaFiles(RepoSource $source, ?string $actingUserId): array {
		$decoded = $this->getDecoded(file: new RepoFile(source: $source, path: 'schemas'), actingUserId: $actingUserId);
		if ($decoded === null) {
			return [];
		}

		$paths = [];
		foreach ($decoded as $entry) {
			if (is_array($entry) === false) {
				continue;
			}

			$name = (string)($entry['name'] ?? '');
			if ((string)($entry['type'] ?? '') === 'file' && str_ends_with($name, '.json') === true) {
				$paths[] = 'schemas/' . $name;
			}
		}

		return $paths;
	}//end listSchemaFiles()
	/**
	 * Fetch a single file's decoded contents via the GitHub contents API.
	 *
	 * @param RepoFile    $file         The repository (owner, repo, ref, credential) and the repo-relative path.
	 * @param string|null $actingUserId The session UID (broker identity), or null.
	 *
	 * @return string|null The decoded file contents, or null when absent/unreadable.
	 *
	 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
	 */
	public function fetchFileContents(RepoFile $file, ?string $actingUserId): ?string {
		$decoded = $this->getDecoded(file: $file, actingUserId: $actingUserId);
		if ($decoded === null) {
			return null;
		}

		$content = (string)($decoded['content'] ?? '');
		if ((string)($decoded['encoding'] ?? '') === 'base64') {
			return self::decodeBase64(content: $content);
		}

		if ($content === '') {
			return null;
		}

		return $content;
	}//end fetchFileContents()
	/**
	 * Fetch and decode a repo's root descriptor, uncached.
	 *
	 * @param RepoSource  $source       Owner, repo, ref and credential.
	 * @param string|null $actingUserId The session UID (broker identity), or null.
	 *
	 * @return array<string,mixed>|null The parsed descriptor, or null when missing/unparseable.
	 *
	 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
	 */
	public function readDescriptor(RepoSource $source, ?string $actingUserId): ?array {
		$contents = $this->fetchFileContents(
			file: new RepoFile(source: $source, path: AppRepoParser::DESCRIPTOR_FILE),
			actingUserId: $actingUserId
		);
		if ($contents === null) {
			return null;
		}

		return $this->decodeObject(json: $contents);
	}//end readDescriptor()

	/**
	 * Decode base64 file contents as the contents API sends them, line-wrapped.
	 *
	 * @param string $content The encoded contents.
	 *
	 * @return string|null The raw contents, or null when the encoding is invalid.
	 */
	private static function decodeBase64(string $content): ?string {
		$raw = base64_decode(str_replace("\n", '', $content), true);
		if ($raw === false) {
			return null;
		}

		return $raw;
	}//end decodeBase64()
	/**
	 * Validate owner/repo/ref against safe patterns before path interpolation.
	 *
	 * @param RepoSource $source Owner, repo and optional git ref.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
	 */
	public function validRepo(RepoSource $source): bool {
		if (preg_match(self::OWNER_REPO_PATTERN, $source->owner) !== 1 || preg_match(self::OWNER_REPO_PATTERN, $source->repo) !== 1) {
			return false;
		}

		return self::validRef(ref: $source->ref);
	}//end validRepo()
	/**
	 * Whether an optional git ref is absent or matches the safe ref pattern.
	 *
	 * @param string|null $ref Optional git ref.
	 *
	 * @return bool
	 */
	private static function validRef(?string $ref): bool {
		return $ref === null || $ref === '' || preg_match(self::REF_PATTERN, $ref) === 1;
	}//end validRef()
}//end class
