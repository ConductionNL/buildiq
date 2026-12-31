<?php

/**
 * Buildiq PublishedApplicationCacheListener
 *
 * Drops the cached published-Application read when an Application is
 * created, updated or deleted, so a publish or an unpublish shows in the
 * top bar and on the dashboard on the next request.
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
 * @spec openspec/changes/archive/2026-11-24-publish-widgets-to-nc-dashboard/specs/nc-dashboard-widgets/spec.md#requirement-published-applications-are-read-once-per-request
 */

declare(strict_types=1);

namespace OCA\Buildiq\Listener;

use OCA\Buildiq\Kernel\Contracts\ObjectSchemaSlugResolverInterface;
use OCA\Buildiq\Kernel\Contracts\PublishedApplicationProviderInterface;
use OCA\Buildiq\Service\PublishedApplicationProvider;
use OCA\OpenRegister\Event\ObjectCreatedEvent;
use OCA\OpenRegister\Event\ObjectDeletedEvent;
use OCA\OpenRegister\Event\ObjectUpdatedEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Invalidates the published-Application cache on a write to an Application or its version.
 *
 * @spec openspec/changes/archive/2026-11-24-publish-widgets-to-nc-dashboard/specs/nc-dashboard-widgets/spec.md#requirement-published-applications-are-read-once-per-request
 *
 * @template-implements IEventListener<Event>
 */
class PublishedApplicationCacheListener implements IEventListener {
	/**
	 * Schema slug of an application version, which holds the manifest the dashboard widgets come from.
	 */
	private const VERSION_SCHEMA = 'applicationVersion';

	/**
	 * The schemas whose writes drop the cache: the listener registration filters on these.
	 *
	 * @var list<string>
	 */
	public const SCHEMAS = [PublishedApplicationProvider::APPLICATION_SCHEMA, self::VERSION_SCHEMA];

	/**
	 * Constructor.
	 *
	 * @param PublishedApplicationProviderInterface $applications The shared published-Application read.
	 * @param ObjectSchemaSlugResolverInterface     $slugs        Resolves the written object's register and schema.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly PublishedApplicationProviderInterface $applications,
		private readonly ObjectSchemaSlugResolverInterface $slugs,
	) {
	}//end __construct()

	/**
	 * Drop the cache when the written object is a Buildiq Application or one of its versions.
	 *
	 * @param Event $event The OpenRegister object event.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-publish-widgets-to-nc-dashboard/specs/nc-dashboard-widgets/spec.md#requirement-published-applications-are-read-once-per-request
	 */
	#[\Override]
	public function handle(Event $event): void {
		if ($this->isObjectWrite(event: $event) === false) {
			return;
		}

		if ($this->isApplicationOrVersion(event: $event) === false) {
			return;
		}

		$this->applications->invalidate();
	}//end handle()

	/**
	 * Whether the written object is a Buildiq Application or one of its versions.
	 *
	 * The cached read carries each application's production version, so a manifest saved on a
	 * version changes what the dashboard registers just as a write to the application does.
	 *
	 * @param ObjectCreatedEvent|ObjectUpdatedEvent|ObjectDeletedEvent $event The object event.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-11-24-publish-widgets-to-nc-dashboard/specs/nc-dashboard-widgets/spec.md#requirement-published-applications-are-read-once-per-request
	 */
	private function isApplicationOrVersion(ObjectCreatedEvent|ObjectUpdatedEvent|ObjectDeletedEvent $event): bool {
		foreach (self::SCHEMAS as $schemaSlug) {
			if ($this->slugs->isBuildiqSchema(entity: $event->getObject(), schemaSlug: $schemaSlug) === true) {
				return true;
			}
		}

		return false;
	}//end isApplicationOrVersion()

	/**
	 * Whether the event reports a created, updated or deleted OpenRegister object.
	 *
	 * @param Event $event The dispatched event.
	 *
	 * @return bool
	 *
	 * @psalm-assert-if-true ObjectCreatedEvent|ObjectUpdatedEvent|ObjectDeletedEvent $event
	 *
	 * @spec openspec/changes/archive/2026-11-24-publish-widgets-to-nc-dashboard/specs/nc-dashboard-widgets/spec.md#requirement-published-applications-are-read-once-per-request
	 */
	private function isObjectWrite(Event $event): bool {
		return $event instanceof ObjectCreatedEvent
			|| $event instanceof ObjectUpdatedEvent
			|| $event instanceof ObjectDeletedEvent;
	}//end isObjectWrite()
}//end class
