<?php

/**
 * Buildiq FlowAgentChannelCollector
 *
 * Adapts {@see FlowAndAgentExportBundler} — the tested reader of "which flows
 * and agents does this application carry", already consumed by `ExportService`
 * for the buildiq-exporter's standalone app scaffold (PR #233) — into the
 * `path => contents` map convention every other `AppRepoSerializer` channel
 * collector returns.
 *
 * Split out of `AppRepoSerializer` purely for size: that class had grown past
 * its complexity/length threshold (the same tooling signal that already split
 * `DataRegisterProvisioner` and `SkillChannelDelegate` out of
 * `AppChannelApplier`). This class introduces NO new resolution logic — it
 * only translates the bundler's scratch-directory contract into an in-memory
 * map, the same adapter role `AppRepoSerializer::serialize()` would otherwise
 * have carried inline.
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
 * @link https://conduction.nl
 *
 * @spec openspec/specs/github-app-repo-format/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use FilesystemIterator;
use Psr\Log\LoggerInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;

/**
 * Collects an application's flows and agents into the repo file-map convention.
 *
 * @spec openspec/specs/github-app-repo-format/spec.md
 */
class FlowAgentChannelCollector {

	/**
	 * Maximum bindings bundled per application, mirroring
	 * `AppRepoSerializer::MAX_CHANNEL_ENTRIES` — one application must not be
	 * able to declare the whole instance's flows into its repository.
	 *
	 * @var int
	 */
	private const MAX_CHANNEL_ENTRIES = 256;

	/**
	 * The UUID pattern flow/agent files are named by, mirroring
	 * `AppRepoSerializer::isSafeUuid()`.
	 *
	 * @var string
	 */
	private const UUID_PATTERN = '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/';

	/**
	 * Constructor.
	 *
	 * @param FlowAndAgentExportBundler|null $bundler Resolves an application's bound flows and its
	 *                                                agents. Nullable so a serializer built without it (the
	 *                                                v1 construction shape) degrades to an empty channel.
	 * @param LoggerInterface $logger PSR logger.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ?FlowAndAgentExportBundler $bundler,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Collect an application's bound flows and the agents that point at it.
	 *
	 * @param array<string,mixed> $application The Application object.
	 *
	 * @return array{flows:array<string,array<string,mixed>>,agents:array<string,array<string,mixed>>,declaredFlows:int,skipped:array<int,array<string,mixed>>}
	 *
	 * @spec openspec/changes/archive/2026-08-19-app-repo-format-flow-agent-export/specs/github-app-repo-format/spec.md#requirement-a-published-repository-carries-the-app-s-bound-flows-and-agents
	 */
	public function collect(array $application): array {
		if ($this->bundler === null) {
			return $this->emptyChannel(declaredFlows: 0);
		}

		$bindings = $this->boundedBindings(application: $application);
		$scratch = $this->newScratchDir();
		if ($scratch === null) {
			return $this->emptyChannel(declaredFlows: count($bindings));
		}

		try {
			return $this->bundleIn(scratch: $scratch, job: ['bindings' => $bindings, 'slug' => (string)($application['slug'] ?? '')]);
		} finally {
			$this->removeScratchDir(path: $scratch);
		}
	}//end collect()

	/**
	 * The channel result with no flows or agents.
	 *
	 * @param int $declaredFlows The number of flow bindings the application declared.
	 *
	 * @return array{flows:array<string,array<string,mixed>>,agents:array<string,array<string,mixed>>,declaredFlows:int,skipped:array<int,array<string,mixed>>}
	 */
	private function emptyChannel(int $declaredFlows): array {
		return ['flows' => [], 'agents' => [], 'declaredFlows' => $declaredFlows, 'skipped' => []];
	}//end emptyChannel()

	/**
	 * The application's flow bindings, at most MAX_CHANNEL_ENTRIES of them.
	 *
	 * Bounded BEFORE the bundler runs, mirroring collectDataRegisters()'s
	 * posture: one application must not be able to declare the whole
	 * instance's flows into its repository.
	 *
	 * @param array<string,mixed> $application The Application object.
	 *
	 * @return array<array-key,mixed>
	 */
	private function boundedBindings(array $application): array {
		$bindings = ($application['flows'] ?? []);
		if (is_array($bindings) === false) {
			return [];
		}

		return array_slice($bindings, 0, self::MAX_CHANNEL_ENTRIES);
	}//end boundedBindings()

