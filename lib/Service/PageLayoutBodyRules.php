<?php

/**
 * Page Layout Body Rules
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * What a layout's BODY has to satisfy to be renderable at all: the kinds a tab
 * may be and the reference each kind needs, the widths the grid knows, the
 * operators a display condition may use, and the upload fields a person can
 * actually fill.
 *
 * These sit apart from PageLayoutValidator, which answers a different question:
 * whether this layout may exist beside the ones already stored, for this
 * audience, under this identity. One is about the shape of a page, the other
 * about the place of a layout in a register.
 *
 * Every rule here REFUSES rather than warns, because each names something that
 * cannot render: a tab kind nothing draws, a width the grid reads as zero, an
 * operator nothing evaluates, a hidden field with no default. A layout that
 * saved and then rendered blank is the failure these prevent.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/page-layout-per-type/spec.md (REQ-OBPL-004, REQ-OBPL-005, REQ-OBPL-009)
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use InvalidArgumentException;

/**
 * Refuses a layout body that cannot render.
 *
 * @spec openspec/specs/page-layout-per-type/spec.md (REQ-OBPL-004)
 */
final class PageLayoutBodyRules {
	/**
	 * The kinds a tab may be.
	 *
	 * @var array<int, string>
	 */
	public const TAB_KINDS = ['leaf', 'widgets', 'fieldGroup', 'relatedList'];

	/**
	 * The widths the grid knows.
	 *
	 * @var array<int, string>
	 */
	public const WIDGET_WIDTHS = ['small', 'medium', 'large', 'extraLarge'];

	/**
	 * How visible an upload field is.
	 *
	 * @var array<int, string>
	 */
	public const VISIBILITIES = ['editable', 'readOnly', 'hidden'];

	/**
	 * The operators a display condition may use.
	 *
	 * @var array<int, string>
	 */
	public const CONDITION_OPERATORS = ['equals', 'notEquals', 'isEmpty', 'isNotEmpty', 'contains'];

	/**
	 * Where a case type's task list may be shown (REQ-BQTP-001).
	 *
	 * @var array<int, string>
	 */
	public const PANEL_PLACEMENTS = ['side', 'tab', 'none'];

	/**
	 * The refusal per tab kind when the tab does not say what it shows.
	 *
	 * @var array<string, string>
	 */
	private const MISSING_REFERENCE = [
		'leaf' => '%s is a leaf tab with no leaf id, so it would render an empty panel and no error.',
		'fieldGroup' => '%s is a field group with no fields in it.',
		'relatedList' => '%s is a related list that does not say which register and schema to list.',
	];


	/**
	 * Refuse a tab whose kind is unknown, or that is missing the reference its
	 * kind needs (REQ-OBPL-004).
	 *
	 * @param array<string, mixed> $layout The layout.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When a tab is not renderable.
	 *
	 * @spec openspec/specs/page-layout-per-type/spec.md (REQ-OBPL-004)
	 */
	public function assertTabs(array $layout): void {
		foreach (($layout['tabs'] ?? []) as $tab) {
			if (is_array($tab) === false) {
				continue;
			}

			$label = (string)($tab['label'] ?? 'a tab');

			$this->assertTabKind(tab: $tab, label: $label);
			$this->assertWidgetList(widgets: ($tab['widgets'] ?? []), where: $label);
		}
	}//end assertTabs()

	/**
	 * Refuse one tab whose kind is unknown or under-specified.
	 *
	 * @param array<string, mixed> $tab The tab.
	 * @param string $label The tab's label, for the message.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the tab is not renderable.
	 *
	 * @spec openspec/specs/page-layout-per-type/spec.md (REQ-OBPL-004)
	 */
	private function assertTabKind(array $tab, string $label): void {
		$kind = (string)($tab['kind'] ?? '');

		if (in_array($kind, self::TAB_KINDS, true) === false) {
			throw new InvalidArgumentException(
				sprintf('%s has an unknown kind "%s"; expected one of %s.', $label, $kind, implode(', ', self::TAB_KINDS))
			);
		}

		$this->assertTabReference(tab: $tab, kind: $kind, label: $label);
	}//end assertTabKind()

	/**
	 * Refuse a tab of a known kind that is missing what that kind needs to draw.
	 *
	 * @param array<string, mixed> $tab The tab.
	 * @param string $kind The tab's kind, already known to be one of TAB_KINDS.
	 * @param string $label The tab's label, for the message.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the reference is missing.
	 *
	 * @spec openspec/specs/page-layout-per-type/spec.md (REQ-OBPL-004)
	 */
	private function assertTabReference(array $tab, string $kind, string $label): void {
		$missing = [
			'leaf' => self::lacksLeaf(tab: $tab),
			'fieldGroup' => self::lacksFields(tab: $tab),
			'relatedList' => self::lacksRelatedTarget(tab: $tab),
		];
		if (($missing[$kind] ?? false) === true) {
			throw new InvalidArgumentException(sprintf(self::MISSING_REFERENCE[$kind], $label));
		}
	}//end assertTabReference()

