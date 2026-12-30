<?php

/**
 * VersionBranch: a source ApplicationVersion and the version branched from it.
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
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Support;

/**
 * The pair of version uuids a branch copies between.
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
	 * Whether there is something to copy: both uuids set and different.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-009
	 */
	public function isCopyable(): bool {
		return $this->sourceVersionUuid !== '' && $this->newVersionUuid !== '' && $this->sourceVersionUuid !== $this->newVersionUuid;
	}//end isCopyable()
}//end class
