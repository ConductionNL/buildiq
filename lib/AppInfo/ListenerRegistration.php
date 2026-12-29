<?php

/**
 * Buildiq listener registrations
 *
 * The domain listeners and the RBAC lifecycle guard Buildiq registers during register().
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category AppInfo
 * @package  OCA\Buildiq\AppInfo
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

namespace OCA\Buildiq\AppInfo;

use OCA\Buildiq\Lifecycle\LifecycleRegistrar;
use OCA\Buildiq\Listener\ApprovalListenerRegistrar;
use OCA\Buildiq\Listener\DocumentListenerRegistrar;
use OCA\Buildiq\Listener\ObjectGuardListenerRegistrar;
use OCA\Buildiq\Listener\ViewListenerRegistrar;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

/**
 * The domain listeners and the RBAC lifecycle guard.
 *
 * @spec openspec/specs/openbuild-rbac/spec.md
 */
class ListenerRegistration {
	/**
	 * Register the object guard, approval, catalogue, document, rule-command and page-boot listeners.
	 *
	 * @param IRegistrationContext $context The registration context
	 *
	 * @return void
	 *
	 * @spec openspec/specs/openbuild-rbac/spec.md
	 */
	public function listeners(IRegistrationContext $context): void {
		(new ObjectGuardListenerRegistrar())->registerObjectGuardListeners(context: $context);
		(new ApprovalListenerRegistrar())->registerApprovalListeners(context: $context);
		(new ViewListenerRegistrar())->registerCatalogueListeners(context: $context);
		(new DocumentListenerRegistrar())->registerDocumentListeners(context: $context);
		(new DocumentListenerRegistrar())->registerRuleCommandListeners(context: $context);
		(new ViewListenerRegistrar())->registerPageBootReadsListener(context: $context);
	}//end listeners()

	/**
	 * Register the RBAC lifecycle owner guard.
	 *
	 * @param IRegistrationContext $context The registration context
	 *
	 * @return void
	 *
	 * @spec openspec/specs/openbuild-rbac/spec.md
	 */
	public function ownerGuard(IRegistrationContext $context): void {
		(new LifecycleRegistrar())->registerOwnerGuard(context: $context);
	}//end ownerGuard()
}//end class
