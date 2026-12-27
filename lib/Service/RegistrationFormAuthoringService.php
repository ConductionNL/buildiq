<?php

/**
 * Registration Form Authoring Service
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The write half of forms-per-case-type. The leaf provider refuses an edit with
 * "a registration form is edited in buildiq, where the rules that validate it
 * live"; this is where they live.
 *
 * WHY THIS EXISTS AT ALL
 * ----------------------
 * `RegistrationFormValidator` had no caller. Every one of its refusals, the
 * name a form has to carry, the audience the resolver knows, the sections that
 * have to hold fields, the channel the consumer accepts, the name that is
 * already taken on this type and the second default, was asserted in a unit
 * test and enforced nowhere. A validator nothing calls is the same as no
 * validation, and it looks identical from a green suite.
 *
 * WHAT IT CHECKS AGAINST THE CONSUMER'S SCHEMA
 * --------------------------------------------
 * The preset field names and the channel enum are properties of the CONSUMER's
 * schema. `RegistrationFormTargetSchemaReader` reads them, so a preset naming a
 * property that does not exist now earns a warning and a channel the consumer
 * never declared is now refused. When the schema cannot be read the reader
 * returns null, the validator reads null as "cannot be read" rather than
 * "empty", and the reader's note travels back as a warning so the author can
 * see that the check did not run.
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
 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-004, REQ-OBRF-005)
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use InvalidArgumentException;
use OCA\Buildiq\Exception\FormDestinationRefusedException;
use OCA\Buildiq\Kernel\Contracts\RegistrationFormAuthoringServiceInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Exception\ValidationException;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\IAppConfig;

/**
 * Saves the registration forms a case type carries.
 *
 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-004)
 */
class RegistrationFormAuthoringService implements RegistrationFormAuthoringServiceInterface {
	/**
	 * The schema holding registration forms, equal to the leaf provider's.
	 *
	 * @var string
	 */
	private const SCHEMA = 'registrationForm';

	/**
	 * The stored rows of this service's schema.
	 *
	 * @var AuthoredRowReader
	 */
	private readonly AuthoredRowReader $rows;

	/**
	 * Constructor.
	 *
	 * @param ObjectServiceInterface $objectService OpenRegister's object service.
	 * @param IAppConfig $appConfig App config, for the register slug.
	 * @param RegistrationFormValidator $validator The rules a form has to pass.
	 * @param RegistrationFormTargetSchemaReader $targetSchema Reads the consuming schema.
	 * @param RegistrationFormTargetWarnings $destination Asks OpenRegister whether the destination accepts the form.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ObjectServiceInterface $objectService,
		private readonly IAppConfig $appConfig,
		private readonly RegistrationFormValidator $validator,
		private readonly RegistrationFormTargetSchemaReader $targetSchema,
		private readonly RegistrationFormTargetWarnings $destination,
	) {
		$this->rows = new AuthoredRowReader(objectService: $objectService, appConfig: $appConfig, schema: self::SCHEMA);
	}//end __construct()

	/**
	 * Save one form.
	 *
	 * The rules run first, then OpenRegister's destination check. A draft is
	 * saved with its findings, which come back for the designer to mark on
	 * each field (decision 189). A form in any other status (published,
	 * retired) with a finding is not saved: there is no report-only mode
	 * (decision 181).
	 *
	 * @param array<string, mixed> $form The form to store.
	 *
	 * @return array<string, mixed> `{form, warnings, findings}`; `warnings` stays for callers that read it and is empty.
	 *
	 * @throws InvalidArgumentException When a rule or the schema refuses it.
	 * @throws FormDestinationRefusedException When a form that is not a draft has findings.
	 *
	 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-004)
	 * @spec openspec/changes/forms-are-valid-against-their-destination/specs/form-destination-authoring/spec.md#requirement-every-buildiq-form-must-be-valid-against-its-destination-before-it-is-published
	 * @spec openspec/changes/forms-are-valid-against-their-destination/specs/form-destination-authoring/spec.md#requirement-a-draft-form-saves-with-its-findings
	 */
	#[\Override]
	public function save(array $form): array {
		$this->assertRules(form: $form);

		// Decision 189: a draft saves with its findings, so an author can save a
		// half-built form and see on each field what is still wrong. Publishing
		// needs zero findings; there is no report-only mode (decision 181).
		$findings = $this->destination->findings(form: $form);
		if ($findings !== [] && (string)($form['status'] ?? 'draft') !== 'draft') {
			throw new FormDestinationRefusedException(findings: $findings);
		}

		$uuid = $this->store(form: $form);

		return ['form' => self::withNewId(form: $form, uuid: $uuid), 'warnings' => [], 'findings' => $findings];
	}//end save()

