<?php

/**
 * Buildiq PageCodePolicy
 *
 * Whether a manifest write may carry maker code: the guard plus the instance setting.
 *
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\Buildiq\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Kernel\AppIdentity;
use OCP\IAppConfig;

/**
 * Pairs the code-bearing-key finder with the "Allow code on pages" setting.
 *
 * Without an app config code stays refused.
 *
 * @spec openspec/changes/archive/2026-11-24-pages-custom-code/specs/page-custom-code/spec.md#requirement-only-owners-write-code-and-only-when-allowed-req-bqcc-005
 */
class PageCodePolicy {

	/**
	 * Constructor.
	 *
	 * @param PageCodeGuard $guard     Finds the code-bearing keys of a manifest
	 * @param IAppConfig|null $appConfig Reads the instance setting; null keeps code refused
	 *
	 * @return void
	 */
	public function __construct(
		private readonly PageCodeGuard $guard = new PageCodeGuard(),
		private readonly ?IAppConfig $appConfig = null,
	) {
	}//end __construct()

	/**
	 * Whether the write adds or changes code.
	 *
	 * @param array<mixed>|null $before The stored manifest, or null
	 * @param array<mixed>      $after  The manifest being written
	 *
	 * @return bool True when code changes
	 *
	 * @spec openspec/changes/archive/2026-11-24-pages-custom-code/specs/page-custom-code/spec.md#requirement-only-owners-write-code-and-only-when-allowed-req-bqcc-005
	 */
	public function changesCode(array|null $before, array $after): bool {
		return $this->guard->changesCode(before: $before, after: $after);
	}//end changesCode()

	/**
	 * Whether the instance allows code on pages.
	 *
	 * @return bool True when the setting is on
	 */
	public function isAllowed(): bool {
		return $this->appConfig?->getValueBool(AppIdentity::APP_ID, PageCodeGuard::SETTING, false) === true;
	}//end isAllowed()
}//end class
