<?php

/**
 * Buildiq ManifestStepApplier
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Applies one planned manifest-mutating step (upsertPage, addWidget,
 * upsertMenuItem) to an in-memory manifest and checks the result against the
 * manifest's caps. Split out of CopilotService, which keeps planning,
 * execution and rollback; nothing here reads or writes a record.
 *
 * @category Service
 * @package  OCA\Buildiq\Service\Copilot
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://buildiq.app
 *
 * @spec openspec/specs/ai-copilot/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service\Copilot;

use OCA\Buildiq\Exception\CopilotException;
use OCA\Buildiq\Support\ManifestEntryList;
use OCA\Buildiq\Support\ManifestPageShape;
use OCA\Buildiq\Support\ManifestWidgetShape;
use OCA\Buildiq\Support\WidgetSpec;

/**
 * Predicts the manifest a plan step produces, without saving anything.
 */
class ManifestStepApplier {
	/**
	 * Apply one manifest-mutating tool step to an in-memory manifest copy.
	 *
	 * @param array<string, mixed> $step Plan step: `tool` id and its `arguments`.
	 * @param array<string, mixed> $manifest Manifest to mutate (copy).
	 *
	 * @return array<string, mixed> The mutated manifest.
	 */
	public function apply(array $step, array $manifest): array {
		$args = (array)($step['arguments'] ?? []);

		return match ((string)($step['tool'] ?? '')) {
			'buildiq.upsertPage' => $this->applyUpsertPage(args: $args, manifest: $manifest),
			'buildiq.addWidget' => $this->applyAddWidget(args: $args, manifest: $manifest),
			'buildiq.upsertMenuItem' => $this->applyUpsertMenuItem(args: $args, manifest: $manifest),
			default => $manifest,
		};
	}//end apply()

	/**
	 * Predict an `upsertPage` step (mirrors UpsertPageHandler's case-insensitive upsert).
	 *
	 * @param array<string, mixed> $args Step arguments.
	 * @param array<string, mixed> $manifest Manifest to mutate (copy).
	 *
	 * @return array<string, mixed>
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ManifestPageShape is a pure shape
	 * builder with no collaborators and no state.
	 */
	private function applyUpsertPage(array $args, array $manifest): array {
		$pageId = (string)($args['pageId'] ?? '');
		// Shared with UpsertPageHandler so the page reviewed and the page
		// stored are the same one.
		$newPage = ManifestPageShape::normalise(page: [
			'id' => $pageId,
			'route' => (string)($args['route'] ?? ''),
			'type' => (string)($args['type'] ?? ''),
			'title' => (string)($args['title'] ?? ''),
			'config' => (array)($args['config'] ?? []),
		]);

		$pages = new ManifestEntryList(entries: (array)($manifest['pages'] ?? []));
		$pages->upsert(entry: $newPage);

		$manifest['pages'] = array_values($pages->entries());
		return $manifest;
	}//end applyUpsertPage()

	/**
	 * Predict an `addWidget` step (mirrors AddWidgetHandler's append-to-page semantics).
	 *
	 * @param array<string, mixed> $args Step arguments.
	 * @param array<string, mixed> $manifest Manifest to mutate (copy).
	 *
	 * @return array<string, mixed>
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ManifestWidgetShape is a pure shape
	 * builder with no collaborators and no state.
	 */
	private function applyAddWidget(array $args, array $manifest): array {
		$pageId = (string)($args['pageId'] ?? '');
		$pages = (array)($manifest['pages'] ?? []);

		$index = self::pageIndex(pages: $pages, pageId: $pageId);
		if ($index !== null) {
			$page = $pages[$index];
			// Shared with AddWidgetHandler so the manifest shown on the review
			// screen and the manifest that gets stored cannot disagree about
			// the widget's id, title or placement.
			[$page] = ManifestWidgetShape::appendTo(
				page: $page,
				spec: new WidgetSpec(
					type: (string)($args['widgetType'] ?? ''),
					config: (array)($args['widgetConfig'] ?? []),
					id: (string)($args['widgetId'] ?? ''),
					title: (string)($args['title'] ?? '')
				)
			);
			$pages[$index] = $page;
		}

		$manifest['pages'] = $pages;
		return $manifest;
	}//end applyAddWidget()

