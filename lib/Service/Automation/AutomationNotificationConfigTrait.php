<?php

/**
 * Automation Notification Config Trait
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * The `openregister.send-notification` node config of an automation's
 * notification step, split out of the flow builder to keep that class below
 * the complexity threshold. Pure: no I/O.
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
 * Shapes the config of a notification step for a flow (a trait, so the flow builder takes no extra class coupling).
 *
 * @spec openspec/changes/archive/2026-11-24-logic-automation-actions-that-run/specs/automation-designer/spec.md#requirement-automations-compile-deterministically-to-declarative-primitives-or-one-openregister-flow-req-bqar-001
 */
trait AutomationNotificationConfigTrait {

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
	 */
	private static function notificationConfig(array $action): array {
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
		$ids = [];
		$entries = [$recipients];
		if (is_array($recipients) === true) {
			$entries = $recipients;
		}

		foreach ($entries as $entry) {
			if (is_array($entry) === true && in_array(($entry['kind'] ?? ''), ['user', 'group'], true) === true) {
				$entry = ($entry['id'] ?? '');
			}

			if (is_string($entry) === true && trim($entry) !== '') {
				$ids[] = trim($entry);
			}
		}

		if ($ids === []) {
			throw new UnsupportedAutomationCombinationException(
				message: 'A notification step in a flow needs users or groups to tell; "the people who can manage the record" cannot be reached from a flow yet.'
			);
		}

		return array_values(array_unique($ids));
	}//end notificationRecipients()
}//end class
