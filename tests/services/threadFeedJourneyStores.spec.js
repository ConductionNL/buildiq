/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * Vitest unit tests for the network helpers of the chat page (messageThread),
 * the logs page (changeFeed) and the Journey Designer (journeyStore).
 */

import { beforeEach, describe, expect, it, vi } from 'vitest'

const { axiosGet, axiosPost, fetchLibraryForms } = vi.hoisted(() => ({
	axiosGet: vi.fn(),
	axiosPost: vi.fn(),
	fetchLibraryForms: vi.fn(),
}))
vi.mock('@nextcloud/axios', () => ({
	default: { get: axiosGet, post: axiosPost },
}))
vi.mock('@nextcloud/router', () => ({
	generateUrl: (path, params = {}) =>
		path.replace(/\{(\w+)\}/g, (match, key) => params[key] ?? match),
}))
vi.mock('../../src/services/formLibrary.js', () => ({ fetchLibraryForms }))

import {
	CHANGE_FEED_LIMIT,
	changeFeedUrl,
	resolveId,
} from '../../src/services/changeFeed.js'
import {
	fetchJourney,
	fetchJourneyForms,
	formsOf,
	idOf,
	JOURNEY_PATH,
	JOURNEY_SAVE_PATH,
	saveJourney,
} from '../../src/services/journeyStore.js'
import {
	fetchMessages,
	messagesPath,
	THREAD_LIMIT,
	toMessage,
} from '../../src/services/messageThread.js'

beforeEach(() => {
	axiosGet.mockReset()
	axiosPost.mockReset()
	fetchLibraryForms.mockReset()
})

describe('messageThread', () => {
	it('addresses the records of a register and schema, escaping both', () => {
		expect(messagesPath('chat', 'message')).toBe(
			'/apps/openregister/api/objects/chat/message',
		)
		expect(messagesPath('a b', 'c/d')).toBe(
			'/apps/openregister/api/objects/a%20b/c%2Fd',
		)
	})

	it('turns a record into a message: text from the field, author from the owner, side from the viewer', () => {
		const record = {
			id: 'r-1',
			body: 'Hello',
			'@self': { id: 's-1', owner: 'alice', created: '2026-12-01T10:00:00Z' },
		}
		expect(toMessage(record, 'body', 'alice')).toEqual({
			id: 's-1',
			author: 'alice',
			time: '2026-12-01T10:00:00Z',
			text: 'Hello',
			side: 'us',
		})
		expect(toMessage(record, 'body', 'bob').side).toBe('them')
	})

	it('never marks an ownerless message as ours, and falls back to the record id', () => {
		const message = toMessage({ id: 'r-2', body: 'Hi' }, 'body', '')
		expect(message).toMatchObject({
			id: 'r-2',
			author: '',
			time: '',
			side: 'them',
		})
	})

	it('drops a record without usable text', () => {
		expect(toMessage({ body: '   ' }, 'body', 'a')).toBeNull()
		expect(toMessage({ body: 7 }, 'body', 'a')).toBeNull()
		expect(toMessage({}, 'body', 'a')).toBeNull()
		expect(toMessage(null, 'body', 'a')).toBeNull()
	})

	it('asks for the oldest hundred first and keeps only the records that carry text', async () => {
		axiosGet.mockResolvedValueOnce({
			data: {
				results: [
					{ id: '1', message: 'first', '@self': { owner: 'a' } },
					{ id: '2', message: '' },
					{ id: '3', message: 'third', '@self': { owner: 'me' } },
				],
			},
		})

		const messages = await fetchMessages({
			register: 'chat',
			schema: 'message',
			field: 'message',
			me: 'me',
		})

		expect(messages.map((m) => [m.id, m.side])).toEqual([
			['1', 'them'],
			['3', 'us'],
		])
		const url = new URL(axiosGet.mock.calls[0][0], 'http://x')
		expect(url.pathname).toBe('/apps/openregister/api/objects/chat/message')
		expect(url.searchParams.get('_limit')).toBe(String(THREAD_LIMIT))
		expect(JSON.parse(url.searchParams.get('_order'))).toEqual({
			'@self.created': 'ASC',
		})
	})

	it('reads a bare list and answers nothing for a body without one', async () => {
		axiosGet.mockResolvedValueOnce({ data: [{ id: '1', message: 'x' }] })
		const options = { register: 'r', schema: 's', field: 'message', me: 'a' }
		expect(await fetchMessages(options)).toHaveLength(1)
		axiosGet.mockResolvedValueOnce({ data: { count: 0 } })
		expect(await fetchMessages(options)).toEqual([])
	})
})

