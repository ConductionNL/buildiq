<?php

/**
 * Unit tests for ActionStepConfig.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * The step configuration one automation action compiles to: the notification
 * with its recipients and text, the record step limited to the app's schemas
 * and the webhook through a named source.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service\Automation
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

namespace OCA\Buildiq\Tests\Unit\Service\Automation;

use OCA\Buildiq\Exception\UnsupportedAutomationShapeException;
use OCA\Buildiq\Service\Automation\ActionStepConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the three step configurations an automation action compiles to.
 */
class ActionStepConfigTest extends TestCase {

	/**
	 * A notification takes the English subject over the Dutch one and falls back to the subject for the message.
	 *
	 * @return void
	 */
	public function testANotificationPrefersEnglishTextAndUsesTheSubjectWhenThereIsNoMessage(): void {
		$config = ActionStepConfig::notificationConfig(
			action: ['subject' => ['nl' => 'Nieuw', 'en' => ' New '], 'recipients' => ['alice']]
		);

		self::assertSame(['recipients' => ['alice'], 'title' => 'New', 'message' => 'New'], $config);
	}//end testANotificationPrefersEnglishTextAndUsesTheSubjectWhenThereIsNoMessage()

	/**
	 * With no English text the Dutch text is used, and a message of its own is kept.
	 *
	 * @return void
	 */
	public function testANotificationFallsBackToDutchAndKeepsItsOwnMessage(): void {
		$config = ActionStepConfig::notificationConfig(
			action: ['subject' => ['nl' => 'Nieuw', 'en' => ''], 'message' => 'Open the record', 'recipients' => ['alice']]
		);

		self::assertSame('Nieuw', $config['title']);
		self::assertSame('Open the record', $config['message']);
	}//end testANotificationFallsBackToDutchAndKeepsItsOwnMessage()

	/**
	 * Recipients may be kinded entries or bare ids; blanks and duplicates are dropped.
	 *
	 * @return void
	 */
	public function testNotificationRecipientsAreFlattenedTrimmedAndDeduplicated(): void {
		$config = ActionStepConfig::notificationConfig(
			action: [
				'subject' => 'Hi',
				'recipients' => [
					['kind' => 'user', 'id' => 'alice'],
					['kind' => 'group', 'id' => 'staff'],
					' alice ',
					'',
					['kind' => 'owner'],
				],
			]
		);

		self::assertSame(['alice', 'staff'], $config['recipients']);
	}//end testNotificationRecipientsAreFlattenedTrimmedAndDeduplicated()

	/**
	 * A single bare recipient is accepted as well as a list.
	 *
	 * @return void
	 */
	public function testASingleRecipientStringIsAccepted(): void {
		$config = ActionStepConfig::notificationConfig(action: ['subject' => 'Hi', 'recipients' => 'bob']);

		self::assertSame(['bob'], $config['recipients']);
	}//end testASingleRecipientStringIsAccepted()

	/**
	 * A notification nobody can be told about is refused.
	 *
	 * @return void
	 */
	public function testANotificationWithoutReachableRecipientsIsRefused(): void {
		$this->expectException(UnsupportedAutomationShapeException::class);
		$this->expectExceptionMessage('needs users or groups to tell');

		ActionStepConfig::notificationConfig(action: ['subject' => 'Hi', 'recipients' => [['kind' => 'owner']]]);
	}//end testANotificationWithoutReachableRecipientsIsRefused()

	/**
	 * A create step writes the mapped fields, in sorted order, with the record id and field templates normalised.
	 *
	 * @return void
	 */
	public function testACreateStepNormalisesTemplatesAndSortsFields(): void {
		$config = ActionStepConfig::recordConfig(
			action: [
				'schema' => 'task',
				'fieldMapping' => ['title' => '{{ json.name }}', 'parent' => '{{ uuid }}', 'done' => false],
			],
			register: 'projects',
			schemas: ['task', 'project']
		);

		self::assertSame(
			[
				'register' => 'projects',
				'schema' => 'task',
				'operation' => 'create',
				'fields' => ['done' => false, 'parent' => '{{id}}', 'title' => '{{name}}'],
			],
			$config
		);
	}//end testACreateStepNormalisesTemplatesAndSortsFields()

	/**
	 * An update step carries the match that says which record it changes.
	 *
	 * @return void
	 */
	public function testAnUpdateStepCarriesItsMatch(): void {
		$config = ActionStepConfig::recordConfig(
			action: ['schema' => 'task', 'operation' => 'update', 'fieldMapping' => ['done' => true], 'match' => ['id' => '{{ json.taskId }}']],
			register: 'projects',
			schemas: ['task']
		);

		self::assertSame('update', $config['operation']);
		self::assertSame(['id' => '{{taskId}}'], $config['match']);
	}//end testAnUpdateStepCarriesItsMatch()

	/**
	 * Every way a record step can be wrong is refused with its own message.
	 *
	 * @param array<string, mixed> $action  The action.
	 * @param string               $message A fragment of the refusal.
	 *
	 * @return void
	 */
	#[DataProvider('refusedRecordActions')]
	public function testARecordStepThatCannotBeCompiledIsRefused(array $action, string $message): void {
		$this->expectException(UnsupportedAutomationShapeException::class);
		$this->expectExceptionMessage($message);

		ActionStepConfig::recordConfig(action: $action, register: 'projects', schemas: ['task']);
	}//end testARecordStepThatCannotBeCompiledIsRefused()

	/**
	 * The record actions that are refused.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: string}>
	 */
	public static function refusedRecordActions(): array {
		return [
			'a schema of another app' => [['schema' => 'invoice', 'fieldMapping' => ['a' => 'b']], 'not a schema of this app'],
			'an unknown operation'    => [['schema' => 'task', 'operation' => 'delete', 'fieldMapping' => ['a' => 'b']], 'not "delete"'],
			'no fields to write'      => [['schema' => 'task'], 'needs at least one field'],
			'an update without match' => [['schema' => 'task', 'operation' => 'update', 'fieldMapping' => ['a' => 'b']], 'must say which record'],
		];
	}//end refusedRecordActions()

	/**
	 * A webhook step posts to the named source with its path and payload.
	 *
	 * @return void
	 */
	public function testASourceCallPostsThePayloadToTheSource(): void {
		$config = ActionStepConfig::sourceCallConfig(
			action: ['source' => ' crm ', 'path' => '/hooks/new', 'payloadTemplate' => ['id' => '{{id}}']]
		);

		self::assertSame(
			['source' => 'crm', 'endpoint' => '/hooks/new', 'method' => 'POST', 'body' => ['id' => '{{id}}']],
			$config
		);
		self::assertSame('/', ActionStepConfig::sourceCallConfig(action: ['source' => 'crm'])['endpoint']);
	}//end testASourceCallPostsThePayloadToTheSource()

	/**
	 * A webhook without a source (a bare URL) is refused.
	 *
	 * @return void
	 */
	public function testASourceCallWithoutASourceIsRefused(): void {
		$this->expectException(UnsupportedAutomationShapeException::class);
		$this->expectExceptionMessage('Pick a source for this webhook.');

		ActionStepConfig::sourceCallConfig(action: ['source' => '  ', 'path' => '/x']);
	}//end testASourceCallWithoutASourceIsRefused()
}//end class
