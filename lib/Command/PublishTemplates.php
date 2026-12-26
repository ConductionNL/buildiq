<?php

/**
 * Buildiq PublishTemplates Command
 *
 * Occ command that seeds the GitHub-only store by publishing the seeded
 * `application-template` objects to GitHub as `buildiq-app` repos. Each
 * targeted template is serialized (AppRepoSerializer::serializeTemplate) and
 * published through GitHubAppSyncService::publishTemplate — every GitHub write
 * routes through OpenRegister's credential broker, so the credential token
 * never reaches Buildiq.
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
 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Command;

use OCA\Buildiq\Kernel\Contracts\GitHubAppSyncServiceInterface;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;
use OCA\Buildiq\Support\SlugSearch;

/**
 * Occ buildiq:templates:publish.
 *
 * Publishes seeded `application-template` objects to GitHub as `buildiq-app`
 * repos (the GitHub-only store's seed operation). A single template failure is
 * collected and reported without aborting the rest; the command exits non-zero
 * when any template fails.
 *
 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
 */
class PublishTemplates extends Command {
	/**
	 * The shared Buildiq register slug.
	 */
	private const REGISTER_SLUG = 'buildiq';

	/**
	 * The ApplicationTemplate schema slug (seeded store templates).
	 */
	private const TEMPLATE_SCHEMA = 'application-template';

	/**
	 * Constructor.
	 *
	 * @param GitHubAppSyncServiceInterface $syncService The broker-routed GitHub sync service.
	 * @param ObjectServiceInterface $objectService OpenRegister object service (template lookup).
	 * @param LoggerInterface $logger PSR logger (secret-free diagnostics only).
	 *
	 * @return void
	 */
	public function __construct(
		private readonly GitHubAppSyncServiceInterface $syncService,
		private readonly ObjectServiceInterface $objectService,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct();
	}//end __construct()

	/**
	 * Configure the command name, description, and options.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/github-app-repo-format/spec.md
	 */
	#[\Override]
	protected function configure(): void {
		$this->setName(name: 'buildiq:templates:publish')
			->setDescription(description: 'Publish seeded Buildiq application-templates to GitHub as buildiq-app repos.')
			->addOption('credential', null, InputOption::VALUE_REQUIRED, 'The github broker credential UUID to publish with (required).')
			->addOption('org', null, InputOption::VALUE_REQUIRED, 'Org to publish the repos under (omit = the credential user\'s account).')
			->addOption('user', null, InputOption::VALUE_REQUIRED, 'The credential owner / acting user UID (broker identity).')
			->addOption('slug', null, InputOption::VALUE_REQUIRED, 'Publish only this template slug (omit = all seeded templates).')
			->addOption('visibility', null, InputOption::VALUE_REQUIRED, 'Fresh-repo visibility: public|private (default public).', 'public')
			->addOption('dry-run', null, InputOption::VALUE_NONE, 'List the templates that would be published without calling GitHub.');
	}//end configure()

	/**
	 * Execute the command.
	 *
	 * @param InputInterface $input The command input.
	 * @param OutputInterface $output The command output.
	 *
	 * @return int Command exit code.
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 */
	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$problem = $this->optionProblem(input: $input);
		if ($problem !== null) {
			$output->writeln('<error>' . $problem . '</error>');
			return Command::INVALID;
		}

		$slug = $this->optionOrNull(value: $input->getOption('slug'));
		$dryRun = (bool)$input->getOption('dry-run');

		if ($this->brokerMissing(dryRun: $dryRun) === true) {
			$output->writeln('<error>The OpenRegister credential broker is not available on this instance — cannot publish.</error>');
			return Command::FAILURE;
		}

		$templates = $this->resolveTemplates(slug: $slug);
		if ($templates === []) {
			$output->writeln('<comment>No seeded application-templates found' . $this->scopeNote(slug: $slug) . '.</comment>');
			return Command::SUCCESS;
		}

		$target = new PublishTarget(
			credentialId: trim((string)$input->getOption('credential')),
			org: $this->optionOrNull(value: $input->getOption('org')),
			user: $this->optionOrNull(value: $input->getOption('user')),
			visibility: (string)$input->getOption('visibility')
		);
		$failed = $this->publishAll(templates: $templates, target: $target, dryRun: $dryRun, output: $output);

		if ($failed > 0) {
			return Command::FAILURE;
		}

