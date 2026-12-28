<?php

/**
 * Buildiq CopilotPlanValidator
 *
 * Pure structural validator for a decoded copilot plan `{summary, steps[]}`
 * against the Buildiq MCP tool catalogue
 * (`BuildiqToolProvider::getToolDescriptors()`). Every step's `tool` must
 * be on the allow-list and every step's `arguments` must satisfy the
 * matching tool's JSON-Schema `inputSchema` for the six constraint kinds the
 * descriptors actually use (`required`, `enum`, `pattern`, `type`,
 * `minLength`/`maxLength`, `minimum`/`maximum`) — no JSON-Schema composer
 * dependency is added for this (design.md Decision 3, layer 2).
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
 * @spec openspec/specs/ai-copilot/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service\Copilot;

/**
 * Validates a copilot plan's steps against the tool catalogue's inputSchemas.
 *
 * Stateless / side-effect free: takes the decoded plan and the tool
 * descriptor array, returns a list of violations (empty = valid).
 *
 * @spec openspec/specs/ai-copilot/spec.md
 */
class CopilotPlanValidator {
	/**
	 * Validate a decoded plan against the tool catalogue.
	 *
	 * @param array<string, mixed> $plan Decoded plan `{summary, steps[]}`.
	 * @param array<int, array<string, mixed>> $toolDescriptors Tool catalogue (BuildiqToolProvider::getToolDescriptors()).
	 *
	 * @return array<int, array{stepIndex: int, message: string}> Empty when the plan is valid.
	 *
	 * @spec openspec/specs/ai-copilot/spec.md
	 */
	public function validate(array $plan, array $toolDescriptors): array {
		$steps = ($plan['steps'] ?? null);
		if (is_array($steps) === false) {
			return [['stepIndex' => -1, 'message' => 'Plan is missing a "steps" array.']];
		}

		if ($steps === []) {
			return [['stepIndex' => -1, 'message' => 'Plan has no steps.']];
		}

		return array_merge(
			$this->stepViolations(steps: $steps, descriptorsById: $this->descriptorsById(toolDescriptors: $toolDescriptors)),
			$this->storyViolations(stories: ($plan['stories'] ?? null), steps: array_values($steps))
		);
	}//end validate()

	/**
	 * The violations of the plan's user stories: each needs a role and a goal,
	 * and every `servedBy` index must point at an upsertSchema or upsertPage step.
	 * A plan without stories has none to check.
	 *
	 * @param mixed             $stories The plan's `stories`, if any.
	 * @param array<int, mixed> $steps   The plan's steps, in order.
	 *
	 * @return array<int, array{stepIndex: int, message: string}>
	 *
	 * @spec openspec/specs/ai-copilot/spec.md#requirement-the-plan-carries-user-stories-req-bqch-006
	 */
	private function storyViolations(mixed $stories, array $steps): array {
		if ($stories === null) {
			return [];
		}

		if ($this->isList(value: $stories) === false) {
			return [['stepIndex' => -1, 'message' => 'Plan "stories" must be a list.']];
		}

		$violations = [];
		foreach ($stories as $index => $story) {
			foreach ($this->storyProblems(story: $story, steps: $steps) as $problem) {
				$violations[] = ['stepIndex' => -1, 'message' => "Story {$index}: {$problem}"];
			}
		}

		return $violations;
	}//end storyViolations()

	/**
	 * What is wrong with one story.
	 *
	 * @param mixed             $story The story entry.
	 * @param array<int, mixed> $steps The plan's steps, in order.
	 *
	 * @return string[]
	 */
	private function storyProblems(mixed $story, array $steps): array {
		if (is_array($story) === false) {
			return ['is not an object.'];
		}

		return array_merge(
			$this->storyTextProblems(story: $story),
			$this->servedByProblems(servedBy: ($story['servedBy'] ?? []), steps: $steps)
		);
	}//end storyProblems()

	/**
	 * What is wrong with a story's role, goal and benefit.
	 *
	 * @param array<array-key, mixed> $story The story entry.
	 *
	 * @return string[]
	 */
	private function storyTextProblems(array $story): array {
		$blank    = static function (string $key) use ($story): bool {
			$value = ($story[$key] ?? null);

			return is_string($value) === false || trim($value) === '';
		};
		$problems = array_map(static fn(string $key): string => "has no {$key}.", array_values(array_filter(['role', 'goal'], $blank)));

		if (isset($story['benefit']) === true && is_string($story['benefit']) === false) {
			$problems[] = 'benefit must be a string.';
		}

		return $problems;
	}//end storyTextProblems()

	/**
	 * What is wrong with a story's `servedBy`: it must be a list of indexes of
	 * schema or page steps.
	 *
	 * @param mixed             $servedBy The story's servedBy value.
	 * @param array<int, mixed> $steps    The plan's steps, in order.
	 *
	 * @return string[]
	 */
	private function servedByProblems(mixed $servedBy, array $steps): array {
		if ($this->isList(value: $servedBy) === false) {
			return ['servedBy must be a list of step indexes.'];
		}

		$problems = [];
		foreach ($servedBy as $stepIndex) {
			$tool = $this->toolAt(steps: $steps, index: $stepIndex);
			if (in_array($tool, ['buildiq.upsertSchema', 'buildiq.upsertPage'], true) === false) {
				$problems[] = 'servedBy ' . json_encode($stepIndex) . ' does not point at a schema or page step.';
			}
		}

		return $problems;
	}//end servedByProblems()

