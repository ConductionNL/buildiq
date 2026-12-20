<?php

/**
 * DatabaseManifestBuilder — the pages of an app made from a connected database.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * "Start from a database" makes an app from tables OpenRegister already serves
 * from a database source. The pages follow from the tables, so there is nothing
 * to ask a model: per table one index page (its first eight scalar columns),
 * one detail page and one menu entry, all bound to the database register and
 * the table's schema as they are, never to the version's own register. When the
 * source does not take writes, the pages carry the props that hide the add,
 * edit and delete buttons (REQ-BQDB-002), so the app never offers a write that
 * can only fail. Pure: it reads nothing and writes nothing.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-20-data-external-database-sources/specs/external-database-sources/spec.md#requirement-generate-an-app-from-a-connected-database-req-bqdb-003
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use InvalidArgumentException;

/**
 * Builds a manifest of index, detail and menu entries from database tables.
 *
 * @spec openspec/changes/archive/2026-11-20-data-external-database-sources/specs/external-database-sources/spec.md#requirement-generate-an-app-from-a-connected-database-req-bqdb-003
 */
class DatabaseManifestBuilder {

	/**
	 * The most columns an index page starts with; the maker trims or adds in the column builder.
	 *
	 * @var integer
	 */
	public const MAX_COLUMNS = 8;

	/**
	 * The JSON Schema types an index column can show as a cell.
	 *
	 * @var list<string>
	 */
	private const SCALAR_TYPES = ['string', 'integer', 'number', 'boolean'];

	/**
	 * The manifest for the chosen tables of a database register.
	 *
	 * @param string                           $register The database register's slug.
	 * @param list<array<string, mixed>>       $schemas  The chosen tables: each `{slug, title?, properties?}`, in menu order.
	 * @param bool                             $writable Whether the database's source takes writes.
	 *
	 * @return array{version: string, menu: list<array<string, mixed>>, pages: list<array<string, mixed>>}
	 *
	 * @throws InvalidArgumentException When the register is empty or no table has a slug.
	 *
	 * @spec openspec/changes/archive/2026-11-20-data-external-database-sources/specs/external-database-sources/spec.md#requirement-generate-an-app-from-a-connected-database-req-bqdb-003
	 */
	public function build(string $register, array $schemas, bool $writable): array {
		if (trim($register) === '') {
			throw new InvalidArgumentException('A database register is required.');
		}

		$menu   = [];
		$pages  = [];
		$source = ['register' => $register, 'writable' => $writable];
		foreach ($this->distinctTables(schemas: $schemas) as $table) {
			array_push($pages, ...$this->tablePages(table: $table, source: $source));
			$menu[] = $this->menuEntry(table: $table, order: (10 * (count($menu) + 1)));
		}

		if ($pages === []) {
			throw new InvalidArgumentException('Choose at least one table of the database.');
		}

		return ['version' => '1.0.0', 'menu' => $menu, 'pages' => $pages];
	}//end build()

	/**
	 * The chosen tables that get pages, in menu order.
	 *
	 * A table whose slug gives no route, or the same route as one before it, gets no pages.
	 *
	 * @param list<array<string, mixed>> $schemas The chosen tables.
	 *
	 * @return list<array{schema: array<string, mixed>, slug: string, segment: string, title: string, pageId: string}>
	 *
	 * @spec openspec/changes/archive/2026-11-20-data-external-database-sources/specs/external-database-sources/spec.md#requirement-generate-an-app-from-a-connected-database-req-bqdb-003
	 */
	private function distinctTables(array $schemas): array {
		$tables = [];
		foreach ($schemas as $schema) {
			$slug    = $this->slugOf(schema: $schema);
			$segment = $this->routeSegmentOf(slug: $slug);
			if ($segment === '' || isset($tables[$segment]) === true) {
				continue;
			}

			$tables[$segment] = [
				'schema'  => $schema,
				'slug'    => $slug,
				'segment' => $segment,
				'title'   => $this->titleOf(schema: $schema, slug: $slug),
				'pageId'  => $this->pageIdOf(slug: $slug),
			];
		}

		return array_values($tables);
	}//end distinctTables()

