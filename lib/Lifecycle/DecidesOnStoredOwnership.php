<?php

/**
 * Buildiq DecidesOnStoredOwnership
 *
 * Lets a payload guard decide a transition on the stored object: the fields
 * that say who or what the object belongs to are taken from the row as it is
 * stored, so a writer cannot change them in the same request to pass.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Lifecycle
 * @package  OCA\Buildiq\Lifecycle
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

namespace OCA\Buildiq\Lifecycle;

use OCA\OpenRegister\Lifecycle\GuardResult;
use OCA\OpenRegister\Lifecycle\LifecycleGuardContext;

/**
 * checkTransition() for a guard whose check() reads ownership from its payload.
 *
 * @spec openregister:openspec/changes/lifecycle-guards-see-the-stored-object/tasks.md#2.1
 */
trait DecidesOnStoredOwnership {
	/**
	 * The payload fields that name who or what the object belongs to.
	 *
	 * @return array<int, string>
	 */
	abstract protected function storedOwnershipFields(): array;

	/**
	 * Run check() on the payload with the ownership fields of the stored object.
	 *
	 * A field the stored object does not carry is removed, so the payload cannot add it.
	 *
	 * @param LifecycleGuardContext $context Payload, stored object, action and user.
	 *
	 * @return GuardResult
	 *
	 * @spec openregister:openspec/changes/lifecycle-guards-see-the-stored-object/tasks.md#2.1
	 */
	public function checkTransition(LifecycleGuardContext $context): GuardResult {
		$stored = $context->storedData();
		$object = $context->object;
		foreach ($this->storedOwnershipFields() as $field) {
			unset($object[$field]);
			if (array_key_exists($field, $stored) === true) {
				$object[$field] = $stored[$field];
			}
		}

		return $this->check(object: $object, action: $context->action, userId: $context->userId);
	}//end checkTransition()
}//end trait