	/**
	 * Whether a value is an array whose keys run 0..n-1 (an empty array counts).
	 *
	 * @param mixed $value The value to test.
	 *
	 * @return bool
	 */
	private function isList(mixed $value): bool {
		return is_array($value) === true && array_is_list($value) === true;
	}//end isList()

	/**
	 * The tool name of the step at an index, or an empty string when there is none.
	 *
	 * @param array<int, mixed> $steps The plan's steps, in order.
	 * @param mixed             $index The step index a story points at.
	 *
	 * @return string
	 */
	private function toolAt(array $steps, mixed $index): string {
		if (is_int($index) === false || is_array($steps[$index] ?? null) === false) {
			return '';
		}

		return (string)($steps[$index]['tool'] ?? '');
	}//end toolAt()

	/**
	 * The violations of every step, in step order.
	 *
	 * @param array<array-key, mixed> $steps The plan's steps.
	 * @param array<string, array<string, mixed>> $descriptorsById Tool descriptors keyed by id.
	 *
	 * @return array<int, array{stepIndex: int, message: string}>
	 */
	private function stepViolations(array $steps, array $descriptorsById): array {
		$violations = [];
		foreach (array_values($steps) as $index => $step) {
			$stepViolations = $this->validateStep(step: $step, index: $index, descriptorsById: $descriptorsById);
			$violations = array_merge($violations, $stepViolations);
		}

		return $violations;
	}//end stepViolations()

	/**
	 * The tool descriptors keyed by id; a descriptor without an id is dropped.
	 *
	 * @param array<int, array<string, mixed>> $toolDescriptors Tool catalogue.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function descriptorsById(array $toolDescriptors): array {
		$descriptorsById = [];
		foreach ($toolDescriptors as $descriptor) {
			$id = (string)($descriptor['id'] ?? '');
			if ($id !== '') {
				$descriptorsById[$id] = $descriptor;
			}
		}

		return $descriptorsById;
	}//end descriptorsById()

	/**
	 * Validate a single plan step.
	 *
	 * @param mixed $step Raw step entry.
	 * @param int $index Step index (for the violation report).
	 * @param array<string, array<string, mixed>> $descriptorsById Tool descriptors keyed by id.
	 *
	 * @return array<int, array{stepIndex: int, message: string}>
	 */
	private function validateStep(mixed $step, int $index, array $descriptorsById): array {
		if (is_array($step) === false) {
			return [['stepIndex' => $index, 'message' => 'Step is not an object.']];
		}

		return array_map(
			static fn (string $message): array => ['stepIndex' => $index, 'message' => "Step {$index}: {$message}"],
			$this->stepMessages(step: $step, descriptorsById: $descriptorsById)
		);
	}//end validateStep()

	/**
	 * What is wrong with a step object: an unknown tool, non-object arguments,
	 * or arguments that break the tool's inputSchema.
	 *
	 * @param array<array-key, mixed> $step The step object.
	 * @param array<string, array<string, mixed>> $descriptorsById Tool descriptors keyed by id.
	 *
	 * @return array<int, string> Violation messages, without the step prefix.
	 */
	private function stepMessages(array $step, array $descriptorsById): array {
		$tool = (string)($step['tool'] ?? '');
		if ($tool === '' || isset($descriptorsById[$tool]) === false) {
			$allowed = implode(', ', array_keys($descriptorsById));
			return ["unknown tool '{$tool}'. Allowed tools: {$allowed}."];
		}

		$arguments = ($step['arguments'] ?? []);
		if (is_array($arguments) === false) {
			return ["'arguments' must be an object."];
		}

		$inputSchema = (array)($descriptorsById[$tool]['inputSchema'] ?? []);
		return $this->argumentMessages(arguments: $arguments, schema: $inputSchema);
	}//end stepMessages()

	/**
	 * Validate a step's arguments against its tool's inputSchema.
	 *
	 * @param array<string, mixed> $arguments Step arguments.
	 * @param array<string, mixed> $schema The tool's inputSchema (`{type, properties, required}`).
	 *
	 * @return array<int, string> Violation messages, without the step prefix.
	 */
	private function argumentMessages(array $arguments, array $schema): array {
		$messages = $this->missingRequired(arguments: $arguments, schema: $schema);

		$properties = (array)($schema['properties'] ?? []);
		foreach ($properties as $key => $propertySchema) {
			if (array_key_exists($key, $arguments) === false || is_array($propertySchema) === false) {
				continue;
			}

			$message = (new PlanArgumentChecker())->problem(argument: new PlanArgument(key: (string)$key, value: $arguments[$key], schema: $propertySchema));
			if ($message !== null) {
				$messages[] = $message;
			}
		}

		return $messages;
	}//end argumentMessages()

	/**
	 * One message per required argument the step leaves out.
	 *
	 * @param array<string, mixed> $arguments Step arguments.
	 * @param array<string, mixed> $schema The tool's inputSchema.
	 *
	 * @return array<int, string>
	 */
	private function missingRequired(array $arguments, array $schema): array {
		$messages = [];
		foreach ((array)($schema['required'] ?? []) as $key) {
			if (array_key_exists((string)$key, $arguments) === false) {
				$messages[] = "missing required argument '{$key}'.";
			}
		}

		return $messages;
	}//end missingRequired()

}//end class
