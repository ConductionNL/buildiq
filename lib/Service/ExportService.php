<?php

/**
 * Buildiq Export Service
 *
 * Imperative exporter that produces a standalone Nextcloud-app tree from a
 * published Application record. ADR-031 §Exceptions(3) acceptable code path —
 * file generation and ZIP packaging are OS-bound side effects.
 *
 * The ExportJob lifecycle itself remains declarative (see x-openregister-lifecycle
 * in lib/Settings/openbuild_register.json).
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
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-35
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-40
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-41
 *
 * @SPDX-License-Identifier: EUPL-1.2
 * @SPDX-FileCopyrightText:  2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Kernel\Contracts\ExportServiceInterface;
use OCA\Buildiq\Kernel\Values\ExportContents;
use OCA\Buildiq\Kernel\Values\ExportTarget;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use Psr\Log\LoggerInterface;

/**
 * Generates a real Nextcloud-app tree from an Buildiq Application + ZIPs it.
 *
 * Public surface — an entry point is public only when production calls it:
 *
 *   - generateAppZip()  — RunExportJob::run(); orchestrates copy → resolve
 *                         placeholders → bundle data registers → ZIP.
 *   - scratchTreeDir()  — RunExportJob::run(); pure path resolver so the
 *                         GitHub push target can read the generated tree.
 *   - buildScaffoldMap() — the same pipeline returning an in-memory
 *                         `path => contents` map instead of a ZIP, for a
 *                         config-set repo publish.
 *
 * Every remaining step (copyTemplate, resolvePlaceholders, packageZip,
 * listFilesSorted, isBinary, prepareScratchDir, getOrCreateAppDataDir,
 * rrmdir, bundleDataRegisterSchemas) is an implementation detail of those
 * three and is private. They were public only so the tests could reach them;
 * the tests now drive the real entry points instead.
 *
 * Idempotency contract (REQ-OBEX-008):
 *
 *   - File ordering inside the ZIP is sorted, ASCII case-sensitive.
 *   - All entries use a fixed timestamp ($zipTimestamp) so re-exports of the
 *     same version produce a byte-equivalent archive.
 *
 * Security contract (Decision 3):
 *
 *   - GitHub PAT NEVER passes through this class. It is fetched from
 *     ICredentialsManager by RunExportJob and handed to GitHubPushService.
 *
 * @spec openspec/changes/archive/2026-06-14-openbuild-exporter/tasks.md#task-4.1
 */
class ExportService implements ExportServiceInterface {

	/**
	 * Embedded template snapshot directory.
	 *
	 * @var string
	 */
	private string $templateRoot;

	/**
	 * Filesystem chores for the scratch tree.
	 *
	 * @var ExportTreeFiles
	 */
	private ExportTreeFiles $treeFiles;

	/**
	 * What the last bundling run could not resolve.
	 *
	 * Returned to the caller so the export job's RESULT can name it. The
	 * data-register precedent logs a skip and moves on, which is correct about
	 * not failing the export and wrong about who finds out: an operator reads
	 * the finished job, never the log.
	 *
	 * @var array<int, array{kind: string, ref: string, reason: string}>
	 */
	private array $lastSkipped = [];

	/**
	 * What the last export wrote of the application itself.
	 *
	 * @var array{pages: int, menu: int, schemas: int, records: int}|null
	 */
	private ?array $lastContent = null;

	/**
	 * Deterministic ZIP entry timestamp (REQ-OBEX-008).
	 *
	 * @var integer
	 */
	private int $zipTimestamp;

	/**
	 * Constructor.
	 *
	 * @param IAppData $appData The app-data area for scratch + exports.
	 * @param PlaceholderResolver $placeholderResolver Pure resolver for {{tokens}}.
	 * @param LoggerInterface $logger Logger.
	 * @param ExportBundlers $bundlers The writers that bundle registers, flows/agents, content and the server bundle.
	 */
	public function __construct(
		private IAppData $appData,
		private PlaceholderResolver $placeholderResolver,
		private LoggerInterface $logger,
		private readonly ExportBundlers $bundlers,
	) {
		// Constructed rather than injected: it is stateless, has no
		// dependencies of its own, and is deterministic — so injecting it buys
		// no seam and costs a constructor dependency, which is what phpmd's
		// CouplingBetweenObjects was measuring. Extracting it fixed the
		// complexity finding and created this one; the fix for both is that it
		// is a helper, not a collaborator.
		$this->treeFiles = new ExportTreeFiles();
		$this->templateRoot = dirname(__DIR__) . '/Resources/template';
		// 2026-01-01T00:00:00Z — fixed for deterministic ZIPs.
		$this->zipTimestamp = 1767225600;
	}//end __construct()

