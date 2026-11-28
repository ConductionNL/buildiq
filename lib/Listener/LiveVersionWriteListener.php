<?php

/**
 * Buildiq Live Version Write Listener
 *
 * Refuses a change to the manifest of an app's production version by anyone
 * but an owner of the app, whichever path writes it (the page designer's
 * direct save, the versions API, MCP tools): editors make changes on a draft
 * version, and a change reaches users only when an owner releases it
 * (REQ-BQCV-027).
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
 * @spec openspec/changes/capability-requirements-backfill/specs/version-lifecycle-ui/spec.md#requirement-a-change-goes-live-only-when-an-owner-releases-it-req-bqcv-027
 */

declare(strict_types=1);

namespace OCA\Buildiq\Listener;

use OCA\Buildiq\Kernel\Contracts\ApplicationVersionServiceInterface;
use OCA\Buildiq\Kernel\Contracts\ObjectSchemaSlugResolverInterface;
use OCA\Buildiq\Service\LiveVersionWriteGuard;
use OCA\Buildiq\Service\ProductionVersion;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Event\ObjectUpdatingEvent;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Container\ContainerInterface;

/**
 * Pre-save guard on the production ApplicationVersion's manifest.
 *
 * @template-implements IEventListener<Event>
 *
 * @spec openspec/changes/capability-requirements-backfill/specs/version-lifecycle-ui/spec.md#requirement-a-change-goes-live-only-when-an-owner-releases-it-req-bqcv-027
 */
class LiveVersionWriteListener implements IEventListener {
	/**
	 * OpenRegister's object service, resolved at call time.
	 *
	 * @var LazyObjectService
	 */
	private readonly LazyObjectService $objects;

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface                $container Resolves OpenRegister's object service at use time
	 *                                                     (see LazyObjectService for why a listener cannot inject it).
	 * @param ObjectSchemaSlugResolverInterface $slugs     Tells an ApplicationVersion apart.
	 * @param LiveVersionWriteGuard             $guard     Decides who may change the live version.
	 *
	 * @return void
	 */
	public function __construct(
		ContainerInterface $container,
		private readonly ObjectSchemaSlugResolverInterface $slugs,
		private readonly LiveVersionWriteGuard $guard,
	) {
		$this->objects = new LazyObjectService(container: $container);
	}//end __construct()

	/**
	 * Stop a non-owner's update that changes the production version's manifest.
	 *
	 * Every other update passes untouched: other records, drafts, writes that
	 * leave the manifest as it was, and writes without a signed-in user.
	 * An Application that cannot be read throws, so the save fails closed.
	 *
	 * @param Event $event The dispatched event.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/capability-requirements-backfill/specs/version-lifecycle-ui/spec.md#requirement-a-change-goes-live-only-when-an-owner-releases-it-req-bqcv-027
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord and ProductionVersion are pure.
	 */
	#[\Override]
	public function handle(Event $event): void {
		if (($event instanceof ObjectUpdatingEvent) === false) {
			return;
		}

		$old    = $event->getOldObject();
		$entity = $event->getNewObject();
		if ($old === null || $this->isApplicationVersion(entity: $entity) === false) {
			return;
		}

		$before = ObjectRecord::entityData(entity: $old);
		$after  = ObjectRecord::entityData(entity: $entity);
		if (array_key_exists('manifest', $after) === false
			|| $this->guard->changesManifest(before: ($before['manifest'] ?? null), after: $after['manifest']) === false
		) {
			return;
		}

		$application = $this->applicationOf(version: $after);
		if ($application === null
			|| ProductionVersion::isProduction(application: $application, version: (string)$entity->getUuid()) === false
			|| $this->guard->mayChangeLive(application: $application) === true
		) {
			return;
		}

		$event->stopPropagation();
		$event->setErrors(
			[
				'status'  => 403,
				'code'    => LiveVersionWriteGuard::CODE,
				'message' => LiveVersionWriteGuard::MESSAGE,
			]
		);
	}//end handle()

	/**
	 * Whether an object is an ApplicationVersion in this app's register.
	 *
	 * @param object $entity The object being written.
	 *
	 * @return bool
	 */
	private function isApplicationVersion(object $entity): bool {
		return $this->slugs->registerSlug(entity: $entity) === ObjectSchemaSlugResolverInterface::REGISTER_SLUG
			&& $this->slugs->schemaSlug(entity: $entity) === ApplicationVersionServiceInterface::APPLICATION_VERSION_SCHEMA;
	}//end isApplicationVersion()

	/**
	 * The Application a version belongs to, or null when it names none or it does not exist.
	 *
	 * @param array<string,mixed> $version The version being written.
	 *
	 * @return array<string,mixed>|null
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function applicationOf(array $version): ?array {
		$reference = ($version['application'] ?? null);
		if (is_array($reference) === true) {
			$reference = ($reference['id'] ?? $reference['uuid'] ?? null);
		}

		if (is_string($reference) === false || $reference === '') {
			return null;
		}

		$application = $this->objects->get()->find(
			id: $reference,
			options: new ObjectFindOptions(
				register: ApplicationVersionServiceInterface::REGISTER_SLUG,
				schema: ApplicationVersionServiceInterface::APPLICATION_SCHEMA
			),
			_rbac: false,
			_multitenancy: false
		);
		if ($application === null) {
			return null;
		}

		return ObjectRecord::toArray(object: $application);
	}//end applicationOf()
}//end class
