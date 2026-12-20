<?php

/**
 * Action Step Config
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * The node config of the three action steps a compiled automation flow runs
 * itself: a record step (`openregister.object-write`), a webhook step
 * (`openconnector.source-call`) and a notification step
 * (`openregister.send-notification`). Pure: it reads one action and returns
 * the config, or refuses the step with a message that names what cannot run.
 * Split out of AutomationFlowBuilder, which places these nodes in the flow.
 *
 * @category Service
 * @package  OCA\Buildiq\Service\Automation
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-24-logic-automation-actions-that-run/specs/automation-designer/spec.md#requirement-automations-compile-deterministically-to-declarative-primitives-or-one-openregister-flow-req-bqar-001
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service\Automation;

use OCA\Buildiq\Exception\UnsupportedAutomationCombinationException;

/**
 * Shapes and refuses the config of a record, webhook or notification step.
 *
 * @spec openspec/changes/archive/2026-11-24-logic-automation-actions-that-run/specs/automation-designer/spec.md#requirement-automations-compile-deterministically-to-declarative-primitives-or-one-openregister-flow-req-bqar-001
 */
final class ActionStepConfig {
	/**
	 * The `openregister.send-notification` config of a notification step, in
	 * the keys that node reads: `recipients`, `title`, `message`.
	 *
	 * The step's subject is a `{nl,en}` map (or a plain string); it becomes the
	 * title, and the message too when the action names none, because the node
	 * refuses a notification without a message. `channels` is not a key the node
	 * reads (the step type is the channel), so it is not written.
	 *
	 * @param array<string, mixed> $action The action.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws UnsupportedAutomationCombinationException When the step names nobody a flow can reach.
	 *
	 * @spec openspec/changes/archive/2026-11-24-logic-automation-actions-that-run/specs/automation-designer/spec.md#requirement-automations-compile-deterministically-to-declarative-primitives-or-one-openregister-flow-req-bqar-001
	 */
	public static function notificationConfig(array $action): array {
		$title = self::localizedText(value: ($action['subject'] ?? ''));
		$message = self::localizedText(value: ($action['message'] ?? ''));
		if ($message === '') {
			$message = $title;
		}

		return [
			'recipients' => self::notificationRecipients(recipients: ($action['recipients'] ?? [])),
			'title' => $title,
			'message' => $message,
		];
	}//end notificationConfig()

	/**
	 * The text of a `{nl,en}` map (English first, then Dutch) or of a plain string.
	 *
	 * @param mixed $value The localized map or string.
	 *
	 * @return string
	 */
	private static function localizedText(mixed $value): string {
		if (is_array($value) === true) {
			$text = ($value['nl'] ?? '');
			if (trim((string)($value['en'] ?? '')) !== '') {
				$text = $value['en'];
			}

			$value = $text;
		}

		if (is_scalar($value) === false) {
			$value = '';
		}

		return trim((string)$value);
	}//end localizedText()

	/**
	 * The recipients of a notification step as the flow node reads them: user
	 * or group ids, or a `{{ field }}` placeholder.
	 *
	 * A string passes through; a `{kind: user|group, id}` record becomes its id.
	 * A record that derives people from the object's access list (`object-acl`)
	 * has no flow equivalent, so the step is refused at compile time rather than
	 * published to fail at run time.
	 *
	 * @param mixed $recipients The action's recipients.
	 *
	 * @return list<string>
	 *
	 * @throws UnsupportedAutomationCombinationException When nobody is named a flow can reach.
	 */
	private static function notificationRecipients(mixed $recipients): array {
		$entries = [$recipients];
		if (is_array($recipients) === true) {
			$entries = $recipients;
		}

		$ids = array_filter(
			array_map(static fn (mixed $entry): ?string => self::recipientId(entry: $entry), $entries),
			static fn (?string $id): bool => $id !== null
		);
		if ($ids === []) {
			throw new UnsupportedAutomationCombinationException(
				message: 'A notification step in a flow needs users or groups to tell; "the people who can manage the record" cannot be reached from a flow yet.'
			);
		}

		return array_values(array_unique($ids));
	}//end notificationRecipients()

	/**
	 * The user or group id one recipient entry names, null when it names none.
	 *
	 * @param mixed $entry A plain id, or a `{kind: user|group, id}` entry.
	 *
	 * @return string|null The trimmed id.
	 */
	private static function recipientId(mixed $entry): ?string {
		$id = self::kindedId(entry: $entry);
		if (is_string($id) === true && trim($id) !== '') {
			return trim($id);
		}

		return null;
	}//end recipientId()

	/**
	 * The id inside a `{kind: user|group, id}` entry; any other entry as it is.
	 *
	 * @param mixed $entry A plain id, or a `{kind, id}` entry.
	 *
	 * @return mixed
	 */
	private static function kindedId(mixed $entry): mixed {
		if (is_array($entry) === true && in_array(($entry['kind'] ?? ''), ['user', 'group'], true) === true) {
			return ($entry['id'] ?? '');
		}

		return $entry;
	}//end recipientId()

