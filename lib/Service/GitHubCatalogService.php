<?php

/**
 * Buildiq GitHubCatalogService
 *
 * Server-side GitHub source for the shop (github-shop-catalogue). Searches GitHub
 * for Buildiq apps by the `topic:buildiq-app` discovery topic, fetches each
 * hit's root `openbuild-app.json` descriptor for a card, and — on install —
 * fetches the whole repo file map for github-app-repo-format's AppRepoParser.
 *
 * SSRF-safe by construction (design.md Decision 2/9): every outbound host is the
 * compile-time constant `api.github.com` — there is NO admin-configurable URL —
 * and `owner`/`repo`/`ref` are pattern-validated before path interpolation.
 * Browsing is anonymous-first (usable with no credential); when the acting user
 * supplies an allowed broker `github` credential the call is transparently
 * upgraded through OpenRegister's CredentialBrokerService so the token stays
 * broker-side and NEVER enters Buildiq. The broker is resolved lazily
 * (`class_exists` + the injected container, mirroring RemoteTemplateStoreService)
 * so a missing/older OpenRegister falls back to anonymous cleanly. Results + descriptors
 * are cached short-TTL against the tight anonymous rate limit; the raw GitHub body
 * and any token are never returned or logged.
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
 *
 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Kernel\Contracts\GitHubCatalogServiceInterface;
use OCA\Buildiq\Kernel\Values\GitHubCaller;
use OCA\Buildiq\Kernel\Values\RepoFile;
use OCA\Buildiq\Kernel\Values\RepoSource;
use OCA\Buildiq\Service\GitHub\ShortLivedCache;
use OCP\Http\Client\IClientService;
use OCP\ICacheFactory;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Fixed-host, SSRF-safe GitHub catalogue source with optional broker upgrade.
 *
 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
 */
class GitHubCatalogService implements GitHubCatalogServiceInterface {
	/**
	 * The fixed GitHub API host — compile-time constant, no SSRF surface.
	 */
	private const API_BASE = 'https://api.github.com';

	/**
	 * The discovery topics a conforming app repo may carry, canonical first.
	 *
	 * A GitHub topic lives on repositories we do not own, so it only moves when
	 * THOSE repos re-tag. The app-id rename (openbuild -> buildiq, #334) moved
	 * this constant to `buildiq-app` while every published app repo still
	 * carried `openbuild-app`, so the store searched for a topic nothing
	 * answered to, got a legitimately empty result set, and rendered "no apps
	 * match your search". Measured 2026-08-24: `topic:buildiq-app` matched 0
	 * repositories, `topic:openbuild-app` matched 5.
	 *
	 * Both are accepted while the rename is in flight. Drop the legacy entry
	 * once every published app repo carries the canonical topic; until then,
	 * removing it empties the store.
	 */
	private const DISCOVERY_TOPICS = [
		'topic:buildiq-app',
		'topic:openbuild-app',
	];

	/**
	 * The credential-broker service FQCN (resolved lazily; may be absent).
	 */
	private const BROKER_CLASS = 'OCA\\OpenRegister\\Service\\Credential\\CredentialBrokerService';

	/**
	 * The broker `appId` Buildiq identifies itself with.
	 */
	private const APP_ID = 'buildiq';

	/**
	 * Cache namespace for search results + descriptors.
	 */
	private const CACHE_NS = 'buildiq_github_catalog';

	/**
	 * Search-result cache TTL (seconds).
	 */
	private const SEARCH_TTL = 60;

	/**
	 * Descriptor cache TTL (seconds).
	 */
	private const DESCRIPTOR_TTL = 300;

	/**
	 * Connect + request timeout (seconds) for every anonymous call.
	 */
	private const TIMEOUT = 10;

	/**
	 * Maximum number of search hits turned into cards (per-hit descriptor cost).
	 */
	private const MAX_HITS = 30;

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
	 * Safe owner/repo pattern (GitHub allows alnum, `-`, `_`, `.`).
	 */
	private const OWNER_REPO_PATTERN = '/^[A-Za-z0-9._-]{1,100}$/';

	/**
	 * Safe ref pattern (branch/tag/sha; no path traversal / spaces).
	 */
	private const REF_PATTERN = '/^[A-Za-z0-9._\/-]{1,255}$/';

	/**
	 * Outcome: the request succeeded.
	 */
	public const OUTCOME_OK = 'ok';

