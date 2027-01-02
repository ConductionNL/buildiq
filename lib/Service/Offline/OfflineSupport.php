<?php

/**
 * The collaborators a running app needs to be installable and work offline.
 *
 * @category Service
 * @package  OCA\Buildiq\Service\Offline
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/installable-offline-apps/spec.md#requirement-a-maker-declares-what-goes-offline-req-bqom-003
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service\Offline;

use OCA\Buildiq\Kernel\Contracts\SettingsServiceInterface;
use OCA\Buildiq\Service\Icon\SvgRasteriser;

/**
 * Groups the icon rasteriser, the instance settings and the offline worker script.
 *
 * @spec openspec/specs/installable-offline-apps/spec.md#requirement-a-maker-declares-what-goes-offline-req-bqom-003
 */
final readonly class OfflineSupport {

	/**
	 * Constructor.
	 *
	 * @param SvgRasteriser                 $rasteriser   Whether a PNG touch icon can be offered
	 * @param SettingsServiceInterface|null $settings     Whether the instance lets apps work offline; null refuses it
	 * @param OfflineWorkerScript           $workerScript The built offline worker
	 *
	 * @spec openspec/specs/installable-offline-apps/spec.md#requirement-a-maker-declares-what-goes-offline-req-bqom-003
	 */
	public function __construct(
		public SvgRasteriser $rasteriser=new SvgRasteriser(),
		public ?SettingsServiceInterface $settings=null,
		public OfflineWorkerScript $workerScript=new OfflineWorkerScript(),
	) {
	}//end __construct()
}//end class
