<?php

/**
 * A stand-in for OpenRegister's GenericMetricsController, declared only where
 * the unit run has no OpenRegister sources. PHP resolves `new $class` before it
 * evaluates the arguments, so without a class the registrar's factory never
 * asks its container for them and the test could not see what it passes.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 */

declare(strict_types=1);

namespace OCA\OpenRegister\AppHost\Controller;

if (class_exists(class: GenericMetricsController::class) === false) {
	/**
	 * Keeps what the factory passes; no behaviour.
	 */
	final class GenericMetricsController {
		/**
		 * @param string $appName        The hosting app.
		 * @param mixed  $request        The request.
		 * @param mixed  $manifestLoader The manifest loader.
		 * @param mixed  $engine         The metrics engine.
		 * @param mixed  $accessGuard    The access guard; null refuses every caller.
		 */
		public function __construct(
			public readonly string $appName,
			public readonly mixed $request,
			public readonly mixed $manifestLoader,
			public readonly mixed $engine,
			public readonly mixed $accessGuard = null,
		) {
		}//end __construct()
	}//end class
}
