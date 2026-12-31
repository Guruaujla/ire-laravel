# Changelog

Changes to the public `/v1` API, its webhooks and the PHP SDK and Laravel
package, newest first. The API is pre-release (`1.0.0-emitted`): treat `/v1` as
subject to change until the [stability policy](https://api.integrationengine.ca/console/developer-docs/stability.html) is published.
Additions never need action from you: new fields, error codes and enum values
can appear at any time, so tolerate values you do not recognise.

**How to read this page.** Each section headed "Production release" is live in
production from that date (UTC); build and test against those. Changes that are
merged but not yet in production are listed only under
[Coming next](#coming-next-not-in-production-yet) at the end of this page; do
not rely on them until they move into a production release. Check this page
whenever you start new integration work, and before each of your own
releases. Sections dated before 2026-12-01 are grouped by the day a change was
made; each reached production with the next release after it.

## 2026-12-31: production release

Check these first; they change what your code may already read:

- [Telephony API](telephony.md#calls-records-and-times), PBXware call records:
  - **Changed meaning:** `duration_seconds` is talk time, as it is on
    FusionPBX. Before, it included ringing. The totals and averages of `stats`
    follow. FusionPBX values did not change.
  - **Changed ids:** each record has its own `id`. Before, the records of one
    call shared one. The main record of a call keeps the id it had.
  - **Changed counts:** `stats` counts calls. Before, it counted records, so a
    call with several records counted more than once, and so could its talk time.
- [Accounting API](accounting-operations.md#accounting-operations-reference): a job whose document is, or may
  be, in QuickBooks or Xero fails with `accounting.write_uncertain`, and the
  advice is to stop and reconcile, never to send it again.
  - A QuickBooks invoice, refund, credit memo, payment or invoice change that was
    written but differs from what was sent. Before, an invoice answered
    `accounting.tax_mismatch` and the others `accounting.provider_refused`, which
    read as if nothing was saved. `candidate_provider_id` names the document and
    `message` says what differs.
  - A payment, refund or other new QuickBooks document whose answer was lost and
    whose automatic retry was then refused, for example because the payment had
    already lowered the invoice's balance. Before, it could answer
    `accounting.revision_conflict`.
  - A fault of the provider or of our own service after the write was sent.
    Before, it answered `accounting.provider_refused`. When nothing was sent, it
    still does.
  - A tax mismatch found before the write is still `accounting.tax_mismatch`.
- [Accounting API](accounting-operations.md#accounting-operations-reference) and
  `POST /v1/operations/execute`: a date that does not exist, such as
  `2026-13-40`, is refused with `400 request.validation_failed` and nothing is
  written. Before, it was accepted with `202`, and QuickBooks could create the
  document under another date while the job reported a failure. Real dates are
  not affected.
- [Calendar](calendar.md#calendar-api) and [Email](email.md#read-a-mailbox) reads: a time
  filter with a date that does not exist (30 February) is refused with `400`.
  Before, it was read as a day in March.
- The job list refuses a `cursor` it did not return with
  `400 request.validation_failed`. Before, it answered the first page again,
  which could make a loop endless.

Accounting:

- [Accounting API](accounting-operations.md#accounting-operations-reference): spaces around a document number, a
  payment reference or a line description are removed before the document is
  written. Before, QuickBooks saved such a document without them and the job
  failed.
- [Prepayments](accounting-operations.md#accounting-operations-reference) (QuickBooks and Xero): applying a
  prepayment again under an application id that was already unapplied is refused
  with `409 accounting.document_exists`. Before, it answered `completed` and
  applied nothing. Send a new application id.
- [Accounting API](accounting-operations.md#accounting-operations-reference) (QuickBooks):
  - Deleting an invoice you voided through this API is `409 accounting.unsupported_change`. Before, it was
    `accounting.invalid_input` or `accounting.revision_conflict`.
  - A tax code match answers `429` or `503` when QuickBooks did not give the list
    it needs. Before, it could answer `none`, as if no such code existed.
  - A prepayment you voided reads `voided` at once. Before, it could read
    `active` until QuickBooks sent its notification.
  - A second invoice create under a used `erp_id` with other content says so in
    the job's `message`.
- [Accounting API](accounting-operations.md#accounting-operations-reference) (QuickBooks): three reads give a
  clear answer where they used to say "try again".
  - `GET …/documents/{invoice|payment|prepayment}/{erp_id}` of a document that
    QuickBooks no longer has is `410 accounting.document_deleted`, like the PDF
    and online-link reads. It was `503 accounting.provider_unavailable` every
    time.
  - Looking up or binding a QuickBooks record by an id that does not exist says
    that it was not found, and repeating it no longer pauses the connection.
  - A prepayment that was partly refunded can be read. In the QuickBooks status
    read and [webhook](webhooks.md#quickbookstransactionstatus_changed) the
    refunded part is the new optional field `other_linked_minor`.
- [Accounting API](accounting-operations.md#updating-a-paid-invoice) (Xero): a
  due date or line description change now also works on an invoice whose payment,
  credit or refund was written through this API. It always ended
  `accounting.revision_conflict` before.
- [Accounting API](accounting-operations.md#errors) (Xero), clearer refusals:
  - An `accounting.invoice.create` with other content under an `erp_id` that is
    already written ends `accounting.document_exists` and names the invoice in
    `candidate_provider_id`.
  - A customer or item upsert refused with `accounting.mapping_conflict` says
    which record holds it (`reason`, `bound_erp_id`).
  - `tax_rounding` `per_rate` and `remainder` are refused with `reason`
    `provider_unsupported`, as the capabilities say.
- [Activity log](accounting-erp-screens.md#erp-screens-for-accounting): a finished operation has
  `document.provider_id`, and prepayment and credit application lines are worded
  correctly. A document that was saved with other details than were sent says so,
  with its `provider_id`.

Telephony:

- [Telephony API](telephony.md#calls-records-and-times): call records have a new
  `call_id`, the same on all records of a call (`null` on FusionPBX), and
  `ring_seconds`, the time before the answer. On PBXware the `extension` filter
  also returns the calls that the extension made with another caller ID. Before,
  they were missing.
- [Telephony API](telephony.md#caller-id-in-call-records): call records gain
  `caller_id_number` and `caller_id_name` (the outside number an outbound call
  went out with), `dialed_number`, `sip_call_id` and `hangup_cause`. PBXware
  reports only the first two.
- [Telephony API](telephony.md#default-caller-id-of-an-extension) (FusionPBX):
  extensions gain `caller_id_number` and `caller_id_name`, the default caller ID
  of their outbound calls. You can read, set and clear them.
- [Telephony API](telephony.md#reads) (PBXware): call records filtered by
  `direction` work when you also send `extension`. Before, this filter always
  failed. Without `extension` the answer is a clear
  `422 telephony.validation_failed`.
- [Telephony API](telephony.md#pbx-differences) (PBXware): an IVR key that goes
  to a queue reads `queue`. Before, it read `ring_group`. An IVR name with an
  accented letter, a hyphen or other punctuation is refused before the write, and
  `field_rules` names the rule. Before, the PBX refused it.
- [Telephony API](telephony.md) (PBXware): when the PBX refuses a new name or
  number of an IVR, a DID or a ring group, the request ends at once with the PBX's
  message. Before, it could stay in `processing` for more than a minute and end as
  `telephony.write_not_applied` without a reason.

Customers and connecting:

- New `PUT /v1/tenants/name` changes the stored name of a customer. Its ids,
  connections and jobs stay as they are. A blank name is refused. Developer MCP:
  `rename_customer`.
- Connecting an accounting provider: a customer who left one provider's sign-in
  unfinished can start the other one at once. The unfinished one ends with the
  new `reason` `session_replaced`. Before, `accounting.connection_exists`
  blocked the other provider for 17 minutes.
- [Accounting API](accounting-operations.md#errors): a connect refused with
  `accounting.connection_exists` only because a sign-in at the other provider is
  still running has the new `reason` `sign_in_in_progress`, and its advice is to
  send the same request again (`retry_same_request`). It was `fix_setup`.
- Connecting any provider: a person who opens a sign-in link that no longer
  works sees a short page that says what to do, not JSON. The status is still
  `410`, and a caller that does not accept HTML still gets the problem.
- `GET /v1/providers` says `enabled: false` for a provider that cannot be
  connected in that environment, such as Microsoft Teams.
- `503 connect.provider_not_configured` carries `decision` `ask_operator`
  and `retryable` false. It carried neither, and the SDKs decided
  `stop_and_reconcile`, although no connect session was created.

Meetings, email and Context:

- [Meetings API](meetings.md#errors): ending or updating a meeting that is
  still being created answers `409 meetings.meeting_not_started`, and sending
  the same request again works once the create is done. It was
  `meeting_not_active`, which reads as "nothing to end". Listing the meetings of
  an id that is not a meeting connection is `404
  meetings.connection_not_found`, not an empty list.
- [Email API](email.md#errors): a refused send says what was wrong when we can
  tell (a recipient, the conversation, the size), and the new optional field
  `error.provider_error_code` has the provider's own error word.
- [Context API](context.md#context-api):
  - While the accounting system does not answer, a lookup that has no index yet
    says `provider_unavailable`. When the accounting system refuses the
    connection, it says `reconnect_required`. Both said `index_not_ready`, with
    no end. The capabilities read gives the same reasons.
  - When the accounting system refuses the connection, reading a summary and
    starting a watch say `409 context.reconnect_required` too. They said "try
    again" (`503`) or "the index is not ready". The runtime also stops asking
    that system every few minutes: it tries once an hour, and right after a
    reconnect.
  - The `sequence` of a summary no longer goes down when the summary turns
    `stale`.
  - A PBX or carrier connection id is a `404`, not a `500`, also in the
    capabilities and settings reads of the Accounting API.

Jobs, webhooks and tools:

- A job that fails for good goes straight to `dead_lettered`. Before, a read
  at that very moment, or a calendar, meeting or email request that waits for its
  job, could show `failed` first.
- `POST /v1/sync-jobs/{id}/replay`: a second replay of the same job returns the
  first replacement job, unless that one failed. Before, two quick replays could
  run two jobs; the record was written once either way. The answer also has a
  `polling_url`. A replay that arrives while the first one is starting gets
  `202` with that job too, not `409`.
- `POST /v1/operations/execute`: the answer has `idempotent_replay`. When it is
  true, the key already had a job, which may have finished or failed: read
  `polling_url` for its state.
- `GET /v1/sync-jobs/{id}` and the job list gain `attempts_made`, how often a
  job ran. `attempt_count` counts only attempts that failed and were retried.
- [Webhooks](webhooks.md#failure-codes): a delivery that your server accepted after a failed
  attempt shows no failure code in the recent deliveries. Before, it kept the
  code of the failed attempt. Deliveries show how often each was sent, starting
  at 1.
- In the API file, the patterns of an event's `description` and `location` and
  of PBX `domain` fields accept ordinary text. The codes a finished QuickBooks
  or Xero job can carry are in `x-ir-stored-job-codes`.
- Developer MCP: `check_setup` can check a webhook on its own and offers no
  revoked one; `list_enabled_operations` also lists the calendar, context, email,
  meetings, telephony and shipping operations; `explain_error` knows the codes
  of finished jobs and webhook deliveries.

## 2026-12-29: PHP SDK and Laravel package 1.22.0

- The Laravel package waits 30 seconds for an answer by default instead of 15.
  If you published `config/integration-runtime.php`, change the 15 in it
  yourself. The PHP SDK sets no limit of its own.
- `SyncJob::recovery()`: what to do about a job that ended without success.
- `JobOutcome`: one set of job end states and one answer to "send it again?" for
  every API's jobs. `RuntimeProblemException::decision()` knows the
  `telephony.*` codes, the newer `calendar.*` codes and 11 more. A PBX that is
  busy or did not answer is now `retry_same_request` with the same
  `Idempotency-Key`; it was `stop_and_reconcile`.
- `Calendar::calendars()` and `events()` take `limit`, and `$stage` of
  `MeetingArtifactsReady` can be `updated`.
- The Laravel package requires the SDK at `^1.22.0`.

## 2026-12-29: second production release

- [Accounting API](accounting-operations.md#accounting-operations-reference) (Xero): a new invoice is accepted
  sooner, above all when several are sent at once. The tax rates it is checked
  against may be up to 5 minutes old, so two answers changed:
  - When a rate was changed, switched off or removed in Xero in those minutes
    and the invoice still fits the old one, the request is accepted with `202`
    and its job fails with `accounting.tax_mismatch`. Before, the request itself
    was refused with a `409`; for a rate switched off or removed that was
    `accounting.mapping_missing`.
  - When Xero can't give its rates for a moment, the request can be accepted and
    its job waits for them. Before, it was refused with a `503` or `429`.

  Nothing is written to Xero on a wrong rate, as before.
- [Accounting API](accounting-operations.md#accounting-operations-reference) (Xero): when the calls we may make
  to a connection's Xero run out for a moment, a write that must check something
  in Xero first waits up to 15 seconds in all for its turn, then answers `429`.
  Before, a payment got that `429` within a few seconds, while a new or changed
  invoice could wait up to 25 seconds for each check. Allow at least 30 seconds
  for saves in your client; the default in our Laravel package is 30 from
  1.22.0 (15 before), and in our TypeScript and Python SDKs 30 from their next
  version. After a client timeout, send the same request again with the same
  `idempotency_key`: it returns the same job and never writes twice.
- A refused replay (`409` on `POST /v1/sync-jobs/{id}/replay`) carries
  `recovery`: [what to do about the job](webhooks.md#what-to-do-about-a-failed-job)
  instead. It is `stop_and_reconcile` when a replacement job may still run
  (poll the one in `instance`), and `null` when there is nothing to recover.
- Eleven more error codes carry `decision` and `retryable` in the body,
  among them `credentials.busy` and `quickbooks.status.*`
  codes: send the same request again. The next SDKs will give the same answer.
  The advice for four codes is corrected: `connect.access_change_blocked` can be
  sent again once the running work has finished; `connection.recovery_pending`,
  `master.not_found` and `sync_job.replay_in_progress` should not be sent again
  on a timer.

## 2026-12-29: production release

- [Telephony API](telephony.md#writes): saves sent at the same moment for one
  PBX customer finish sooner. Before, they all waited in a queue, and two of
  them could take 10 seconds or more. Now the next save starts as soon as the one
  before it is done. In our tests on a PBXware server two saves at the same
  moment finished in about 3 and 5 seconds. Four or more at once can still go
  through the queue. Requests and answers stay the same.
- [Telephony API](telephony.md#writes-on-the-same-object): changes to the same
  object that wait in the queue are sent in the order we stored them. A write
  that has not been sent 30 minutes after it was accepted fails with
  `telephony.write_not_started` and is not sent later. Changes sent within
  a few seconds of each other can still be stored in another order, so keep
  waiting for the answer to one change before you send the next.
- [Accounting API](accounting-operations.md#accounting-operations-reference), QuickBooks: changing or voiding
  an invoice, and voiding a payment, finishes sooner. Before, such a request
  often waited more than 10 seconds longer than needed. Requests, answers and
  error codes stay the same.
- [Accounting API](accounting-operations.md#accounting-operations-reference) (Xero): the `balance` of a voided
  invoice is `0.00` in the document read and in the
  `accounting.document.status_changed` event, as it already was in the result of
  the void. Before, both could still show the amount that was owed before the
  void. A voided prepayment reads `0.00` too. An invoice voided earlier may send
  one more event with the corrected balance.
- [Context API](context.md#context-api) (Xero): when a connection's Xero calls for the
  day run out while a customer summary is being read, the answer is
  `429 context.rate_limited` at once, with `Retry-After`. Before, it could take
  about 10 seconds longer and be a `200` with the missing parts in
  `incomplete_fields`. When only the calls of the minute run out, a summary
  waits up to about 4 seconds for more, then answers with `incomplete_fields` as
  before. That wait could reach 10 seconds, so on a busy connection missing
  parts can become a little more common.
- [Meetings API](meetings.md#meetings-api), [Context API](context.md#context-api) and
  [Accounting API](accounting-operations.md#accounting-operations-reference): a request that waits a moment for
  a connection's call limit goes on as soon as calls are available again. Before,
  it could, rarely, wait too long and get a `429`.

## 2026-12-28: production release

- [Accounting API](accounting-operations.md#accounting-operations-reference): saving a customer, an item, an
  invoice or a payment in QuickBooks, and an invoice or a payment in Xero,
  finishes sooner. In our tests a QuickBooks payment went from about 17 to 7
  seconds, an invoice from 14 to 7 and a customer from 11 to 6; a Xero invoice
  went from 8 to 5. Requests, answers, webhooks and error codes stay the same.
- [Meetings API](meetings.md#meetings-api), [Calendar API](calendar.md#calendar-api) and
  [Email API](email.md#email-api): creating, changing, ending or deleting a meeting or
  an event, and sending an email, finishes sooner: by about half a second in our
  tests. Requests, answers and error codes stay the same.
- [Meetings API](meetings.md#meetings-api) and [Calendar API](calendar.md#calendar-api): a change
  starts right away instead of waiting its turn in a queue. In our tests that
  saved about another half second, and the slowest change took 3.5 seconds
  instead of 9.1. When two changes arrive on one connection at the same moment,
  the second still waits in the queue. Requests, answers and error codes stay
  the same.
- [Calendar API](calendar.md#failed-writes): the person's permission is
  checked once more right before a change is sent to Google. A change accepted
  just before the person took the permission away fails with
  `calendar.insufficient_scopes` or `calendar.connection_not_active`, and nothing
  is sent. (This was listed under 2026-12-27 by mistake.)
- [Accounting API](accounting-operations.md#accounting-operations-reference): the same request sent several
  times at the same moment (same `idempotency_key`, same body) is no longer
  refused because of the record its own first copy just created: the slower copy
  gets the same job. Before, it could, rarely, get `409 accounting.document_exists`.
  Nothing was created twice before either.
- [Accounting API](accounting-operations.md#accounting-operations-reference), Xero: after several saves at
  once, the stored status of an invoice or a payment is up to date within a few
  minutes. Before, it could take more than 10.

## 2026-12-27: production release

- [Meetings API](meetings.md#meetings-api) and [Calendar API](calendar.md#calendar-api): creating,
  changing, ending or deleting a meeting or an event finishes sooner. In our
  tests the middle time went from about 6 seconds to about 4. Requests, answers
  and error codes stay the same, except for the repeated `idempotency_key` of a
  meeting described below.
- [Meetings API](meetings.md#after-the-meeting), Google Meet: reads of a
  meeting's recordings and transcripts have a higher limit per connection, and a
  read just over it waits a moment instead of being refused.
- [Meetings API](meetings.md#after-the-meeting): the recordings answer becomes
  `final: true` 24 hours after the scheduled end of a meeting nobody ended
  through the API, so you can stop checking it. Before, it could stay open for
  weeks. The meeting itself is not ended. Two new fields: `next_check_at` says
  when to read again, and `all_calls_checked` is false when the meeting had more
  calls than one read covers. A new `reason`, `not_all_calls_checked`.
- [`meeting.artifacts_ready`](webhooks.md#meetingartifacts_ready) is sent with
  stage `final` for those meetings too. A new stage, `updated`, tells you about
  a file that appears after `final`; handle it like `final`.
- [PBX API](telephony.md#telephony-api): a change whose caller hangs up just after the
  change was accepted still runs at once. Before, it could wait up to about
  two minutes first. It is sent once either way.
- JSON requests sent without `Content-Type: application/json`: accounting,
  calendar, email, meetings and QuickBooks mapping requests, and
  `POST /v1/operations/execute`, answer `400 request.validation_failed`
  instead of a `500`, a `502` or a misleading `404` or `409`. Send the header,
  as the SDKs do. Mappings, document links and snapshots keep accepting such a
  request, and now check its body.
- [Meetings API](meetings.md#meetings-api): a repeated `idempotency_key` whose job was
  already stored answers that job, even when the connection has become
  read-only since. Before, it could, rarely, be refused with
  `409 meetings.provider_error` (`provider_detail` `connection.read_only`).
  Nothing is sent twice, and a new key on a read-only connection is still
  refused.
- [Calendar API](calendar.md#calendar-api) and [Meetings API](meetings.md#meetings-api): the same
  request sent twice at the same moment (same `idempotency_key`, same body)
  always gets the same operation. Before, the second call could be refused, for
  example with `409 calendar.event_busy` or `409 meetings.update_in_progress`.
  Nothing was sent twice before either.
- [PBX API](telephony.md#writes): `POST` and `PATCH` requests also take
  `tenant_id` and `idempotency_key` in the JSON body, like the other APIs. The
  `tenant_id` query parameter and the `Idempotency-Key` header keep working.
- [Calendar API](calendar.md#read-events): the calendar and event lists
  also take `limit` (1 to 100), like the other APIs. `page_size` keeps working.
- Error codes: refusals with a `telephony.*` code, and the calendar codes that
  had none, carry `decision` and `retryable` like the other APIs. `409
  telephony.connection_not_active` is now marked as not worth resending until
  the connection is reconnected.
- Error codes: the API reference lists every email code, `410
  accounting.document_deleted` and the `quickbooks.status.*` and
  `quickbooks.recovery.*` codes. A new list, `x-ir-job-error-codes`, covers
  the codes a finished job ends with. No code changed.
- API reference: seven operations now declare the `429` they could already
  answer.
- [Developer MCP](https://api.integrationengine.ca/console/developer-docs/mcp.html#write-tools): the tools that give someone access
  (`create_key`, `add_member`, `add_webhook`, `update_return_urls`,
  `import_app`) are marked for the agent to ask you first and need
  `developer_confirmed: true`; without it they answer
  `developer_mcp.confirmation_required`. This guards against accidents.
- Developer MCP: an agent can no longer add an app owner
  (`developer_mcp.owner_role_not_allowed`). Add owners in the Console.
- Developer MCP: sign-in accepts only each client's own return address, not
  any address on its site. `get_telephony_capabilities` checks a PBX
  connection at most once in 60 seconds.
- Connect flow: a person who reloads the return page or comes back late is
  sent to your `return_url` with the outcome (`already_connected`, or `failed`
  with the original reason, `session_expired` or `callback_in_progress`)
  instead of seeing an error page.
- Service keys: a key created to replace another keeps the old key's IP
  ranges unless you send new ones.
- [Webhooks](webhooks.md#when-a-webhook-keeps-failing): the Console and the
  developer MCP tool `list_webhooks` mark a webhook as failing after 5 failed
  deliveries in a row. The webhook is not paused.
- `POST /v1/mappings/{sync_profile_id}/dry-run` is gone and answers
  `404 request.route_not_found`. It never had a successful answer: sync
  profiles are never created, so it could only answer
  `404 sync_profile.not_found`.
- [Webhooks](webhooks.md#retries): a delivery that keeps failing is tried 12
  times over about 24 hours, instead of 5 times over 15 minutes. Between the
  later attempts it shows as `pending` with the time of the next one, and an
  owner can redeliver it at once. Test events keep 5 attempts.
- [Failed jobs](webhooks.md#what-to-do-about-a-failed-job): the new field
  `recovery` says what to do about a job that ended without success. It is on
  `GET /v1/sync-jobs/{id}`, the job list and the `sync_job.dead_lettered`
  webhook.
- Webhooks: a job that ends in the runtime's own recovery paths (for example
  after its deliveries ran out) now sends its `sync_job.dead_lettered` event,
  and an event that could not be recorded when the job ended is sent later
  instead of lost.
- [Accounting API](accounting-operations.md#errors), QuickBooks: a new job
  error `accounting.write_not_applied`. Support can now check a write that had
  no confirmed result and end it as not applied; send the change again under a
  new id. Before, it stayed `accounting.write_uncertain`.
- Finished jobs of operations that write nothing for your customer (reads,
  Context API jobs, record snapshots and matches) and PBX jobs are removed 90
  days after their last change, 180 days if they failed, also when they were
  sent with an `idempotency_key`. Until then an exact retry returns the original
  job as before, except for a PBX write, whose key is remembered for 30 days
  (unchanged). Jobs of accounting, calendar, meeting and email writes and of
  shipping labels are still kept.
  See [Inspect an operation](https://api.integrationengine.ca/console/developer-docs/index.html#inspect-an-operation).
- Our records of signed requests that passed the sign-in check are deleted after
  30 days, and of refused accounting, calendar, meeting and email requests after
  90. This cannot be undone. See section 7 of the [privacy policy](https://api.integrationengine.ca/privacy).

## 2026-12-24: production release

- [Telephony API](telephony.md#telephony-api): PBX pages and saves got faster. Up to four
  reads run at once on one PBX connection, so a page that loads several lists
  together no longer has some of them refused for that. A single write runs as
  soon as it is accepted instead of waiting for a queue. Requests, answers and
  error codes did not change, and a write can still answer `202`.
  Writes sent at the same moment on one PBX connection can still go through the
  queue and take longer.

## 2026-12-23: watches and change events, and Xero in the Context API

- [Context API](context.md#context-api), QuickBooks and Xero connections: [watch](context.md#watches)
  a customer and get [`context.record.changed`](webhooks.md#contextrecordchanged)
  when the customer or one of its invoices, payments, credits or refunds
  changes. `GET .../changes` lists what changed since a point, for after an
  outage of your webhook.
- [`context.record.created`](webhooks.md#contextrecordcreated): a customer was
  added in the accounting system.
- On QuickBooks the event normally comes within a few minutes of the change, and
  within about two hours at most. On Xero, count on up to about four hours for
  now.
- Xero connections: lookup and summary work as they do for QuickBooks. A
  first summary of a customer can take several seconds.
- `GET /v1/context/connections/{connection_id}/capabilities` says what works on
  a connection.
- Summaries of watched customers are stored encrypted while your app watches
  the customer (see [What we store](context.md#what-we-store)).

## 2026-12-23: PHP SDK and Laravel package 1.21.0

- `Context::watch()`, `unwatch()`, `watches()`, `changes()` and
  `capabilities()`.
- `WebhookEvent::CONTEXT_RECORD_CHANGED` and `CONTEXT_RECORD_CREATED`; in
  Laravel the `ContextRecordChanged` and `ContextRecordCreated` events.
- The Laravel package requires the SDK at `^1.21.0`.

## 2026-12-23: customer lookup and summary switched on

- [Context API](context.md#context-api), QuickBooks connections: find which customer a
  phone number or email address belongs to (`POST /v1/context/lookups`), and
  read that customer's balance, open invoices, last invoice and last payment.
  The first lookup on a connection builds its index; list the
  [`context.index.ready`](webhooks.md#contextindexready) event to hear when
  it is done.
- The `Context` client of the PHP SDK and Laravel package 1.20.0 works in
  production for QuickBooks connections.
- Xero connections followed later the same day.

## 2026-12-22: PHP SDK and Laravel package 1.20.0

- `Telephony::packages()` and the `trunks` and `greetings` lists.
- `connection.health_changed`: `WebhookEvent::CONNECTION_HEALTH_CHANGED`,
  `isConnectionHealthEvent()` and `connectionHealth()`; in Laravel the
  `ConnectionHealthChanged` event.
- `Connections::start()` takes `access: 'read'` for a read-only QuickBooks or
  Xero connection.
- New `Context` client (Laravel `IntegrationRuntime::context()`). Customer
  lookup and summary were switched on on 2026-12-23.
- The Laravel package requires the SDK at `^1.20.0`.

## 2026-12-22: production release

- Telephony API (PBX servers: FusionPBX and PBXware): three new lists.
  `GET .../packages` (PBXware) returns the server's service packages, the
  values a PBX tenant create or update takes as `package`.
  `GET .../pbx-tenants/{pbx_tenant}/trunks` returns the trunks a PBX tenant can
  use; on PBXware their `id` is a DID's `trunk_id`.
  `GET .../pbx-tenants/{pbx_tenant}/greetings` (FusionPBX) returns the sound
  files usable as a `greeting`. On PBXware, `packages` and `trunks` need the
  connection's API key to be allowed on the server's master tenant. See
  [Lists for writes](telephony.md#lists-for-writes).
- Telephony API: ring group create and update take `greeting`, played before
  the members ring, and ring group reads return it.
- Webhooks: new event `connection.health_changed`, sent once when calls to a
  connection's provider keep failing and the runtime pauses them (`failing`),
  and once when a real call succeeds again (`recovered`), for every provider.
  It is explicit-only: name it in the webhook's event list to receive it. See
  [`connection.health_changed`](webhooks.md#connectionhealth_changed).

## 2026-12-21: production release

- `GET /v1/providers`: each provider has a `logo_url`, an SVG logo served by
  the runtime without signing so your product's browser can load it directly,
  or `null` when the runtime has no logo for that provider. The developer
  portal's Providers card shows the same logos.
- Read-only connections: send `access: "read"` when you start a QuickBooks or
  Xero connect session and the runtime refuses every write on that connection
  with `connection.read_only`. Connection reads carry the new `access` field.
  A reconnect without `access` keeps the mode.
- `GET /v1/accounting/connections/{id}/capabilities`: on a read-only
  connection every operation that would otherwise be available reports the
  new reason `read_only`.
- Read-only Xero connections ask Xero only for read scopes
  (`accounting.contacts.read`, `accounting.invoices.read`,
  `accounting.payments.read`, `accounting.settings.read`), and accept a Xero
  organisation in any base currency. Full-access Xero connections still need
  CAD. A Xero reconnect to read-only while writes are still in flight fails
  with `reason=access_change_blocked` and keeps the full grant.
- QuickBooks disconnect: when another connection in the runtime still uses the
  same QuickBooks company, disconnecting one connection no longer revokes the
  shared QuickBooks authorization, so the other connection keeps working.
- QuickBooks and Xero reconnects no longer fail with `reason=connection_changed`
  when the runtime renews the connection's tokens while the customer is on the
  consent screen; the new consent replaces the renewed tokens.
- Telephony API (PBX servers: FusionPBX and PBXware): onboarding jobs are
  live (`POST .../workflows/provision-tenant`, `.../workflows/extension-with-did`,
  `.../workflows/ring-group-setup`), each run as one job of PBX writes sent
  at most once, in order. The PHP SDK and Laravel package 1.19.0 methods for
  them now work in production. See [Telephony API](telephony.md#telephony-api).
- Telephony API: PBX writes reach the PBX about one second sooner.

## 2026-12-21: documentation

- Telephony writes: documented that every PBX write already sends
  `sync_job.completed` or, when it fails, `sync_job.dead_lettered`, so a
  webhook can replace polling a `202`. This has been the behaviour since PBX
  writes reached production on 2026-12-14; nothing changed in the API. See
  [Webhook when a write finishes](telephony.md#webhook-when-a-write-finishes).

## 2026-12-14: production release

- Telephony API (PBX servers: FusionPBX and PBXware): single writes are live.
  Create, change and delete extensions, phone numbers (DIDs), ring groups,
  IVR menus and queues; on FusionPBX also conferences, queue agents and
  voicemail boxes, and delete voicemail messages. Create and change PBX
  tenants (PBXware can also delete one). Changing and deleting a PBX tenant
  also needs the server owner's "PBX tenant edits"
  switch (`403 telephony.server_admin_writes_disabled` otherwise). Each write
  needs the connection's write switch on, takes an `Idempotency-Key`, is sent
  to the PBX at most once, and answers within about 10 seconds or with a
  polling URL (`GET /v1/telephony/operations/{job_id}`); resolve an unknown
  outcome by sending the same request with the same key.
- Telephony API: the `sip-credentials` read (SIP sign-in details) is live.
- The PHP SDK and Laravel package 1.19.0 write methods and `sipCredentials()`
  now work in production.
- Onboarding jobs (`/workflows/...`) stay off in production: they answer
  `403 telephony.not_available`, and capabilities report them as
  `not_available`. They are under Coming next.
  See [Telephony API](telephony.md#telephony-api).

## 2026-12-12: production release

- Accounting (QuickBooks): a per-rate tax invoice no longer fails with
  `quickbooks.invoice_tax_override_unconfirmed` when QuickBooks returns the
  same tax rate row twice, byte for byte. A repeated row that differs in any
  field is still refused.
- Developer MCP server: the PBX (telephony) tools are on the production
  server. `list_telephony_operations`, `get_telephony_operation_example`,
  `validate_telephony_request`, and `explain_error` for the telephony error
  codes, job failure codes and these tools' own refusals;
  `create_pbx_connect_link` (a person types the PBX key into a link, never
  the agent), `get_telephony_capabilities`, `get_telephony_settings`,
  `set_telephony_writes` (owners), and `run_telephony_read` (one read, 30 per
  connection per hour; owners only in production); `list_telephony_requests`
  and `get_telephony_request` for your app's failed `/v1/telephony` requests
  of the last 72 hours (at most the newest 1,000 per customer). The developer
  portal's PBX connection panel shows the same failed requests. See
  [Build a PBX integration](https://api.integrationengine.ca/console/developer-docs/mcp.html#build-a-pbx-integration).
- PBX writes and onboarding jobs reached production switched off. Nothing
  changes for you yet: they stay under Coming next until they are switched on.

## 2026-12-10: PHP SDK and Laravel package 1.19.0

- New `Telephony` client in the PHP SDK (Laravel
  `IntegrationRuntime::telephony()`; the Laravel package requires the SDK at
  `^1.19.0`). In production only the Telephony reads are live:
  `connect()`, `connectSession()`, `connectResult()`, `settings()`,
  `updateSettings()`, `capabilities()`, `pbxTenants()`, `pbxTenant()`,
  `list()`, `get()`, `voicemailMessages()`, `stats()`, `recordingAudio()`
  and `voicemailAudio()`. The client's `sipCredentials()`, write and
  onboarding job methods are refused in production until those are switched
  on (under Coming next). See [Telephony API](telephony.md#sdk).

## 2026-12-10: production release

- Telephony API (PBX servers: FusionPBX and PBXware) is live for reads.
  Connect a customer's PBX server with its host and API key, from your
  backend (`POST /v1/connections/credentials`) or through the hosted form
  (`POST /v1/connections/credentials/connect-session`), with an optional
  declared version, lowest accepted versions (`min_versions`) and required
  capabilities (`required_capabilities`). Each connect, and each hosted form
  link, makes a new connection, so a tenant can hold several PBX servers;
  send `connection_id` to replace one connection's API key. Read and change a connection's
  settings, and read its capabilities. Read PBX tenants, extensions, phone
  numbers, ring groups, IVR menus, queues, queue agents, conferences,
  voicemail boxes and messages, call records, recordings and call counts,
  paged with a cursor, and download recording and voicemail audio with
  `Range`. See [Telephony API](telephony.md#telephony-api).
- Developer portal: PBX connections show their settings, write switch and
  capabilities.
- Not switched on yet: the `sip-credentials` read, PBX writes and onboarding
  jobs (refused in production; capabilities report them
  `operation_disabled`). They are under Coming next.

## 2026-12-09: production release

- Accounting (QuickBooks): `accounting.refund.create` and
  `accounting.credit_memo.create` with `original_invoice` take
  `expected_totals.tax_rounding` `remainder`, for tax computed as "tax before
  minus tax after" when an order is lowered: each component's tax may be the
  `per_rate` amount or exactly one cent above or below it, with `tax_lines`.
  All reversals of an invoice still never exceed its tax. Available where the
  connection's capabilities show the new feature `tax.rounding_remainder`;
  Xero refuses `remainder`. See
  [Rules that apply to all of them](accounting-operations.md#accounting-operations-reference).
- Accounting (QuickBooks): tax codes whose rate has a history, such as the
  Saskatchewan "GST/PST SK" and "PST SK" codes (PST 5% until 2017-03-22, then
  6%), can be mapped and used. They were refused as not usable before. The runtime
  uses the rate in force today. A new invoice, credit memo or refund dated
  before that rate started is `409 accounting.tax_mismatch`, because
  QuickBooks would tax it at the earlier rate. Tax codes whose rate has ended
  (the old HST NB, NL and PE codes) stay not usable and now carry
  `unusable_detail` naming the end date. See
  [Tax](accounting-operations.md#accounting-operations-reference).
- Telephony and Shipping groundwork (database tables, credentials
  connections, PBX routes) reached production switched off. Nothing changes
  for you yet: no provider takes credentials in production, and the
  Telephony and Shipping items stay under Coming next until they are
  switched on.

## 2026-12-07: PHP SDK and Laravel package 1.18.0

- New outbox state `waiting` for an accounting `fix_setup` refusal (it was
  `pending`), `OutboxDecision::nextAttemptAt()` (1 hour, 6 hours, then every
  24 hours for `waiting`), `retryable()` / `resendWhen()` on the problem
  exception, `Accounting::waitingWrites()`,
  `WebhookEvent::ACCOUNTING_MAPPING_READY` and the Laravel event
  `AccountingMappingReady`. The Laravel package requires the SDK at
  `^1.18.0`. Upgrading: handle `waiting` wherever you switch on outbox
  states (a PHP `match` with no default arm throws on it), widen any outbox
  status column that is an enum or has a CHECK constraint, and stop
  resending `waiting` rows on the `pending` schedule. See
  [the outbox pattern](accounting-operations.md#reliable-delivery-the-outbox-pattern).

## 2026-12-06: production release

- Performance: production's databases and connection coordinators moved to
  eastern North America, next to where most requests arrive. Writes such as
  the signed-request nonce now take about 45 ms instead of about 100 ms. No
  change to the API.
- Accounting: writes refused with `accounting.mapping_missing` are recorded
  against the mapping they need. New opt-in webhook `accounting.mapping.ready`
  says when those mappings are written (one event per connection per minute,
  up to 100 mappings), and `GET /v1/accounting/connections/{id}/waiting-writes`
  lists the waiting writes (`status=open` to map, `status=ready` to resend). A
  repeated refusal of the same request body carries `repeat_count` and is
  still a `409` with every check run, so a resend after the mapping is
  written is accepted at once. The Console shows **Stuck writes** per
  customer. The SDK methods arrived with PHP and Laravel 1.18.0 (above); TypeScript and
  Python are under Coming next. See
  [Writes waiting on a mapping](accounting-operations.md#writes-waiting-on-a-mapping)
  and [`accounting.mapping.ready`](webhooks.md#accountingmappingready).
- Developer MCP server: agents that support Client ID Metadata Documents
  (CIMD), such as Claude, Claude Code and VS Code, sign in with their
  published document instead of registering. Registration (DCR) still works.
  The sign-in page shows the domain that serves the agent's document, and
  the same return-site list applies. See [Sign in](https://api.integrationengine.ca/console/developer-docs/mcp.html#sign-in).
- Accounting (QuickBooks): a numbered `accounting.invoice.create` is accepted
  faster. Its duplicate-number check no longer asks QuickBooks; it checks the
  invoice numbers sent through the runtime for that company. A number another
  create already holds is still refused at once with
  `accounting.document_exists`. A number that exists only in QuickBooks (entered
  there directly) now fails the job with `accounting.document_exists` instead
  of the submit. Handle the code in both places, as the
  [error table](accounting-operations.md#errors) already says.
- Errors: problem bodies for `accounting.*`, `meetings.*`, `calendar.*` and
  `email.*` codes carry `decision`, `retryable` and, for an accounting
  `fix_setup` refusal such as `accounting.mapping_missing`, `resend_when`.
  A refusal with `retryable: false` fails identically until something
  changes: do not resend it on a timer. See
  [Accounting operations, Errors](accounting-operations.md#errors).
- Developer MCP server: guide tools serve the API guides (`get_guide`), the
  accounting and QuickBooks operation catalogs with examples and request
  validators, and `explain_error` for an error code.
  See [Developer MCP server](https://api.integrationengine.ca/console/developer-docs/mcp.html).

## 2026-12-03 (23:12 UTC): production release

- Accounting (QuickBooks): an `accounting.invoice.update` can now lower the
  total of an invoice below what **two or more** payments paid, like the
  one-payment case (new feature `invoice.lower_below_paid_multi_payment`).
  Results of an update below the amount paid gained `payments` (what each
  payment applied before and after, and for a prepayment its
  `application_ids`) and an `excess_left_unapplied` side effect per payment
  cut. Such an update waits while a change to one of its payments is in
  progress. While it is in progress, a prepayment apply or unapply on that
  invoice, and a void, delete, update, refund or void of one of its payments
  or prepayments, waits too (`accounting.operation_in_progress`). See
  [Updating a paid invoice](accounting-operations.md#updating-a-paid-invoice).
- Accounting (QuickBooks): `accounting.invoice.create`,
  `accounting.credit_memo.create` and `accounting.refund.create` now take
  `expected_totals.tax_rounding`: `per_line` (the default, unchanged) or
  `per_rate` (tax rounded once per component on its whole base). A `per_rate`
  document is checked against the company's live tax rates before it is sent;
  a difference fails the job with `accounting.tax_mismatch` and nothing is
  sent. Available where the connection's capabilities show the new feature
  `tax.rounding_per_rate`; Xero refuses `per_rate`. Also, `tax_lines` sent on
  a QuickBooks invoice, credit memo or refund create that do not fit its
  rounding are now refused at submit (`409 accounting.tax_mismatch`) instead
  of failing later as a job. See
  [Rules that apply to all of them](accounting-operations.md#accounting-operations-reference).

## 2026-12-03: production release

- Developer MCP server: a hosted MCP server is live at `<runtime>/mcp`
  (`https://staging.integrationengine.ca/mcp`, `https://api.integrationengine.ca/mcp`)
  for Claude Code, Codex, Cursor, VS Code, claude.ai and ChatGPT. The agent
  signs in through the Console as you (read only by default, write is a
  separate tick, 30 days) and reads your apps, keys, team, customers,
  webhooks, connections, failed jobs, logs, setup checks and usage. With
  write access it can create apps, keys and customers, manage the team and
  webhooks, replay failed jobs and import an app into production; secrets are
  shown once. My apps has a **Connect an AI agent** panel with the setup for
  each agent, and **Connected agents** to revoke one.
  See [Developer MCP server](https://api.integrationengine.ca/console/developer-docs/mcp.html).
- Accounting (QuickBooks): an `accounting.invoice.update` under a `change_id`
  whose earlier request failed, sent with a new idempotency key, is now refused at
  submit with `409 accounting.revision_conflict` and a message that says to
  use a new `change_id`. Another body under a `change_id` that is completed or
  in progress fails as a job with `accounting.revision_conflict`. Before, both
  failed after admission with `accounting.provider_refused`, or were held for
  manual review. Nothing is sent in any of these cases.

## 2026-12-02 (12:23 UTC): production release

- Accounting (QuickBooks): an `accounting.invoice.update` that changes
  quantity, unit price or amount (tax is recalculated) on a **paid or part-paid** invoice with
  more than one line, mixed tax codes or a non-taxable line is no longer
  refused with `accounting.capability_unsupported` /
  `quickbooks.invoice_update_expanded_case_unqualified`. The payments stay
  applied, under the existing paid-invoice rules. Changing a line's tax code
  still needs an unpaid invoice. No per-company step for ERP apps. A job
  refused before this release wrote nothing: resend it with a new
  idempotency key and the invoice's current revision.

## 2026-12-02 (07:40 UTC): production release

- Accounting (QuickBooks): an `accounting.invoice.update` that changes
  quantity, unit price, amount or tax on an unpaid invoice with more than one
  line, mixed tax codes or a non-taxable line is no longer refused with
  `accounting.capability_unsupported` /
  `quickbooks.invoice_update_expanded_case_unqualified`. It runs as
  `quickbooks.invoice.update_lines` and its result also carries `lines`. No
  per-company step. The same edit on a paid or part-paid invoice is still
  refused; support for it is coming in a later release.

## 2026-12-02 (01:50 UTC): production release

- Email: sends from different mailboxes no longer wait for each other, and a
  send held back by its mailbox's pace is retried for up to 30 minutes
  (before: a few minutes). A burst of a few hundred messages from one mailbox
  goes out at about 15 to 20 a minute instead of ending some of them
  `email.provider_rate_limited`. One mailbox still sends one message at a
  time, about 20 a minute. No action needed.

## 2026-12-01 (13:54 UTC): production release

- Accounting: after a customer switches company, the same `erp_id` can now be
  sent to the new company (QuickBooks or Xero). It becomes a new document
  there; the old company's document is unchanged. The
  `reservation.erp_id_held_by_other_company` refusal no longer occurs. See
  [Switching company](accounting-erp-screens.md#switching-company).
- Rate limits: the per-app quota (`429 rate_limit.quota_exceeded`) stays at
  3,000 requests a minute by default and can be raised for one app to a whole
  multiple of that on request. On a signed `/v1` request the `429` body's
  `detail` states the limit in force for your app. The pre-authentication
  IP shield (`429 rate_limit.shield_shed`) is now 30,000 requests a minute.
  No action needed.

## 2026-12-01 (06:53 UTC): production release

- Meetings: a meeting's title and times are erased 90 days after the meeting
  ended (or its create failed) and 90 days after the connection is
  disconnected, or sooner on request through support. A meeting read then
  returns `title`, `start`, `end`, `scheduled_start` and `scheduled_end` as
  `null`; ids, the join link, meeting code, dial-in, access and status stay.
  An active meeting on a connected account is not affected. See
  [Meetings](meetings.md#what-the-runtime-keeps-and-for-how-long).
- Email: `message.from.email` sets the From address of a send (default: the
  connected mailbox). The runtime checks syntax only; Gmail sends from a
  verified send-as alias and may replace an unverified one with the mailbox
  address. A same-key retry with a different `from.email` answers
  `409 email.idempotency_conflict`. See [Send a message](email.md#send-a-message).
- Calendar: the status link of a write (`polling_url`,
  `GET /v1/calendar/operations/{job_id}`) now answers the write's status in the
  rare case where the write was accepted but its job was not recorded against
  it, instead of `404 calendar.operation_not_found`.
- Calendar: when an event's content is erased under retention (90 days after
  it was deleted, its create failed or its connection was disconnected, or
  sooner on request), the stored result of each write job and the copy of the
  request are erased too. A finished write then still reads as finished with
  no error; its event reads `event: null`, and `GET /v1/sync-jobs/{id}` shows
  `result: {"content_redacted": true}` for its create or update job.
- Laravel package 1.17.1: allows Guzzle 8
  (`guzzlehttp/guzzle` `^7.8 || ^8.0`), so it installs on a Laravel 13 app
  that resolved Guzzle 8.
- Docs: Xero is available in Production (the environments table said
  otherwise), and the accounting reference now states how tax is rounded and
  compared (see [Operations](accounting-operations.md#operations)).
- Accounting: customer, item and tax code bindings now stay usable after a
  reconnect to the same QuickBooks company or Xero organisation. Before, they
  read as unbound (`409 accounting.mapping_missing` with
  `mapping.state: "unconfirmed"`, or `404 accounting.mapping_not_found`) until
  bound again. Binding another ERP id to a provider record that is already
  bound, from before a reconnect or not, now answers
  `409 accounting.mapping_conflict` (`bound_to_other_record`) instead of
  moving the record. No action needed; re-binding the same pairs still works.
- Accounting: an `erp_id` is now kept per provider company, so a customer who
  switches company can later send the same ERP document to the new company.
  Reads for an `erp_id` answer for the company the connection holds now.
  Until a follow-up release turns on that reuse, a write for an `erp_id`
  the previous company holds ends `accounting.idempotency_conflict` with
  `provider_detail` `reservation.erp_id_held_by_other_company`, and nothing is
  sent. A record kept from before companies were stored refuses with
  `accounting.write_uncertain` and `reason` `company_unknown` (or
  `provider_detail` `reservation.company_unknown` on a job), and
  nothing is sent; contact support. Calendar, Meet, Teams and email sends are
  unchanged. See
  [Switching company](accounting-erp-screens.md#switching-company).

## 2026-11-29

- Connections: `GET /v1/connections/connect-session/{session_id}` reads the
  signed outcome of a connect session (`status`, `reason`, `connection_id`,
  `principal_ref`) for every provider. The return URL's parameters are not
  signed, so confirm with this read before you store a connection. For a team
  inbox it returns the existing mailbox connection. See
  [Connect callback](email.md#connect-callback).
- Email: a same-key retry that uploaded the same file again (new
  `attachment_ref`, same bytes) or spells out the upload's own
  `content_type` now replays instead of answering
  `409 email.idempotency_conflict`.
- PHP SDK 1.17.0 and Laravel package 1.17.0: `Email::uploadAttachment()`,
  `uploadAttachmentFile()` and `connectResult()`, plus
  `Connections::result()` and `Calendar::connectResult()`. The Laravel
  package requires the SDK at `^1.17.0`.
- Email docs: connect callback and failure reasons, Google Testing mode
  (at most 100 invited test users), team inboxes under a mailbox id, a person
  leaving or switching account, replying to a customer's reply, the per-app
  quota (`429 rate_limit.quota_exceeded`, 3,000 a minute), connection
  webhooks, a Laravel queued job and the SDK version each feature needs.
- SDKs (unreleased, PHP and Laravel 1.17.0): `Connections::result()`,
  `Email::connectResult()` and `Calendar::connectResult()`; TypeScript and
  Python `Connections.result()`.

## 2026-11-28

- Email: team inboxes. When a second person connects a mailbox the tenant
  already has, the return URL now carries `connection_id` of the existing
  connection next to `reason=grant_already_exists`; use it for that person
  too. See [Send email from Gmail](email.md#send-email-from-gmail).

## 2026-11-27

- Email: attachments. Upload a file with `POST /v1/email/attachments`, then
  name it in `message.attachments` (inline images with `content_id`). Gmail
  takes messages up to 35 MB as sent (files up to about 25 MB). Capabilities
  add `inline_attachments`, `max_message_bytes` and `max_attachment_bytes`.
  See [Attachments](email.md#attachments).
- Email: the message body and attachments are now kept only until the send
  ends; the subject, addresses and file names stay for 90 days as before.
  `internet_message_id` can be `null` for a provider that assigns its own.
- PHP SDK 1.16.0 and Laravel package 1.16.0: `Email::connect()`,
  `disconnect()`, `waitFor()`, `isFinished()` and `decisionFor()`;
  `send()` uses `external_ref` as the idempotency key when you pass none.
  `Connections::disconnect()` reads the account id from the connection, so
  it works for every provider without passing it. See [Email API](email.md#email-api).
- Calendar: a create that was refused after an earlier try may have
  written the event (for example the write was switched off mid-retry) is
  now reported uncertain, so the next create reads the event back instead of
  risking a duplicate.
- Calendar and Meetings: a write refused locally because the connection was
  refreshing its sign-in, before anything was sent, now ends with nothing
  written (`calendar.provider_error` / `meetings.provider_error`) instead of
  an uncertain result. Send it again with a new key.
- Email: replies thread in the sender's own Gmail. A reply to a message you
  sent joins its thread with the full `References` chain; for a message you
  received, pass `reply.thread_id` and `reply.references`. Sent messages
  return `thread_id`. See [Replies](email.md#replies).
- Email: `message.from.name` sets the sender's display name.
- Email: up to 500 recipients per Gmail message (was 100); international
  domains are converted for you.
- Email: `GET /v1/email/providers` connections add `status`, `principal_ref`,
  `principal_label` and `capabilities`. A mailbox whose sign-in ended stays
  listed as `reconnect_required` instead of disappearing.
- Email: every error code is in one closed table with its SDK decision
  ([Errors](email.md#errors)). New: `email.provider_rate_limited`,
  `email.admin_blocked` (Workspace admin blocked the app),
  `email.not_admitted` (also `409` on a same-key retry of a message that was never queued), `email.admission_refused`, `email.provider_error`, `email.too_many_recipients`,
  and `403 email.provider_not_enabled` for an app not set up for the provider
  (was `503 email.provider_unavailable`). A revoked send permission now ends
  `email.insufficient_scopes` instead of `email.provider_refused`.
- Email: sends over Gmail's per-mailbox pace wait and are retried for a few
  minutes instead of failing at once. A Gmail daily-limit error message ends
  with "Retry after <time>." when Google said when.
- SDKs (unreleased): `decision()` knows every `email.*` code.

## 2026-11-26

- Calendar: an `event.update` with `conference: {"create": true}` of an event
  that already has a Google Meet link keeps that link (it used to replace it,
  leaving guests with a dead one). `conference: {"remove": true}` takes the
  link off.
- Calendar: an update that moves a timed event without `timezone` keeps the
  event's own time zone (it used to move to the calendar's default zone).
- Calendar: a start or end whose local time in `timezone` happens twice (the
  hour repeated when daylight saving ends) is refused with
  `400 request.validation_failed` before anything is written, and an invalid
  `date` (for example `2026-02-30`) or unknown `timezone` is refused at once
  instead of failing later.
- Calendar: event reads write `date_time` in the event's own time zone offset
  (same instant; compare instants, not strings). `fields_ignored` can now list
  `start`, `end` or `conference` when the provider did not apply them as
  sent. A deleted written event reads `status` `cancelled`.
- Calendar: providers report `conference_removable` and
  `silent_attendee_writes` in `capabilities`.
- Calendar: retrying a write with the same key now also replays when only the
  offset of the same instant or the case of a guest email differs.

## 2026-11-25

- Calendar: after a person's Google Calendar connection is disconnected,
  connecting the same `principal_ref` again may sign in with a different
  Google account. The same `connection_id` is kept and now uses the new
  account. It used to fail with `reason=principal_mismatch`, so a person could
  not switch accounts.

## 2026-11-24

- Connections: disconnecting a QuickBooks connection whose grant QuickBooks
  already rejected or that expired (`reconnect_required`) now completes
  with a plain `204`. It used to answer `503 oauth.disconnect_retryable` on
  every retry, because QuickBooks refuses to revoke a dead token.

## 2026-11-23

- Accounting: a QuickBooks prepayment refund now works in a multicurrency
  company. The refund cheque uses the active Accounts Receivable account in
  the payment's currency instead of refusing because a USD A/R account also
  exists (`prepayment.ar_account_unconfirmed` only when that currency has
  several or none).
- Accounting: Xero status sync now sends `accounting.document.status_changed`
  for a Xero invoice with no payments, such as an open invoice or one settled
  only by credit notes. It used to refuse these on every webhook and reconcile
  run, because Xero leaves the Payments list out of an unpaid invoice.

## 2026-11-22

- Meetings: `GET /v1/meetings/connections/{id}/meetings` lists a
  connection's meetings, newest first, filtered by `external_ref` or
  `status` (SDK `Meetings::list()`, `findByExternalRef()`).
- Meetings: `GET /v1/meetings/providers` adds `operations_enabled`, and a
  provider is `enabled` only once `meeting.create` is switched on.
- Meetings: a meeting keeps the `start` and `end` you sent as
  `scheduled_start` and `scheduled_end`, even on Google Meet, and
  `meeting.artifacts_ready` checks a meeting booked ahead after it is held
  (it used to stop 24 hours after the create). A recording Google lists after
  the answer became final now shows on a read (at most every 6 hours, for 7
  days; no further event).
- Meetings: an end takes priority over an update that has not been sent yet;
  that update fails `meetings.update_superseded`. A create or end that was
  never admitted frees the meeting after 2 minutes; retrying its key then
  answers `409 meetings.request_superseded`.
- Meetings: an ended meeting's `external_ref` answers
  `409 meetings.meeting_ended` on create; use a new `external_ref`. A
  same-key retry after the tenant reconnected another account answers
  `409 meetings.account_changed`.
- Meetings: a finished end has `end_result.link_restricted`, and operations
  list `warnings` (`link_still_open`, `access_not_applied`). A Google Meet
  space that no longer exists at Google ends the meeting.
- `GET /v1/connections/{id}` returns a meeting connection's
  `provider_account_id` (disconnect needs it).
- The SDKs' `decision()` knows the `meetings.*` codes. The OpenAPI error
  catalog lists them, the meetings 429s declare `Retry-After`, and the
  `title` / `external_ref` pattern no longer carries a JS flag.

## 2026-11-21

- `accounting.credit_memo.create` accepts a standalone credit memo: leave out
  `original_invoice`, and `original_erp_line_id` on every line, to give a
  customer credit with no money and no invoice behind it (a goodwill credit,
  or wallet credit). Lines name a mapped item and tax code; the amount must
  be positive and the currency CAD. QuickBooks writes a CreditMemo
  (`quickbooks.credit_memo.create_standalone`) and Xero an `ACCRECCREDIT`
  credit note (`xero.credit_note.create_standalone`), each verified by a
  read-back before the result is published. Both stay disabled until
  qualified and enabled for your app (`422 accounting.operation_disabled`);
  a credit memo with `original_invoice` is unchanged. New capability feature
  `credit_memo.standalone`.
- `accounting.credit_memo.apply` applies a standalone credit memo to any
  invoice of the same customer, in parts and across invoices, up to its
  credit. A credit memo created with `original_invoice` still applies only
  to that invoice.
- PHP SDK: new `QuickBooks::createStandaloneCreditMemo`; Laravel docs updated.
- A standalone credit memo QuickBooks applies to an invoice by itself (the
  "Automatically apply credits" setting, where your QuickBooks shows it) is
  allowed and reported: an `apply` QuickBooks already made to that invoice
  for that amount completes with no second write. While the credit is
  partly applied, every apply checks the invoice's payments not made
  through this API before it writes; when there are more than one apply
  checks, the apply is refused with `accounting.revision_conflict` and
  nothing is written; resending does not help while the invoice has those
  payments, so make that application in QuickBooks directly. New capability
  feature `credit_memo.auto_apply_credit`. The feature `credit_memo.standalone`
  follows the standalone operation's own enablement, not that of a credit
  memo with `original_invoice`.
- A standalone credit whose read-back does not match, or whose `erp_id` is
  already indexed to another document, now fails with
  `accounting.write_uncertain` (the credit exists in the provider) instead of
  `accounting.document_exists`. Two requests racing one `erp_id` across the
  two kinds of credit memo never both write.

## 2026-11-20

- Xero `accounting.prepayment.refund` is built: one refund payment against
  the prepayment's overpayment, from the mapped `refund_account`. It stays
  disabled until qualified and enabled for your app. The result's
  `provider_id` is the refund's PaymentID, and `remaining`, `applications`
  and `refunds` are the prepayment's after it. It is verified against what
  was sent: the amount, the date, the account and the overpayment. A refund
  is never re-sent; one whose outcome is unknown is held for manual
  reconciliation. A first send Xero refuses with HTTP 401 or 403 fails like
  a create, apply or unapply (`xero.authorisation_refused`). `accounting.prepayment.void` stays
  unsupported on Xero (`alternative` `accounting.prepayment.refund`).
- `accounting.prepayment.apply` and `accounting.prepayment.refund` (QuickBooks
  and Xero) and QuickBooks `accounting.prepayment.void` now fail
  `accounting.document_unlinked`, before anything is written, when the
  prepayment's provider credit is no longer bound to the prepayment the
  request names (for example after it was bound to another prepayment); a
  request accepted before such a re-bind is cancelled unsent (reason
  `mapping_changed`), as an apply already was. A prepayment's credit cannot
  be re-bound once it has a refund or void recorded (`has_applications`), or
  while one is queued or running (`pending_change`). One QuickBooks side effect: an application
  id first sent before this release and sent again under a new
  `idempotency_key` is now refused as a conflict, with nothing written,
  instead of returning its stored result; resend it with its original
  `idempotency_key`.
- Prepayment records: bind a customer credit entered in QuickBooks or Xero by
  hand (an opening balance) to an ERP prepayment id, so
  `accounting.prepayment.apply`, `unapply`, `refund` and (QuickBooks) `void`
  work on it as on a credit `accounting.prepayment.create` wrote.
  `GET …/records/prepayment?customer=…` lists the customer's open credits
  (QuickBooks payments with an unapplied amount, Xero overpayments with
  remaining credit) with `open_amount` and `bound_erp_id`;
  `POST …/records/prepayment/match` suggests credits by amount; and
  `POST …/records/prepayment/bind` binds one after reading it from the
  provider (same customer, CAD, open credit, not held by another ERP id).
  Only QuickBooks unapplied payments and Xero overpayments are found; Xero
  prepayments (they can carry tax) and QuickBooks credit memos are not.
  Bind refusals gain the reasons `customer_mismatch`, `no_open_credit`,
  `has_applications`, `create_failed` and `currency_unknown`;
  `unusable_reason` gains `pending_change` (a payment or prepayment write may
  hold the credit and is not settled) and `currency_unknown`. `accounting.prepayment.create` of a bound erp_id is refused
  with 409 `accounting.document_exists`. An apply whose ERP prepayment was
  re-bound after it was accepted is refused with 409
  `accounting.document_unlinked` (`reason` `mapping_changed`), including a
  replay of its failed job through `POST /v1/sync-jobs/{id}/replay` or the
  developer portal: nothing is sent; resend under a new `idempotency_key`. The PHP SDK's `listRecords` gains `$customer`, and
  `startBindJob` and `bindJobResults` refuse `prepayment` before sending.
  See [Opening balances](accounting-operations.md#opening-balances-credits-entered-in-the-provider).
- New opt-in webhook event `meeting.artifacts_ready`: a meeting's recording
  and transcript links, at most twice per meeting (stage `available` when a
  file is first ready, stage `final` when the answer stops changing). The
  runtime checks meetings in the background for 24 hours, so you no longer
  need to poll the artifacts read. List the event on your webhook to get it.
  PHP SDK: `WebhookEvent::$meeting`; Laravel: `MeetingArtifactsReady`.
- Xero connections now ask for the `accounting.banktransactions` scope, which
  a Xero prepayment (a bank transaction) needs. A Xero connection consented
  before this does not hold it: `accounting.prepayment.create` on it is
  refused `409 accounting.reconnect_required` (new code; `missing_scopes`
  names the scope, `provider_detail` is `xero.scope_missing`) before anything
  is sent, and `GET .../capabilities` shows it unavailable with the new
  `reason` `reconnect_required`. Reconnect Xero, then resend the same
  request. Nothing else needs a reconnect. The PHP SDK and Laravel package
  decide `fix_setup` for the new code.
- A Xero prepayment create, apply or unapply that Xero refuses with HTTP 401
  or 403 on its first send now ends as a failed job
  (`accounting.provider_refused`, `provider_detail`
  `xero.authorisation_refused`): nothing was written. Before, it was held as
  an uncertain write. Send it again under a new id after fixing the
  connection.

## 2026-11-19

- Xero `accounting.prepayment.create`, `.apply` and `.unapply` are built (an
  overpayment into the mapped `deposit_account`, its allocation to an
  invoice, and the allocation's delete). They stay disabled until qualified
  and enabled for your app. A Xero application result carries
  `application.date` (the date Xero stored; by default the later of the
  invoice and prepayment dates), and its `provider_id` is Xero's
  AllocationID. `GET .../documents/prepayment/{erp_id}` refreshes a
  prepayment from QuickBooks or Xero. `accounting.prepayment.refund` and
  `.void` are still not offered.

- QuickBooks `accounting.prepayment.refund` and `.void` are built (return a
  prepayment's remaining credit as a cheque, or void a prepayment that holds
  no application or refund). They stay disabled until qualified and enabled
  for your app. A refund result has `document_type` `refund` with
  `prepayment`, `remaining`, `applications` and the new `refunds`; a void
  result has `document_type` `prepayment` and `status` `voided`. A refund
  whose cheque was written but not linked ends `accounting.refund_incomplete`
  (resume it with the same `erp_id` and a new key); a void of a prepayment
  with any linked line answers `accounting.unsupported_change`.
  `accounting.refund.create` on a prepayment answers
  `accounting.unsupported_change`: use `accounting.prepayment.refund`.
  A QuickBooks refund `erp_id` cannot contain `#link#` (its link attempts
  are recorded as `<erp_id>#link#<n>`): one that does is refused
  `accounting.invalid_input` with no job.
  A QuickBooks `accounting.prepayment.create` replayed after its prepayment
  was voided reports `status` `voided` and the `total_amount` QuickBooks
  shows (`0.00`), not the amount sent. A prepayment create result (QuickBooks
  and Xero) now lists `refunds` when the prepayment holds any, as a create
  replayed after a refund does; before, `remaining` dropped with no refund
  to explain it.

- QuickBooks `accounting.prepayment.apply` now refuses an amount above the
  invoice's open balance, or above the prepayment's remaining credit, with
  `accounting.amount_exceeded` before anything is sent to QuickBooks. Before,
  QuickBooks accepted an amount above the invoice's balance, applied only the
  balance, and the prepayment then answered
  `accounting.operation_in_progress` to every later apply or unapply until it
  was reconciled. Send a smaller amount under a new application id.

- QuickBooks `accounting.prepayment.apply` and `.unapply` are built (apply a
  prepayment's credit to an invoice, or take an application back). They stay
  disabled until qualified and enabled for your app. Results gain
  `document_type` `prepayment_application`, `application` and `prepayment`.
  Capabilities gain the feature `prepayment.auto_apply_credit`: keep the
  QuickBooks "Automatically apply credits" setting off if you run a wallet. An
  `unapply_id` may be any id of 1-255 characters. While another apply or
  unapply of the same prepayment is still in progress or being reconciled,
  a new one answers `accounting.operation_in_progress`.

- QuickBooks `accounting.prepayment.create` is built (a payment with no
  invoice: unapplied customer credit). It stays disabled until qualified and
  enabled for your app. Results gain `document_type` `prepayment`,
  `remaining` and `applications`.

- New operations in the contract and SDKs (PHP `createPrepayment`,
  `applyPrepayment`, `unapplyPrepayment`, `refundPrepayment`,
  `voidPrepayment`): `accounting.prepayment.create`, `.apply`, `.unapply`,
  `.refund` and `.void` for retainers and wallet top-ups
  ([Retainers and wallets](accounting-operations.md#retainers-and-wallets)).
  Not offered yet: each answers `422 accounting.capability_unsupported`
  (`reason` `not_offered_yet`) until its provider writes ship.

- Fix: `invoice.reference` on `accounting.invoice.create` and
  `accounting.invoice.update` is now cleaned instead of refused. Line breaks
  and tabs become one space, other control characters are removed, and
  surrounding spaces are trimmed; `""` or only spaces on a create means no
  reference. Before, a reference with a trailing space or a line break was
  refused `400 request.validation_failed` on `body.payload.invoice.reference`
  and nothing was written. Resend those invoices as they are.
- Fix: a connection reconnected to another QuickBooks company can now link
  records whose QuickBooks ids the old company already used. Before, such an
  invoice, payment or refund was written to QuickBooks and then dead-lettered with `provider_detail`
  `recipe.external_id_map_not_linked`. Links, lookups and status updates are
  kept per company; records of the old company are never matched to the new one.
- A job that dead-letters with `recipe.external_id_map_not_linked` now reports
  `accounting.write_uncertain` (was `accounting.provider_refused`) with a
  plain `message`. Do not resend it; support reconciles it.
- `POST /v1/accounting/operations` accepts an optional `erp_created_at` on
  creates (invoice, payment, refund, credit memo, credit memo apply): when the
  ERP created the document, RFC 3339 with the tenant's offset. The
  [sync start date](accounting-operations.md#sync-start-date) is then
  compared with it instead of the document date, so a document created after
  connecting but dated earlier is no longer refused with
  `accounting.before_sync_start`. The refusal carries `compared`.
- Updates, voids and deletes of linked invoices and payments are no longer
  checked against the sync start date (the closing date still applies).
- Docs: [Reliable delivery: the outbox pattern](accounting-operations.md#reliable-delivery-the-outbox-pattern).
- SDKs: PHP/Laravel `erpCreatedAt` (`?DateTimeInterface`) on `buildRequest`,
  `execute` and the create helpers, and `OutboxDecision`; TypeScript
  `erpCreatedAt` and `outboxDecisionFor`; Python `erp_created_at` and
  `outbox_decision_for`.

## 2026-11-18

- New `GET /v1/accounting/connections/{id}/capabilities`
  ([Capabilities](accounting-operations.md#capabilities)): for this
  tenant's connection now, every neutral operation with `available`, `reason`,
  `alternative`, `performed_as` and `side_effects`, and provider-neutral
  feature flags (`invoice.reference`, `invoice.update_lines`,
  `invoice.update_amounts_when_paid`, `invoice.lower_below_paid`, ...). Show
  or hide actions from it instead of the provider name.
- `accounting.capability_unsupported` and `accounting.operation_disabled`
  refusals carry `reason` (and `alternative` on the synchronous refusal), and
  a failed operation's `error.reason`.
- A completed operation's `result` carries `side_effects`
  (`excess_left_unapplied`, `credit_note_created`), `[]` when none.
- PHP SDK: `Accounting::capabilities()` and `Accounting::supports()`.

## 2026-11-17

- Docs: a new [Reversing payments and invoices](accounting-operations.md#reversing-payments-and-invoices)
  section shows, for `accounting.payment.void`, `.delete` and `.update` and
  `accounting.invoice.delete`, what QuickBooks and Xero each allow and which
  error code each provider refusal returns (deposited, reconciled or batch
  payment, closed period, a payment named by a refund), how a second reversal
  of a reversed payment is answered, and that lowering a payment amount
  lowers its invoice application with it. The error text for `accounting.unsupported_change`,
  `accounting.capability_unsupported`, `accounting.period_closed`,
  `accounting.document_exists`, `accounting.operation_in_progress` and
  `accounting.invoice_has_payment` covers these cases. No behaviour change.
  The four operations are seeded disabled and become available for an app
  only once qualified and enabled.
- PHP SDK and Laravel package 1.9.0 carry `Accounting::voidPayment()`,
  `deletePayment()`, `updatePayment()` and `deleteInvoice()`.
- New operation `accounting.invoice.delete` (QuickBooks only, seeded
  disabled): deletes an invoice written through this API. A payment applied
  to it stays, unapplied, and gets an `accounting.document.status_changed`
  event. A deleted invoice's `erp_id` is never reused: a create under it is
  `409 accounting.document_exists`. Xero answers
  `422 accounting.capability_unsupported` (void instead). PHP SDK
  `deleteInvoice()`.
- QuickBooks invoice void no longer refuses an invoice with a payment
  applied: QuickBooks voids it and leaves the payment unapplied, with a
  status event. `accounting.invoice_has_payment` is now a Xero answer only.
- A QuickBooks payment void, delete or update of a payment in a bank deposit
  is `accounting.unsupported_change`, with a message to remove it from the
  deposit in QuickBooks first. A QuickBooks closed-period refusal of a
  payment reversal, invoice void or invoice delete is
  `accounting.period_closed`.
- A QuickBooks invoice void or delete that QuickBooks refused finishes its
  `void_id` or `delete_id`: a retry of it is `accounting.provider_refused`,
  and a new id for the same invoice is accepted. While a void or delete of an
  invoice is in flight, another one is `accounting.operation_in_progress`;
  after one succeeded, `accounting.unsupported_change`.
- A QuickBooks payment update whose amount change was accepted before
  `CustomerRef` was sent with it is refused before sending as
  `accounting.revision_conflict`: send a new `change_id`.
- A QuickBooks payment update that QuickBooks still refuses against the
  payment's charges (fault 6000) fails with `accounting.unsupported_change`
  and changes nothing. A lowered amount lowers the invoice application with
  it in the same write, so this is not expected.

## 2026-11-16

- New `GET /v1/accounting/connections/{id}/documents/invoice/{erp_id}/online-link`:
  the customer's online view-and-pay link of an invoice the runtime wrote
  (QuickBooks `InvoiceLink`, Xero `OnlineInvoiceUrl`), or `url: null` when
  the provider has none. PHP SDK `onlineLink()`.
- New `GET /v1/accounting/connections/{id}/documents/{invoice|credit_memo}/{erp_id}/pdf`:
  the provider's PDF of an invoice or credit memo the runtime wrote
  (`application/pdf`, at most 4 MiB). PHP SDK `pdf()`.
- New error `accounting.document_deleted` (410): the online-link or PDF read
  found the document deleted in the provider. SDK `decision()`: `do_not_sync`.

## 2026-11-13

- New error `accounting.invoice_has_payment` (409): a void of an invoice with
  a payment or credit applied. QuickBooks used to answer it as
  `accounting.revision_conflict`; Xero as `accounting.unsupported_change`.
  SDK `decision()`: `review_and_resubmit`.
- `GET /v1/accounting/operations/{job_id}`: a failed job's `error` now has
  `message`, a readable reason. For a QuickBooks refusal it includes
  QuickBooks' Fault message, detail and error number.
- `GET /v1/sync-jobs` takes `completed_since` (epoch ms) to list jobs that
  finished since a time, for catching up after missed webhooks.
- A QuickBooks customer or item write that QuickBooks refused with a
  validation error (HTTP 400) no longer blocks that ERP id: a corrected
  resend under a new key is accepted instead of
  `accounting.operation_in_progress`. A QuickBooks `master.command_conflict`
  now maps to `accounting.revision_conflict` instead of
  `accounting.provider_refused`.

## 2026-11-11

- **Bulk onboarding for large customer and item lists** (QuickBooks and
  Xero). New
  `POST /v1/accounting/connections/{id}/records/{entity}/snapshots` and
  `GET …/snapshots/latest` read every provider customer or item once in a
  background job. `POST …/records/{entity}/bind-jobs` binds up to 5,000 pairs
  in a background job, and `GET …/bind-jobs/{job_id}/results` pages its
  per-row results. `POST …/records/{entity}/match` takes `source` (`auto`,
  `snapshot` or `live`; up to 1,000 records against a ready snapshot, 100
  live), and the records list takes `source` and `q` (exact email or name
  prefix). Both are off until they are enabled for your app. See
  [ERP screens](accounting-erp-screens.md#large-customer-and-item-lists).
- New errors `accounting.snapshot_unsupported`,
  `accounting.snapshot_refresh_too_soon`, `accounting.snapshot_capacity`,
  `accounting.snapshot_not_enabled`, `accounting.snapshot_refused`,
  `accounting.snapshot_conflict`, `accounting.snapshot_not_found`,
  `accounting.snapshot_not_ready`, `accounting.bind_job_unsupported`,
  `accounting.bind_job_too_large`, `accounting.bind_job_in_progress`,
  `accounting.bind_job_not_enabled`, `accounting.bind_job_refused`,
  `accounting.bind_job_not_found` and `accounting.match_too_many`. A failed
  job reports `accounting.snapshot_budget_exhausted`,
  `accounting.bind_job_budget_exhausted` or
  `accounting.bind_job_connection_changed`.
- PHP SDK 1.6.0 adds `Accounting::startSnapshot()`, `latestSnapshot()`,
  `startBindJob()` and `bindJobResults()`, and the `source`/`q` arguments of
  `matchRecords()` and `listRecords()`. Laravel package 1.6.0 documents them;
  it needs SDK 1.6.0 for these methods.
- **Mapping conflicts name the bound record (QuickBooks).** On a QuickBooks
  connection, an `accounting.mapping_conflict` refusal because the ERP id is already bound to
  a different record carries that record as `bound_provider_ref` (bind rows
  and the mapping `PUT`). After a reconnect to a different QuickBooks
  company, a binding made before the reconnect no longer blocks binding the
  ERP id again. PHP SDK and Laravel package 1.5.1 document this; any SDK
  version returns the field.
- **Revoked access is noticed sooner.** When the provider answers `401` to a
  call, the runtime refreshes the connection's token once. If the customer
  revoked access in the provider, the connection moves to
  `reconnect_required` (and `connection.reconnect_required` is sent) after
  that call instead of up to an hour later. The `401` you receive is
  unchanged and the call is not retried.

## 2026-11-10

- **Docs.** The OpenAPI `info.description`, some error-catalog wording and the
  test-vector file comments now describe only the public API. No path, schema,
  error code or vector value changed.

## 2026-11-09

- **Connection webhooks.** New opt-in events `connection.connected`,
  `connection.reconnect_required` and `connection.disconnected`
  (`data.connection` with `id`, `provider_key`, `status`, `previous_status`
  and `reason`). A webhook with no event filter does not receive them. See
  [Webhooks](webhooks.md#connection). PHP SDK 1.5.0 parses them and adds
  `Connections::reconnect()`; Laravel package 1.5.0 fires
  `ConnectionStatusChanged` and `ConnectionReconnectRequired`.
- **Test events.** App owners can send a `webhook.test` delivery to one
  webhook from the Console. It cannot be subscribed to. Laravel 1.5.0 fires
  `WebhookTestReceived`.
- **Webhooks in OpenAPI.** The spec now has a `webhooks` section with every
  event's headers and body schema, and
  [webhook signing vectors](https://api.integrationengine.ca/console/developer-docs/outbound-webhook-signing.json) are published.
- **Xero connect.** `POST /v1/connections/connect-session` accepts
  `provider_key: "xero"`. New refusals `400 connect.scopes_not_permitted` and
  `503 connect.provider_not_configured`. PHP SDK 1.4.0 takes the provider as an
  optional fourth argument to `Connections::start()`.
- **Servers.** The spec lists `https://staging.integrationengine.ca` as the
  Sandbox and `https://api.integrationengine.ca` as Production.
- **Redeliver a failed delivery.** An app owner can send a `dead_lettered`
  webhook delivery again from the Console, at most 5 times per delivery. The
  body, `delivery_id` and `event_id` are unchanged; the signature is fresh
  and `X-IR-Attempt` restarts at 1. See
  [Webhooks](webhooks.md#redeliver-a-failed-delivery).

## 2026-11-08

- **Xero disconnect.** `POST /v1/connections/{id}/disconnect` accepts
  `provider_key: "xero"`. A `204` can carry
  `X-IR-Provider-Cleanup: customer_action_required`. New
  `409 connection.recovery_pending` when writes on the connection are still
  being settled.

## 2026-11-03 to 2026-10-30

- **Xero accounting writes.** Customer and item upsert, invoice create, update
  and void, payment, credit memo create and apply, and refund are available
  for Xero through `POST /v1/accounting/operations`. Each ships disabled until
  it is released for your app. New neutral errors
  `accounting.write_uncertain` and `accounting.refund_incomplete`.
- A customer or item whose name the provider already has is refused
  `accounting.document_exists` with `candidate_provider_id`.

## 2026-10-29

- **One accounting provider per customer.** Connecting a second, different
  accounting provider returns `409 accounting.connection_exists`.
- **Duplicate invoice numbers** are refused at submit with
  `409 accounting.document_exists`.
- **Mapping dropdowns.** New
  `GET /v1/accounting/connections/{id}/reference-data/{kind}/options`
  (PHP SDK 1.3.1 `Accounting::referenceOptions()`).

## 2026-10-28

- **Neutral accounting writes completed.** `POST /v1/accounting/operations`
  admits invoice update and void, payment, refund, credit memo create and
  credit memo apply.
- **Document refresh and link.** New
  `GET /v1/accounting/connections/{id}/documents/{document_type}/{erp_id}` and
  `PUT …/documents/invoice/{erp_id}/link`.
- **Neutral status webhook.** New opt-in `accounting.document.status_changed`.

## 2026-10-27

- **Provider-neutral accounting API.** New `GET /v1/accounting/providers`,
  mappings, reference data, connection settings, record list/match/bind, and
  `POST /v1/accounting/operations` with
  `GET /v1/accounting/operations/{job_id}`. PHP SDK 1.3.0 adds `Accounting`;
  `QuickBooks` is deprecated. See [Accounting operations](accounting-operations.md#accounting-operations-reference).
- **Invoice create v6** adds duplicate-number and closing-date checks.

## 2026-10-26

- **Financial writes for new customers.** Once an operation is released for
  your app, a new customer needs no per-customer test or Arm step. A
  per-customer Kill or Disarm still refuses with
  `403 tenant_operation_not_enabled`.

## 2026-10-20

- Intuit **sandbox** companies with CAD home currency and sales tax on qualify
  even with multicurrency on. Production companies must still be
  single-currency CAD.

## 2026-10-13

- Invoice create refuses a line declared taxable when no approved tax line has
  a positive rate (`400 financial_write_tax_payload_invalid`).

## 2026-10-12

- **Customer registration.** New `POST /v1/tenants` and
  `GET /v1/tenants/by-external-id/{external_tenant_id}`.

## 2026-10-06 to 2026-10-02

- **QuickBooks Invoice update** (`erp.quickbooks.invoice.updated` v1) and
  **Payment** (`erp.quickbooks.payment.created` v2) recipes.
- **Transaction status.** New
  `GET /v1/connections/{id}/quickbooks/status/{entity_type}/{external_id}` and
  the `quickbooks.transaction.status_changed` webhook.
- **Master data.** New QuickBooks Customer, Item, TaxCode and TaxRate lookups
  and ERP mapping routes.
- **Recovery view.** New `GET` and `POST /v1/connections/{id}/quickbooks/recovery`.

## 2026-09-29

- **Usage.** New `GET /v1/usage`.

## 2026-09-19 to 2026-09-18

- **Job results.** `GET /v1/sync-jobs/{id}` adds `result_status` and `result`.
- **Connection reads.** New `GET /v1/connections` and
  `GET /v1/connections/{id}`.
- New admission refusals `400 operation_admission_mismatch` and
  `403 operation_app_not_permitted`.

## 2026-09-12 to 2026-09-10

- The spec declares all five HMAC headers on every signed operation.
- Invoice create refuses a company whose home currency is not CAD or that has
  multicurrency on (`financial_write_currency_unsupported`).
- **Disconnect.** New `POST /v1/connections/{id}/disconnect`.
- Invoice create requires recipe version 3 or later (version 4 or later since
  the approved-totals contract); Invoices carry no runtime marker.

## 2026-09-08 to 2026-09-01

- `POST /v1/operations/execute` accepts an optional `interactive` flag for
  Invoice create.
- New `409 invoice_identity_unavailable`, `409 recipe_version_retired`,
  `409 idempotency_key_conflict` and `403 operation_not_attestable`.

## 2026-08-24 to 2026-08-05

- New `403 tenant_operation_not_enabled`, `503 tenant_enablement_unavailable`
  and `403 authz.ip_not_allowed`.
- **Breaking (pre-release).** Every validation `400`, unrouted `404` and
  unhandled `500` is `application/problem+json`, with `code`, `request_id` and
  `correlation_id`. Validation failures carry an `errors` array.
- `polling_url` includes `tenant_id` and can be followed verbatim.
- Signed `/v1` routes can answer `429` (`rate_limit.shield_shed` or
  `rate_limit.quota_exceeded`) with `Retry-After`.

## Coming next (not in production yet)

- `PUT /v1/tenants/name` refuses a name with no visible character, such as only
  a zero-width space, with `400`. Today such a name is stored.
- [Webhooks](webhooks.md#add-a-webhook): `429 developer.webhook_rate_limited`, at
  most 10 new webhooks per developer per hour, has `Retry-After` and says in how
  many minutes you can add one. Developer MCP: `explain_error` knows the code.
- `POST /v1/sync-jobs/{id}/replay` of a completed calendar, meeting, email,
  shipping, telephony or Xero refund job says that the job completed and there is
  nothing to send again. Today the title can say to send it again. The status and
  the code are the same.
- [Context API](context.md): when more than 10 customers match a lookup, those
  that match the most of what you sent come first. The list was cut in order of
  id, so the best match could be missing.
- [Meetings API](meetings.md#errors) (Google Meet): `error.message` of a refused
  create or update has Google's own error word, and says when a personal account
  does not allow `restricted`.
- PHP SDK and Laravel package 1.23.0: `renameTenant()` for `PUT /v1/tenants/name`,
  `uploadAttachmentFile()` sends a CSV file as `text/csv`, and the Google Calendar
  example uses the current Calendar API.
- SDKs: `registerOrResolveTenant()` returns the same tenant after a customer is
  renamed, with the stored name and `metadata_matches` false. PHP up to 1.22.0
  throws `sdk.tenant_metadata_conflict`, so a renamed customer cannot connect
  if you call it on every connect; use your stored `tenant_id` instead. The
  name check was never a security boundary: only the external id decides which
  customer it is. The old refusal stays available as an option.
- [Telephony API](telephony.md): a write that the PBX refuses because of what you
  sent, such as a number that is taken, says to fix the cause first. Today it says
  to send it again with a new key, which is refused again.
- [Telephony API](telephony.md#pbx-differences) (PBXware): `field_rules` also names
  the rules for extension e-mail and voicemail PIN, queue name, number and agents,
  and the IVR greeting. On both PBXs it names the ring group strategies the PBX
  takes.
- [Telephony API](telephony.md#calls-records-and-times) (FusionPBX): `to_number` of
  a call that a PBX script took is `null`. Today it reads `lua`.
- TypeScript and Python SDKs, next release: one set of job end states and
  one answer to "send it again?" for every API's jobs. They gain
  `Calendar` and `Meetings`. The new `telephony.*` and calendar decisions and
  `accounting.write_not_applied` are in their tables, and `SyncJob::recovery()`
  reads a failed job's `recovery`.
- [Accounting API](accounting-operations.md#accounting-operations-reference) (QuickBooks):
  - A void, delete, refund or credit memo of an invoice whose earlier update is not
    settled is `accounting.operation_in_progress`, and `message` names that update.
    Today it is `accounting.amount_exceeded`.
  - When an invoice update is saved with other details than were sent, `message`
    also says when it is the private note or the due date.
- [Accounting API](accounting-operations.md#accounting-operations-reference): the result of an invoice create or
  update, a credit memo and a refund, and the invoice document read, have `number`:
  the document number as QuickBooks or Xero stored it.
- [Prepayments](accounting-operations.md#accounting-operations-reference) (QuickBooks and Xero): an application
  id that is still applied, sent again with another amount, invoice or
  prepayment, fails with `accounting.document_exists` and a `message`. Today it
  is `accounting.provider_refused` without one. While the earlier apply is not
  settled, it is `accounting.operation_in_progress`.
- [Accounting API](accounting-operations.md#accounting-operations-reference) (Xero): a refund that is in Xero as
  sent, and that we can read back, ends `completed`, also when our service lost
  the last answer. Today it can end `accounting.write_uncertain`.
- Known limit, [Accounting API](accounting-operations.md#accounting-operations-reference) (QuickBooks): an
  invoice sent earlier with spaces around a line description cannot be refunded,
  credited or updated through the API (`accounting.document_unlinked`). A payment
  on it and its void work. Make the change in QuickBooks, or void the invoice and
  send it again under a new `erp_id` and a new number.
- [Activity log](accounting-erp-screens.md#erp-screens-for-accounting): an invoice in
  QuickBooks that does not match an update says so, with its `provider_id`.
- [Email API](email.md#send-email-from-outlook): people on Microsoft 365
  connect their Outlook mailbox (`provider_key` `microsoft-mail`) and send
  with the same code as Gmail, with messages up to 35 MB. `GET /v1/email/providers` gains
  `admin_consent_url`, the page where a customer's administrator approves the
  app; a connect can fail with `reason` `admin_consent_required`; finished
  sends can end `email.send_as_denied` or `email.mailbox_unavailable`.
- [Email API](email.md#read-a-mailbox), Outlook connections: list the
  messages of a mailbox, read one with its body, and download its attachments.
  `operations_enabled` in `GET /v1/email/providers` can list `message.read`;
  `enabled` still means sending is on. New error codes
  `email.reading_unsupported` and `email.attachment_not_downloadable`. The
  PHP, TypeScript and Python SDKs get `messages()`, `message()` and `downloadAttachment()` (Python
  `download_attachment()`).
- [Email API](email.md#new-mail), Outlook connections: five opt-in webhooks,
  `email.message.received`, `email.message.updated`, `email.message.removed`,
  `email.sync.reset` and `email.sync.lost`, say what changes in the Inbox. Each
  connection in `GET /v1/email/providers` gains `sync` (`state`, `push`,
  `last_synced_at`). The SDKs get the event constants, and Laravel the
  `EmailMessageChanged` and `EmailSyncInterrupted` events. A webhook added with
  `email_summary` also gets a [summary](webhooks.md#message-summary) of each
  new message (sender, subject, first characters of the text), read when the
  event is sent and not kept.
- [Email API](email.md#mark-messages-read-or-unread), Outlook connections:
  mark up to 20 messages read or unread in one request. `capabilities` and
  `granted_capabilities` gain `mark_read`; `operations_enabled` can list
  `message.update`. SDK method `markRead()` (Python `mark_read()`).
- [Meetings API](meetings.md#help-text-for-your-customers): a Microsoft Teams
  connect that needs an administrator's approval ends with `reason`
  `admin_consent_required` instead of `access_denied` or `provider_error`.
- SDKs: the TypeScript and Python SDKs (merged, not yet published) gained the
  same `waiting` outbox state, `outboxNextAttemptAt()` (Python
  `outbox_next_attempt_at()`), `retryable()` / `resendWhen()` (Python
  `resend_when()`) and `waitingWrites()` (Python `waiting_writes()`) as PHP
  1.18.0.
- SDKs: the TypeScript and Python SDKs 0.2.0 (merged, not yet published) have an `Email`
  client like the PHP one: `connect()` with `principal_ref` and an optional
  label, the signed connect outcome, `disconnect()`, `providers()`, `send()`,
  polling with `waitFor()` (Python `wait_for()`), `sent()`, attachment uploads
  and `decisionFor()`. `Connections.start()` in both SDKs accepts
  `google-mail` and `google-calendar` with `principal_ref`. See
  [SDK versions](email.md#sdk-versions).
- [Shipping API](shipping.md#shipping-api), UPS first: prices, labels, voids and tracking
  on your customer's own carrier account, with the same code for every carrier.
  A label is bought at most once per `idempotency_key`, and a lost answer is
  never sent again. Eight opt-in `shipping.*` webhooks. The PHP SDK and
  Laravel package 1.22.0 have a `Shipping` client, and the next TypeScript and
  Python SDKs get one;
  Laravel also has the events `ShippingShipmentChanged` and
  `ShippingTrackingUpdated`. The developer MCP gets `list_shipping_operations`,
  `get_shipping_operation_example` and `validate_shipping_request`. It opens
  app by app: ask support first.
- Shipping API groundwork: connections that use the customer's own carrier
  API credentials instead of OAuth (`POST /v1/connections/credentials`). The
  credentials are checked with the carrier, stored encrypted and never
  returned. No carrier takes credentials yet; Canpar and Purolator come with
  the Shipping API.
- Shipping API groundwork: a hosted form where the customer types their own
  carrier credentials (`POST /v1/connections/credentials/connect-session`
  returns a single-use link; the connect-session read gives the outcome), and
  a "Connect with credentials" link in the developer portal.
- Shipping API groundwork: a customer can hold several credentials
  connections for one carrier (for example one per warehouse or shipper
  account). Each new connect, and each hosted form link, makes a new
  connection; send `connection_id` to replace one connection's credentials.
- SDKs: the TypeScript and Python SDKs (merged, not yet published) gained the
  `access` option on `Connections.start()`, `Telephony` clients with
  `packages()` and the `trunks` and `greetings` lists, and the
  `connection.health_changed` constants.
- [Context API](context.md#context-api): the TypeScript and Python SDKs (merged, not yet
  published) get a `Context` client.
