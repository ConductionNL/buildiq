<?php

/**
 * Checks one argument of a copilot plan step against its property schema.
 *
 * @category Service
 * @package  OCA\Buildiq\Service\Copilot
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/ai-copilot/spec.md
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service\Copilot;

/**
 * The six constraint kinds the tool descriptors use: `type`, `enum`, `pattern`,
 * `minLength`/`maxLength` and `minimum`/`maximum`. Split out of CopilotPlanValidator.
 *
 * @spec openspec/specs/ai-copilot/spec.md
 */
class PlanArgumentChecker {

	/**
	 * Validate a single argument value against its property schema.
	 *
	 * Supports the six constraint kinds the descriptors actually use:
	 * `type`, `enum`, `pattern`, `minLength`/`maxLength`, `minimum`/`maximum`.
	 *
	 * @param PlanArgument $argument The argument and its property schema.
	 *
	 * @return string|null Violation message, or null when valid.
	 *
	 * @spec openspec/specs/ai-copilot/spec.md
	 */
	public function problem(PlanArgument $argument): ?string {
		$typeError = $this->validateType(argument: $argument);
		if ($typeError !== null) {
			return $typeError;
		}

		$enumError = $this->validateEnum(argument: $argument);
		if ($enumError !== null) {
			return $enumError;
		}

		return $this->validateKindConstraints(argument: $argument);
	}//end problem()

	/**
	 * Validate the JSON-Schema `type` constraint, when the property declares one.
	 *
	 * @param PlanArgument $argument The argument and its property schema.
	 *
	 * @return string|null Violation message, or null when valid.
	 */
	private function validateType(PlanArgument $argument): ?string {
		$type = ($argument->schema['type'] ?? null);
		if ($type === null) {
			return null;
		}

		$type = (string)$type;
		if ($this->matchesType(value: $argument->value, type: $type) === true) {
			return null;
		}

		return "argument '{$argument->key}' must be of type {$type}.";
	}//end validateType()

	/**
	 * Whether a value is of a declared JSON-Schema type; an unknown type matches anything.
	 *
	 * @param mixed $value The argument value.
	 * @param string $type Declared JSON-Schema type.
	 *
	 * @return bool
	 */
	private function matchesType(mixed $value, string $type): bool {
		return match ($type) {
			'string' => is_string($value),
			'integer' => is_int($value),
			'number' => is_int($value) || is_float($value),
			'boolean' => is_bool($value),
			'array' => is_array($value) === true && array_is_list($value),
			'object' => is_array($value),
			default => true,
		};
	}//end matchesType()

	/**
	 * Validate the JSON-Schema `enum` constraint.
	 *
	 * @param PlanArgument $argument The argument and its property schema.
	 *
	 * @return string|null Violation message, or null when valid.
	 */
	private function validateEnum(PlanArgument $argument): ?string {
		$enum = ($argument->schema['enum'] ?? null);
		if (is_array($enum) === true && in_array(needle: $argument->value, haystack: $enum, strict: true) === false) {
			return "argument '{$argument->key}' must be one of: " . implode(', ', array_map('strval', $enum)) . '.';
		}

		return null;
	}//end validateEnum()

	/**
	 * Validate the constraints of the value's own kind: string or number.
	 *
	 * @param PlanArgument $argument The argument and its property schema.
	 *
	 * @return string|null Violation message, or null when valid.
	 */
	private function validateKindConstraints(PlanArgument $argument): ?string {
		$value = $argument->value;
		if (is_string($value) === true) {
			return $this->validateStringConstraints(argument: $argument, value: $value);
		}

		if (is_int($value) === true || is_float($value) === true) {
			return $this->validateNumericConstraints(argument: $argument, value: $value);
		}

		return null;
	}//end validateKindConstraints()

