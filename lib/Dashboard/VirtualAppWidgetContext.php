<?php

/**
 * Buildiq Virtual App Widget Context
 *
 * The collaborators every VirtualAppWidget instance shares, plus the full set
 * of promoted descriptors registered this request. It is a separate object so
 * a widget takes two constructor arguments instead of eight, and so the whole
 * shared half can be built once and handed to N widgets.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Dashboard
 * @package  OCA\Buildiq\Dashboard
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-24-publish-widgets-to-nc-dashboard/specs/nc-dashboard-widgets/spec.md#requirement-the-widget-renders-in-the-nextcloud-panel-chrome
 */

declare(strict_types=1);

namespace OCA\Buildiq\Dashboard;

use OCA\Buildiq\Kernel\Contracts\AppVisibilityResolverInterface;
use OCA\Buildiq\Kernel\Contracts\WidgetItemProjectorInterface;
use OCA\Buildiq\Kernel\Values\WidgetDescriptor;
use OCA\Buildiq\Service\CallerContext;
use OCP\AppFramework\Services\IInitialState;
use OCP\IURLGenerator;

/**
 * Shared collaborators and descriptor set for the promoted widgets.
 */
final class VirtualAppWidgetContext {
	/**
	 * Every promoted descriptor registered this request.
	 *
	 * @var array<int,WidgetDescriptor>
	 */
	private array $descriptors = [];

	/**
	 * The organisation scope and holder of each widget's app, by widget id
	 * (REQ-BQOS-002). Kept here rather than on the descriptor, which is
	 * serialised to the browser.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private array $scopes = [];

	/**
	 * Constructor.
	 *
	 * @param IURLGenerator $urlGenerator URL generator.
	 * @param CallerContext $caller The signed-in user's session, the group manager and the organisation guard.
	 * @param AppVisibilityResolverInterface $visibility Shared per-user visibility check order.
	 * @param WidgetItemProjectorInterface $projector Server-side item projection.
	 * @param IInitialState $initialState Initial state for the browser entry.
	 *
	 * @return void
	 */
	public function __construct(
		public readonly IURLGenerator $urlGenerator,
		public readonly CallerContext $caller,
		public readonly AppVisibilityResolverInterface $visibility,
		public readonly WidgetItemProjectorInterface $projector,
		public readonly IInitialState $initialState,
	) {
	}//end __construct()

	/**
	 * Record a descriptor registered this request.
	 *
	 * @param WidgetDescriptor     $descriptor The promoted widget.
	 * @param array<string, mixed> $scope      Its app's organisation scope and holder; [] for an
	 *                                         app every organisation sees (REQ-BQOS-002).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-publish-widgets-to-nc-dashboard/specs/nc-dashboard-widgets/spec.md#requirement-promoted-widgets-are-registered-with-the-nextcloud-dashboard
	 * @spec openspec/changes/archive/2026-12-05-operate-organisation-scoped-apps/specs/organisation-scoped-apps/spec.md#requirement-a-scoped-app-is-invisible-to-other-organisations-req-bqos-002
	 */
	public function addDescriptor(WidgetDescriptor $descriptor, array $scope = []): void {
		$this->descriptors[] = $descriptor;
		$this->scopes[$descriptor->id] = $scope;
	}//end addDescriptor()

	/**
	 * Every promoted descriptor registered this request.
	 *
	 * @return array<int,WidgetDescriptor>
	 *
	 * @spec openspec/changes/archive/2026-11-24-publish-widgets-to-nc-dashboard/specs/nc-dashboard-widgets/spec.md#requirement-promoted-widgets-are-registered-with-the-nextcloud-dashboard
	 */
	public function descriptors(): array {
		return $this->descriptors;
	}//end descriptors()

	/**
	 * Whether the signed-in user may see this widget.
	 *
	 * The placement's `visibleWhen` expression is deliberately NOT evaluated
	 * here. It reads page context (the loaded object, route params, the page's
	 * own filters) and none of that exists on the Nextcloud dashboard;
	 * evaluating it would mean inventing that context and every answer would
	 * reflect the invented values rather than the author's intent.
	 *
	 * @param WidgetDescriptor $descriptor The promoted widget.
	 *
	 * @return bool True when the widget should be offered and rendered.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publish-widgets-to-nc-dashboard/specs/nc-dashboard-widgets/spec.md#requirement-a-user-only-sees-widgets-they-are-allowed-to-see
	 * @spec openspec/changes/archive/2026-12-05-operate-organisation-scoped-apps/specs/organisation-scoped-apps/spec.md#requirement-a-scoped-app-is-invisible-to-other-organisations-req-bqos-002
	 */
	public function isVisible(WidgetDescriptor $descriptor): bool {
		// Operate-organisation-scoped-apps REQ-BQOS-002: another organisation's
		// scoped app offers no widget, whatever its permissions name.
		if ($this->caller->seesApplication(application: ($this->scopes[$descriptor->id] ?? [])) === false) {
			return false;
		}

		return $this->visibility->isPlacementVisibleToUser(
			appPrincipals: $descriptor->principals,
			roles: $descriptor->roles,
			user: $this->caller->userSession->getUser(),
			groupManager: $this->caller->groupManager
		);
	}//end isVisible()

	/**
	 * The descriptors the signed-in user may see.
	 *
	 * @return array<int,array<string,mixed>> Serialised descriptors.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publish-widgets-to-nc-dashboard/specs/nc-dashboard-widgets/spec.md#requirement-the-widget-renders-in-the-nextcloud-panel-chrome
	 */
	public function visibleDescriptors(): array {
		$visible = [];
		foreach ($this->descriptors as $descriptor) {
			if ($this->isVisible(descriptor: $descriptor) === true) {
				$visible[] = $descriptor->jsonSerialize();
			}
		}

		return $visible;
	}//end visibleDescriptors()
}//end class
