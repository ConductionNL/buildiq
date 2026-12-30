<?php

/**
 * Buildiq CopilotAssistService
 *
 * The builder assist: a maker writing a FEEL condition, a decision table row,
 * a field mapping or a webhook payload template asks the language model to
 * write it from a plain request (`write`) or to explain the current value
 * (`explain`). The answer is checked before it is returned: a condition must
 * parse with FeelParser, every cell of a row must pass the cell grammar, a
 * mapping must be JSON whose keys are properties of the target schema, a
 * payload template must be JSON. A refused answer gets one repair round-trip;
 * a second refusal is the 422 `assist_invalid` envelope with the checker's
 * message. The assist writes nothing.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service\Copilot
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/ai-builder-assist/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service\Copilot;

use OCA\Buildiq\Exception\CopilotException;
use OCA\Buildiq\Kernel\Contracts\ApplicationVersionServiceInterface;
use OCA\Buildiq\Service\CopilotService;
use OCA\Buildiq\Service\FeelCellCondition;
use OCA\Buildiq\Service\FeelParser;
use OCA\Buildiq\Service\RegistrationFormTargetSchemaReader;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use Throwable;
use OCA\Buildiq\Support\SlugSearch;

/**
 * Proposes or explains one builder expression, checked before it is returned.
 *
 * @spec openspec/specs/ai-builder-assist/spec.md
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) SlugSearch is a call adapter over
 *   OpenRegister's slug search (one published method, two signatures), not a
 *   collaborator of its own; it took this class from 12 to 13. CopilotAssistPrompt holds
 *   this class's prompt text, split out to keep the method count down.
 */
class CopilotAssistService {

	/**
	 * The editor fields the assist can write.
	 *
	 * @var string[]
	 */
	public const TARGETS = ['feel-condition', 'decision-rule', 'field-mapping', 'payload-template'];

	/**
	 * Write a value from the request, or explain the current one.
	 *
	 * @var string[]
	 */
	public const MODES = ['write', 'explain'];

	/**
	 * Longest request or current value the assist reads.
	 *
	 * @var integer
	 */
	public const MAX_TEXT_LENGTH = 2000;

	/**
	 * Most names of one kind (columns, paths, properties) put into a prompt.
	 *
	 * @var integer
	 */
	private const MAX_NAMES = 200;

	/**
	 * Longest single name put into a prompt.
	 *
	 * @var integer
	 */
	private const MAX_NAME_LENGTH = 128;

	/**
	 * Register carrying Application and ApplicationVersion rows.
	 *
	 * @var string
	 */
	private const REGISTER_SLUG = 'buildiq';

	/**
	 * Schema of an ApplicationVersion row.
	 *
	 * @var string
	 */
	private const APPLICATION_VERSION_SCHEMA = 'applicationVersion';

	/**
	 * Checks the shape and length of an ask.
	 *
	 * @var CopilotAskValidator
	 */
	private readonly CopilotAskValidator $askValidator;

	/**
	 * Checks a model answer against the target's grammar.
	 *
	 * @var CopilotAnswerChecker
	 */
	private readonly CopilotAnswerChecker $checker;

