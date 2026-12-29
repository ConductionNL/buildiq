<?php

/**
 * UnexpectedFailureAnswer unit test.
 *
 * An unexpected failure is logged with its cause and the exception, and the
 * caller gets a 500 with a fixed message that leaks nothing of the cause.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\\Buildiq\\Tests\\Unit\\Controller
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Controller;

use OCA\Buildiq\Controller\UnexpectedFailureAnswer;
use OCP\AppFramework\Http;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

#[CoversClass(UnexpectedFailureAnswer::class)]
final class UnexpectedFailureAnswerTest extends TestCase {

	/**
	 * The failure is logged once, naming what failed and why, with the exception attached.
	 *
	 * @return void
	 */
	public function testTheFailureIsLoggedWithItsCause(): void {
		$e = new RuntimeException('database gone');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())
			->method('error')
			->with('Buildiq: exporting the app failed: database gone', ['exception' => $e]);

		(new UnexpectedFailureAnswer(logger: $logger))->answer(what: 'exporting the app', e: $e);
	}//end testTheFailureIsLoggedWithItsCause()

	/**
	 * The answer is a 500 with a fixed body that does not carry the exception message.
	 *
	 * @return void
	 */
	public function testTheAnswerIsAFixed500(): void {
		$logger = $this->createMock(LoggerInterface::class);

		$response = (new UnexpectedFailureAnswer(logger: $logger))->answer(
			what: 'importing',
			e: new RuntimeException('secret path /var/www')
		);

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		$this->assertSame(
			['error' => 'internal_error', 'message' => 'That did not work. The log says why.'],
			$response->getData()
		);
		$this->assertStringNotContainsString('secret', json_encode($response->getData()));
	}//end testTheAnswerIsAFixed500()
}//end class
