<?php

/**
 * Buildiq AppRepoSerializer
 *
 * Turns a local Application object + a chosen ApplicationVersion object into the
 * ordered set of GitHub app-repo files (github-app-repo-format REQ-GARF-006): the
 * `openbuild-app.json` descriptor, `manifest.json` (the version's manifest blob
 * verbatim), one `schemas/<slug>.json` per companion schema of the app's per-app
 * register, and an optional `README.md`. Pure transformation — it reads the
 * companion schemas from the app's per-app OpenRegister register but performs NO
 * network I/O and NO OpenRegister writes.
 *
 * Every emitted JSON file is canonicalised (recursively sorted keys, stable
 * indentation, trailing newline) and files are emitted in a deterministic order
 * (descriptor, manifest, `schemas/*` sorted by slug, then README) so that
 * re-serialising an unchanged app yields a byte-identical file set — stable diffs
 * for the blob-by-blob tree push in github-app-sync.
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
 * @spec openspec/changes/archive/2026-11-21-github-app-repo-format/specs/github-app-repo-format/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Contract\RegisterSlugResolverInterface;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Serialises an Application + ApplicationVersion into the canonical repo layout.
 *
 * @spec openspec/changes/archive/2026-11-21-github-app-repo-format/specs/github-app-repo-format/spec.md
 */
class AppRepoSerializer {
	/**
	 * The layout version stamped on every emitted descriptor.
	 *
	 * 2.0 (app-repo-format-v2) adds the data-registers, connectors, automations
	 * and skills channels. `AppRepoParser` still accepts 1.0 unchanged.
	 */
	public const FORMAT_VERSION = '2.0';

	/**
	 * The OpenRegister register Integriq's configuration objects live in.
	 *
	 * Integriq was re-platformed onto OpenRegister — it has no `lib/Db` and
	 * no `openconnector_*` tables — so its Sources/Mappings/Synchronizations/Jobs
	 * are ordinary OR objects. Reading them here is therefore an OR read, NOT a
	 * cross-app PHP dependency (ADR-022).
	 *
	 * The CANONICAL slug, which is not what the read uses: Integriq's per-instance
	 * repair step renames this register from `openconnector`, so both names are
	 * live across the estate. Resolve it through
	 * {@see RegisterSlugResolverInterface} and read with the answer, because
	 * reading with a slug this instance does not carry returns zero rows, not an
	 * error.
	 *
	 * @var string
	 */
	private const CONNECTOR_REGISTER = 'integriq';

	/**
	 * The connector kinds an application may declare. `endpoint` and `rule` are
	 * deliberately excluded: an endpoint is instance-facing surface, and a rule
	 * belongs to the automations channel.
	 *
	 * @var array<int,string>
	 */
	private const CONNECTOR_KINDS = ['source', 'mapping', 'synchronization', 'job'];

	/**
	 * Maximum entries collected per channel, so one application cannot declare
	 * the whole instance into its repository.
	 *
	 * @var int
	 */
	private const MAX_CHANNEL_ENTRIES = 256;

	/**
	 * Constructor.
	 *
	 * @param RegisterMapper $registerMapper Resolves the app's per-app register by slug.
	 * @param SchemaMapper $schemaMapper Resolves companion schema definitions by id.
	 * @param LoggerInterface $logger PSR logger (server-side diagnostics only).
	 * @param TemplateRepoSerializer $templateSerializer Serialises a seeded template into the same repo layout.
	 * @param RegisterSlugResolverInterface $slugResolver Which slug the connector register answers to on THIS
	 *                                                    instance. Required, not nullable: the only fallback a
	 *                                                    null would leave is the literal it replaces.
	 * @param ObjectServiceInterface|null $objectService Reads connector + automation objects (app-repo-format-v2).
	 *                                                   Nullable so the v1 construction shape still works and the
	 *                                                   new channels simply collect nothing when it is absent.
	 * @param FlowAgentChannelCollector|null $flowAgentCollector Resolves an application's bound flows
	 *                                                           and the agents that point at it, adapted into the
	 *                                                           `path => contents` map convention this class uses
	 *                                                           everywhere else. Nullable so the v1 construction shape
	 *                                                           and every existing test still build without it,
	 *                                                           degrading the flows and agents channels to empty exactly
	 *                                                           like `objectService` absent degrades connectors/automations.
	 * @param AppRepoPayloadSafety $payloadSafety Path-safety and secret-redaction primitives, stateless
	 *                                            so a default instance is safe to construct here — every
	 *                                            existing caller and test keeps building this class
	 *                                            without naming it.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly RegisterMapper $registerMapper,
		private readonly SchemaMapper $schemaMapper,
		private readonly LoggerInterface $logger,
		private readonly TemplateRepoSerializer $templateSerializer,
		private readonly RegisterSlugResolverInterface $slugResolver,
		private readonly ?ObjectServiceInterface $objectService = null,
		private readonly ?FlowAgentChannelCollector $flowAgentCollector = null,
		private readonly AppRepoPayloadSafety $payloadSafety = new AppRepoPayloadSafety(),
	) {
	}//end __construct()

	/**
	 * Serialise an Application + chosen ApplicationVersion into a repo file map.
	 *
	 * @param array<string,mixed> $application The Application object (jsonSerialize shape).
	 * @param array<string,mixed> $version The chosen ApplicationVersion object.
	 *
	 * @return array<string,string> Ordered `path => contents` map (canonical JSON + README).
	 *
	 * @spec openspec/changes/archive/2026-11-21-github-app-repo-format/specs/github-app-repo-format/spec.md
	 * @SuppressWarnings(PHPMD.StaticAccess) RepoDescriptor is a pure function with no collaborators.
	 */
	public function serialize(array $application, array $version): array {
		$slug = (string)($application['slug'] ?? '');
		$manifest = [];
		if (is_array($version['manifest'] ?? null) === true) {
			$manifest = $version['manifest'];
		}

		// App-repo-format-v2 channels. Every collector is TOTAL — a missing or
		// unreadable source yields no entries and a debug log, never an
		// exception, so serialisation never becomes the thing that blocks a
		// publish. The counter-measure against that silently producing an
		// empty artefact is the descriptor's channel counts, below.
		$channels = $this->collectChannels(
			application: $application,
			slug: $slug,
			versionRegister: trim((string)($version['register'] ?? ''))
		);

		$files = [];
		$files['openbuild-app.json'] = $this->encode(
			data: $this->buildDescriptor(
				application: $application,
				version: $version,
				manifest: $manifest,
				channels: $this->descriptorChannelCounts(channels: $channels)
			)
		);
		$files['manifest.json'] = $this->encode(data: RepoDescriptor::publishableManifest(manifest: $manifest));

		$this->appendChannelFiles(files: $files, channels: $channels);

		$readme = $this->buildReadme(application: $application);
		if ($readme !== null) {
			$files['README.md'] = $readme;
		}

		return $files;
	}//end serialize()

