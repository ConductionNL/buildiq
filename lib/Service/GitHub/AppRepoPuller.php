<?php

/**
 * Buildiq App Repo Puller
 *
 * The pull half of the GitHub round-trip: fetches the linked repository, parses
 * it strictly, writes a NEW draft ApplicationVersion with its own draft register
 * and cloned companion schemas, and applies the repo's v2 channels. It never
 * touches `productionVersion` or any published version.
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

use OCA\Buildiq\Exception\AppRepoParseException;
use OCA\Buildiq\Kernel\Contracts\GitHubAppSyncServiceInterface;
use OCA\Buildiq\Kernel\Values\LocalApplicationRef;
use OCA\Buildiq\Kernel\Values\RepoSource;
use OCA\Buildiq\Service\AppChannelApplier;
use OCA\Buildiq\Service\AppRepoParser;
use OCA\Buildiq\Service\ApplicationVersionService;
use OCA\Buildiq\Service\GitHubCatalogService;
use OCA\Buildiq\Service\RegisterStore;
use Psr\Log\LoggerInterface;

/**
 * Turns the linked GitHub repo into a new draft version of the application.
 *
 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
 */
final class AppRepoPuller {
	/**
	 * Provisions the draft register and its companion schemas.
	 *
	 * @var DraftRegisterProvisioner
	 */
	private readonly DraftRegisterProvisioner $draftRegister;

	/**
	 * Constructor.
	 *
	 * @param GitHubCatalogService $catalogService Repo fetch + commit-sha resolution.
	 * @param AppRepoParser $parser Repo file map → clone-seam array.
	 * @param AppChannelApplier $channelApplier Applies the v2 repo channels.
	 * @param AppSyncRecords $records The Application and ApplicationVersion reads and stamps.
	 * @param RegisterStore $store OpenRegister's register and schema mappers, for the draft register.
	 * @param LoggerInterface $logger PSR logger (secret-free diagnostics only).
	 *
	 * @return void
	 */
	public function __construct(
		private readonly GitHubCatalogService $catalogService,
		private readonly AppRepoParser $parser,
		private readonly AppChannelApplier $channelApplier,
		private readonly AppSyncRecords $records,
		RegisterStore $store,
		LoggerInterface $logger,
	) {
		$this->draftRegister = new DraftRegisterProvisioner(registerMapper: $store->registerMapper, schemaMapper: $store->schemaMapper, logger: $logger);
	}//end __construct()

	/**
	 * Fetch and strictly parse the linked repo, then create a NEW draft version from it.
	 *
	 * @param array<string,mixed> $application The owner-gated Application object.
	 * @param array{linked:array{owner:string,name:string,branch:string},ref:string,credentialId:?string,actingUserId:?string} $request The pull.
	 *        `linked` is the repo the application is linked to, `ref` and `credentialId` say what to pull and with which
	 *        credential (broker path for private repos), `actingUserId` is the session UID (broker identity).
	 *
	 * @return array<string,mixed> `{outcome, ...}` — outcome `ok` carries the new draft version.
	 *
	 * @throws AppRepoParseException On a strict-parse failure (caller surfaces the code + file).
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 */
	public function pull(array $application, array $request): array {
		$source   = self::sourceOf(request: $request);
		$template = $this->fetchTemplate(request: $request, source: $source);
		if ($template === null) {
			return ['outcome' => GitHubAppSyncServiceInterface::OUTCOME_UNREACHABLE];
		}

		$pulled = ['application' => $application, 'source' => $source, 'actingUserId' => $request['actingUserId']];
		$draft  = $this->persistDraft(template: $template, pulled: $pulled);
		$stamp  = ['repo' => $request['linked'], 'field' => 'lastPulledSha', 'sha' => $draft['commitSha']];
		$this->records->stampSyncSha(application: $application, stamp: $stamp);

		// Apply the app-repo-format-v2 channels through the SAME applier the shop
		// install path uses. Before this call, pull() persisted the manifest and
		// discarded the registers, connectors, automations and skills the repo
		// carried — a complete, silent failure of what the format is for.
		$local    = new LocalApplicationRef(uuid: $draft['payload']['application'], slug: $draft['appSlug']);
		$channels = $this->channelApplier->apply(template: $template, source: $source, actingUserId: $request['actingUserId'], local: $local);

		return $this->pullResult(draft: $draft, channels: $channels);
	}//end pull()

	/**
	 * The repo, ref and credential a pull reads from.
	 *
	 * @param array{linked:array{owner:string,name:string,branch:string},ref:string,credentialId:?string,actingUserId:?string} $request
	 *        As pull() takes it.
	 *
	 * @return RepoSource
	 */
	private static function sourceOf(array $request): RepoSource {
		$linked = $request['linked'];

		return new RepoSource(owner: $linked['owner'], repo: $linked['name'], ref: $request['ref'], credentialId: $request['credentialId']);
	}//end sourceOf()

	/**
	 * Fetch the linked repo and strictly parse it, or null when the repo cannot be reached.
	 *
	 * @param array{linked:array{owner:string,name:string,branch:string},ref:string,credentialId:?string,actingUserId:?string} $request
	 *        As pull() takes it.
	 * @param RepoSource $source The repo, ref and credential to fetch with.
	 *
	 * @return array<string,mixed>|null The parsed clone-seam array.
	 *
	 * @throws AppRepoParseException On a strict-parse failure (caller surfaces the code + file).
	 */
	private function fetchTemplate(array $request, RepoSource $source): ?array {
		$files = $this->catalogService->fetchRepoFiles(source: $source, actingUserId: $request['actingUserId']);
		if ($files === []) {
			return null;
		}

		// Strict, all-or-nothing (throws AppRepoParseException, surfaced by the controller).
		return $this->parser->parse(files: $files, repo: ['owner' => $request['linked']['owner'], 'name' => $request['linked']['name']]);
	}//end fetchTemplate()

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
			'versionUuid' => $this->records->saveDraftVersion(payload: $payload, commitSha: $commitSha),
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
		return $this->draftRegister->reconcileCompanionSchemas(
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
			'application' => $this->records->uuidOf(object: $facts['application']),
			'sourceRef' => $facts['ref'],
		];
	}//end draftPayload()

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
			'outcome' => GitHubAppSyncServiceInterface::OUTCOME_OK,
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
		$manifest = $this->draftRegister->rewriteSchemaRefs(node: $template['manifest'], map: $rewriteMap);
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
	 * Generate a unique kebab-case draft version slug for a pull.
	 *
	 * @return string
	 */
	private function draftVersionSlug(): string {
		return 'pull-' . date('Ymd-His') . '-' . substr(bin2hex(random_bytes(2)), 0, 4);
	}//end draftVersionSlug()
}//end class
