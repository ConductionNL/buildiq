<?php

/**
 * Buildiq GitHubAppSyncService
 *
 * The owner round-trip between a local Buildiq app and its GitHub home
 * (github-app-sync). `push` serialises the chosen ApplicationVersion via
 * github-app-repo-format's AppRepoSerializer and commits it to GitHub by porting
 * the Git Data API tree-push mechanics (blob → tree → commit → ref) from the
 * exporter's GitHubPushService — but routing EVERY outbound HTTP call through
 * OpenRegister's CredentialBrokerService so the credential's token is used by the
 * broker and NEVER reaches Buildiq (REQ-GHAS-005). `pull` fetches the linked
 * repo (github-shop-catalogue's GitHubCatalogService), strictly parses it
 * (AppRepoParser), and creates a NEW DRAFT ApplicationVersion — it never modifies
 * `productionVersion` or any published version.
 *
 * Non-destructive by construction: push parents the commit on the current head so
 * it ADDS a commit (never a force overwrite; a moved head surfaces `push_conflict`),
 * and pull always yields a draft the owner reviews and promotes via the existing
 * release flow. The broker is resolved lazily (`class_exists` + the injected
 * container, mirroring RemoteTemplateStoreService); when it is absent, publish fails closed
 * (reported unavailable) rather than falling back to any token-bearing path.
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
 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Exception\AppRepoParseException;
use OCA\Buildiq\Kernel\Contracts\GitHubAppSyncServiceInterface;
use OCA\Buildiq\Kernel\Values\LocalApplicationRef;
use OCA\Buildiq\Kernel\Values\RepoSource;
use OCA\Buildiq\Kernel\Values\AppPushRequest;
use OCA\Buildiq\Kernel\Values\BrokerAccess;
use OCA\Buildiq\Kernel\Values\BrokeredRepo;
use OCA\Buildiq\Service\GitHub\CredentialBrokerClient;
use OCA\Buildiq\Service\GitHub\FileCommit;
use OCA\Buildiq\Kernel\Values\PushTarget;
use OCA\Buildiq\Service\GitHub\TokenScrubber;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Owner round-trip (link/push/pull) routing every GitHub write through the broker.
 *
 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
 */
class GitHubAppSyncService implements GitHubAppSyncServiceInterface {
	/**
	 * The credential-broker service FQCN (resolved lazily; may be absent).
	 */
	private const BROKER_CLASS = 'OCA\\OpenRegister\\Service\\Credential\\CredentialBrokerService';

	/**
	 * The shared Buildiq register slug.
	 */
	private const REGISTER_SLUG = 'buildiq';

	/**
	 * The Application schema slug.
	 */
	private const APPLICATION_SCHEMA = 'built-app';

	/**
	 * The ApplicationVersion schema slug.
	 */
	private const VERSION_SCHEMA = 'applicationVersion';

	/**
	 * The discovery topic set on a freshly created repo.
	 */
	private const DISCOVERY_TOPIC = 'buildiq-app';

	/**
	 * The shape of a version's Git branch, as GitHubSyncController's REF_PATTERN
	 * (lifecycle-git-branches); `..` is refused separately.
	 */
	private const BRANCH_PATTERN = '/^(?!.*\.\.)[A-Za-z0-9._\/-]{1,255}$/';

	/**
	 * OR object CRUD (load/save Application + versions).
	 *
	 * @var ObjectServiceInterface
	 */
	private readonly ObjectServiceInterface $objectService;

	/**
	 * Provisions the draft register on pull.
	 *
	 * @var RegisterMapper
	 */
	private readonly RegisterMapper $registerMapper;

	/**
	 * Clones pulled companion schemas into the draft register.
	 *
	 * @var SchemaMapper
	 */
	private readonly SchemaMapper $schemaMapper;

	/**
	 * Local → repo file map (change 1).
	 *
	 * @var AppRepoSerializer
	 */
	private readonly AppRepoSerializer $serializer;

	/**
	 * Repo file map → clone-seam array (change 1).
	 *
	 * @var AppRepoParser
	 */
	private readonly AppRepoParser $parser;

	/**
	 * Sends the JSON calls through OpenRegister's credential broker.
	 *
	 * @var CredentialBrokerClient
	 */
	private readonly CredentialBrokerClient $broker;

	/**
	 * Constructor.
	 *
	 * @param RegisterStore $store OpenRegister's object service, register and schema mappers and audit trail.
	 * @param AppRepoCodec $codec The app repository serializer and parser.
	 * @param GitHubCatalogService $catalogService Repo fetch + commit-sha resolution (change 2).
	 * @param AppChannelApplier $channelApplier Applies the v2 repo channels (apply-v2-channels).
	 * @param LoggerInterface $logger PSR logger (secret-free diagnostics only).
	 * @param ContainerInterface $container DI container, resolves the OpenRegister
	 *                                      broker at call time (never the global server).
	 *
	 * @return void
	 */
	public function __construct(
		RegisterStore $store,
		AppRepoCodec $codec,
		private readonly GitHubCatalogService $catalogService,
		private readonly AppChannelApplier $channelApplier,
		private readonly LoggerInterface $logger,
		ContainerInterface $container,
	) {
		$this->objectService = $store->objectService;
		$this->registerMapper = $store->registerMapper;
		$this->schemaMapper = $store->schemaMapper;
		$this->serializer = $codec->serializer;
		$this->parser = $codec->parser;
		$this->broker = new CredentialBrokerClient(container: $container);
	}//end __construct()

