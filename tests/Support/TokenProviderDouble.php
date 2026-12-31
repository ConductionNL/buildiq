<?php

/**
 * A provider that issues and invalidates tokens, for the document generation tests.
 *
 * PHPUnit 13 cannot add methods to a mock, so the two methods the service looks for
 * are declared here and the tests configure them.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Support
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Support;

class TokenProviderDouble {

	/**
	 * Issue a token.
	 *
	 * @return string|null
	 */
	public function generateToken(): ?string {
		return null;
	}//end generateToken()

	/**
	 * Invalidate a token.
	 *
	 * @return mixed
	 */
	public function invalidateToken(): mixed {
		return null;
	}//end invalidateToken()

}//end class