	/**
	 * Whether a leaf tab names no leaf id.
	 *
	 * @param array<string, mixed> $tab The tab.
	 *
	 * @return bool True when the leaf id is missing.
	 */
	private static function lacksLeaf(array $tab): bool {
		return (string)($tab['ref'] ?? '') === '';
	}//end lacksLeaf()

	/**
	 * Whether a field-group tab has no fields.
	 *
	 * @param array<string, mixed> $tab The tab.
	 *
	 * @return bool True when there are no fields.
	 */
	private static function lacksFields(array $tab): bool {
		return is_array($tab['fields'] ?? null) === false || $tab['fields'] === [];
	}//end lacksFields()

	/**
	 * Whether a related-list tab does not say which register and schema to list.
	 *
	 * @param array<string, mixed> $tab The tab.
	 *
	 * @return bool True when the register or the schema is missing.
	 */
	private static function lacksRelatedTarget(array $tab): bool {
		return (string)($tab['relatedRegister'] ?? '') === '' || (string)($tab['relatedSchema'] ?? '') === '';
	}//end lacksRelatedTarget()

	/**
	 * Validate the page-level widget grid.
	 *
	 * @param array<string, mixed> $layout The layout.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When a widget is not renderable.
	 *
	 * @spec openspec/specs/page-layout-per-type/spec.md (REQ-OBPL-005)
	 */
	public function assertWidgets(array $layout): void {
		$this->assertWidgetList(widgets: ($layout['widgets'] ?? []), where: 'the page');
	}//end assertWidgets()

	/**
	 * Refuse a widget with a width the grid does not know, or a condition with an
	 * operator nothing evaluates (REQ-OBPL-005, REQ-OBPL-006).
	 *
	 * @param mixed $widgets The widget list.
	 * @param string $where Where the widgets sit, for the message.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When a widget is not renderable.
	 *
	 * @spec openspec/specs/page-layout-per-type/spec.md (REQ-OBPL-005, REQ-OBPL-006)
	 */
	public function assertWidgetList(mixed $widgets, string $where): void {
		if (is_array($widgets) === false) {
			return;
		}

		foreach ($widgets as $widget) {
			if (is_array($widget) === true) {
				$this->assertWidget(widget: $widget, where: $where);
			}
		}
	}//end assertWidgetList()

	/**
	 * Refuse one widget without an id, with an unknown width, or with a
	 * condition nothing evaluates.
	 *
	 * @param array<string, mixed> $widget The widget.
	 * @param string               $where  Where the widget sits, for the message.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the widget is not renderable.
	 */
	private function assertWidget(array $widget, string $where): void {
		$id = (string)($widget['id'] ?? '');
		if ($id === '') {
			throw new InvalidArgumentException(sprintf('A widget on %s does not say which widget it is.', $where));
		}

		self::assertWidth(widgetId: $id, width: (string)($widget['width'] ?? 'medium'));
		foreach (($widget['conditions'] ?? []) as $condition) {
			if (is_array($condition) === true) {
				self::assertOperator(widgetId: $id, operator: (string)($condition['operator'] ?? ''));
			}
		}
	}//end assertWidget()

	/**
	 * Refuse a width the grid does not know: it renders at zero, which looks
	 * exactly like a widget that failed to load.
	 *
	 * @param string $widgetId The widget, for the message.
	 * @param string $width    The widget's width.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the grid does not know the width.
	 */
	private static function assertWidth(string $widgetId, string $width): void {
		if (in_array($width, self::WIDGET_WIDTHS, true) === true) {
			return;
		}

		throw new InvalidArgumentException(
			sprintf('"%s" has width "%s"; the grid knows %s.', $widgetId, $width, implode(', ', self::WIDGET_WIDTHS))
		);
	}//end assertWidth()

	/**
	 * Refuse a condition operator nothing evaluates.
	 *
	 * @param string $widgetId The widget the condition is on, for the message.
	 * @param string $operator The condition's operator.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When nothing evaluates the operator.
	 */
	private static function assertOperator(string $widgetId, string $operator): void {
		if (in_array($operator, self::CONDITION_OPERATORS, true) === true) {
			return;
		}

		throw new InvalidArgumentException(
			sprintf(
				'"%s" has a condition with operator "%s", which nothing evaluates; expected one of %s.',
				$widgetId,
				$operator,
				implode(', ', self::CONDITION_OPERATORS)
			)
		);
	}//end assertOperator()

