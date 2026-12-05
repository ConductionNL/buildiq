## ADDED Requirements

### Requirement: The field editor authors who may see and change a field

The field editor SHALL show, per field, which groups may read it and which may change it,
using `CnPropertyAccessEditor`, and SHALL save the choice as the property's
`authorization` block (`{read: [...], update: [...]}`) that OpenRegister enforces. A
property `authorization` the author did not change MUST be saved unchanged, conditional
rules included.

#### Scenario: an author hides a salary field from everyone outside HR and payroll

- GIVEN a schema with a field `salary` open in the field editor
- WHEN the author ticks Read for `hr` and `payroll` and Change for `payroll`, and saves
- THEN the schema's `salary` property carries an `authorization` block whose `read` rules name `hr` and `payroll` and whose `update` rules name `payroll` (a plain rule is written as `{group: 'hr'}`, which OpenRegister reads as the bare group name)
- AND OpenRegister returns the salary to a member of `hr` or `payroll` and leaves it out for a user in neither group

#### Scenario: a conditional rule survives a save

- GIVEN a field whose `authorization.read` holds `{group: 'team', match: {region: 'north'}}`
- WHEN the author changes another setting of the field and saves
- THEN that rule is saved unchanged
