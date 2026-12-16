<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!--
  - ConnectorDataView — runtime widget that renders an OpenConnector-bound
  - data source inside a built (virtual) app. Registered in the v2 registry so
  - a manifest page/widget with `dataSource.connector` can resolve to it
  - (widgetKey `connector-data` / referencable as a custom component).
  -
  - It delegates the fetch + projection + caching to `useConnectorDataSource`
  - and renders the projected rows as a table. Failure-tolerant: a missing
  - OpenConnector (404) surfaces a per-widget error state with a retry action,
  - never a blank page (REQ-OCAS-006, REQ-OCAS-005). Stale-on-error cache hits
  - render with a non-blocking "showing cached data" notice and a Retry
  - action beside it.
  -->
<template>
	<div class="connector-data-view">
		<div v-if="loading" class="connector-data-view__state">
			{{ t('buildiq', 'Loading…') }}
		</div>
		<div
			v-else-if="error"
			class="connector-data-view__state connector-data-view__state--error">
			<p>{{ t('buildiq', 'Could not load data from OpenConnector.') }}</p>
			<NcButton variant="secondary" @click="retry">
				{{ t('buildiq', 'Retry') }}
			</NcButton>
		</div>
		<div v-else>
			<div v-if="isStale" class="connector-data-view__stale-bar">
				<p class="connector-data-view__stale">
					{{ t('buildiq', 'Showing cached data. A refresh failed.') }}
				</p>
				<NcButton variant="tertiary" @click="retry">
					{{ t('buildiq', 'Retry') }}
				</NcButton>
			</div>
			<table v-if="rows.length" class="connector-data-view__table">
				<thead>
					<tr>
						<th v-for="col in columns" :key="col" scope="col">
							{{ col }}
						</th>
					</tr>
				</thead>
				<tbody>
					<tr v-for="(row, idx) in rows" :key="idx">
						<td v-for="col in columns" :key="col">
							{{ row[col] === null ? '' : row[col] }}
						</td>
					</tr>
				</tbody>
			</table>
			<p v-else class="connector-data-view__state">
				{{ t('buildiq', 'No results.') }}
			</p>
		</div>
	</div>
</template>

<script>
import { NcButton } from '@nextcloud/vue'
import { useConnectorDataSource } from '../../composables/useConnectorDataSource.js'

export default {
	name: 'ConnectorDataView',
	components: { NcButton },
	props: {
		// The manifest page/widget `dataSource` object (carries `connector`).
		dataSource: {
			type: Object,
			default: () => ({}),
		},

		// The virtual app id (cache namespacing).
		appId: {
			type: String,
			default: '',
		},

		// Optional search term: only rows with a mapped field containing it
		// (case-insensitive) are shown. Set by the connector list page.
		search: {
			type: String,
			default: '',
		},
	},

	/**
	 * Bind the runtime resolver to the connector block.
	 *
	 * @param {object} props - component props.
	 * @spec openspec/changes/archive/2026-06-14-openconnector-api-sources/tasks.md#task-4.3
	 */
	setup(props) {
		const binding = (props.dataSource && props.dataSource.connector) || {}
		const resolver = useConnectorDataSource({ appId: props.appId, binding })
		return { resolver }
	},

	computed: {
		/** @spec openspec/specs/openconnector-api-sources/spec.md#req-ocas-006 */
		loading() {
			return this.resolver.loading.value
		},

		/** @spec openspec/specs/openconnector-api-sources/spec.md#req-ocas-006 */
		error() {
			return this.resolver.error.value
		},

		/** @spec openspec/specs/openconnector-api-sources/spec.md#req-ocas-006 */
		isStale() {
			return this.resolver.isStale.value
		},

		/** @spec openspec/specs/openconnector-api-sources/spec.md#req-ocas-006 */
		allRows() {
			return this.resolver.data.value || []
		},

		/**
		 * The loaded rows, filtered on the mapped fields by `search`.
		 *
		 * @return {Array<object>}
		 * @spec openspec/changes/archive/2026-11-24-integrations-connector-bound-pages/specs/connector-bound-page-runtime/spec.md#requirement-the-list-page-shows-every-state-of-the-fetch-req-bqcb-002
		 */
		rows() {
			const term = String(this.search || '')
				.trim()
				.toLowerCase()
			if (term === '') {
				return this.allRows
			}
			return this.allRows.filter((row) =>
				this.columns.some((col) => {
					const value = row[col]
					return (
						value !== null
						&& value !== undefined
						&& String(value).toLowerCase().includes(term)
					)
				}),
			)
		},

		/** @spec openspec/specs/openconnector-api-sources/spec.md#req-ocas-006 */
		columns() {
			const connector = (this.dataSource && this.dataSource.connector) || {}
			return Object.keys(connector.fields || {})
		},
	},

	mounted() {
		this.resolver.load()
	},

	methods: {
		/**
		 * Ask the endpoint again, from the error state or from the stale notice.
		 *
		 * @return {void}
		 * @spec openspec/specs/openconnector-api-sources/spec.md#req-ocas-006
		 * @spec openspec/changes/archive/2026-11-25-openbuild-connector-widget-runtime/specs/openconnector-api-sources/spec.md#requirement-req-ocas-006-runtime-fetch-path-with-caching
		 */
		retry() {
			this.resolver.retry()
		},
	},
}
</script>

<style scoped>
.connector-data-view__state {
	padding: 12px;
	color: var(--color-text-maxcontrast);
}

.connector-data-view__state--error {
	color: var(--color-error-text, var(--color-error));
}

.connector-data-view__stale-bar {
	display: flex;
	align-items: center;
	gap: 8px;
	margin: 0 0 8px;
}

.connector-data-view__stale {
	color: var(--color-warning-text, var(--color-warning));
	margin: 0;
}

.connector-data-view__table {
	width: 100%;
	border-collapse: collapse;
}

.connector-data-view__table th,
.connector-data-view__table td {
	text-align: left;
	padding: 4px 8px;
	border-bottom: 1px solid var(--color-border);
}
</style>
