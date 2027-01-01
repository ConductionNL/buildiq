<?php

/**
 * Buildiq Wizard Fixtures
 *
 * Reads the wizard's static fixture files: the default manifest and the
 * default schema set every new app version starts from.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service\Creation
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-14
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service\Creation;

use OCA\Buildiq\Exception\WizardCreationException;

/**
 * Reads and decodes the wizard's default manifest and schema fixtures.
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-14
 */
final class WizardFixtures {
	/**
	 * Read and decode one of the wizard's static fixture files
	 * (`Resources/wizard/default-<name>.json`): the default manifest (a JSON
	 * object) or the default schema set (a JSON array).
	 *
	 * @param array{name: string, shape: string} $fixture The fixture name and the JSON shape named in its error.
	 *
	 * @return array<int|string,mixed> The decoded fixture
	 *
	 * @throws WizardCreationException When the fixture cannot be found, read or decoded
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-14
	 */
	public function load(array $fixture): array {
		$name = $fixture['name'];
		$step = 'load-default-' . $name;
		$path = __DIR__ . '/../../Resources/wizard/default-' . $name . '.json';
		if (file_exists($path) === false) {
			throw new WizardCreationException(
				errorCode: 'wizard_rollback',
				failedAtStep: $step,
				message: 'Default ' . $name . ' fixture not found at ' . $path,
				rollbackStatus: 'none'
			);
		}

		$raw = file_get_contents($path);
		if ($raw === false) {
			throw new WizardCreationException(
				errorCode: 'wizard_rollback',
				failedAtStep: $step,
				message: 'Could not read default ' . $name . ' fixture.',
				rollbackStatus: 'none'
			);
		}

		$decoded = json_decode($raw, associative: true, flags: JSON_THROW_ON_ERROR);
		if (is_array($decoded) === false) {
			throw new WizardCreationException(
				errorCode: 'wizard_rollback',
				failedAtStep: $step,
				message: 'Default ' . $name . ' fixture is not a JSON ' . $fixture['shape'] . '.',
				rollbackStatus: 'none'
			);
		}

		return $decoded;
	}//end load()
}//end class
