# A notification step in a flow speaks the node's dialect

## Why

OpenRegister now refuses to publish a flow whose step config a node cannot read. Buildiq compiles a notification step for a flow (a manual or inbound trigger, or a notification next to a record, webhook or rule step) as `channels`, `recipients`, `subject` (a `{nl,en}` map) and an empty `message`. The `openregister.send-notification` node reads `recipients`, `title` and `message`, requires a message, and resolves recipients from user or group ids or a `{{ field }}` placeholder. Every such automation failed with a 500 on compile or enable ("A notification needs a message"), seen live on NC34 + PG16 (or-x5, 6 Dec 2026).

## What changes

- The flow builder writes `recipients`, `title`, `message` only. The subject becomes the title (English first, then Dutch) and also the message when the action names none. `channels` is dropped: the step type is the channel.
- Recipients pass through as ids; a `{kind: user|group, id}` record becomes its id.
- A recipient record that derives people from the object's access list (`object-acl`, the editor's default) has no flow equivalent. It is refused at compile time with a plain reason, instead of publishing a flow that fails later.
- A record step (`object-op`) with an empty field mapping is refused at compile time for the same reason: OpenRegister's object-write node refuses a write with nothing to write.

## Impact

`lib/Service/Automation/AutomationFlowBuilder.php` and its unit test. The notifications dialect path (a notification alone on a record trigger) is unchanged.
