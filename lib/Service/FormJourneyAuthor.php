<?php

/**
 * Buildiq FormJourneyAuthor
 *
 * Authors the journey of one registration form, so OpenRegister's journey run
 * service can save a filer's answers part-way and resume them (decided
 * 29 Nov 2026: a portal form binding names this journey as its `journeyRef`).
 * The journey has one `form` step. Its one write maps every field of the form
 * onto the property of the same name in the form's destination, with the
 * form's type value and presets as fixed values, exactly as the form's
 * destination check maps it. A caller may name a destination of its own:
 * another register and schema, field renames and extra fixed values.
 *
 * The journey's id follows from the form and the destination, so authoring
 * again updates the same journey and a stored reference keeps naming it.
 * The caller decides who may author; FormJourneyController lets only
 * administrators through, so the form is read past OpenRegister's per-object
 * RBAC, and JourneyStore writes the journey the same way.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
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
 * @spec openspec/changes/archive/2026-11-29-form-journey-for-a-bound-form/specs/journey-designer/spec.md#requirement-a-registration-form-can-be-authored-as-a-runnable-journey-req-bqfj-001
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Kernel\Contracts\FormJourneyAuthorInterface;
use OCA\Buildiq\Kernel\Contracts\JourneyStoreInterface;
use OCA\Buildiq\Kernel\Contracts\JourneyWritesCheckInterface;
use OCA\Buildiq\Kernel\Contracts\RegistrationFormTargetWarningsInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OutOfBoundsException;
use RuntimeException;
use Throwable;

/**
 * Turns a registration form into a journey OpenRegister can run.
 *
 * @spec openspec/changes/archive/2026-11-29-form-journey-for-a-bound-form/specs/journey-designer/spec.md#requirement-a-registration-form-can-be-authored-as-a-runnable-journey-req-bqfj-001
 */
final class FormJourneyAuthor implements FormJourneyAuthorInterface {

	/**
	 * The register registration forms live in.
	 *
	 * @var string
	 */
	public const FORM_REGISTER = 'buildiq';

	/**
	 * The schema registration forms live in.
	 *
	 * @var string
	 */
	public const FORM_SCHEMA = 'registrationForm';

	/**
	 * The id of the journey's one step.
	 *
	 * @var string
	 */
	public const STEP_ID = 'form';

	/**
	 * Constructor.
	 *
	 * @param ObjectServiceInterface                  $objects  Reads the form.
	 * @param RegistrationFormTargetWarningsInterface $forms    Maps a form the way its destination check does.
	 * @param JourneyWritesCheckInterface             $writes   Judges the journey's write.
	 * @param JourneyStoreInterface                   $journeys Stores the journey.
	 *
	 * @spec openspec/changes/archive/2026-11-29-form-journey-for-a-bound-form/specs/journey-designer/spec.md#requirement-a-registration-form-can-be-authored-as-a-runnable-journey-req-bqfj-001
	 */
	public function __construct(
		private readonly ObjectServiceInterface $objects,
		private readonly RegistrationFormTargetWarningsInterface $forms,
		private readonly JourneyWritesCheckInterface $writes,
		private readonly JourneyStoreInterface $journeys,
	) {
	}//end __construct()

	/**
	 * Author, or author again, the one-step journey of a registration form.
	 *
	 * @param string               $formId      The registration form's uuid.
	 * @param array<string, mixed> $destination Optional `{register, schema, fields: {field: property}, fixed: {property: value}}`.
	 *
	 * @return array{journeyRef: string|null, journey: array<string, mixed>, findings: array<int, array<string, mixed>>}
	 *         The stored journey, or the findings that kept it from being stored.
	 *
	 * @throws OutOfBoundsException When no registration form has that id.
	 * @throws RuntimeException     When OpenRegister refuses the write.
	 *
	 * @spec openspec/changes/archive/2026-11-29-form-journey-for-a-bound-form/specs/journey-designer/spec.md#requirement-authoring-a-forms-journey-again-updates-the-same-journey-req-bqfj-002
	 */
	#[\Override]
	public function author(string $formId, array $destination = []): array {
		$formId = trim($formId);
		$form   = $this->formOf(formId: $formId);
		if ($form === null) {
			throw new OutOfBoundsException('No registration form has the id ' . $formId . '.');
		}

		$journey  = $this->journeyOf(form: $form, formId: $formId, destination: $destination);
		$findings = $this->writes->findings(journey: $journey + self::checkedAs(journey: $journey));
		if ($findings !== []) {
			return ['journeyRef' => null, 'journey' => $journey, 'findings' => $findings];
		}

		$stored = $this->journeys->put(row: $journey, uuid: self::uuidOf(key: (string)$journey['sourceKey']));
		return ['journeyRef' => (string)$stored['id'], 'journey' => $stored, 'findings' => []];
	}//end author()

