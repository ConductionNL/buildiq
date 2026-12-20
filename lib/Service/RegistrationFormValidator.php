<?php

/**
 * Registration Form Validator
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The rules a registration form has to satisfy before it is published, all of
 * them cross-field and none of them expressible as a flat required list.
 *
 * Three of them exist because of a specific way this goes wrong quietly.
 *
 * A second default for the same audience and channel is refused BY NAME,
 * because two defaults means the consumer gets whichever one the store
 * happened to return first, and that is a bug nobody can reproduce.
 *
 * A field pointing at a section the form does not declare is refused, because
 * the served form groups by section and an unknown one would leave the field
 * out of every group. It would not error. It would simply not be asked.
 *
 * A channel the consuming schema has never heard of is refused, because the
 * consumer resolves forms by channel and a form declaring `fax` would be
 * published, correct-looking, and never returned to anybody.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-004, REQ-OBRF-005, REQ-OBRF-007, REQ-OBRF-008)
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use InvalidArgumentException;

/**
 * Validates a registration form before it is saved.
 *
 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-004)
 */
final class RegistrationFormValidator {
	/**
	 * The parts that bind a form to one type value.
	 *
	 * @var array<int, string>
	 */
	public const TUPLE_PARTS = ['targetApp', 'register', 'schema', 'typeProperty', 'typeValue'];

	/**
	 * The audiences a form may be written for.
	 *
	 * @var array<int, string>
	 */
	public const AUDIENCES = ['client', 'internal', 'supplier'];

	/**
	 * Validate a form against the forms already stored for its type.
	 *
	 * @param array<string, mixed> $form The form about to be saved.
	 * @param array<int, array<string, mixed>> $existing Forms already stored for the same type.
	 * @param array<int, string>|null $targetChannels The channel values the consumer accepts, or null when it declares none.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When a rule refuses the form.
	 *
	 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-004, REQ-OBRF-005, REQ-OBRF-007, REQ-OBRF-008)
	 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-010)
	 */
	public function validate(
		array $form,
		array $existing = [],
		?array $targetChannels = null,
	): void {
		$this->assertName(form: $form);
		$this->assertAudience(form: $form);
		(new RegistrationFormSignInLevel())->assertValid(form: $form);
		(new RegistrationFormFee())->assertValid(form: $form);
		$this->assertSections(form: $form);
		$this->assertChannel(form: $form, targetChannels: $targetChannels);
		$this->assertNameIsFree(form: $form, existing: $existing);
		$this->assertOneDefault(form: $form, existing: $existing);
	}//end validate()

	/**
	 * The identity of the type a form is bound to.
	 *
	 * @param array<string, mixed> $form The form or a lookup.
	 *
	 * @return string The key.
	 *
	 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-004)
	 */
	public function tupleKey(array $form): string {
		$parts = [];
		foreach (self::TUPLE_PARTS as $part) {
			$parts[] = (string)($form[$part] ?? '');
		}

		return implode('|', $parts);
	}//end tupleKey()

	/**
	 * A form needs a name, because a consumer asks for it by name.
	 *
	 * @param array<string, mixed> $form The form.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When it has none.
	 */
	private function assertName(array $form): void {
		if (trim((string)($form['name'] ?? '')) === '') {
			throw new InvalidArgumentException('A registration form needs a name; a consumer asks for it by name.');
		}
	}//end assertName()

	/**
	 * A form is written for somebody, and which somebody changes what it asks.
	 *
	 * @param array<string, mixed> $form The form.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the audience is unknown.
	 */
	private function assertAudience(array $form): void {
		$audience = (string)($form['audience'] ?? '');
		if (in_array($audience, self::AUDIENCES, true) === false) {
			throw new InvalidArgumentException(
				sprintf('Unknown audience "%s"; expected one of %s.', $audience, implode(', ', self::AUDIENCES))
			);
		}
	}//end assertAudience()