describe('changeFeed', () => {
	it('takes a numeric reference as the id without asking the server', async () => {
		expect(await resolveId('registers', 12)).toBe(12)
		expect(await resolveId('schemas', '7')).toBe(7)
		expect(axiosGet).not.toHaveBeenCalled()
	})

	it('resolves a slug through the register or schema endpoint', async () => {
		axiosGet.mockResolvedValueOnce({ data: { id: 4 } })
		expect(await resolveId('schemas', 'permit')).toBe(4)
		expect(axiosGet).toHaveBeenCalledWith(
			'/apps/openregister/api/schemas/permit',
		)
	})

	it('answers null for an unresolvable, non-positive or failed lookup', async () => {
		axiosGet.mockResolvedValueOnce({ data: { id: 0 } })
		expect(await resolveId('schemas', 'a')).toBeNull()
		axiosGet.mockResolvedValueOnce({ data: { id: 'x' } })
		expect(await resolveId('schemas', 'b')).toBeNull()
		axiosGet.mockResolvedValueOnce({ data: null })
		expect(await resolveId('schemas', 'c')).toBeNull()
		axiosGet.mockRejectedValueOnce(new Error('404'))
		expect(await resolveId('schemas', 'd')).toBeNull()
	})

	it('builds the readable audit trail address from the resolved ids', async () => {
		axiosGet.mockResolvedValueOnce({ data: { id: 3 } })
		const url = await changeFeedUrl('vergunningen', 9)
		const parsed = new URL(url, 'http://x')
		expect(parsed.pathname).toBe('/apps/openregister/api/audit-trails/readable')
		expect(parsed.searchParams.get('register')).toBe('3')
		expect(parsed.searchParams.get('schema')).toBe('9')
		expect(parsed.searchParams.get('limit')).toBe(String(CHANGE_FEED_LIMIT))
	})

	it('answers no address when either side cannot be resolved', async () => {
		axiosGet.mockRejectedValueOnce(new Error('404'))
		expect(await changeFeedUrl('missing', 9)).toBeNull()
		axiosGet.mockRejectedValueOnce(new Error('404'))
		expect(await changeFeedUrl(3, 'missing')).toBeNull()
	})
})

describe('journeyStore', () => {
	it('knows an object by @self.id, then uuid, then id', () => {
		expect(idOf({ '@self': { id: 's' }, uuid: 'u', id: 'i' })).toBe('s')
		expect(idOf({ uuid: 'u', id: 'i' })).toBe('u')
		expect(idOf({ id: 'i' })).toBe('i')
		expect(idOf({})).toBe('')
		expect(idOf(null)).toBe('')
		expect(idOf('text')).toBe('')
	})

	it('reads a journey with defaults for what it lacks, and keeps the requested id', async () => {
		axiosGet.mockResolvedValueOnce({
			data: { title: 'Permit', steps: [{ form: 'f-1' }] },
		})
		const journey = await fetchJourney('j 1')
		expect(journey).toEqual({
			id: 'j 1',
			title: 'Permit',
			description: '',
			steps: [{ form: 'f-1' }],
		})
		expect(axiosGet).toHaveBeenCalledWith(`${JOURNEY_PATH}/j%201`)
	})

	it('treats a non-list steps value as no steps', async () => {
		const client = {
			get: vi.fn().mockResolvedValue({ data: { uuid: 'j-2', steps: 'x' } }),
		}
		const journey = await fetchJourney('j-2', client)
		expect(journey.steps).toEqual([])
		expect(journey.id).toBe('j-2')
	})

	it('offers only library forms that carry a form object, labelled by name, slug or id', () => {
		const { forms, options } = formsOf([
			{ uuid: 'f-1', name: 'Intake', form: { fields: [] } },
			{ uuid: 'f-2', slug: 'followup', form: {} },
			{ uuid: 'f-3', form: {} },
			{ uuid: 'f-4', name: 'No form' },
			{ name: 'No id', form: {} },
			{ uuid: 'f-5', name: 'String form', form: 'x' },
		])
		expect(Object.keys(forms)).toEqual(['f-1', 'f-2', 'f-3'])
		expect(options).toEqual([
			{ id: 'f-1', label: 'Intake' },
			{ id: 'f-2', label: 'followup' },
			{ id: 'f-3', label: 'f-3' },
		])
		expect(formsOf(null)).toEqual({ forms: {}, options: [] })
	})

	it('builds the journey forms from the form library through the given client', async () => {
		fetchLibraryForms.mockResolvedValueOnce([
			{ uuid: 'f-1', name: 'Intake', form: {} },
		])
		const client = {}
		const { options } = await fetchJourneyForms(client)
		expect(fetchLibraryForms).toHaveBeenCalledWith(client)
		expect(options).toEqual([{ id: 'f-1', label: 'Intake' }])
	})

	it('saves through buildiq and reports the stored id', async () => {
		axiosPost.mockResolvedValueOnce({ data: { id: 'j-9' } })
		const journey = { title: 'T', steps: [] }
		expect(await saveJourney(journey)).toEqual({
			saved: true,
			id: 'j-9',
			findings: [],
		})
		expect(axiosPost).toHaveBeenCalledWith(JOURNEY_SAVE_PATH, { journey })
	})

	it('returns a refusal with its status, reason and findings instead of throwing', async () => {
		const refusal = (status, data) =>
			Object.assign(new Error('x'), { response: { status, data } })
		axiosPost.mockRejectedValueOnce(
			refusal(403, { message: 'Journey authoring required' }),
		)
		expect(await saveJourney({})).toEqual({
			saved: false,
			status: 403,
			message: 'Journey authoring required',
			findings: [],
		})
		axiosPost.mockRejectedValueOnce(
			refusal(422, { findings: [{ path: 'steps.0' }] }),
		)
		expect(await saveJourney({})).toEqual({
			saved: false,
			status: 422,
			message: '',
			findings: [{ path: 'steps.0' }],
		})
	})

	it('still throws when the request never got an answer', async () => {
		axiosPost.mockRejectedValueOnce(new Error('network down'))
		await expect(saveJourney({})).rejects.toThrow('network down')
	})
})
