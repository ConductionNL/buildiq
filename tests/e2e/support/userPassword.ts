/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

/**
 * Shared e2e helper: set a user's password as the admin, over basic auth.
 *
 * Nextcloud asks a cookie session to confirm the admin password again before
 * it changes another user's password, once the last confirmation is older than
 * half an hour. The stored admin session of a long run is older than that, so
 * the same request from the page answered 403 "Password confirmation is
 * required". A basic-auth request carries the password itself and is never
 * asked to confirm it.
 */
import { request } from '@playwright/test'
import { E2E_BASE_URL } from './baseUrl.ts'

/**
 * Set the password of an existing user.
 *
 * @param userId The user whose password is set.
 * @param password The new password.
 * @return The HTTP status and the parsed OCS answer.
 */
export async function setUserPassword(
	userId: string,
	password: string,
): Promise<{ status: number; data: any }> {
	const admin = process.env.NC_ADMIN_USER || 'admin'
	const adminPassword =
		process.env.NC_ADMIN_PASSWORD || process.env.NC_ADMIN_PASS || 'admin'
	const context = await request.newContext({
		baseURL: E2E_BASE_URL,
		storageState: { cookies: [], origins: [] },
		extraHTTPHeaders: {
			Authorization:
				'Basic ' + Buffer.from(`${admin}:${adminPassword}`).toString('base64'),
			'OCS-APIRequest': 'true',
		},
	})
	try {
		const resp = await context.put(
			`/ocs/v2.php/cloud/users/${encodeURIComponent(userId)}?format=json`,
			{ form: { key: 'password', value: password } },
		)
		const text = await resp.text()
		let data: unknown = text
		try {
			data = JSON.parse(text)
		} catch {
			// Not JSON; keep the text for the failure message.
		}
		return { status: resp.status(), data }
	} finally {
		await context.dispose()
	}
}