	/**
	 * Refuse a field pointing at a section the form does not declare, naming the
	 * sections that do exist (REQ-OBRF-008).
	 *
	 * @param array<string, mixed> $form The form.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When a section is unknown.
	 */
	private function assertSections(array $form): void {
		$declared = $this->declaredSections(form: $form);
		$unknown = $this->undeclaredSections(form: $form, declared: $declared);

		if ($unknown === []) {
			return;
		}

		$has = 'none';
		if ($declared !== []) {
			$has = implode(', ', $declared);
		}

		throw new InvalidArgumentException(
			sprintf(
				'This form puts a field in %s, which it does not declare. The sections it has are: %s.',
				implode(', ', array_unique($unknown)),
				$has
			)
		);
	}//end assertSections()

	/**
	 * The section names the form declares.
	 *
	 * @param array<string, mixed> $form The form.
	 *
	 * @return array<int, string> The names.
	 *
	 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-008)
	 */
	private function declaredSections(array $form): array {
		$declared = [];
		foreach (($form['sections'] ?? []) as $section) {
			if (is_array($section) === true && (string)($section['name'] ?? '') !== '') {
				$declared[] = (string)$section['name'];
			}
		}

		return $declared;
	}//end declaredSections()

	/**
	 * The sections the form's fields sit in that the form never declared.
	 *
	 * @param array<string, mixed> $form The form.
	 * @param array<int, string> $declared The sections it declares.
	 *
	 * @return array<int, string> The names nothing declares.
	 *
	 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-008)
	 */
	private function undeclaredSections(array $form, array $declared): array {
		$unknown = [];
		foreach (($form['fields'] ?? []) as $field) {
			if (is_array($field) === false) {
				continue;
			}

			$section = (string)($field['section'] ?? '');
			if ($section !== '' && in_array($section, $declared, true) === false) {
				$unknown[] = $section;
			}
		}

		return $unknown;
	}//end undeclaredSections()

	/**
	 * Refuse a channel the consuming schema does not accept, naming the ones it
	 * does (REQ-OBRF-007).
	 *
	 * @param array<string, mixed> $form The form.
	 * @param array<int, string>|null $targetChannels The accepted channels, or null when the consumer declares none.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the channel is not accepted.
	 */
	private function assertChannel(array $form, ?array $targetChannels): void {
		$channel = (string)($form['channel'] ?? '');
		if ($channel === '' || $this->declaresNoChannels(targetChannels: $targetChannels) === true) {
			// No channel, or a consumer that declares none: a form without a
			// channel serves every channel, which is the documented fallback.
			return;
		}

		if (in_array($channel, $targetChannels, true) === false) {
			throw new InvalidArgumentException(
				sprintf(
					'The consumer does not accept channel "%s". It accepts: %s.',
					$channel,
					implode(', ', $targetChannels)
				)
			);
		}
	}//end assertChannel()

	/**
	 * Whether the consumer declares no accepted channels.
	 *
	 * @param array<int, string>|null $targetChannels The accepted channels, or null.
	 *
	 * @return bool
	 */
	private function declaresNoChannels(?array $targetChannels): bool {
		return $targetChannels === null || $targetChannels === [];
	}//end declaresNoChannels()

	/**
	 * Refuse a second form with the same name on the same type (REQ-OBRF-004).
	 *
	 * @param array<string, mixed> $form The form.
	 * @param array<int, array<string, mixed>> $existing Forms already stored.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the name is taken.
	 */
	private function assertNameIsFree(array $form, array $existing): void {
		foreach ($existing as $candidate) {
			if ($this->clashesWith(candidate: $candidate, form: $form) === true) {
				throw new InvalidArgumentException(
					sprintf('A form called "%s" already exists for this type; rename this one or edit that one.', (string)$form['name'])
				);
			}
		}
	}//end assertNameIsFree()

