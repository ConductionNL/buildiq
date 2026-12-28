<?php

/**
 * Buildiq AppExport Command
 *
 * Occ command that writes the same archive the export dialog produces to a
 * file: it queues an export job, runs it at once and copies the archive to the
 * output path. An unknown slug, an unknown version or an unwritable path stops
 * before anything is queued.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Command
 * @package  OCA\Buildiq\Command
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-24-lifecycle-import-app-and-cli/specs/app-management-cli/spec.md#requirement-export-an-app-to-a-file-req-bqic-005
 */

declare(strict_types=1);

namespace OCA\Buildiq\Command;

use OCA\Buildiq\Kernel\Contracts\AppCatalogueInterface;
use OCA\Buildiq\Kernel\Contracts\ExportJobServiceInterface;
use OCA\Buildiq\Support\ObjectRecord;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * `occ buildiq:app:export <slug> --output=<file>`.
 *
 * @spec openspec/changes/archive/2026-11-24-lifecycle-import-app-and-cli/specs/app-management-cli/spec.md#requirement-export-an-app-to-a-file-req-bqic-005
 */
class AppExport extends Command {
	/**
	 * Constructor.
	 *
	 * @param AppCatalogueInterface              $catalogue Finds the app and its versions.
	 * @param ExportJobServiceInterface $exports   The export the dialog uses.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly AppCatalogueInterface $catalogue,
		private readonly ExportJobServiceInterface $exports,
	) {
		parent::__construct();
	}//end __construct()

	/**
	 * Configure the command name, description, argument and options.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-lifecycle-import-app-and-cli/specs/app-management-cli/spec.md#requirement-export-an-app-to-a-file-req-bqic-005
	 */
	#[\Override]
	protected function configure(): void {
		$this->setName(name: 'buildiq:app:export')
			->setDescription(description: 'Export a buildiq app to an archive file, the same archive the export dialog produces.')
			->addArgument('slug', InputArgument::REQUIRED, 'The slug of the app to export.')
			->addOption('output', 'o', InputOption::VALUE_REQUIRED, 'Where to write the archive (required).')
			->addOption('app-version', null, InputOption::VALUE_REQUIRED, 'The version slug to export (default: the newest published version).')
			->addOption('seed-data', null, InputOption::VALUE_NONE, 'Include the app\'s records as seed data.')
			->addOption('user', null, InputOption::VALUE_REQUIRED, 'The UID the export runs as (default: the app\'s owner).');
	}//end configure()

	/**
	 * Execute the command.
	 *
	 * @param InputInterface  $input  The command input.
	 * @param OutputInterface $output The command output.
	 *
	 * @return int Command exit code: 0 written, 1 when the export failed, 2 for bad input.
	 *
	 * @spec openspec/changes/archive/2026-11-24-lifecycle-import-app-and-cli/specs/app-management-cli/spec.md#requirement-export-an-app-to-a-file-req-bqic-005
	 */
	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$slug = (string)$input->getArgument('slug');
		$resolved = $this->resolveInput(input: $input, slug: $slug);
		if (is_string($resolved) === true) {
			return $this->refuse(output: $output, message: $resolved);
		}

