<?php

/**
 * Manifest Form Destinations
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Checks every form page of an app manifest against the object it saves
 * into, through OpenRegister's form destination validator (decision 179).
 * The page designer asks on every save, so an author sees each finding on its
 * field while the pages are a draft; publishing the app refuses while any
 * finding remains (decision 189: a draft saves with findings, publishing
 * needs zero).
 *
 * WHICH PAGES ARE CHECKED
 * -----------------------
 * A `form` page that saves into a register: its `config.destination`, or its
 * `config.register` and `config.schema`, or a `submitEndpoint` shaped like
 * `/api/objects/{register}/{schema}`. A page with a custom submit handler
 * saves through app code, not into an object buildiq can name, so it has no
 * destination to check and is skipped.
 *
 * HOW A PAGE IS MAPPED
 * --------------------
 * Each field writes the property its `key` names. The field's input type is
 * translated to the validator's vocabulary, and the options and limits the
 * field declares are passed on, so a field looser than its property is found.
 * A page published for anonymous visitors (`runtime.externalForms[]` entry
 * enabled for the page) is checked with audience `public`.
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
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Kernel\Contracts\ManifestFormDestinationsInterface;
use OCA\Buildiq\Support\ManifestPageShape;

/**
 * Every destination finding on the form pages of a manifest.
 *
 * @spec openspec/changes/forms-are-valid-against-their-destination/specs/form-destination-authoring/spec.md#requirement-every-buildiq-form-must-be-valid-against-its-destination-before-it-is-published
 */
class ManifestFormDestinations implements ManifestFormDestinationsInterface {
	/**
	 * Buildiq form field types in the validator's vocabulary.
	 *
	 * @var array<string, string>
	 */
	private const FIELD_TYPES = [
		'boolean' => 'boolean',
		'number' => 'number',
		'string' => 'text',
		'enum' => 'choice',
		'password' => 'text',
		'json' => 'object',
		'file' => 'file',
		'select' => 'choice',
		'textarea' => 'textarea',
		'date' => 'date',
		'signature' => 'file',
		'audio' => 'file',
	];

	/**
	 * The properties a location field writes, besides none under its own key.
	 *
	 * @var array<int, string>
	 */
	private const LOCATION_TARGETS = ['latField', 'lngField', 'accuracyField'];

	/**
	 * Field limits passed on as the field's own constraints.
	 *
	 * @var array<int, string>
	 */
	private const LIMITS = ['maxLength', 'minLength', 'maximum', 'minimum', 'pattern', 'maxItems', 'minItems', 'format'];

	/**
	 * Constructor.
	 *
	 * @param FormDestinationCheck $check OpenRegister's validator, through buildiq's one caller.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly FormDestinationCheck $check,
	) {
	}//end __construct()

	/**
	 * Every finding on every checkable form page, each naming its page.
	 *
	 * @param array<string, mixed> $manifest The app manifest.
	 *
	 * @return array<int, array<string, mixed>> Findings `{page, pageIndex, field?, property, code, message}`.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ManifestPageShape is a pure shape rule with no state,
	 * the same one the save path and the MCP page handler apply.
	 *
	 * @spec openspec/changes/forms-are-valid-against-their-destination/specs/form-destination-authoring/spec.md#requirement-every-buildiq-form-must-be-valid-against-its-destination-before-it-is-published
	 */
	#[\Override]
	public function findings(array $manifest): array {
		$public = $this->publicPageIds(manifest: $manifest);
		$findings = [];
		foreach ((array)($manifest['pages'] ?? []) as $index => $page) {
			if (is_array($page) === false || (string)($page['type'] ?? '') !== 'form') {
				continue;
			}

			foreach ($this->pageFindings(page: $page, public: $public) as $finding) {
				$findings[] = array_merge(['page' => (string)($page['id'] ?? ''), 'pageIndex' => (int)$index], $finding);
			}
		}

		return $findings;
	}//end findings()

	/**
	 * What OpenRegister's validator finds on one form page's mapping, against
	 * the destination the page names; none when it names no register and schema.
	 *
	 * @param array<string, mixed> $page   The form page, as authored.
	 * @param array<int, string>   $public The ids of the pages anonymous visitors reach.
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ManifestPageShape is a pure shape rule with no state.
	 */
	private function pageFindings(array $page, array $public): array {
		// The destination comes from the normalised page; the fields from the
		// page as authored, because normalising coerces the designer's
		// `select`, `textarea` and `date` types to `string`.
		$destination = (array)(ManifestPageShape::normalise(page: $page)['config']['destination'] ?? []);
		if ((string)($destination['register'] ?? '') === '' || (string)($destination['schema'] ?? '') === '') {
			return [];
		}

		return $this->check->check(
			register: (string)$destination['register'],
			schema: (string)$destination['schema'],
			mapping: $this->mappingOf(config: (array)($page['config'] ?? [])),
			options: self::audienceOptions(page: $page, public: $public)
		);
	}//end pageFindings()

