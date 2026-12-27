<?php

/**
 * Release Request
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * How a release was asked for: who released the app version, the notes they
 * gave and an owner's "release anyway". The release stamps the first two on
 * the version with the release time, so the version history can show them
 * (openbuild-runtime REQ-OBR-008a); the override goes to the test gate.
 *
 * @category Support
 * @package  OCA\Buildiq\Support
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/openbuild-runtime/spec.md#requirement-versionhistoryvue-lists-snapshots-for-an-application
 */

declare(strict_types=1);

namespace OCA\Buildiq\Support;

use DateTimeImmutable;
use DateTimeZone;

/**
 * A release as the caller asked for it.
 */
final class ReleaseRequest {

	/**
	 * Longest release notes stored on a version; matches the schema's maxLength.
	 */
	public const NOTES_MAX_LENGTH = 2000;

	/**
	 * Constructor.
	 *
	 * @param string|null          $publishedBy The releasing user's id.
	 * @param string|null          $notes       Release notes.
	 * @param ReleaseOverride|null $override    An owner's "release anyway", when asked for.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/openbuild-runtime/spec.md#requirement-versionhistoryvue-lists-snapshots-for-an-application
	 */
	public function __construct(
		public readonly ?string $publishedBy = null,
		public readonly ?string $notes = null,
		public readonly ?ReleaseOverride $override = null,
	) {
	}//end __construct()

	/**
	 * The version with publishedAt (now, UTC) and, when given, publishedBy and
	 * trimmed notes capped at NOTES_MAX_LENGTH. Empty values are left out.
	 *
	 * @param array<string, mixed> $versionData The version being published.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/specs/openbuild-runtime/spec.md#requirement-versionhistoryvue-lists-snapshots-for-an-application
	 */
	public function applyTo(array $versionData): array {
		$versionData['publishedAt'] = (new DateTimeImmutable(timezone: new DateTimeZone(timezone: 'UTC')))->format(format: 'Y-m-d\TH:i:s\Z');

		$publishedBy = trim(string: (string)$this->publishedBy);
		if ($publishedBy !== '') {
			$versionData['publishedBy'] = $publishedBy;
		}

		$notes = trim(string: (string)$this->notes);
		if ($notes !== '') {
			$versionData['notes'] = mb_substr(string: $notes, start: 0, length: self::NOTES_MAX_LENGTH);
		}

		return $versionData;
	}//end applyTo()
}//end class
