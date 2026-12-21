<?php

/**
 * AppTemplate OpenRegister App Import
 *
 * Hands a register definition to OpenRegister's importer through the import
 * value object (importApp(AppImport)) when the installed OpenRegister has it,
 * and through the older importFromApp(..., force) call when it does not.
 *
 * @category Service
 * @package  OCA\AppTemplate\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\AppTemplate\Service;

use OCA\OpenRegister\Kernel\Contracts\Value\AppImport;

/**
 * Calls OpenRegister's app import with the API the installed version offers.
 *
 * @spec exclude Scaffold copy for generated apps; each generated app owns its specs.
 */
final class OpenRegisterAppImport {

	/**
	 * Import one app configuration into OpenRegister.
	 *
	 * @param object                                                               $importer OpenRegister's ConfigurationService.
	 * @param array{appId: string, data: array, version: string, force: bool} $import   The import, named as AppImport names it.
	 *
	 * @return array The importer's result, or an empty array when it answered nothing.
	 *
	 * @spec exclude Scaffold copy for generated apps; each generated app owns its specs.
	 */
	public function run(object $importer, array $import): array {
		if (class_exists(AppImport::class) === false || method_exists($importer, 'importApp') === false) {
			return self::asArray(result: $importer->importFromApp(...$import));
		}

		return self::asArray(result: $importer->importApp(import: new AppImport(...$import)));
	}//end run()

	/**
	 * The importer's answer as an array; a test double or an older importer may answer nothing.
	 *
	 * @param mixed $result What the importer answered.
	 *
	 * @return array The answer, or an empty array.
	 */
	private static function asArray(mixed $result): array {
		if (is_array($result) === true) {
			return $result;
		}

		return [];
	}//end asArray()
}//end class