	/**
	 * The journey of a form: one step asking the form's fields and writing them to the destination.
	 *
	 * @param array<string, mixed> $form        The registration form.
	 * @param string               $formId      Its uuid.
	 * @param array<string, mixed> $destination Optional `{register, schema, fields, fixed}`; the form's own target where it names none.
	 *
	 * @return array<string, mixed> The journey as it is stored.
	 *
	 * @spec openspec/changes/archive/2026-11-29-form-journey-for-a-bound-form/specs/journey-designer/spec.md#requirement-a-registration-form-can-be-authored-as-a-runnable-journey-req-bqfj-001
	 */
	public function journeyOf(array $form, string $formId, array $destination = []): array {
		$target = $this->targetOf(form: $form, destination: $destination);
		$name    = trim((string)($form['name'] ?? ''));
		$journey = [
			'title'       => $this->titleOf(name: $name),
			'description' => 'Authored from the registration form ' . $name . ', so a filer can save part-way and continue later.',
			'status'      => $this->statusOf(form: $form),
			'access'      => self::accessOf(form: $form),
			'steps'       => [$this->formStep(source: ['form' => $form, 'id' => $formId], target: $target)],
			'sourceForm'  => $formId,
			'sourceKey'   => self::keyOf(formId: $formId, target: $target),
		];

		$minTrust = trim((string)($form['minTrust'] ?? ''));
		if ($journey['access'] === 'minTrust') {
			$journey['minTrust'] = $minTrust;
		}

		return $journey;
	}//end journeyOf()

	/**
	 * The journey's one step: it asks the form's fields and writes them to
	 * the destination as the submission.
	 *
	 * @param array{form: array<string, mixed>, id: string} $source The registration form and its uuid.
	 * @param array{register: string, schema: string, fields: array<string, string>, fixed: array<string, mixed>} $target The destination.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/archive/2026-11-29-form-journey-for-a-bound-form/specs/journey-designer/spec.md#requirement-a-registration-form-can-be-authored-as-a-runnable-journey-req-bqfj-001
	 */
	private function formStep(array $source, array $target): array {
		return [
			'id'     => self::STEP_ID,
			'type'   => 'form',
			'title'  => $this->titleOf(name: trim((string)($source['form']['name'] ?? ''))),
			'formId' => $source['id'],
			'writes' => [$this->submissionWrite(form: $source['form'], target: $target)],
		];
	}//end formStep()

	/**
	 * The step's write: the form's fields mapped onto the destination, as the submission.
	 *
	 * @param array<string, mixed>                                                                     $form   The registration form.
	 * @param array{register: string, schema: string, fields: array<string, string>, fixed: array<string, mixed>} $target The destination.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/archive/2026-11-29-form-journey-for-a-bound-form/specs/journey-designer/spec.md#requirement-a-registration-form-can-be-authored-as-a-runnable-journey-req-bqfj-001
	 */
	private function submissionWrite(array $form, array $target): array {
		return [
			'as'       => 'submission',
			'register' => $target['register'],
			'schema'   => $target['schema'],
			'mapping'  => $this->mappingOf(form: $form, target: $target),
		];
	}//end submissionWrite()

