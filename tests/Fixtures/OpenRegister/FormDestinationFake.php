<?php

/**
 * A stand-in for OpenRegister main's FormDestination, loaded only inside a
 * separate test process so the rest of the suite keeps the older validator
 * signature.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Fixtures
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Service\Form;

/**
 * The destination a form writes to: the schema and the audience.
 */
final class FormDestination {

	/**
	 * Carry the schema and the audience.
	 *
	 * @param object      $schema   The destination schema.
	 * @param string|null $audience `public`, `authenticated`, or null for an internal form.
	 */
	public function __construct(
		public readonly object $schema,
		public readonly ?string $audience = null,
	) {
	}
}