	/**
	 * Run every channel collector once, so `serialize()` only orchestrates.
	 *
	 * @param array<string,mixed> $application The Application object.
	 * @param string $slug The Application slug.
	 * @param string $versionRegister The register the published version names.
	 *
	 * @return array<string,mixed> Every collector's raw output, keyed by channel.
	 */
	private function collectChannels(array $application, string $slug, string $versionRegister = ''): array {
		$companions = $this->companionSchemas(slug: $slug, versionRegister: $versionRegister);
		ksort($companions);

		$dataRegisters = $this->collectDataRegisters(application: $application);
		$connectors = $this->collectConnectors(application: $application);
		$automations = $this->collectAutomations(slug: $slug);
		$flowsAndAgents = $this->collectFlowsAndAgents(application: $application);
		ksort($dataRegisters);
		ksort($automations);

		return [
			'companions' => $companions,
			'dataRegisters' => $dataRegisters,
			'connectors' => $connectors,
			'automations' => $automations,
			'flowsAndAgents' => $flowsAndAgents,
		];
	}//end collectChannels()

	/**
	 * The per-channel entry counts the descriptor records — see
	 * `buildDescriptor()`'s own note on why an empty channel must stay visible.
	 *
	 * @param array<string,mixed> $channels {@see collectChannels()}'s output.
	 *
	 * @return array<string,mixed> The descriptor `channels` block.
	 */
	private function descriptorChannelCounts(array $channels): array {
		$connectors = $channels['connectors'];
		$flowsAndAgents = $channels['flowsAndAgents'];

		return [
			'schemas' => count($channels['companions']),
			'dataRegisters' => count($channels['dataRegisters']),
			'connectors' => [
				'declared' => $connectors['declaredCount'],
				'resolved' => $connectors['resolvedCount'],
				'stripped' => $connectors['strippedCount'],
				'missing' => $connectors['missingCount'],
			],
			'automations' => count($channels['automations']),
			'flows' => [
				'declared' => $flowsAndAgents['declaredFlows'],
				'exported' => count($flowsAndAgents['flows']),
				'skipped' => count($flowsAndAgents['skipped']),
			],
			'agents' => count($flowsAndAgents['agents']),
		];
	}//end descriptorChannelCounts()

	/**
	 * Write every channel's entries into the file map, in the deterministic
	 * order the class docblock promises (a stable diff for the tree push).
	 *
	 * @param array<string,string> $files IN/OUT: the file map.
	 * @param array<string,mixed> $channels {@see collectChannels()}'s output.
	 *
	 * @return void
	 */
	private function appendChannelFiles(array &$files, array $channels): void {
		foreach ($channels['companions'] as $schemaSlug => $blob) {
			$files['schemas/' . $schemaSlug . '.json'] = $this->encode(data: $blob);
		}

		foreach ($channels['dataRegisters'] as $registerSlug => $blob) {
			$files['data-registers/' . $registerSlug . '.json'] = $this->encode(data: $blob);
		}

		$connectorFiles = $channels['connectors']['files'];
		ksort($connectorFiles);
		foreach ($connectorFiles as $path => $blob) {
			$files['connectors/' . $path] = $this->encode(data: $blob);
		}

		foreach ($channels['automations'] as $automationSlug => $blob) {
			$files['automations/' . $automationSlug . '.json'] = $this->encode(data: $blob);
		}

		$flowFiles = $channels['flowsAndAgents']['flows'];
		ksort($flowFiles);
		foreach ($flowFiles as $flowUuid => $blob) {
			$files['flows/' . $flowUuid . '.json'] = $this->encode(data: $blob);
		}

		$agentFiles = $channels['flowsAndAgents']['agents'];
		ksort($agentFiles);
		foreach ($agentFiles as $agentUuid => $blob) {
			$files['agents/' . $agentUuid . '.json'] = $this->encode(data: $blob);
		}
	}//end appendChannelFiles()