		return $this->export(
			slug: $slug,
			payload: $this->payloadOf(input: $input, resolved: $resolved),
			run: ['requestedBy' => self::optionalString(value: $input->getOption('user')), 'target' => trim((string)$input->getOption('output'))],
			output: $output
		);
	}//end execute()

	/**
	 * The app's uuid and version to export, or the refusal when the target or either is unusable.
	 *
	 * @param InputInterface $input The command input.
	 * @param string         $slug  The app slug.
	 *
	 * @return array{0: string, 1: array<string, mixed>}|string The uuid and version, or the refusal.
	 */
	private function resolveInput(InputInterface $input, string $slug): array|string {
		$refusal = self::outputRefusal(target: trim((string)$input->getOption('output')));
		if ($refusal !== null) {
			return $refusal . ' Nothing was written.';
		}

		return $this->resolveVersion(slug: $slug, wanted: trim((string)$input->getOption('app-version')));
	}//end resolveInput()

	/**
	 * The export payload the dialog would send for the resolved version.
	 *
	 * @param InputInterface                           $input    The command input.
	 * @param array{0: string, 1: array<string, mixed>} $resolved The app uuid and version.
	 *
	 * @return array<string, mixed> The payload.
	 */
	private function payloadOf(InputInterface $input, array $resolved): array {
		[$appUuid, $version] = $resolved;
		return [
			'applicationUuid' => $appUuid,
			'applicationVersion' => $version['semver'],
			'applicationVersionSlug' => $version['slug'],
			'target' => 'zip',
			'includeSeedData' => (bool)$input->getOption('seed-data'),
		];
	}//end payloadOf()

	/**
	 * Write the refusal and answer the bad-input exit code.
	 *
	 * @param OutputInterface $output  The command output.
	 * @param string          $message The refusal.
	 *
	 * @return int Command::INVALID.
	 */
	private function refuse(OutputInterface $output, string $message): int {
		$output->writeln('<error>' . $message . '</error>');
		return Command::INVALID;
	}//end refuse()

	/**
	 * The app's uuid and the version to export, or the refusal when either is missing.
	 *
	 * @param string $slug   The app slug.
	 * @param string $wanted The requested version, empty for the published one.
	 *
	 * @return array{0: string, 1: array<string, mixed>}|string The uuid and version, or the refusal.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function resolveVersion(string $slug, string $wanted): array|string {
		$app = $this->catalogue->app(slug: $slug);
		$appUuid = null;
		if ($app !== null) {
			$appUuid = ObjectRecord::uuid(record: $app);
		}

		if ($appUuid === null) {
			return 'No app with the slug "' . $slug . '". Nothing was written.';
		}

		$version = $this->chosenVersion(appUuid: $appUuid, wanted: $wanted);
		if ($version === null) {
			return 'The app "' . $slug . '" has no such version, or no published one. Nothing was written.';
		}

		return [$appUuid, $version];
	}//end resolveVersion()

	/**
	 * Queue and run the export, then copy its archive to the target.
	 *
	 * @param string              $slug        The app slug.
	 * @param array<string,mixed> $payload     The export payload the dialog would send.
	 * @param array{requestedBy: string|null, target: string} $run The UID it runs as, and where to write the archive.
	 * @param OutputInterface     $output      The command output.
	 *
	 * @return int The exit code.
	 */
	private function export(string $slug, array $payload, array $run, OutputInterface $output): int {
		try {
			$jobUuid = $this->exports->queue(applicationSlug: $slug, payload: $payload, requestedBy: $run['requestedBy']);
			$this->exports->runNow(jobUuid: $jobUuid);
		} catch (Throwable $exception) {
			$output->writeln('<error>The export failed: ' . $exception->getMessage() . '</error>');
			return Command::FAILURE;
		}

		if ($this->writeArchive(jobUuid: $jobUuid, target: $run['target']) === false) {
			$output->writeln('<error>The export of "' . $slug . '" produced no archive (job ' . $jobUuid . ').</error>');
			return Command::FAILURE;
		}

		$output->writeln('<info>Wrote "' . $slug . '" ' . (string)$payload['applicationVersionSlug'] . ' to ' . $run['target'] . '.</info>');
		return Command::SUCCESS;
	}//end export()

	/**
	 * Copy the finished job's archive to the target path.
	 *
	 * @param string $jobUuid The export job uuid.
	 * @param string $target  The path to write the archive to.
	 *
	 * @return bool False when the job left no archive or the copy failed.
	 *
	 * @spec openspec/changes/archive/2026-11-24-lifecycle-import-app-and-cli/specs/app-management-cli/spec.md#requirement-export-an-app-to-a-file-req-bqic-005
	 */
	private function writeArchive(string $jobUuid, string $target): bool {
		$download = $this->exports->resolveDownload(uuid: $jobUuid);
		if ($download === null || is_file($download['path']) === false) {
			return false;
		}

		set_error_handler(static fn (): bool => true);
		try {
			return copy($download['path'], $target);
		} finally {
			restore_error_handler();
		}
	}//end writeArchive()

	/**
	 * The version to export: the named one, or the newest published one.
	 *
	 * @param string $appUuid The app uuid.
	 * @param string $wanted  The version slug asked for, or empty.
	 *
	 * @return array{slug:string,semver:string,status:string}|null The version, or null when there is none.
	 */
	private function chosenVersion(string $appUuid, string $wanted): ?array {
		$versions = $this->catalogue->versions(appUuid: $appUuid);
		if ($wanted === '') {
			return $this->newestPublished(versions: $versions);
		}

		foreach ($versions as $version) {
			if ($version['slug'] === $wanted) {
				return $version;
			}
		}

		return null;
	}//end chosenVersion()

	/**
	 * The published version with the highest semver.
	 *
	 * @param array<int,array{slug:string,semver:string,status:string}> $versions The app's versions.
	 *
	 * @return array{slug:string,semver:string,status:string}|null The version, or null when none is published.
	 */
	private function newestPublished(array $versions): ?array {
		$chosen = null;
		foreach ($versions as $version) {
			if ($version['status'] === 'published' && $this->isNewer(version: $version, chosen: $chosen) === true) {
				$chosen = $version;
			}
		}

		return $chosen;
	}//end newestPublished()

	/**
	 * Whether a version is newer than the one chosen so far.
	 *
	 * @param array{slug:string,semver:string,status:string}      $version The version.
	 * @param array{slug:string,semver:string,status:string}|null $chosen  The version chosen so far, or null.
	 *
	 * @return bool
	 */
	private function isNewer(array $version, ?array $chosen): bool {
		return $chosen === null || version_compare($version['semver'], $chosen['semver'], '>') === true;
	}//end isNewer()

	/**
	 * Why the output path cannot be written, or null when it can.
	 *
	 * @param string $target The output path.
	 *
	 * @return string|null The reason.
	 */
	private static function outputRefusal(string $target): ?string {
		if ($target === '') {
			return '--output is required: where to write the archive.';
		}

		if (is_dir($target) === true) {
			return 'The output path "' . $target . '" is a folder; name the file.';
		}

		$folder = dirname($target);
		if (is_dir($folder) === false || is_writable($folder) === false) {
			return 'The folder "' . $folder . '" does not exist or cannot be written.';
		}

		return null;
	}//end outputRefusal()

	/**
	 * A trimmed option value, or null when it is empty.
	 *
	 * @param mixed $value The option value.
	 *
	 * @return string|null The value.
	 */
	private static function optionalString(mixed $value): ?string {
		$value = trim((string)$value);
		if ($value === '') {
			return null;
		}

		return $value;
	}//end optionalString()
}//end class