	/**
	 * Refuse a form without a register and schema, or one the authoring rules refuse.
	 *
	 * @param array<string, mixed> $form The form to store.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When a rule or the schema refuses it.
	 */
	private function assertRules(array $form): void {
		$register = (string)($form['register'] ?? '');
		$schema = (string)($form['schema'] ?? '');
		if ($register === '' || $schema === '') {
			throw new InvalidArgumentException('A form has to say which register and schema it is for.');
		}

		$channelProperty = (string)($form['channelProperty'] ?? '');
		$target = $this->targetSchema->read(registerSlug: $register, schemaSlug: $schema, channelProperty: $channelProperty);

		// The validator excludes the form's own id from both uniqueness rules,
		// so the stored set is handed over whole rather than filtered here: one
		// place deciding what counts as a collision, not two.
		$this->validator->validate($form, $this->storedFor(register: $register, schema: $schema), $target['channels']);
	}//end assertRules()

	/**
	 * Save the form in OpenRegister.
	 *
	 * @param array<string, mixed> $form The form to store.
	 *
	 * @return mixed The UUID OpenRegister gave the stored form.
	 *
	 * @throws InvalidArgumentException When OpenRegister's schema validation refuses it.
	 */
	private function store(array $form): mixed {
		$options = new ObjectSaveOptions(target: new ObjectFindTarget(register: $this->registerSlug(), schema: self::SCHEMA));
		try {
			return $this->objectService->saveObject(object: $form, options: $options)->getUuid();
		} catch (ValidationException $e) {
			throw new InvalidArgumentException($e->getMessage(), 0, $e);
		}
	}//end store()

	/**
	 * A new form gets its id from OpenRegister: hand it back, or the caller
	 * cannot address the form it just created and a second save makes a second form.
	 *
	 * @param array<string, mixed> $form The stored form.
	 * @param mixed                $uuid The UUID OpenRegister gave it.
	 *
	 * @return array<string, mixed> The form, with its id when it had none.
	 */
	private static function withNewId(array $form, mixed $uuid): array {
		if ((string)($form['id'] ?? '') === '' && is_string($uuid) === true && $uuid !== '') {
			$form['id'] = $uuid;
		}

		return $form;
	}//end withNewId()

	/**
	 * The forms stored for a register and schema, in every status, because a
	 * draft that is about to be published still has to have a free name.
	 *
	 * @param string $register The consuming app's register.
	 * @param string $schema The schema.
	 *
	 * @return array<int, array<string, mixed>> The forms.
	 *
	 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-004)
	 */
	#[\Override]
	public function listFor(string $register, string $schema): array {
		return $this->storedFor(register: $register, schema: $schema);
	}//end listFor()

	/**
	 * What the consuming schema declares, for the builder's pickers.
	 *
	 * The builder offers the target schema's own property names and its channel
	 * values rather than free text, because a typed property name is a field
	 * whose answer is dropped on save and nothing in the form says so.
	 *
	 * @param string $register The consuming app's register.
	 * @param string $schema The schema the form writes into.
	 * @param string $channelProperty The property carrying the intake channel.
	 *
	 * @return array{properties: array<int, string>|null, channels: array<int, string>|null, note: string|null} What it declares.
	 *
	 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-005, REQ-OBRF-007)
	 */
	#[\Override]
	public function targetFor(string $register, string $schema, string $channelProperty = ''): array {
		return $this->targetSchema->read(
			registerSlug: $register,
			schemaSlug: $schema,
			channelProperty: $channelProperty
		);
	}//end targetFor()

	/**
	 * Read the stored forms for one register and schema.
	 *
	 * @param string $register The register.
	 * @param string $schema The schema.
	 *
	 * @return array<int, array<string, mixed>> The forms.
	 */
	private function storedFor(string $register, string $schema): array {
		return $this->rows->storedFor(register: $register, schema: $schema);
	}//end storedFor()

	/**
	 * The register slug holding buildiq's own objects.
	 *
	 * @return string The slug.
	 */
	private function registerSlug(): string {
		return $this->rows->registerSlug();
	}//end registerSlug()
}//end class
