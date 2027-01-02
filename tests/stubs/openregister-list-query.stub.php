<?php

/**
 * Analysis stub for OpenRegister's ListQuery, the page of a listing.
 *
 * @license EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Kernel\Contracts;

/**
 * The limit and offset of one page of a listing.
 */
final class ListQuery {

	/**
	 * Build a page.
	 *
	 * @param int      $limit  Maximum rows.
	 * @param int|null $offset Rows to skip.
	 */
	public function __construct(
		public readonly int $limit=20,
		public readonly ?int $offset=null,
	) {
	}//end __construct()
}//end class
