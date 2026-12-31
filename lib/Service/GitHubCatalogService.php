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
use OCA\Buildiq\Service\GitHub\GitHubChannelReader;
use OCA\Buildiq\Service\GitHub\GitHubRepoReader;
use OCA\Buildiq\Service\GitHub\GitHubTransport;
use OCA\Buildiq\Service\GitHub\ShortLivedCache;
use OCP\Http\Client\IClientService;
use OCP\ICache;
use OCP\ICacheFactory;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Fixed-host, SSRF-safe GitHub catalogue source with optional broker upgrade.
 *
 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
 */
class GitHubCatalogService implements GitHubCatalogServiceInterface {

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
	 * Maximum number of search hits turned into cards (per-hit descriptor cost).
	 */
	private const MAX_HITS = 30;

	/**
	 * Outcome: the request succeeded.
	 */
	public const OUTCOME_OK = 'ok';

	/**
	 * Outcome: GitHub rate-limited and no cached result was available.
	 */
	public const OUTCOME_RATE_LIMITED = 'github_rate_limited';

	/**
	 * The GitHub GET, brokered or anonymous.
	 *
	 * @var GitHubTransport
	 */
	private readonly GitHubTransport $transport;

	/**
	 * Reads files, trees and commits of an app repository.
	 *
	 * @var GitHubRepoReader
	 */
	private readonly GitHubRepoReader $reader;

	/**
	 * Reads the app-repo-format-v2 channel files of an app repository.
	 *
	 * @var GitHubChannelReader
	 */
	private readonly GitHubChannelReader $channels;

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
		IClientService $clientService,
		ICacheFactory $cacheFactory,
		private readonly LoggerInterface $logger,
		ContainerInterface $container,
	) {
		$this->transport = new GitHubTransport(clientService: $clientService, logger: $logger, container: $container);
		$this->reader    = new GitHubRepoReader(transport: $this->transport);
		$this->channels  = new GitHubChannelReader(transport: $this->transport, reader: $this->reader, logger: $logger);
		$cache = self::distributedCache(cacheFactory: $cacheFactory);
		$this->searchCache = new ShortLivedCache(cache: $cache, ttl: self::SEARCH_TTL);
		$this->descriptorCache = new ShortLivedCache(cache: $cache, ttl: self::DESCRIPTOR_TTL);
	}//end __construct()

	/**
	 * The distributed cache for this service, or null when none is available.
	 *
	 * @param ICacheFactory $cacheFactory NC cache factory.
	 *
	 * @return ICache|null
	 */
	private static function distributedCache(ICacheFactory $cacheFactory): ?ICache {
		if ($cacheFactory->isAvailable() === false) {
			return null;
		}

		return $cacheFactory->createDistributed(self::CACHE_NS);
	}//end distributedCache()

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

		$result = $this->transport->get(path: $path, caller: $caller);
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
		if ($this->reader->validRepo(source: $source) === false) {
			return null;
		}

		$cacheKey = 'descriptor:' . $source->owner . '/' . $source->repo . '@' . ((string)$source->ref) . '|' . ((string)$source->credentialId);
		$cached = $this->descriptorCache->get(key: $cacheKey);
		if (is_array($cached) === true) {
			return $cached;
		}

		$decoded = $this->readDescriptor(source: $source, actingUserId: $actingUserId);
		if ($decoded === null) {
			return null;
		}

		$this->descriptorCache->set(key: $cacheKey, value: $decoded);

		return $decoded;
	}//end fetchDescriptor()

	/**
	 * Fetch and decode a repo's root descriptor, uncached.
	 *
	 * @param RepoSource  $source       Owner, repo, ref and credential.
	 * @param string|null $actingUserId The session UID (broker identity), or null.
	 *
	 * @return array<string,mixed>|null The parsed descriptor, or null when missing/unparseable.
	 */
	private function readDescriptor(RepoSource $source, ?string $actingUserId): ?array {
		$descriptorFile = new RepoFile(source: $source, path: AppRepoParser::DESCRIPTOR_FILE);
		$contents       = $this->reader->fetchFileContents(file: $descriptorFile, actingUserId: $actingUserId);
		if ($contents === null) {
			return null;
		}

		return $this->reader->decodeObject(json: $contents);
	}//end readDescriptor()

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
	 * Whether the OpenRegister credential broker is present on this instance.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
	 */
	public function isBrokerAvailable(): bool {
		return $this->transport->isBrokerAvailable();
	}//end isBrokerAvailable()

	/**
	 * Resolve the exact commit SHA a ref points at (for pull provenance).
	 *
	 * @param RepoSource $source Owner, repo and ref, and the optional allowed `github` credential.
	 * @param string|null $actingUserId The session UID (broker identity), or null.
	 *
	 * @return string|null The resolved commit SHA, or null when unresolvable.
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 */
	public function resolveCommitSha(RepoSource $source, ?string $actingUserId): ?string {
		return $this->reader->resolveCommitSha(source: $source, actingUserId: $actingUserId);
	}//end resolveCommitSha()

	/**
	 * Fetch the repo file map (`path => contents`) AppRepoParser::parse expects.
	 *
	 * @param RepoSource $source Owner, repo and ref, and the optional allowed `github` credential.
	 * @param string|null $actingUserId The session UID (broker identity), or null.
	 *
	 * @return array<string,string> The file map (may be empty when the repo is unreachable).
	 *
	 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
	 */
	#[\Override]
	public function fetchRepoFiles(RepoSource $source, ?string $actingUserId): array {
		if ($this->reader->validRepo(source: $source) === false) {
			return [];
		}

		// The app-repo-format-v2 channels. Without them the parser, which does know
		// how to read them, is handed a v1 file set, so every channel comes back
		// empty and a v2 repo installs as if it carried nothing but a manifest.
		return array_merge(
			$this->reader->fetchRepoFiles(source: $source, actingUserId: $actingUserId),
			$this->channels->fetchChannelFiles(source: $source, actingUserId: $actingUserId)
		);
	}//end fetchRepoFiles()

	/**
	 * Fetch one file's decoded contents through the contents API.
	 *
	 * @param RepoFile $file The repository and the path inside it.
	 * @param string|null $actingUserId The session UID (broker identity), or null.
	 *
	 * @return string|null The contents, or null when unreadable.
	 *
	 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
	 */
	public function fetchFileContents(RepoFile $file, ?string $actingUserId): ?string {
		return $this->reader->fetchFileContents(file: $file, actingUserId: $actingUserId);
	}//end fetchFileContents()

	/**
	 * Whether owner, repo and ref match the allowed patterns.
	 *
	 * @param string $owner The repository owner.
	 * @param string $repo The repository name.
	 * @param string|null $ref The branch, tag or sha, or null.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
	 */
	public function validRepo(string $owner, string $repo, ?string $ref): bool {
		return $this->reader->validRepo(source: new RepoSource(owner: $owner, repo: $repo, ref: $ref, credentialId: null));
	}//end validRepo()
}//end class
