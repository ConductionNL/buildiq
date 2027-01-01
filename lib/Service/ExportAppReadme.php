<?php

/**
 * Buildiq ExportAppReadme
 *
 * Writes the README text of an exported archive: what the app is, what the
 * archive holds and how to use it.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-24-lifecycle-import-app-and-cli/specs/app-package-import/spec.md#requirement-a-maker-imports-an-exported-archive-as-a-new-app-req-bqic-001
 *
 * @SPDX-License-Identifier: EUPL-1.2
 * @SPDX-FileCopyrightText:  2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

/**
 * The README text of an exported archive.
 *
 * @spec openspec/changes/archive/2026-11-24-lifecycle-import-app-and-cli/specs/app-package-import/spec.md#requirement-a-maker-imports-an-exported-archive-as-a-new-app-req-bqic-001
 */
class ExportAppReadme {
	/**
	 * The README for an archive.
	 *
	 * @param array<string,mixed>                                                    $application The exported application.
	 * @param array{semver: string, pages: int, menu: int, schemas: int, records: int} $summary     The version and what was written.
	 *
	 * @return string The README's Markdown.
	 *
	 * @spec openspec/changes/archive/2026-11-24-lifecycle-import-app-and-cli/specs/app-package-import/spec.md#requirement-a-maker-imports-an-exported-archive-as-a-new-app-req-bqic-001
	 */
	public function text(array $application, array $summary): string {
		$lines = array_merge(
			$this->intro(application: $application, semver: $summary['semver']),
			$this->contents(summary: $summary),
			$this->usage()
		);

		return implode("\n", $lines);
	}//end text()

	/**
	 * The README's title, description and source version.
	 *
	 * @param array<string,mixed> $application The exported application.
	 * @param string $semver The exported version.
	 *
	 * @return array<int,string>
	 */
	private function intro(array $application, string $semver): array {
		$name = (string)($application['name'] ?? ($application['slug'] ?? 'Buildiq app'));
		$description = trim((string)($application['description'] ?? ''));

		$lines = ['# ' . $name, ''];
		if ($description !== '') {
			$lines[] = $description;
			$lines[] = '';
		}

		$lines[] = 'Exported from Buildiq, version ' . $semver . '.';
		$lines[] = '';
		return $lines;
	}//end intro()

	/**
	 * The README section listing what the archive holds.
	 *
	 * @param array{pages: int, menu: int, schemas: int, records: int} $summary What was written.
	 *
	 * @return array<int,string>
	 */
	private function contents(array $summary): array {
		return [
			'## What is in this archive',
			'',
			'- `manifest.json`: the app\'s ' . $summary['pages'] . ' pages and ' . $summary['menu'] . ' menu items.',
			'- `schemas/`: ' . $summary['schemas'] . ' schemas, one file each.',
			$this->recordLine(records: $summary['records']),
			'- `openbuild-app.json`: the app\'s Buildiq descriptor.',
			'- Everything else is a standalone Nextcloud app. `src/manifest.json` and'
				. ' `lib/Settings/*_register.json` hold the same pages, schemas and records.',
			'',
		];
	}//end contents()

	/**
	 * The README line about the archive's records.
	 *
	 * @param int $records How many records were written.
	 *
	 * @return string
	 */
	private function recordLine(int $records): string {
		if ($records === 0) {
			return '- No records. Export again with seed data switched on to include them.';
		}

		return '- `data/`: ' . $records . ' records, one JSON line per record.';
	}//end recordLine()

	/**
	 * The README section on how to use the archive.
	 *
	 * The import line uses the Applications page's button label and names the occ command, so it matches what exists.
	 *
	 * @return array<int,string>
	 *
	 * @spec openspec/changes/archive/2026-11-24-lifecycle-import-app-and-cli/specs/app-package-import/spec.md#requirement-a-maker-imports-an-exported-archive-as-a-new-app-req-bqic-001
	 */
	private function usage(): array {
		return [
			'## Use it',
			'',
			'- As its own app: run `composer install`, `npm ci` and `npm run build`, then enable it.'
				. ' It needs OpenRegister.',
			'- In another buildiq: on the Applications page choose "Import app" and pick this archive, or run'
				. ' `occ buildiq:app:import <archive> --owner=<uid>`. Add `--records` (or tick "Import records") to bring'
				. ' the records along.',
			'',
		];
	}//end usage()
}//end class
