<?php

/**
 * Buildiq MCP registrar
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Mcp
 * @package  OCA\Buildiq\Mcp
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/app-composition-bindings/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Mcp;

use OCA\Buildiq\Kernel\Contracts\BuildiqToolProviderInterface;
use OCA\OpenRegister\Mcp\RegisterMcpToolProvidersEvent;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

/**
 * Registers the MCP tool provider.
 *
 * @category Mcp
 * @package  OCA\Buildiq\Mcp
 * @author   Conduction Development Team <dev@conduction.nl>
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link     https://conduction.nl
 *
 * @spec openspec/specs/app-composition-bindings/spec.md
 */
final class McpRegistrar {

	/**
	 * Announce the MCP tool provider to OpenRegister and alias its contract.
	 *
	 * @param IRegistrationContext $context The registration context
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-composition-bindings/spec.md
	 */
	public function registerToolProvider(IRegistrationContext $context): void {
		$this->announceProvider(context: $context);

		$context->registerServiceAlias(
			BuildiqToolProviderInterface::class,
			BuildiqToolProvider::class
		);
	}//end registerToolProvider()

	/**
	 * Announce BuildiqToolProvider as the MCP tool provider for the AI Chat Companion.
	 *
	 * An OpenRegister that dispatches RegisterMcpToolProvidersEvent collects providers
	 * from listeners (or-mcp-registration-event); an older one scans for the alias
	 * 'OCA\OpenRegister\Mcp\IMcpToolProvider::buildiq' (hydra ADR-035).
	 *
	 * @param IRegistrationContext $context The registration context
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-composition-bindings/spec.md
	 */
	private function announceProvider(IRegistrationContext $context): void {
		if (class_exists(RegisterMcpToolProvidersEvent::class) === true) {
			$context->registerEventListener(RegisterMcpToolProvidersEvent::class, McpProviderListener::class);
			return;
		}

		$context->registerServiceAlias(
			'OCA\\OpenRegister\\Mcp\\IMcpToolProvider::buildiq',
			BuildiqToolProvider::class
		);
	}//end announceProvider()
}//end class
