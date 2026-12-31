<?php

/**
 * Unit tests for ErrorEnvelope.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Support
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Support;

use OCA\Buildiq\Support\ErrorEnvelope;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The envelope carries the code and status, and the detail only when one is given.
 */
#[CoversClass(ErrorEnvelope::class)]
final class ErrorEnvelopeTest extends TestCase {

	/**
	 * Without a detail the body holds only the error code.
	 *
	 * @return void
	 */
	public function testWithoutDetailTheBodyHoldsOnlyTheCode(): void {
		$response = (new ErrorEnvelope(code: 'unauthenticated', status: 401))->toResponse();

		self::assertSame(401, $response->getStatus());
		self::assertSame(['error' => 'unauthenticated'], $response->getData());
	}//end testWithoutDetailTheBodyHoldsOnlyTheCode()

	/**
	 * A detail is added to the body.
	 *
	 * @return void
	 */
	public function testADetailIsAddedToTheBody(): void {
		$response = (new ErrorEnvelope(code: 'not_found', status: 404, detail: 'Automation u not found'))->toResponse();

		self::assertSame(404, $response->getStatus());
		self::assertSame(['error' => 'not_found', 'detail' => 'Automation u not found'], $response->getData());
	}//end testADetailIsAddedToTheBody()
}//end class