	/**
	 * Collect the shared data registers this application binds, as schema
	 * definitions only — never objects (the locked scope is full config
	 * fidelity, no data).
	 *
	 * @param array<string,mixed> $application The Application object.
	 *
	 * @return array<string,array<string,mixed>> Register blobs keyed by register slug.
	 *
	 * @spec openspec/changes/archive/2026-10-07-app-repo-format-v2/specs/github-app-repo-format/spec.md#requirement-a-published-repository-carries-the-app-s-whole-configuration
	 */
	private function collectDataRegisters(array $application): array {
		$bindings = ($application['dataRegisters'] ?? []);
		if (is_array($bindings) === false) {
			return [];
		}

		$out = [];
		foreach ($bindings as $binding) {
			if (is_array($binding) === false || count($out) >= self::MAX_CHANNEL_ENTRIES) {
				continue;
			}

			$registerSlug = (string)($binding['register'] ?? '');
			if ($this->payloadSafety->isSafeSlug(slug: $registerSlug) === false) {
				$this->logger->warning(
					'Buildiq AppRepoSerializer: rejected unsafe data-register slug.',
					['slug' => $registerSlug]
				);
				continue;
			}

			try {
				$register = $this->registerMapper->find($registerSlug, _multitenancy: false);
			} catch (Throwable $e) {
				$this->logger->debug(
					'Buildiq AppRepoSerializer: bound data register "' . $registerSlug . '" not resolvable: ' . $e->getMessage()
				);
				continue;
			}

			$out[$registerSlug] = [
				'slug' => $registerSlug,
				'title' => (string)$register->getTitle(),
				'label' => (string)($binding['label'] ?? ''),
				'schemas' => $this->registerSchemaDefinitions(schemaIds: (array)$register->getSchemas()),
			];
		}//end foreach

		return $out;
	}//end collectDataRegisters()

	/**
	 * The schema definitions of a register's schemas, keyed and sorted by slug.
	 * A schema that cannot be read, or has no slug, is left out.
	 *
	 * @param array<int|string,mixed> $schemaIds The register's schema ids.
	 *
	 * @return array<string,array<string,mixed>> Schema definitions keyed by slug.
	 */
	private function registerSchemaDefinitions(array $schemaIds): array {
		$schemas = [];
		foreach ($schemaIds as $schemaId) {
			try {
				$schema = $this->schemaMapper->find($schemaId, _multitenancy: false);
			} catch (Throwable $e) {
				continue;
			}

			$schemaSlug = $schema->getSlug();
			if ($schemaSlug === '') {
				continue;
			}

			$schemaVersion = (string)$schema->getVersion();
			if ($schemaVersion === '') {
				$schemaVersion = '0.1.0';
			}

			$schemas[$schemaSlug] = [
				'slug' => $schemaSlug,
				'title' => (string)$schema->getTitle(),
				'description' => (string)$schema->getDescription(),
				'version' => $schemaVersion,
				'type' => 'object',
				'required' => array_values((array)$schema->getRequired()),
				'properties' => (array)$schema->getProperties(),
			];
		}//end foreach

		ksort($schemas);

		return $schemas;
	}//end registerSchemaDefinitions()

	/**
	 * Collect the OpenConnector configuration this application EXPLICITLY declares.
	 *
	 * Declared entries are exported as declared. The objects a declared entry
	 * DIRECTLY references (a synchronization's source, mapping and target) are
	 * additionally resolved — ONE level only, never a transitive graph walk —
	 * because a synchronization without its source installs into something that
	 * cannot run. Declared and resolved counts are reported separately so
	 * "explicit" stays honest.
	 *
	 * @param array<string,mixed> $application The Application object.
	 *
	 * @return array{files:array<string,array<string,mixed>>,declaredCount:int,resolvedCount:int,strippedCount:int,missingCount:int}
	 *
	 * @spec openspec/specs/github-app-repo-format/spec.md#requirement-connectors-are-declared-explicitly-never-inferred
	 */
	private function collectConnectors(array $application): array {
		$run = new ConnectorExportRun();
		$bindings = ($application['connectors'] ?? []);
		if (is_array($bindings) === false || $this->objectService === null) {
			return $run->summary();
		}

		foreach ($bindings as $binding) {
			$this->exportDeclaredConnector(run: $run, binding: $binding);
		}

		return $run->summary();

	}//end collectConnectors()

