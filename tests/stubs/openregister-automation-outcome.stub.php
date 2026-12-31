<?php

/**
 * Stubs for OpenRegister's automation outcome records
 * (a-consuming-app-reads-what-a-notification-and-a-lifecycle-action-did).
 *
 * Mirrors the shapes of openregister/lib/Db/AutomationRecord.php,
 * lib/Db/AutomationRecordFilter.php, lib/Service/AutomationRecordService.php
 * and lib/Service/AutomationOutcome.php that buildiq's outcome reader calls,
 * so it can be analysed and unit-tested against an OpenRegister that predates
 * them. Every declaration is guarded with an autoloading class_exists(), so
 * the real classes answer first whenever they are on the autoload path.
 *
 * @category Stub
 * @package  OCA\Buildiq\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Db {

	if (class_exists(AutomationRecord::class) === false) {
		/**
		 * Stub AutomationRecord: one notification run or lifecycle action run.
		 *
		 * The stub carries the outcome shape it answers as, so a test states
		 * what OpenRegister would have answered.
		 */
		class AutomationRecord {

			/**
			 * @param array<string, mixed> $outcome The outcome shape this record answers as.
			 */
			public function __construct(
				public readonly array $outcome = [],
			) {
			}
		}
	}

	if (class_exists(AutomationRecordScope::class) === false) {
		/**
		 * Stub AutomationRecordScope: which automation, schema or object.
		 */
		final class AutomationRecordScope {

			/**
			 * @param string $kind      The record kind, or ''.
			 * @param string $keyPrefix The automation key prefix, or ''.
			 * @param string $schema    The schema id, or ''.
			 * @param string $object    The object uuid, or ''.
			 */
			public function __construct(
				public readonly string $kind = '',
				public readonly string $keyPrefix = '',
				public readonly string $schema = '',
				public readonly string $object = '',
			) {
			}
		}
	}

	if (class_exists(AutomationRecordPage::class) === false) {
		/**
		 * Stub AutomationRecordPage: which page of records.
		 */
		final class AutomationRecordPage {

			/**
			 * @param int $limit  Page size.
			 * @param int $offset Page start.
			 */
			public function __construct(
				public readonly int $limit = 50,
				public readonly int $offset = 0,
			) {
			}
		}
	}

	if (class_exists(AutomationRecordFilter::class) === false) {
		/**
		 * Stub AutomationRecordFilter: which records to read, built from a scope and a page
		 * as OpenRegister's own filter is.
		 */
		final class AutomationRecordFilter {

			public readonly string $kind;

			public readonly string $keyPrefix;

			public readonly int $limit;

			public readonly int $offset;

			/**
			 * @param AutomationRecordScope $scope Which records.
			 * @param AutomationRecordPage  $page  Which page.
			 */
			public function __construct(
				AutomationRecordScope $scope = new AutomationRecordScope(),
				AutomationRecordPage $page = new AutomationRecordPage(),
			) {
				$this->kind      = $scope->kind;
				$this->keyPrefix = $scope->keyPrefix;
				$this->limit     = $page->limit;
				$this->offset    = $page->offset;
			}
		}
	}
}

namespace OCA\OpenRegister\Service {

	use OCA\OpenRegister\Db\AutomationRecord;
	use OCA\OpenRegister\Db\AutomationRecordFilter;

	if (class_exists(AutomationRecordService::class) === false) {
		/**
		 * Stub AutomationRecordService: reads records under the current user.
		 */
		class AutomationRecordService {

			/**
			 * The records the filter matches, newest first.
			 *
			 * @param AutomationRecordFilter $filter The filter.
			 *
			 * @return list<AutomationRecord>
			 */
			public function find(AutomationRecordFilter $filter): array {
				unset($filter);
				return [];
			}
		}
	}

	if (class_exists(AutomationOutcome::class) === false) {
		/**
		 * Stub AutomationOutcome: one record in the outcome shape.
		 */
		final class AutomationOutcome {

			/**
			 * The record as `{kind, key, at, subject, outcome, reason, recipients?}`.
			 *
			 * @param AutomationRecord $record The record.
			 *
			 * @return array<string, mixed>
			 */
			public static function fromRecord(AutomationRecord $record): array {
				return $record->outcome;
			}
		}
	}
}