		return Command::SUCCESS;
	}//end execute()

	/**
	 * What is wrong with the required options, or null when they are fine.
	 *
	 * @param InputInterface $input The command input.
	 *
	 * @return string|null The problem.
	 */
	private function optionProblem(InputInterface $input): ?string {
		if (trim((string)$input->getOption('credential')) === '') {
			return '--credential is required (the github broker credential UUID).';
		}

		if (in_array((string)$input->getOption('visibility'), ['public', 'private'], true) === false) {
			return '--visibility must be "public" or "private".';
		}

		return null;
	}//end optionProblem()

	/**
	 * Whether a real publish lacks the OpenRegister credential broker.
	 *
	 * @param bool $dryRun Whether this is a dry run.
	 *
	 * @return bool True when publishing cannot go ahead.
	 */
	private function brokerMissing(bool $dryRun): bool {
		return $dryRun === false && $this->syncService->isBrokerAvailable() === false;
	}//end brokerMissing()

	/**
	 * The " for slug ..." suffix of the nothing-found notice.
	 *
	 * @param string|null $slug The requested slug.
	 *
	 * @return string The suffix, empty without a slug.
	 */
	private function scopeNote(?string $slug): string {
		if ($slug === null) {
			return '';
		}

		return ' for slug "' . $slug . '"';
	}//end scopeNote()

	/**
	 * Publish each template, printing a per-template result line and a summary.
	 *
	 * @param array<int,array<string,mixed>> $templates The seeded templates to publish.
	 * @param PublishTarget $target The credential, org, acting user and visibility.
	 * @param bool $dryRun When true, list only (no GitHub calls).
	 * @param OutputInterface $output The command output.
	 *
	 * @return int The count of hard failures.
	 */
	private function publishAll(
		array $templates,
		PublishTarget $target,
		bool $dryRun,
		OutputInterface $output,
	): int {
		$published = 0;
		$failed = 0;
		foreach ($templates as $template) {
			$templateSlug = (string)($template['slug'] ?? '(unknown)');

			if ($dryRun === true) {
				$output->writeln('  <info>[dry-run]</info> ' . $templateSlug . ' -> buildiq-' . $templateSlug);
				++$published;
				continue;
			}

			$result = $this->publishOne(template: $template, target: $target);
			$outcome = (string)($result['outcome'] ?? 'unknown_error');

			if ($outcome === GitHubAppSyncServiceInterface::OUTCOME_OK) {
				$output->writeln('  <info>OK</info>    ' . $templateSlug . ' -> ' . ((string)($result['repoUrl'] ?? '')));
				++$published;
				continue;
			}

			$output->writeln('  <error>FAIL</error>  ' . $templateSlug . ' -> ' . $outcome);
			++$failed;
		}//end foreach

		$output->writeln('');
		$output->writeln('Published: ' . $published . '  Failed: ' . $failed);

		return $failed;
	}//end publishAll()

	/**
	 * Publish a single template (never-throw — a thrown error is an outcome).
	 *
	 * @param array<string,mixed> $template The template object.
	 * @param PublishTarget $target The credential, org, acting user and visibility.
	 *
	 * @return array<string,mixed> The publishTemplate outcome array.
	 */
	private function publishOne(array $template, PublishTarget $target): array {
		try {
			return $this->syncService->publishTemplate(
				template: $template,
				repo: $target->brokeredRepo()
			);
		} catch (Throwable $e) {
			return ['outcome' => 'error: ' . $e->getMessage()];
		}
	}//end publishOne()

	/**
	 * Resolve seeded `application-template` objects from the shared buildiq
	 * register (optionally narrowed to one slug) via the real ObjectService
	 * searchObjectsBySlug API, filtering to the seeded set client-side.
	 *
	 * @param string|null $slug Optional single template slug (null = all seeded templates).
	 *
	 * @return array<int,array<string,mixed>> The seeded template objects (jsonSerialize shape).
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function resolveTemplates(?string $slug): array {
		$filters = [];
		if ($slug !== null) {
			$filters['slug'] = $slug;
		}

		return $this->acceptedTemplates(results: $this->searchTemplates(filters: $filters), slug: $slug);
	}//end resolveTemplates()

	/**
	 * The template objects matching the filters, or [] when the lookup fails.
	 *
	 * @param array<string,string> $filters The search filters.
	 *
	 * @return mixed
	 */
	private function searchTemplates(array $filters): mixed {
		try {
			// System context (occ command): seeded templates are Conduction-
			// curated store content, not per-user data.
			return (new SlugSearch(register: self::REGISTER_SLUG, schema: self::TEMPLATE_SCHEMA))->run(
				objectService: $this->objectService,
				filters: $filters,
				rbac: false,
				multitenancy: false
			);
		} catch (Throwable $e) {
			$this->logger->warning('Buildiq: template lookup failed: ' . $e->getMessage());
			return [];
		}
	}//end searchTemplates()

	/**
	 * The search results that are templates this run publishes, as arrays.
	 *
	 * @param mixed       $results The search results.
	 * @param string|null $slug    The one template asked for, or null for all.
	 *
	 * @return array<int,array<string,mixed>>
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function acceptedTemplates(mixed $results, ?string $slug): array {
		if (is_array($results) === false) {
			return [];
		}

		$templates = [];
		foreach ($results as $result) {
			$data = ObjectRecord::serialised(object: $result);
			if ($this->acceptsTemplate(template: $data, slug: $slug) === true) {
				$templates[] = $data;
			}
		}

		return $templates;
	}//end acceptedTemplates()

	/**
	 * Whether a resolved row is a seeded template matching the optional slug
	 * filter (client-side re-check; OR slug filtering is not always exact).
	 *
	 * @param array<string,mixed> $template The normalised template object.
	 * @param string|null $slug Optional slug filter (null = any).
	 *
	 * @return bool
	 */
	private function acceptsTemplate(array $template, ?string $slug): bool {
		$flag = ($template['isSeeded'] ?? false);
		$seeded = ($flag === true || in_array((string)$flag, ['1', 'true'], true) === true);
		if ($seeded === false) {
			return false;
		}

		if ($slug !== null && (string)($template['slug'] ?? '') !== $slug) {
			return false;
		}

		return true;
	}//end acceptsTemplate()

	/**
	 * Normalise an option value to a non-empty string or null.
	 *
	 * @param mixed $value The raw option value.
	 *
	 * @return string|null
	 */
	private function optionOrNull(mixed $value): ?string {
		if (is_string($value) === false) {
			return null;
		}

		$trimmed = trim($value);
		if ($trimmed === '') {
			return null;
		}

		return $trimmed;
	}//end optionOrNull()
}//end class
