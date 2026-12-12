<?php
// SPDX-License-Identifier: EUPL-1.2

use OCP\Util;

$appId = OCA\Buildiq\AppInfo\Application::APP_ID;
Util::addStyle($appId, 'nextcloud-vue');
Util::addScript($appId, $appId . '-main');
?>
<div id="content"></div>