	/**
	 * Export one declared connector binding and the objects it directly references.
	 *
	 * A binding that does not resolve is counted, not silently skipped:
	 * "declared 25, missing 25" is a diagnosable artefact; "declared 0" is
	 * indistinguishable from an app that declared nothing, which is how a lookup
	 * bug hid here once already.
	 *
	 * @param ConnectorExportRun $run     The export in progress.
	 * @param mixed              $binding One entry of the Application's `connectors` list.
	 *
	 * @return void
	 */
	private function exportDeclaredConnector(ConnectorExportRun $run, mixed $binding): void {
		if (is_array($binding) === false || count($run->files) >= self::MAX_CHANNEL_ENTRIES) {
			return;
		}

		$reference = ConnectorReference::fromBinding(binding: $binding);
		if ($this->isSafeBinding(reference: $reference) === false) {
			return;
		}

		$this->exportDeclaredReference(run: $run, reference: $reference);

	}//end exportDeclaredConnector()

	/**
	 * Export the connector a safe declared binding names, then its direct references.
	 *
	 * @param ConnectorExportRun $run       The export in progress.
	 * @param ConnectorReference $reference The declared binding's reference.
	 *
	 * @return void
	 */
	private function exportDeclaredReference(ConnectorExportRun $run, ConnectorReference $reference): void {
		$located = $this->locateConnector(reference: $reference);
		if ($located === null) {
			$run->missing++;
			return;
		}

		// Deduped on the object's OWN resolved identity here too, not only on the
		// reference path: a synchronization binding processed EARLIER can resolve
		// this exact object first via its slug-shaped sourceId and already have
		// written it under a different filename (live-verified:
		// `norway-doffin.json` AND `bc2d32cc-….json` both present for one object
		// before this check existed).
		if ($this->addConnector(run: $run, located: $located) === true) {
			$run->declared++;
			// ONE level of dependency resolution, and no further.
			$run->resolved += $this->collectDirectReferences(run: $run, located: $located);
		}

	}//end exportDeclaredReference()

	/**
	 * Whether a declared binding names an exportable kind and a well-formed UUID.
	 *
	 * @param ConnectorReference $reference The declared binding's reference.
	 *
	 * @return bool False (after a warning) when the binding is rejected.
	 */
	private function isSafeBinding(ConnectorReference $reference): bool {
		if (in_array($reference->kind, self::CONNECTOR_KINDS, true) === false || $this->payloadSafety->isSafeUuid(uuid: $reference->uuid) === false) {
			$this->logger->warning(
				'Buildiq AppRepoSerializer: rejected unsafe connector binding.',
				['kind' => $reference->kind, 'uuid' => $reference->uuid]
			);
			return false;
		}

		return true;

	}//end isSafeBinding()

	/**
	 * Export the objects one declared connector DIRECTLY references — one level,
	 * never a transitive graph walk.
	 *
	 * A synchronization without its source, mapping and target installs into
	 * something that cannot run, so those are pulled in alongside the declared
	 * entry. What they in turn reference is NOT followed — one level is the
	 * contract. A resolved object counts against the SAME MAX_CHANNEL_ENTRIES
	 * budget and dedupes against the SAME declared entries as its caller.
	 *
	 * @param ConnectorExportRun $run     The export in progress.
	 * @param LocatedConnector   $located The declared entry.
	 *
	 * @return int How many referenced objects were newly exported.
	 */
	private function collectDirectReferences(ConnectorExportRun $run, LocatedConnector $located): int {
		$resolved = 0;

		foreach ($this->directReferences(kind: $located->reference->kind, object: $located->object) as $refKind => $refUuids) {
			foreach ($refUuids as $refUuid) {
				if (count($run->files) >= self::MAX_CHANNEL_ENTRIES) {
					continue;
				}

				if ($this->exportReferencedConnector(run: $run, reference: new ConnectorReference(kind: $refKind, uuid: $refUuid)) === true) {
					$resolved++;
				}
			}
		}

		return $resolved;
	}//end collectDirectReferences()

	/**
	 * Resolve, dedupe and export ONE referenced connector object.
	 *
	 * Split out of {@see collectDirectReferences()} so "which references do we
	 * follow" and "is this object safe, real and not already exported" read apart.
	 *
	 * @param ConnectorExportRun $run       The export in progress.
	 * @param ConnectorReference $reference The reference as authored — a UUID *or* a slug.
	 *
	 * @return bool True when this call added a new file to the export.
	 */
	private function exportReferencedConnector(ConnectorExportRun $run, ConnectorReference $reference): bool {
		if ($this->payloadSafety->isSafeUuid(uuid: $reference->uuid) === false && $this->payloadSafety->isSafeSlug(slug: $reference->uuid) === false) {
			return false;
		}

		$located = $this->locateConnector(reference: $reference);
		if ($located === null) {
			return false;
		}

		return $this->addConnector(run: $run, located: $located);
	}//end exportReferencedConnector()

