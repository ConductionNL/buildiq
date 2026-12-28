<?php

/**
 * Buildiq object guard listener registrar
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
use OCA\OpenRegister\Event\ObjectUpdatedEvent;
use OCA\OpenRegister\Event\ObjectUpdatingEvent;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

/**
 * Registers the pre-save listeners that guard Application and form writes.
 *
 * @category Listener
 * @package  OCA\Buildiq\Listener
 * @author   Conduction Development Team <dev@conduction.nl>
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link     https://conduction.nl
 *
 * @spec openspec/specs/app-composition-bindings/spec.md
 */
final class ObjectGuardListenerRegistrar {

	/**
	 * Register the pre-save listeners that guard Application and form writes.
	 *
	 * @param IRegistrationContext $context The registration context
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-composition-bindings/spec.md
	 */
	public function registerObjectGuardListeners(IRegistrationContext $context): void {
		$this->registerGuardListeners(context: $context);
		$this->registerLiveValuesListeners(context: $context);
		$this->registerDeviceFeaturesListeners(context: $context);
		$this->registerVersionSaveListeners(context: $context);
	}//end registerObjectGuardListeners()

	/**
	 * Register the integrity, metadata-lock and live-version guards on object updates.
	 *
	 * @param IRegistrationContext $context The registration context
	 *
	 * @return void
	 */
	private function registerGuardListeners(IRegistrationContext $context): void {
		// Per ADR-002 the snapshot-on-publish writeback listener has been
		// retired. ApplicationVersion is now a first-class long-lived row,
		// not an append-only snapshot, and `Application.currentVersion` has
		// been removed in favour of an explicit `productionVersion` relation
		// set by the admin. Object time-travel on the ApplicationVersion row
		// captures audit history. The corresponding spec retirement lives
		// in buildiq-versioning-model/specs/buildiq-version-snapshots.
		// Cross-row integrity guard: on every Application save (create or
		// update), verify that `productionVersion` (when set) points at an
		// ApplicationVersion whose `application` relation refers back to
		// this Application (ADR-031 §Exceptions(1) — cross-row validation
		// that OR's per-row x-openregister-validations cannot perform).
		//
		// The CREATE half declares its schema interest up front and is
		// therefore subscribed from boot() — see boot().
		//
		// The UPDATE half stays a plain registration: `ObjectUpdatingEvent`
		// exposes `getNewObject()`/`getOldObject()` but no `getObject()`, which
		// is the accessor OpenRegister's subscription proxy identifies the
		// written row with. It would fail open on every dispatch, so declaring
		// an interest there buys nothing and only adds indirection.
		$context->registerEventListener(
			event: ObjectUpdatingEvent::class,
			listener: ProductionVersionGuardListener::class
		);

		// Metadata-lock for hybrid apps (unify-apps-with-app-type). On every
		// Application UPDATE, reject a change to a hybrid app's identity
		// metadata (slug/name) — it mirrors the installed Nextcloud app it
		// customizes and renaming it would desync the baseRef.id link and the
		// /api/app-overrides/{appId} shim key. Cross-row check (compares the
		// proposed payload against the stored row) realized as a pre-save
		// listener, the imperative companion to the same-row
		// `hybrid-requires-baseRef` x-openregister-validations rule (ADR-031
		// §Exceptions(1)). Virtual apps keep full slug/name edit.
		$context->registerEventListener(
			event: ObjectUpdatingEvent::class,
			listener: HybridMetadataLockListener::class
		);

		// Only an owner changes what is live (capability-requirements-backfill
		// REQ-BQCV-027): before an ApplicationVersion is updated, refuse a
		// non-owner's change to the production version's manifest, whatever
		// writes it (the page designer's direct save, the versions API, MCP).
		// Editors make their changes on a draft, which an owner releases.
		$context->registerEventListener(
			event: ObjectUpdatingEvent::class,
			listener: LiveVersionWriteListener::class
		);

	}//end registerGuardListeners()

	/**
	 * Register the live form values listener on object creates and updates.
	 *
	 * @param IRegistrationContext $context The registration context
	 *
	 * @return void
	 */
	private function registerLiveValuesListeners(IRegistrationContext $context): void {
		// Live form values (forms-live-values-and-checks, REQ-BQLV-005).
		// Before any object is stored, recompute the fields a built app's form
		// calculates and enforce its blocking eligibility check, so a value
		// changed in the browser never lands. Unfiltered on purpose: the
		// registers a built app's form writes to are created per app and
		// version, so no static register or schema list can name them. Every
		// write that no live form targets returns after one app config read.
		// The same listener keeps that index current from ApplicationVersion
		// saves.
		$context->registerEventListener(
			event: ObjectCreatingEvent::class,
			listener: FormLiveValuesListener::class
		);
		$context->registerEventListener(
			event: ObjectUpdatingEvent::class,
			listener: FormLiveValuesListener::class
		);
	}//end registerLiveValuesListeners()

	/**
	 * Register the device features listener on object creates and updates.
	 *
	 * @param IRegistrationContext $context The registration context
	 *
	 * @return void
	 */
	private function registerDeviceFeaturesListeners(IRegistrationContext $context): void {
		// Device features (forms-signature-audio-and-location REQ-BQSA-004,
		// pages-qr-and-barcodes REQ-BQQR-004): every ApplicationVersion save
		// stores the browser devices its manifest uses (the camera where it
		// scans), which the page serving the app allows and nothing else.
		$context->registerEventListener(
			event: ObjectCreatingEvent::class,
			listener: DeviceFeaturesListener::class
		);
		$context->registerEventListener(
			event: ObjectUpdatingEvent::class,
			listener: DeviceFeaturesListener::class
		);
	}//end registerDeviceFeaturesListeners()

	/**
	 * Register the version save listener on object creates and updates.
	 *
	 * @param IRegistrationContext $context The registration context
	 *
	 * @return void
	 */
	private function registerVersionSaveListeners(IRegistrationContext $context): void {
		// Version saves (capability-requirements-backfill REQ-BQCV-015): after
		// every ApplicationVersion save, whatever wrote it, keep its manifest so
		// the version history can roll the version back to an earlier save.
		$context->registerEventListener(
			event: ObjectCreatedEvent::class,
			listener: VersionSaveListener::class
		);
		$context->registerEventListener(
			event: ObjectUpdatedEvent::class,
			listener: VersionSaveListener::class
		);
	}//end registerVersionSaveListeners()
}//end class
