<?php

/**
 * Buildiq GitHubFormCatalogService
 *
 * The GitHub source of the form library (reuse-gallery-categories-and-form-library,
 * REQ-BQGL-005): repositories with the topic `buildiq-form` and a `form.json` at
 * their root holding a form export envelope. Every request goes through
 * GitHubCatalogService, so the fixed host, the path validation and the optional
 * broker upgrade are the app search's own. Results are cached short-TTL under
 * their own namespace.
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
 * @spec openspec/changes/reuse-gallery-categories-and-form-library/specs/form-library/spec.md#requirement-forms-travel-between-organisations-req-bqgl-005
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Kernel\Contracts\GitHubFormCatalogServiceInterface;
use OCA\Buildiq\Kernel\Values\GitHubCaller;
use OCA\Buildiq\Kernel\Values\RepoFile;
use OCA\Buildiq\Kernel\Values\RepoSource;
use OCA\Buildiq\Service\GitHub\ShortLivedCache;
use OCP\ICacheFactory;

/**
 * GitHub search for shared forms, built on the shop's GitHub source.
 *
 * @spec openspec/changes/reuse-gallery-categories-and-form-library/specs/form-library/spec.md#requirement-forms-travel-between-organisations-req-bqgl-005
 */
class GitHubFormCatalogService implements GitHubFormCatalogServiceInterface {

	/**
	 * The GitHub topic a shared form repository carries (REQ-BQGL-005).
	 *
	 * @var string
	 */
	private const FORM_TOPIC = 'topic:buildiq-form';

	/**
	 * The file at a form repository's root holding the form export envelope.
	 *
	 * @var string
	 */
	private const FORM_FILE = 'form.json';

	/**
	 * The envelope kind of a form export (src/services/formExport.js).
	 *
	 * @var string
	 */
	private const FORM_EXPORT_KIND = 'form-template';

	/**
	 * Cache namespace for form search results.
	 *
	 * @var string
	 */
	private const CACHE_NS = 'buildiq_github_forms';

	/**
	 * Search-result cache TTL (seconds), the app search's.
	 *
	 * @var integer
	 */
	private const SEARCH_TTL = 60;

	/**
	 * Form search results, kept for {@see SEARCH_TTL} seconds.
	 *
	 * @var ShortLivedCache
	 */
	private readonly ShortLivedCache $searchCache;

	/**
	 * Constructor.
	 *
	 * @param GitHubCatalogService $catalog      The shop's fixed-host GitHub source.
	 * @param ICacheFactory        $cacheFactory Cache factory for search results.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/reuse-gallery-categories-and-form-library/specs/form-library/spec.md#requirement-forms-travel-between-organisations-req-bqgl-005
	 */
	public function __construct(
		private readonly GitHubCatalogService $catalog,
		ICacheFactory $cacheFactory,
	) {
		$cache = null;
		if ($cacheFactory->isAvailable() === true) {
			$cache = $cacheFactory->createDistributed(self::CACHE_NS);
		}

		$this->searchCache = new ShortLivedCache(cache: $cache, ttl: self::SEARCH_TTL);
	}//end __construct()

	/**
	 * Search GitHub for shared forms: repositories with the `buildiq-form`
	 * topic and a `form.json` at their root holding a form export envelope
	 * (REQ-BQGL-005). Cached like the app search, under its own key.
	 *
	 * A repository whose form.json is missing or is not a form export is
	 * listed as not installable rather than hidden, so a publisher can see
	 * why their form does not install.
	 *
	 * @param string|null $query Free-text search, added to the topic.
	 * @param string|null $actingUserId The signed-in user.
	 * @param string|null $credentialId An OpenRegister broker credential, if any.
	 *
	 * @return array{outcome: string, cards: array<int, array<string, mixed>>, brokerUsed: bool, rateLimited: bool}
	 *
	 * @spec openspec/changes/reuse-gallery-categories-and-form-library/specs/form-library/spec.md#requirement-forms-travel-between-organisations-req-bqgl-005
	 */
	#[\Override]
	public function searchForms(?string $query, ?string $actingUserId, ?string $credentialId = null): array {
		$term = trim((string)$query);
		$cacheKey = 'forms:' . md5(strtolower($term) . '|' . ((string)$credentialId));

		$cached = $this->searchCache->get(key: $cacheKey);
		if (is_array($cached) === true) {
			return $cached;
		}

		$page = $this->catalog->fetchTopic(
			query: trim(self::FORM_TOPIC . ' ' . $term),
			caller: new GitHubCaller(actingUserId: $actingUserId, credentialId: $credentialId)
		);
		if ($page['ok'] === false) {
			return $this->failedSearch(page: $page);
		}

		$cards = $this->cardsFrom(items: $page['items'], caller: new GitHubCaller(actingUserId: $actingUserId, credentialId: $credentialId));

		$payload = [
			'outcome' => GitHubCatalogService::OUTCOME_OK,
			'cards' => $cards,
			'brokerUsed' => $page['brokerUsed'],
			'rateLimited' => $page['rateLimited'],
		];
		$this->searchCache->set(key: $cacheKey, value: $payload);

		return $payload;
	}//end searchForms()

