<?php

/**
 * Registration Form Presenter
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The shape a form takes on its way OUT of buildiq: presets applied, hidden
 * presets removed from the fields entirely, sections in the administrator's
 * order and fields grouped inside them.
 *
 * A hidden preset is REMOVED from the fields rather than flagged. A field that
 * is merely marked hidden is still in the payload and still readable by anybody
 * who opens the network tab, so "the citizen never sees the channel field" has
 * to mean the citizen is never sent it.
 *
 * The order is the administrator's and nothing else. There is deliberately no
 * fall-back to the target schema's property order: a form that quietly
 * reordered itself the day somebody added a property is worse than one that
 * shows nothing.
 *
 * Presenting is kept apart from the leaf provider, which answers a different
 * question: which forms apply to this object, and what has this person already
 * filled in.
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
 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-005, REQ-OBRF-008)
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Kernel\Contracts\RegistrationFormPresenterInterface;

/**
 * Turns a stored registration form into the shape a consumer renders.
 *
 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-005)
 */
final class RegistrationFormPresenter implements RegistrationFormPresenterInterface {
	/**
	 * Turn a stored form into what the consumer renders.
	 *
	 * @param array<string, mixed> $form The stored form.
	 *
	 * @return array<string, mixed> The served form.
	 *
	 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-005, REQ-OBRF-008)
	 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-010)
	 */
	#[\Override]
	public function serve(array $form): array {
		$presets = $this->presetsOf(form: $form);
		$fields = $this->fieldsWithPresets(
			form: $form,
			hidden: $presets['hidden'],
			visible: $presets['visible']
		);

		$sections = $this->orderedSections(form: $form);

		return [
			...$this->settingsOf(form: $form),
			'sections' => $sections,
			'fields' => $this->orderFields(fields: $fields, sections: $sections),
			'steps' => $this->listOf(form: $form, key: 'steps'),
			'formLogic' => $this->listOf(form: $form, key: 'formLogic'),
			'presets' => $presets['served'],
		];
	}//end serve()

	/**
	 * The form's own settings as served: identity, audience, sign-in, fee and texts.
	 *
	 * @param array<string, mixed> $form The stored form.
	 *
	 * @return array<string, mixed> The served settings.
	 *
	 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-005, REQ-OBRF-008)
	 */
	private function settingsOf(array $form): array {
		return [
			'id' => (string)($form['id'] ?? ''),
			'name' => (string)($form['name'] ?? ''),
			'audience' => (string)($form['audience'] ?? ''),
			'channel' => (string)($form['channel'] ?? ''),
			'isDefault' => (($form['isDefault'] ?? false) === true),
			'isPublic' => (($form['isPublic'] ?? false) === true),
			'minTrust' => $this->signInLevel(form: $form),
			'fee' => (new RegistrationFormFee())->served(form: $form),
			'confirmationText' => (string)($form['confirmationText'] ?? ''),
			'allowSaveForLater' => (($form['allowSaveForLater'] ?? false) === true),
		];
	}//end settingsOf()

	/**
	 * A list the form carries under the key, or an empty list when it carries none.
	 *
	 * @param array<string, mixed> $form The stored form.
	 * @param string               $key  The key.
	 *
	 * @return array<mixed> The list.
	 *
	 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-010)
	 */
	private function listOf(array $form, string $key): array {
		if (is_array($form[$key] ?? null) === true) {
			return $form[$key];
		}

		return [];
	}//end listOf()

	/**
	 * The sign-in level the form asks for, or null for an anonymous form.
	 * Only a level portaliq knows is served (buildiq#935).
	 *
	 * @param array<string, mixed> $form The stored form.
	 *
	 * @return string|null The level.
	 *
	 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-009)
	 */
	private function signInLevel(array $form): ?string {
		$level = ($form['minTrust'] ?? null);
		if (is_string($level) === true && in_array($level, RegistrationFormSignInLevel::LEVELS, true) === true) {
			return $level;
		}

		return null;
	}//end signInLevel()

	/**
	 * The form's presets, split into what travels beside the form, which fields
	 * are removed from it, and which merely arrive with a default filled in.
	 *
	 * @param array<string, mixed> $form The stored form.
	 *
	 * @return array{served: array<int, array<string, mixed>>, hidden: array<int, string>, visible: array<string, mixed>} The presets.
	 *
	 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-005)
	 */
	private function presetsOf(array $form): array {
		$served = $this->servedPresets(form: $form);
		$hidden = [];
		$visible = [];

		foreach ($served as $preset) {
			if ($preset['hidden'] === true) {
				$hidden[] = $preset['field'];
				continue;
			}

			$visible[$preset['field']] = $preset['value'];
		}

		return ['served' => $served, 'hidden' => $hidden, 'visible' => $visible];
	}//end presetsOf()

