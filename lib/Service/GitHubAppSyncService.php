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
use OCA\Buildiq\Kernel\Values\AppPushRequest;
use OCA\Buildiq\Kernel\Values\BrokeredRepo;
use OCA\Buildiq\Kernel\Values\RepoSource;
use OCA\Buildiq\Service\GitHub\AppRepoPuller;
use OCA\Buildiq\Service\GitHub\AppRepoPusher;
use OCA\Buildiq\Service\GitHub\AppSyncRecords;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Owner round-trip (link/push/pull) routing every GitHub write through the broker.
 *
 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
 */
class GitHubAppSyncService implements GitHubAppSyncServiceInterface {
	/**
	 * The Application and ApplicationVersion reads and stamps.
	 *
	 * @var AppSyncRecords
	 */
	private readonly AppSyncRecords $records;

	/**
	 * Commits an app version or a template to its repository.
	 *
	 * @var AppRepoPusher
	 */
	private readonly AppRepoPusher $pusher;

	/**
	 * Turns the linked repo into a new draft version.
	 *
	 * @var AppRepoPuller
	 */
	private readonly AppRepoPuller $puller;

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
		GitHubCatalogService $catalogService,
		AppChannelApplier $channelApplier,
		LoggerInterface $logger,
		ContainerInterface $container,
	) {
		$this->records = new AppSyncRecords(store: $store, logger: $logger);
		$this->pusher  = new AppRepoPusher(serializer: $codec->serializer, records: $this->records, logger: $logger, container: $container);
		$this->puller  = new AppRepoPuller(
			catalogService: $catalogService, parser: $codec->parser, channelApplier: $channelApplier, records: $this->records, store: $store, logger: $logger
		);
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
		return $this->pusher->isBrokerAvailable();
	}//end isBrokerAvailable()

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

		return $this->pusher->push(application: $application, request: $request);
	}//end push()

	/**
	 * Publish a template to its own repository through the broker (idempotent).
	 *
	 * @param array<string,mixed> $template The template to publish.
	 * @param BrokeredRepo $repo The org, repo name, visibility and access.
	 *
	 * @return array<string,mixed> `{outcome, ...}` — outcome `ok` carries `commitSha`/`branch`/`repoUrl`.
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 */
	#[\Override]
	public function publishTemplate(array $template, BrokeredRepo $repo): array {
		if ($this->isBrokerAvailable() === false) {
			return ['outcome' => self::OUTCOME_BROKER_UNAVAILABLE];
		}

		return $this->pusher->publishTemplate(template: $template, repo: $repo);
	}//end publishTemplate()

	/**
	 * Load an Application object by slug (org-wide; RBAC gating is the caller's job).
	 *
	 * @param string $slug The Application slug.
	 *
	 * @return array<string,mixed>|null The Application object, or null when absent.
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 */
	#[\Override]
	public function loadApplicationBySlug(string $slug): ?array {
		return $this->records->applicationBySlug(slug: $slug);
	}//end loadApplicationBySlug()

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
		$branch = 'main';
		if ($this->isBrokerAvailable() === true) {
			$branch = $this->pusher->defaultBranch(repo: $repo);
		}

		$linkage = ['owner' => $repo->target->org, 'name' => $repo->target->repo];

		$application['githubRepo'] = $linkage;
		$application['githubDefaultBranch'] = $branch;
		$this->records->saveApplication(application: $application);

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
	 */
	#[\Override]
	public function pull(
		array $application,
		string $ref,
		?string $credentialId,
		?string $actingUserId,
	): array {
		$linked = $this->records->linkedRepo(application: $application);
		if (isset($linked['outcome']) === true) {
			return $linked;
		}

		$source = new RepoSource(owner: $linked['owner'], repo: $linked['name'], ref: $ref, credentialId: $credentialId);
		return $this->puller->pull(application: $application, request: ['linked' => $linked, 'source' => $source, 'actingUserId' => $actingUserId]);
	}//end pull()

}//end class
