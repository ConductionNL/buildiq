<?php

/**
 * Unit tests for UnsupportedAutomationShapeException.
 *
 * The exception keeps the stable error code the 422 answer carries, its
 * message and the cause it wraps.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Exception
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

namespace OCA\Buildiq\Tests\Unit\Exception;

use OCA\Buildiq\Exception\UnsupportedAutomationShapeException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The error code stays `unsupported_automation_combination` after the rename.
 */
#[CoversClass(UnsupportedAutomationShapeException::class)]
final class UnsupportedAutomationShapeExceptionTest extends TestCase {
	/**
	 * The error code is the one API clients already read.
	 *
	 * @return void
	 */
	public function testTheErrorCodeIsUnchanged(): void {
		$exception = new UnsupportedAutomationShapeException(message: 'An update step must say which record it changes.');

		self::assertSame('unsupported_automation_combination', $exception->getErrorCode());
		self::assertSame('An update step must say which record it changes.', $exception->getMessage());
		self::assertSame(0, $exception->getCode());
		self::assertNull($exception->getPrevious());
	}

	/**
	 * A wrapped cause is kept.
	 *
	 * @return void
	 */
	public function testTheCauseIsKept(): void {
		$cause = new RuntimeException(message: 'not compiled');

		$exception = new UnsupportedAutomationShapeException(message: 'Not compiled yet.', previous: $cause);

		self::assertSame($cause, $exception->getPrevious());
		self::assertInstanceOf(RuntimeException::class, $exception);
	}
}