	/**
	 * Look a referenced connector object up, with the identity it dedupes on.
	 *
	 * Keyed on the object's OWN resolved identity ({@see findConnector()}'s
	 * `$resolvedUuid` out-param), never the raw reference: a synchronization's
	 * `sourceId` is commonly a SLUG ("tenderned") while a declared binding's
	 * `uuid` is a real UUID, and two spellings of one identifier must dedupe to
	 * the SAME entry.
	 *
	 * @param ConnectorReference $reference The reference to resolve.
	 *
	 * @return LocatedConnector|null Null when the object does not resolve.
	 */
	private function locateConnector(ConnectorReference $reference): ?LocatedConnector {
		$resolvedUuid = null;
		$object = $this->findConnector(kind: $reference->kind, uuid: $reference->uuid, resolvedUuid: $resolvedUuid);
		if ($object === null) {
			return null;
		}

		$identity = (string)($resolvedUuid ?? '');
		if ($identity === '') {
			$identity = $reference->uuid;
		}

		return new LocatedConnector(reference: $reference, object: $object, identity: $identity);
	}//end locateConnector()

	/**
	 * Write a located connector into the export unless it is already there.
	 *
	 * @param ConnectorExportRun $run     The export in progress.
	 * @param LocatedConnector   $located The connector to write.
	 *
	 * @return bool True when this call added a new file to the export.
	 */
	private function addConnector(ConnectorExportRun $run, LocatedConnector $located): bool {
		if (isset($run->seen[$located->key()]) === true) {
			return false;
		}

		$reference = $located->reference;
		$name = $this->payloadSafety->connectorFileName(binding: $reference->binding, object: $located->object, uuid: $reference->uuid);

		$run->files[$reference->kind . '/' . $name . '.json'] = $this->payloadSafety->stripSecrets(data: $located->object, stripped: $run->stripped);
		$run->seen[$located->key()] = true;
		return true;
	}//end addConnector()

	/**
	 * Resolve one connector object by kind + UUID from the shared `openconnector`
	 * register.
	 *
	 * @param string $kind The connector kind.
	 * @param string $uuid The object UUID (or slug — `find(id:)` accepts either).
	 * @param string|null $resolvedUuid OUT: the object's OWN real UUID, read from
	 *                                  the ObjectEntity, never from its payload —
	 *                                  identity is OpenRegister metadata, not
	 *                                  authored data, so a caller deduping two
	 *                                  spellings of one reference MUST read it
	 *                                  here rather than from the returned array.
	 *
	 * @return array<string,mixed>|null The object payload, or null when absent.
	 */
	private function findConnector(string $kind, string $uuid, ?string &$resolvedUuid = null): ?array {
		$resolvedUuid = null;
		if ($this->objectService === null) {
			return null;
		}

		// Which slug the connector register carries HERE. Branching on the absence
		// is the point of the resolution type: reading with a canonical slug on an
		// instance that has not run Integriq's rename returns zero rows, which is
		// what a register holding nothing returns too.
		$registerSlug = $this->slugResolver->resolve(canonical: self::CONNECTOR_REGISTER);
		if ($registerSlug->isResolved() === false) {
			$this->logger->warning(
				'Buildiq AppRepoSerializer: the connector register is not on this instance under any of its '
				. 'known slugs (' . implode(', ', $registerSlug->candidates) . '), so declared connector "'
				. $kind . '/' . $uuid . '" could not be resolved.'
			);
			return null;
		}

		try {
			// Resolved with find(), NOT findAll(filters: ['uuid' => …]): a uuid is OpenRegister
			// METADATA, not an object property, so a filter on it matches nothing.
			// Resolved by UUID rather than slug because Integriq objects
			// overwhelmingly have no slug (measured live: 0 of 74 jobs, 1 of 291
			// mappings), so a slug lookup would miss most real ingestion.
			$found = $this->objectService->find(
				id: $uuid,
				options: new ObjectFindOptions(register: $registerSlug->slug, schema: $kind)
			);
		} catch (Throwable $e) {
			$this->logger->warning(
				'Buildiq AppRepoSerializer: declared connector "' . $kind . '/' . $uuid . '" could not be resolved: ' . $e->getMessage()
			);
			return null;
		}

		if ($found === null) {
			$this->logger->warning(
				'Buildiq AppRepoSerializer: declared connector "' . $kind . '/' . $uuid . '" does not exist.'
			);
			return null;
		}

		// `find()` answers with an ObjectEntityInterface (ADR-084), whose
		// getObject() is the object payload. The array branch this used to carry
		// was unreachable against that contract — the service never hands back a
		// bare array here — so it is gone rather than left as dead cover.
		$resolvedUuid = (string)$found->getUuid();
		return $found->getObject();
	}//end findConnector()