	/**
	 * The validator options for a page: the public audience when anonymous
	 * visitors reach it.
	 *
	 * @param array<string, mixed> $page   The form page.
	 * @param array<int, string>   $public The ids of the pages anonymous visitors reach.
	 *
	 * @return array<string, string>
	 */
	private static function audienceOptions(array $page, array $public): array {
		$pageId = (string)($page['id'] ?? '');
		if ($pageId !== '' && in_array($pageId, $public, true) === true) {
			return ['audience' => 'public'];
		}

		return [];
	}//end audienceOptions()

	/**
	 * A form page's config as the validator reads it.
	 *
	 * @param array<string, mixed> $config The normalised form page config.
	 *
	 * @return array{fields: array<int, array<string, mixed>>, fixed: array<string, mixed>} The mapping.
	 *
	 * @spec openspec/changes/forms-are-valid-against-their-destination/specs/form-destination-authoring/spec.md#requirement-every-buildiq-form-must-be-valid-against-its-destination-before-it-is-published
	 */
	public function mappingOf(array $config): array {
		$fields = [];
		foreach ((array)($config['fields'] ?? []) as $field) {
			if (is_array($field) === true && ($field['type'] ?? null) === 'location') {
				array_push($fields, ...$this->locationEntries(field: $field));
				continue;
			}

			$entry = $this->fieldEntry(field: $field);
			if ($entry !== null) {
				$fields[] = $entry;
			}
		}

		return ['fields' => $fields, 'fixed' => []];
	}//end mappingOf()

	/**
	 * One authored field as the validator reads it, or null when it names no key.
	 *
	 * @param mixed $field The field: an object, or a bare key.
	 *
	 * @return array<string, mixed>|null The mapping entry.
	 */
	private function fieldEntry(mixed $field): ?array {
		if (is_string($field) === true) {
			$field = ['key' => trim($field)];
		}

		if (is_array($field) === false || (string)($field['key'] ?? '') === '') {
			return null;
		}

		$key = (string)$field['key'];
		$entry = [
			'field' => $key,
			'property' => $key,
			'type' => (self::FIELD_TYPES[(string)($field['type'] ?? 'string')] ?? 'text'),
		];

		return array_merge($entry, $this->constraintsOf(field: $field));
	}//end fieldEntry()

	/**
	 * A location field as the validator reads it: one number entry for each
	 * property it writes (latitude, longitude and an optional accuracy), each
	 * reported on the location field itself. A location field writes nothing
	 * under its own key, so its key is not checked as a property.
	 *
	 * @param array<string, mixed> $field The location field as authored.
	 *
	 * @return array<int, array<string, mixed>> The mapping entries.
	 *
	 * @spec openspec/changes/archive/2026-11-24-forms-signature-audio-and-location/specs/form-device-fields/spec.md#requirement-the-value-lands-in-a-matching-property-req-bqsa-002
	 */
	private function locationEntries(array $field): array {
		$key = trim((string)($field['key'] ?? ''));
		$entries = [];
		$reportOn = $key;
		foreach (self::LOCATION_TARGETS as $option) {
			$property = trim((string)($field[$option] ?? ''));
			if ($property === '') {
				continue;
			}

			if ($key === '') {
				$reportOn = $property;
			}

			$entries[] = [
				'field' => $reportOn,
				'property' => $property,
				'type' => 'number',
			];
		}

		return $entries;
	}//end locationEntries()

	/**
	 * The options and limits a field declares of its own.
	 *
	 * @param array<string, mixed> $field The field as authored.
	 *
	 * @return array<string, mixed> `options` and any of the limits, when set.
	 */
	private function constraintsOf(array $field): array {
		$constraints = [];
		$options = ($field['options'] ?? ($field['enum'] ?? null));
		if (is_array($options) === true) {
			$constraints['options'] = $options;
		}

		$limits = array_merge((array)($field['validation'] ?? []), $field);
		foreach (self::LIMITS as $limit) {
			if (($limits[$limit] ?? '') !== '') {
				$constraints[$limit] = $limits[$limit];
			}
		}

		return $constraints;
	}//end constraintsOf()

	/**
	 * The ids of the pages published for anonymous visitors.
	 *
	 * @param array<string, mixed> $manifest The manifest.
	 *
	 * @return array<int, string> The page ids.
	 */
	private function publicPageIds(array $manifest): array {
		$ids = [];
		foreach ((array)($manifest['runtime']['externalForms'] ?? []) as $entry) {
			if (is_array($entry) === true
				&& (string)($entry['status'] ?? '') === 'enabled'
				&& (string)($entry['pageId'] ?? '') !== ''
			) {
				$ids[] = (string)$entry['pageId'];
			}
		}

		return $ids;
	}//end publicPageIds()
}//end class
