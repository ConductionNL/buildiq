<?php

/**
 * Unit tests for what the IconController documents about its own access control.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Controller
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/app-icon-management/spec.md#scenario-the-documented-rationale-is-accurate
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Controller;

use OCA\Buildiq\Controller\IconController;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionClassConstant;

/**
 * The note beside the Cache-Control header says what the code does, not more.
 */
final class IconControllerDocumentationTest extends TestCase {

	/**
	 * The header comment of the controller file.
	 *
	 * @return string
	 */
	private static function header(): string {
		$file = (string)(new ReflectionClass(IconController::class))->getFileName();
		$source = (string)file_get_contents($file);

		return (string)substr($source, 0, (int)strpos($source, 'declare(strict_types=1)'));
	}//end header()

	/**
	 * The note states the enforcement is session-only and promises no per-caller scoping.
	 *
	 * @return void
	 */
	public function testTheNoteStatesSessionOnlyEnforcement(): void {
		$header = preg_replace('/\s*\n\s*\*\s*/', ' ', self::header());

		$this->assertStringContainsString('these endpoints enforce session-only access', $header);
		$this->assertStringNotContainsString('personalis', $header);
		$this->assertStringContainsString('there is NO per-app viewer check', $header);
		$this->assertStringContainsString('rather than a per-caller access-scoping guarantee', $header);
	}//end testTheNoteStatesSessionOnlyEnforcement()

	/**
	 * The header value the note describes is the one the code sends.
	 *
	 * @return void
	 */
	public function testTheNoteDescribesTheHeaderTheCodeSends(): void {
		$sent = (new ReflectionClassConstant(IconController::class, 'CACHE_CONTROL'))->getValue();

		$this->assertSame('private, max-age=60', $sent);
		$this->assertStringContainsString('Set Cache-Control: ' . $sent . '.', self::header());
	}//end testTheNoteDescribesTheHeaderTheCodeSends()

}//end class
