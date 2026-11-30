## MODIFIED Requirements

### Requirement: Delta-shape validation rejects malformed or app-blanking deltas

The system SHALL validate, before persisting, that the request body is a keyed delta, and SHALL reject a malformed delta, or one that would resolve to a manifest with no renderable pages or menu (an app-blanking delta), with a `422` without persisting it. A stored delta SHALL NOT cause the read endpoint to error.

#### Scenario: Only keyed lists need their merge key

- **WHEN** a PUT body adds a dashboard widget whose `content.columns` entries and whose page `layout` entries carry no string `id`
- **THEN** the shape check SHALL accept it, because the merge replaces those lists whole
- **AND** an entry of a keyed list (`pages`, `widgets`, `menu`, `children` by `id`; `defaultSavedViews` by `slug`) without its key SHALL still be answered `422`
