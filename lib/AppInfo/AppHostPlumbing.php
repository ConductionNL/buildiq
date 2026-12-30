<?php

/**
 * Buildiq AppHost plumbing
 *
 * Wires OpenRegister's generic AppHost plumbing for Buildiq during register().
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

use OCA\Buildiq\Kernel\AppIdentity;
use OCA\Buildiq\Listener\ViewListenerRegistrar;
use OCA\OpenRegister\AppHost\Bootstrap;
use OCA\OpenRegister\AppHost\LeafAdoption;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

/**
 * Wires the ADR-040 AppHost plumbing when OpenRegister's Bootstrap is loadable.
 *
 * @spec openspec/specs/openbuild-rbac/spec.md
 */
class AppHostPlumbing {
	/**
	 * The ADR-040 AppHost adoption options. Deep links stay off: Buildiq
	 * registers its own deep-link listener, so the event is handled once
	 * (REQ-OBDL-001).
	 */
	public const OPTIONS = [
		'namespace' => 'OCA\\Buildiq',
		'sectionName' => 'Buildiq',
		'observability' => true,
		'deepLinks' => false,
	];

	/**
	 * Wire the generic AppHost plumbing and, with it, buildiq's deep-link listener.
	 *
	 * @param IRegistrationContext $context The registration context
	 *
	 * @return void
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) Both register() calls are static entry points: no container exists yet.
	 *
	 * @spec openspec/specs/openbuild-rbac/spec.md
	 */
	public function register(IRegistrationContext $context): void {
		// ADR-040 AppHost adoption: one call wires the standard plumbing —
		// the generic dashboard/settings/preferences controllers, the
		// observability (health + metrics) controllers, the install repair
		// steps and the admin settings panel + section. The manifest-driven
		// deep-link listener is switched off (`deepLinks => false`): buildiq's
		// BuiltAppDeepLinkListener extends it, adding the built apps' records.
		//
		// Every Bootstrap registration is a lazy closure, so a disabled/absent
		// OpenRegister never fatals NC bootstrap (see Bootstrap docblock).
		//
		// `mcpProvider` is wired below explicitly (not via Bootstrap) because
		// the domain registrations that follow override the relevant aliases.
		//
		// GUARDED: `Bootstrap::register` is an eager static call that fatals if
		// OpenRegister's AppHost engine class is not autoloadable on this
		// instance (e.g. a stale optimized/authoritative composer classmap that
		// predates AppHost, or a stub OCA\OpenRegister PSR-4 prefix). That fatal
		// would abort the WHOLE register() method BEFORE the domain listeners
		// below — silently disabling the per-Application RBAC guards and the
		// hybrid metadata-lock (so a hybrid app's immutable identity fields would
		// become writable). Skip the generic AppHost plumbing when it is absent
		// and fall through to Buildiq's own concrete controllers + listeners,
		// which is what this app actually relies on (the comment that the lazy
		// closures "never fatal NC bootstrap" only held for the closures, not for
		// resolving the Bootstrap class itself).
		//
		// LOAD-ORDER HAZARD (measured, not theoretical). OC_App::getEnabledApps()
		// sort()s the app list, and Coordinator::registerApps() walks THAT sorted
		// list registering each app's autoloader and then calling $app->register()
		// for one app at a time. So every app registers before the PSR-4 prefix of
		// every alphabetically-LATER app exists: `buildiq` < `openregister`, so
		// OCA\OpenRegister\ is not autoloadable at this point on a perfectly
		// healthy instance with OpenRegister enabled.
		//
		// That is what actually happened here, under the CLI SAPI: `Buildiq:
		// OpenRegister AppHost\Bootstrap is not autoloadable` was logged on EVERY
		// occ call in CI (3 per E2E run, run 31081906401) while
		// lib/AppHost/Bootstrap.php existed on OpenRegister all along. The
		// class_exists() guard below turned a fatal into a SILENT degradation, so
		// for every occ command, background job and repair step the generic
		// dashboard/settings/preferences controllers, the observability
		// controllers, the install repair steps and the deep-link listener were
		// simply absent — with nothing anywhere to say so.
		//
		// Scope, honestly: in that SAME run /api/health and /api/metrics answered
		// 200, and those routes exist ONLY as Bootstrap::register() DI aliases, so
		// under the web SAPI the guard was answering true. The CLI/web divergence
		// is not explained — see REQ-OBS-006's Notes. The prelude removes the
		// dependence on whatever that difference is.
		//
		// The fix is to put OpenRegister's prefix on the autoloader ourselves,
		// which is exactly what Nextcloud will do a few iterations later. Two
		// properties make this the correct call. First, the prelude touches ONLY
		// the autoloader (a PSR-4 loader for OCA\OpenRegister\ over its lib/,
		// public IAppManager only — the private OC_App::registerAutoloading() it
		// used to call is gone in Nextcloud 35) and is idempotent. Second,
		// IAppManager::loadApp() would NOT be correct here: it marks OpenRegister
		// loaded and calls Coordinator::bootApp(), booting OpenRegister BEFORE
		// its own register() has run.
		//
		// The prelude lives in its own class so the "never throws" contract is
		// reachable from a unit test. It swallows every Throwable and reports
		// nothing: when OpenRegister really is absent, the class_exists() guard
		// below still skips the AppHost plumbing exactly as before.
		OpenRegisterAutoloader::register();

		if (class_exists(Bootstrap::class) === true) {
			Bootstrap::register(
				context: $context,
				adoption: new LeafAdoption(appId: AppIdentity::APP_ID, options: self::OPTIONS)
			);
			(new ViewListenerRegistrar())->registerDeepLinkListener(context: $context);
		}

		// No else branch, deliberately. It used to write a line to the PHP error
		// log, and with the prelude above in place that line no longer means what
		// it said: before the prelude it fired on a HEALTHY instance, because the
		// probe was answering "not autoloadable YET" — measured 3x per E2E run,
		// once per occ call. It was the symptom, not a diagnostic: the very noise
		// that made the real defect read as ambient log spam.
		//
		// Now a false class_exists() means OpenRegister genuinely is absent or
		// disabled, which is a whole-instance condition an app cannot usefully
		// narrate from its composition root: no PSR logger is resolvable this
		// early, so the only channel left is the one hydra gate-2 forbids in
		// lib/, for good reason. The degraded state is reported where it can be
		// read instead — /api/health, wired by `observability => true` and bound
		// below regardless of load order. Same choice doriath made.
		//
	}//end register()
}//end class