	/**
	 * Validate `pattern`/`minLength`/`maxLength` for a string argument.
	 *
	 * @param PlanArgument $argument The argument and its property schema.
	 * @param string $value The argument value.
	 *
	 * @return string|null Violation message, or null when valid.
	 */
	private function validateStringConstraints(PlanArgument $argument, string $value): ?string {
		$pattern = ($argument->schema['pattern'] ?? null);
		if (is_string($pattern) === true && $pattern !== '' && preg_match('#' . $pattern . '#', $value) !== 1) {
			return "argument '{$argument->key}' does not match the required pattern.";
		}

		return $this->validateLength(argument: $argument, length: strlen($value));
	}//end validateStringConstraints()

	/**
	 * Validate `minLength`/`maxLength` for a string argument.
	 *
	 * @param PlanArgument $argument The argument and its property schema.
	 * @param int $length The string's length in bytes.
	 *
	 * @return string|null Violation message, or null when valid.
	 */
	private function validateLength(PlanArgument $argument, int $length): ?string {
		$tooShort = $this->validateMinLength(argument: $argument, length: $length);
		if ($tooShort !== null) {
			return $tooShort;
		}

		return $this->validateMaxLength(argument: $argument, length: $length);
	}//end validateLength()

	/**
	 * Validate `minLength` for a string argument.
	 *
	 * @param PlanArgument $argument The argument and its property schema.
	 * @param int $length The string's length in bytes.
	 *
	 * @return string|null Violation message, or null when valid.
	 */
	private function validateMinLength(PlanArgument $argument, int $length): ?string {
		$minLength = ($argument->schema['minLength'] ?? null);
		if (is_int($minLength) === true && $length < $minLength) {
			return "argument '{$argument->key}' must be at least {$minLength} characters.";
		}

		return null;
	}//end validateMinLength()

	/**
	 * Validate `maxLength` for a string argument.
	 *
	 * @param PlanArgument $argument The argument and its property schema.
	 * @param int $length The string's length in bytes.
	 *
	 * @return string|null Violation message, or null when valid.
	 */
	private function validateMaxLength(PlanArgument $argument, int $length): ?string {
		$maxLength = ($argument->schema['maxLength'] ?? null);
		if (is_int($maxLength) === true && $length > $maxLength) {
			return "argument '{$argument->key}' must be at most {$maxLength} characters.";
		}

		return null;
	}//end validateMaxLength()

	/**
	 * Validate `minimum`/`maximum` for a numeric argument.
	 *
	 * @param PlanArgument $argument The argument and its property schema.
	 * @param int|float $value The argument value.
	 *
	 * @return string|null Violation message, or null when valid.
	 */
	private function validateNumericConstraints(PlanArgument $argument, int|float $value): ?string {
		$tooSmall = $this->validateMinimum(argument: $argument, value: $value);
		if ($tooSmall !== null) {
			return $tooSmall;
		}

		return $this->validateMaximum(argument: $argument, value: $value);
	}//end validateNumericConstraints()

	/**
	 * Validate `minimum` for a numeric argument.
	 *
	 * @param PlanArgument $argument The argument and its property schema.
	 * @param int|float $value The argument value.
	 *
	 * @return string|null Violation message, or null when valid.
	 */
	private function validateMinimum(PlanArgument $argument, int|float $value): ?string {
		$minimum = ($argument->schema['minimum'] ?? null);
		if (is_numeric($minimum) === true && $value < $minimum) {
			return "argument '{$argument->key}' must be >= {$minimum}.";
		}

		return null;
	}//end validateMinimum()

	/**
	 * Validate `maximum` for a numeric argument.
	 *
	 * @param PlanArgument $argument The argument and its property schema.
	 * @param int|float $value The argument value.
	 *
	 * @return string|null Violation message, or null when valid.
	 */
	private function validateMaximum(PlanArgument $argument, int|float $value): ?string {
		$maximum = ($argument->schema['maximum'] ?? null);
		if (is_numeric($maximum) === true && $value > $maximum) {
			return "argument '{$argument->key}' must be <= {$maximum}.";
		}

		return null;
	}//end validateMaximum()
}//end class
