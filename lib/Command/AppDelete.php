<?php

/**
 * Buildiq AppDelete Command
 *
 * Occ command that deletes a buildiq app and its versions after confirmation.
 * The app's registers and records stay unless asked, and anything it tried and
 * failed to remove is listed.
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
 * @spec openspec/changes/archive/2026-11-24-lifecycle-import-app-and-cli/specs/app-management-cli/spec.md#requirement-delete-an-app-from-the-command-line-req-bqic-007
 */

declare(strict_types=1);

namespace OCA\Buildiq\Command;

use OCA\Buildiq\Kernel\Contracts\AppCatalogueInterface;
use OCA\Buildiq\Kernel\Contracts\ApplicationDeletionServiceInterface;
use OCA\Buildiq\Support\ObjectRecord;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

/**
 * `occ buildiq:app:delete <slug>`.
 *
 * @spec openspec/changes/archive/2026-11-24-lifecycle-import-app-and-cli/specs/app-management-cli/spec.md#requirement-delete-an-app-from-the-command-line-req-bqic-007
 */
class AppDelete extends Command {
	/**
	 * Constructor.
	 *
	 * @param AppCatalogueInterface                        $catalogue Finds the app by slug.
	 * @param ApplicationDeletionServiceInterface $deletion  The deletion the browser uses.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly AppCatalogueInterface $catalogue,
		private readonly ApplicationDeletionServiceInterface $deletion,
	) {
		parent::__construct();
	}//end __construct()

	/**
	 * Configure the command name, description, argument and options.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-lifecycle-import-app-and-cli/specs/app-management-cli/spec.md#requirement-delete-an-app-from-the-command-line-req-bqic-007
	 */
	#[\Override]
	protected function configure(): void {
		$this->setName(name: 'buildiq:app:delete')
			->setDescription(description: 'Delete a buildiq app and its versions; its registers and records stay unless asked.')
			->addArgument('slug', InputArgument::REQUIRED, 'The slug of the app to delete.')
			->addOption('force', 'f', InputOption::VALUE_NONE, 'Delete without asking for confirmation.')
			->addOption('delete-data', null, InputOption::VALUE_NONE, 'Also delete the app\'s registers and their records.');
	}//end configure()

	/**
	 * Execute the command.
	 *
	 * @param InputInterface  $input  The command input.
	 * @param OutputInterface $output The command output.
	 *
	 * @return int Command exit code: 0 deleted or declined, 1 when something was left, 2 for an unknown slug.
	 *
	 * @spec openspec/changes/archive/2026-11-24-lifecycle-import-app-and-cli/specs/app-management-cli/spec.md#requirement-delete-an-app-from-the-command-line-req-bqic-007
	 */
	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$slug = (string)$input->getArgument('slug');
		$uuid = $this->uuidOf(slug: $slug);
		if ($uuid === null) {
			$output->writeln('<error>No app with the slug "' . $slug . '".</error>');
			return Command::INVALID;
		}

		$deleteData = (bool)$input->getOption('delete-data');
		$forced = (bool)$input->getOption('force');
		if ($forced === false && $this->confirmed(io: [$input, $output], prompt: $this->deletePrompt(slug: $slug, deleteData: $deleteData)) === false) {
			$output->writeln('Nothing was deleted.');
			return Command::SUCCESS;
		}