	/**
	 * Outcome: GitHub rate-limited and no cached result was available.
	 */
	public const OUTCOME_RATE_LIMITED = 'github_rate_limited';

	/**
	 * Search results, kept for {@see SEARCH_TTL} seconds.
	 *
	 * @var ShortLivedCache
	 */
	private readonly ShortLivedCache $searchCache;

	/**
	 * Repository descriptors, kept for {@see DESCRIPTOR_TTL} seconds.
	 *
	 * @var ShortLivedCache
	 */
	private readonly ShortLivedCache $descriptorCache;

	/**
	 * Constructor.
	 *
	 * @param IClientService $clientService NC HTTP client factory (anonymous calls).
	 * @param ICacheFactory $cacheFactory NC cache factory (short-TTL server cache).
	 * @param LoggerInterface $logger PSR logger (secret-free diagnostics only).
	 * @param ContainerInterface $container DI container, resolves the OpenRegister
	 *                                      broker at call time (never the global server).
	 *
	 * @return void
	 */
	public function __construct(
		private readonly IClientService $clientService,
		ICacheFactory $cacheFactory,
		private readonly LoggerInterface $logger,
		private readonly ContainerInterface $container,
	) {
		$cache = null;
		if ($cacheFactory->isAvailable() === true) {
			$cache = $cacheFactory->createDistributed(self::CACHE_NS);
		}

		$this->searchCache = new ShortLivedCache(cache: $cache, ttl: self::SEARCH_TTL);
		$this->descriptorCache = new ShortLivedCache(cache: $cache, ttl: self::DESCRIPTOR_TTL);
	}//end __construct()

	/**
	 * Whether the OpenRegister credential broker is present on this instance.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
	 */
	public function isBrokerAvailable(): bool {
		return class_exists(self::BROKER_CLASS) === true;
	}//end isBrokerAvailable()

	/**
	 * Search GitHub for `topic:buildiq-app` repos and build installable cards.
	 *
	 * @param string|null $query Optional free-text term appended to the topic query.
	 * @param string|null $actingUserId The session UID (broker owner-guard identity), or null.
	 * @param string|null $credentialId Optional allowed `github` credential to upgrade the call.
	 *
	 * @return array{outcome:string,cards:array<int,array<string,mixed>>,brokerUsed:bool,rateLimited:bool}
	 *
	 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
	 */
	#[\Override]
	public function search(?string $query, ?string $actingUserId, ?string $credentialId = null): array {
		$term = trim((string)$query);
		$normalise = strtolower($term);
		$cacheKey = 'search:' . md5($normalise . '|' . ((string)$credentialId));

		$cached = $this->searchCache->get(key: $cacheKey);
		if (is_array($cached) === true) {
			return $cached;
		}

		$caller = new GitHubCaller(actingUserId: $actingUserId, credentialId: $credentialId);
		$hits   = $this->collectTopicHits(term: $term, caller: $caller);

		if ($hits['anyOk'] === false) {
			// Every accepted topic failed to answer. Nothing was measured, so
			// this is not an empty catalogue. Returning here also skips the
			// cache write below, so one bad round is not served to every later
			// caller for the whole TTL.
			return self::failedSearch(hits: $hits);
		}

		$payload = [
			'outcome' => self::OUTCOME_OK,
			'cards' => $this->buildCards(items: $hits['items'], caller: $caller),
			'brokerUsed' => $hits['brokerUsed'],
			// At least one topic answered, so the catalogue is real. If another
			// topic was rate-limited the set may be incomplete, and saying so is
			// more honest than reporting a clean result.
			'rateLimited' => $hits['rateLimited'],
		];
		$this->searchCache->set(key: $cacheKey, value: $payload);

		return $payload;
	}//end search()

	/**
	 * The answer to a search in which no topic answered: unreachable, or rate-limited when that was why.
	 *
	 * @param array<string, mixed> $hits The collected topic hits, with `brokerUsed` and `rateLimited`.
	 *
	 * @return array<string, mixed> The `{outcome, cards, brokerUsed, rateLimited}` answer, with no cards.
	 */
	private static function failedSearch(array $hits): array {
		$failure = self::OUTCOME_UNREACHABLE;
		if ($hits['rateLimited'] === true) {
			$failure = self::OUTCOME_RATE_LIMITED;
		}

		return [
			'outcome' => $failure,
			'cards' => [],
			'brokerUsed' => $hits['brokerUsed'],
			'rateLimited' => $hits['rateLimited'],
		];
	}//end failedSearch()

