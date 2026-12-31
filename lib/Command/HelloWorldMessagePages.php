<?php

/**
 * The create and detail pages of the seeded hello-world app's manifest.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Command
 * @package  OCA\Buildiq\Command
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

namespace OCA\Buildiq\Command;

use stdClass;

/**
 * Builds the manifest pages the hello-world fixture seeds over its `hello-message` schema.
 *
 * @spec openspec/specs/unified-app-model/spec.md
 */
final class HelloWorldMessagePages {

	/**
	 * The create-message form page.
	 *
	 * @param string $registerSlug Register the form writes to.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/specs/unified-app-model/spec.md
	 */
	public function createPage(string $registerSlug): array {
		return [
			'id' => 'MessageCreate',
			'route' => '/messages/new',
			'type' => 'form',
			'title' => 'New message',
			'config' => [
				'register' => $registerSlug,
				'schema' => 'hello-message',
				'mode' => 'create',
				// `fields[]` is REQUIRED for a form page:
				// validateManifest() rejects a form page whose config has
				// no non-empty fields[] with "form pages must declare a
				// non-empty fields[] array" (manifest-form-page-type
				// REQ-MFPT-*). Each entry needs key + label + a type from
				// the closed enum (boolean|number|string|enum|password|json).
				//
				// Omitting it meant the SEEDED example app shipped a
				// manifest that fails the app's own validator, and because
				// the page designer gates Save on `validatorErrors.length
				// === 0`, "Save & open preview" was permanently DISABLED
				// for hello-world — nobody could save any page edit to the
				// one app every new user starts from. It also blocked three
				// page-editor-coverage specs, which reached Save and found
				// it disabled for a page they had configured correctly.
				//
				// Mirrors the index page's columns and the sample messages,
				// which both use `title` + `body`.
				'fields' => $this->messageFormFields(),
				'submitEndpoint' => '/index.php/apps/openregister/api/objects/' . $registerSlug . '/hello-message',
			],
		];
	}//end createPage()

	/**
	 * The fields of the create-message form: a title and a body.
	 *
	 * @return array<int, array<string, string>>
	 */
	private function messageFormFields(): array {
		return [
			['key' => 'title', 'label' => 'Title', 'type' => 'string'],
			['key' => 'body', 'label' => 'Body', 'type' => 'string'],
		];
	}//end messageFormFields()

	/**
	 * The `MessageDetail` page, with its body grid EJECTED on purpose.
	 *
	 * ⚠️ AN AUTO-BODY DETAIL PAGE LOSES ITS DATA WIDGET ON A LOST RACE.
	 *
	 * A `type: detail` page with no widgets/layout takes nc-vue's auto-body
	 * path. `CnDetailPage` fires `Promise.all([fetchObject(), fetchSchema()])`,
	 * but `shouldRenderAutoBody` flips as soon as the OBJECT lands — it does
	 * not wait for the schema — the watcher materialises the grid EXACTLY
	 * ONCE, and `materializeAutoBody()` DROPS the Data widget when
	 * `currentSchema` is still null. Nothing rebuilds it when the schema
	 * arrives, and `fetchSchema` fails silently, so there is no error state
	 * either: the page renders its header and "Related" and simply has no data
	 * on it.
	 *
	 * Measured in CI (job 95207190738, playwright-traces): the object response
	 * completed at 16.171 s and the schema at 16.181 s — ten milliseconds
	 * apart, object first — and the captured page snapshot has no Data widget.
	 * That is the whole of the builder-host "detail page must render the seeded
	 * body text" failure. It passes on a developer box because the schema
	 * usually wins the race.
	 *
	 * Ejecting the default grid takes the explicit-grid path instead
	 * (`hasGridLayout` wins over the auto-body), where the widget's schema
	 * arrives through `CnPageRenderer`'s read-through detail context and fills
	 * in reactively. The shape below is byte-for-byte nc-vue's own
	 * `defaultDetailGrid()`, which is also exactly what Buildiq's edit button
	 * writes the moment anyone edits this page — so this changes no pixels, it
	 * only removes the race.
	 *
	 * The underlying nc-vue defect is NOT fixed by this: any other auto-body
	 * detail page still has it.
	 *
	 * @param string $registerSlug Register the page and its Data widget read from.
	 *
	 * @return array<string, mixed> The manifest page definition.
	 *
	 * @spec openspec/specs/openbuild-page-designer/spec.md
	 */
	public function detailPage(string $registerSlug): array {
		return [
			'id' => 'MessageDetail',
			'route' => '/messages/:id',
			'type' => 'detail',
			'title' => 'Message',
			'config' => [
				'register' => $registerSlug,
				'schema' => 'hello-message',
				'widgets' => $this->messageDetailWidgets(registerSlug: $registerSlug),
				'layout' => $this->messageDetailLayout(),
			],
		];
	}//end detailPage()

	/**
	 * The widgets of the message detail page: the data grid and the related list.
	 *
	 * @param string $registerSlug Register the Data widget reads from.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function messageDetailWidgets(string $registerSlug): array {
		return [$this->detailDataWidget(registerSlug: $registerSlug), $this->detailRelatedWidget()];
	}//end messageDetailWidgets()

	/**
	 * The detail page's Data widget over the seeded schema.
	 *
	 * @param string $registerSlug Register the widget reads from.
	 *
	 * @return array<string, mixed>
	 */
	private function detailDataWidget(string $registerSlug): array {
		return [
			'id' => 'data',
			'widgetId' => 'data',
			'type' => 'data',
			'title' => 'Data',
			'content' => [
				'register' => $registerSlug,
				'schema' => 'hello-message',
				'columns' => 3,
				'overrides' => new stdClass(),
			],
		];
	}//end detailDataWidget()

	/**
	 * The detail page's Related widget.
	 *
	 * @return array<string, mixed>
	 */
	private function detailRelatedWidget(): array {
		return [
			'id' => 'related',
			'widgetId' => 'related',
			'type' => 'related',
			'title' => 'Related',
			'content' => ['title' => '', 'groups' => []],
		];
	}//end detailRelatedWidget()

	/**
	 * The grid placement of the message detail page's widgets.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function messageDetailLayout(): array {
		return [
			['id' => 'data', 'widgetId' => 'data', 'gridX' => 0, 'gridY' => 0, 'gridWidth' => 12, 'gridHeight' => 6, 'showTitle' => false],
			['id' => 'related', 'widgetId' => 'related', 'gridX' => 0, 'gridY' => 6, 'gridWidth' => 12, 'gridHeight' => 5, 'showTitle' => false],
		];
	}//end messageDetailLayout()
}//end class
