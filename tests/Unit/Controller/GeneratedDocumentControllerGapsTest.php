<?php

/**
 * Unit tests for GeneratedDocumentController's remaining 404 paths: unreadable
 * metadata, an unreadable document, and an expired artifact that cannot be deleted.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Controller;

use OCA\Buildiq\Controller\GeneratedDocumentController;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\Files\AppData\IAppDataFactory;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for {@see GeneratedDocumentController}.
 *
 * phpcs:disable CustomSniffs.Functions.NamedParameters
 */
#[CoversClass(GeneratedDocumentController::class)]
final class GeneratedDocumentControllerGapsTest extends TestCase {

	/**
	 * Valid-shaped 48-hex-char token.
	 */
	private const TOKEN = 'a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6e7f8a9b0c1d2e3f4';

	/**
	 * The logger the controller warns on.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * Create the logger mock.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->logger = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * A controller whose token folder is the given one.
	 *
	 * @param ISimpleFolder $tokenFolder The token's folder.
	 *
	 * @return GeneratedDocumentController
	 */
	private function controller(ISimpleFolder $tokenFolder): GeneratedDocumentController {
		$rootFolder = $this->createMock(ISimpleFolder::class);
		$rootFolder->method('getFolder')->with(self::TOKEN)->willReturn($tokenFolder);
		$appData = $this->createMock(IAppData::class);
		$appData->method('getFolder')->with('generated-documents')->willReturn($rootFolder);
		$factory = $this->createMock(IAppDataFactory::class);
		$factory->method('get')->with('buildiq')->willReturn($appData);

		return new GeneratedDocumentController($this->createMock(IRequest::class), $factory, $this->logger);
	}//end controller()

	/**
	 * A file answering the given content.
	 *
	 * @param string $content The content.
	 *
	 * @return ISimpleFile
	 */
	private function file(string $content): ISimpleFile {
		$file = $this->createMock(ISimpleFile::class);
		$file->method('getContent')->willReturn($content);
		return $file;
	}//end file()

	/**
	 * Assert the response is the uniform 404.
	 *
	 * @param mixed $response The response.
	 *
	 * @return void
	 */
	private static function assertNotFound(mixed $response): void {
		self::assertInstanceOf(JSONResponse::class, $response);
		self::assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}//end assertNotFound()

	/**
	 * Metadata that is not a JSON object reads as an unknown token.
	 *
	 * @return void
	 */
	public function testMetadataThatIsNotAnObjectIsNotFound(): void {
		$folder = $this->createMock(ISimpleFolder::class);
		$folder->method('getFile')->with('meta.json')->willReturn($this->file('"just a string"'));
		$folder->expects($this->never())->method('delete');

		self::assertNotFound($this->controller($folder)->download(self::TOKEN));
	}//end testMetadataThatIsNotAnObjectIsNotFound()

	/**
	 * An unexpired token whose document is gone reads as unknown.
	 *
	 * @return void
	 */
	public function testAMissingDocumentIsNotFound(): void {
		$folder = $this->createMock(ISimpleFolder::class);
		$folder->method('getFile')->willReturnCallback(
			function (string $name): ISimpleFile {
				if ($name !== 'meta.json') {
					throw new NotFoundException('document');
				}

				return $this->file((string)json_encode(['expiresAt' => (time() + 3600)]));
			}
		);

		self::assertNotFound($this->controller($folder)->download(self::TOKEN));
	}//end testAMissingDocumentIsNotFound()

	/**
	 * An expired artifact that cannot be deleted is logged and still a 404.
	 *
	 * @return void
	 */
	public function testAnUndeletableExpiredArtifactIsLoggedAndNotFound(): void {
		$folder = $this->createMock(ISimpleFolder::class);
		$folder->method('getFile')->willReturn($this->file((string)json_encode(['expiresAt' => (time() - 1)])));
		$folder->expects($this->once())->method('delete')->willThrowException(new NotPermittedException('read-only'));
		$this->logger->expects($this->once())->method('warning')
			->with('Buildiq: GeneratedDocumentController could not delete an expired artifact: read-only');

		self::assertNotFound($this->controller($folder)->download(self::TOKEN));
	}//end testAnUndeletableExpiredArtifactIsLoggedAndNotFound()
}//end class