	/**
	 * Constructor.
	 *
	 * @param CopilotService                     $copilotService Availability and the app write-role check.
	 * @param CopilotTextTask                    $textTask       The language model seam.
	 * @param FeelParser                         $feelParser     The server FEEL grammar.
	 * @param FeelCellCondition                  $cellCondition  The decision-table cell grammar.
	 * @param RegistrationFormTargetSchemaReader $schemaReader   Reads a schema's property names.
	 * @param ObjectServiceInterface             $objectService  Reads the app's versions.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly CopilotService $copilotService,
		private readonly CopilotTextTask $textTask,
		FeelParser $feelParser,
		FeelCellCondition $cellCondition,
		private readonly RegistrationFormTargetSchemaReader $schemaReader,
		private readonly ObjectServiceInterface $objectService,
	) {
		$this->askValidator = new CopilotAskValidator();
		$this->checker      = new CopilotAnswerChecker(feelParser: $feelParser, cellCondition: $cellCondition);
	}//end __construct()

	/**
	 * Propose a checked value, or explain the current one.
	 *
	 * @param array<string, string> $ask     The ask: `target` (one of {@see self::TARGETS}), `mode` (one of {@see self::MODES}),
	 *                                       `request` (the maker's plain request, write mode) and `current` (the editor's
	 *                                       current value: explain mode, context in write mode).
	 * @param string               $appSlug The app being edited.
	 * @param array<string, mixed> $context Names only: `columns`, `paths`, `register`, `targetSchema`, `triggerSchema`.
	 * @param string               $userId  Acting user's UID.
	 *
	 * @return array{mode: string, explanation: string, value?: mixed}
	 *
	 * @throws CopilotException 422 on bad arguments or a twice-refused answer, 403/404 on scope, 503 unavailable, 502 provider.
	 *
	 * @spec openspec/specs/ai-builder-assist/spec.md#requirement-the-assist-proposes-a-checked-value-req-bqch-002
	 * @spec openspec/specs/ai-builder-assist/spec.md#requirement-the-assist-explains-the-current-value-req-bqch-003
	 * @spec openspec/specs/ai-builder-assist/spec.md#requirement-the-assist-writes-nothing-and-respects-app-access-req-bqch-004
	 */
	public function assist(array $ask, string $appSlug, array $context, string $userId): array {
		$ask = [
			'target' => (string)($ask['target'] ?? ''),
			'mode' => (string)($ask['mode'] ?? ''),
			'request' => (string)($ask['request'] ?? ''),
			'current' => (string)($ask['current'] ?? ''),
		];
		$this->askValidator->assertArguments(ask: $ask, appSlug: $appSlug);

		$app = $this->copilotService->requireWritableApp(appSlug: $appSlug, userId: $userId);
		$names = $this->assistNames(ask: $ask, scope: ['app' => $app, 'context' => $context]);
		$turn = ['ask' => $ask, 'names' => $names, 'manager' => $this->requireManager(), 'userId' => $userId, 'appSlug' => $appSlug];

		return $this->converse(turn: $turn);
	}//end assist()

	/**
	 * The names the prompt carries: the editor's context, and the target schema's properties for a field mapping.
	 *
	 * @param array<string, string>    $ask   The normalised ask.
	 * @param array<string, mixed>     $scope The `app` being edited and the editor's `context`.
	 *
	 * @return array<string, mixed>
	 */
	private function assistNames(array $ask, array $scope): array {
		$names = $this->contextNames(target: $ask['target'], context: $scope['context']);
		if ($ask['target'] === 'field-mapping' && $ask['mode'] === 'write') {
			$names['properties'] = $this->targetSchemaProperties(app: $scope['app'], context: $scope['context']);
		}

		return $names;
	}//end assistNames()

	/**
	 * Ask the model, and once more with the checker's complaint when the first answer fails the check.
	 *
	 * @param array<string, mixed> $turn The `ask`, its `names`, the text-task `manager`, the `userId` and the `appSlug`.
	 *
	 * @return array{mode: string, explanation: string, value?: mixed}
	 *
	 * @throws CopilotException 422 when the repaired answer is refused too, 502 from the provider.
	 */
	private function converse(array $turn): array {
		$prompts = new CopilotAssistPrompt();
		$prompt = $prompts->build(ask: $turn['ask'], names: $turn['names']);
		[$answer, $error, $raw] = $this->askOnce(turn: $turn, prompt: $prompt);
		if ($answer !== null) {
			return $answer;
		}

		// Exactly one repair round-trip, as the plan has (REQ-OBAIC-002).
		[$answer, $error] = $this->askOnce(turn: $turn, prompt: $prompts->repair(prompt: $prompt, refusal: ['previous' => $raw, 'error' => $error]));
		if ($answer !== null) {
			return $answer;
		}

		throw new CopilotException(errorCode: 'assist_invalid', message: $error, httpStatus: 422);
	}//end converse()