	/**
	 * Build the ZIP archive for an Application + version into app-data.
	 *
	 * A missing template snapshot or a ZIP that cannot be written surfaces as
	 * the RuntimeException ExportTreeFiles throws.
	 *
	 * @param ExportTarget $target The application, version and job the archive is built for.
	 * @param ExportContents $contents The placeholder context, data register bindings, flows and
	 *                                 application source the tree is filled from.
	 * @param bool $includeServerBundle Add `deploy/`, the files that run the app on its own server.
	 * @param string|null $mobileBundleId Add `mobile/`, the app-store wrapper project, with this bundle id
	 *                                    (empty for the default); null leaves it out.
	 *
	 * @return string Absolute (local) path to the produced ZIP.
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) The flag mirrors the export job's includeServerBundle field.
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-40
	 * @spec openspec/changes/archive/2026-10-07-data-registers-runtime/tasks.md#task-4.2
	 * @spec openspec/changes/archive/2026-11-28-pages-installable-offline-and-mobile/tasks.md#T08
	 */
	#[\Override]
	public function generateAppZip(
		ExportTarget $target,
		ExportContents $contents,
		bool $includeServerBundle = false,
		?string $mobileBundleId = null,
	): string {
		$scratchDir = $this->prepareScratchDir(jobUuid: $target->jobUuid);
		$this->copyTemplate(source: $this->templateRoot, dest: $scratchDir);
		$serverBundle = null;
		if ($includeServerBundle === true) {
			$serverBundle = $this->bundlers->serverBundleWriter;
		}

		$serverBundle?->write(rootDir: $scratchDir);
		$this->resolvePlaceholders(rootDir: $scratchDir, context: $contents->context);
		$this->bundleDataRegisterSchemas(rootDir: $scratchDir, dataRegisters: $contents->dataRegisters);

		// The application itself: without this the archive is the empty template.
		$this->lastContent = $this->bundleContent(rootDir: $scratchDir, target: $target, contents: $contents);

		$serverBundle?->pointReadme(rootDir: $scratchDir);

		// The app-store wrapper project, when the maker asked for it (REQ-BQOM-006).
		$this->writeMobileProject(rootDir: $scratchDir, target: $target, contents: $contents, bundleId: $mobileBundleId);

		// The flows the app is composed of, and the agents that point at it.
		// Skips are RETURNED so the job result can name them — an operator
		// reads the finished job, not the log.
		$this->lastSkipped = $this->bundlers->flowAndAgentBundler->bundle(
			rootDir: $scratchDir,
			flows: $contents->flows,
			applicationSlug: $target->applicationSlug
		);

		// Audit-trail entry names only the source — never the PAT, never secret values.
		$this->logger->info(
			'Buildiq export: built tree',
			[
				'applicationUuid' => $target->applicationUuid,
				'applicationVersion' => $target->versionSlug,
				'jobUuid' => $target->jobUuid,
			]
		);

		$this->pinTreeTimestamps(rootDir: $scratchDir);

		return $this->packageZip(sourceDir: $scratchDir, jobUuid: $target->jobUuid);
	}//end generateAppZip()

	/**
	 * Write the application itself into the tree; null when there is no source or no content bundler.
	 *
	 * @param string         $rootDir  The export tree.
	 * @param ExportTarget   $target   The export target.
	 * @param ExportContents $contents The export contents.
	 *
	 * @return array<string, mixed>|null What the content bundler wrote, or null.
	 *
	 * @spec openspec/changes/archive/2026-10-07-data-registers-runtime/tasks.md#task-4.2
	 */
	private function bundleContent(string $rootDir, ExportTarget $target, ExportContents $contents): ?array {
		if ($contents->source === null || $this->bundlers->contentBundler === null) {
			return null;
		}

		return $this->bundlers->contentBundler->bundle(
			rootDir: $rootDir,
			source: $contents->source,
			appId: $this->placeholderResolver->slug(value: (string)($contents->context['appId'] ?? '')),
			semver: $target->versionSlug
		);
	}//end bundleContent()

