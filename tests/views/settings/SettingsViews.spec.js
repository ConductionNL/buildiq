/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Vitest spec for the admin settings views: what Settings.vue reads from the
 * settings store, the payload each card saves (a blank token is left out), what
 * it shows afterwards, the Health and Language model cards, and how AdminRoot waits for the stores and re-creates the
 * settings section after a re-import.
 */

import { beforeEach, describe, expect, it, vi } from 'vitest'

const settingsStore = { settings: null, saveSettings: vi.fn() }

vi.mock('../../../src/store/modules/settings.js', () => ({
	useSettingsStore: () => settingsStore,
}))

const initializeStores = vi.fn()
const copilotHealth = vi
	.fn()
	.mockResolvedValue({ available: false, reason: 'unsupported_server' })

vi.mock('../../../src/services/copilot.js', () => ({
	fetchCopilotHealth: (...args) => copilotHealth(...args),
}))

const axiosGet = vi.fn()

vi.mock('@nextcloud/axios', () => ({
	default: { get: (...args) => axiosGet(...args) },
}))

vi.mock('@nextcloud/router', async (importOriginal) => ({
	...(await importOriginal()),
	generateUrl: (url) => url,
}))

vi.mock('../../../src/store/store.js', () => ({
	initializeStores: (...args) => initializeStores(...args),
}))

const { default: Settings } =
	await import('../../../src/views/settings/Settings.vue')
const { default: AdminRoot } =
	await import('../../../src/views/settings/AdminRoot.vue')

/**
 * A bare component context: its data, computed values and bound methods.
 *
 * @param {object} component The component options
 * @return {object} The context
 */
function context(component) {
	const ctx = { ...component.data.call({}) }
	for (const [name, getter] of Object.entries(component.computed || {})) {
		if (typeof getter === 'function') {
			Object.defineProperty(ctx, name, {
				get: getter.bind(ctx),
				configurable: true,
			})
		} else {
			Object.defineProperty(ctx, name, {
				get: getter.get.bind(ctx),
				set: getter.set.bind(ctx),
				configurable: true,
			})
		}
	}
	for (const [name, method] of Object.entries(component.methods || {})) {
		ctx[name] = method.bind(ctx)
	}
	return ctx
}

beforeEach(() => {
	settingsStore.settings = null
	settingsStore.saveSettings = vi.fn()
	initializeStores.mockReset()
	axiosGet.mockReset()
	axiosGet.mockResolvedValue({ data: { results: [] } })
})