	/**
	 * The form's presets as they travel beside it; a preset without a field is dropped.
	 *
	 * @param array<string, mixed> $form The stored form.
	 *
	 * @return array<int, array{field: string, value: mixed, hidden: bool}> The presets.
	 *
	 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-005)
	 */
	private function servedPresets(array $form): array {
		$served = [];
		foreach (($form['presets'] ?? []) as $preset) {
			if (is_array($preset) === false || (string)($preset['field'] ?? '') === '') {
				continue;
			}

			$served[] = [
				'field' => (string)$preset['field'],
				'value' => ($preset['value'] ?? null),
				'hidden' => (($preset['hidden'] ?? false) === true),
			];
		}

		return $served;
	}//end servedPresets()

	/**
	 * The fields a consumer may see, with the visible presets filled in.
	 *
	 * A hidden preset's field is removed here, not marked. A field still in the
	 * payload is still readable by anybody who opens the network tab.
	 *
	 * @param array<string, mixed> $form The stored form.
	 * @param array<int, string> $hidden The fields a hidden preset covers.
	 * @param array<string, mixed> $visible The defaults a visible preset sets.
	 *
	 * @return array<int, array<string, mixed>> The fields.
	 *
	 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-005)
	 */
	private function fieldsWithPresets(array $form, array $hidden, array $visible): array {
		$fields = [];

		foreach (($form['fields'] ?? []) as $field) {
			$name = self::shownName(field: $field, hidden: $hidden);
			if ($name === null) {
				continue;
			}

			if (array_key_exists($name, $visible) === true) {
				$field['default'] = $visible[$name];
			}

			$fields[] = $field;
		}

		return $fields;
	}//end fieldsWithPresets()

	/**
	 * The form's sections, in the order the administrator set.
	 *
	 * @param array<string, mixed> $form The stored form.
	 *
	 * @return array<int, array<string, mixed>> The sections.
	 *
	 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-008)
	 */
	public function orderedSections(array $form): array {
		$sections = [];
		foreach (($form['sections'] ?? []) as $section) {
			if (is_array($section) === true && (string)($section['name'] ?? '') !== '') {
				$sections[] = $section;
			}
		}

		usort(
			$sections,
			static fn (array $a, array $b): int => ((int)($a['order'] ?? 0) <=> (int)($b['order'] ?? 0))
		);

		return $sections;
	}//end orderedSections()

	/**
	 * The fields grouped into their sections and ordered inside each, sections
	 * in their own order first and the section-less fields last.
	 *
	 * @param array<int, array<string, mixed>> $fields The served fields.
	 * @param array<int, array<string, mixed>> $sections The ordered sections.
	 *
	 * @return array<int, array<string, mixed>> The ordered fields.
	 *
	 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-008)
	 */
	public function orderFields(array $fields, array $sections): array {
		$order = self::sectionOrder(sections: $sections);
		usort(
			$fields,
			static function (array $a, array $b) use ($order): int {
				$sectionA = ($order[(string)($a['section'] ?? '')] ?? PHP_INT_MAX);
				$sectionB = ($order[(string)($b['section'] ?? '')] ?? PHP_INT_MAX);

				if ($sectionA !== $sectionB) {
					return ($sectionA <=> $sectionB);
				}

				return ((int)($a['order'] ?? 0) <=> (int)($b['order'] ?? 0));
			}
		);

		// Usort already reindexes, so the list needs no second pass.
		return $fields;
	}//end orderFields()

	/**
	 * Each section's position, by section name.
	 *
	 * @param array<int,array<string,mixed>> $sections The sections in display order.
	 *
	 * @return array<string,int>
	 */
	private static function sectionOrder(array $sections): array {
		$order = [];
		foreach ($sections as $index => $section) {
			$order[(string)$section['name']] = $index;
		}

		return $order;
	}//end sectionOrder()

	/**
	 * Put the defaults at the front, keeping the rest in their stored order.
	 *
	 * @param array<int, array<string, mixed>> $forms The forms.
	 *
	 * @return array<int, array<string, mixed>> The forms, defaults first.
	 *
	 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-004)
	 */
	#[\Override]
	public function defaultsFirst(array $forms): array {
		$defaults = [];
		$rest = [];
		foreach ($forms as $form) {
			if (($form['isDefault'] ?? false) === true) {
				$defaults[] = $form;
				continue;
			}

			$rest[] = $form;
		}

		return array_merge($defaults, $rest);
	}//end defaultsFirst()

	/**
	 * The name of a form field that is to be shown, or null for a row that is not a field or is hidden.
	 *
	 * @param mixed         $field  The field row.
	 * @param array<string> $hidden The names of hidden fields.
	 *
	 * @return string|null
	 */
	private static function shownName(mixed $field, array $hidden): ?string {
		if (is_array($field) === false) {
			return null;
		}

		$name = (string)($field['name'] ?? '');
		if ($name === '' || in_array($name, $hidden, true) === true) {
			return null;
		}

		return $name;
	}//end shownName()
}//end class
