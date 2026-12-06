<?php

/**
 * Contract of RuleActionDispatcher
 *
 * The public surface of RuleActionDispatcher that other components call, so they depend
 * on this contract instead of the implementation.
 *
 * @category  Kernel
 * @package   OCA\Buildiq\Kernel\Contracts
 * @author    Conduction b.v. <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @version   GIT: <git_id>
 * @link      https://github.com/ConductionNL/buildiq
 *
 * @spec openspec/specs/app-composition-bindings/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Kernel\Contracts;

/**
 * Contract of RuleActionDispatcher.
 *
 * @category Kernel
 * @package  OCA\Buildiq\Kernel\Contracts
 * @author   Conduction b.v. <info@conduction.nl>
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link     https://github.com/ConductionNL/buildiq
 *
 * @spec exclude Structural contract, no functional requirement.
 */
interface RuleActionDispatcherInterface {
	/**
	 * Dispatch one side-effecting action.
	 *
	 * @param string              $type    Action type (send-notification, webhook, object-op, ...).
	 * @param array<string,mixed> $params  Action-specific parameters.
	 * @param array<string,mixed> $payload The working payload at dispatch time.
	 *
	 * @return mixed Action-specific result (ignored by the executor); never throws.
	 */
	public function __invoke(string $type, array $params, array $payload): mixed;
}//end interface
