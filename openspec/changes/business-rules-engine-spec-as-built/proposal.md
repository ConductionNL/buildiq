# Business-rules-engine spec says what the engine does

Four scenarios of `business-rules-engine` described behaviour that no code has: a global rule that is read-only, a notification when a rule set is activated, archiving of old logs, and a timeout answer. The engine is right in all four cases, so the spec is changed, not the engine.

## What changes

- The timeout scenario already names the 408 answer and the engine's own error text (main carries it since the time-budget change); nothing more to change there.
- REQ-BRE-013 says the cleanup job purges logs older than 90 days. It does not archive. The job's docblock said it did, and now says it purges.
- REQ-BRE-010 describes the impact analysis as built: it lists the calling apps with their call counts. Notifying their owners moves to REQ-BRE-024 (planned).
- The global-rule sentence and scenario leave REQ-BRE-007 and become REQ-BRE-023 (planned).
- REQ-BRE-009 no longer says logs are archived after retention.
- Every scenario carries an `@e2e` marker: a test that covers it, or a reasoned exclusion for the two planned ones.

No engine code changes beyond the docblock.

Refs ConductionNL/buildiq#2725
