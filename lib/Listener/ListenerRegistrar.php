<?php

/**
 * Buildiq listener registrar
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Listener
 * @package  OCA\Buildiq\Listener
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

namespace OCA\Buildiq\Listener;

use OCA\OpenRegister\Event\ObjectCreatedEvent;
use OCA\OpenRegister\Event\ObjectCreatingEvent;
use OCA\OpenRegister\Event\ObjectDeletedEvent;
use OCA\OpenRegister\Event\ObjectUpdatedEvent;

/**
 * Registers the event listeners this component owns.
 *
 * @category Listener
 * @package  OCA\Buildiq\Listener
 * @author   Conduction Development Team <dev@conduction.nl>
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link     https://conduction.nl
 *
 * @spec openspec/specs/app-composition-bindings/spec.md
 */
final class ListenerRegistrar {

	/**
	 * The object-lifecycle listeners that declare their register and schema
	 * interest up front, subscribed from Application::boot().
	 *
	 * @return array<int,array{event:string,listener:string,registers:array<int,string>|null,schemas:array<int,string>|null}>
	 *
	 * @spec openspec/specs/app-composition-bindings/spec.md
	 */
	public function filteredObjectListeners(): array {
		return [
			// Cross-row integrity guard, CREATE half (see registerObjectGuardListeners() for the full
			// rationale and the UPDATE half). Declares its schema interest up front:
			// the handler's very first guard is
			// `$schema !== ApplicationVersionService::APPLICATION_SCHEMA` (= the
			// `application` schema slug), read off the entity's own
			// `getSchemaSlug()`. Registered globally it woke on every object write
			// on the instance. No register is declared on purpose — Buildiq
			// creates registers dynamically, one per built app and environment
			// (`buildiq-pet-store-production`, `buildiq-library-desk-development`,
			// …), so a static register list could never cover a register that does
			// not exist yet. Schema-only is exactly the handler's own guard.
			self::schemaOnly(registration: ['event' => ObjectCreatingEvent::class, 'listener' => ProductionVersionGuardListener::class], schemas: ['built-app']),
			// Automation-designer artifact cleanup (spec REQ-AUTD-005). Automation
			// CRUD (including delete) stays on OR REST per ADR-022 — no delete
			// route on AutomationsController — so removing exactly the
			// provenance-listed compiled artifacts on delete is realized here as
			// the imperative companion to that declarative delete (ADR-031
			// §Exceptions(1)), mirroring the guard listeners in registerObjectGuardListeners().
			//
			// Declares its schema interest up front: the handler's first guard is
			// `$schema !== AutomationCompilerService::AUTOMATION_SCHEMA` (= the
			// `automation` schema slug), read off the entity's own
			// `getSchemaSlug()`. Schema-only, no register — see the
			// ProductionVersionGuardListener note above on Buildiq's dynamically
			// created per-app registers.
			self::schemaOnly(registration: ['event' => ObjectDeletedEvent::class, 'listener' => AutomationCleanupListener::class], schemas: ['automation']),
			// The published-Application read is cached across requests; a write
			// to an Application or one of its versions drops it (a saved manifest is a version write).
			self::schemaOnly(registration: ['event' => ObjectCreatedEvent::class, 'listener' => PublishedApplicationCacheListener::class], schemas: PublishedApplicationCacheListener::SCHEMAS),
			self::schemaOnly(registration: ['event' => ObjectUpdatedEvent::class, 'listener' => PublishedApplicationCacheListener::class], schemas: PublishedApplicationCacheListener::SCHEMAS),
			self::schemaOnly(registration: ['event' => ObjectDeletedEvent::class, 'listener' => PublishedApplicationCacheListener::class], schemas: PublishedApplicationCacheListener::SCHEMAS),
		];
	}//end filteredObjectListeners()

	/**
	 * One filtered listener that declares its schemas and no register: Buildiq
	 * creates its registers per built app and environment, so a register list
	 * could never cover one that does not exist yet.
	 *
	 * @param array{event: string, listener: string} $registration The event class and the listener class.
	 * @param array<int,string>                      $schemas      The schema slugs the listener's first guard checks.
	 *
	 * @return array{event:string,listener:string,registers:null,schemas:array<int,string>}
	 */
	private static function schemaOnly(array $registration, array $schemas): array {
		return $registration + [
			'registers' => null,
			'schemas' => $schemas,
		];
	}//end schemaOnly()
}//end class