	/**
	 * One round trip: run the prompt and check the answer.
	 *
	 * @param array<string, mixed> $turn   The conversation's `ask`, `names`, `manager`, `userId` and `appSlug`.
	 * @param string               $prompt The prompt to run.
	 *
	 * @return array{0: array<string, mixed>|null, 1: string, 2: string} `[answer|null, checker message, raw text]`.
	 */
	private function askOnce(array $turn, string $prompt): array {
		$raw = $this->textTask->run(manager: $turn['manager'], prompt: $prompt, userId: $turn['userId'], options: ['appSlug' => $turn['appSlug']]);
		[$answer, $error] = $this->checkAnswer(target: $turn['ask']['target'], mode: $turn['ask']['mode'], raw: $raw, names: $turn['names']);

		return [$answer, $error, $raw];
	}//end askOnce()

	/**
	 * The text-task manager, or a 503 when the copilot is not available here.
	 *
	 * @return mixed The manager the text task runs on.
	 *
	 * @throws CopilotException (503) When the copilot is not available on this server.
	 */
	private function requireManager(): mixed {
		$health = $this->copilotService->health();
		$manager = null;
		if (($health['available'] ?? false) === true) {
			$manager = $this->textTask->manager();
		}

		if ($manager === null) {
			throw new CopilotException(
				errorCode: (string)($health['reason'] ?? 'unsupported_server'),
				message: 'The AI copilot is not available on this server.',
				httpStatus: 503
			);
		}

		return $manager;
	}//end requireManager()




	/**
	 * The names the prompt may carry, read from the request context: strings
	 * only, trimmed, de-duplicated and capped. Never record values.
	 *
	 * @param string               $target  The editor field.
	 * @param array<string, mixed> $context The request context.
	 *
	 * @return array<string, string[]>
	 *
	 * @throws CopilotException (422 invalid_arguments) When a decision row has no input columns.
	 */
	private function contextNames(string $target, array $context): array {
		$names = [
			'columns' => $this->nameList(raw: ($context['columns'] ?? [])),
			'paths' => $this->nameList(raw: ($context['paths'] ?? [])),
			'triggerSchema' => $this->nameList(raw: [($context['triggerSchema'] ?? '')]),
			'targetSchema' => $this->nameList(raw: [($context['targetSchema'] ?? '')]),
		];

		if ($target === 'decision-rule' && $names['columns'] === []) {
			throw new CopilotException(
				errorCode: 'invalid_arguments',
				message: 'Add an input column before asking for a rule.',
				httpStatus: 422
			);
		}

		return $names;
	}//end contextNames()

	/**
	 * A clean list of names from a raw request value.
	 *
	 * @param mixed $raw A list of names.
	 *
	 * @return string[]
	 */
	private function nameList(mixed $raw): array {
		if (is_array($raw) === false) {
			return [];
		}

		$trimmed = array_map('trim', array_filter($raw, 'is_string'));
		$usable = array_filter($trimmed, static fn (string $name): bool => $name !== '' && mb_strlen($name) <= self::MAX_NAME_LENGTH);

		return array_slice(array_values(array_unique($usable)), 0, self::MAX_NAMES);
	}//end nameList()

	/**
	 * The property names of the mapping's target schema, resolved only among
	 * the app's own registers.
	 *
	 * @param array<string, mixed> $app     The Application record.
	 * @param array<string, mixed> $context The request context.
	 *
	 * @return string[]
	 *
	 * @throws CopilotException (422) Without a target schema, (404) when the app holds no such schema.
	 *
	 * @spec openspec/specs/ai-builder-assist/spec.md#requirement-the-assist-writes-nothing-and-respects-app-access-req-bqch-004
	 */
	private function targetSchemaProperties(array $app, array $context): array {
		$schemaSlug = $this->contextString(context: $context, key: 'targetSchema');
		if ($schemaSlug === '') {
			throw new CopilotException(
				errorCode: 'invalid_arguments',
				message: 'Pick a target schema before asking for a field mapping.',
				httpStatus: 422
			);
		}

		$registers = $this->appRegisterSlugs(app: $app);
		$wanted = $this->contextString(context: $context, key: 'register');
		if ($wanted !== '') {
			$registers = array_values(array_intersect($registers, [$wanted]));
		}

		foreach ($registers as $registerSlug) {
			$read = $this->schemaReader->read(registerSlug: $registerSlug, schemaSlug: $schemaSlug);
			if (is_array($read['properties'] ?? null) === true) {
				return array_values(array_map('strval', $read['properties']));
			}
		}

		throw new CopilotException(
			errorCode: 'not_found',
			message: "This app has no schema '{$schemaSlug}'.",
			httpStatus: 404
		);
	}//end targetSchemaProperties()