	/**
	 * Who may run the form's journey, from its sign-in settings.
	 *
	 * @param array<string, mixed> $form The registration form.
	 *
	 * `low` is any sign-in, which is what OpenRegister calls `authenticated`:
	 * a journey with access `minTrust` is refused until OpenRegister is handed
	 * a trust level, so mapping `low` there left a resident who IS signed in
	 * unable to save a draft (portaliq "Opslaan en later verdergaan" answered
	 * "This journey requires a verified identity.", Zuiddrecht Buurtfeest,
	 * 3 Dec 2026). `substantial` and `high` keep `minTrust` and fail closed.
	 *
	 * @return string `anonymous` for a public form, `minTrust` for one that asks `substantial` or `high`, else `authenticated`.
	 *
	 * @spec openspec/changes/archive/2026-11-29-form-journey-for-a-bound-form/specs/journey-designer/spec.md#requirement-a-registration-form-can-be-authored-as-a-runnable-journey-req-bqfj-001
	 */
	public static function accessOf(array $form): string {
		$level = trim((string)($form['minTrust'] ?? ''));
		if ($level !== '' && $level !== 'low') {
			return 'minTrust';
		}

		if ($level === 'low') {
			return 'authenticated';
		}

		if (($form['isPublic'] ?? false) === true) {
			return 'anonymous';
		}

		return 'authenticated';
	}//end accessOf()

	/**
	 * The key a journey is stored under: the form and the destination it writes to.
	 *
	 * @param string                                                                                         $formId The form's uuid.
	 * @param array{register: string, schema: string, fields: array<string, string>, fixed: array<string, mixed>} $target The destination.
	 *
	 * @return string A sha1 over both.
	 *
	 * @spec openspec/changes/archive/2026-11-29-form-journey-for-a-bound-form/specs/journey-designer/spec.md#requirement-authoring-a-forms-journey-again-updates-the-same-journey-req-bqfj-002
	 */
	public static function keyOf(string $formId, array $target): string {
		$fields = $target['fields'];
		$fixed  = $target['fixed'];
		ksort($fields);
		ksort($fixed);

		return sha1(
			(string)json_encode(
				[$formId, $target['register'], $target['schema'], $fields, $fixed],
				JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
			)
		);
	}//end keyOf()

	/**
	 * A uuid that follows from a key, so the same key always names the same journey.
	 *
	 * @param string $key The journey's source key.
	 *
	 * @return string A version-5 style uuid.
	 *
	 * @spec openspec/changes/archive/2026-11-29-form-journey-for-a-bound-form/specs/journey-designer/spec.md#requirement-authoring-a-forms-journey-again-updates-the-same-journey-req-bqfj-002
	 */
	public static function uuidOf(string $key): string {
		$hex = sha1('buildiq-form-journey:' . $key);

		$timeHigh = (hexdec(substr($hex, 12, 4)) & 0x0fff) | 0x5000;
		$clockSeq = (hexdec(substr($hex, 16, 4)) & 0x3fff) | 0x8000;

		return sprintf(
			'%s-%s-%04x-%04x-%s',
			substr($hex, 0, 8),
			substr($hex, 8, 4),
			$timeHigh,
			$clockSeq,
			substr($hex, 20, 12)
		);
	}//end uuidOf()

	/**
	 * The registration form with this id, or null.
	 *
	 * @param string $formId The form's uuid.
	 *
	 * @return array<string, mixed>|null The form's data.
	 */
	private function formOf(string $formId): ?array {
		if ($formId === '') {
			return null;
		}

		$form = $this->storedForm(formId: $formId);
		if ($form === null || self::isBound(form: $form) === false) {
			return null;
		}

		return $form;
	}//end formOf()

	/**
	 * The stored data of the registration form with this id, or null when it cannot be read.
	 *
	 * @param string $formId The form's uuid.
	 *
	 * @return array<string, mixed>|null
	 */
	private function storedForm(string $formId): ?array {
		$options = new ObjectFindOptions(register: self::FORM_REGISTER, schema: self::FORM_SCHEMA, audit: false);
		try {
			$entity = $this->objects->find(id: $formId, options: $options, _rbac: false, _multitenancy: false);
		} catch (Throwable) {
			return null;
		}

		return $entity?->getObject();
	}//end storedForm()

	/**
	 * Whether a form names both its destination register and schema.
	 *
	 * @param array<string, mixed> $form The form's data.
	 *
	 * @return bool
	 */
	private static function isBound(array $form): bool {
		return trim((string)($form['register'] ?? '')) !== '' && trim((string)($form['schema'] ?? '')) !== '';
	}//end isBound()

