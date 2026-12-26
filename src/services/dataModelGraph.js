/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * Maps OpenRegister's register model (`GET /api/registers/{id}/model`) onto
 * the nodes and edges `CnGraphCanvas` draws, and onto the rows of the table
 * that lists the same picture for keyboard and screen-reader users.
 *
 * OpenRegister resolves every reference and decides which external schema
 * the caller may read; this module only draws what it is given. It keeps no
 * state and lays the boxes out left to right on every call: a schema that
 * nothing links to starts a column, each relation moves its target one
 * column further, and schemas outside the register stand in a last column
 * at the edge.
 *
 * @spec openspec/changes/archive/2026-11-24-data-model-diagram/specs/data-model-diagram/spec.md
 */

/** The node type every schema box is drawn as. */
export const SCHEMA_NODE_TYPE = 'schema'

/** How many fields a box lists before it says "and N more". */
export const FIELD_LIMIT = 12

/** Above this many schemas the boxes start folded to their titles. */
export const FOLD_THRESHOLD = 50

/** Horizontal distance between two columns. */
const COLUMN_WIDTH = 320

/** Vertical room per box: a title line plus one line per listed field. */
const ROW_HEADER = 56
const ROW_FIELD = 20
const ROW_GAP = 32

/**
 * A non-empty string, or null.
 *
 * @param {unknown} value Any value.
 * @return {string|null} The string, or null.
 */
function text(value) {
	return typeof value === 'string' && value !== '' ? value : null
}

/**
 * The marker a relation carries: `n` for many, `1` otherwise.
 *
 * @param {string} cardinality `one` or `many` as the model states it.
 * @return {string} `1` or `n`.
 */
export function cardinalityMarker(cardinality) {
	return cardinality === 'many' ? 'n' : '1'
}

/**
 * The model's nodes and edges, with anything malformed left out.
 *
 * @param {object|null} model The model response.
 * @return {{nodes: Array<object>, edges: Array<object>}} The clean model.
 */
function cleanModel(model) {
	const rawNodes = model && Array.isArray(model.nodes) ? model.nodes : []
	const rawEdges = model && Array.isArray(model.edges) ? model.edges : []
	const nodes = rawNodes.filter(
		(node) =>
			node && (typeof node.id === 'string' || typeof node.id === 'number'),
	)
	const edges = rawEdges.filter(
		(edge) =>
			edge
			&& (typeof edge.from === 'string' || typeof edge.from === 'number')
			&& text(edge.property) !== null,
	)
	return { nodes, edges }
}

/**
 * The column of each internal schema: a schema nothing links to starts at
 * column 0 and each relation moves its target at least one column right of
 * its source (topological layering). Schemas left in a cycle keep the column
 * a placed source gave them, or 0.
 *
 * @param {Array<string>} ids The internal schema ids, in model order.
 * @param {Array<{from: string, to: string}>} links Links between internal schemas.
 * @return {Map<string, number>} Column per id.
 */
function columnsOf(ids, links) {
	const incoming = new Map(ids.map((id) => [id, 0]))
	const outgoing = new Map(ids.map((id) => [id, []]))
	for (const link of links) {
		if (link.from === link.to) {
			continue
		}
		incoming.set(link.to, incoming.get(link.to) + 1)
		outgoing.get(link.from).push(link.to)
	}

	const column = new Map()
	const queue = ids.filter((id) => incoming.get(id) === 0)
	queue.forEach((id) => column.set(id, 0))
	while (queue.length > 0) {
		const id = queue.shift()
		for (const to of outgoing.get(id)) {
			column.set(to, Math.max(column.get(to) ?? 0, column.get(id) + 1))
			incoming.set(to, incoming.get(to) - 1)
			if (incoming.get(to) === 0) {
				queue.push(to)
			}
		}
	}
	for (const id of ids) {
		if (!column.has(id)) {
			column.set(id, 0)
		}
	}
	return column
}

/**
 * The height a box takes on the canvas.
 *
 * @param {object} data The node data.
 * @return {number} Height in pixels.
 */
function boxHeight(data) {
	if (data.folded) {
		return ROW_HEADER
	}
	const lines = data.fields.length + (data.more > 0 ? 1 : 0)
	return ROW_HEADER + lines * ROW_FIELD
}

/**
 * Map a register model onto the diagram's nodes, edges and table rows.
 *
 * @param {object|null} model OpenRegister's `{nodes, edges}` for a register.
 * @param {object} [options] Options.
 * @param {number} [options.foldAbove] Fold boxes when there are more schemas than this.
 * @param {string} [options.untitled] The label of a schema the caller may not read.
 * @return {{nodes: Array<object>, edges: Array<object>, relations: Array<object>, unlinked: Array<object>, folded: boolean}}
 *   Canvas nodes and edges, the relation rows and the schemas without relations.
 *
 * @spec openspec/changes/archive/2026-11-24-data-model-diagram/tasks.md#T01
 */