	/**
	 * Query every accepted discovery topic and merge the hits.
	 *
	 * GitHub's repository search does NOT support OR on qualifiers ("logical
	 * operators only apply to text, not to qualifiers"), so each accepted topic
	 * needs its own request. Results are merged and de-duplicated by full_name
	 * before any card is built.
	 *
	 * @param string       $term   The user's search text, already trimmed.
	 * @param GitHubCaller $caller Who is asking, and the advisory github credential, if any.
	 *
	 * @return array{items: array<int, array>, anyOk: bool, brokerUsed: bool, rateLimited: bool}
	 */
	private function collectTopicHits(string $term, GitHubCaller $caller): array {
		$items = [];
		$seen = [];
		$brokerUsed = false;
		$anyOk = false;
		$rateLimited = false;

		foreach (self::DISCOVERY_TOPICS as $topic) {
			$page = $this->fetchTopic(query: trim($topic . ' ' . $term), caller: $caller);

			$brokerUsed = ($brokerUsed || $page['brokerUsed']);
			if ($page['rateLimited'] === true) {
				$rateLimited = true;
			}

			if ($page['ok'] === false) {
				continue;
			}

			$anyOk = true;
			$items = array_merge($items, $this->unseenHits(hits: $page['items'], seen: $seen));
		}

		return [
			'items' => $items,
			'anyOk' => $anyOk,
			'brokerUsed' => $brokerUsed,
			'rateLimited' => $rateLimited,
		];
	}//end collectTopicHits()

	/**
	 * The hits of one topic page not seen on an earlier page, keyed by lower-cased full_name.
	 *
	 * @param array<int, array<string, mixed>> $hits The page's items.
	 * @param array<string, bool>              $seen Full names already taken; updated in place.
	 *
	 * @return array<int, array<string, mixed>> The new hits, in page order.
	 */
	private function unseenHits(array $hits, array &$seen): array {
		$fresh = [];
		foreach ($hits as $item) {
			$key = strtolower((string)($item['full_name'] ?? ''));
			if ($key === '' || isset($seen[$key]) === true) {
				continue;
			}

			$seen[$key] = true;
			$fresh[] = $item;
		}

		return $fresh;
	}//end unseenHits()

	/**
	 * Run one topic's repository search and return its usable items.
	 *
	 * @param string       $query  The GitHub search text: the discovery topic, then the user's trimmed search text.
	 * @param GitHubCaller $caller Who is asking, and the advisory github credential, if any.
	 *
	 * @return array{ok: bool, items: array<int, array>, brokerUsed: bool, rateLimited: bool}
	 *
	 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
	 */
	public function fetchTopic(string $query, GitHubCaller $caller): array {
		$path = '/search/repositories?q=' . rawurlencode($query) . '&per_page=' . self::MAX_HITS;

		$result = $this->get(path: $path, caller: $caller);
		$failed = [
			'ok' => false,
			'items' => [],
			'brokerUsed' => $result['brokerUsed'],
			'rateLimited' => $result['rateLimited'],
		];

		if ($result['ok'] === false) {
			return $failed;
		}

		$items = self::searchItems(body: $result['body']);
		if ($items === null) {
			return $failed;
		}

		return [
			'ok' => true,
			'items' => $items,
			'brokerUsed' => $result['brokerUsed'],
			'rateLimited' => $result['rateLimited'],
		];
	}//end fetchTopic()

	/**
	 * The repository entries of a search response body, or null when the body is not the search shape.
	 *
	 * A 200 whose body is not the documented search shape means GitHub
	 * never actually answered this query: a proxy error page, a
	 * truncated response, an HTML interstitial. Counting it as an empty
	 * success would make the UI say "no apps match your search", telling
	 * the user their query found nothing when in fact the lookup failed.
	 * A lookup failure must not wear the words of a judgement, so this
	 * query counts as failed.
	 *
	 * @param string $body The response body.
	 *
	 * @return array<int, array<mixed>>|null The entries that are objects, or null.
	 */
	private static function searchItems(string $body): ?array {
		$decoded = json_decode($body, true);
		if (is_array($decoded) === false || is_array($decoded['items'] ?? null) === false) {
			return null;
		}

		// Shape-check here so the caller's merge loop can trust every entry.
		return array_values(
			array_filter(
				$decoded['items'],
				static fn ($item): bool => is_array($item)
			)
		);
	}//end searchItems()