	/**
	 * Whether the OpenRegister credential broker is present on this instance.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 */
	#[\Override]
	public function isBrokerAvailable(): bool {
		return class_exists(self::BROKER_CLASS) === true;
	}//end isBrokerAvailable()

	/**
	 * Load an Application object by slug (org-wide; RBAC gating is the caller's job).
	 *
	 * @param string $slug The Application slug.
	 *
	 * @return array<string,mixed>|null The Application object, or null when absent.
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	#[\Override]
	public function loadApplicationBySlug(string $slug): ?array {
		try {
			$registerId = $this->registerMapper->find(self::REGISTER_SLUG, _multitenancy: false)->getId();
			$schemaId = $this->schemaMapper->find(self::APPLICATION_SCHEMA, _multitenancy: false)->getId();

			$results = $this->objectService->searchObjects(
				query: [
					'@self' => [
						'register' => $registerId,
						'schema' => $schemaId,
					],
					'slug' => $slug,
				]
			);
		} catch (Throwable $e) {
			$this->logger->warning('Buildiq GitHub sync: application lookup failed: ' . $e->getMessage());
			return null;
		}

		foreach ((array)$results as $result) {
			$data = ObjectRecord::serialised(object: $result);
			if ((string)($data['slug'] ?? '') === $slug) {
				return $data;
			}
		}

		return null;
	}//end loadApplicationBySlug()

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
	#[\Override]
	public function push(array $application, AppPushRequest $request): array {
		if ($this->isBrokerAvailable() === false) {
			return ['outcome' => self::OUTCOME_BROKER_UNAVAILABLE];
		}

		$version = $this->resolveVersion(application: $application, versionSlug: $request->versionSlug);
		if ($version === null) {
			return ['outcome' => 'version_not_found'];
		}

		$files = $this->serializer->serialize(application: $application, version: $version);

		$repo = $this->ensureRepo(application: $application, request: $request);
		if (isset($repo['outcome']) === true) {
			return $repo;
		}

		$brokered = $this->foundRepo(found: $repo, access: $request->access);
		$branch = $this->versionBranch(application: $application, version: $version, defaultBranch: $repo['branch']);
		$missing = $this->ensureBranch(repo: $brokered, branch: $branch, defaultBranch: $repo['branch']);
		if ($missing !== null) {
			return ['outcome' => $missing];
		}

		$result = $this->commitFileMap(commit: new FileCommit(repo: $brokered, branch: $branch, files: $files));
		if ($result['outcome'] !== self::OUTCOME_OK) {
			return $result;
		}

		$this->stampPushed(application: $application, pushed: ['version' => $version, 'repo' => $repo, 'sha' => (string)$result['commitSha']]);

		return $result;
	}//end push()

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
	#[\Override]
	public function publishTemplate(array $template, BrokeredRepo $repo): array {
		if ($this->isBrokerAvailable() === false) {
			return ['outcome' => self::OUTCOME_BROKER_UNAVAILABLE];
		}

		$slug = trim((string)($template['slug'] ?? ''));
		if ($slug === '') {
			return ['outcome' => 'template_invalid'];
		}

		$name = trim($repo->target->repo);
		if ($name === '') {
			$name = 'openbuild-' . $slug;
		}

		$files = $this->serializer->serializeTemplate(template: $template);

		$created = $this->createRepoViaBroker(repo: $repo->named(name: $name), reuseExisting: true);
		if (isset($created['outcome']) === true) {
			return $created;
		}

		return $this->commitFileMap(
			commit: new FileCommit(repo: $this->foundRepo(found: $created, access: $repo->access), branch: $created['branch'], files: $files)
		);
	}//end publishTemplate()

	/**
	 * The repository the broker found or created, under the access that found it.
	 *
	 * @param array{owner:string,name:string,branch:string} $found The repo's owner, name and branch.
	 * @param BrokerAccess $access The broker credential and its owner.
	 *
	 * @return BrokeredRepo
	 */
	private function foundRepo(array $found, BrokerAccess $access): BrokeredRepo {
		return new BrokeredRepo(target: new PushTarget(org: $found['owner'], repo: $found['name']), access: $access);
	}//end foundRepo()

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
		$head = $this->resolveHead(repo: $commit->repo, branch: $commit->branch);

		$committed = $this->commitTree(commit: $commit, head: $head);
		if ($committed['outcome'] !== self::OUTCOME_OK) {
			return $committed;
		}

		return [
			'outcome' => self::OUTCOME_OK,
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
		$isProduction = $this->uuidOf(object: $version) === (string)($application['productionVersion'] ?? '');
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
		if ($branch === $defaultBranch || $this->resolveHead(repo: $repo, branch: $branch) !== null) {
			return null;
		}

		$head = $this->resolveHead(repo: $repo, branch: $defaultBranch);
		if ($head === null) {
			// An empty repository: the first commit creates the branch itself.
			return null;
		}

		$created = $this->brokerJson(
			request: [
				'method' => 'POST',
				'path' => $repo->target->repoPath() . '/git/refs',
				'body' => ['ref' => 'refs/heads/' . $branch, 'sha' => $head['commitSha']],
			],
			access: $repo->access
		);
		if ($created['ok'] === false) {
			return $this->brokerFailureOutcome(result: $created);
		}

		return null;
	}//end ensureBranch()

