<?php

/**
 * Buildiq JourneyStore
 *
 * Stores a journey of the Journey Designer (journey-designer) as an
 * OpenRegister object in buildiq's `journey` schema. A form step is stored
 * with its reference to the form (`formId`) and never with field definitions
 * of its own, whatever the client sent: field authoring stays in the form
 * editor. The caller decides who may save; JourneyDesignerController lets
 * only administrators through, so the write itself skips OpenRegister's
 * per-object RBAC like the other buildiq stores do.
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
 * @spec openspec/changes/journey-designer/specs/journey-designer/spec.md#requirement-the-designer-must-author-steps-over-existing-form-objects
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Kernel\Contracts\JourneyStoreInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use RuntimeException;
use Throwable;

/**
 * Writes journeys into buildiq's `journey` schema.
 *
 * @spec openspec/changes/journey-designer/specs/journey-designer/spec.md#requirement-the-designer-must-author-steps-over-existing-form-objects
 */
class JourneyStore implements JourneyStoreInterface {

	/**
	 * The register journeys live in.
	 *
	 * @var string
	 */
	public const REGISTER = 'buildiq';

	/**
	 * The schema journeys live in.
	 *
	 * @var string
	 */
	public const SCHEMA = 'journey';

	/**
	 * Constructor.
	 *
	 * @param ObjectServiceInterface $objects Writes the register.
	 *
	 * @spec openspec/changes/journey-designer/specs/journey-designer/spec.md#requirement-the-designer-must-author-steps-over-existing-form-objects
	 */
	public function __construct(
		private readonly ObjectServiceInterface $objects,
	) {
	}//end __construct()

	/**
	 * Store a journey; a form step keeps only its reference to the form.
	 *
	 * @param array<string, mixed> $journey The journey: `id` (empty for a new one), `title`, `description`, `steps[]`.
	 *
	 * @return array<string, mixed> The journey as stored, with the id OpenRegister gave it.
	 *
	 * @throws RuntimeException When OpenRegister refuses the write.
	 *
	 * @spec openspec/changes/journey-designer/specs/journey-designer/spec.md#requirement-the-designer-must-author-steps-over-existing-form-objects
	 */
	#[\Override]
	public function save(array $journey): array {
		$id  = trim((string)($journey['id'] ?? ''));
		$row = $this->storedShape(journey: $journey);

		$uuid = null;
		if ($id !== '') {
			$uuid = $id;
		}

		return $this->put(row: $row, uuid: $uuid);
	}//end save()

	/**
	 * Store a journey row as given, under a uuid of the caller's choosing or a new one.
	 *
	 * The uuid names a row to create or to update, so a caller that derives it
	 * from its own key updates the same journey every time.
	 *
	 * @param array<string, mixed> $row  The journey as it is stored.
	 * @param string|null          $uuid The uuid to store it under; null for a new one.
	 *
	 * @return array<string, mixed> The row, with the id OpenRegister gave it.
	 *
	 * @throws RuntimeException When OpenRegister refuses the write.
	 *
	 * @spec openspec/changes/archive/2026-11-29-form-journey-for-a-bound-form/specs/journey-designer/spec.md#requirement-authoring-a-forms-journey-again-updates-the-same-journey-req-bqfj-002
	 */
	#[\Override]
	public function put(array $row, ?string $uuid): array {
		try {
			$entity = $this->objects->saveObject(
				object: $row,
				options: new ObjectSaveOptions(target: new ObjectFindTarget(register: self::REGISTER, schema: self::SCHEMA), uuid: $uuid),
				_rbac: false,
				_multitenancy: false
			);
		} catch (Throwable $e) {
			throw new RuntimeException('OpenRegister refused the journey: ' . $e->getMessage(), 0, $e);
		}

		$row['id'] = (string)($entity->getUuid() ?? $uuid ?? '');
		return $row;
	}//end put()

	/**
	 * The journey as it is stored: title, description and the steps, each
	 * form step reduced to its reference.
	 *
	 * @param array<string, mixed> $journey The journey as posted.
	 *
	 * @return array<string, mixed> The row to store.
	 *
	 * @spec openspec/changes/journey-designer/specs/journey-designer/spec.md#requirement-the-designer-must-author-steps-over-existing-form-objects
	 */
	public function storedShape(array $journey): array {
		$steps = [];
		foreach (self::givenSteps(journey: $journey) as $step) {
			if (is_array($step) === true) {
				$steps[] = self::storedStep(step: $step);
			}
		}

		return [
			'title'       => trim((string)($journey['title'] ?? '')),
			'description' => (string)($journey['description'] ?? ''),
			'steps'       => $steps,
		];
	}//end storedShape()

	/**
	 * The steps a journey carries, or none when they are not a list.
	 *
	 * @param array<string, mixed> $journey The journey as given.
	 *
	 * @return array<mixed> The steps.
	 */
	private static function givenSteps(array $journey): array {
		$given = ($journey['steps'] ?? []);
		if (is_array($given) === false) {
			return [];
		}

		return $given;
	}//end givenSteps()

	/**
	 * One step as it is stored: a form step keeps only the id of its form.
	 *
	 * @param array<string, mixed> $step The step as given.
	 *
	 * @return array<string, mixed> The step as stored.
	 */
	private static function storedStep(array $step): array {
		if (($step['type'] ?? '') === 'form') {
			unset($step['form'], $step['fields']);
			$step['formId'] = (string)($step['formId'] ?? '');
		}

		return $step;
	}//end storedStep()
}//end class
