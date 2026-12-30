<?php

/**
 * Buildiq VersionBranch
 *
 * The ApplicationVersion a new version branches from, and the new version.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Kernel\Values
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/automation-designer/spec.md#req-autd-009
 */

declare(strict_types=1);

namespace OCA\Buildiq\Kernel\Values;

/**
 * A source version and the version branched from it.
 *
 * @spec openspec/specs/automation-designer/spec.md#req-autd-009
 */
final class VersionBranch {
	/**
	 * Constructor.
	 *
	 * @param string $sourceVersionUuid The ApplicationVersion being branched from.
	 * @param string $newVersionUuid    The freshly-created ApplicationVersion's uuid.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-009
	 */
	public function __construct(
		public readonly string $sourceVersionUuid,
		public readonly string $newVersionUuid,
	) {
	}//end __construct()

	/**
	 * Whether both versions are named and differ, so there is something to copy onto.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-009
	 */
	public function isBranch(): bool {
		return $this->sourceVersionUuid !== '' && $this->newVersionUuid !== '' && $this->sourceVersionUuid !== $this->newVersionUuid;
	}//end isBranch()
}//end class
