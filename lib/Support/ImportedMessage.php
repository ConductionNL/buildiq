<?php

/**
 * ImportedMessage: words the outcome of a demo data import.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Support
 * @package  OCA\Buildiq\Support
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/first-time-setup/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Support;

/**
 * Pure wording of a finished import: the landed and declared counts, and the skipped ones.
 *
 * @spec openspec/specs/first-time-setup/spec.md
 */
final class ImportedMessage {

	/**
	 * The message of a finished import.
	 *
	 * @param array<string, mixed> $imported The import counts.
	 *
	 * @return string
	 */
	public static function words(array $imported): string {
		$declared = (int)($imported['declared'] ?? $imported['objects']);
		$skipped = (int)($imported['skipped'] ?? 0);
		$message = sprintf('Imported %d of %d demo object(s).', $imported['objects'], $declared);
		if ($skipped > 0) {
			$message .= sprintf(
				' %d skipped: their schema is not installed on this instance.',
				$skipped
			);
		}

		return $message;
	}//end words()
}//end class
