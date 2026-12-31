# Webhooks

The runtime can send your backend a signed HTTPS `POST` when something you care
about happens: a sync job finishes, an accounting document changes at the
provider, or a customer's connection needs a reconnect. This page is the receiver contract: which events exist, what each
body contains, which headers arrive, how to verify the signature, and how
retries and duplicates behave.

> **Webhooks are faster; polling is the source of truth.** Delivery is
> at-least-once, can arrive out of order, and in rare failure cases an event is
> never sent. Keep `GET /v1/sync-jobs/{id}` (or the document status read) as
> the authority, and use webhooks to learn sooner.

Machine-readable versions of everything below:

- the `webhooks` section of the public OpenAPI spec ([openapi.json](https://api.integrationengine.ca/v1/openapi.json),
  shown under **Webhooks** in the [API reference](https://api.integrationengine.ca/console/developer-docs/reference.html)), with one
  entry per event type and a JSON Schema for each body;
- [outbound-webhook-signing.json](https://api.integrationengine.ca/console/developer-docs/outbound-webhook-signing.json): real
  deliveries signed with a fake key, for testing your verifier.

## Add a webhook

Owners add webhooks on the app page in the Console (**Webhooks**):

- **Name**: the endpoint key, 1 to 64 characters from `A-Z a-z 0-9 . _ -`,
  unique in the app. Every delivery carries it as `X-IR-Key-Id`, so a receiver
  with several webhooks can pick the right secret.
- **URL**: `https://`, a public DNS name (not an IP address), no port, no
  user name or password, no `#fragment`, at most 2048 characters. Names on the
  runtime's own domain, `*.workers.dev` and `*.pages.dev` are refused, and so
  are single-label and private names such as `localhost` or `*.internal`. The
  URL is checked again before every delivery. Do not put a token in the query
  string: the URL is not a secret.
- **Events**: tick one or more event types. The Console always registers the
  list you ticked; it cannot register a webhook with no filter, and **Add** stays
  disabled until at least one event is ticked. Ticked by default:
  `sync_job.completed`, `sync_job.dead_lettered`, `sync_job.resolved` and
  `accounting.document.status_changed`. Offered but not ticked:
  - [`quickbooks.transaction.status_changed`](#quickbookstransactionstatus_changed);
  - the [connection events](#connection) `connection.connected`,
    `connection.reconnect_required` and `connection.disconnected`, and
    [`connection.health_changed`](#connectionhealth_changed);
  - [`meeting.artifacts_ready`](#meetingartifacts_ready) and
    [`accounting.mapping.ready`](#accountingmappingready);
  - [`context.index.ready`](#contextindexready),
    [`context.record.changed`](#contextrecordchanged) and
    [`context.record.created`](#contextrecordcreated);
  - the [`shipping.*` events](#shipping) (not sent yet) and the five
    [`email.*` events](#email).

  The reserved `sync_job.failed` is not offered.

A webhook with **no filter** (every event type except the explicit-only ones,
below) is never created by the Console's form. It exists only when it was
registered without an event list through the Console's API, carried over by an
import from the Sandbox, or set up by the runtime team. The Console shows its events as "All events except
accounting.document.status_changed, connection.connected,
connection.reconnect_required, connection.disconnected, meeting.artifacts_ready,
accounting.mapping.ready, connection.health_changed, context.index.ready, context.record.changed, context.record.created,
shipping.shipment.created, shipping.shipment.failed, shipping.shipment.uncertain,
shipping.shipment.voided, shipping.shipment.void_uncertain, shipping.shipment.void_failed,
shipping.shipment.duplicate_found, shipping.tracking.updated,
email.message.received, email.message.updated, email.message.removed, email.sync.reset, email.sync.lost".

An app can have up to 5 webhooks that are active or paused. One developer can
add at most 10 webhooks per hour, counted over all their apps and with revoked
ones, and rotate the same webhook's secret once a minute. Over that, the answer
is `429 developer.webhook_rate_limited` with `Retry-After`; for a new webhook
`detail` also says in how many minutes you can add one. The page shows the signing **secret** once, in
the `.env` block (`INTEGRATION_RUNTIME_WEBHOOK_SECRET`). It is 32 random bytes
encoded as base64url without padding (43 characters). Store it server-side. It
cannot be shown again.

**Rotate** replaces the secret at once: the old secret stops verifying the
moment you rotate, and a retry still in flight is signed with the new one. To
change secrets with no gap, add a second webhook, move your receiver to it,
then revoke the first. **Pause** stops deliveries to a webhook until you
**Resume** it, and deliveries already waiting for it are skipped. What happens
to events that occur while it is paused depends on the event:

- `sync_job.*` and `connection.*`: not queued for a paused webhook. They are
  not sent after Resume. A connection event that no active webhook wants when
  it happens is not kept for a webhook added later either: read
  `GET /v1/connections/{id}` for the current state.
- `quickbooks.transaction.status_changed` and
  `accounting.document.status_changed`: a status change is kept only while
  **no** active webhook of the app wants it, and it can then be delivered after
  you Resume (or add) a webhook that wants it, possibly late and in a burst.
  For a QuickBooks connection the two status events come from one shared
  change record, so it is kept only while no active webhook wants **either**
  event. As soon as any active webhook wants either one, the change is
  delivered to the active webhooks and consumed: a paused webhook never gets
  it, even after Resume. For example, with an active
  `quickbooks.transaction.status_changed` webhook and a paused
  `accounting.document.status_changed` webhook, the accounting events that
  occur while it is paused are lost to it.

**Revoke** is permanent.

The page also lists recent deliveries for a customer, with their status
(`pending`, `enqueued`, `delivered`, `dead_lettered` or `skipped`), attempt
count, last HTTP status, failure code (see [Failure codes](#failure-codes)), the
time of the next attempt when the delivery waits for one, and how many times an
owner redelivered it (see
[Redeliver a failed delivery](#redeliver-a-failed-delivery)).

A `delivered` delivery, and a `skipped` one that cannot be redelivered, is
kept for **30 days** after it was last sent, then removed from the list. A
`dead_lettered` delivery stays until you redeliver it, at any age, so the
**Redeliver** button never expires.

## Send a test event

On the **Webhooks** page, an owner can click **Send test event** on an active
webhook, pick a customer, and send it one `webhook.test` delivery. It goes
through the same queue, signing, destination check and retries as every other
event, so a `2xx` from your receiver proves the whole path, including signature
verification. The page shows the new `delivery_id`; find it in the recent
deliveries for that customer to see the outcome.

- Only owners can send one, and only to a webhook that is **active** and not
  locked by the runtime team. A webhook the runtime team manages for you
  qualifies too: it already receives your real events. A paused webhook answers `developer.webhook_not_active`,
  a locked one `developer.webhook_locked` and a revoked one
  `developer.webhook_revoked`.
- At most 10 test events per webhook per customer per hour
  (`developer.webhook_test_rate_limited`). The app's request quota applies too.
- It goes to the one webhook you picked. No other webhook receives it, and no
  webhook can subscribe to `webhook.test`.

```json
{
  "schema_version": 1,
  "delivery_id": "0190d3d0-2b11-7a40-8c55-3e2f1a0b9c12",
  "event_id": "webhook.test:0190d3d0-2b10-7f00-9a11-5c6d7e8f9a0b",
  "event_type": "webhook.test",
  "occurred_at": "2026-08-04T09:15:00.120Z",
  "app_id": "app_example",
  "tenant_id": "tnt_example_1",
  "data": {
    "test": { "endpoint_key": "primary", "requested_by": "developer" }
  }
}
```

`data.test.endpoint_key` is the webhook's Name (the same as `X-IR-Key-Id`), and
`requested_by` is always `developer` today. Schema `WebhookTestPayload`. The
body carries no customer data beyond `tenant_id`.

Handle it like any event type you do not process: verify the signature, then
answer `2xx`. **PHP and Laravel:** `WebhookEvent` accepts unknown event types,
including `webhook.test`, from `ezee/integration-runtime-sdk` 1.3.3. With 1.3.2
or earlier the verifier rejects it as `payload_shape_invalid` and the Laravel
receiver answers `401`, which ends the delivery as `http_4xx`. Laravel package
1.3.4 accepts SDK 1.3.1 and later, so run
`composer update ezee/integration-runtime-sdk` to get 1.3.3 or later; the
receiver then answers `200` and fires `WebhookReceived`. From Laravel package
1.5.0 it also fires `WebhookTestReceived` (`tenantId`, `endpointKey`).

## Event catalog

| `event_type` | Sent when | Endpoints with no filter get it |
| --- | --- | --- |
| `sync_job.completed` | A sync job you started completed. | Yes |
| `sync_job.dead_lettered` | A sync job stopped retrying and failed for good. | Yes |
| `sync_job.resolved` | The runtime team marked a job `manually_resolved`. | Yes |
| `sync_job.failed` | **Reserved. Never sent today.** A failed job is reported once, as `sync_job.dead_lettered`. A webhook registered outside the Console can name it, but the Console does not offer it. | Yes |
| `quickbooks.transaction.status_changed` | The runtime's verified view of a QuickBooks Invoice or Payment changed. | Yes |
| `accounting.document.status_changed` | A document the runtime wrote for you (it has your `erp_id`) changed at the provider, in provider-neutral form. | **No: explicit-only** |
| `connection.connected` | A connection became connected: the first connect, a reconnect, or a recovery. | **No: explicit-only** |
| `connection.reconnect_required` | A connection's provider authorization stopped working. The customer must [reconnect](#reconnect-a-customer). | **No: explicit-only** |
| `connection.disconnected` | A connection that had been connected was disconnected. | **No: explicit-only** |
| `meeting.artifacts_ready` | A meeting's recording or transcript links are ready (stage `available`), its answer is final (stage `final`), or a new file appeared after that (stage `updated`). | **No: explicit-only** |
| `accounting.mapping.ready` | Mappings that earlier writes were refused for (`accounting.mapping_missing`) were written: resend those writes once. | **No: explicit-only** |
| `connection.health_changed` | Calls to a connection's provider keep failing and the runtime paused them (`failing`), or a real call succeeded again (`recovered`). Any provider, PBX included. | **No: explicit-only** |
| `context.index.ready` | A connection's customer lookup index finished building: [`POST /v1/context/lookups`](#contextindexready) now answers for it. | **No: explicit-only** |
| `context.record.changed` | A customer your app [watches](context.md#watches) changed in the accounting system. | **No: explicit-only** |
| `context.record.created` | A [customer was added](context.md#new-customers) in the accounting system. | **No: explicit-only** |
| `shipping.shipment.created` | **Not sent yet**: the Shipping API is not released. A label was bought, also when that is only found out later. | **No: explicit-only** |
| `shipping.shipment.failed` | **Not sent yet**: the Shipping API is not released. The carrier made nothing. Correct the cause and create a new shipment. | **No: explicit-only** |
| `shipping.shipment.uncertain` | **Not sent yet**: the Shipping API is not released. The carrier's answer was lost, so the shipment may exist. It is never sent again automatically. | **No: explicit-only** |
| `shipping.shipment.voided` | **Not sent yet**: the Shipping API is not released. The carrier confirmed a void, or a lost shipment was found already voided. | **No: explicit-only** |
| `shipping.shipment.void_uncertain` | **Not sent yet**: the Shipping API is not released. The answer to a void was lost. You may ask for the void again. | **No: explicit-only** |
| `shipping.shipment.void_failed` | **Not sent yet**: the Shipping API is not released. A void did not happen: the label is still valid. | **No: explicit-only** |
| `shipping.shipment.duplicate_found` | **Not sent yet**: the Shipping API is not released. A lost shipment was made after all, after you created another in its place. | **No: explicit-only** |
| `shipping.tracking.updated` | **Not sent yet**: the Shipping API is not released. A shipment's tracking status or delivery time changed, or a parcel's status. | **No: explicit-only** |
| `email.message.received` | A message arrived in the Inbox of a connected mailbox. | **No: explicit-only** |
| `email.message.updated` | A message in the Inbox was read, flagged or changed. | **No: explicit-only** |
| `email.message.removed` | A message left the Inbox: moved, archived or deleted. | **No: explicit-only** |
| `email.sync.reset` | Removals in a mailbox may have been missed: compare your list with the Inbox. | **No: explicit-only** |
| `email.sync.lost` | A connected mailbox could not be read for an hour: nothing is announced for now. | **No: explicit-only** |
| `webhook.test` | An owner sent a [test event](#send-a-test-event) to this one webhook. **Not subscribable**: not offered in the Console and refused at registration. | **No: never subscribed** |

**Explicit-only.** `accounting.document.status_changed`, the three
`connection.*` status events, `connection.health_changed`,
`meeting.artifacts_ready`, `accounting.mapping.ready`, `context.index.ready`,
`context.record.changed`, `context.record.created`, the `shipping.*` events and the five `email.*`
events are sent only to webhooks whose event list names them. A
webhook with no filter never receives them, so adding them did not change what
existing receivers get. The Console ticks `accounting.document.status_changed`
by default for a new webhook; the `connection.*` events,
`meeting.artifacts_ready`, `accounting.mapping.ready`, `context.index.ready`,
`context.record.changed`, `context.record.created`, the `shipping.*` and the `email.*` events are
opt-in.

A webhook with no filter receives every other event type, and may receive event
types added in a later release. Verify the signature, then answer `2xx` and
ignore an `event_type` you do not handle. Never answer `4xx` to an unknown type: that
ends the delivery for good.

No event is sent for a job that is `queued`, `processing` or `cancelled` (you
cancelled it, so you already know).

## The body

Every body is a JSON object, UTF-8, with these fields first:

| Field | Type | Meaning |
| --- | --- | --- |
| `schema_version` | `1` | Envelope version. New optional fields can appear without a change; ignore fields you do not know. |
| `delivery_id` | string | Unique per event and webhook, and the same on every retry. **Dedupe on this.** |
| `event_id` | string | The same for every webhook that receives this event. Opaque: do not parse it; its format can change. |
| `event_type` | string | One of the [catalog](#event-catalog). |
| `occurred_at` | ISO-8601 UTC | When the event was recorded, not when this attempt was sent. |
| `app_id` | string | Your app. |
| `tenant_id` | string | Your customer. Route on this: webhooks belong to the app, not to one customer. |

The body is fixed when the event is recorded. Every retry sends exactly the same
bytes.

### `sync_job.*`

```json
{
  "schema_version": 1,
  "delivery_id": "0190d3c4-8e21-7f3a-9b64-2c1f5a8e4d07",
  "event_id": "0190d3b7-1a02-7c55-8e91-6d3b0f2a91cc:sync_job.completed",
  "event_type": "sync_job.completed",
  "occurred_at": "2026-08-02T14:31:07.482Z",
  "app_id": "app_example",
  "tenant_id": "tnt_example_1",
  "data": {
    "sync_job": {
      "id": "0190d3b7-1a02-7c55-8e91-6d3b0f2a91cc",
      "status": "completed",
      "operation_key": "quickbooks.invoice.create",
      "object_type": "invoice",
      "connection_id": "conn_example_1",
      "provider_key": "quickbooks",
      "external_object_id": "1042",
      "attempt_count": 1,
      "last_error_code": null,
      "recovery": null,
      "created_at": "2026-08-02T14:31:02.118Z",
      "completed_at": "2026-08-02T14:31:07.482Z"
    }
  }
}
```

`data.sync_job` (schema `SyncJobWebhookSnapshot`):

| Field | Type | Meaning |
| --- | --- | --- |
| `id` | string | The job id. `GET /v1/sync-jobs/{id}` for the full, current job. |
| `status` | string | `completed`, `dead_lettered` or `manually_resolved` at `occurred_at`. A snapshot, not a live read. |
| `operation_key` | string | For example `quickbooks.invoice.create`. |
| `object_type` | string or null | For example `invoice`. |
| `connection_id` | string | The connection the job ran on. |
| `provider_key` | string | For example `quickbooks`. |
| `external_object_id` | string or null | The provider's id, when the job linked one. Often null: read ids from the job's `result`. |
| `attempt_count` | integer | Job attempts that failed and were retried: `0` when the job ended on its first attempt. Not webhook attempts. For how often it ran, read `attempts_made` on `GET /v1/sync-jobs/{id}`. |
| `last_error_code` | string or null | The job's error code (see [below](#error-code-of-a-finished-job)). No free-text error message is ever sent. |
| `recovery` | string or null | What to do about a job that ended without success (see [below](#what-to-do-about-a-failed-job)). `null` for a job that succeeded or was resolved. |
| `created_at` | ISO-8601 UTC | When the job was created. |
| `completed_at` | ISO-8601 UTC or null | When the job reached its terminal state. |

The body carries no `result`. Read the job to get it. A job that was continued
after a stop sends a new event, with a new `event_id`, for each run. For
information only, today's ids look like `<job_id>:<event_type>` for the first run
and end in `:run<n>` for a later run; `event_id` stays opaque, so never parse it
or build one, and read `data.sync_job.id` for the job.

#### Error code of a finished job

`last_error_code` is the code the runtime stored for the job. The accounting,
calendar, context, email, meetings and telephony codes that only a finished job
carries are listed with their cause, what to do and a `decision` in the API
reference ("Errors of a finished job") and, machine-readable, in the OpenAPI
file's `x-ir-job-error-codes`. The codes of jobs sent to the QuickBooks and Xero
operations themselves, each with a `decision`, are in `x-ir-stored-job-codes`.

A family's own API can answer with another code for the same failure. For
example, a calendar write stored as `calendar.account_mismatch` reads as
`calendar.connection_not_active` from the calendar API. The list names both.
When you handle the webhook of a family write, read the write from that family's
API and act on its `error.code`.

A code you do not know means stop: the write may have been applied. Do not send
it again under a new key; read the operation first, or ask support with the job
id.

#### What to do about a failed job

`recovery` is the same on this webhook, on `GET /v1/sync-jobs/{id}` and in the
job list. It uses the words of a problem's `decision`, read for a job that is
over. The job's first idempotency key only returns the same finished job, so
sending again always means a **new** idempotency key, unless the table says
otherwise.

| `recovery` | What to do |
| --- | --- |
| `fix_request` | Nothing was written. Correct the request and send it again. When support ended the write as never applied, or it was abandoned (the job code ends in `not_written` or `abandoned`; the accounting API can say `accounting.write_not_applied`), the correction is a new record or change id. |
| `review_and_resubmit` | Refresh the record, check it, then send it again with the **same** record id (`erp_id` or `internal_object_id`). If a write did go out, the runtime finds it by that id instead of writing twice. An email is different: send it with a new `external_ref` and name the failed one in [`retry_of`](email.md). |
| `fix_setup` | Nothing was written. Change the connection, mapping or setting first, then send it again with the **same** record id. |
| `fix_credentials` | Correct your API credentials first, then send it again. |
| `ask_operator` | Contact support. Sending it again gets the same answer. |
| `do_not_sync` | The provider or the connection cannot take this record. Keep it in your system only. |
| `retry_same_request` | A telephony write or a context lookup. Send it again unchanged; a telephony write under its **first** `Idempotency-Key` (read its `error.may_have_been_sent` first). |
| `stop_and_reconcile` | The write may be in the provider. Do not send it again under any key before someone has checked. |

Treat a value you do not know as `stop_and_reconcile`. For the write of a family
API (accounting, calendar, email, meetings, telephony), that API's own
`error.code` says more than `recovery`.

### `quickbooks.transaction.status_changed`

Adds `callback_epoch` (integer: the connection's authorization generation when
the change was recorded) and `data.transaction`, which has exactly the shape of
the `transaction` returned by
`GET /v1/connections/{id}/quickbooks/status/{Invoice|Payment}/{external_id}`
(schema `QuickBooksTransactionStatus`): `entity_type`, `external_id`,
`internal_id`, `status`, `sync_token`, `currency`, `total_minor`,
`balance_minor`, `unapplied_minor`, allocations, `projection_revision` and the
connection and company ids. Amounts are integer minor units.
A payment can also carry `other_linked_minor`: the part linked to neither an
invoice nor a credit memo, such as the check of a refund.

`projection_revision` increases with every change of that transaction. Store it,
and ignore an event whose revision is not higher than the one you already have.

### `accounting.document.status_changed`

```json
{
  "schema_version": 1,
  "delivery_id": "0190d3ca-1180-7f20-8e30-1a2b3c4d5e6f",
  "event_id": "xero-status:0190d3ca-1100-7c00-9d00-0a1b2c3d4e5f:accounting.document.status_changed",
  "event_type": "accounting.document.status_changed",
  "occurred_at": "2026-08-03T10:02:33.007Z",
  "app_id": "app_example",
  "tenant_id": "tnt_example_2",
  "callback_epoch": 1,
  "data": {
    "connection_id": "conn_example_2",
    "sequence": 7,
    "document": {
      "provider_key": "xero",
      "document_type": "invoice",
      "erp_id": "INV-1001",
      "provider_id": "8a1f0c2e-0000-4000-8000-00000000c0de",
      "revision": "2026-08-03T10:02:30.0000000",
      "provider_account_id": "tenant-org-example",
      "status": "paid",
      "currency": "CAD",
      "total_amount": "113.00",
      "balance": "0.00",
      "provider_updated_at": "2026-08-03T10:02:30.000Z",
      "observed_at": "2026-08-03T10:02:33.007Z"
    }
  }
}
```

| Field | Meaning |
| --- | --- |
| `callback_epoch` | The connection's authorization generation when the change was recorded. |
| `data.connection_id` | The accounting connection. |
| `data.sequence` | Increases with every change of this document. Ignore an event whose `sequence` is not higher than one you already applied. |
| `data.document` | Schema `AccountingStatusDocument`, the same shape as the document refresh read: `document_type` (`invoice`, `payment` or `credit_application`; more may be added), your `erp_id`, `provider_id`, `revision` (send it as `expected_revision` on your next write; null only for a deleted document), `status`, `currency`, and decimal-string `total_amount` and `balance`. |

Only documents the runtime wrote for you are reported, because the event is keyed
by your `erp_id`. Status events recorded while no active webhook wants them are
kept and may be delivered after you add or Resume one, with the QuickBooks
limit described under Pause above; do not rely on it, and read the status
endpoint when you need the current state.

### `connection.*`

`connection.connected`, `connection.reconnect_required` and
`connection.disconnected` share one body shape (schema
`ConnectionStatusWebhookPayload`):

```json
{
  "schema_version": 1,
  "delivery_id": "0190d3e1-5a22-7b10-9c40-2f3e4a5b6c7d",
  "event_id": "connection:0190d3e1-5a20-7a00-8b11-1c2d3e4f5a6b",
  "event_type": "connection.reconnect_required",
  "occurred_at": "2026-11-09T12:00:00.005Z",
  "app_id": "app_example",
  "tenant_id": "tnt_example_1",
  "data": {
    "connection": {
      "id": "conn_example_1",
      "provider_key": "quickbooks",
      "status": "reconnect_required",
      "previous_status": "connected",
      "reason": "invalid_grant"
    }
  }
}
```

`data.connection` (schema `ConnectionWebhookSnapshot`):

| Field | Type | Meaning |
| --- | --- | --- |
| `id` | string | The connection id. `GET /v1/connections/{id}` for the authoritative state. |
| `provider_key` | string | For example `quickbooks` or `xero`. |
| `status` | string | The status the connection moved to: `connected`, `reconnect_required` or `disconnected`. A snapshot at `occurred_at`. |
| `previous_status` | string or null | The status before: `connected`, `reconnect_required`, `disconnected` or `disabled`. `null` for the connection's first connect. |
| `reason` | string or null | `invalid_grant` or `refresh_token_expired` (the provider authorization stopped working), `disconnect`, or `null`. More values may be added. |

The body carries no company name and no provider account id. Read the
connection for anything else.

**PHP and Laravel:** subscribe after upgrading to 1.5.0
(`composer update ezee/integration-runtime-sdk ezee/laravel-integration-runtime`).
SDK 1.5.0 puts `data.connection` on `WebhookEvent::$connection` and adds
`Connections::reconnect()`; Laravel package 1.5.0 fires
`ConnectionStatusChanged` and `ConnectionReconnectRequired`. Earlier versions
from 1.3.3 accept the deliveries (answer `200`) but fire only
`WebhookReceived`.

- **First connect.** `connection.connected` with `previous_status: null`. This
  holds even when an earlier attempt was abandoned and disconnected, so the
  first connect comes from `disconnected`.
- **No disconnect without a connect.** If a connect is abandoned before the
  customer finished authorizing and the connection is then disconnected, no
  `connection.disconnected` is sent: you never got a `connection.connected`
  for it.
- **Not sent:** a change to or from `disabled` (an administrative state the
  runtime team sets) has no event of its own.
- **Latency.** Connection events are sent by a job that runs every minute, so
  one normally arrives up to about a minute after the change, plus the usual
  delivery time. When many connections change at once (for example a provider
  outage), the job sends a bounded number each minute (a few dozen per
  product, fewer the more webhooks subscribe), oldest first, and the rest
  follow over the next minutes. Delivery of a sent event can also start a
  minute later than usual when the job is busy.
- **Order.** As with every event, a later one can arrive first, for example a
  `connection.connected` after a reconnect before the `connection.reconnect_required`
  that preceded it. Read `GET /v1/connections/{id}` and act on its `status`, not
  on the event.


### `connection.health_changed`

Sent once when calls to a connection's provider keep failing and the runtime
pauses them for that connection (`health: "failing"`), and once when a real
provider call succeeds again (`health: "recovered"`). It works the same for
every provider: accounting, calendar, meetings, email and PBX (FusionPBX,
PBXware). Schema `ConnectionHealthWebhookPayload`:

```json
{
  "schema_version": 1,
  "delivery_id": "0190d3e1-5a22-7b10-9c40-2f3e4a5b6c7d",
  "event_id": "connection_health:0190d3e1-5a20-7a00-8b11-1c2d3e4f5a6b",
  "event_type": "connection.health_changed",
  "occurred_at": "2026-12-21T12:00:00.005Z",
  "app_id": "app_example",
  "tenant_id": "tnt_example_1",
  "data": {
    "connection": {
      "id": "conn_example_1",
      "provider_key": "fusionpbx",
      "health": "failing",
      "last_error_code": "telephony.provider_unavailable"
    }
  }
}
```

`data.connection` (schema `ConnectionHealthWebhookSnapshot`):

| Field | Type | Meaning |
| --- | --- | --- |
| `id` | string | The connection id. |
| `provider_key` | string | For example `quickbooks`, `xero`, `fusionpbx` or `pbxware`. |
| `health` | string | `failing` or `recovered`. More values may be added. |
| `last_error_code` | string or null | On `failing`, the error code of the call that tipped it. `null` on `recovered`. |

- **When it is failing.** After 5 failed calls in a row, or more than half of
  the last 20 calls failing (once at least 5 are recorded), the runtime pauses calls on that connection. Calls
  made while it is paused are refused without reaching the provider. After
  about a minute it lets one test call through: success ends the pause, failure
  starts another one.
- **One event per change.** `failing` is sent once when the pause starts, and
  `recovered` once when a real call succeeds again. A failed test call while
  it is failing sends nothing, and so does each failed call.
- **Driven by calls.** The runtime learns about a provider's health only from
  the calls it makes. A connection nobody calls sends nothing, even when its
  provider (for example a PBX server) is down.
- **Recovery is proven by a call.** If the runtime team ends a pause by hand,
  no `recovered` is sent until a real call succeeds.
- **Connection status wins.** It is not sent for a connection that is not
  connected, and neither `failing` nor `recovered` is sent once the connection
  was disconnected, deleted or reconnected after the change it reports: you
  had the `connection.*` event for that, and a reconnected connection starts
  healthy. This is checked again before each send; a skipped delivery shows
  `connection_health_stale`.
- **Order.** As with every event, a later one can arrive first. Keep, per
  connection, the event with the newest `occurred_at` (the time of the change),
  comparing health events with `connection.*` events too, and ignore an older
  one.
- **Latency.** Sent by the same every-minute job as the `connection.*` events:
  usually within about a minute of the change. Delivery is best effort; a
  failing call on your side also tells you.
- Not kept for a webhook that is added or resumed later.

### `meeting.artifacts_ready`

A meeting's recording and transcript links (schema
`MeetingArtifactsWebhookPayload`). Stage `available`, at most once, when a
recording or transcript is first ready and more may still follow. Stage
`final`, once, when you can stop checking. A meeting already final when it is
first checked gets no `available`. Stage `updated`, only after `final`, each
time a new file is ready: the link was used again, or the provider listed a
file late. Handle `updated` like `final`: it carries the whole answer. The event
id is `<meeting_ref>:artifacts:<stage>` (`…:updated:<n>` for the n-th update);
dedupe on `delivery_id` as usual.

```json
{
  "schema_version": 1,
  "delivery_id": "0190d3e1-5a22-7b10-9c40-2f3e4a5b6c7d",
  "event_id": "6f1c…:artifacts:final",
  "event_type": "meeting.artifacts_ready",
  "occurred_at": "2026-11-21T15:45:02.118Z",
  "app_id": "app_example",
  "tenant_id": "tnt_example_1",
  "data": {
    "meeting": {
      "meeting_ref": "6f1c…",
      "external_ref": "APPT-1042",
      "connection_id": "conn_example_1",
      "provider_key": "google-meet",
      "stage": "final",
      "status": "available",
      "reason": null,
      "final": true,
      "recordings": [{
        "artifact_id": "conferenceRecords/…/recordings/…",
        "state": "ready",
        "started_at": "2026-11-21T15:01:10Z",
        "ended_at": "2026-11-21T15:31:38Z",
        "view_url": "https://drive.google.com/file/d/…/view",
        "provider_file_id": "1AbC…"
      }],
      "transcripts": [],
      "all_calls_checked": true,
      "checked_at": "2026-11-21T15:45:02.118Z"
    }
  }
}
```

`data.meeting` (schema `MeetingArtifactsWebhookSnapshot`):

| Field | Type | Meaning |
| --- | --- | --- |
| `meeting_ref` | string | The meeting. `GET /v1/meetings/connections/{connection_id}/meetings/{meeting_ref}/artifacts` for the current answer. |
| `external_ref` | string | Your own reference for the meeting. |
| `connection_id`, `provider_key` | string | The meeting's connection and provider, for example `google-meet`. |
| `stage` | string | `available` (more may follow), `final`, or `updated` (a new file after `final`). More values may be added: on one you do not know, read the meeting again. |
| `status` | string | `available` (at least one file is ready) or `none` (nothing was found; only with stage `final`). |
| `reason` | string or null | Why `none`: `not_recorded_or_not_permitted`, `processing_timeout` or `not_all_calls_checked`. More values may be added. |
| `final` | boolean | True when you can stop checking. It is about the recordings: the meeting link is not ended. |
| `recordings`, `transcripts` | array | The same items the artifacts read returns: links and times only. |
| `all_calls_checked` | boolean | False when the meeting had more calls than one read covers: the lists hold what could be checked. |
| `checked_at` | string | When the provider was asked for this answer. |

- **Links only.** Who can open a `view_url` follows the organizer's own
  sharing rules at the provider. See [Meetings: After the meeting](meetings.md#after-the-meeting).
- **No polling needed.** The runtime checks meetings in the background: ended meetings from their end, and meetings never ended from their
  scheduled end (the `start`/`end` you sent on create, kept even on Google
  Meet, which stores no time). Checks are 5, 10, 20, 40 and 60 minutes apart,
  then 2, 4 and 8 hours. A meeting nobody ended is final 24 hours after its
  scheduled end, unless a call is still running. After `final`, one check a day
  until 7 days after the meeting looks for a new file. An artifacts read you
  make yourself can also send an event. A meeting created with an `end` more
  than 24 hours in the past is not checked: read its artifacts once. Send `start` and `end` for a meeting
  booked ahead, or end it through the API, so it is checked after it is held.
- **Latency.** Usually within about five minutes of the provider having the
  file, plus delivery time. Google can take hours to process a recording.
- **Not kept.** An event recorded while no active webhook wants it is not
  sent later; read the meeting instead.

**PHP and Laravel:** SDK 1.13.0 puts `data.meeting` on `WebhookEvent::$meeting`
(`meetingRef()`, `meetingArtifactsStage()`); Laravel package 1.13.0 fires
`MeetingArtifactsReady`. Earlier versions from 1.3.3 accept the deliveries
(answer `200`) but fire only `WebhookReceived`.

### `accounting.mapping.ready`

A write refused with `409 accounting.mapping_missing` fails the same way until
the named customer, item, tax code or account is mapped. The runtime records
each such refusal against the mapping it needs. When that mapping is written
(a person maps it in your ERP, a bind, or a customer or item create that
links the record), this event says so: resend the writes that waited on it,
once, each with the same idempotency key it was refused under (schema
`AccountingMappingReadyWebhookPayload`). When the mapping already existed and
the provider record behind it was archived or changed, only a mapping to
another record, or reactivating it, sends the event; a write that keeps the
same record does not, because the resend would be refused again. The same
holds for a Xero tax code whose live tax rate is unusable (inactive, compound
or not for sales): fix the rate in Xero, then resend.

```json
{
  "schema_version": 1,
  "delivery_id": "0190d3e1-7c10-7a00-9c40-2f3e4a5b6c7d",
  "event_id": "conn_example_1:accounting.mapping.ready:3f9a…",
  "event_type": "accounting.mapping.ready",
  "occurred_at": "2026-12-04T10:15:02.118Z",
  "app_id": "app_example",
  "tenant_id": "tnt_example_1",
  "data": {
    "connection_id": "conn_example_1",
    "provider_key": "quickbooks",
    "provider_account_id": "9341458526548316",
    "ready_at": "2026-12-04T10:14:40.512Z",
    "mappings": [
      { "kind": "customer", "erp_code": "C-123", "waiting_writes": 4 },
      { "kind": "item", "erp_code": "SKU-9", "waiting_writes": 1 }
    ],
    "more": false
  }
}
```

| Field | Type | Meaning |
| --- | --- | --- |
| `connection_id`, `provider_key` | string | The accounting connection. |
| `provider_account_id` | string | The provider company the mappings belong to (QuickBooks realm id or Xero tenant id). |
| `ready_at` | string | When the latest listed mapping was written. |
| `mappings` | array | Up to 100 mappings, each `kind` (as in `PUT …/mappings/{kind}/{erp_code}`), `erp_code` and `waiting_writes` (distinct refused writes waiting on it). |
| `more` | boolean | True when more mappings were written than one event lists; they follow in the next event a minute later. |

- **Coalesced.** One event per connection per minute at most, however many
  mappings were written: a bulk bind of 5,000 customers sends a handful of
  events, not 5,000.
- **No ERP ids or amounts.** Read which writes waited with
  [`GET /v1/accounting/connections/{id}/waiting-writes?status=ready`](accounting-operations.md#writes-waiting-on-a-mapping),
  or resend every outbox row in state `waiting` for that mapping.
- **Written, not proven.** A mapping counts as written only when it is usable
  (an active provider record; a tax code also needs its provider tax code).
  The next write still runs every check, so a resend can be refused for
  another reason, for example the invoice's item after its customer.
- **Current company only.** Waits recorded against the company a connection
  was bound to before a reconnect to another company are never announced, and
  an event queued before such a reconnect is not sent (its delivery is skipped
  with `accounting_mapping_ready_stale`).
- **Not kept.** An event recorded while no active webhook wants it is not sent
  later; the waiting-writes read still lists the waits.

**PHP and Laravel:** SDK 1.18.0 adds `WebhookEvent::ACCOUNTING_MAPPING_READY`
(read `data` from `$payload`); Laravel package 1.18.0 fires
`AccountingMappingReady`. Earlier versions from 1.3.3 accept the deliveries
(answer `200`) but fire only `WebhookReceived`. TypeScript and Python export
`ACCOUNTING_MAPPING_READY`.

### `context.index.ready`

Live for QuickBooks and Xero. The first `POST /v1/context/lookups` for a connection
starts building its customer index and answers `index_not_ready` until the
build finishes. This event says the build finished: lookups for that
connection now answer from the index (schema `ContextIndexReadyWebhookPayload`).

```json
{
  "schema_version": 1,
  "delivery_id": "0190d3e1-7c10-7a00-9c40-2f3e4a5b6c7d",
  "event_id": "conn_example_1:context.index.ready:accounting:1766300000000",
  "event_type": "context.index.ready",
  "occurred_at": "2026-12-21T10:15:02.118Z",
  "app_id": "app_example",
  "tenant_id": "tnt_example_1",
  "data": {
    "connection_id": "conn_example_1",
    "provider_key": "quickbooks",
    "provider_account_id": "9341458526548316",
    "category": "accounting",
    "record_count": 1250,
    "built_at": "2026-12-21T10:15:02.118Z"
  }
}
```

| Field | Type | Meaning |
| --- | --- | --- |
| `connection_id`, `provider_key` | string | The accounting connection. |
| `provider_account_id` | string | The provider company the index was built from. |
| `category` | string | `accounting`. |
| `record_count` | integer | Customers in the index. |
| `built_at` | string | When the build finished. |

- **One per build.** A rebuild (after a company switch, for example) sends a
  new event with a new `event_id`.
- **Also for many new customers.** If your webhook lists
  [`context.record.created`](#contextrecordcreated) too, more than 100 customers
  added at once send this event, with a new `event_id` and an unchanged
  `built_at`. Look your unmatched contacts up again.
- **No customer data.** The event carries counts only; look up with
  `POST /v1/context/lookups`.
- **Current company only.** An event queued before the connection moved to
  another company is not sent (its delivery is skipped with
  `context_index_ready_stale`).

### `context.record.changed`

A customer your app [watches](context.md#watches) changed
in the accounting system: the customer record itself, or one of its invoices,
payments, credits or refunds (schema `ContextRecordChangedWebhookPayload`).

```json
{
  "schema_version": 1,
  "delivery_id": "0190d3e1-7c10-7a00-9c40-2f3e4a5b6c7d",
  "event_id": "conn_example_1:context.record.changed:customer:58:1766300000001",
  "event_type": "context.record.changed",
  "occurred_at": "2026-12-22T10:15:02.118Z",
  "app_id": "app_example",
  "tenant_id": "tnt_example_1",
  "data": {
    "connection_id": "conn_example_1",
    "provider_key": "quickbooks",
    "provider_account_id": "9341458526548316",
    "category": "accounting",
    "record_type": "customer",
    "provider_ref": "58",
    "sequence": 1766300000001,
    "change": "updated",
    "merged_into": null
  }
}
```

| Field | Type | Meaning |
| --- | --- | --- |
| `connection_id`, `provider_key` | string | The accounting connection. |
| `provider_account_id` | string | The provider company the customer is in. |
| `category` | string | `accounting`. |
| `record_type`, `provider_ref` | string | The customer you watch. |
| `sequence` | integer | The connection's change counter at this change. It only grows. |
| `change` | string | `updated`, `merged`, `deactivated` or `deleted`. |
| `merged_into` | string or null | For `merged`: the customer it was merged into, when the accounting system says. |

- **Read the summary again.** The event carries no customer data. On
  `updated`, call the [summary](context.md#summary) and replace what you show.
  Treat a `change` you do not know as `updated`.
- **`merged`, `deactivated` and `deleted` end the watch.** Stop showing the
  customer, or watch the one in `merged_into`.
- **Ignore old events.** Deliveries can arrive out of order. Skip an event whose
  `sequence` is not higher than the last one you handled for that customer.
- **At most one event per customer per minute.** Changes within that minute
  are announced together, and the last change is always announced. One more
  comes at once when a summary you were given as `stale` has been read again.
- **It can come without a visible difference.** An edit that does not change
  the summary (a memo on an invoice, for example) sends an event too.
- **Current company only.** An event queued before the connection was
  disconnected or moved to another company is not sent (its delivery is
  skipped with `context_record_changed_stale`).

### `context.record.created`

A customer was added in the accounting system of a
connection you look customers up in (schema `ContextRecordCreatedWebhookPayload`).

```json
{
  "schema_version": 1,
  "delivery_id": "0190d3e1-7c10-7a00-9c40-2f3e4a5b6c7e",
  "event_id": "conn_example_1:context.record.created:9341458526548316:customer:901",
  "event_type": "context.record.created",
  "occurred_at": "2026-12-22T10:15:02.118Z",
  "app_id": "app_example",
  "tenant_id": "tnt_example_1",
  "data": {
    "connection_id": "conn_example_1",
    "provider_key": "quickbooks",
    "provider_account_id": "9341458526548316",
    "category": "accounting",
    "record_type": "customer",
    "provider_ref": "901"
  }
}
```

- **Look your unmatched contacts up again.** The event carries no customer data
  and does not say which phone number or email the customer has. It is also
  sent for a new sub-customer.
- **List `context.index.ready` too.** More than 100 new customers at once (an
  import) are announced with one [`context.index.ready`](#contextindexready)
  instead. A customer added while the index is being built is covered by that
  build's event.
- **You need no watch**, only a lookup on the connection in the last 30 days.
- **One event per customer.** Deliveries can repeat: the `event_id` is the same.
- **Current company only.** An event queued before the connection was
  disconnected or moved to another company is not sent (its delivery is
  skipped with `context_record_created_stale`).

### `shipping.*`

What became of a label, a void or a parcel of the [Shipping API](shipping.md#webhooks).
**Not sent yet**: the Shipping API is not released.

```json
{
  "schema_version": 1,
  "delivery_id": "0190d3e1-7c10-7a00-9c40-2f3e4a5b6c80",
  "event_id": "shp_example_1:shipping.shipment.created",
  "event_type": "shipping.shipment.created",
  "occurred_at": "2026-12-25T14:00:02.118Z",
  "app_id": "app_example",
  "tenant_id": "tnt_example_1",
  "data": {
    "shipment_id": "shp_example_1",
    "connection_id": "conn_example_1",
    "provider_key": "ups",
    "error_code": null,
    "retry_shipment_id": null
  }
}
```

The seven `shipping.shipment.*` events have this body
(`ShippingShipmentWebhookPayload`):

| Field | Type | Meaning |
| --- | --- | --- |
| `shipment_id` | string | Read the shipment for its state now. |
| `connection_id`, `provider_key` | string | The carrier account. |
| `error_code` | string or null | Why, for `failed`, `uncertain`, `void_failed` and `void_uncertain`: a code of the [error table](shipping.md#errors). |
| `retry_shipment_id` | string or null | For `duplicate_found`: the shipment you created in this one's place. |

`shipping.tracking.updated` (`ShippingTrackingWebhookPayload`) has its own `data`:

```json
{
  "connection_id": "conn_example_1",
  "provider_key": "ups",
  "shipment_id": "shp_example_1",
  "tracking_number": null,
  "status": "in_transit"
}
```

For a parcel followed on its own, `shipment_id` is null and `tracking_number` is
its number. `status` is one of the [tracking](shipping.md#tracking) statuses.

- **Ids and codes only.** No address, name or price is sent.
- **The label is normally ready** when `created` arrives. Check `label_status`
  when you read the shipment.
- **Deliveries can repeat and arrive out of order.** The `event_id` is the same
  for a repeat. Keep the tracking status with the newest `occurred_at`.

### `email.*`

What changes in the Inbox of a connected
[mailbox](email.md#new-mail). Outlook only. The runtime follows a mailbox only
while an active webhook of your app lists one of these five events: list all
five. `sync` on the connection in `GET /v1/email/providers` shows whether the
mailbox is followed now (`state` `off`: it is not).

```json
{
  "schema_version": 1,
  "delivery_id": "0190d3e1-7c10-7a00-9c40-2f3e4a5b6c7f",
  "event_id": "conn_example_1:email.message.received:AAkALgAAAAAAHYQDEapmEc2byACqAC-EWg0A:CQAAABYAAAC3.u:d20811",
  "event_type": "email.message.received",
  "occurred_at": "2026-12-24T10:15:02.118Z",
  "app_id": "app_example",
  "tenant_id": "tnt_example_1",
  "data": {
    "connection_id": "conn_example_1",
    "provider_key": "microsoft-mail",
    "provider_account_id": "72f988bf-86f1-41af-91ab-2d7cd011db47:87d349ed-44d7-43e1-9a83-5f2406dee5bd",
    "provider_message_id": "AAkALgAAAAAAHYQDEapmEc2byACqAC-EWg0A",
    "change_version": "CQAAABYAAAC3.u",
    "changed_at": "2026-12-24T10:15:01.402Z",
    "thread_id": "AAQkAGI2THVSAAA=",
    "received_at": "2026-12-24T10:14:54.000Z",
    "is_read": false
  }
}
```

`email.message.received` and `email.message.updated`
(`EmailMessageReceivedWebhookPayload`, `EmailMessageUpdatedWebhookPayload`)
have the body above. `thread_id`, `received_at` and `is_read` can be `null` when
the provider did not say. `email.message.removed`
(`EmailMessageRemovedWebhookPayload`) stops after `changed_at`.

- **Ids and times only**, unless you ask for the [summary](#message-summary).
  No subject, address or text is sent. Read the message for those.
- **Order by `changed_at`**, the time the runtime read the message. Deliveries can
  arrive out of order: ignore an event older than what you hold for that message.
- **`change_version` is for equality only.** When it is the one you hold, there is
  nothing to read. It is the value a list or a read gives, except after `removed`
  and when only the read state changed: Outlook then reports nothing else
  (`thread_id` and `received_at` are `null`), and the value is of its own. Take
  `is_read` from the event. The value can come back when a message is read,
  marked unread and read again.
- **Events can repeat.** `received` comes again for a message that left the Inbox
  and came back, and now and then for one you know, most often while the mailbox
  is followed for the first time. `updated` can come for a state you hold. Match
  on `connection_id` and `provider_message_id` (the id stays the same when a
  message moves) and update the message you have. Treat an `updated` for a
  message you do not know as new.
- **Changes are looked for every five minutes.** A message that is read and marked
  unread again in between, or is so soon after it arrived, may give no event. If
  you read it at that moment, read it again when the person opens it.
- **`removed` does not mean deleted.** The message may be in another folder.
- **Mail that was there before is not announced**, apart from the last few
  minutes. New mail is announced from the start. During the first pass over the
  Inbox, a message that leaves it, an older one moved into it, or one only marked
  read or unread may not be announced. So when `sync.state` in
  `GET /v1/email/providers` first becomes `live`, compare your list with the
  Inbox: add what is missing, take over `is_read` and drop what is no longer
  there.

#### Message summary

Tick **Send a summary of each new message** when you add the webhook in the
Console (`email_summary: true` for `add_webhook`, with `email.message.received` in
`event_types`). `data` of
`email.message.received` then also has `summary`: the message as
[the list shows it](email.md#list), with sender, recipients, subject, the first
characters of the text and what a reply needs, but not the body or the files.
The other events never have it. It is chosen when the webhook is added: to
change it, add another webhook.

- **It can be `null`.** The runtime reads the message as it sends the request
  and waits 3 seconds at most. `null` means it could not: the message has left
  the Inbox, reading is not enabled or not allowed, or the mailbox was busy (for
  example while you load a mailbox for the first time). Read the message
  yourself then.
- **It shows the message at that moment.** A repeated delivery has the same
  `event_id` but can carry a newer summary, or `null`.
- **It is not kept.** The runtime stores the event without it, and does not
  record what your endpoint answers when it refuses one.

`email.sync.reset` (`EmailSyncResetWebhookPayload`) and `email.sync.lost`
(`EmailSyncLostWebhookPayload`) carry:

```json
{
  "connection_id": "conn_example_1",
  "provider_key": "microsoft-mail",
  "provider_account_id": "72f988bf-86f1-41af-91ab-2d7cd011db47:87d349ed-44d7-43e1-9a83-5f2406dee5bd",
  "last_good_at": "2026-12-24T09:02:10.000Z"
}
```

- **On `email.sync.reset`**, the runtime passes over the Inbox again and
  announces what arrived or changed since `last_good_at`. As in a first pass, a
  message that left the Inbox, an older one moved into it, or one only marked
  read or unread may not be announced: when `sync.state` is `live` again, compare
  your list with the Inbox in the same way.
- **On `email.sync.lost`**, show the mailbox as not up to date. The runtime
  keeps trying. It is not sent when the person must reconnect: that is
  [`connection.reconnect_required`](#reconnect-a-customer). `sync.state` in `GET /v1/email/providers` says when it is
  `live` again.
- **Current account only.** An event queued before the mailbox was disconnected
  or moved to another account is not sent (its delivery is skipped with
  `email_mailbox_stale`).

## Reconnect a customer

`connection.reconnect_required` means the provider no longer accepts the
connection's authorization (for example the customer revoked access in
QuickBooks, or the authorization expired). Calls on that connection fail until
the customer reconnects. The runtime detects a revoke on the first provider
call the provider refuses (a refused call checks the authorization at most once a
minute per connection), and otherwise within an hour, when the stored token is
next refreshed. There is no hosted reconnect page: you build the
button and the email, and both start a new connect session for the **same
tenant and provider**: `POST /v1/connections/connect-session` reconnects the
tenant's existing connection.

1. Subscribe the webhook to `connection.reconnect_required` (and
   `connection.connected`, to clear your banner when it is fixed).
2. On the event, read `GET /v1/connections/{id}`. If `status` is still
   `reconnect_required`, mark the customer's integration as needing attention.
3. Show a **Reconnect** button in your app, and send the customer's admin an
   email that links to a page of yours that starts the reconnect. Never put an
   `authorize_url` in an email: it expires. Start the session when the person
   clicks.
4. After the provider redirects back to your `return_url`, check `state`, then
   read the connection named by the redirect's `connection_id` and require
   `status === "connected"`, exactly as for a first connect.

With the PHP SDK (`ezee/integration-runtime-sdk` 1.5.0 or later),
`Connections::reconnect()` reads the connection's `provider_key` and starts the
session:

```php
// GET /integrations/reconnect, behind your own login and permission check.
$state = bin2hex(random_bytes(16));
session(['ir_connect_state' => $state]);
$session = $runtime->connections()->reconnect(
    $tenantId,                                  // your customer's runtime tenant
    $connectionId,                              // data.connection.id from the event
    'https://erp.example.com/integrations/return',
    $state,
);
return redirect()->away($session['authorize_url']);
```

Without the SDK, read `provider_key` from `GET /v1/connections/{id}` and call
`POST /v1/connections/connect-session` with the same `tenant_id`, that
`provider_key`, your `return_url` and a fresh `state`.

A Laravel listener (package 1.5.0 or later fires `ConnectionReconnectRequired`
for this event, and `ConnectionStatusChanged` for every connection event):

```php
use Ezee\IntegrationRuntime\Laravel\Events\ConnectionReconnectRequired;
use Ezee\IntegrationRuntime\Laravel\Facades\IntegrationRuntime;

Event::listen(function (ConnectionReconnectRequired $e) {
    $connection = IntegrationRuntime::connections()->get($e->tenantId, $e->connectionId);
    if (($connection['status'] ?? null) !== 'reconnect_required') {
        return; // already fixed, or a late delivery
    }
    $company = Company::where('runtime_tenant_id', $e->tenantId)->firstOrFail();
    $company->update(['accounting_needs_reconnect' => true]);
    Mail::to($company->billingAdmin())->queue(new ReconnectAccounting($company));
});
```

An email template:

> **Subject:** Reconnect {{provider}} to keep your invoices in sync
>
> Hi {{name}},
>
> {{your app}} can no longer reach your {{provider}} company, so new invoices
> and payments are not being sent to it. This happens when access is revoked
> in {{provider}} or expires.
>
> Sign in and click **Reconnect** on the Integrations page:
> {{integrations_page_url}}
>
> It takes about a minute.

Link to your own page (the Integrations page, or the reconnect route behind your
login), not to the provider. Clear the banner when `connection.connected`
arrives, or when a read shows `status === "connected"`.

## Headers

| Header | Signed | Value |
| --- | --- | --- |
| `X-IR-Timestamp` | **yes** | Unix seconds when this attempt was signed. |
| `X-IR-Nonce` | **yes** | Fresh for every attempt (22 to 64 characters). |
| `X-IR-Signature` | is the signature | base64url, no padding. |
| `X-IR-Key-Id` | no | The webhook's Name. Selects which secret to verify with. |
| `X-IR-App-Id` | no | Your app id. |
| `X-IR-Delivery-Id` | **no** | Copy of `delivery_id`. |
| `X-IR-Event-Id` | **no** | Copy of `event_id`. |
| `X-IR-Event-Type` | **no** | Copy of `event_type`. |
| `X-IR-Attempt` | **no** | 1-based attempt number (at most 12). Restarts at 1 on an owner [redelivery](#redeliver-a-failed-delivery). Not in the body. |
| `X-IR-Correlation-Id` | no | Present when the event carries one. For support requests. |
| `Content-Type` | no | `application/json` |
| `Accept` | no | `application/json` |
| `User-Agent` | no | `integration-runtime-webhooks/1` |

Only the timestamp, the nonce, the request target and the body are covered by
the signature. Anyone on the path could change the other headers without
breaking it, so **dedupe, route and branch on the verified body**, and use the
copies only for logging.

## Verify the signature

It is the same HMAC scheme your backend uses to call the runtime
([signing contract](https://api.integrationengine.ca/console/developer-docs/index.html#authentication-hmac-signed-requests)), with the
roles reversed: the runtime signs with the webhook secret, and you verify.

```
v1
POST
<PATH_WITH_QUERY>
<X-IR-Timestamp>
<X-IR-Nonce>
<lowercase hex SHA-256 of the raw body bytes>
```

The six lines are joined with `\n`, with no trailing newline. The signature is
`base64url(HMAC-SHA256(key, canonical))` without padding, where `key` is the
**decoded** secret (32 raw bytes, not the 43-character text).

1. Read the **raw request target**: path and query exactly as received, for
   example `/hooks/ir%20sandbox?tenant=t%2F1&v=1`. Do not decode it, re-encode
   it or rebuild it from parsed parts. A URL with no path signs `/`. Simplest:
   register a plain ASCII path with no query string.
2. Read the **raw body bytes** before parsing. Re-serialized JSON does not
   verify.
3. Refuse a timestamp more than 300 seconds from your clock. Every attempt is
   signed again with a new timestamp and nonce, so a retry is never stale.
4. Compare the decoded signature to your HMAC in **constant time**.
5. Only then parse the body. Answer `401` when verification fails.

```ts
import { createHash, createHmac, timingSafeEqual } from "node:crypto";

// INTEGRATION_RUNTIME_WEBHOOK_SECRET from the Console, decoded to 32 bytes.
// Fail closed: a missing or malformed secret must stop the receiver, never
// fall back to an empty (publicly known) HMAC key.
const secret = process.env.INTEGRATION_RUNTIME_WEBHOOK_SECRET ?? "";
const key = Buffer.from(secret, "base64url");
if (!/^[A-Za-z0-9_-]{43}$/.test(secret) || key.length !== 32) {
  throw new Error("INTEGRATION_RUNTIME_WEBHOOK_SECRET must be the 43-character secret from the Console");
}

export function verifyWebhook(
  rawTarget: string, // path + query exactly as received
  headers: Record<string, string | undefined>, // lower-case names
  rawBody: Buffer, // before any JSON parsing
): boolean {
  const ts = headers["x-ir-timestamp"];
  const nonce = headers["x-ir-nonce"];
  const presented = headers["x-ir-signature"];
  if (!ts || !nonce || !presented || !/^\d{1,15}$/.test(ts)) return false;
  if (Math.abs(Math.floor(Date.now() / 1000) - Number(ts)) > 300) return false;
  const canonical = [
    "v1",
    "POST",
    rawTarget,
    ts,
    nonce,
    createHash("sha256").update(rawBody).digest("hex"),
  ].join("\n");
  const expected = createHmac("sha256", key).update(canonical).digest();
  const got = Buffer.from(presented, "base64url");
  return got.length === expected.length && timingSafeEqual(got, expected);
}
```

In Express, the raw target is `req.originalUrl`; in a Worker, `pathname +
search` of `new URL(request.url)`. Read the body with a raw-body parser.

**PHP and Laravel.** The PHP SDK's `WebhookVerifier` does all of this:
`(new WebhookVerifier([$keyId => $secret]))->verify($method, $rawTarget,
$headers, $rawBody)` returns a `WebhookEvent` or throws
`WebhookVerificationException`. Pass several `keyId => secret` pairs to accept
more than one webhook. The Laravel package registers
`POST /integration-runtime/webhooks`, verifies each delivery and fires Laravel
events; see the
[ire-laravel README](https://github.com/Guruaujla/ire-laravel#readme).

### Test your verifier

[outbound-webhook-signing.json](https://api.integrationengine.ca/console/developer-docs/outbound-webhook-signing.json) holds deliveries
generated from the runtime's own delivery code with a fake secret (bytes
`0..31`): job, QuickBooks transaction and accounting document events, one with a
percent-encoded path and query string, one to a URL with no path, and one with
multi-byte UTF-8 in the body. Every other event is signed the same way.
Each vector has the URL, every header as sent, the body, its SHA-256, the
canonical payload and the signature. Your verifier must accept each one when
its clock reads the vector's `timestamp`.

`receiverChecks` lists changes to those vectors and the outcome your verifier
must give: a changed metadata header still verifies; a re-serialized body, a
decoded request target, or a timestamp 301 seconds old does not.

## Retries

Each attempt has **10 seconds** to answer. The runtime never follows a redirect
and never reads `Retry-After`.

| Your answer | Outcome |
| --- | --- |
| `2xx` | Delivered. |
| `3xx` | **Terminal** (`http_redirect`). Fix the registered URL. |
| `408` | Retried (`http_408`). |
| `429` | Retried (`http_429`). |
| `5xx` | Retried (`http_5xx`). |
| any other `4xx` | **Terminal** (`http_4xx`). Not retried. |
| no answer in 10 s | Retried (`timeout`). |
| connection error | Retried (`network_error`). |

A delivery gets at most **12 attempts**. After a retryable failure the next
attempt waits:

| After attempt | Wait |
| --- | --- |
| 1 | 1 minute |
| 2 | 2 minutes |
| 3 | 4 minutes |
| 4 | 8 minutes |
| 5 | 15 minutes |
| 6 | 30 minutes |
| 7 | 1 hour |
| 8 | 2 hours |
| 9 | 4 hours |
| 10 | 8 hours |
| 11 | 8 hours |

The last attempt is about **24 hours** after the first. After it fails, the
delivery is `dead_lettered` with `attempts_exhausted`. From the fifth failure
on, the delivery shows as `pending` between attempts, with its last failure code
and the time of the next attempt. Once your receiver works again you don't have
to wait: [redeliver it](#redeliver-a-failed-delivery). Delays can be longer than
listed, never shorter.

A [test event](#send-a-test-event) gets the first 5 attempts only, about
15 minutes. In the rare case that the queue gives up on a message first, the
delivery ends as `cf_retries_exhausted`.

### When a webhook keeps failing

When your server refused or did not answer the last **5 deliveries in a row** to
one webhook, the runtime marks that webhook as failing:

- The Console shows a banner on the app page and **Failing** next to the webhook.
- The developer MCP tool `list_webhooks` returns `failing: true` for it.

A delivery counts when its first 5 attempts have failed, about 15 minutes after
the first one, or as soon as it is `dead_lettered`. A failed
[test event](#send-a-test-event) does not count.

The webhook is **not paused**. New events are still sent and retried as above. The mark clears when your server accepts a delivery,
a [test event](#send-a-test-event) included. Then
[redeliver](#redeliver-a-failed-delivery) the events you missed. If you no longer
use the webhook, revoke it.

### What your receiver must do

- **Answer `2xx` fast.** Verify, store the `delivery_id`, queue the work, and
  answer. A handler that does the work inline and takes more than 10 seconds
  spends retries on an event it already processed.
- **Answer `2xx` for a duplicate** or for an event type you ignore.
- Answer `5xx`, `408` or `429` only when a retry could succeed.
- Answer another `4xx` only to mean "never send this again". `401` for a bad
  signature is right.
- Never redirect.

## Redeliver a failed delivery

When a delivery is `dead_lettered`, or `pending` with a time for its next
attempt, an owner can fix the receiver and then click **Redeliver** on that row in the recent deliveries for the customer. The
runtime sends the same delivery again through the normal path:

- **Same `delivery_id` and `event_id`, same body.** The stored body is resent
  byte for byte, so a receiver that already processed it dedupes it as usual.
  Only a [message summary](#message-summary) is read again.
- **Fresh signature.** `X-IR-Timestamp`, `X-IR-Nonce` and `X-IR-Signature` are
  new, like on any retry. Verify it the same way.
- **`X-IR-Attempt` restarts at 1**, and the delivery gets the full
  [retry schedule](#retries) again (12 attempts).
- **At most 5 redeliveries** per delivery. After that the button is gone and the
  runtime answers `developer.redelivery_limit_reached`.
- **Only failed deliveries**: `dead_lettered`, or waiting for the next attempt
  after the fifth failure. Any other delivery answers
  `developer.delivery_not_redeliverable`; so does a second click while the first
  redelivery is still in flight. One exception: if you pause the webhook (or the
  runtime team locks it) after clicking **Redeliver** but before it is sent, the
  delivery ends as `skipped` with `endpoint_inactive`. Resume the webhook and
  you can redeliver it again; it counts toward the same limit of 5.
- The webhook must be **active** and not locked: a paused webhook answers
  `developer.webhook_not_active`, a locked one `developer.webhook_locked` and a
  revoked one `developer.webhook_revoked`.
- Only owners can redeliver.
- **Not test events.** A `webhook.test` delivery cannot be redelivered
  (`developer.delivery_not_redeliverable`). [Send a new test event](#send-a-test-event)
  instead.

A `quickbooks.transaction.status_changed` or `accounting.document.status_changed`
delivery is checked again before it is sent: if the connection was
re-authorized or the document link changed since the event, it ends as
`skipped` with a `*_status_binding_stale` code instead.

## Duplicates and ordering

- **Duplicates happen.** The same delivery can arrive more than once, for
  example when your `2xx` is lost on the way back. Keep `delivery_id` with a
  unique constraint, and answer `2xx` without doing the work again when you see
  one twice. An owner [redelivery](#redeliver-a-failed-delivery) also sends the
  same `delivery_id` again.
- **`event_id` is shared** by every webhook that receives the event. If two of
  your webhooks point at the same system (for example while you move from one
  to another), dedupe on `event_id` as well.
- **Order is not guaranteed.** A later event can arrive first. Never infer order
  from arrival. Use `data.sequence` (accounting documents) or
  `projection_revision` (QuickBooks transactions), and for jobs and connections
  read the job or the connection.
- **Events can be lost** in rare failure cases. Poll as a backstop.

## Failure codes

The **Webhooks** page shows these on a delivery that did not succeed:

| Code | Meaning | Retried |
| --- | --- | --- |
| `http_5xx`, `http_429`, `http_408` | Your receiver answered with that status. | Yes |
| `timeout` | No answer within 10 seconds. | Yes |
| `network_error` | DNS, TLS or connection failure. | Yes |
| `http_4xx` | Your receiver answered another `4xx` (or `1xx`). | No |
| `http_redirect` | Your receiver answered `3xx`. | No |
| `attempts_exhausted` | Twelve attempts failed (five for a test event). | No |
| `cf_retries_exhausted` | The queue gave up on the message. | No |
| `receiver_outcome_pending` | Shown on an `enqueued` delivery while an attempt is in progress: the request may be on its way to you and its outcome is not recorded yet. Not a failure on its own. | Pending |
| `claim_token_missing` | An internal bookkeeping fault left the delivery unable to continue, so it was ended. It may not have been sent. Contact support if you see it. | No |
| `receiver_outcome_unconfirmed` | The runtime may have sent the request but could not record your answer. It may have been delivered. | No |
| `endpoint_url_rejected` | The URL failed the destination rules when it was due to be sent. | No |
| `endpoint_inactive`, `endpoint_not_found` | The webhook was paused, revoked or removed before sending. | No (skipped) |
| `quickbooks_status_binding_stale`, `accounting_status_binding_stale` | The connection was re-authorized or the document link changed before sending, so the old status was not sent. | No (skipped) |
| `accounting_mapping_ready_stale` | The connection moved to another provider company before sending, so the old company's mapping-ready event was not sent. | No (skipped) |
| `connection_health_stale` | The connection was disconnected, deleted, reconnected or changed status after the health change, so the health event was not sent. | No (skipped) |
| `context_index_ready_stale` | The connection was disconnected, or moved to another provider company, before sending, so the index-ready event was not sent. | No (skipped) |
| `context_record_changed_stale` | The connection was disconnected, or moved to another provider company, before sending, so the change event was not sent. | No (skipped) |
| `context_record_created_stale` | The connection was disconnected, or moved to another provider company, before sending, so the new-customer event was not sent. | No (skipped) |
| `email_mailbox_stale` | The mailbox was disconnected, or connected to another account, before sending, so the email event was not sent. | No (skipped) |
| `secret_decrypt_failed` | The runtime could not use the webhook's secret. Contact support. | No |
