<?php

/**
 * Before a record is stored, recompute what a live form calculated and
 * enforce its blocking eligibility check (REQ-BQLV-005).
 *
 * Listens for OpenRegister's ObjectCreatingEvent and ObjectUpdatingEvent.
 * Two kinds of object matter:
 *
 * - a buildiq ApplicationVersion: its manifest is read into the live form
 *   index, so the forms it carries are known by the register and schema they
 *   write to;
 * - an object in a register and schema a live form writes to: its calculated
 *   fields are evaluated again and handed back through setModifiedData(),
 *   which OpenRegister merges before the write, and a failing blocking check
 *   stops the event with the explanation.
 *
 * Every other write returns after the index lookup. This is a pre-save
 * validation, so it runs synchronously by nature (hydra ADR-078: work that
 * decides whether the write may happen cannot be deferred).
 *
 * @category Listener
 * @package  OCA\Buildiq\Listener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git-id>
 *
 * @link https://buildiq.nl
 *
 * @spec openspec/changes/archive/2026-11-24-forms-live-values-and-checks/specs/form-live-values/spec.md#requirement-the-server-recomputes-before-a-save-req-bqlv-005
 */

declare(strict_types=1);

namespace OCA\Buildiq\Listener;

use OCA\Buildiq\Kernel\Contracts\ApplicationVersionServiceInterface;
use OCA\Buildiq\Kernel\Contracts\DutchFormatValidatorInterface;
use OCA\Buildiq\Kernel\Contracts\FormLiveBindingIndexInterface;
use OCA\Buildiq\Kernel\Contracts\FormLiveValuesRecomputerInterface;
use OCA\Buildiq\Kernel\Contracts\ObjectSchemaSlugResolverInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Event\ObjectCreatingEvent;
use OCA\OpenRegister\Event\ObjectUpdatingEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Recomputes live form values and enforces blocking checks before a save.
 *
 * @template-implements IEventListener<Event>
 *
 * @psalm-import-type LiveBinding from FormLiveBindingIndexInterface
 * @phpstan-import-type LiveBinding from FormLiveBindingIndexInterface
 */
class FormLiveValuesListener implements IEventListener {

	/**
	 * True while this listener evaluates, so the execution log entries the
	 * evaluation itself writes are not handled again.
	 *
	 * @var bool
	 */
	private bool $running = false;

	/**
	 * Constructor.
	 *
	 * @param ObjectSchemaSlugResolverInterface $slugs Resolves register and schema slugs
	 * @param FormLiveBindingIndexInterface $index The live form index
	 * @param FormLiveValuesRecomputerInterface $recomputer Evaluates on save
	 * @param LoggerInterface $logger PSR logger
	 * @param DutchFormatValidatorInterface|null $dutchFormats Checks the Dutch formats of form fields (form-dutch-field-formats T04)
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ObjectSchemaSlugResolverInterface $slugs,
		private readonly FormLiveBindingIndexInterface $index,
		private readonly FormLiveValuesRecomputerInterface $recomputer,
		private readonly LoggerInterface $logger,
		private readonly ?DutchFormatValidatorInterface $dutchFormats=null,
	) {
	}//end __construct()

	/**
	 * Handle an object save.
	 *
	 * @param Event $event The dispatched event
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-forms-live-values-and-checks/specs/form-live-values/spec.md#requirement-the-server-recomputes-before-a-save-req-bqlv-005
	 */
	#[\Override]
	public function handle(Event $event): void {
		if ($this->running === true
			|| ($event instanceof ObjectCreatingEvent || $event instanceof ObjectUpdatingEvent) === false
		) {
			return;
		}

		$this->dispatch(event: $event, entity: $this->entityOf(event: $event));
	}//end handle()

	/**
	 * Reindex when the saved record is an application version, else recompute the live forms writing to it.
	 *
	 * @param ObjectCreatingEvent|ObjectUpdatingEvent $event  The save event
	 * @param ObjectEntity                            $entity The saved object
	 *
	 * @return void
	 */
	private function dispatch(ObjectCreatingEvent|ObjectUpdatingEvent $event, ObjectEntity $entity): void {
		$keys = ['register' => $this->slugs->registerSlug(entity: $entity), 'schema' => $this->slugs->schemaSlug(entity: $entity)];
		$data = self::dataOf(entity: $entity);
		if (self::isVersionRecord(keys: $keys) === true) {
			$this->reindex(entity: $entity, version: $data);
			return;
		}

		if ($this->index->isEmpty() === true) {
			return;
		}

		$bindings = $this->bindingsFor(entity: $entity, keys: $keys);
		if ($bindings !== []) {
			$this->apply(event: $event, data: $data, bindings: $bindings);
		}
	}//end dispatch()