	/**
	 * Write the app-store wrapper project into `mobile/` when a bundle id was asked for (REQ-BQOM-006).
	 *
	 * @param string         $rootDir  The export tree.
	 * @param ExportTarget   $target   The export target.
	 * @param ExportContents $contents The export contents.
	 * @param string|null    $bundleId The bundle id (empty for the default); null leaves the project out.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-28-pages-installable-offline-and-mobile/tasks.md#T08
	 */
	private function writeMobileProject(string $rootDir, ExportTarget $target, ExportContents $contents, ?string $bundleId): void {
		if ($bundleId === null || $this->bundlers->mobileProjectWriter === null) {
			return;
		}

		$this->bundlers->mobileProjectWriter->write(
			rootDir: $rootDir,
			slug: $target->applicationSlug,
			appName: (string)($contents->context['appName'] ?? ''),
			bundleId: $bundleId
		);
	}//end writeMobileProject()

	/**
	 * What the last export wrote of the application itself.
	 *
	 * @return array{pages: int, menu: int, schemas: int, records: int}|null Null when no application was bundled.
	 *
	 * @spec openspec/specs/openbuild-exporter/spec.md#requirement-export-is-asynchronous-via-nextcloud-s-ijob
	 */
	#[\Override]
	public function lastContent(): ?array {
		return $this->lastContent;
	}//end lastContent()

	/**
	 * Stamp the fixed timestamp on every file, including the ones written after the copy.
	 *
	 * @param string $rootDir The tree root.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/openbuild-exporter/spec.md#requirement-re-exports-are-idempotent
	 */
	private function pinTreeTimestamps(string $rootDir): void {
		foreach ($this->treeFiles->filePaths(dir: $rootDir) as $path) {
			touch($path, $this->zipTimestamp);
		}
	}//end pinTreeTimestamps()

	/**
	 * What the last export could not resolve.
	 *
	 * @return array<int, array{kind: string, ref: string, reason: string}> Skips, empty when everything resolved.
	 *
	 * @spec openspec/specs/app-export-completeness/spec.md#requirement-an-unresolvable-binding-must-be-reported-not-silently-dropped
	 * @spec openspec/specs/app-composition-bindings/spec.md#requirement-a-dangling-binding-must-reach-the-operator
	 */
	#[\Override]
	public function lastSkipped(): array {
		return $this->lastSkipped;
	}//end lastSkipped()

	/**
	 * Build the installable NC-app scaffold as an in-memory `path => contents` map.
	 *
	 * The same copy → resolve-placeholders pipeline `generateAppZip()` uses, but
	 * returning the tree as a map instead of a ZIP, so a config-set repo publish
	 * (GitHubAppSyncService) can fold the scaffold in and produce ONE repo that is
	 * both the config-set store AND an app-store-installable, standalone
	 * nc-vue app (info.xml + the manifest runtime + OpenRegister as its data layer).
	 *
	 * NOTE — no production caller on this remote yet. The call site
	 * (`GitHubAppSyncService::scaffoldFor()`, folded into `push()`) exists only
	 * on the Codeberg line and was NOT part of the rescue that brought this
	 * method across; GitHub's `GitHubAppSyncService` has diverged since (it
	 * gained `AppChannelApplier`, `OUTCOME_FORBIDDEN` and richer broker
	 * logging), so porting it is its own change, not a file-copy. This method
	 * is therefore public as a designed entry point that is currently unwired,
	 * NOT because a test needs to reach it. See the follow-up issue.
	 *
	 * @param array<string,mixed> $context Placeholder context: appId, appNamespace, appName, appVersion, authorName, authorEmail, license.
	 * @param ScaffoldOptions $options The bound data registers, flows and agent-owner slug to bundle; none by default.
	 *
	 * @return array<string,string> Ordered `path => contents` map of the resolved scaffold.
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 */
	public function buildScaffoldMap(array $context, ScaffoldOptions $options = new ScaffoldOptions()): array {
		$jobUuid = 'scaffold-' . ((string)($context['appId'] ?? 'app')) . '-' . uniqid();
		$scratch = $this->prepareScratchDir(jobUuid: $jobUuid);

		try {
			$this->copyTemplate(source: $this->templateRoot, dest: $scratch);
			$this->resolvePlaceholders(rootDir: $scratch, context: $context);
			$this->bundleScaffoldChannels(rootDir: $scratch, options: $options);

			return $this->scaffoldFiles(rootDir: $scratch);
		} finally {
			$this->treeFiles->removeTree(dir: $scratch);
		}//end try

	}//end buildScaffoldMap()

