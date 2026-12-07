<?php

/**
 * Coverage tests for IconController's refusals: an anonymous dark-icon
 * request, and touch icons that cannot be produced.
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

use OCA\Buildiq\Controller\IconController;
use OCA\Buildiq\Service\CallerContext;
use OCA\Buildiq\Service\Icon\SvgRasteriser;
use OCA\Buildiq\Service\IconService;
use OCA\Buildiq\Service\PermissionResolver;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Refusal paths of {@see IconController}.
 */
#[CoversClass(IconController::class)]
#[UsesClass(CallerContext::class)]
final class IconControllerRefusalsCoverageTest extends TestCase {

	private IconService&MockObject $iconService;

	private SvgRasteriser&MockObject $rasteriser;

	private LoggerInterface&MockObject $logger;

	/**
	 * Wire the mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->iconService = $this->createMock(IconService::class);
		$this->rasteriser = $this->createMock(SvgRasteriser::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * The controller under test.
	 *
	 * @param bool $signedIn Whether a user is signed in.
	 *
	 * @return IconController
	 */
	private function controller(bool $signedIn = true): IconController {
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($signedIn === true ? $this->createMock(IUser::class) : null);

		return new IconController(
			$this->createMock(IRequest::class),
			$this->iconService,
			new CallerContext(
				userSession: $session,
				groupManager: $this->createMock(IGroupManager::class),
				permissionResolver: $this->createMock(PermissionResolver::class)
			),
			$this->logger,
			$this->rasteriser
		);
	}//end controller()

	/**
	 * A stream holding the given bytes.
	 *
	 * @param string $bytes The content.
	 *
	 * @return resource
	 */
	private static function streamOf(string $bytes) {
		$stream = fopen('php://memory', 'r+');
		fwrite($stream, $bytes);
		rewind($stream);

		return $stream;
	}//end streamOf()

	/**
	 * An anonymous dark-icon request is refused 401 without reading an icon.
	 *
	 * @return void
	 */
	public function testAnAnonymousDarkIconIsUnauthorised(): void {
		$this->iconService->expects(self::never())->method(self::anything());

		self::assertSame(Http::STATUS_UNAUTHORIZED, $this->controller(signedIn: false)->iconDark('app')->getStatus());
	}//end testAnAnonymousDarkIconIsUnauthorised()

	/**
	 * An icon lookup that fails is logged and answers 404.
	 *
	 * @return void
	 */
	public function testAFailedIconLookupIsNotFound(): void {
		$this->iconService->method('getIconStream')->willThrowException(new RuntimeException('no app'));
		$this->logger->expects(self::once())->method('warning')
			->with('IconController: no touch icon for slug "ghost": no app');

		$response = $this->controller()->touchIcon('ghost');

		self::assertNotInstanceOf(DataDisplayResponse::class, $response);
		self::assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}//end testAFailedIconLookupIsNotFound()

	/**
	 * An empty icon, or one neither PNG nor SVG, has no touch icon and is never rasterised.
	 *
	 * @return void
	 */
	public function testAnEmptyOrForeignIconIsNotFound(): void {
		$this->iconService->method('getIconStream')->willReturnOnConsecutiveCalls(
			['stream' => self::streamOf(''), 'mimeType' => 'image/png'],
			['stream' => self::streamOf('GIF89a'), 'mimeType' => 'image/gif']
		);
		$this->rasteriser->expects(self::never())->method('toPng');
		$this->logger->expects(self::never())->method('warning');

		self::assertSame(Http::STATUS_NOT_FOUND, $this->controller()->touchIcon('empty')->getStatus());
		self::assertSame(Http::STATUS_NOT_FOUND, $this->controller()->touchIcon('gif')->getStatus());
	}//end testAnEmptyOrForeignIconIsNotFound()
}//end class
