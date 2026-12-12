<?php

/**
 * Contract of FormJourneyAuthor
 *
 * The public surface of FormJourneyAuthor that other components call, so they depend
 * on this contract instead of the implementation.
 *
 * @category  Kernel
 * @package   OCA\Buildiq\Kernel\Contracts
 * @author    Conduction b.v. <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @version   GIT: <git_id>
 * @link      https://github.com/ConductionNL/buildiq
 *
 * @spec openspec/changes/archive/2026-11-29-form-journey-for-a-bound-form/specs/journey-designer/spec.md#requirement-a-registration-form-can-be-authored-as-a-runnable-journey-req-bqfj-001
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Kernel\Contracts;

use OutOfBoundsException;
use RuntimeException;

/**
 * Contract of FormJourneyAuthor.
 *
 * @category Kernel
 * @package  OCA\Buildiq\Kernel\Contracts
 * @author   Conduction b.v. <info@conduction.nl>
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link     https://github.com/ConductionNL/buildiq
 *
 * @spec exclude Structural contract, no functional requirement.
 */
interface FormJourneyAuthorInterface {

	/**
	 * Author, or author again, the one-step journey of a registration form.
	 *
	 * @param string               $formId      The registration form's uuid.
	 * @param array<string, mixed> $destination Optional `{register, schema, fields: {field: property}, fixed: {property: value}}`.
	 *
	 * @return array{journeyRef: string|null, journey: array<string, mixed>, findings: array<int, array<string, mixed>>}
	 *         The stored journey, or the findings that kept it from being stored.
	 *
	 * @throws OutOfBoundsException When no registration form has that id.
	 * @throws RuntimeException     When OpenRegister refuses the write.
	 *
	 * @spec openspec/changes/archive/2026-11-29-form-journey-for-a-bound-form/specs/journey-designer/spec.md#requirement-a-registration-form-can-be-authored-as-a-runnable-journey-req-bqfj-001
	 */
	public function author(string $formId, array $destination = []): array;
}//end interface
