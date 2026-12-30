<?php

/**
 * Handler for the buildiq.createApp MCP tool.
 *
 * Creates a new Buildiq virtual app with an initial draft ApplicationVersion.
 * Preset determines the version chain: "single", "dev-prod" or "dev-staging-prod".
 *
 * @category Service
 * @package  OCA\Buildiq\Mcp\Handler
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Mcp\Handler;

use OCA\Buildiq\Kernel\Contracts\ApplicationCreationServiceInterface;
use OCA\Buildiq\Support\ApplicationStories;

/**
 * Handles the buildiq.createApp tool invocation.
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-8
 */
class CreateAppHandler extends AbstractToolHandler {

	private const CREATE_PRESETS = ['single', 'dev-prod', 'dev-staging-prod'];

	/**
	 * Execute the createApp tool.
	 *
	 * @param array<string, mixed> $args Tool arguments (slug, name, description, preset).
	 *
	 * @return array<string, mixed>
	 */
	#[\Override]
	public function handle(array $args): array {
		$spec = self::specOf(args: $args);
		$argError = $this->validateArgs(slug: $spec['slug'], name: $spec['name'], preset: $spec['preset']);
		if ($argError !== null) {
			return $this->errorResult(error: 'invalid_arguments', message: $argError);
		}

		// Any signed-in user may create an app and becomes its owner, as in the
		// wizard; the copilot's approval step guards the write (ai-copilot spec).
		if ($this->requireAuthenticatedUser() === null) {
			return $this->errorResult(error: 'forbidden', message: 'You must be signed in.');
		}

		return $this->create(spec: $spec);
	}//end handle()

	/**
	 * Create the app and report it, or report that creating it failed.
	 *
	 * @param array<string, mixed> $spec The validated slug, name, description, preset and raw stories.
	 *
	 * @return array<string, mixed>
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ApplicationStories is a pure value reader with no collaborators.
	 */
	private function create(array $spec): array {
		try {
			$appUuid = $this->container->get(ApplicationCreationServiceInterface::class)->createApplication(
				['stories' => ApplicationStories::sanitise(stories: $spec['stories'])] + $spec
			);

			return $this->createdResult(spec: $spec, appUuid: $appUuid);
		} catch (\Throwable $e) {
			$this->logger->error(
				'Buildiq MCP: createApp failed',
				['slug' => $spec['slug'], 'exception' => $e->getMessage(), 'trace' => $e->getTraceAsString()]
			);
			return $this->errorResult(error: 'create_failed', message: 'Failed to create virtual app. See server logs for details.');
		}
	}//end create()

	/**
	 * The tool result for a created app.
	 *
	 * @param array<string, mixed> $spec    The validated app spec.
	 * @param string               $appUuid The uuid of the new app.
	 *
	 * @return array<string, mixed>
	 */
	private function createdResult(array $spec, string $appUuid): array {
		return [
			'success' => true,
			'created' => true,
			'app' => ['uuid' => $appUuid, 'slug' => $spec['slug'], 'name' => $spec['name'], 'preset' => $spec['preset']],
			'sources' => [$this->sourceDescriptor(uuid: $appUuid, slug: $spec['slug'], label: $spec['name'])],
		];
	}//end createdResult()

	/**
	 * The app spec the tool arguments describe, with their defaults.
	 *
	 * @param array<string, mixed> $args Tool arguments.
	 *
	 * @return array<string, mixed>
	 */
	private static function specOf(array $args): array {
		return [
			'slug' => (string)($args['slug'] ?? ''),
			'name' => (string)($args['name'] ?? ''),
			'description' => (string)($args['description'] ?? ''),
			'preset' => (string)($args['preset'] ?? 'dev-prod'),
			'stories' => ($args['stories'] ?? []),
		];
	}//end specOf()

	/**
	 * Validate the arguments for createApp, returning an error string or null on success.
	 *
	 * @param string $slug Application slug.
	 * @param string $name Application display name.
	 * @param string $preset Version chain preset.
	 *
	 * @return string|null
	 */
	private function validateArgs(string $slug, string $name, string $preset): ?string {
		if ($slug === '' || $this->isValidSlug(candidate: $slug) === false) {
			return "Invalid slug '{$slug}'.";
		}

		$nameError = $this->nameError(name: $name);
		if ($nameError !== null) {
			return $nameError;
		}

		if (in_array(needle: $preset, haystack: self::CREATE_PRESETS, strict: true) === false) {
			return "Invalid preset '{$preset}'.";
		}

		return null;
	}//end validateArgs()

	/**
	 * The refusal for a name outside 2 to 80 characters, or null when it fits.
	 *
	 * @param string $name Application display name.
	 *
	 * @return string|null
	 */
	private function nameError(string $name): ?string {
		$length = strlen($name);
		if ($length < 2 || $length > 80) {
			return 'Name must be between 2 and 80 characters.';
		}

		return null;
	}//end nameError()
}//end class
