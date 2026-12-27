<?php

/**
 * Psalm stubs for three OpenRegister refusal types buildiq catches.
 *
 * Analysis-only, referenced from psalm.xml `stubs`; never loaded at runtime.
 * Mirrors openregister/lib/Exception/NotAuthorizedException.php and
 * lib/Service/Flow/FlowLifecycleRefusedInterface.php and
 * lib/Service/Flow/FlowNodeRightRefused.php, so the app can be
 * analysed when the openregister sibling app is absent from the analysis path.
 *
 * @category Stub
 * @package  OCA\Buildiq\Tests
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

namespace OCA\OpenRegister\Exception {

	use Exception;

	/**
	 * Thrown when the caller may not perform the action.
	 */
	class NotAuthorizedException extends Exception {
		protected $message = 'You are not authorized to perform this action';

		protected $code = 403;
	}//end class
}

namespace OCA\OpenRegister\Service\Flow {

	use Throwable;

	/**
	 * Marker for a flow lifecycle transition that was refused.
	 */
	interface FlowLifecycleRefusedInterface extends Throwable {
		public function getReason(): string;

		public function getFlowId(): string;

		public function getState(): ?string;
	}//end interface

	/**
	 * A flow step the author lacks the action right for.
	 */
	class FlowNodeRightRefused extends \RuntimeException {
		public function __construct(
			public readonly string $nodeType,
			public readonly string $step,
			public readonly string $right,
		) {
			parent::__construct(message: $right);
		}
	}//end class
}
