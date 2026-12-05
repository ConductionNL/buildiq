---
kind: code
---

# Proposal: field-access-in-the-field-editor

## Why

A functional administrator wants to hide a field from some groups or lock it for them:
a salary only HR and payroll see, a decision date only the team lead may change.
OpenRegister enforces this per property (`authorization: {read: [...], update: [...]}`,
`PropertyRbacHandler`) and, since openregister change `modelling-field-access-editor`,
its own schema property form has a screen for it: `CnPropertyAccessEditor` from
`@conduction/nextcloud-vue` (nextcloud-vue#2822, embedded in openregister#11717).

buildiq's field editor (`src/components/schema-editor/FieldEditor.vue`) has no such
section. Its `AccessEditor.vue` writes the schema-level `authorization` block only. An
author who builds the schema in buildiq can only reach field rights by writing JSON by
hand, and a save that does not carry a property's `authorization` through would drop it.

This change embeds the same component, so both editors show and write the same rules.
It is task 3.1 of openregister `modelling-field-access-editor`.

## What changes

- `FieldEditor.vue` gets a section "Who may see and change this field" with
  `CnPropertyAccessEditor`, bound to the field's `authorization` block.
- The field model carries `authorization` from load to save unchanged when the author
  does not touch it, including conditional rules (`{group, match}`) the component keeps
  read-only.
- The section passes the schema-level authorization and the field's `required` flag, so
  the component's warning ("may create objects but may not change this required field")
  shows in buildiq too.
- buildiq takes `@conduction/nextcloud-vue` at a version that exports
  `CnPropertyAccessEditor` (2.312.0-dev.12 or later; 2.312.0 `latest` does not yet).

## Impact

- `src/components/schema-editor/FieldEditor.vue`, the field converters in
  `src/views/SchemaDesigner.vue` (`composeSchemaBody()` and the load path), tests in
  `tests/`, `package.json` / `package-lock.json` (nextcloud-vue bump).
- No backend change: OpenRegister already validates and enforces the block.
- l10n: the component brings its own strings (`nextcloud-vue` catalogue); the section
  heading is a new buildiq string, Dutch "Wie mag dit veld zien en wijzigen".
