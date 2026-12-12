## ADDED Requirements

### Requirement: A notification step in a flow is written in the node's own keys (REQ-BQNF-001)

When an automation compiles to an OpenRegister flow, each `send-notification` action MUST become an `openregister.send-notification` step whose config holds only `recipients`, `title` and `message`. The subject (a `{nl,en}` map, English first, or a plain string) MUST be the title, and also the message when the action names none. Recipients MUST be user or group ids or `{{ field }}` placeholders; a `{kind: user|group, id}` record MUST become its id. A step that names nobody a flow can reach, such as only an `object-acl` record, MUST be refused at compile time with a plain reason.

#### Scenario: A manual automation tells a group

- **GIVEN** a manual automation with a notification to group `beheerders` and subject `{nl: "Vergunning binnen", en: "Permit received"}`
- **WHEN** it compiles
- **THEN** the flow step config is `{recipients: ["beheerders"], title: "Permit received", message: "Permit received"}`
- **AND** OpenRegister's publish gate accepts it

#### Scenario: The access list cannot be reached from a flow

- **GIVEN** a manual automation whose notification goes to `{kind: object-acl, permission: manage}` only
- **WHEN** it compiles
- **THEN** compiling is refused with a reason that names users or groups
- **AND** no flow is published

### Requirement: A record step in a flow writes at least one field (REQ-BQNF-002)

A `object-op` action compiled into an OpenRegister flow MUST map at least one value onto a field (`fieldMapping`). A step with an empty mapping MUST be refused at compile time with a plain reason, because OpenRegister's object-write node refuses a write with nothing to write and the flow could never publish.

#### Scenario: A create step without a mapping

- **GIVEN** a manual automation with a create step on schema `inspectie` and an empty `fieldMapping`
- **WHEN** it compiles
- **THEN** compiling is refused with a reason that asks for a field to write

### Requirement: The composer lets a maker pick users and groups to tell (REQ-BQNF-003)

The automation composer MUST offer, for each `send-notification` step, one recipient picker holding "People who can manage the record" (`{kind: object-acl, permission: manage}`), every Nextcloud group (`{kind: group, id}`) and the users Nextcloud's own autocomplete finds for what the maker types (`{kind: user, id}`). A recipient stored as a bare id MUST round-trip unchanged. A step with no recipient MUST NOT be savable. When the automation compiles to a flow (a manual or inbound trigger, or a record, webhook, rule-decision, AI or run-automation step beside it), a step whose only recipient is the access list MUST NOT be savable, with a reason that asks for users or groups, the same step the compiler refuses (REQ-BQNF-001).

#### Scenario: A maker picks a group and a user for a manual automation

- **GIVEN** a manual automation with a notification step that still holds the default access list
- **WHEN** the maker opens the composer
- **THEN** saving is refused with a reason that asks for users or groups
- **WHEN** the maker searches "fen" and picks group `beheerders` and user `fenna`
- **THEN** the step stores `[{kind: group, id: beheerders}, {kind: user, id: fenna}]`
- **AND** the composer allows saving

#### Scenario: A record trigger keeps the access list

- **GIVEN** an automation on `object-created` whose only step is a notification to the access list
- **WHEN** the maker opens the composer
- **THEN** saving is allowed, because the schema dialect resolves the access list