	/**
	 * The entity's data, or none when it is not an array.
	 *
	 * @param ObjectEntity $entity The saved object
	 *
	 * @return array<string,mixed>
	 */
	private static function dataOf(ObjectEntity $entity): array {
		$data = $entity->getObject();
		if (is_array($data) === false) {
			return [];
		}

		return $data;
	}//end dataOf()

	/**
	 * Whether the slugs name an application version.
	 *
	 * @param array{register:string,schema:string} $keys The register and schema slugs
	 *
	 * @return bool
	 */
	private static function isVersionRecord(array $keys): bool {
		return $keys['register'] === ObjectSchemaSlugResolverInterface::REGISTER_SLUG
			&& $keys['schema'] === ApplicationVersionServiceInterface::APPLICATION_VERSION_SCHEMA;
	}//end isVersionRecord()

	/**
	 * The live bindings writing to the entity's register and schema.
	 *
	 * @param ObjectEntity                         $entity The saved object
	 * @param array{register:string,schema:string} $keys   The register and schema slugs
	 *
	 * @return list<LiveBinding>
	 */
	private function bindingsFor(ObjectEntity $entity, array $keys): array {
		return $this->index->bindingsFor(
			registerKeys: [$keys['register'], (string)$entity->getRegister()],
			schemaKeys: [$keys['schema'], (string)$entity->getSchema()]
		);
	}//end bindingsFor()

	/**
	 * The object an OpenRegister save event carries.
	 *
	 * @param ObjectCreatingEvent|ObjectUpdatingEvent $event The save event
	 *
	 * @return ObjectEntity
	 */
	private function entityOf(ObjectCreatingEvent|ObjectUpdatingEvent $event): ObjectEntity {
		if ($event instanceof ObjectCreatingEvent) {
			return $event->getObject();
		}

		return $event->getNewObject();
	}//end entityOf()

	/**
	 * Recompute and either hand the values back or refuse the save.
	 *
	 * @param ObjectCreatingEvent|ObjectUpdatingEvent $event The save event
	 * @param array<string,mixed> $data The object data
	 * @param list<LiveBinding> $bindings The live forms writing here
	 *
	 * @return void
	 */
	private function apply(ObjectCreatingEvent|ObjectUpdatingEvent $event, array $data, array $bindings): void {
		// Form-dutch-field-formats T04: a Dutch format is checked, and its
		// value normalised, before anything is calculated from it.
		$checked = $this->checkDutchFormats(data: $data, bindings: $bindings);
		if ($checked['refusal'] !== null) {
			$event->stopPropagation();
			$event->setErrors(['status' => 422, 'code' => 'invalid_format', 'message' => $checked['refusal'], 'field' => $checked['field']]);
			return;
		}

		if ($checked['changes'] !== []) {
			$data = array_merge($data, $checked['changes']);
			$event->setModifiedData(array_merge($event->getModifiedData(), $checked['changes']));
		}

		$this->running = true;
		try {
			$outcome = $this->recomputer->recompute(object: $data, bindings: $bindings);
		} finally {
			$this->running = false;
		}

		if ($outcome['refusal'] !== null) {
			$event->stopPropagation();
			$event->setErrors(
				[
					'status' => 422,
					'code' => $outcome['refusal']['code'],
					'message' => $outcome['refusal']['message'],
				]
			);
			return;
		}

		if ($outcome['changes'] !== []) {
			$event->setModifiedData(array_merge($event->getModifiedData(), $outcome['changes']));
		}
	}//end apply()