	/**
	 * The index and detail page of one table.
	 *
	 * @param array{schema: array<string, mixed>, slug: string, segment: string, title: string, pageId: string} $table  The table.
	 * @param array{register: string, writable: bool}                                                       $source The register; writable.
	 *
	 * @return list<array<string, mixed>>
	 *
	 * @spec openspec/changes/archive/2026-11-20-data-external-database-sources/specs/external-database-sources/spec.md#requirement-generate-an-app-from-a-connected-database-req-bqdb-003
	 */
	private function tablePages(array $table, array $source): array {
		$binding = ['register' => $source['register'], 'schema' => $table['slug']];

		return [
			$this->indexPage(
				page: $this->tablePage(table: $table, kind: 'Index'),
				binding: $binding,
				columns: $this->columnsOf(schema: $table['schema']),
				writable: $source['writable']
			),
			$this->detailPage(page: $this->tablePage(table: $table, kind: 'Detail'), binding: $binding, writable: $source['writable']),
		];
	}//end tablePages()

	/**
	 * The id, route and title of one table's index or detail page.
	 *
	 * @param array{segment: string, title: string, pageId: string} $table The table.
	 * @param string                                                 $kind  'Index' or 'Detail'.
	 *
	 * @return array{id: string, route: string, title: string}
	 */
	private function tablePage(array $table, string $kind): array {
		$route = '/' . $table['segment'];
		if ($kind === 'Detail') {
			$route .= '/:id';
		}

		return ['id' => $table['pageId'] . $kind, 'route' => $route, 'title' => $table['title']];
	}//end tablePage()

	/**
	 * The menu entry of one table.
	 *
	 * @param array{schema: array<string, mixed>, slug: string, segment: string, title: string, pageId: string} $table The table.
	 * @param int                                                                                             $order The entry's place in the menu.
	 *
	 * @return array{id: string, label: string, route: string, order: int}
	 *
	 * @spec openspec/changes/archive/2026-11-20-data-external-database-sources/specs/external-database-sources/spec.md#requirement-generate-an-app-from-a-connected-database-req-bqdb-003
	 */
	private function menuEntry(array $table, int $order): array {
		return [
			'id' => $table['segment'],
			'label' => $table['title'],
			'route' => $table['pageId'] . 'Index',
			'order' => $order,
		];
	}//end menuEntry()

	/**
	 * An index page over one table.
	 *
	 * @param array{id: string, route: string, title: string} $page     The page's id, route and title.
	 * @param array{register: string, schema: string}         $binding  The register and table.
	 * @param list<string>                                    $columns  The columns to show.
	 * @param bool                                            $writable Whether the source takes writes.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/archive/2026-11-20-data-external-database-sources/specs/external-database-sources/spec.md#requirement-pages-follow-the-databases-write-setting-req-bqdb-002
	 */
	private function indexPage(array $page, array $binding, array $columns, bool $writable): array {
		$config = ['register' => $binding['register'], 'schema' => $binding['schema'], 'columns' => $columns];
		if ($writable === false) {
			$config['showAdd']          = false;
			$config['showEditAction']   = false;
			$config['showDeleteAction'] = false;
		}

		return ['id' => $page['id'], 'route' => $page['route'], 'type' => 'index', 'title' => $page['title'], 'config' => $config];
	}//end indexPage()

	/**
	 * A detail page over one row of a table.
	 *
	 * @param array{id: string, route: string, title: string} $page     The page's id, route and title.
	 * @param array{register: string, schema: string}         $binding  The register and table.
	 * @param bool                                            $writable Whether the source takes writes.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/archive/2026-11-20-data-external-database-sources/specs/external-database-sources/spec.md#requirement-pages-follow-the-databases-write-setting-req-bqdb-002
	 */
	private function detailPage(array $page, array $binding, bool $writable): array {
		$config = ['register' => $binding['register'], 'schema' => $binding['schema']];
		if ($writable === false) {
			$config['showEditAction'] = false;
		}

		return ['id' => $page['id'], 'route' => $page['route'], 'type' => 'detail', 'title' => $page['title'], 'config' => $config];
	}//end detailPage()

	/**
	 * The first eight scalar properties of a table, in the table's order.
	 *
	 * @param array<string, mixed> $schema The table.
	 *
	 * @return list<string>
	 *
	 * @spec openspec/changes/archive/2026-11-20-data-external-database-sources/specs/external-database-sources/spec.md#requirement-generate-an-app-from-a-connected-database-req-bqdb-003
	 */
	private function columnsOf(array $schema): array {
		$properties = ($schema['properties'] ?? []);
		if (is_array($properties) === false) {
			return [];
		}

		return $this->columnNames(properties: $properties);
	}//end columnsOf()

