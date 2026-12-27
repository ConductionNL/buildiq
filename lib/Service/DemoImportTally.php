<?php

/**
 * Demo Import Tally
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * Counts what an OpenRegister demo import landed against what the descriptor
 * declared, and refuses an import that landed nothing. Pure. Split out of
 * DemoDataService, which runs the import and logs the tally.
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
 * @spec openspec/changes/archive/2026-11-28-openbuild-first-time-setup/specs/openbuild-first-time-setup/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use RuntimeException;

/**
 * Counts what a demo import landed against what the descriptor declared.
 *
 * @spec openspec/changes/archive/2026-11-28-openbuild-first-time-setup/specs/openbuild-first-time-setup/spec.md
 */
final class DemoImportTally {
	/**
	 * What the importer landed, against what the file declared.
	 *
	 * `objects` lists what the importer wrote; newer OpenRegister versions
	 * also count what they deliberately left alone (`unchanged`, an object
	 * already present and identical), which is landed data too: a re-run
	 * of the demo import must not read as a failure.
	 *
	 * @param array<string, mixed> $result   The importer's result.
	 * @param int                  $declared The object count the file declares.
	 *
	 * @return array{objects: int, declared: int, skipped: int, registers: int, schemas: int}
	 *
	 * @throws RuntimeException When the file declares objects and none landed.
	 *
	 * @spec openspec/changes/archive/2026-11-28-openbuild-first-time-setup/specs/openbuild-first-time-setup/spec.md
	 */
	public static function tallyOf(array $result, int $declared): array {
		$landed = self::landedIn(result: $result);
		$skipped = (int)($result['skipped']['objects'] ?? 0);
		if ($declared > 0 && $landed === 0) {
			throw self::noneLanded(declared: $declared, skipped: $skipped);
		}

		return [
			'objects'   => $landed,
			'declared'  => $declared,
			'skipped'   => $skipped,
			'registers' => count((array)($result['registers'] ?? [])),
			'schemas'   => count((array)($result['schemas'] ?? [])),
		];
	}//end tallyOf()

	/**
	 * The objects the importer wrote plus those it found already present.
	 *
	 * @param array<string, mixed> $result The importer's result.
	 *
	 * @return int
	 */
	private static function landedIn(array $result): int {
		return (count((array)($result['objects'] ?? [])) + (int)($result['unchanged']['objects'] ?? 0));
	}//end landedIn()

	/**
	 * The refusal of an import that landed nothing it declared.
	 *
	 * @param int $declared The object count the file declares.
	 * @param int $skipped  How many the importer skipped.
	 *
	 * @return RuntimeException
	 */
	private static function noneLanded(int $declared, int $skipped): RuntimeException {
		return new RuntimeException(
			'The demo dataset declares ' . $declared . ' object(s) but OpenRegister imported none of them'
			. ' (' . $skipped . ' skipped — their schema could not be resolved; see the Nextcloud log).'
		);
	}//end noneLanded()
}//end class