	/**
	 * Check every field with a Dutch format; the first failing one refuses the save.
	 *
	 * An empty value is not checked (whether it is required is another rule).
	 * A valid value is stored normalised, a licence plate without dashes in
	 * capitals and a postcode without its space.
	 *
	 * @param array<string,mixed> $data     The object about to be stored.
	 * @param list<LiveBinding>   $bindings The live forms that write to it.
	 *
	 * @return array{refusal: string|null, field: string|null, changes: array<string,string>}
	 *
	 * @spec openspec/changes/archive/2026-11-24-form-dutch-field-formats/specs/form-dutch-field-formats/spec.md#requirement-buildiqs-own-forms-check-the-dutch-formats-on-save-req-bqdf-002
	 */
	private function checkDutchFormats(array $data, array $bindings): array {
		$changes = [];
		foreach ($bindings as $binding) {
			$checked = $this->checkFormats(data: $data, formats: (array)($binding['formats'] ?? []));
			if ($checked['refusal'] !== null) {
				return $checked;
			}

			$changes = array_replace($changes, $checked['changes']);
		}

		return ['refusal' => null, 'field' => null, 'changes' => $changes];
	}//end checkDutchFormats()

	/**
	 * Check the Dutch formats of one binding against the submitted data.
	 *
	 * @param array<string,mixed>     $data    The submitted data.
	 * @param array<int|string,mixed> $formats The binding's formats, keyed by field.
	 *
	 * @return array{refusal: string|null, field: string|null, changes: array<string,string>}
	 */
	private function checkFormats(array $data, array $formats): array {
		$changes = [];
		foreach ($this->checkableFormats(data: $data, formats: $formats) as $field => $format) {
			$value      = $data[$field];
			$normalised = $this->dutchFormats->normalise(format: (string)$format, value: $value);
			if ($normalised === null) {
				return ['refusal' => $this->dutchFormats->message(format: (string)$format), 'field' => (string)$field, 'changes' => []];
			}

			if ($normalised !== $value) {
				$changes[(string)$field] = $normalised;
			}
		}

		return ['refusal' => null, 'field' => null, 'changes' => $changes];
	}//end checkFormats()

	/**
	 * The formats whose field holds a value that can be checked, keyed by field.
	 *
	 * @param array<string,mixed>     $data    The submitted data.
	 * @param array<int|string,mixed> $formats The binding's formats, keyed by field.
	 *
	 * @return array<int|string,string>
	 */
	private function checkableFormats(array $data, array $formats): array {
		$checkable = [];
		foreach ($formats as $field => $format) {
			if ($this->isCheckable(format: (string)$format, value: ($data[$field] ?? null)) === true) {
				$checkable[$field] = (string)$format;
			}
		}

		return $checkable;
	}//end checkableFormats()

	/**
	 * Whether a value is non-blank text in a format the Dutch-format service knows.
	 *
	 * @param string $format The declared format.
	 * @param mixed  $value  The submitted value.
	 *
	 * @return bool
	 */
	private function isCheckable(string $format, mixed $value): bool {
		if ($this->dutchFormats === null || $this->dutchFormats->knows(format: $format) === false) {
			return false;
		}

		return is_string($value) === true && trim($value) !== '';
	}//end isCheckable()

	/**
	 * Read an app version's manifest into the index. A failure is logged and
	 * never blocks saving the version.
	 *
	 * @param ObjectEntity $entity The ApplicationVersion entity
	 * @param array<string,mixed> $version Its data
	 *
	 * @return void
	 */
	private function reindex(ObjectEntity $entity, array $version): void {
		$versionId = $this->versionIdOf(entity: $entity, version: $version);
		if ($versionId === '') {
			return;
		}

		try {
			$this->index->reindexVersion(versionId: $versionId, version: $version);
		} catch (Throwable $e) {
			$this->logger->warning(
				'Buildiq: the live forms of an app version could not be indexed.',
				['version' => $versionId, 'exception' => $e->getMessage()]
			);
		}
	}//end reindex()

	/**
	 * The id a version is indexed under: the entity uuid, else the row id or slug.
	 *
	 * @param ObjectEntity         $entity  The saved version entity.
	 * @param array<string, mixed> $version The version row.
	 *
	 * @return string The id, or '' when the version has none.
	 */
	private function versionIdOf(ObjectEntity $entity, array $version): string {
		try {
			$versionId = (string)$entity->getUuid();
		} catch (Throwable) {
			$versionId = '';
		}

		if ($versionId !== '') {
			return $versionId;
		}

		return (string)($version['id'] ?? ($version['slug'] ?? ''));
	}//end versionIdOf()
}//end class