	/**
	 * The objects a connector directly references — one level, no graph walk.
	 *
	 * @param string $kind The declared entry's kind.
	 * @param array<string,mixed> $object The declared entry's payload.
	 *
	 * @return array<string,array<int,string>> Referenced UUIDs OR slugs keyed by
	 *                                         kind. A synchronization's `sourceId` /
	 *                                         `source_target_mapping` carry whichever
	 *                                         identifier the object was authored with
	 *                                         — measured live, sources are commonly
	 *                                         slug-referenced (`sourceId: "tenderned"`)
	 *                                         — so the caller must resolve either
	 *                                         shape (`find(id:)` accepts both).
	 */
	private function directReferences(string $kind, array $object): array {
		if ($kind !== 'synchronization') {
			return [];
		}

		$refs = ['source' => [], 'mapping' => []];

		foreach (['sourceId' => 'source', 'source_id' => 'source'] as $key => $refKind) {
			$value = (string)($object[$key] ?? '');
			if ($value !== '') {
				$refs[$refKind][] = $value;
			}
		}

		foreach (['sourceTargetMapping', 'source_target_mapping', 'sourceHashMapping', 'source_hash_mapping'] as $key) {
			$value = (string)($object[$key] ?? '');
			if ($value !== '') {
				$refs['mapping'][] = $value;
			}
		}

		return array_map(callback: 'array_unique', array: $refs);
	}//end directReferences()

	/**
	 * Collect the application's automations, selected by `applicationSlug`.
	 *
	 * @param string $slug The Application slug.
	 *
	 * @return array<string,array<string,mixed>> Automation blobs keyed by slug.
	 *
	 * @spec openspec/changes/archive/2026-10-07-app-repo-format-v2/specs/github-app-repo-format/spec.md#requirement-a-published-repository-carries-the-app-s-whole-configuration
	 */
	private function collectAutomations(string $slug): array {
		// Buildiq's own register is renamed from `openbuild` per instance, so resolve it like the connector register.
		$registerSlug = $this->slugResolver->resolve(canonical: 'buildiq');
		if ($slug === '' || $this->objectService === null || $registerSlug->isResolved() === false) {
			return [];
		}

		try {
			$results = $this->objectService->findAll(
				config: [
					'filters' => [
						'register' => $registerSlug->slug,
						'schema' => 'automation',
						'applicationSlug' => $slug,
					],
					'limit' => self::MAX_CHANNEL_ENTRIES,
				]
			);
		} catch (Throwable $e) {
			$this->logger->debug(
				'Buildiq AppRepoSerializer: automations for "' . $slug . '" not resolvable: ' . $e->getMessage()
			);
			return [];
		}

		return $this->automationsBySlug(results: (array)$results);
	}//end collectAutomations()

	/**
	 * The automation payloads found, keyed by slug; a result without a payload
	 * or with an unsafe slug is left out.
	 *
	 * @param array<int|string,mixed> $results The findAll results.
	 *
	 * @return array<string,array<string,mixed>> Automation blobs keyed by slug.
	 *
	 * @spec openspec/changes/archive/2026-10-07-app-repo-format-v2/specs/github-app-repo-format/spec.md#requirement-a-published-repository-carries-the-app-s-whole-configuration
	 */
	private function automationsBySlug(array $results): array {
		$out = [];
		foreach ($results as $result) {
			$payload = self::automationPayload(result: $result);
			if ($payload === null) {
				continue;
			}

			$automationSlug = (string)($payload['slug'] ?? '');
			if ($this->payloadSafety->isSafeSlug(slug: $automationSlug) === false) {
				continue;
			}

			$out[$automationSlug] = $payload;
		}

		return $out;
	}//end automationsBySlug()

	/**
	 * The payload of one findAll result: an entity's object, an array as is,
	 * null for anything else.
	 *
	 * @param mixed $result One findAll result.
	 *
	 * @return array<string,mixed>|null The payload.
	 *
	 * @spec openspec/changes/archive/2026-10-07-app-repo-format-v2/specs/github-app-repo-format/spec.md#requirement-a-published-repository-carries-the-app-s-whole-configuration
	 */
	private static function automationPayload(mixed $result): ?array {
		if (is_object($result) === true && method_exists($result, 'getObject') === true) {
			return (array)$result->getObject();
		}

		if (is_array($result) === true) {
			return $result;
		}

		return null;
	}//end automationPayload()

	/**
	 * Collect the application's bound flows and the agents that point at it.
	 *
	 * Delegated to {@see FlowAgentChannelCollector}, which adapts
	 * {@see FlowAndAgentExportBundler} — the same reader `ExportService` uses
	 * for the buildiq-exporter's standalone app scaffold — into the
	 * `path => contents` map convention every collector here returns.
	 *
	 * @param array<string,mixed> $application The Application object.
	 *
	 * @return array{flows:array<string,array<string,mixed>>,agents:array<string,array<string,mixed>>,declaredFlows:int,skipped:array<int,array<string,mixed>>}
	 *
	 * @spec openspec/changes/archive/2026-08-19-app-repo-format-flow-agent-export/specs/github-app-repo-format/spec.md#requirement-a-published-repository-carries-the-app-s-bound-flows-and-agents
	 */
	private function collectFlowsAndAgents(array $application): array {
		if ($this->flowAgentCollector === null) {
			return ['flows' => [], 'agents' => [], 'declaredFlows' => 0, 'skipped' => []];
		}

		return $this->flowAgentCollector->collect(application: $application);
	}//end collectFlowsAndAgents()