describe('Settings.vue', () => {
	it('starts from the defaults when the store holds no settings', () => {
		const ctx = context(Settings)
		Settings.created.call(ctx)

		expect(ctx.form).toEqual({
			register: '',
			registry_url: '',
			registry_register: 'buildiq',
			registry_token: '',
			allow_offline_apps: false,
			allow_script_steps: false,
		})
		expect([ctx.tokenIsSet, ctx.openRegister, ctx.lastCron]).toEqual([
			false,
			false,
			0,
		])
	})

	it('reads the offline setting as on only when it is stored as true', () => {
		settingsStore.settings = { allow_offline_apps: true }
		const on = context(Settings)
		Settings.created.call(on)
		settingsStore.settings = { allow_offline_apps: 'true' }
		const text = context(Settings)
		Settings.created.call(text)

		expect([on.form.allow_offline_apps, text.form.allow_offline_apps]).toEqual([
			true,
			false,
		])
	})

	it('reads "Allow script steps" as on only when it is stored as true, and the Features card sends it', async () => {
		// logic-script-step T01 (REQ-BQSS-001): off by default.
		settingsStore.settings = { allow_script_steps: true }
		const on = context(Settings)
		Settings.created.call(on)
		settingsStore.settings = { allow_script_steps: 1 }
		const other = context(Settings)
		Settings.created.call(other)
		expect([on.form.allow_script_steps, other.form.allow_script_steps]).toEqual([
			true,
			false,
		])

		settingsStore.saveSettings.mockResolvedValue({})
		on.form.allow_script_steps = false
		await on.saveFeatures()
		expect(settingsStore.saveSettings).toHaveBeenCalledWith(
			expect.objectContaining({ allow_script_steps: false }),
		)
	})

	it('reads the stored settings, never the token itself', () => {
		settingsStore.settings = {
			register: 'apps',
			registry_url: 'https://registry.example',
			registry_register: 'catalogue',
			registry_token_set: 1,
		}
		const ctx = context(Settings)
		Settings.created.call(ctx)

		expect(ctx.form).toEqual({
			register: 'apps',
			registry_url: 'https://registry.example',
			registry_register: 'catalogue',
			registry_token: '',
			allow_offline_apps: false,
			allow_script_steps: false,
		})
		expect(ctx.tokenIsSet).toBe(true)
	})

	it('names a different token placeholder once a token is stored', () => {
		const ctx = context(Settings)
		const empty = ctx.tokenPlaceholder
		ctx.tokenIsSet = true

		expect(empty).toBe('Bearer token (optional)')
		expect(ctx.tokenPlaceholder).toBe('Leave blank to keep the current token')
	})

	it('the Register card sends only the register', async () => {
		// admin-general-board-cards 1.1: each card saves on its own.
		settingsStore.saveSettings.mockResolvedValue({})
		const ctx = context(Settings)
		Object.assign(ctx.form, {
			register: 'apps',
			registry_url: 'u',
			allow_offline_apps: true,
		})

		const pending = ctx.saveRegister()
		expect([ctx.saving, ctx.savedSection]).toEqual(['register', ''])
		await pending

		expect(settingsStore.saveSettings).toHaveBeenCalledWith({ register: 'apps' })
		expect([ctx.saving, ctx.savedSection]).toEqual(['', 'register'])
	})

	it('the Template registry card saves without a token when the field is blank, and keeps the stored one', async () => {
		settingsStore.saveSettings.mockResolvedValue({ registry_token_set: false })
		const ctx = context(Settings)
		Object.assign(ctx.form, {
			register: 'apps',
			registry_url: 'u',
			registry_register: 'r',
			registry_token: '   ',
		})
		ctx.tokenIsSet = true

		await ctx.saveRegistry()

		expect(settingsStore.saveSettings).toHaveBeenCalledWith({
			registry_url: 'u',
			registry_register: 'r',
		})
		expect([
			ctx.saving,
			ctx.savedSection,
			ctx.tokenIsSet,
			ctx.form.registry_token,
		]).toEqual(['', 'registry', true, ''])
	})

	it('the Template registry card sends a new token and clears the field once saved', async () => {
		settingsStore.saveSettings.mockResolvedValue({ registry_token_set: true })
		const ctx = context(Settings)
		ctx.form.registry_token = 'secret-token'

		await ctx.saveRegistry()

		expect(settingsStore.saveSettings.mock.calls[0][0].registry_token).toBe(
			'secret-token',
		)
		expect(settingsStore.saveSettings.mock.calls[0][0]).not.toHaveProperty(
			'register',
		)
		expect([ctx.tokenIsSet, ctx.form.registry_token]).toEqual([true, ''])
	})

	it('reads "Allow code on pages" as off unless the server says true', () => {
		const off = context(Settings)
		Settings.created.call(off)
		settingsStore.settings = { allow_page_code: 'true' }
		const notABoolean = context(Settings)
		Settings.created.call(notABoolean)
		settingsStore.settings = { allow_page_code: true }
		const on = context(Settings)
		Settings.created.call(on)

		expect([
			off.allowPageCode,
			notABoolean.allowPageCode,
			on.allowPageCode,
		]).toEqual([false, false, true])
	})

	it('the Features card sends the three switches only and shows what the server stored', async () => {
		settingsStore.saveSettings.mockResolvedValue({ allow_page_code: false })
		const ctx = context(Settings)
		ctx.allowPageCode = true
		ctx.form.allow_offline_apps = true
		ctx.form.register = 'apps'

		await ctx.saveFeatures()

		expect(settingsStore.saveSettings).toHaveBeenCalledWith({
			allow_offline_apps: true,
			allow_script_steps: false,
			allow_page_code: true,
		})
		expect([ctx.allowPageCode, ctx.savedSection]).toEqual([false, 'features'])
	})

	it('reports nothing and keeps the typed token when the save fails', async () => {
		settingsStore.saveSettings.mockResolvedValue(null)
		const ctx = context(Settings)
		ctx.form.registry_token = 'typed'

		await ctx.saveRegistry()

		expect([
			ctx.saving,
			ctx.savedSection,
			ctx.tokenIsSet,
			ctx.form.registry_token,
		]).toEqual(['', '', false, 'typed'])
	})

	it('the Health card reads OpenRegister and the background jobs from the settings', () => {
		// admin-general-board-cards 1.3.
		vi.useFakeTimers()
		vi.setSystemTime(new Date('2026-11-30T12:00:00Z'))
		const now = Math.floor(Date.now() / 1000)
		settingsStore.settings = { openregisters: true, last_cron: now - 120 }
		const fresh = context(Settings)
		Settings.created.call(fresh)
		settingsStore.settings = { openregisters: false, last_cron: now - 3 * 3600 }
		const late = context(Settings)
		Settings.created.call(late)
		settingsStore.settings = { last_cron: '123' }
		const never = context(Settings)
		Settings.created.call(never)

		expect(fresh.healthItems.map((i) => [i.id, i.ok, i.meta])).toEqual([
			['openregister', true, 'installed and reachable'],
			['cron', true, 'last run %n minutes ago'],
		])
		expect(late.healthItems.map((i) => [i.ok, i.ok ? '' : i.problem])).toEqual([
			[false, 'Missing'],
			[false, 'Late'],
		])
		expect(late.healthItems[1].meta).toBe('last run %n hours ago')
		expect([
			never.lastCron,
			never.healthItems[1].meta,
			never.healthItems[1].problem,
		]).toEqual([0, 'never ran', 'Missing'])
		vi.useRealTimers()
	})

	it('the Language model card says what the Task Processing probe found', async () => {
		// admin-general-board-cards 1.4.
		const ctx = context(Settings)
		const checking = ctx.languageModelStatus
		copilotHealth.mockResolvedValueOnce({ available: true })
		await ctx.probeLanguageModel()
		const ok = ctx.languageModelStatus
		copilotHealth.mockResolvedValueOnce({
			available: false,
			reason: 'no_provider',
		})
		await ctx.probeLanguageModel()
		const none = ctx.languageModelStatus
		copilotHealth.mockResolvedValueOnce({
			available: false,
			reason: 'unsupported_server',
		})
		await ctx.probeLanguageModel()

		expect(checking).toBe('Checking Task Processing…')
		expect(ok).toBe('A text model answers through Task Processing.')
		expect(none).toContain('No text model is set up')
		expect(none).toContain('The AI features stay off')
		expect(ctx.languageModelStatus).toBe(
			'This Nextcloud has no Task Processing. The AI features stay off.',
		)
	})
})