		return $this->deleteAndReport(app: ['uuid' => $uuid, 'slug' => $slug, 'deleteData' => $deleteData], output: $output);
	}//end execute()

	/**
	 * Delete the app and say what went, or which registers were left behind.
	 *
	 * @param array{uuid: string, slug: string, deleteData: bool} $app    The app and whether its data goes too.
	 * @param OutputInterface                                     $output The command output.
	 *
	 * @return int The command exit code.
	 *
	 * @spec openspec/changes/archive/2026-11-24-lifecycle-import-app-and-cli/specs/app-management-cli/spec.md#requirement-delete-an-app-from-the-command-line-req-bqic-007
	 */
	private function deleteAndReport(array $app, OutputInterface $output): int {
		$orphaned = $this->runDeletion(app: $app);

		if ($orphaned !== []) {
			$output->writeln($this->orphanLines(slug: $app['slug'], orphaned: $orphaned));
			return Command::FAILURE;
		}

		$output->writeln($this->deletedLine(slug: $app['slug'], deleteData: $app['deleteData']));
		return Command::SUCCESS;
	}//end deleteAndReport()

	/**
	 * Delete the app, wiping its data only when the operator asked for it.
	 *
	 * @param array{uuid: string, slug: string, deleteData: bool} $app The app to delete.
	 *
	 * @return array<int,string> The resources that could not be removed.
	 */
	private function runDeletion(array $app): array {
		if ($app['deleteData'] === true) {
			return $this->deletion->deleteApplicationAndData(appUuid: $app['uuid'], appSlug: $app['slug']);
		}

		return $this->deletion->deleteApplication(appUuid: $app['uuid'], appSlug: $app['slug']);
	}//end runDeletion()

	/**
	 * The uuid of the app with this slug, or null when there is none.
	 *
	 * @param string $slug The app slug.
	 *
	 * @return string|null The uuid.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function uuidOf(string $slug): ?string {
		$app = $this->catalogue->app(slug: $slug);
		if ($app === null) {
			return null;
		}

		return ObjectRecord::uuid(record: $app);
	}//end uuidOf()

	/**
	 * The error lines naming what could not be removed.
	 *
	 * @param string       $slug     The app slug.
	 * @param array<mixed> $orphaned The resources left behind.
	 *
	 * @return array<int,string> One line each.
	 */
	private function orphanLines(string $slug, array $orphaned): array {
		$lines = ['<error>Deleted "' . $slug . '", but these could not be removed:</error>'];
		foreach ($orphaned as $resource) {
			$lines[] = '  - ' . $resource;
		}

		return $lines;
	}//end orphanLines()

	/**
	 * The success line, saying whether the data went too.
	 *
	 * @param string $slug       The app slug.
	 * @param bool   $deleteData Whether the data was deleted too.
	 *
	 * @return string The line.
	 */
	private function deletedLine(string $slug, bool $deleteData): string {
		$kept = ' Its registers and records were kept.';
		if ($deleteData === true) {
			$kept = ' Its registers and records were deleted too.';
		}

		return '<info>Deleted the app "' . $slug . '" and its versions.' . $kept . '</info>';
	}//end deletedLine()

	/**
	 * Ask whether to go on; no answer (a non-interactive run) is no.
	 *
	 * @param array{0: InputInterface, 1: OutputInterface} $io     The command input and output.
	 * @param string                                       $prompt The question to confirm.
	 *
	 * @return bool True when confirmed.
	 *
	 * @spec openspec/changes/archive/2026-11-24-lifecycle-import-app-and-cli/specs/app-management-cli/spec.md#requirement-delete-an-app-from-the-command-line-req-bqic-007
	 */
	private function confirmed(array $io, string $prompt): bool {
		$helper = $this->getHelper(name: 'question');
		if (($helper instanceof QuestionHelper) === false) {
			return false;
		}

		return (bool)$helper->ask($io[0], $io[1], new ConfirmationQuestion($prompt . '? [y/N] ', false));
	}//end confirmed()

	/**
	 * What the delete asks the operator to confirm.
	 *
	 * @param string $slug       The app slug.
	 * @param bool   $deleteData Whether the data goes too.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/archive/2026-11-24-lifecycle-import-app-and-cli/specs/app-management-cli/spec.md#requirement-delete-an-app-from-the-command-line-req-bqic-007
	 */
	private function deletePrompt(string $slug, bool $deleteData): string {
		$what = 'Delete the app "' . $slug . '" and its versions';
		if ($deleteData === true) {
			$what .= ', AND its registers and records';
		}

		return $what;
	}//end deletePrompt()
}//end class