	/**
	 * Serialise a seeded `application-template` object into the same repo file
	 * map `serialize()` produces, so a published template repo round-trips back
	 * through AppRepoParser identically to a published Application version.
	 *
	 * Delegated to TemplateRepoSerializer (a template carries its own inline
	 * `manifest` and `companionSchemas`, so its serialisation is a distinct
	 * concern from the Application + per-app-register path), keeping the public
	 * seam on this service where callers (GitHubAppSyncService::publishTemplate)
	 * already resolve the serializer.
	 *
	 * @param array<string,mixed> $template The seeded application-template object
	 *                                      (jsonSerialize shape): slug/title/
	 *                                      description/useCase/category/version/
	 *                                      manifest/companionSchemas.
	 *
	 * @return array<string,string> Ordered `path => contents` map (canonical JSON + README).
	 *
	 * @spec openspec/changes/archive/2026-11-21-github-app-repo-format/specs/github-app-repo-format/spec.md
	 */
	public function serializeTemplate(array $template): array {
		return $this->templateSerializer->serialize(template: $template);
	}//end serializeTemplate()

	/**
	 * Build the `openbuild-app.json` descriptor (REQ-GARF-002, REQ-GARF-009).
	 *
	 * @param array<string,mixed> $application The Application object.
	 * @param array<string,mixed> $version The chosen ApplicationVersion object.
	 * @param array<string,mixed> $manifest The version's manifest blob.
	 * @param array<string,mixed> $channels Per-channel entry counts (app-repo-format-v2).
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/changes/archive/2026-11-21-github-app-repo-format/specs/github-app-repo-format/spec.md
	 * @spec openspec/changes/archive/2026-10-07-app-repo-format-v2/specs/github-app-repo-format/spec.md#requirement-a-published-repository-carries-the-app-s-whole-configuration
	 * @SuppressWarnings(PHPMD.StaticAccess) RepoDescriptor is a pure function with no collaborators.
	 */
	private function buildDescriptor(array $application, array $version, array $manifest, array $channels = []): array {
		$descriptor = self::descriptorIdentity(application: $application, version: $version);
		$descriptor['category'] = $this->resolveCategory(application: $application, manifest: $manifest);
		$descriptor += $this->iconParts(application: $application);
		$descriptor += self::hybridBase(application: $application);
		$descriptor += self::whenNotEmpty(key: 'credentials', value: RepoDescriptor::credentials(manifest: $manifest));

		// App-repo-format-v2: per-channel counts. Collectors are deliberately total
		// (a missing source yields no entries rather than an error), so without
		// these an app that collected NOTHING would publish and look successful —
		// exactly the green-but-empty artefact this format exists to end. Recording
		// the counts makes an empty export visible in the artefact itself.
		return $descriptor + self::whenNotEmpty(key: 'channels', value: $channels);
	}//end buildDescriptor()

	/**
	 * The descriptor fields every app has: format, identity, type and version.
	 *
	 * @param array<string,mixed> $application The Application object.
	 * @param array<string,mixed> $version     The chosen ApplicationVersion object.
	 *
	 * @return array<string,string>
	 *
	 * @spec openspec/changes/archive/2026-11-21-github-app-repo-format/specs/github-app-repo-format/spec.md
	 */
	private static function descriptorIdentity(array $application, array $version): array {
		return [
			'formatVersion' => self::FORMAT_VERSION,
			'slug' => (string)($application['slug'] ?? ''),
			'name' => (string)($application['name'] ?? ($application['slug'] ?? '')),
			'description' => (string)($application['description'] ?? ''),
			'appType' => (string)($application['appType'] ?? 'virtual'),
			'version' => (string)($version['semver'] ?? '0.1.0'),
		];
	}//end descriptorIdentity()

	/**
	 * The light and dark icon references, each only when the app has that icon.
	 *
	 * @param array<string,mixed> $application The Application object.
	 *
	 * @return array<string,array{ref: string}>
	 *
	 * @spec openspec/changes/archive/2026-11-21-github-app-repo-format/specs/github-app-repo-format/spec.md
	 */
	private function iconParts(array $application): array {
		$parts = [];
		foreach (['icon' => 'img/icon.svg', 'iconDark' => 'img/icon-dark.svg'] as $key => $fallback) {
			$ref = $this->iconRef(icon: ($application[$key] ?? null), fallback: $fallback);
			if ($ref !== null) {
				$parts[$key] = ['ref' => $ref];
			}
		}

		return $parts;
	}//end iconParts()

	/**
	 * The base reference of a hybrid app, or nothing for any other app.
	 *
	 * @param array<string,mixed> $application The Application object.
	 *
	 * @return array<string,array<string,mixed>>
	 *
	 * @spec openspec/changes/archive/2026-11-21-github-app-repo-format/specs/github-app-repo-format/spec.md
	 */
	private static function hybridBase(array $application): array {
		if ((string)($application['appType'] ?? 'virtual') !== 'hybrid' || is_array($application['baseRef'] ?? null) === false) {
			return [];
		}

		return ['baseRef' => $application['baseRef']];
	}//end hybridBase()

