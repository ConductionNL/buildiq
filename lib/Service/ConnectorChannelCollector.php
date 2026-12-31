<?php

/**
 * Buildiq connector channel collector.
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
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Collects the OpenConnector configuration an application declares (plus the objects
 * those directly reference, secrets stripped) for the repo export.
 *
 * Split out of `AppRepoSerializer` for size, with no change in behaviour.
 *
 * @spec openspec/changes/archive/2026-11-21-github-app-repo-format/specs/github-app-repo-format/spec.md
 */
class ConnectorChannelCollector {
	/**
	 * The OpenRegister register Integriq's configuration objects live in (canonical slug).
	 *
	 * Resolved through {@see RegisterSlugResolverInterface} before reading,
	 * because reading with a slug this instance does not carry returns zero rows.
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
	 * Maximum entries collected per channel.
	 *
	 * @var int
	 */
	private const MAX_CHANNEL_ENTRIES = 256;

	/**
	 * Constructor.
	 *
	 * @param LoggerInterface               $logger         PSR logger (server-side diagnostics only).
	 * @param RegisterSlugResolverInterface $slugResolver   Which slug the connector register answers to on THIS instance.
	 * @param ObjectServiceInterface|null   $objectService  Reads connector objects; null collects nothing.
	 * @param AppRepoPayloadSafety          $payloadSafety  Path-safety and secret-redaction primitives.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly LoggerInterface $logger,
		private readonly RegisterSlugResolverInterface $slugResolver,
		private readonly ?ObjectServiceInterface $objectService = null,
		private readonly AppRepoPayloadSafety $payloadSafety = new AppRepoPayloadSafety(),
	) {
	}//end __construct()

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
	public function collect(array $application): array {
		$run = new ConnectorExportRun();
		$bindings = ($application['connectors'] ?? []);
		if (is_array($bindings) === false || $this->objectService === null) {
			return $run->summary();
		}

		foreach ($bindings as $binding) {
			$this->exportDeclaredConnector(run: $run, binding: $binding);
		}

		return $run->summary();

	}//end collect()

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
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ConnectorReference::fromBinding is a pure named constructor of a value object.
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
}//end class