	/**
	 * Predict an `upsertMenuItem` step (mirrors UpsertMenuItemHandler's case-insensitive upsert).
	 *
	 * @param array<string, mixed> $args Step arguments.
	 * @param array<string, mixed> $manifest Manifest to mutate (copy).
	 *
	 * @return array<string, mixed>
	 */
	private function applyUpsertMenuItem(array $args, array $manifest): array {
		$id = (string)($args['id'] ?? '');
		$newItem = [
			'id' => $id,
			'label' => (string)($args['label'] ?? ''),
			'icon' => (string)($args['icon'] ?? ''),
			'route' => (string)($args['route'] ?? ''),
			'order' => (int)($args['order'] ?? 100),
		];

		$menu = new ManifestEntryList(entries: (array)($manifest['menu'] ?? []));
		$menu->upsert(entry: $newItem);

		$manifest['menu'] = array_values($menu->entries());
		return $manifest;
	}//end applyUpsertMenuItem()

	/**
	 * Check a predicted manifest against the H4 caps (256 KB / 100 pages / 30 menu
	 * items / 50 widgets per page — mirrors AbstractToolHandler::checkManifestCaps()).
	 *
	 * @param array<string, mixed> $manifest Predicted manifest.
	 * @param string $pageId Page id touched by the current step (widgets cap), or ''.
	 *
	 * @return string|null Violation message, or null when all caps pass.
	 */
	private function manifestCapViolation(array $manifest, string $pageId): ?string {
		$json = json_encode($manifest);
		if ($json !== false && strlen($json) > (256 * 1024)) {
			return 'Manifest exceeds maximum size of 256 KB.';
		}

		$pages = (array)($manifest['pages'] ?? []);
		if (count($pages) > 100) {
			return 'Manifest exceeds maximum of 100 pages.';
		}

		$menu = (array)($manifest['menu'] ?? []);
		if (count($menu) > 30) {
			return 'Manifest exceeds maximum of 30 menu items.';
		}

		return $this->widgetCapViolation(pages: $pages, pageId: $pageId);
	}//end manifestCapViolation()

	/**
	 * Check the 50-widgets-per-page cap for one page (split out of
	 * {@see manifestCapViolation()} to keep its cyclomatic complexity down).
	 *
	 * @param array<int, mixed> $pages Manifest pages.
	 * @param string $pageId Page id touched by the current step, or ''.
	 *
	 * @return string|null Violation message, or null when the cap passes (or no page is targeted).
	 */
	private function widgetCapViolation(array $pages, string $pageId): ?string {
		if ($pageId === '') {
			return null;
		}

		$index = self::pageIndex(pages: $pages, pageId: $pageId);
		if ($index !== null && count((array)($pages[$index]['config']['widgets'] ?? [])) > 50) {
			return 'Page exceeds maximum of 50 widgets.';
		}

		return null;
	}//end widgetCapViolation()

	/**
	 * Refuse a predicted manifest that breaks a manifest cap.
	 *
	 * @param array<string, mixed> $manifest The predicted manifest.
	 * @param string $pageId The page the step touched, '' for none.
	 *
	 * @return void
	 *
	 * @throws CopilotException (422) When a cap is exceeded.
	 */
	public function assertWithinCaps(array $manifest, string $pageId): void {
		$capMessage = $this->manifestCapViolation(manifest: $manifest, pageId: $pageId);
		if ($capMessage !== null) {
			throw new CopilotException(errorCode: 'plan_invalid', message: $capMessage, httpStatus: 422);
		}
	}//end assertWithinCaps()

	/**
	 * The key of the first page whose id matches, ignoring case, or null when none does.
	 *
	 * @param array<int|string, mixed> $pages Manifest pages.
	 * @param string $pageId The page id.
	 *
	 * @return int|string|null
	 */
	private static function pageIndex(array $pages, string $pageId): int|string|null {
		$pageIdLc = strtolower($pageId);
		foreach ($pages as $index => $page) {
			if (is_array($page) === true && strtolower((string)($page['id'] ?? '')) === $pageIdLc) {
				return $index;
			}
		}

		return null;
	}//end pageIndex()
}//end class