	/**
	 * Bundle the scaffold's optional channels: the bound data registers, and the
	 * flows and agents when there are flows or an agent owner.
	 *
	 * @param string          $rootDir Scratch directory (scaffold tree root).
	 * @param ScaffoldOptions $options What to bundle.
	 *
	 * @return void
	 */
	private function bundleScaffoldChannels(string $rootDir, ScaffoldOptions $options): void {
		if ($options->dataRegisters !== []) {
			$this->bundleDataRegisterSchemas(rootDir: $rootDir, dataRegisters: $options->dataRegisters);
		}

		if ($options->flows !== [] || $options->applicationSlug !== '') {
			$this->lastSkipped = $this->bundlers->flowAndAgentBundler->bundle(
				rootDir: $rootDir,
				flows: $options->flows,
				applicationSlug: $options->applicationSlug
			);
		}
	}//end bundleScaffoldChannels()

	/**
	 * Every file of a scaffold tree, keyed by its relative path, in sorted order.
	 *
	 * @param string $rootDir Scratch directory (scaffold tree root).
	 *
	 * @return array<string,string> Ordered `path => contents` map.
	 */
	private function scaffoldFiles(string $rootDir): array {
		$map = [];
		foreach ($this->treeFiles->listFilesSorted(baseDir: $rootDir) as $relative) {
			$contents = file_get_contents($rootDir . '/' . $relative);
			if ($contents !== false) {
				$map[$relative] = $contents;
			}
		}

		return $map;
	}//end scaffoldFiles()

	/**
	 * Bundle every `dataRegisters` binding's schema definitions (always) and
	 * row data (only when that binding's `includeData` is true) into the
	 * exported tree (spec buildiq-exporter, ADDED Requirements "Bound
	 * data registers' schema definitions are bundled into every export" +
	 * "Per-binding includeData toggle controls data-register row-data
	 * inclusion"). Delegates to {@see DataRegisterExportBundler} (a
	 * dedicated collaborator — see design.md Decision 5 and this class's
	 * own constructor docblock for why), then pins every written file's
	 * mtime to the same deterministic `$zipTimestamp` every other file in
	 * the exported tree uses, preserving REQ-OBEX-008 byte-equivalence
	 * across re-exports.
	 *
	 * @param string $rootDir Scratch directory (exported tree root).
	 * @param array<int,mixed> $dataRegisters Bindings + per-export includeData choice — see
	 *                                        DataRegisterExportBundler::bundle() for the shape note.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-10-07-data-registers-runtime/tasks.md#task-4.2
	 */
	private function bundleDataRegisterSchemas(string $rootDir, array $dataRegisters): void {
		$this->bundlers->dataRegisterBundler->bundle(rootDir: $rootDir, dataRegisters: $dataRegisters);
		$this->pinDataRegisterFileTimestamps(rootDir: $rootDir);
	}//end bundleDataRegisterSchemas()

	/**
	 * Pin every file `bundleDataRegisterSchemas()` just wrote to the
	 * deterministic `$zipTimestamp` (REQ-OBEX-008) — mirrors how every
	 * other write in this class (`copyTemplate()`, `resolvePlaceholders()`)
	 * touches its own output. Kept here (not in the bundler) because the
	 * ZIP-determinism contract is this class's concern, not the bundler's.
	 *
	 * @param string $rootDir Scratch directory (exported tree root).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-10-07-data-registers-runtime/tasks.md#task-4.2
	 */
	private function pinDataRegisterFileTimestamps(string $rootDir): void {
		$targetDir = $rootDir . '/lib/Settings/data-registers';
		if (is_dir($targetDir) === false) {
			return;
		}

		$entries = scandir($targetDir);
		if ($entries === false) {
			return;
		}

		foreach ($entries as $entry) {
			if ($entry === '.' || $entry === '..') {
				continue;
			}

			touch($targetDir . '/' . $entry, $this->zipTimestamp);
		}
	}//end pinDataRegisterFileTimestamps()