	/**
	 * Store the app's GitHub linkage (owner/name + resolved default branch).
	 *
	 * @param array<string,mixed> $application The owner-gated Application object.
	 * @param BrokeredRepo $repo The repo (owner pattern-validated by the controller) and the
	 *                           access that resolves its default branch (empty credential = none).
	 *
	 * @return array{githubRepo:array{owner:string,name:string},githubDefaultBranch:string}
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 */
	#[\Override]
	public function link(array $application, BrokeredRepo $repo): array {
		$branch = $this->resolveDefaultBranch(repo: $repo);
		$linkage = ['owner' => $repo->target->org, 'name' => $repo->target->repo];

		$application['githubRepo'] = $linkage;
		$application['githubDefaultBranch'] = $branch;
		$this->saveApplication(application: $application);

		return [
			'githubRepo' => $linkage,
			'githubDefaultBranch' => $branch,
		];
	}//end link()

	/**
	 * Fetch + strictly parse the linked repo and create a NEW draft version.
	 *
	 * @param array<string,mixed> $application The owner-gated Application object.
	 * @param string $ref The git ref to pull.
	 * @param string|null $credentialId Optional credential (broker path for private repos).
	 * @param string|null $actingUserId The session UID (broker identity).
	 *
	 * @return array<string,mixed> `{outcome, ...}` — outcome `ok` carries the new draft version.
	 *
	 * @throws AppRepoParseException On a strict-parse failure (caller surfaces the code + file).
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	#[\Override]
	public function pull(
		array $application,
		string $ref,
		?string $credentialId,
		?string $actingUserId,
	): array {
		$linked = $this->linkedRepo(application: $application);
		if (isset($linked['outcome']) === true) {
			return $linked;
		}

		$owner = $linked['owner'];
		$name = $linked['name'];
		$source = new RepoSource(owner: $owner, repo: $name, ref: $ref, credentialId: $credentialId);
		$files = $this->catalogService->fetchRepoFiles(source: $source, actingUserId: $actingUserId);
		if ($files === []) {
			return ['outcome' => self::OUTCOME_UNREACHABLE];
		}

		// Strict, all-or-nothing (throws AppRepoParseException, surfaced by the controller).
		$template = $this->parser->parse(files: $files, repo: ['owner' => $owner, 'name' => $name]);

		$draft = $this->persistDraft(
			template: $template,
			pulled: ['application' => $application, 'source' => $source, 'actingUserId' => $actingUserId]
		);

		$this->stampSyncSha(application: $application, stamp: ['repo' => $linked, 'field' => 'lastPulledSha', 'sha' => $draft['commitSha']]);

		// Apply the app-repo-format-v2 channels through the SAME applier the shop
		// install path uses. Before this call, pull() persisted the manifest and
		// discarded the registers, connectors, automations and skills the repo
		// carried — a complete, silent failure of what the format is for.
		$channels = $this->channelApplier->apply(
			template: $template,
			source: $source,
			actingUserId: $actingUserId,
			local: new LocalApplicationRef(uuid: $draft['payload']['application'], slug: $draft['appSlug'])
		);

		return $this->pullResult(draft: $draft, channels: $channels);
	}//end pull()

	/**
	 * Reconcile the companion schemas and save the new draft version of a pulled repo.
	 *
	 * @param array<string,mixed> $template The parsed clone-seam array.
	 * @param array<string,mixed> $pulled   `application`, `source` (RepoSource) and `actingUserId`.
	 *
	 * @return array<string,mixed> The draftNames() slugs plus payload, versionUuid and commitSha.
	 *
	 */
	private function persistDraft(array $template, array $pulled): array
	{
		$names = $this->draftNames(application: $pulled['application']);
		$rewriteMap = $this->reconcileDraftSchemas(template: $template, names: $names);
		$facts = $names + ['rewriteMap' => $rewriteMap, 'application' => $pulled['application'], 'ref' => $pulled['source']->ref];
		$payload = $this->draftPayload(template: $template, facts: $facts);
		$commitSha = $this->catalogService->resolveCommitSha(source: $pulled['source'], actingUserId: $pulled['actingUserId']);

		return $names + [
			'payload' => $payload,
			'versionUuid' => $this->saveDraftVersion(payload: $payload, commitSha: $commitSha),
			'commitSha' => $commitSha,
		];
	}//end persistDraft()

	/**
	 * The slugs a pulled draft is created under.
	 *
	 * @param array<string,mixed> $application The owner-gated Application object.
	 *
	 * @return array{appSlug: string, versionSlug: string, registerSlug: string}
	 */
	private function draftNames(array $application): array
	{
		$appSlug = (string)($application['slug'] ?? '');
		$versionSlug = $this->draftVersionSlug();

		return [
			'appSlug' => $appSlug,
			'versionSlug' => $versionSlug,
			// Per-version register — NOT this app's register slug. See
			// ApplicationVersionService::VERSION_REGISTER_PREFIX.
			'registerSlug' => ApplicationVersionService::VERSION_REGISTER_PREFIX . $appSlug . '-' . $versionSlug,
		];
	}//end draftNames()

	/**
	 * Reconcile the pulled repo's companion schemas under the draft's namespaced slugs.
	 *
	 * @param array<string,mixed>  $template The parsed clone-seam array.
	 * @param array<string,string> $names    The draftNames() slugs.
	 *
	 * @return array<string,string> Source-slug to namespaced-slug rewrite map.
	 */
	private function reconcileDraftSchemas(array $template, array $names): array
	{
		return $this->reconcileCompanionSchemas(
			template: $template,
			appSlug: $names['appSlug'],
			versionSlug: $names['versionSlug'],
			registerSlug: $names['registerSlug']
		);
	}//end reconcileDraftSchemas()