	/**
	 * One descriptor entry, left out when its value is empty.
	 *
	 * @param string              $key   The descriptor key.
	 * @param array<string,mixed> $value The value.
	 *
	 * @return array<string,array<string,mixed>>
	 *
	 * @spec openspec/changes/archive/2026-10-07-app-repo-format-v2/specs/github-app-repo-format/spec.md#requirement-a-published-repository-carries-the-app-s-whole-configuration
	 */
	private static function whenNotEmpty(string $key, array $value): array {
		if ($value === []) {
			return [];
		}

		return [$key => $value];
	}//end whenNotEmpty()

	/**
	 * The schemas of the register this version publishes.
	 *
	 * @param string $slug The Application slug.
	 * @param string $versionRegister The register named by the version being published.
	 *
	 * @return array<string,array<string,mixed>> Schema blobs keyed by slug.
	 *
	 * @spec openspec/changes/archive/2026-11-21-github-app-repo-format/specs/github-app-repo-format/spec.md
	 */
	private function companionSchemas(string $slug, string $versionRegister): array {
		$collector = new CompanionSchemaCollector(
			registerMapper: $this->registerMapper,
			schemaMapper: $this->schemaMapper,
			logger: $this->logger
		);

		return $collector->collect(slug: $slug, versionRegister: $versionRegister);
	}//end companionSchemas()

	/**
	 * Build the optional README.md (name + description + provenance line).
	 *
	 * @param array<string,mixed> $application The Application object.
	 *
	 * @return string|null The README contents, or null when the app has no description.
	 */
	private function buildReadme(array $application): ?string {
		$description = trim((string)($application['description'] ?? ''));
		if ($description === '') {
			return null;
		}

		$name = (string)($application['name'] ?? ($application['slug'] ?? 'Buildiq app'));

		return '# ' . $name . "\n\n" . $description . "\n\n"
			. '_Built with [Buildiq](https://conduction.nl) — a citizen-developer app builder for Nextcloud._' . "\n";
	}//end buildReadme()

	/**
	 * Resolve the descriptor category from the app, then the manifest, else a
	 * neutral default.
	 *
	 * @param array<string,mixed> $application The Application object.
	 * @param array<string,mixed> $manifest The version's manifest blob.
	 *
	 * @return string
	 */
	private function resolveCategory(array $application, array $manifest): string {
		$category = trim((string)($application['category'] ?? ''));
		if ($category !== '') {
			return $category;
		}

		$category = trim((string)($manifest['category'] ?? ''));
		if ($category !== '') {
			return $category;
		}

		return 'general';
	}//end resolveCategory()

	/**
	 * Resolve an icon reference to an `img/`-scoped path for the descriptor.
	 *
	 * @param mixed $icon The Application `icon`/`iconDark` block (`{ ref }`) or null.
	 * @param string $fallback The canonical `img/` path to use when only a bare filename is stored.
	 *
	 * @return string|null The `img/`-scoped ref, or null when no icon is set.
	 */
	private function iconRef(mixed $icon, string $fallback): ?string {
		if (is_array($icon) === false) {
			return null;
		}

		$ref = trim((string)($icon['ref'] ?? ''));
		if ($ref === '') {
			return null;
		}

		if (str_starts_with($ref, 'img/') === true) {
			return $ref;
		}

		if (str_contains($ref, '/') === false) {
			return 'img/' . $ref;
		}

		return $fallback;
	}//end iconRef()

	/**
	 * Canonicalise + encode a JSON payload (sorted keys, stable indentation,
	 * trailing newline) so re-serialising an unchanged app is byte-stable.
	 *
	 * @param array<string,mixed> $data The payload to encode.
	 *
	 * @return string Canonical JSON with a trailing newline.
	 */
	private function encode(array $data): string {
		$sorted = $this->sortKeysRecursive(value: $data);
		$encoded = json_encode($sorted, (JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
		if ($encoded === false) {
			// A payload that cannot encode is a programming error, not user input;
			// emit an empty object so the file map stays well-formed and diffable.
			$this->logger->warning('Buildiq AppRepoSerializer: JSON encode failed for a repo file.');
			return "{}\n";
		}

		return $encoded . "\n";
	}//end encode()

	/**
	 * Recursively sort associative-array keys while preserving list order
	 * (lists are ordered runtime data and MUST NOT be reordered).
	 *
	 * @param mixed $value The value to canonicalise.
	 *
	 * @return mixed The canonicalised value.
	 */
	private function sortKeysRecursive(mixed $value): mixed {
		if (is_array($value) === false) {
			return $value;
		}

		if (array_is_list($value) === true) {
			return array_map(fn ($item): mixed => $this->sortKeysRecursive(value: $item), $value);
		}

		ksort($value);
		$result = [];
		foreach ($value as $key => $item) {
			$result[$key] = $this->sortKeysRecursive(value: $item);
		}

		return $result;
	}//end sortKeysRecursive()
}//end class