	/**
	 * Package a directory tree into a deterministic ZIP archive.
	 *
	 * ExportTreeFiles::zipTree() throws a RuntimeException when the ZIP cannot be written.
	 *
	 * @param string $sourceDir Directory to package.
	 * @param string $jobUuid ExportJob UUID — filename base.
	 *
	 * @return string Local path to the ZIP file.
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-35
	 * @spec openspec/specs/platform-properties/spec.md#REQ-PLAT-010
	 */
	private function packageZip(string $sourceDir, string $jobUuid): string {
		$exportRoot = $this->getOrCreateAppDataDir(name: 'exports');
		$zipPath = $exportRoot . '/' . $jobUuid . '.zip';

		if (is_dir(dirname($zipPath)) === false) {
			mkdir(dirname($zipPath), 0o755, true);
		}

		if (file_exists($zipPath) === true) {
			unlink($zipPath);
		}

		$this->treeFiles->zipTree(sourceDir: $sourceDir, zipPath: $zipPath);

		// The finished archive also goes into app data, so a download served
		// by another web server finds it (REQ-PLAT-010). Constructed rather
		// than injected, like ExportTreeFiles: it needs only the app data this
		// class already holds.
		(new ExportArchiveStore(appData: $this->appData, logger: $this->logger))->store(jobUuid: $jobUuid, localZip: $zipPath);

		// The archive's ENTRIES carry the deterministic timestamp, which is what
		// makes two exports of the same tree byte-identical. The .zip file's own
		// mtime is filesystem metadata outside the archive bytes, so pinning it
		// buys no reproducibility, and it used to cost the download entirely:
		// CleanupExpiredExports purges by `time() - filemtime($zip) > 86400`, and
		// a file stamped 2026-01-01 is already ~22 million seconds old the moment
		// it is written. Every archive was therefore deleted by the next cleanup
		// pass while its ExportJob still read "Succeeded" and still offered a
		// Download ZIP button.
		//
		// Leaving the mtime at creation time is what makes that 24 hour window
		// mean 24 hours. The job's own docblock describes expiring by the
		// ExportJob's `downloadExpiresAt` instead, which is the better contract,
		// but nothing writes that field yet.

		return $zipPath;
	}//end packageZip()

	/**
	 * Resolve placeholders across the scratch tree, in-place.
	 *
	 * Text files only — binary files (img/*) are copied untouched.
	 *
	 * @param string $rootDir Scratch directory.
	 * @param array<string,mixed> $context Placeholder context.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-40
	 */
	private function resolvePlaceholders(string $rootDir, array $context): void {
		$stringContext = [];
		foreach ($context as $key => $value) {
			$stringContext[$key] = (string)$value;
		}

		$map = $this->placeholderResolver->buildMap(context: $stringContext);

		foreach ($this->treeFiles->filePaths(dir: $rootDir) as $path) {
			$this->resolveFilePlaceholders(path: $path, map: $map);
		}

		// File names carry the template's names too; the resolved code reads the renamed ones.
		$this->treeFiles->renamePaths(dir: $rootDir, map: $map, timestamp: $this->zipTimestamp);
	}//end resolvePlaceholders()

	/**
	 * Rewrite one text file in place when resolving its placeholders changes it.
	 *
	 * @param string               $path The file.
	 * @param array<string,string> $map  The placeholder map.
	 *
	 * @return void
	 */
	private function resolveFilePlaceholders(string $path, array $map): void {
		if ($this->isBinary(path: $path) === true) {
			return;
		}

		$original = file_get_contents($path);
		if ($original === false) {
			return;
		}

		$resolved = $this->placeholderResolver->resolve(content: $original, map: $map);
		if ($resolved !== $original) {
			file_put_contents($path, $resolved);
			touch($path, $this->zipTimestamp);
		}
	}//end resolveFilePlaceholders()

	/**
	 * Conservative binary-file check by extension.
	 *
	 * @param string $path File path.
	 *
	 * @return bool True when the file should be copied as-is.
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-40
	 */
	private function isBinary(string $path): bool {
		$binaryExtensions = ['png', 'jpg', 'jpeg', 'gif', 'svg', 'ico', 'webp', 'zip', 'gz', 'tar', 'phar'];
		$ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
		return in_array($ext, $binaryExtensions, true);
	}//end isBinary()