	/**
	 * Create a private scratch directory for the bundler, or null when it cannot be made.
	 *
	 * @return string|null
	 */
	private function newScratchDir(): ?string {
		$scratch = sys_get_temp_dir() . '/buildiq-repo-flows-' . bin2hex(random_bytes(8));
		if (is_dir($scratch) === false && mkdir($scratch, 0o700, true) === false) {
			$this->logger->warning('Buildiq FlowAgentChannelCollector: could not create a scratch directory for the flows/agents channel.');
			return null;
		}

		return $scratch;
	}//end newScratchDir()

	/**
	 * Bundle the bindings into the scratch directory and read the flows and
	 * agents back; an empty channel when bundling fails.
	 *
	 * @param string                                                $scratch The scratch directory.
	 * @param array{bindings: array<array-key,mixed>, slug: string} $job     The bounded bindings and the application slug.
	 *
	 * @return array{flows:array<string,array<string,mixed>>,agents:array<string,array<string,mixed>>,declaredFlows:int,skipped:array<int,array<string,mixed>>}
	 */
	private function bundleIn(string $scratch, array $job): array {
		try {
			$skipped = ($this->bundler?->bundle(rootDir: $scratch, flows: $job['bindings'], applicationSlug: $job['slug']) ?? []);
			return [
				'flows' => $this->readChannelDir(dir: $scratch . '/lib/Settings/flows'),
				'agents' => $this->readChannelDir(dir: $scratch . '/lib/Settings/agents'),
				'declaredFlows' => count($job['bindings']),
				'skipped' => $skipped,
			];
		} catch (Throwable $e) {
			$this->logger->warning('Buildiq FlowAgentChannelCollector: flows/agents bundling failed: ' . $e->getMessage());
			return $this->emptyChannel(declaredFlows: count($job['bindings']));
		}
	}//end bundleIn()

	/**
	 * Read every `<uuid>.json` file the bundler wrote into one scratch directory.
	 *
	 * The UUID is re-validated from the filename before use — the parser-side
	 * rule ("every channel path is validated before use") applies just as much
	 * reading the bundler's own scratch tree back, so a bundler defect can
	 * never smuggle a crafted filename into the repo file map.
	 *
	 * @param string $dir The scratch subdirectory (may not exist).
	 *
	 * @return array<string,array<string,mixed>> Decoded payloads keyed by UUID.
	 */
	private function readChannelDir(string $dir): array {
		$out = [];
		foreach ($this->channelEntries(dir: $dir) as $entry) {
			$payload = $this->channelPayload(dir: $dir, entry: $entry);
			if ($payload !== null) {
				$out[$payload[0]] = $payload[1];
			}
		}

		return $out;
	}//end readChannelDir()

	/**
	 * The file names in a scratch subdirectory; none when it does not exist or
	 * cannot be listed.
	 *
	 * @param string $dir The scratch subdirectory (may not exist).
	 *
	 * @return array<int,string> The entries.
	 */
	private function channelEntries(string $dir): array {
		if (is_dir($dir) === false) {
			return [];
		}

		$entries = scandir($dir);
		if ($entries === false) {
			return [];
		}

		return $entries;
	}//end channelEntries()

	/**
	 * One `<uuid>.json` entry as its UUID and decoded payload; null for any
	 * other name, an unreadable file or a body that is not a JSON object.
	 *
	 * @param string $dir   The scratch subdirectory.
	 * @param string $entry The file name.
	 *
	 * @return array{0: string, 1: array<string,mixed>}|null
	 */
	private function channelPayload(string $dir, string $entry): ?array {
		$uuid = $this->uuidOfEntry(entry: $entry);
		if ($uuid === null) {
			return null;
		}

		$contents = file_get_contents($dir . '/' . $entry);
		if ($contents === false) {
			return null;
		}

		$decoded = json_decode($contents, true);
		if (is_array($decoded) === false) {
			return null;
		}

		return [$uuid, $decoded];
	}//end channelPayload()

	/**
	 * The UUID a `<uuid>.json` file name carries; null for any other name.
	 *
	 * @param string $entry The file name.
	 *
	 * @return string|null The UUID.
	 */
	private function uuidOfEntry(string $entry): ?string {
		if (str_ends_with($entry, '.json') === false) {
			return null;
		}

		$uuid = substr($entry, 0, -strlen('.json'));
		if (preg_match(self::UUID_PATTERN, $uuid) !== 1) {
			return null;
		}

		return $uuid;
	}//end uuidOfEntry()

	/**
	 * Recursively remove a scratch directory tree.
	 *
	 * @param string $path The directory to remove.
	 *
	 * @return void
	 */
	private function removeScratchDir(string $path): void {
		if (is_dir($path) === false) {
			return;
		}

		$items = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
			RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ($items as $item) {
			if ($item->isDir() === true) {
				rmdir($item->getPathname());
				continue;
			}

			unlink($item->getPathname());
		}

		rmdir($path);
	}//end removeScratchDir()
}//end class
