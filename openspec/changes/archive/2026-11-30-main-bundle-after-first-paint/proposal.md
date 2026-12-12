---
kind: code
---

# Proposal: main-bundle-after-first-paint

## Why

buildiq's own pages are over the speed rule (FINISH-ORDER item 5, ADR-124). On
the sandbox reference stack (nginx, php-fpm, MariaDB, Redis) the Apps index ran
1296-1395 ms against a 1029-1087 ms Nextcloud floor (+210..+330 ms, limit +150),
the Dashboard 1199-1297 ms (+120..+220).

`buildiq-main.js` was 10.6 MB. Every page parsed every designer (schema, page,
journey, walkthrough), the virtual-app host, the template gallery, the rules,
automations and agents pages and every detail-sidebar tab, because
`src/registry.js` imported them all at top level. The Apps index and the
Dashboard also pulled in the create-app wizard (~490 KB), although it only opens
on a click.

Making only the bundle smaller moved the cost instead of removing it: the smaller
script arrived earlier and ran before Nextcloud's header had painted, so the
page's first content (the header's search label, the page's largest paint) went
from ~640 to ~960 ms.

## What changes

- `src/registry.js` registers the designers, the custom pages other than the
  Dashboard, and the detail-sidebar tabs as async components; each loads as its
  own chunk the first time it renders. The Dashboard view, the Apps index card,
  actions and delete dialog, and the detail header, dashboard and actions stay
  in the bundle.
- `VirtualAppsActions` and `DashboardIndex` load `CreateApplicationWizard`
  when it opens (`v-if` on the open flag, async component).
- `src/utils/iconCatalogues.js` imports `@mdi/js/commonjs/mdi.js` instead of a
  namespace of the ESM `@mdi/js`, so the full icon set no longer rides along on
  every page.
- The `main` entry is a small `src/mainEntry.js` that imports `src/main.js` as
  an async chunk after the browser has painted once (`afterFirstPaint`), so
  Nextcloud's header draws before the app's first long script run.

Nothing changes server side; `buildiq-main.js` keeps its name.

## Measured

Sandbox reference stack (nginx 1.24 + gzip, php-fpm 8.3 static 12 + opcache,
MariaDB, APCu local, Redis locking + distributed; Nextcloud 34.0.6; OpenRegister
main bf7f5b90; one published app), admin at 1920x1080, notifications chunk
blocked, nextcloud-vue `measurePage`, 3 interleaved rounds x 7 warm, development
708b0316 against this change (total / first content, ms):

| page | development | this change |
|---|---|---|
| floor (core Dashboard) | 1049/724, 1029/720, 1087/700 | 1073/728, 1106/680, 1103/712 |
| Dashboard | 1254/644, 1199/628, 1210/616 | 1105/660, 1088/616, 1086/596 |
| Apps | 1340/648, 1296/652, 1300/960 | 1200/652, 1229/648, 1184/644 |

`buildiq-main.js` 10,582,007 -> 65,106 bytes (the app is an async chunk graph).

The whole `@mdi/js` module (2.7 MB) also loaded on every buildiq page:
`src/utils/iconCatalogues.js` imported the ESM module as a namespace, so webpack
kept every icon wherever a component imports one named icon, and splitChunks
paired it with nextcloud-vue's `NcIconSvgWrapper`. The catalogue now imports the
CommonJS build (`@mdi/js/commonjs/mdi.js`), the file the library's icon picker
already loads lazily, so the shared vendor chunk drops from 2,706,481 to 2,986
bytes and the full set loads with the create-app wizard. Dashboard, 3 rounds x 7
warm, before/after this step: 1151/1126/1073 -> 1063/1051/999 ms; Apps
1201/1182/1135 -> 1196/1215/1145 (noise). The wizard's icon search shows the same
174 results for "account" on both builds.
