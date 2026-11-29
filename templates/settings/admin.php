<?php

/**
 * Buildiq admin settings template.
 *
 * Renders the mount point for the buildiq-settings.js Vue bundle. Server
 * data (e.g. version) is delivered to the bundle via IInitialState +
 * loadState — not via DOM data-* attributes, per ADR-004 hard rule and the
 * hydra-gate-initial-state mechanical gate.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 */

use OCP\Util;

$appId = OCA\Buildiq\AppInfo\Application::APP_ID;
// The library stylesheet (css/nextcloud-vue.css, copied by webpack's
// LibraryStylesheetCopy): the settings bundle does not inline it, so without
// this link the shell's board look and the underline tab strip draw unstyled
// (admin-settings-tabs 3.2, board BqBeheerInstellingen).
Util::addStyle($appId, 'nextcloud-vue');
Util::addScript($appId, $appId . '-settings');
?>
<div id="buildiq-settings"></div>
