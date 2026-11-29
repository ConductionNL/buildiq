# The admin page in tabs

## Why

The fleet change admin-settings-tabs (hydra#797, ADR-004 Settings amended, 29 Nov 2026) makes every admin page one
`CnAdminSettingsShell` with tabs once it has more than one section. Buildiq's admin page draws two: the
Configuration section and the Install starter templates action card, one under the other in a bare shell.

## What changes

The hydra fleet table (row 15) proposes two tabs: `general` (version card, Configuration) and `templates`
(Starter templates).

- `AdminRoot.vue` passes the two tabs to the shell with `look="board"`, `tabsVariant="underline"`,
  `tabInFragment` and `lazyTabs`.
- General is the shell's default slot: the version card first, then the Configuration section. Starter templates
  holds the `seed-templates` action card.
- The open tab is the URL fragment (`#templates`), so a link opens it, a reload keeps it and a change of the
  fragment opens the tab it names. A fragment that names no tab (the `#section-store` anchor the Integrations page
  links to) opens General, where that anchor lives.
- `@conduction/nextcloud-vue` is raised to `^2.259.1` (2.259.0 is the first release with `tabInFragment`,
  nextcloud-vue#2487).

## Out of scope

The board: BqBeheerInstellingen draws the admin page without a tab strip (and with Gezondheid and Taalmodel cards
the page does not have yet); the strip is drawn there in a design-system follow-up. The hydra gate (hydra
admin-settings-tabs 1.6).
