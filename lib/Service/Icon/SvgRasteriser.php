<?php

/**
 * Buildiq SvgRasteriser
 *
 * Turns an app's SVG icon into a square PNG for the installed app's touch
 * icon (pages-installable-offline-and-mobile T02, design D2). iOS wants a
 * PNG; this only works when the server's Imagick can read SVG, and says so
 * through available(), so the manifest and the page offer the PNG only then
 * and otherwise keep the SVG.
 *
 * @category Service
 * @package  OCA\Buildiq\Service\Icon
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service\Icon;

use Imagick;
use ImagickPixel;
use Throwable;

/**
 * Rasterises SVG to PNG through Imagick, when the server has it.
 *
 * @spec openspec/changes/archive/2026-11-28-pages-installable-offline-and-mobile/tasks.md#T02
 */
class SvgRasteriser {

	/**
	 * The touch icon's edge in pixels, the size iOS asks for.
	 *
	 * @var int
	 */
	public const TOUCH_ICON_SIZE = 180;

	/**
	 * Whether this server can turn an SVG into a PNG.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-11-28-pages-installable-offline-and-mobile/tasks.md#T02
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) Imagick::queryFormats probes the PHP extension, which has no instance to inject.
	 */
	public function available(): bool {
		if (class_exists('Imagick') === false) {
			return false;
		}

		try {
			return Imagick::queryFormats('SVG') !== [];
		} catch (Throwable $e) {
			return false;
		}
	}//end available()

	/**
	 * A square PNG of the SVG, or null when it cannot be made.
	 *
	 * @param string $svg  The SVG document.
	 * @param int    $size The edge in pixels.
	 *
	 * @return string|null The PNG bytes.
	 *
	 * @spec openspec/changes/archive/2026-11-28-pages-installable-offline-and-mobile/tasks.md#T02
	 */
	public function toPng(string $svg, int $size=self::TOUCH_ICON_SIZE): ?string {
		if ($this->canRender(svg: $svg, size: $size) === false) {
			return null;
		}

		try {
			return $this->render(svg: $svg, size: $size);
		} catch (Throwable $e) {
			return null;
		}
	}//end toPng()

	/**
	 * Whether a rasterisation can be attempted: non-blank markup, a positive edge and Imagick present.
	 *
	 * @param string $svg  The SVG markup.
	 * @param int    $size The edge in pixels.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-11-28-pages-installable-offline-and-mobile/tasks.md#T02
	 */
	private function canRender(string $svg, int $size): bool {
		return trim($svg) !== '' && $size >= 1 && $this->available() === true;
	}//end canRender()

	/**
	 * Rasterise the SVG to a square transparent PNG with Imagick.
	 *
	 * @param string $svg  The SVG markup.
	 * @param int    $size The edge in pixels.
	 *
	 * @return string|null The PNG bytes, or null when Imagick produced none.
	 */
	private function render(string $svg, int $size): ?string {
		$image = new Imagick();
		$image->setBackgroundColor(new ImagickPixel('transparent'));
		$image->readImageBlob($svg);
		$image->setImageFormat('png32');
		$image->resizeImage($size, $size, Imagick::FILTER_LANCZOS, 1, true);
		$png = $image->getImageBlob();
		$image->clear();
		if ($png === '') {
			return null;
		}

		return $png;
	}//end render()
}//end class
