<?php

/**
 * Registration Form Store
 *
 * Reads buildiq's published registration forms from OpenRegister and sets one
 * back to draft. Split out of FormDestinationDependentsListener, which only
 * decides which of those forms depend on a changed schema.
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
 * @spec openspec/changes/forms-are-valid-against-their-destination/specs/form-destination-authoring/spec.md#requirement-every-buildiq-form-must-be-valid-against-its-destination-before-it-is-published
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\OpenRegister\Contract\ObjectEntityInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The stored registration forms: list the published ones, set one back to draft.
 *
 * @spec openspec/changes/forms-are-valid-against-their-destination/specs/form-destination-authoring/spec.md#requirement-every-buildiq-form-must-be-valid-against-its-destination-before-it-is-published
 */
final class RegistrationFormStore {
	/**
	 * The schema holding registration forms.
	 *
	 * @var string
	 */
	private const SCHEMA = 'registrationForm';

	/**
	 * Reads buildiq's own register slug.
	 *
	 * @var AuthoredRowReader
	 */
	private readonly AuthoredRowReader $rows;

	/**
	 * Constructor.
	 *
	 * @param ObjectServiceInterface $objectService OpenRegister's object service.
	 * @param IAppConfig             $appConfig     App config, for buildiq's own register slug.
	 * @param LoggerInterface        $logger        Logger.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ObjectServiceInterface $objectService,
		IAppConfig $appConfig,
		private readonly LoggerInterface $logger,
	) {
		$this->rows = new AuthoredRowReader(objectService: $objectService, appConfig: $appConfig, schema: self::SCHEMA);
	}//end __construct()

	/**
	 * The published registration forms that name a schema.
	 *
	 * A failed listing is logged and answers no forms: a schema save is not
	 * blocked by buildiq failing to list its forms, but the miss is logged
	 * because an unannounced form is a form nobody re-checks.
	 *
	 * @param string $schemaSlug The schema slug, lower case.
	 *
	 * @return array<int, array<string, mixed>> The forms, each with its id and owner.
	 *
	 * @spec openspec/changes/forms-are-valid-against-their-destination/specs/form-destination-authoring/spec.md#requirement-every-buildiq-form-must-be-valid-against-its-destination-before-it-is-published
	 */
	public function publishedFor(string $schemaSlug): array {
		$forms = [];
		foreach ($this->publishedRows() as $row) {
			$form = $this->asArray(row: $row);
			if (self::isPublishedFor(form: $form, schemaSlug: $schemaSlug) === true) {
				$forms[] = $form;
			}
		}

		return $forms;
	}//end publishedFor()

	/**
	 * The stored published registration forms, or none when they cannot be listed (the miss is logged).
	 *
	 * @return array<int|string, mixed> The rows as findAll returned them.
	 *
	 * @spec openspec/changes/forms-are-valid-against-their-destination/specs/form-destination-authoring/spec.md#requirement-every-buildiq-form-must-be-valid-against-its-destination-before-it-is-published
	 */
	private function publishedRows(): array {
		try {
			return (array)$this->objectService
				->setRegister($this->rows->registerSlug())
				->setSchema(self::SCHEMA)
				->findAll(['filters' => ['status' => 'published'], 'limit' => 1000], _rbac: false, _multitenancy: false);
		} catch (Throwable $e) {
			$this->logger->error('Buildiq: could not list registration forms for a schema change: ' . $e->getMessage(), ['exception' => $e]);
			return [];
		}
	}//end publishedRows()

	/**
	 * Set a form back to draft, so its author fixes it before it is served again.
	 *
	 * @param array<string, mixed> $form The form.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/forms-are-valid-against-their-destination/specs/form-destination-authoring/spec.md#requirement-every-buildiq-form-must-be-valid-against-its-destination-before-it-is-published
	 */
	public function unpublish(array $form): void {
		$form['status'] = 'draft';
		unset($form['@self']);
		$this->objectService->saveObject(
			object: $form,
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: $this->rows->registerSlug(), schema: self::SCHEMA),
				uuid: (string)($form['id'] ?? '')
			),
			_rbac: false,
			_multitenancy: false
		);
	}//end unpublish()

	/**
	 * Whether a form is published and posts to this schema.
	 *
	 * @param array<string, mixed> $form       The form.
	 * @param string               $schemaSlug The schema slug, lower case.
	 *
	 * @return bool
	 */
	private static function isPublishedFor(array $form, string $schemaSlug): bool {
		return (string)($form['status'] ?? '') === 'published'
			&& strtolower((string)($form['schema'] ?? '')) === $schemaSlug;
	}//end isPublishedFor()

	/**
	 * A stored row as a plain array, with its id and owner.
	 *
	 * @param mixed $row The row as findAll returned it.
	 *
	 * @return array<string, mixed> The form.
	 */
	private function asArray(mixed $row): array {
		if ($row instanceof ObjectEntityInterface) {
			$form = $row->getObject();
			$form['id'] = ($form['id'] ?? $row->getUuid());
			$form['@self'] = ['owner' => $row->getOwner()];
			return $form;
		}

		if (is_array($row) === false) {
			return [];
		}

		return $row;
	}//end asArray()
}//end class