	/**
	 * Build the installable cards for the merged hits.
	 *
	 * Every entry was already shape-checked while merging the per-topic
	 * responses, so no is_array() guard is needed here.
	 *
	 * @param array<int, array> $items  The merged, de-duplicated hits.
	 * @param GitHubCaller      $caller Who is asking, and the advisory github credential, if any.
	 *
	 * @return array<int, array> The cards, skipping any that would not build.
	 */
	private function buildCards(array $items, GitHubCaller $caller): array {
		$cards = [];
		foreach (array_slice($items, 0, self::MAX_HITS) as $item) {
			$card = $this->buildCard(item: $item, caller: $caller);
			if ($card !== null) {
				$cards[] = $card;
			}
		}

		return $cards;
	}//end buildCards()

	/**
	 * Fetch + decode a repo's root `openbuild-app.json` descriptor.
	 *
	 * @param RepoSource $source Owner, repo and ref (pattern-validated), and the optional allowed `github` credential.
	 * @param string|null $actingUserId The session UID (broker identity), or null.
	 *
	 * @return array<string,mixed>|null The parsed descriptor, or null when missing/unparseable.
	 *
	 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
	 */
	public function fetchDescriptor(RepoSource $source, ?string $actingUserId): ?array {
		if ($this->validRepo(owner: $source->owner, repo: $source->repo, ref: $source->ref) === false) {
			return null;
		}

		$cacheKey = 'descriptor:' . $source->owner . '/' . $source->repo . '@' . ((string)$source->ref) . '|' . ((string)$source->credentialId);
		$cached = $this->descriptorCache->get(key: $cacheKey);
		if (is_array($cached) === true) {
			return $cached;
		}

		$contents = $this->fetchFileContents(file: new RepoFile(source: $source, path: AppRepoParser::DESCRIPTOR_FILE), actingUserId: $actingUserId);
		if ($contents === null) {
			return null;
		}

		$decoded = $this->decodeObject(json: $contents);
		if ($decoded === null) {
			return null;
		}

		$this->descriptorCache->set(key: $cacheKey, value: $decoded);

		return $decoded;
	}//end fetchDescriptor()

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
		$ref = (string)$source->ref;
		if ($this->validRepo(owner: $source->owner, repo: $source->repo, ref: $ref) === false || $ref === '') {
			return null;
		}

