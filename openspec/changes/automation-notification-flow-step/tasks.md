# Tasks

## 1. Build

- [x] 1.1 `AutomationFlowBuilder::notificationConfig` writes `recipients`, `title`, `message` (subject as title, and as message when none), drops `channels`
- [x] 1.2 Recipients: strings pass, `{kind: user|group, id}` records become ids, nothing reachable refuses at compile time
- [x] 1.3 Unit tests: the node dialect, a Dutch-only subject and an explicit message, the access-list refusal; compile golden re-recorded (only the 20 manual-trigger notification cases change)
- [x] 1.4 A record step with no field to write refuses at compile time (OpenRegister's object-write refuses it at publish); the inbound-trigger test fixture wrote `mapping` instead of the editor's `fieldMapping` and is corrected

## 2. Test

- [ ] 2.1 Live on NC34 + PG16: a manual automation with a group recipient compiles, publishes and notifies
  - Blocked this run: no live stack fitted the hour; the e2e composer also only offers the access-list default, so the e2e reds or-x5 listed move from a 500 to a clear refusal until 3.1 lands.

## 3. Follow-up

- [ ] 3.1 Let the editor pick users or groups for a notification (or have OpenRegister's flow node resolve an object's access list), so a flow notification can be authored from the UI
  - Product decision: which of the two; queued as a DECISION on the state branch.
