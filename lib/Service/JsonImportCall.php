<?php

/**
 * JsonImportCall: calls OpenRegister's JSON import in the form it declares.
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\OpenRegister\Kernel\Contracts\Value\ImportRequest;
use OCA\OpenRegister\Kernel\Contracts\Value\ImportScope;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * The version-tolerant call of OpenRegister's `importFromJson()` that
 * {@see AppRecordsImporter} makes, moved out of it unchanged.
 *
 * @spec openspec/changes/archive/2026-11-24-lifecycle-import-app-and-cli/specs/app-package-import/spec.md#requirement-records-come-along-only-when-asked-req-bqic-003
 */
class JsonImportCall {
	/**
	 * Call OpenRegister's JSON import in the form the installed OpenRegister declares.
	 *
	 * OpenRegister `main` takes one ImportRequest; its `development` branch, and every
	 * release before the ImportRequest contract, takes the file, register, schema and user
	 * as named parameters. The form is read off the importer's own signature, so the same
	 * buildiq works against both instead of failing every schema with `import_failed`.
	 *
	 * @param array<string,mixed> $target The importer, register, user and schema the records go to.
	 * @param string              $path   The JSON array file.
	 *
	 * @return mixed The import's result.
	 *
	 * @spec openspec/changes/archive/2026-11-24-lifecycle-import-app-and-cli/specs/app-package-import/spec.md#requirement-records-come-along-only-when-asked-req-bqic-003
	 */
	public function run(array $target, string $path): mixed {
		if (self::takesImportRequest(importer: $target['importer']) === true) {
			return $target['importer']->importFromJson(request: self::request(target: $target, path: $path));
		}

		return $target['importer']->importFromJson(
			filePath: $path,
			register: $target['register'],
			schema: $target['schema'],
			currentUser: $target['user']
		);
	}//end run()

	/**
	 * The ImportRequest for the file and the target's register, schema and user.
	 *
	 * @param array<string,mixed> $target The register, user and schema the records go to.
	 * @param string              $path   The JSON array file.
	 *
	 * @return ImportRequest The request.
	 *
	 * @spec openspec/changes/archive/2026-11-24-lifecycle-import-app-and-cli/specs/app-package-import/spec.md#requirement-records-come-along-only-when-asked-req-bqic-003
	 */
	private static function request(array $target, string $path): ImportRequest {
		return new ImportRequest(
			filePath: $path,
			scope: new ImportScope(register: $target['register'], schema: $target['schema'], currentUser: $target['user'])
		);
	}//end request()

	/**
	 * Whether the importer's `importFromJson()` takes an ImportRequest as its first parameter.
	 *
	 * @param object $importer OpenRegister's importer.
	 *
	 * @return bool True for the ImportRequest form, false for the named-parameter form.
	 *
	 * @spec openspec/changes/archive/2026-11-24-lifecycle-import-app-and-cli/specs/app-package-import/spec.md#requirement-records-come-along-only-when-asked-req-bqic-003
	 */
	private static function takesImportRequest(object $importer): bool {
		$first = ((new ReflectionMethod($importer, 'importFromJson'))->getParameters()[0] ?? null);
		$type  = $first?->getType();

		return $type instanceof ReflectionNamedType && ltrim($type->getName(), '\\') === ImportRequest::class;
	}//end takesImportRequest()
}//end class
