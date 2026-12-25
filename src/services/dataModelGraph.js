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
	const { edges, relations, linked } = diagramEdges(rawEdges, byId, {
		folded,
		untitled,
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
	const properties =
		readable && Array.isArray(node.properties) ? node.properties : []
	const fields = properties
		.filter((p) => p && text(p.name) !== null)
		.map((p) => ({ name: p.name, type: text(p.type) || '' }))
	const title = readable ? text(node.title) || text(node.slug) || id : null
	return {
		id,
		slug: readable ? text(node.slug) || id : null,
		title,
		label: title === null ? view.untitled : title,
		external: node.external === true,
		readable,
		dangling: false,
		fields: view.folded ? [] : fields.slice(0, FIELD_LIMIT),
		more: view.folded ? 0 : Math.max(0, fields.length - FIELD_LIMIT),
		folded: view.folded,
	}
}

/**
 * A box outside the model: an untitled edge box, or one named after a broken reference.
 *
 * @param {string} id The box id.
 * @param {string|null} reference The reference as written, null for an untitled box.
 * @param {{folded: boolean, untitled: string}} view Whether boxes are folded and the label of an unreadable one.
 * @return {object} The box.
 */
function outsideBox(id, reference, view) {
	const dangling = reference !== null
	return {
		id,
		slug: null,
		title: reference,
		label: dangling ? reference : view.untitled,
		external: true,
		readable: false,
		dangling,
		fields: [],
		more: 0,
		folded: view.folded,
	}
}

/**
 * The edges and relation rows of the model; adds the boxes an edge needs to `byId`.
 *
 * @param {Array<object>} rawEdges The edges of the model.
 * @param {Map<string, object>} byId The boxes by id.
 * @param {{folded: boolean, untitled: string}} view Whether boxes are folded and the label of an unreadable one.
 * @return {{edges: Array<object>, relations: Array<object>, linked: Set<string>}} The edges, relation rows and linked ids.
 */
function diagramEdges(rawEdges, byId, view) {
	const edges = []
	const relations = []
	const linked = new Set()
	rawEdges.forEach((edge, index) => {
		const from = String(edge.from)
		if (!byId.has(from)) {
			return
		}
		const dangling =
			edge.dangling === true || edge.to === null || edge.to === undefined
		const to = edgeTarget(edge, dangling, byId, view)
		linked.add(from)
		linked.add(to)
		const cardinality = edge.cardinality === 'many' ? 'many' : 'one'
		const marker = cardinalityMarker(cardinality)
		const inverse = text(edge.inverse)
		const label = inverse
			? `${edge.property} / ${inverse} (${marker})`
			: `${edge.property} (${marker})`
		const id = `e${index}:${from}:${edge.property}`
		edges.push({
			id,
			source: from,
			target: to,
			label,
			data: {
				property: edge.property,
				inverse,
				cardinality,
				marker,
				dangling,
				source: text(edge.source) || 'property',
				labelAriaLabel: label,
			},
		})
		relations.push({
			id,
			from: byId.get(from),
			property: edge.property,
			inverse,
			to: byId.get(to),
			cardinality,
		})
	})
	return { edges, relations, linked }
}

/**
 * The id an edge points at; a target the model did not list, or a broken reference, gets a box.
 *
 * @param {object} edge The edge of the model.
 * @param {boolean} dangling Whether the reference resolves to nothing.
 * @param {Map<string, object>} byId The boxes by id.
 * @param {{folded: boolean, untitled: string}} view Whether boxes are folded and the label of an unreadable one.
 * @return {string} The target id.
 */
function edgeTarget(edge, dangling, byId, view) {
	const from = String(edge.from)
	if (dangling) {
		const id = `dangling:${from}:${edge.property}`
		byId.set(id, outsideBox(id, text(edge.target) || edge.property, view))
		return id
	}
	const to = String(edge.to)
	if (!byId.has(to)) {
		byId.set(to, outsideBox(to, null, view))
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
	const internalIds = new Set(internal.map((n) => n.id))
	const columns = columnsOf(
		internal.map((n) => n.id),
		edges
			.filter((e) => internalIds.has(e.source) && internalIds.has(e.target))
			.map((e) => ({ from: e.source, to: e.target })),
	)
	const lastColumn = internal.reduce(
		(max, n) => Math.max(max, columns.get(n.id)),
		-1,
	)
	const heights = new Map()
	const place = (node, column) => {
		const y = heights.get(column) || 0
		heights.set(column, y + boxHeight(node) + ROW_GAP)
		return { x: column * COLUMN_WIDTH, y }
	}
	const nodes = [
		...internal.map((n) => canvasNode(n, place(n, columns.get(n.id)))),
		...outside.map((n) => canvasNode(n, place(n, lastColumn + 1))),
	]
	return { nodes, internal }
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