	/**
	 * The answer for a topic search that failed: rate limited, or unreachable.
	 *
	 * @param array<string, mixed> $page The failed topic page.
	 *
	 * @return array{outcome: string, cards: array<int, array<string, mixed>>, brokerUsed: bool, rateLimited: bool}
	 */
	private function failedSearch(array $page): array {
		$failure = GitHubCatalogService::OUTCOME_UNREACHABLE;
		if ($page['rateLimited'] === true) {
			$failure = GitHubCatalogService::OUTCOME_RATE_LIMITED;
		}

		return ['outcome' => $failure, 'cards' => [], 'brokerUsed' => $page['brokerUsed'], 'rateLimited' => $page['rateLimited']];
	}//end failedSearch()

	/**
	 * One form card: the repository, and the form export its form.json holds.
	 *
	 * @param array<string, mixed> $item A search API repository item.
	 * @param string|null $actingUserId The signed-in user.
	 * @param string|null $credentialId An OpenRegister broker credential, if any.
	 *
	 * @return array<string, mixed>|null The card, or null for an item without an owner and name.
	 *
	 * @spec openspec/changes/reuse-gallery-categories-and-form-library/specs/form-library/spec.md#requirement-forms-travel-between-organisations-req-bqgl-005
	 */
	private function buildFormCard(array $item, ?string $actingUserId, ?string $credentialId): ?array {
		$owner = (string)($item['owner']['login'] ?? '');
		$repo = (string)($item['name'] ?? '');
		if ($this->catalog->validRepo(owner: $owner, repo: $repo, ref: null) === false) {
			return null;
		}

		$ref = (string)($item['default_branch'] ?? '');
		$contents = $this->catalog->fetchFileContents(
			file: new RepoFile(
				source: new RepoSource(owner: $owner, repo: $repo, ref: $ref, credentialId: $credentialId),
				path: self::FORM_FILE
			),
			actingUserId: $actingUserId
		);

		$export = $this->formExport(contents: $contents);

		return $this->cardOf(item: $item, read: ['export' => $export, 'ref' => $ref]);
	}//end buildFormCard()

	/**
	 * The cards for a page of repository items; items that are no valid repository are left out.
	 *
	 * @param array<int, array<string, mixed>> $items  The search API repository items.
	 * @param GitHubCaller                     $caller The signed-in user and the OpenRegister broker credential, if any.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function cardsFrom(array $items, GitHubCaller $caller): array {
		$cards = [];
		foreach ($items as $item) {
			$card = $this->buildFormCard(item: $item, actingUserId: $caller->actingUserId, credentialId: $caller->credentialId);
			if ($card !== null) {
				$cards[] = $card;
			}
		}

		return $cards;
	}//end cardsFrom()

	/**
	 * Shape one card from the repository item and the form export its form.json held.
	 *
	 * @param array<string, mixed>                                      $item A search API repository item.
	 * @param array{export: array<string, mixed>|null, ref: string} $read The decoded form export (null when there was none) and the ref the file was read at.
	 *
	 * @return array<string, mixed>
	 */
	private function cardOf(array $item, array $read): array {
		$owner = (string)($item['owner']['login'] ?? '');
		$repo = (string)($item['name'] ?? '');
		$form = ($read['export']['form'] ?? []);

		return [
			'owner' => $owner,
			'repo' => $repo,
			'ref' => $read['ref'],
			...self::formFields(form: $form, item: $item),
			'stars' => (int)($item['stargazers_count'] ?? 0),
			'htmlUrl' => (string)($item['html_url'] ?? ''),
			'installable' => $read['export'] !== null,
			'export' => $read['export'],
		];
	}//end cardOf()

	/**
	 * The card fields the form export describes, falling back to the repository item.
	 *
	 * @param array<string, mixed> $form The export's `form` block, or an empty array.
	 * @param array<string, mixed> $item A search API repository item.
	 *
	 * @return array{name: string, description: string, category: string, publisher: string}
	 */
	private static function formFields(array $form, array $item): array {
		return [
			'name' => (string)($form['name'] ?? ($item['name'] ?? '')),
			'description' => (string)($form['description'] ?? ($item['description'] ?? '')),
			'category' => (string)($form['category'] ?? ''),
			'publisher' => (string)($form['publisher'] ?? ($item['owner']['login'] ?? '')),
		];
	}//end formFields()

	/**
	 * The form export a repository's form.json holds, when it is one.
	 *
	 * @param string|null $contents The file contents, or null when it could not be read.
	 *
	 * @return array<string, mixed>|null The decoded export, or null for anything else.
	 *
	 * @spec openspec/changes/reuse-gallery-categories-and-form-library/specs/form-library/spec.md#requirement-forms-travel-between-organisations-req-bqgl-005
	 */
	private function formExport(?string $contents): ?array {
		if ($contents === null) {
			return null;
		}

		$decoded = json_decode($contents, true);
		if (self::isFormExport(decoded: $decoded) === true) {
			return $decoded;
		}

		return null;
	}//end formExport()

	/**
	 * Whether decoded JSON is a form export: the export kind with a form object.
	 *
	 * @param mixed $decoded The decoded JSON.
	 *
	 * @return bool
	 *
	 * @psalm-assert-if-true array $decoded
	 */
	private static function isFormExport(mixed $decoded): bool {
		return is_array($decoded) === true
			&& ($decoded['kind'] ?? null) === self::FORM_EXPORT_KIND
			&& is_array($decoded['form'] ?? null) === true;
	}//end isFormExport()
}//end class
