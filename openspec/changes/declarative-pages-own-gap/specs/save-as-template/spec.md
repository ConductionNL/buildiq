## MODIFIED Requirements

### Requirement: REQ-SAT-005 Org-local templates are manageable in the gallery; seeded read-only contract preserved

The Templates page SHALL render `isSeeded: false` templates in its built-in section with an "Organisation template" badge. The use page of such a template (`/templates/{slug}/use`) SHALL show, next to Cancel in the clone dialog and only when OR reports the caller may write the record, **Edit metadata** (title, description, useCase, category, sourceUrl; never manifest or companions, which change only via REQ-SAT-004 re-capture) and **Delete** (with a confirmation stating that previously cloned Applications are not affected). `isSeeded: true` templates SHALL keep exactly the REQ-OBTC-008 read-only rendering. Cloning SHALL behave identically for seeded and org-local templates via the existing unmodified clone endpoint. Deleting a template SHALL remove only the `ApplicationTemplate` record, SHALL return to the Templates page, and SHALL modify no cloned Application and no source Application.

#### Scenario: Org-local template appears with badge and clones normally

@e2e exclude covered by tests/views/TemplateUsePage.spec.js > 'opens the dialog for a built-in template and clones it by slug' and tests/vitest/templatesStorePage.spec.js > 'badges organisation templates, and only those' (vitest); the badge is the built-in section's `badges` rule, drawn by nextcloud-vue's CnStoreSection (nextcloud-vue#3854)

- **GIVEN** a published org-local template `permit-pack`
- **WHEN** a colleague in the same organisation opens the Templates page
- **THEN** `permit-pack` renders with the organisation badge alongside the four seeded templates
- **AND** its action clones it through `POST /api/applications/from-template/permit-pack` exactly like a seeded template

#### Scenario: Management actions are rights-gated

- **GIVEN** an org-local template owned by user A
- **WHEN** user B (no write rights on the record) opens its use page
- **THEN** no Edit or Delete action renders for user B
- **AND** user A sees both actions on the same page

#### Scenario: Delete leaves clones and the source app intact

- **GIVEN** `permit-pack` was cloned into two Applications and originated from app `my-permits`
- **WHEN** the owner deletes the template from its use page and confirms
- **THEN** the template disappears from the Templates page
- **AND** both cloned Applications and `my-permits` are unchanged

#### Scenario: Seeded cards remain read-only

- **WHEN** any user opens the use page of the `permit-tracker` seeded template
- **THEN** no Edit or Delete control is rendered (REQ-OBTC-008 unchanged)