export function toDiagram(model, options = {}) {
	const foldAbove = options.foldAbove ?? FOLD_THRESHOLD
	const untitled = options.untitled ?? ''
	const { nodes: rawNodes, edges: rawEdges } = cleanModel(model)
	const internalCount = rawNodes.filter((node) => node.external !== true).length
	const folded = internalCount > foldAbove

	const byId = new Map()
	for (const node of rawNodes) {
		byId.set(String(node.id), schemaBox(node, { folded, untitled }))
	}
	const { edges, relations, linked } = diagramEdges(rawEdges, {
		byId,
		view: { folded, untitled },
	})
	const { nodes, internal } = layOut(byId, edges)
	const unlinked = internal.filter((n) => !linked.has(n.id))
	return { nodes, edges, relations, unlinked, folded }
}

/**
 * One schema box of the model.
 *
 * @param {object} node A node of the model.
 * @param {{folded: boolean, untitled: string}} view Whether boxes are folded and the label of an unreadable one.
 * @return {object} The box.
 */
function schemaBox(node, view) {
	const id = String(node.id)
	const readable = node.readable !== false
	const names = readable ? boxNames(node, id) : { slug: null, title: null }
	return {
		id,
		...names,
		label: names.title === null ? view.untitled : names.title,
		external: node.external === true,
		readable,
		dangling: false,
		...shownFields(readable ? boxFields(node) : [], view.folded),
		folded: view.folded,
	}
}

/**
 * The fields a box shows and how many more it leaves out; a folded box shows none.
 *
 * @param {Array<object>} fields The schema's fields.
 * @param {boolean} folded Whether the box is folded.
 * @return {{fields: Array<object>, more: number}} The shown fields and the count left out.
 */
function shownFields(fields, folded) {
	if (folded) {
		return { fields: [], more: 0 }
	}
	return {
		fields: fields.slice(0, FIELD_LIMIT),
		more: Math.max(0, fields.length - FIELD_LIMIT),
	}
}

/**
 * The slug and title of a readable schema, falling back to its slug and then its id.
 *
 * @param {object} node A readable node of the model.
 * @param {string} id The node id as a string.
 * @return {{slug: string, title: string}} The slug and title.
 */
function boxNames(node, id) {
	const slug = text(node.slug) || id
	return { slug, title: text(node.title) || slug }
}

/**
 * The named fields of a readable schema, each with its type.
 *
 * @param {object} node A readable node of the model.
 * @return {Array<{name: string, type: string}>} The fields.
 */
function boxFields(node) {
	const properties = Array.isArray(node.properties) ? node.properties : []
	return properties
		.filter((p) => p && text(p.name) !== null)
		.map((p) => ({ name: p.name, type: text(p.type) || '' }))
}

/**
 * A box outside the model: an untitled edge box, or one named after a broken reference.
 *
 * @param {{id: string, reference: string|null}} outside The box id, and the reference as written (null for an untitled box).
 * @param {{folded: boolean, untitled: string}} view Whether boxes are folded and the label of an unreadable one.
 * @return {object} The box.
 */
function outsideBox(outside, view) {
	const dangling = outside.reference !== null
	return {
		id: outside.id,
		slug: null,
		title: outside.reference,
		label: dangling ? outside.reference : view.untitled,
		external: true,
		readable: false,
		dangling,
		fields: [],
		more: 0,
		folded: view.folded,
	}
}

/**
 * The edges and relation rows of the model; adds the boxes an edge needs to `boxes.byId`.
 *
 * @param {Array<object>} rawEdges The edges of the model.
 * @param {{byId: Map<string, object>, view: {folded: boolean, untitled: string}}} boxes The boxes by id, and whether they are folded and the label of an unreadable one.
 * @return {{edges: Array<object>, relations: Array<object>, linked: Set<string>}} The edges, relation rows and linked ids.
 */
function diagramEdges(rawEdges, boxes) {
	const state = { ...boxes, edges: [], relations: [], linked: new Set() }
	rawEdges.forEach((edge, index) => addEdge(state, { edge, index }))
	return { edges: state.edges, relations: state.relations, linked: state.linked }
}

/**
 * Add one edge of the model to the diagram's edges and relation rows, when its source is a box.
 *
 * @param {object} state The boxes, the view, and the edges, relations and linked ids collected so far.
 * @param {{edge: object, index: number}} item The edge and its position in the model.
 * @return {void}
 */
function addEdge(state, item) {
	const edge = item.edge
	const from = String(edge.from)
	if (!state.byId.has(from)) {
		return
	}
	const dangling = isDangling(edge)
	const to = edgeTarget(edge, { dangling, byId: state.byId, view: state.view })
	state.linked.add(from).add(to)
	const id = `e${item.index}:${from}:${edge.property}`
	const link = { id, from, to, dangling, ...edgeLabel(edge) }
	state.edges.push(canvasEdge(edge, link))
	state.relations.push(relationRow(state.byId, link))
}

/**
 * Whether an edge points at nothing.
 *
 * @param {object} edge The edge of the model.
 * @return {boolean} True when the reference resolves to nothing.
 */
function isDangling(edge) {
	return edge.dangling === true || edge.to === null || edge.to === undefined
}