	/**
	 * Copy the embedded template snapshot into the scratch directory.
	 *
	 * Skips the snapshot-meta + path-manifest helper files; they are
	 * artefacts of Buildiq, not of the produced app. A missing snapshot
	 * surfaces as the RuntimeException ExportTreeFiles::requireDirectory() throws.
	 *
	 * @param string $source Snapshot dir.
	 * @param string $dest Scratch dir.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-40
	 */
	private function copyTemplate(string $source, string $dest): void {
		$this->treeFiles->requireDirectory(dir: $source, label: 'Template snapshot');

		if (is_dir($dest) === false) {
			mkdir($dest, 0o755, true);
		}

		$skip = ['.snapshot-meta.json', '.path-manifest.txt'];

		$this->treeFiles->copyTree(
			source: $source,
			dest: $dest,
			skip: $skip,
			timestamp: $this->zipTimestamp
		);
	}//end copyTemplate()

	/**
	 * Create + clean a per-job scratch directory under app-data.
	 *
	 * @param string $jobUuid ExportJob UUID.
	 *
	 * @return string Local path to the scratch dir.
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-35
	 */
	private function prepareScratchDir(string $jobUuid): string {
		$scratch = $this->scratchTreeDir(jobUuid: $jobUuid);

		if (is_dir($scratch) === true) {
			$this->treeFiles->removeTree(dir: $scratch);
		}

		mkdir($scratch, 0o755, true);
		return $scratch;
	}//end prepareScratchDir()

	/**
	 * Resolve the work scratch directory path that holds the generated tree
	 * for a job. The GitHub push target reads the tree from here after
	 * generateAppZip() has populated it. This is a pure path resolver — it
	 * does NOT create or wipe the directory (see prepareScratchDir for that).
	 *
	 * @param string $jobUuid ExportJob UUID.
	 *
	 * @return string Absolute path to the scratch tree directory.
	 *
	 * @spec openspec/changes/archive/2026-06-14-openbuild-exporter/tasks.md#task-6.2
	 */
	#[\Override]
	public function scratchTreeDir(string $jobUuid): string {
		return $this->getOrCreateAppDataDir(name: 'work') . '/' . $jobUuid;
	}//end scratchTreeDir()

	/**
	 * Ensure an export-staging subdirectory exists and return its local path.
	 *
	 * The exporter does heavy filesystem-level work (recursive copies,
	 * deterministic ZIP packaging, mtime pinning) that ISimpleFolder /
	 * IAppData cannot satisfy without local-path access. ISimpleFolder is a
	 * deliberately storage-opaque abstraction — calling getStorage() /
	 * getInternalPath() on it (as the WIP code did) is invalid and was
	 * flagged by PHPStan.
	 *
	 * We therefore stage on a deterministic local path under
	 * sys_get_temp_dir()/buildiq-{name}, and additionally pin the IAppData
	 * folder existence so the surrounding Nextcloud bookkeeping (quotas,
	 * audit, cleanup) is informed of our use. This satisfies the
	 * security/cleanup contract (CleanupExpiredExports purges by job UUID)
	 * while remaining ISimpleFolder-safe.
	 *
	 * @param string $name Subdir name under appdata's buildiq area.
	 *
	 * @return string Absolute local path.
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-35
	 */
	private function getOrCreateAppDataDir(string $name): string {
		// Best-effort: make sure the IAppData folder exists so any
		// surrounding bookkeeping (quota, cleanup, audit) is aware of the
		// buildiq namespace. We do NOT rely on it for local-path access —
		// ISimpleFolder is storage-opaque by design.
		try {
			try {
				$this->appData->getFolder($name);
			} catch (NotFoundException $e) {
				$this->appData->newFolder($name);
			}
		} catch (\Throwable $e) {
			$this->logger->debug(
				'Buildiq export: IAppData folder hint failed (continuing on local temp)',
				['name' => $name, 'reason' => $e->getMessage()]
			);
		}//end try

		$local = sys_get_temp_dir() . '/buildiq-' . $name;
		if (is_dir($local) === false) {
			mkdir($local, 0o755, true);
		}

		return $local;
	}//end getOrCreateAppDataDir()

}//end class