	/**
	 * Refuse a hidden upload field with no default: it can never be filled, so
	 * every document on this type is stored missing it (REQ-OBPL-009).
	 *
	 * @param array<string, mixed> $layout The layout.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When such a field exists.
	 *
	 * @spec openspec/specs/page-layout-per-type/spec.md (REQ-OBPL-009)
	 */
	public function assertUploadFields(array $layout): void {
		foreach (($layout['uploadFields'] ?? []) as $field) {
			if (is_array($field) === false) {
				continue;
			}

			$name = (string)($field['field'] ?? '');
			$visibility = (string)($field['visibility'] ?? 'editable');

			if (in_array($visibility, self::VISIBILITIES, true) === false) {
				throw new InvalidArgumentException(
					sprintf('"%s" has visibility "%s"; expected one of %s.', $name, $visibility, implode(', ', self::VISIBILITIES))
				);
			}

			if ($visibility === 'hidden' && (string)($field['default'] ?? '') === '') {
				throw new InvalidArgumentException(
					sprintf('"%s" is hidden with no default, so nothing can ever fill it. Give it a default or make it read-only.', $name)
				);
			}
		}
	}//end assertUploadFields()
	/**
	 * Refuse a task panel with an unknown placement, or one that names a tab
	 * the layout does not declare (REQ-BQTP-001, REQ-BQTP-002).
	 *
	 * The panel names tabs by id, so a relabelled tab keeps it; a removed tab
	 * makes the save fail with the id named, rather than the panel quietly
	 * vanishing from that tab. An override is checked for its placement only:
	 * its tabs are the base's, merged at read time, and this layer alone cannot
	 * tell which ids exist.
	 *
	 * @param array<string, mixed> $layout The layout.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the panel is not one a consumer can place.
	 *
	 * @spec openspec/specs/page-layout-task-panel/spec.md (REQ-BQTP-001, REQ-BQTP-002)
	 */
	public function assertTaskPanel(array $layout): void {
		$panel = self::checkedPanel(layout: $layout);
		$delta = ($layout['layoutDelta'] ?? null);
		if ($panel === null || (is_array($delta) === true && $delta !== [])) {
			return;
		}

		$this->assertPanelTabs(layout: $layout, panel: $panel);
	}//end assertTaskPanel()

	/**
	 * The layout's task panel once its shape and placement are checked, or null when it declares none.
	 *
	 * @param array<string, mixed> $layout The layout.
	 *
	 * @return array<string, mixed>|null
	 *
	 * @throws InvalidArgumentException When the panel is not one a consumer can place.
	 */
	private static function checkedPanel(array $layout): ?array {
		$taskList = ($layout['taskList'] ?? null);
		if (is_array($taskList) === false || array_key_exists('panel', $taskList) === false) {
			return null;
		}

		return self::placedPanel(panel: $taskList['panel']);
	}//end checkedPanel()

	/**
	 * The panel when it is an object with a placement a consumer can place.
	 *
	 * @param mixed $panel The declared task panel.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws InvalidArgumentException When it is not an object or names an unknown placement.
	 */
	private static function placedPanel(mixed $panel): array {
		if (is_array($panel) === false) {
			throw new InvalidArgumentException('The task panel has to be an object with a placement.');
		}

		$placement = (string)($panel['placement'] ?? '');
		if (in_array($placement, self::PANEL_PLACEMENTS, true) === false) {
			throw new InvalidArgumentException(
				sprintf('The task panel has an unknown placement "%s"; expected one of %s.', $placement, implode(', ', self::PANEL_PLACEMENTS))
			);
		}

		return $panel;
	}//end placedPanel()

	/**
	 * Refuse a task panel that names a tab the layout no longer declares.
	 *
	 * @param array<string,mixed> $layout The page layout.
	 * @param array<string,mixed> $panel  The task panel.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException Naming the missing tab.
	 */
	private function assertPanelTabs(array $layout, array $panel): void {
		$declared = $this->tabIds(layout: $layout);
		foreach ((array)($panel['tabs'] ?? []) as $tabId) {
			if (in_array((string)$tabId, $declared, true) === false) {
				throw new InvalidArgumentException(
					sprintf('The task panel names a tab that no longer exists: "%s".', (string)$tabId)
				);
			}
		}
	}//end assertPanelTabs()

	/**
	 * The ids of the tabs a layout declares.
	 *
	 * @param array<string, mixed> $layout The layout.
	 *
	 * @return array<int, string> The ids.
	 */
	private function tabIds(array $layout): array {
		$ids = [];
		foreach ((array)($layout['tabs'] ?? []) as $tab) {
			if (is_array($tab) === true && (string)($tab['id'] ?? '') !== '') {
				$ids[] = (string)$tab['id'];
			}
		}

		return $ids;
	}//end tabIds()
}//end class