	/**
	 * Whether a stored form is another form with the same name on the same type.
	 *
	 * @param mixed                $candidate A stored form.
	 * @param array<string, mixed> $form      The form being saved.
	 *
	 * @return bool
	 */
	private function clashesWith(mixed $candidate, array $form): bool {
		if (is_array($candidate) === false || $this->tupleKey(form: $candidate) !== $this->tupleKey(form: $form)) {
			return false;
		}

		if ((string)($candidate['name'] ?? '') !== (string)$form['name']) {
			return false;
		}

		$selfId = (string)($form['id'] ?? '');

		return $selfId === '' || (string)($candidate['id'] ?? '') !== $selfId;
	}//end clashesWith()

	/**
	 * Refuse a second default for the same audience and channel, naming the form
	 * that already holds it (REQ-OBRF-004, REQ-OBRF-007).
	 *
	 * @param array<string, mixed> $form The form.
	 * @param array<int, array<string, mixed>> $existing Forms already stored.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When a default already stands.
	 */
	private function assertOneDefault(array $form, array $existing): void {
		if (($form['isDefault'] ?? false) !== true || (string)($form['status'] ?? '') !== 'published') {
			return;
		}

		$holder = $this->defaultHolder(form: $form, existing: $existing);
		if ($holder === null) {
			return;
		}

		throw new InvalidArgumentException($this->secondDefaultMessage(holder: $holder, form: $form));
	}//end assertOneDefault()

	/**
	 * The other stored form that already holds the default this form claims, or null.
	 *
	 * @param array<string, mixed> $form The form.
	 * @param array<int, array<string, mixed>> $existing Forms already stored.
	 *
	 * @return array<string, mixed>|null The holder.
	 */
	private function defaultHolder(array $form, array $existing): ?array {
		$key = $this->tupleKey(form: $form);
		$audience = (string)$form['audience'];
		$channel = (string)($form['channel'] ?? '');
		$selfId = (string)($form['id'] ?? '');

		foreach ($existing as $candidate) {
			if ($this->holdsTheDefault(candidate: $candidate, key: $key, audience: $audience, channel: $channel) === true
				&& self::isSelf(candidate: $candidate, selfId: $selfId) === false
			) {
				return $candidate;
			}
		}

		return null;
	}//end defaultHolder()

	/**
	 * Whether a stored form is the form being saved itself.
	 *
	 * @param array<string, mixed> $candidate A stored form.
	 * @param string               $selfId    The id of the form being saved, or ''.
	 *
	 * @return bool True for the form itself.
	 */
	private static function isSelf(array $candidate, string $selfId): bool {
		return $selfId !== '' && (string)($candidate['id'] ?? '') === $selfId;
	}//end isSelf()

	/**
	 * The refusal when another form already holds the default.
	 *
	 * @param array<string, mixed> $holder The form that holds the default.
	 * @param array<string, mixed> $form   The form that claims it.
	 *
	 * @return string The message.
	 */
	private function secondDefaultMessage(array $holder, array $form): string {
		$channel = (string)($form['channel'] ?? '');
		$onChannel = '';
		if ($channel !== '') {
			$onChannel = sprintf(' on channel %s', $channel);
		}

		return sprintf(
			'"%s" is already the default %s form%s for this type; unset it before making this one the default.',
			(string)($holder['name'] ?? '?'),
			(string)$form['audience'],
			$onChannel
		);
	}//end secondDefaultMessage()

	/**
	 * Whether a stored form already holds the default for this audience and
	 * channel.
	 *
	 * @param mixed $candidate The stored form.
	 * @param string $key The identity of the type the form is bound to.
	 * @param string $audience The audience the new default claims.
	 * @param string $channel The channel it claims, or an empty string.
	 *
	 * @return bool True when this candidate already holds it.
	 *
	 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-004)
	 */
	private function holdsTheDefault(mixed $candidate, string $key, string $audience, string $channel): bool {
		if (is_array($candidate) === false || $this->tupleKey(form: $candidate) !== $key) {
			return false;
		}

		if (($candidate['isDefault'] ?? false) !== true || (string)($candidate['status'] ?? '') !== 'published') {
			return false;
		}

		return ((string)($candidate['audience'] ?? '') === $audience
			&& (string)($candidate['channel'] ?? '') === $channel);
	}//end holdsTheDefault()
}//end class