/**
 * The cardinality, marker, inverse and label of an edge.
 *
 * @param {object} edge The edge of the model.
 * @return {{property: string, cardinality: string, marker: string, inverse: string|null, label: string}} The edge's label parts.
 */
function edgeLabel(edge) {
	const cardinality = edge.cardinality === 'many' ? 'many' : 'one'
	const marker = cardinalityMarker(cardinality)
	const inverse = text(edge.inverse)
	const label = inverse
		? `${edge.property} / ${inverse} (${marker})`
		: `${edge.property} (${marker})`
	return { property: edge.property, cardinality, marker, inverse, label }
}

/**
 * The canvas edge for one link.
 *
 * @param {object} edge The edge of the model.
 * @param {object} link The link's id, ends, dangling flag and label parts.
 * @return {object} The canvas edge.
 */
function canvasEdge(edge, link) {
	return {
		id: link.id,
		source: link.from,
		target: link.to,
		label: link.label,
		data: edgeData(edge, link),
	}
}

/**
 * The data a canvas edge carries for its label and its accessible name.
 *
 * @param {object} edge The edge of the model.
 * @param {object} link The link's dangling flag and label parts.
 * @return {object} The edge data.
 */
function edgeData(edge, link) {
	return {
		property: link.property,
		inverse: link.inverse,
		cardinality: link.cardinality,
		marker: link.marker,
		dangling: link.dangling,
		source: text(edge.source) || 'property',
		labelAriaLabel: link.label,
	}
}

/**
 * The relation table row for one link.
 *
 * @param {Map<string, object>} byId The boxes by id.
 * @param {object} link The link's id, ends and label parts.
 * @return {object} The relation row.
 */
function relationRow(byId, link) {
	return {
		id: link.id,
		from: byId.get(link.from),
		property: link.property,
		inverse: link.inverse,
		to: byId.get(link.to),
		cardinality: link.cardinality,
	}
}

/**
 * The id an edge points at; a target the model did not list, or a broken reference, gets a box.
 *
 * @param {object} edge The edge of the model.
 * @param {{dangling: boolean, byId: Map<string, object>, view: object}} target Whether the reference resolves to nothing, the boxes by id and the view.
 * @return {string} The target id.
 */
function edgeTarget(edge, target) {
	if (target.dangling) {
		const id = `dangling:${String(edge.from)}:${edge.property}`
		const reference = text(edge.target) || edge.property
		target.byId.set(id, outsideBox({ id, reference }, target.view))
		return id
	}
	const to = String(edge.to)
	if (!target.byId.has(to)) {
		target.byId.set(to, outsideBox({ id: to, reference: null }, target.view))
	}
	return to
}

/**
 * Place the boxes: internal schemas by column, external and dangling boxes at the edge.
 *
 * @param {Map<string, object>} byId The boxes by id.
 * @param {Array<object>} edges The diagram edges.
 * @return {{nodes: Array<object>, internal: Array<object>}} The canvas nodes and the internal boxes.
 */
function layOut(byId, edges) {
	const internal = [...byId.values()].filter((n) => !n.external)
	const outside = [...byId.values()].filter((n) => n.external)
	const columns = internalColumns(internal, edges)
	const lastColumn = internal.reduce(
		(max, n) => Math.max(max, columns.get(n.id)),
		-1,
	)
	const place = columnPlacer()
	const nodes = [
		...internal.map((n) => canvasNode(n, place(n, columns.get(n.id)))),
		...outside.map((n) => canvasNode(n, place(n, lastColumn + 1))),
	]
	return { nodes, internal }
}

/**
 * The column of every internal box, from the edges between internal boxes.
 *
 * @param {Array<object>} internal The internal boxes.
 * @param {Array<object>} edges The diagram edges.
 * @return {Map<string, number>} The column per box id.
 */
function internalColumns(internal, edges) {
	const internalIds = new Set(internal.map((n) => n.id))
	return columnsOf(
		internal.map((n) => n.id),
		edges
			.filter((e) => internalIds.has(e.source) && internalIds.has(e.target))
			.map((e) => ({ from: e.source, to: e.target })),
	)
}

/**
 * A function that stacks boxes in their column and answers each box's position.
 *
 * @return {function(object, number): {x: number, y: number}} The placer.
 */
function columnPlacer() {
	const heights = new Map()
	return (node, column) => {
		const y = heights.get(column) || 0
		heights.set(column, y + boxHeight(node) + ROW_GAP)
		return { x: column * COLUMN_WIDTH, y }
	}
}

/**
 * One canvas node.
 *
 * @param {object} node The box.
 * @param {{x: number, y: number}} position Where it stands.
 * @return {object} A Vue Flow node.
 */
function canvasNode(node, position) {
	return {
		id: node.id,
		label: node.label,
		position,
		data: { ...node, kind: SCHEMA_NODE_TYPE },
	}
}

/**
 * Whether a box opens a schema: only one the caller may read and that exists.
 *
 * @param {object|null|undefined} box The node data (or a relation end).
 * @return {boolean} Whether it opens.
 */
export function canOpen(box) {
	return Boolean(box && box.readable && !box.dangling && box.slug)
}
