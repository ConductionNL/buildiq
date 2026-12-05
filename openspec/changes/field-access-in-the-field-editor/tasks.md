# Tasks: field-access-in-the-field-editor

## 1. Dependency

- [x] 1.1 Bump `@conduction/nextcloud-vue` to a version that exports `CnPropertyAccessEditor` (2.312.0-dev.12 or later, or the first `latest` that carries it). Verify: `npm run build` green, the existing Jest suite green.

## 2. Field editor

- [x] 2.1 `FieldEditor.vue`: a section "Who may see and change this field" with `CnPropertyAccessEditor` (`modelValue` = the field's `authorization` or null, `groups` from the Nextcloud groups buildiq already lists for `AccessEditor.vue`, `required` = the field's required flag, `schemaAuthorization` = the schema's staged access block); `update:modelValue` writes the field's `authorization`, null removes the key.
- [x] 2.2 Load and save carry a property's `authorization` through untouched when the author does not edit it, conditional rules included (no strip on save). Verify: a unit test round-trips a schema whose salary property has `{read: ['hr', 'payroll'], update: ['payroll']}` and one `{group, match}` rule.

## 3. Tests and docs

- [x] 3.1 Jest test of the section: ticking Read for a group writes `authorization.read`; clearing every rule removes the key.
- [ ] 3.2 Live: on a Nextcloud with OpenRegister main, set the salary example in buildiq, save, and read the schema back from OpenRegister; a user outside `hr` and `payroll` does not get the field.
- [x] 3.3 User docs: a short paragraph in the field editor docs, pointing at OpenRegister's `docs/features/organisation-roles.md` salary example.