describe('Settings.vue Register choice (admin-general-board-cards 2.2)', () => {
	it('offers OpenRegister\'s registers as "slug (title)" and stores the slug', async () => {
		axiosGet.mockResolvedValue({
			data: {
				results: [
					{ slug: 'openbuild', title: 'OpenBuild Register' },
					{ slug: 'buildiq', title: 'buildiq' },
					{ title: 'no slug' },
				],
			},
		})
		const ctx = context(Settings)
		await ctx.loadRegisters()

		expect(axiosGet.mock.calls[0][0]).toBe('/apps/openregister/api/registers')
		expect(ctx.registerOptions).toEqual([
			{ id: 'openbuild', label: 'openbuild (OpenBuild Register)' },
			{ id: 'buildiq', label: 'buildiq' },
		])
		ctx.registerChoice = ctx.registerOptions[0]
		expect(ctx.form.register).toBe('openbuild')
		expect(ctx.registerChoice).toEqual({
			id: 'openbuild',
			label: 'openbuild (OpenBuild Register)',
		})
	})

	it('keeps the stored register as a choice when the list fails or lacks it', async () => {
		axiosGet.mockRejectedValue(new Error('offline'))
		const ctx = context(Settings)
		ctx.form.register = 'legacy'
		await ctx.loadRegisters()

		expect(ctx.registers).toEqual([])
		expect(ctx.registerOptions).toEqual([{ id: 'legacy', label: 'legacy' }])
		expect(ctx.registerChoice).toEqual({ id: 'legacy', label: 'legacy' })
		ctx.registerChoice = null
		expect(ctx.form.register).toBe('')
	})
})

describe('AdminRoot.vue', () => {
	it('shows the settings only once the stores are initialised', async () => {
		let release
		initializeStores.mockReturnValue(
			new Promise((resolve) => {
				release = resolve
			}),
		)
		const ctx = context(AdminRoot)

		const pending = AdminRoot.created.call(ctx)
		expect(ctx.storesReady).toBe(false)
		release()
		await pending

		expect(ctx.storesReady).toBe(true)
		expect(initializeStores).toHaveBeenCalledTimes(1)
	})

	it('re-loads the stores and re-creates the settings section after a re-import', async () => {
		initializeStores.mockResolvedValue(undefined)
		const ctx = context(AdminRoot)

		await ctx.onReimported()
		await ctx.onReimported()

		expect(initializeStores).toHaveBeenCalledTimes(2)
		expect(ctx.settingsKey).toBe(2)
	})

	it("hands the shell the version card title from buildiq's own catalogue", () => {
		const ctx = context(AdminRoot)
		ctx.t = (app, text) => `${app}:${text}`

		expect(ctx.versionTitle).toBe('buildiq:Version information')
	})
})