	/**
	 * Where the journey writes: the caller's destination, else the form's own target.
	 *
	 * @param array<string, mixed> $form        The registration form.
	 * @param array<string, mixed> $destination The caller's destination.
	 *
	 * @return array{register: string, schema: string, fields: array<string, string>, fixed: array<string, mixed>}
	 */
	private function targetOf(array $form, array $destination): array {
		$register = trim((string)($destination['register'] ?? ''));
		$schema   = trim((string)($destination['schema'] ?? ''));
		if ($register === '' || $schema === '') {
			$register = trim((string)($form['register'] ?? ''));
			$schema   = trim((string)($form['schema'] ?? ''));
		}

		$fields = self::trimmedFields(entries: (array)($destination['fields'] ?? []));
		$fixed  = self::trimmedFixed(entries: (array)($destination['fixed'] ?? []));

		return ['register' => $register, 'schema' => $schema, 'fields' => $fields, 'fixed' => $fixed];
	}//end targetOf()

	/**
	 * The field-to-property pairs that name both sides, trimmed.
	 *
	 * @param array<mixed> $entries The declared pairs.
	 *
	 * @return array<string, string>
	 */
	private static function trimmedFields(array $entries): array {
		$fields = [];
		foreach ($entries as $field => $property) {
			if (is_string($property) === true && trim($property) !== '' && trim((string)$field) !== '') {
				$fields[trim((string)$field)] = trim($property);
			}
		}

		return $fields;
	}//end trimmedFields()

	/**
	 * The fixed values whose property is named, keyed by the trimmed name.
	 *
	 * @param array<mixed> $entries The declared values.
	 *
	 * @return array<string, mixed>
	 */
	private static function trimmedFixed(array $entries): array {
		$fixed = [];
		foreach ($entries as $property => $value) {
			if (trim((string)$property) !== '') {
				$fixed[trim((string)$property)] = $value;
			}
		}

		return $fixed;
	}//end trimmedFixed()

	/**
	 * The write's mapping: the form's own mapping, with the destination's renames and fixed values on top.
	 *
	 * @param array<string, mixed>                                                                                $form   The registration form.
	 * @param array{register: string, schema: string, fields: array<string, string>, fixed: array<string, mixed>} $target The destination.
	 *
	 * @return array{fields: array<int, array<string, mixed>>, fixed: array<string, mixed>}
	 */
	private function mappingOf(array $form, array $target): array {
		$mapping = $this->forms->mappingOf(form: $form);

		$fields = [];
		foreach ($mapping['fields'] as $field) {
			$name = (string)($field['field'] ?? '');
			if (isset($target['fields'][$name]) === true) {
				$field['property'] = $target['fields'][$name];
			}

			$fields[] = $field;
		}

		return ['fields' => $fields, 'fixed' => array_merge($mapping['fixed'], $target['fixed'])];
	}//end mappingOf()

	/**
	 * The journey's status: published exactly when the form is.
	 *
	 * @param array<string, mixed> $form The registration form.
	 *
	 * @return string `published` or `draft`.
	 */
	private function statusOf(array $form): string {
		if (($form['status'] ?? '') === 'published') {
			return 'published';
		}

		return 'draft';
	}//end statusOf()

	/**
	 * The journey's title: the form's name.
	 *
	 * @param string $name The form's name.
	 *
	 * @return string The title.
	 */
	private function titleOf(string $name): string {
		if ($name !== '') {
			return $name;
		}

		return 'Form';
	}//end titleOf()

	/**
	 * Who the destination check judges the write for: the public, for an anonymous journey.
	 *
	 * A public form's destination has to take a create from somebody who is
	 * not signed in, as the form's own destination check demands.
	 *
	 * @param array<string, mixed> $journey The journey.
	 *
	 * @return array<string, string> `{audience: public}`, or empty.
	 */
	private static function checkedAs(array $journey): array {
		if (($journey['access'] ?? '') === 'anonymous') {
			return ['audience' => 'public'];
		}

		return [];
	}//end checkedAs()
}//end class