		$path = '/repos/' . rawurlencode($source->owner) . '/' . rawurlencode($source->repo) . '/commits/' . rawurlencode($ref);
		$result = $this->get(path: $path, caller: new GitHubCaller(actingUserId: $actingUserId, credentialId: $source->credentialId));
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
	#[\Override]
	public function fetchRepoFiles(RepoSource $source, ?string $actingUserId): array {
		if ($this->validRepo(owner: $source->owner, repo: $source->repo, ref: $source->ref) === false) {
			return [];
		}

		$files = [];
		foreach ([AppRepoParser::DESCRIPTOR_FILE, AppRepoParser::MANIFEST_FILE] as $rootFile) {
			$contents = $this->fetchFileContents(file: new RepoFile(source: $source, path: $rootFile), actingUserId: $actingUserId);
			if ($contents !== null) {
				$files[$rootFile] = $contents;
			}
		}

		foreach ($this->listSchemaFiles(source: $source, actingUserId: $actingUserId) as $schemaPath) {
			$contents = $this->fetchFileContents(file: new RepoFile(source: $source, path: $schemaPath), actingUserId: $actingUserId);
			if ($contents !== null) {
				$files[$schemaPath] = $contents;
			}
		}

		// The app-repo-format-v2 channels. Without this the parser — which DOES know
		// how to read them — is handed a v1 file set, so every channel comes back
		// empty and a v2 repo installs as if it carried nothing but a manifest.
		// Verified against the real published artefacts: buildiq-spectr fetched
		// 2 files and parsed with 0 data-registers and 0 connectors, despite the
		// repository holding 46 blobs.
		return array_merge($files, $this->fetchChannelFiles(source: $source, actingUserId: $actingUserId));
	}//end fetchRepoFiles()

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
	private function fetchChannelFiles(RepoSource $source, ?string $actingUserId): array {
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
			$contents = $this->fetchFileContents(file: new RepoFile(source: $source, path: $path), actingUserId: $actingUserId);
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
	 * Decode a JSON object body; null when it is not valid JSON or not an object.
	 *
	 * @param string $json The response body.
	 *
	 * @return array<string,mixed>|null
	 */
	private function decodeObject(string $json): ?array {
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
	 */
	private function decodedField(string $json, string $key): mixed {
		return ($this->decodeObject(json: $json) ?? [])[$key] ?? null;
	}//end decodedField()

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

		$result = $this->get(
			path: '/repos/' . rawurlencode($source->owner) . '/' . rawurlencode($source->repo)
				. '/git/trees/' . rawurlencode($treeRef) . '?recursive=1',
			caller: new GitHubCaller(actingUserId: $actingUserId, credentialId: $source->credentialId)
		);
		if ($result['ok'] === false) {
			return [];
		}

		$tree = $this->decodedField(json: $result['body'], key: 'tree');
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

	/**
	 * Build a card from a search hit's descriptor (non-installable when the
	 * descriptor is missing/unparseable — the hit is surfaced, never dropped).
	 *
	 * @param array<string,mixed> $item A GitHub search-result item.
	 * @param GitHubCaller $caller The session user (broker identity) and the optional allowed `github` credential.
	 *
	 * @return array<string,mixed>|null The card, or null when the item lacks an owner/name.
	 */
	private function buildCard(array $item, GitHubCaller $caller): ?array {
		$coordinates = $this->repoCoordinates(item: $item);
		if ($coordinates === null) {
			return null;
		}

		[$owner, $repo] = $coordinates;
		$card = [
			'owner' => $owner,
			'repo' => $repo,
			'stars' => (int)($item['stargazers_count'] ?? 0),
		];
		$descriptor = $this->fetchDescriptor(
			source: new RepoSource(owner: $owner, repo: $repo, ref: null, credentialId: $caller->credentialId),
			actingUserId: $caller->actingUserId
		);

		if ($descriptor === null) {
			return $card + [
				'installable' => false,
				'unparseable' => true,
			];
		}

		return $card + $this->descriptorFields(descriptor: $descriptor, repo: $repo);
	}//end buildCard()

	/**
	 * The owner and repository a search hit names, read from its `owner` and
	 * `name`, else from `full_name`.
	 *
	 * @param array<string,mixed> $item A GitHub search-result item.
	 *
	 * @return array{0: string, 1: string}|null Owner and repository, or null when either is missing.
	 */
	private function repoCoordinates(array $item): ?array {
		$nameParts = explode('/', (string)($item['full_name'] ?? ''));
		$owner = (string)($item['owner']['login'] ?? '');
		if ($owner === '') {
			$owner = (string)($nameParts[0] ?? '');
		}

		$repo = (string)($item['name'] ?? '');
		if ($repo === '') {
			$repo = (string)($nameParts[1] ?? '');
		}

		if ($owner === '' || $repo === '') {
			return null;
		}

		return [$owner, $repo];
	}//end repoCoordinates()

	/**
	 * The card fields of an installable hit, read from its descriptor.
	 *
	 * @param array<string,mixed> $descriptor The parsed descriptor.
	 * @param string $repo The repository name, the name fallback.
	 *
	 * @return array<string,mixed>
	 */
	private function descriptorFields(array $descriptor, string $repo): array {
		$credentials = [];
		if (is_array($descriptor['credentials'] ?? null) === true) {
			$credentials = $descriptor['credentials'];
		}

		return [
			'installable' => true,
			'unparseable' => false,
			'slug' => (string)($descriptor['slug'] ?? ''),
			'name' => (string)($descriptor['name'] ?? $repo),
			'description' => (string)($descriptor['description'] ?? ''),
			'category' => (string)($descriptor['category'] ?? ''),
			'appType' => (string)($descriptor['appType'] ?? ''),
			'version' => (string)($descriptor['version'] ?? ''),
			'credentials' => $credentials,
		];
	}//end descriptorFields()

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
		$result = $this->get(path: self::contentsPath(file: $file), caller: $caller);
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
		$encoding = (string)($decoded['encoding'] ?? '');
		if ($encoding === 'base64') {
			$raw = base64_decode(str_replace("\n", '', $content), true);
			if ($raw === false) {
				return null;
			}

			return $raw;
		}

		if ($content === '') {
			return null;
		}

		return $content;
	}//end fetchFileContents()

	/**
	 * Perform a GET — via the broker when a credential is supplied and the broker
	 * admits the call, else anonymously (feature-detect + fall back).
	 *
	 * @param string $path The GitHub-relative path (starts with `/`).
	 * @param GitHubCaller $caller The session user and the optional allowed `github` credential.
	 *
	 * @return array{ok:bool,status:int,body:string,rateLimited:bool,brokerUsed:bool}
	 */
	private function get(string $path, GitHubCaller $caller): array {
		if ($caller->credentialId !== null && $caller->credentialId !== '' && $this->isBrokerAvailable() === true) {
			$brokered = $this->brokerGet(path: $path, caller: $caller);
			if ($brokered !== null) {
				return $brokered;
			}

			// Broker denied / rules missing — fall through to anonymous.
		}

		return $this->anonymousGet(path: $path);
	}//end get()

	/**
	 * Route a GET through the OpenRegister credential broker.
	 *
	 * @param string $path The GitHub-relative path.
	 * @param GitHubCaller $caller The session user (broker owner guard) and the `github` credential.
	 *
	 * @return array{ok:bool,status:int,body:string,rateLimited:bool,brokerUsed:bool}|null Null when the broker
	 *                                                                                     denies the call (caller falls back to anonymous).
	 */
	private function brokerGet(string $path, GitHubCaller $caller): ?array {
		try {
			$broker = $this->container->get(self::BROKER_CLASS);
			$response = $broker->request(
				(string)$caller->credentialId,
				self::APP_ID,
				'GET',
				$path,
				['Accept' => 'application/vnd.github+json'],
				null,
				$caller->actingUserId
			);
		} catch (Throwable $e) {
			$this->logger->debug('Buildiq GitHub catalog: broker call not admitted, falling back to anonymous.');
			return null;
		}

		$status = (int)($response['status'] ?? 0);
		$body = (string)($response['body'] ?? '');

		return [
			'ok' => ($status >= 200 && $status < 300),
			'status' => $status,
			'body' => $body,
			'rateLimited' => ($status === 403 || $status === 429),
			'brokerUsed' => true,
		];
	}//end brokerGet()

	/**
	 * Perform an anonymous GET against the fixed GitHub host.
	 *
	 * @param string $path The GitHub-relative path.
	 *
	 * @return array{ok:bool,status:int,body:string,rateLimited:bool,brokerUsed:bool}
	 */
	private function anonymousGet(string $path): array {
		try {
			$response = $this->clientService->newClient()->get(
				self::API_BASE . $path,
				[
					'timeout' => self::TIMEOUT,
					'connect_timeout' => self::TIMEOUT,
					'headers' => [
						'Accept' => 'application/vnd.github+json',
						'User-Agent' => 'Buildiq-Shop',
					],
				]
			);
		} catch (Throwable $e) {
			$rateLimited = (str_contains($e->getMessage(), '403') === true || str_contains($e->getMessage(), '429') === true);
			return ['ok' => false, 'status' => 0, 'body' => '', 'rateLimited' => $rateLimited, 'brokerUsed' => false];
		}

		$status = $response->getStatusCode();

		return [
			'ok' => ($status >= 200 && $status < 300),
			'status' => $status,
			'body' => (string)$response->getBody(),
			'rateLimited' => ($status === 403 || $status === 429),
			'brokerUsed' => false,
		];
	}//end anonymousGet()

	/**
	 * Validate owner/repo/ref against safe patterns before path interpolation.
	 *
	 * @param string $owner The repo owner.
	 * @param string $repo The repo name.
	 * @param string|null $ref Optional git ref.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
	 */
	public function validRepo(string $owner, string $repo, ?string $ref): bool {
		if (preg_match(self::OWNER_REPO_PATTERN, $owner) !== 1 || preg_match(self::OWNER_REPO_PATTERN, $repo) !== 1) {
			return false;
		}

		if ($ref !== null && $ref !== '' && preg_match(self::REF_PATTERN, $ref) !== 1) {
			return false;
		}

		return true;
	}//end validRepo()
}//end class