	/**
	 * One trimmed string from the request context, '' when absent or not a string.
	 *
	 * @param array<string, mixed> $context The request context.
	 * @param string               $key     The context key.
	 *
	 * @return string
	 */
	private function contextString(array $context, string $key): string {
		$value = ($context[$key] ?? '');
		if (is_string($value) === false) {
			return '';
		}

		return trim($value);
	}//end contextString()

	/**
	 * The registers an app owns: each version's register and its bound data registers.
	 *
	 * @param array<string, mixed> $app The Application record.
	 *
	 * @return string[]
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function appRegisterSlugs(array $app): array {
		$registers = $this->versionRegisterSlugs(app: $app);
		foreach ((array)($app['dataRegisters'] ?? []) as $binding) {
			if (is_array($binding) === true) {
				$registers[] = (string)($binding['register'] ?? '');
			}
		}

		return array_values(array_unique(array_filter($registers, static fn (string $slug): bool => $slug !== '')));
	}//end appRegisterSlugs()

	/**
	 * The register slug of each of the app's versions: the version's own
	 * register, else the one its slug names.
	 *
	 * @param array<string, mixed> $app The Application record.
	 *
	 * @return string[] Register slugs, '' for a version that names none.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function versionRegisterSlugs(array $app): array {
		$registers = [];
		$appSlug = (string)($app['slug'] ?? '');
		foreach ($this->appVersions(app: $app) as $item) {
			$version = ObjectRecord::castArray(object: $item);
			$register = (string)($version['register'] ?? '');
			if ($register === '' && (string)($version['slug'] ?? '') !== '') {
				$register = ApplicationVersionServiceInterface::VERSION_REGISTER_PREFIX . $appSlug . '-' . (string)$version['slug'];
			}

			$registers[] = $register;
		}

		return $registers;
	}//end versionRegisterSlugs()

	/**
	 * The app's ApplicationVersion objects the caller may read; none when the
	 * app has no id or the search fails.
	 *
	 * @param array<string, mixed> $app The Application record.
	 *
	 * @return array<int, mixed>
	 */
	private function appVersions(array $app): array {
		$appUuid = (string)($app['uuid'] ?? ($app['id'] ?? ''));
		$versions = [];
		if ($appUuid !== '') {
			try {
				$versions = (new SlugSearch(register: self::REGISTER_SLUG, schema: self::APPLICATION_VERSION_SCHEMA))->run(
					objectService: $this->objectService,
					filters: ['application' => $appUuid],
					rbac: true,
					multitenancy: false
				);
			} catch (Throwable $e) {
				$versions = [];
			}
		}

		if (is_array($versions) === false) {
			return [];
		}

		return $versions;
	}//end appVersions()

	/**
	 * Check a model answer against the target's grammar.
	 *
	 * @param string $target The construct the answer is for.
	 * @param string $mode Write or explain.
	 * @param string $raw The model's raw answer.
	 * @param array<string,mixed> $names The names the answer may use.
	 *
	 * @return array{0:array<string,mixed>|null,1:string} The answer, or null and why it was refused.
	 *
	 * @spec openspec/specs/ai-copilot/spec.md
	 */
	public function checkAnswer(string $target, string $mode, string $raw, array $names): array {
		return $this->checker->checkAnswer(ask: ['target' => $target, 'mode' => $mode, 'names' => $names], raw: $raw);
	}//end checkAnswer()
}//end class