	/**
	 * The names of the properties that make a column, at most MAX_COLUMNS, in order.
	 *
	 * @param array<int|string,mixed> $properties The schema's properties.
	 *
	 * @return array<int,int|string>
	 */
	private function columnNames(array $properties): array {
		$columns = [];
		foreach ($properties as $name => $property) {
			if ($this->isColumn(name: $name, property: $property) === false) {
				continue;
			}

			$columns[] = $name;
			if (count($columns) === self::MAX_COLUMNS) {
				break;
			}
		}

		return $columns;
	}//end columnNames()

	/**
	 * Whether a property becomes a column: a named, scalar property.
	 *
	 * @param mixed $name     The property name.
	 * @param mixed $property The property.
	 *
	 * @return bool True for a column.
	 *
	 * @psalm-assert-if-true non-empty-string $name
	 */
	private function isColumn(mixed $name, mixed $property): bool {
		return is_string($name) === true && $name !== '' && is_array($property) === true && $this->isScalar(property: $property) === true;
	}//end isColumn()

	/**
	 * Whether a property shows as a single cell: a scalar type, or a nullable one.
	 *
	 * @param array<string, mixed> $property The property.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-11-20-data-external-database-sources/specs/external-database-sources/spec.md#requirement-generate-an-app-from-a-connected-database-req-bqdb-003
	 */
	private function isScalar(array $property): bool {
		$type = ($property['type'] ?? null);
		if (is_string($type) === true) {
			return in_array($type, self::SCALAR_TYPES, true);
		}

		if (is_array($type) === false) {
			return false;
		}

		$types = array_values(array_diff($type, ['null']));

		return count($types) === 1 && in_array($types[0], self::SCALAR_TYPES, true);
	}//end isScalar()

	/**
	 * A table's slug.
	 *
	 * @param mixed $schema The table.
	 *
	 * @return string The slug, or '' when there is none.
	 *
	 * @spec openspec/changes/archive/2026-11-20-data-external-database-sources/specs/external-database-sources/spec.md#requirement-generate-an-app-from-a-connected-database-req-bqdb-003
	 */
	private function slugOf(mixed $schema): string {
		if (is_array($schema) === false || is_string($schema['slug'] ?? null) === false) {
			return '';
		}

		return trim($schema['slug']);
	}//end slugOf()

	/**
	 * A table's title: its own, or its slug in words with a capital ("permit_applications" is "Permit applications").
	 *
	 * @param array<string, mixed> $schema The table.
	 * @param string               $slug   Its slug.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/archive/2026-11-20-data-external-database-sources/specs/external-database-sources/spec.md#requirement-generate-an-app-from-a-connected-database-req-bqdb-003
	 */
	private function titleOf(array $schema, string $slug): string {
		$title = ($schema['title'] ?? null);
		if (is_string($title) === true && trim($title) !== '') {
			return trim($title);
		}

		return ucfirst(trim((string) preg_replace('/[\s_\-.]+/', ' ', $slug)));
	}//end titleOf()

	/**
	 * A page id from a slug: its words in PascalCase ("permit_applications" is "PermitApplications").
	 *
	 * @param string $slug The table's slug.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/archive/2026-11-20-data-external-database-sources/specs/external-database-sources/spec.md#requirement-generate-an-app-from-a-connected-database-req-bqdb-003
	 */
	private function pageIdOf(string $slug): string {
		$words = preg_split('/[^A-Za-z0-9]+/', $slug, -1, PREG_SPLIT_NO_EMPTY);
		if ($words === false) {
			$words = [];
		}

		return implode('', array_map(static fn (string $word): string => ucfirst($word), $words));
	}//end pageIdOf()

	/**
	 * A route segment from a slug: lower case, words joined by hyphens.
	 *
	 * @param string $slug The table's slug.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/archive/2026-11-20-data-external-database-sources/specs/external-database-sources/spec.md#requirement-generate-an-app-from-a-connected-database-req-bqdb-003
	 */
	private function routeSegmentOf(string $slug): string {
		return trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($slug)), '-');
	}//end routeSegmentOf()
}//end class
