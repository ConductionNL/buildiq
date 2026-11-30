/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

/**
 * mainEntry.js
 *
 * The page entry of buildiq-main.js. It loads the app (main.js and the library
 * it imports) as its own chunk after the browser has painted once, so the
 * Nextcloud header draws before the app's long first script run instead of
 * after it.
 *
 * @spec openspec/changes/archive/2026-11-30-main-bundle-after-first-paint/specs/frontend-foundation/spec.md
 */

import { afterFirstPaint } from './utils/afterFirstPaint.js'

afterFirstPaint(() => import(/* webpackChunkName: "app" */ './main.js'))