	/**
	 * The draft version object for a pulled repo.
	 *
	 * @param array<string,mixed> $template The parsed clone-seam array.
	 * @param array<string,mixed> $facts    The draftNames() slugs plus rewriteMap, application and ref.
	 *
	 * @return array<string,mixed>
	 */
	private function draftPayload(array $template, array $facts): array
	{
		return [
			'name' => 'Pulled ' . $facts['versionSlug'],
			'slug' => $facts['versionSlug'],
			'manifest' => $this->draftManifest(template: $template, rewriteMap: $facts['rewriteMap']),
			'register' => $facts['registerSlug'],
			'semver' => self::semverOf(template: $template),
			'status' => 'draft',
			'application' => $this->uuidOf(object: $facts['application']),
			'sourceRef' => $facts['ref'],
		];
	}//end draftPayload()

	/**
	 * Save the draft version object and return its uuid.
	 *
	 * @param array<string,mixed> $payload   The version object.
	 * @param string|null         $commitSha The resolved commit, kept off the object when unknown.
	 *
	 * @return string The saved version's uuid.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function saveDraftVersion(array $payload, ?string $commitSha): string
	{
		if ($commitSha !== null) {
			$payload['commitSha'] = $commitSha;
		}

		$created = $this->objectService->saveObject(
			object: $payload,
			options: new ObjectSaveOptions(target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::VERSION_SCHEMA))
		);

		return $this->uuidOf(object: ObjectRecord::serialised(object: $created));
	}//end saveDraftVersion()

	/**
	 * The pull() success payload.
	 *
	 * @param array<string,mixed> $draft    The persistDraft() facts.
	 * @param array<string,mixed> $channels The channel applier result.
	 *
	 * @return array<string,mixed>
	 */
	private function pullResult(array $draft, array $channels): array
	{
		return [
			'outcome' => self::OUTCOME_OK,
			'versionUuid' => $draft['versionUuid'],
			'versionSlug' => $draft['versionSlug'],
			'commitSha' => $draft['commitSha'],
			'sourceRef' => $draft['payload']['sourceRef'],
			'status' => 'draft',
			'register' => $draft['registerSlug'],
			'channels' => $channels,
			// Copied onto the top level — same reasoning as
			// ApplicationsController::installFromTemplateArray(): a caller
			// should not have to know to look inside `channels.<name>.reason`
			// to find an actionable degradation.
			'warnings' => ($channels['warnings'] ?? []),
		];
	}//end pullResult()

	/**
	 * The pulled manifest with its schema references rewritten to the draft's namespaced slugs.
	 *
	 * @param array<string,mixed>  $template   The parsed clone-seam array.
	 * @param array<string,string> $rewriteMap Source-slug → namespaced-slug rewrite map.
	 *
	 * @return array<mixed> The manifest; empty when the rewrite does not give an array.
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 */
	private function draftManifest(array $template, array $rewriteMap): array {
		$manifest = $this->rewriteSchemaRefs(node: $template['manifest'], map: $rewriteMap);
		if (is_array($manifest) === false) {
			return [];
		}

		return $manifest;
	}//end draftManifest()