	/**
	 * The `openregister.object-write` config of a record step, limited to the
	 * app version's schemas (D4). An update names the fields that find the
	 * record to change; without them it is refused rather than guessed. A
	 * step that writes no field is refused too: OpenRegister's node refuses
	 * an object-write with nothing to write, so it could never publish.
	 *
	 * @param array<string, mixed> $action   The action.
	 * @param string               $register The register.
	 * @param array<int, string>   $schemas  The app's schemas.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws UnsupportedAutomationCombinationException For a foreign schema, an unknown operation, no field to write or an update without a match.
	 *
	 * @spec openspec/changes/archive/2026-11-24-logic-automation-actions-that-run/specs/automation-designer/spec.md#requirement-automations-compile-deterministically-to-declarative-primitives-or-one-openregister-flow-req-bqar-001
	 */
	public static function recordConfig(array $action, string $register, array $schemas): array {
		$config = [
			'register' => $register,
			'schema' => self::recordSchema(action: $action, schemas: $schemas),
			'operation' => self::recordOperation(action: $action),
			'fields' => self::templated(mapping: (array)($action['fieldMapping'] ?? [])),
		];
		if ($config['fields'] === []) {
			throw self::noFieldsRefusal(schema: $config['schema']);
		}

		if ($config['operation'] === 'update') {
			$config['match'] = self::recordMatch(action: $action);
		}

		return $config;
	}//end recordConfig()

	/**
	 * The refusal of a record step that writes no field.
	 *
	 * @param string $schema The schema the step writes to.
	 *
	 * @return UnsupportedAutomationCombinationException
	 */
	private static function noFieldsRefusal(string $schema): UnsupportedAutomationCombinationException {
		return new UnsupportedAutomationCombinationException(
			message: 'A record step needs at least one field to write; map a value onto a field of "' . $schema . '".'
		);
	}//end noFieldsRefusal()

	/**
	 * The schema a record step writes to, when it is one of the app's.
	 *
	 * @param array<string, mixed> $action  The action.
	 * @param array<int, string>   $schemas The app's schemas.
	 *
	 * @return string
	 *
	 * @throws UnsupportedAutomationCombinationException For a foreign schema.
	 */
	private static function recordSchema(array $action, array $schemas): string {
		$schema = (string)($action['schema'] ?? '');
		if (in_array($schema, $schemas, true) === false) {
			throw new UnsupportedAutomationCombinationException(
				message: 'The record step writes to "' . $schema . '", which is not a schema of this app.'
			);
		}

		return $schema;
	}//end recordSchema()

	/**
	 * The operation of a record step: create (the default) or update.
	 *
	 * @param array<string, mixed> $action The action.
	 *
	 * @return string
	 *
	 * @throws UnsupportedAutomationCombinationException For an unknown operation.
	 */
	private static function recordOperation(array $action): string {
		$operation = (string)($action['operation'] ?? 'create');
		if (in_array($operation, ['create', 'update'], true) === false) {
			throw new UnsupportedAutomationCombinationException(message: 'A record step can create or update a record, not "' . $operation . '".');
		}

		return $operation;
	}//end recordOperation()

	/**
	 * The templated fields that find the record an update step changes.
	 *
	 * @param array<string, mixed> $action The action.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws UnsupportedAutomationCombinationException For an update without a match.
	 */
	private static function recordMatch(array $action): array {
		$match = (array)($action['match'] ?? []);
		if ($match === []) {
			throw new UnsupportedAutomationCombinationException(message: 'An update step must say which record it changes.');
		}

		return self::templated(mapping: $match);
	}//end recordMatch()

	/**
	 * The `openconnector.source-call` config of a webhook step (D5).
	 *
	 * @param array<string, mixed> $action The action.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws UnsupportedAutomationCombinationException For a webhook without a source.
	 *
	 * @spec openspec/changes/archive/2026-11-24-logic-automation-actions-that-run/specs/automation-designer/spec.md#requirement-automations-compile-deterministically-to-declarative-primitives-or-one-openregister-flow-req-bqar-001
	 */
	public static function sourceCallConfig(array $action): array {
		$source = trim((string)($action['source'] ?? ''));
		if ($source === '') {
			throw new UnsupportedAutomationCombinationException(message: AutomationFlowBuilder::BARE_URL_REFUSAL);
		}

		return [
			'source' => $source,
			'endpoint' => (string)($action['path'] ?? '/'),
			'method' => 'POST',
			'body' => (array)($action['payloadTemplate'] ?? []),
		];
	}//end sourceCallConfig()

	/**
	 * A field mapping with `{{field}}` read from the triggering record. An
	 * object-write step resolves each placeholder against the item's record
	 * itself (OpenRegister docs/features/flows.md: `{{ title }}` reads the
	 * item's `title`), so a placeholder keeps its field name; a `json.` prefix
	 * (the earlier D4 reading) is dropped, because it would look for a `json`
	 * field inside the record and never resolve. `{{uuid}}` names the record's
	 * own identifier and compiles to {@see AutomationFlowBuilder::RECORD_ID}. Values without a
	 * placeholder stay as they are.
	 *
	 * @param array<string, mixed> $mapping The mapping.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/archive/2026-11-24-logic-automation-actions-that-run/specs/automation-designer/spec.md#requirement-automations-compile-deterministically-to-declarative-primitives-or-one-openregister-flow-req-bqar-001
	 */
	private static function templated(array $mapping): array {
		$out = [];
		foreach ($mapping as $field => $value) {
			if (is_string($value) === true) {
				$value = preg_replace('/\{\{\s*(?:json\.)?uuid\s*\}\}/', AutomationFlowBuilder::RECORD_ID, $value);
				$value = preg_replace('/\{\{\s*(?:json\.)?([A-Za-z0-9_.@-]+)\s*\}\}/', '{{$1}}', $value);
			}

			$out[(string)$field] = $value;
		}

		ksort($out);

		return $out;
	}//end templated()
}//end class