	/**
	 * The pulled template's semantic version, or 0.1.0 when it carries none.
	 *
	 * @param array<string,mixed> $template The parsed clone-seam array.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 */
	private static function semverOf(array $template): string {
		$semver = (string)($template['version'] ?? '');
		if (preg_match('/^[0-9]+\.[0-9]+\.[0-9]+/', $semver) !== 1) {
			return '0.1.0';
		}

		return $semver;
	}//end semverOf()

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
			return $this->linkedRepo(application: $application);
		}

		$repo = $this->createRepoViaBroker(
			repo: new BrokeredRepo(target: $request->newRepo, access: $request->access),
			reuseExisting: false
		);
		if (isset($repo['outcome']) === true) {
			return $repo;
		}

		$application['githubRepo'] = ['owner' => $repo['owner'], 'name' => $repo['name']];
		$application['githubDefaultBranch'] = $repo['branch'];
		$this->saveApplication(application: $application);

		return $repo;
	}//end ensureRepo()

	/**
	 * The repo the application is linked to, or the not-linked outcome.
	 *
	 * @param array<string,mixed> $application The Application object.
	 *
	 * @return array{owner:string,name:string,branch:string}|array{outcome:string}
	 */
	private function linkedRepo(array $application): array {
		$linked = ($application['githubRepo'] ?? null);
		if (is_array($linked) === false
			|| (string)($linked['owner'] ?? '') === '' || (string)($linked['name'] ?? '') === ''
		) {
			return ['outcome' => self::OUTCOME_NOT_LINKED];
		}

		return [
			'owner' => (string)$linked['owner'],
			'name' => (string)$linked['name'],
			'branch' => $this->branchOf(application: $application),
		];
	}//end linkedRepo()

	/**
	 * Create (or reuse) a GitHub repo via the broker and tag it with the
	 * discovery topic — the shared create-repo mechanics used by both the app
	 * push (`ensureRepo`) and the template publish (`publishTemplate`).
	 *
	 * @param BrokeredRepo $repo The org (empty = the credential user's account), repo name, visibility and access.
	 * @param bool $reuseExisting True reuses a 422 name-taken repo (idempotent); false surfaces unreachable (preserves push()).
	 *
	 * @return array{owner:string,name:string,branch:string}|array{outcome:string}
	 */
	private function createRepoViaBroker(BrokeredRepo $repo, bool $reuseExisting): array {
		$created = $this->brokerJson(request: self::createRequest(repo: $repo), access: $repo->access);
		if ($created['denied'] === true) {
			return ['outcome' => self::OUTCOME_BROKER_DENIED];
		}

		// A 422 means the repo name is already taken. On an idempotent
		// re-publish, reuse it: resolve the owner + default branch and push
		// an additive commit onto the existing repo.
		if ($created['ok'] === false && $reuseExisting === true && $created['status'] === 422) {
			return $this->reuseExistingRepo(repo: $repo->ownedBy(owner: trim($repo->target->org)));
		}

		return $this->createdRepo(repo: $repo, created: $created);
	}//end createRepoViaBroker()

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
			return ['outcome' => self::OUTCOME_UNREACHABLE];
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
			$user = $this->brokerJson(request: ['method' => 'GET', 'path' => '/user', 'body' => null], access: $repo->access);
			$owner = (string)($user['data']['login'] ?? '');
		}

		if ($owner === '') {
			return ['outcome' => self::OUTCOME_UNREACHABLE];
		}

		$owned = $repo->ownedBy(owner: $owner);
		$branch = $this->resolveDefaultBranch(repo: $owned);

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
		$this->brokerJson(
			request: [
				'method' => 'PUT',
				'path' => $repo->target->repoPath() . '/topics',
				'body' => ['names' => [self::DISCOVERY_TOPIC]],
			],
			access: $repo->access
		);
	}//end setDiscoveryTopic()

	/**
	 * Resolve the current branch head commit + base tree (null when the branch is empty).
	 *
	 * @param BrokeredRepo $repo The repo and access.
	 * @param string $branch Target branch.
	 *
	 * @return array{commitSha:string,treeSha:string}|null
	 */
	private function resolveHead(BrokeredRepo $repo, string $branch): ?array {
		$base = $repo->target->repoPath();
		$ref = $this->brokerJson(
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

		$commit = $this->brokerJson(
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
	 */
	private function commitTree(FileCommit $commit, ?array $head): array {
		$blobs = $this->createBlobs(commit: $commit);
		if (isset($blobs['outcome']) === true) {
			return $blobs;
		}

		$tree = $this->postTree(commit: $commit, treeBody: $this->treeBody(entries: $blobs['entries'], head: $head));
		if ($tree['ok'] === false) {
			return ['outcome' => $this->brokerFailureOutcome(result: $tree)];
		}

		$posted = $this->postCommit(commit: $commit, commitBody: $this->commitBody(treeSha: (string)($tree['data']['sha'] ?? ''), head: $head));
		if ($posted['ok'] === false) {
			return ['outcome' => $this->brokerFailureOutcome(result: $posted)];
		}

		$commitSha = (string)($posted['data']['sha'] ?? '');
		$refRequest = $this->moveRefRequest(commit: $commit, commitSha: $commitSha);
		if ($head === null) {
			$refRequest = $this->createRefRequest(commit: $commit, commitSha: $commitSha);
		}

		$refResult = $this->refOutcome(result: $this->brokerJson(request: $refRequest, access: $commit->repo->access));
		if ($refResult !== self::OUTCOME_OK) {
			return ['outcome' => $refResult];
		}

		return ['outcome' => self::OUTCOME_OK, 'commitSha' => $commitSha];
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
			$blob = $this->brokerJson(
				request: [
					'method' => 'POST',
					'path' => $commit->repo->target->repoPath() . '/git/blobs',
					'body' => ['content' => base64_encode($contents), 'encoding' => 'base64'],
				],
				access: $commit->repo->access
			);
			if ($blob['denied'] === true) {
				return ['outcome' => self::OUTCOME_BROKER_DENIED];
			}

			if ($blob['ok'] === false) {
				return ['outcome' => self::OUTCOME_UNREACHABLE];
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
		return $this->brokerJson(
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
		return $this->brokerJson(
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
			return self::OUTCOME_OK;
		}

		if ($result['denied'] === true) {
			return self::OUTCOME_BROKER_DENIED;
		}

		// A 422 on a non-force ref advance is a non-fast-forward (moved head).
		if ($result['status'] === 422) {
			return self::OUTCOME_PUSH_CONFLICT;
		}

		return self::OUTCOME_UNREACHABLE;
	}//end refOutcome()

	/**
	 * Provision a fresh draft register and clone the pulled companion schemas into
	 * it, namespaced by the draft register scope (isolated from production).
	 *
	 * @param array<string,mixed> $template The parsed clone-seam array.
	 * @param string $appSlug The Application slug.
	 * @param string $versionSlug The new draft version slug.
	 * @param string $registerSlug The draft register slug to provision.
	 *
	 * @return array<string,string> Source-slug → namespaced-slug rewrite map.
	 */
	private function reconcileCompanionSchemas(array $template, string $appSlug, string $versionSlug, string $registerSlug): array {
		$companions = $this->companionSchemasOf(template: $template);
		$prefix     = $appSlug . '-' . $versionSlug . '-';
		$map        = [];
		foreach ($companions as $companion) {
			$source       = (string)$companion['slug'];
			$map[$source] = $prefix . $source;
		}

		try {
			$register = $this->findOrCreateRegister(slug: $registerSlug, appSlug: $appSlug);
		} catch (Throwable $e) {
			$this->logger->warning('Buildiq GitHub pull: could not provision draft register: ' . $e->getMessage());
			return $map;
		}

		$createdIds = [];
		foreach ($companions as $companion) {
			$createdIds = array_merge($createdIds, $this->cloneCompanionSchema(companion: $companion, map: $map));
		}

		if ($createdIds !== []) {
			$this->attachSchemas(register: $register, schemaIds: $createdIds);
		}

		return $map;
	}//end reconcileCompanionSchemas()

	/**
	 * The template's companion schemas that carry a slug.
	 *
	 * @param array<string,mixed> $template The parsed clone-seam array.
	 *
	 * @return array<int|string,array<string,mixed>> The companion schemas, in template order.
	 */
	private function companionSchemasOf(array $template): array {
		$companions = [];
		if (is_array($template['companionSchemas'] ?? null) === true) {
			$companions = $template['companionSchemas'];
		}

		return array_filter(
			$companions,
			static fn (mixed $companion): bool => is_array($companion) === true && isset($companion['slug']) === true
		);
	}//end companionSchemasOf()

	/**
	 * Clone one companion schema under its namespaced slug.
	 *
	 * @param array<string,mixed>  $companion The companion schema.
	 * @param array<string,string> $map       Source-slug → namespaced-slug map.
	 *
	 * @return array<int,mixed> The created schema's id, or nothing when it could not be cloned.
	 */
	private function cloneCompanionSchema(array $companion, array $map): array {
		$source = (string)$companion['slug'];
		$blob   = $this->rewriteSchemaRefs(node: $companion, map: $map);
		if (is_array($blob) === false) {
			return [];
		}

		$blob['slug'] = $map[$source];
		if (isset($blob['version']) === false) {
			$blob['version'] = '0.1.0';
		}

		try {
			return [$this->schemaMapper->createFromArray(object: $blob)->getId()];
		} catch (Throwable $e) {
			$this->logger->warning('Buildiq GitHub pull: could not clone schema "' . $source . '": ' . $e->getMessage());
			return [];
		}
	}//end cloneCompanionSchema()

	/**
	 * Attach the cloned schemas to the draft register.
	 *
	 * @param \OCA\OpenRegister\Db\Register $register  The draft register.
	 * @param array<int,mixed>              $schemaIds The cloned schema ids.
	 *
	 * @return void
	 */
	private function attachSchemas(\OCA\OpenRegister\Db\Register $register, array $schemaIds): void {
		try {
			$existing = (array)$register->getSchemas();
			$register->setSchemas(array_values(array_unique(array_merge($existing, $schemaIds))));
			$this->registerMapper->update($register);
		} catch (Throwable $e) {
			$this->logger->warning('Buildiq GitHub pull: could not attach schemas to draft register: ' . $e->getMessage());
		}
	}//end attachSchemas()

	/**
	 * Find or create a draft register at an exact slug.
	 *
	 * @param string $slug The register slug.
	 * @param string $appSlug The Application slug (for the title).
	 *
	 * @return \OCA\OpenRegister\Db\Register
	 */
	private function findOrCreateRegister(string $slug, string $appSlug): \OCA\OpenRegister\Db\Register {
		try {
			return $this->registerMapper->find($slug, _multitenancy: false);
		} catch (Throwable) {
			// Not found — create it below.
		}

		return $this->registerMapper->createFromArray(
			[
				'slug' => $slug,
				'title' => 'Buildiq — ' . $appSlug . ' (pulled draft)',
				'description' => 'Draft register for a GitHub-pulled version of Buildiq app `' . $appSlug . '`.',
				'version' => '0.1.0',
				'schemas' => [],
			]
		);
	}//end findOrCreateRegister()

	/**
	 * Recursively rewrite manifest/schema `schema`/`relatedSchema` refs.
	 *
	 * @param mixed $node The node to rewrite.
	 * @param array<string,string> $map Source-slug → namespaced-slug map.
	 *
	 * @return mixed The rewritten node.
	 */
	private function rewriteSchemaRefs(mixed $node, array $map): mixed {
		if (is_array($node) === false) {
			return $node;
		}

		foreach ($node as $key => $value) {
			if (($key === 'schema' || $key === 'relatedSchema') && is_string($value) === true && isset($map[$value]) === true) {
				$node[$key] = $map[$value];
				continue;
			}

			$node[$key] = $this->rewriteSchemaRefs(node: $value, map: $map);
		}

		return $node;
	}//end rewriteSchemaRefs()

	/**
	 * Resolve the version to push (by slug, else the production version, else first).
	 *
	 * @param array<string,mixed> $application The Application object.
	 * @param string|null $versionSlug Optional version slug.
	 *
	 * @return array<string,mixed>|null The version object, or null when none resolvable.
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function resolveVersion(array $application, ?string $versionSlug): ?array {
		$versions = $this->versionsOfApplication(appUuid: $this->uuidOf(object: $application));
		if ($versions === []) {
			return null;
		}

		if ($versionSlug !== null && $versionSlug !== '') {
			return $this->firstVersionWhere(
				versions: $versions,
				match: static fn (array $version): bool => (string)($version['slug'] ?? '') === $versionSlug
			);
		}

		return $this->productionOrFirstVersion(application: $application, versions: $versions);
	}//end resolveVersion()

	/**
	 * The version the application's `productionVersion` points at, else the first version.
	 *
	 * @param array<string,mixed>            $application The Application object.
	 * @param array<int,array<string,mixed>> $versions    Its versions, not empty.
	 *
	 * @return array<string,mixed>
	 */
	private function productionOrFirstVersion(array $application, array $versions): array {
		$production = (string)($application['productionVersion'] ?? '');
		if ($production !== '') {
			$found = $this->firstVersionWhere(
				versions: $versions,
				match: fn (array $version): bool => $this->uuidOf(object: $version) === $production
			);
			if ($found !== null) {
				return $found;
			}
		}

		return $versions[0];
	}//end productionOrFirstVersion()

	/**
	 * The version rows of one Application, serialised.
	 *
	 * @param string $appUuid The parent Application UUID.
	 *
	 * @return array<int,array<string,mixed>> The versions, empty when none or when the lookup failed.
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function versionsOfApplication(string $appUuid): array {
		try {
			$registerId = $this->registerMapper->find(self::REGISTER_SLUG, _multitenancy: false)->getId();
			$schemaId = $this->schemaMapper->find(self::VERSION_SCHEMA, _multitenancy: false)->getId();

			// OR's searchObjects does not reliably filter by relation-string
			// equality on `application` (stored inline AND in @self.relations),
			// so fetch every version row for the register+schema and filter
			// client-side by the parent Application UUID — the proven pattern
			// in ApplicationVersionsController::index. Cheap (~few rows/app).
			$results = $this->objectService->searchObjects(
				query: [
					'@self' => [
						'register' => $registerId,
						'schema' => $schemaId,
					],
				]
			);
		} catch (Throwable $e) {
			$this->logger->warning('Buildiq GitHub sync: version lookup failed: ' . $e->getMessage());
			return [];
		}//end try

		$versions = [];
		foreach ((array)$results as $result) {
			$normalisedRow = ObjectRecord::serialised(object: $result);
			if ((string)($normalisedRow['application'] ?? '') === $appUuid) {
				$versions[] = $normalisedRow;
			}
		}

		return $versions;
	}//end versionsOfApplication()

	/**
	 * The first version a predicate accepts.
	 *
	 * @param array<int,array<string,mixed>>      $versions The versions.
	 * @param callable(array<string,mixed>): bool $match    The predicate.
	 *
	 * @return array<string,mixed>|null The first match, or null when none.
	 */
	private function firstVersionWhere(array $versions, callable $match): ?array {
		foreach ($versions as $version) {
			if ($match($version) === true) {
				return $version;
			}
		}

		return null;
	}//end firstVersionWhere()

	/**
	 * Resolve a repo's default branch (via the broker, else the stored/default).
	 *
	 * @param BrokeredRepo $repo The repo and access (empty credential = none).
	 *
	 * @return string The default branch (falls back to `main`).
	 */
	private function resolveDefaultBranch(BrokeredRepo $repo): string {
		if ($repo->access->credentialId !== '' && $this->isBrokerAvailable() === true) {
			$found = $this->brokerJson(
				request: ['method' => 'GET', 'path' => $repo->target->repoPath(), 'body' => null],
				access: $repo->access
			);
			$branch = (string)($found['data']['default_branch'] ?? '');
			if ($found['ok'] === true && $branch !== '') {
				return $branch;
			}
		}

		return 'main';
	}//end resolveDefaultBranch()

	/**
	 * Persist a `commitSha` (+ optional `sourceRef`) onto a version without
	 * touching its manifest (so the content auto-bump does not fire).
	 *
	 * @param array<string,mixed> $version The version object.
	 * @param string $commitSha The commit SHA to stamp.
	 * @param string|null $sourceRef Optional source ref to stamp.
	 *
	 * @return void
	 */
	private function stampVersionProvenance(array $version, string $commitSha, ?string $sourceRef): void {
		$version['commitSha'] = $commitSha;
		if ($sourceRef !== null) {
			$version['sourceRef'] = $sourceRef;
		}

		try {
			$this->objectService->saveObject(
				object: $version,
				options: new ObjectSaveOptions(target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::VERSION_SCHEMA))
			);
		} catch (Throwable $e) {
			$this->logger->warning('Buildiq GitHub sync: could not stamp commitSha: ' . $e->getMessage());
		}
	}//end stampVersionProvenance()

	/**
	 * Stamp a finished push: the commit on the version, and the sha with its
	 * linkage on the Application.
	 *
	 * @param array<string,mixed> $application The Application object.
	 * @param array{version:array<string,mixed>,repo:array{owner:string,name:string,branch:string},sha:string} $pushed The version, its
	 *        repo and the commit sha.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/github-app-sync/spec.md#scenario-status-reports-the-linked-repo-and-provenance
	 */
	private function stampPushed(array $application, array $pushed): void {
		$this->stampVersionProvenance(version: $pushed['version'], commitSha: $pushed['sha'], sourceRef: null);
		$this->stampSyncSha(
			application: $application,
			stamp: ['repo' => $pushed['repo'], 'field' => 'lastPushedSha', 'sha' => $pushed['sha']]
		);
	}//end stampPushed()

	/**
	 * Record on the Application the sha a push or pull left it at, with the
	 * linkage that sha belongs to (a push to a new repo has just changed it).
	 * Nothing is stored without a sha.
	 *
	 * @param array<string,mixed> $application The Application object.
	 * @param array{repo:array{owner:string,name:string,branch:string},field:string,sha:string|null} $stamp The repo,
	 *        `lastPushedSha` or `lastPulledSha`, and the commit sha.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/github-app-sync/spec.md#scenario-status-reports-the-linked-repo-and-provenance
	 */
	private function stampSyncSha(array $application, array $stamp): void {
		if ($stamp['sha'] === null || $stamp['sha'] === '') {
			return;
		}

		$application['githubRepo'] = ['owner' => $stamp['repo']['owner'], 'name' => $stamp['repo']['name']];
		$application['githubDefaultBranch'] = $stamp['repo']['branch'];
		$application[$stamp['field']] = $stamp['sha'];
		$this->saveApplication(application: $application);
	}//end stampSyncSha()

	/**
	 * Persist the Application object (linkage write).
	 *
	 * @param array<string,mixed> $application The Application object.
	 *
	 * @return void
	 */
	private function saveApplication(array $application): void {
		try {
			$this->objectService->saveObject(
				object: $application,
				options: new ObjectSaveOptions(target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::APPLICATION_SCHEMA))
			);
		} catch (Throwable $e) {
			$this->logger->warning('Buildiq GitHub sync: could not persist linkage: ' . $e->getMessage());
		}
	}//end saveApplication()

	/**
	 * Route a single JSON call through the credential broker.
	 *
	 * @param array{method:string,path:string,body:array<string,mixed>|null} $request HTTP method, GitHub-relative path and optional JSON body.
	 * @param BrokerAccess $access The broker credential and its owner.
	 *
	 * @return array{ok:bool,denied:bool,status:int,data:array<string,mixed>}
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) TokenScrubber is a pure text function with no collaborators.
	 */
	private function brokerJson(array $request, BrokerAccess $access): array {
		$method = (string)$request['method'];
		$path = (string)$request['path'];

		try {
			$response = $this->broker->sendJson(request: $request, access: $access);
		} catch (Throwable $e) {
			// At `debug` this is invisible on any instance running a normal
			// loglevel, which leaves an operator with a bare 502 and nothing to
			// go on. The exception message is the whole diagnosis; log it.
			$this->logger->warning(
				'Buildiq GitHub sync: broker call failed for ' . $method . ' ' . $path
				. ' — ' . get_class($e) . ': ' . TokenScrubber::scrub(message: $e->getMessage())
			);
			return ['ok' => false, 'denied' => true, 'status' => 0, 'data' => []];
		}//end try

		$status = (int)($response['status'] ?? 0);
		$decoded = json_decode((string)($response['body'] ?? ''), true);
		if (is_array($decoded) === false) {
			$decoded = [];
		}

		if ($status < 200 || $status >= 300) {
			// GitHub's own message is precise and actionable ("Resource not
			// accessible by personal access token", "Not Found", a rate-limit
			// notice); discarding it and reporting only `github_unreachable`
			// sends the reader at the network instead of the real cause.
			$this->logger->warning(
				'Buildiq GitHub sync: ' . $method . ' ' . $path . ' returned ' . $status
				. ' — ' . substr(TokenScrubber::scrub(message: (string)($response['body'] ?? '')), 0, 300)
			);
		}

		return [
			'ok' => ($status >= 200 && $status < 300),
			'denied' => false,
			'status' => $status,
			'data' => $decoded,
		];
	}//end brokerJson()

	/**
	 * Map a failed broker result to the right generic outcome (denied vs transport).
	 *
	 * @param array{ok:bool,denied:bool,status:int,data:array<string,mixed>} $result The broker result.
	 *
	 * @return string
	 */
	private function brokerFailureOutcome(array $result): string {
		if ($result['denied'] === true) {
			return self::OUTCOME_BROKER_DENIED;
		}

		// A 403 from GitHub is a permissions answer, not a transport failure.
		// The common case is a token without the `workflow` permission: the
		// generated scaffold ships `.github/workflows/*`, and GitHub refuses the
		// whole tree with "Resource not accessible by personal access token".
		// Reporting that as "unreachable" is what makes it hard to diagnose.
		if ($result['status'] === 403) {
			return self::OUTCOME_FORBIDDEN;
		}

		return self::OUTCOME_UNREACHABLE;
	}//end brokerFailureOutcome()

	/**
	 * The app's stored default branch, defaulting to `main`.
	 *
	 * @param array<string,mixed> $application The Application object.
	 *
	 * @return string
	 */
	private function branchOf(array $application): string {
		$branch = trim((string)($application['githubDefaultBranch'] ?? ''));
		if ($branch === '') {
			return 'main';
		}

		return $branch;
	}//end branchOf()

	/**
	 * Generate a unique kebab-case draft version slug for a pull.
	 *
	 * @return string
	 */
	private function draftVersionSlug(): string {
		return 'pull-' . date('Ymd-His') . '-' . substr(bin2hex(random_bytes(2)), 0, 4);
	}//end draftVersionSlug()

	/**
	 * Extract the UUID/id from an object array.
	 *
	 * @param array<string,mixed> $object The object array.
	 *
	 * @return string
	 */
	private function uuidOf(array $object): string {
		$self = ($object['@self'] ?? null);
		if (is_array($self) === true && (string)($self['id'] ?? '') !== '') {
			return (string)$self['id'];
		}

		return (string)($object['id'] ?? ($object['uuid'] ?? ''));
	}//end uuidOf()
}//end class
