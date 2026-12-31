# Context API

> **Live in production for QuickBooks and Xero:** [lookup](#lookup),
> [summary](#summary), [watches](#watches) with change events, the changes list and
> [new customers](#new-customers).

The Context API answers "who is calling?" for a communication app. Give it a
phone number or an email address and it tells you which customer that is in the
tenant's connected accounting system, then reads that customer's balance and
open invoices. The code is the same for every accounting provider: QuickBooks
and Xero.

It only reads. It never writes to the accounting system.

## Steps

1. Sign every `/v1` request. Use an SDK: PHP (`Context`), the Laravel package
   (`IntegrationRuntime::context()`), TypeScript or Python (`Context`; not published yet). See
   [SDK](#sdk).
2. Register or resolve the runtime `tenant_id` (`POST /v1/tenants`) and connect
   the customer's accounting system. An app that never writes accounting data
   can connect with `access` set to `read`.
3. Send one [lookup](#lookup) right after the connection is made. The first
   lookup starts building that connection's index.
4. Wait for [`context.index.ready`](webhooks.md#contextindexready), or look up
   again after `retry_after` seconds.
5. On each call or message, look the phone number or email address up, then
   read the matched customer's [summary](#summary).

## Lookup

```json
POST /v1/context/lookups
{
  "tenant_id": "…",
  "phones": ["+14165550123"],
  "emails": ["ana@example.com"],
  "default_region": "CA"
}
```

- Send up to 10 phone numbers and 10 email addresses, at least one in total.
- Send phones in E.164 (`+14165550123`). `default_region` is only for numbers
  written without a country code; without it, those numbers are listed in
  `invalid`.
- The answer comes from an index, so a lookup makes no call to the accounting
  system.

```json
{
  "results": [
    {
      "connection_id": "conn_example_1",
      "provider_key": "quickbooks",
      "category": "accounting",
      "status": "matched",
      "reason": null,
      "retry_after": null,
      "matches": [
        {
          "record_type": "customer",
          "provider_ref": "58",
          "display_name": "Maple Dental",
          "active": true,
          "parent_ref": null,
          "matched_on": [{ "kind": "phone", "index": 0, "source": "record" }]
        }
      ],
      "more": false
    }
  ],
  "invalid": []
}
```

There is one result per connected accounting system. `status` is one of:

| `status` | Meaning | What to do |
| --- | --- | --- |
| `matched` | One customer. | Show it and read its summary. |
| `ambiguous` | Several customers share the phone number or email address. | Let the user pick from `matches`. `more` is `true` when there are more than the 10 listed. The customers that match the most of what you sent come first. |
| `none` | No customer has it. | Show an unknown caller. |
| `unavailable` | This connection cannot answer now. `reason` says why. | See the next table. |

Treat a `status` you do not know as `unavailable`.

| `reason` | Meaning | What to do |
| --- | --- | --- |
| `index_not_ready` | The index is being built or brought up to date. | Look up again after `retry_after` seconds. |
| `provider_unavailable` | The index is not ready because the accounting system does not answer. | Show the caller without a match. Look up again after `retry_after` seconds (300). |
| `reconnect_required` | The accounting system no longer accepts the connection, for example because the person who connected it lost access to the company. Waiting does not help. | Ask the customer to [reconnect](webhooks.md#reconnect-a-customer). |
| `index_too_large` | The company has more customers than an index holds. | Show the caller without a match. |
| `category_not_supported` | Lookup does not support this provider yet. | Show the caller without a match. |
| `not_enabled` | Lookup is switched off. | Show the caller without a match. |

Treat a `reason` you do not know like `index_too_large`; when `retry_after` is
set, look up again after that many seconds.

`matched_on` says which input matched (`kind` and its position, `index`) and
where: the customer's own field (`record`), a contact person of the customer
(`sub_record`) or a sub-customer billed with it (`sub_customer`).

`invalid` lists the inputs that are not a valid phone number or email address,
by position. Their values are never repeated.

### How fresh the index is

A new or changed customer in the accounting system is normally found within an
hour. The index is brought up to date while you use it: an index that has
fallen more than an hour behind answers `index_not_ready` and catches up. In the
first hour after a build finishes, a lookup can miss changes made while the
build was running.

## Summary

```text
GET /v1/context/connections/{connection_id}/records/customer/{provider_ref}/summary?tenant_id=…
```

Use the `connection_id` and `provider_ref` of a match. The summary covers every
document of the customer in the accounting system, not only the ones your app
created. `observed_at` says when it was read there.

- **Any customer.** The first request reads the accounting system and takes a
  few seconds. Requests for one connection run one after another, so several first
  requests at once take longer (about 10 seconds for eight) and some can answer
  `429 context.rate_limited`: wait `Retry-After` and ask again. For the next
  15 minutes the answer comes at once from an encrypted copy. Once that copy is
  over a minute old, `stale` is `true` and a new one is being read: show what
  you have, and ask again after a few seconds if you need the newest figures.
  An incomplete summary (see `incomplete_fields`) is not kept, so the next
  request reads the accounting system again.
- **A customer you [watch](#watches)** is always answered at once, from the
  summary we keep. If something may have changed since, `stale` is `true`: show
  it as last known. Your request starts the read of the new one, in the
  background; until somebody asks, the old one can stay for hours. We send
  [`context.record.changed`](webhooks.md#contextrecordchanged) when it is there.

```json
{
  "connection_id": "conn_example_1",
  "provider_key": "quickbooks",
  "category": "accounting",
  "record_type": "customer",
  "provider_ref": "58",
  "display_name": "Maple Dental",
  "company_name": "Maple Dental Inc.",
  "emails": ["ana@example.com"],
  "phones": ["+14165550123"],
  "active": true,
  "parent_ref": null,
  "included_sub_records": [],
  "url": "https://app.example.com/customer/58",
  "sequence": 1766300000000,
  "provider_updated_at": "2026-12-20T16:02:11.000Z",
  "observed_at": "2026-12-21T10:20:00.000Z",
  "stale": false,
  "incomplete_fields": [],
  "accounting": {
    "currency": "CAD",
    "balance": "1250.00",
    "overdue_balance": "450.00",
    "unapplied_credit": "0.00",
    "open_invoice_count": 2,
    "open_invoices": [
      {
        "provider_ref": "901",
        "number": "INV-1042",
        "issue_date": "2026-11-01",
        "due_date": "2026-12-01",
        "total_amount": "450.00",
        "balance": "450.00",
        "currency": "CAD",
        "status": "overdue",
        "url": "https://app.example.com/invoice/901",
        "online_url": null
      },
      {
        "provider_ref": "944",
        "number": "INV-1077",
        "issue_date": "2026-12-10",
        "due_date": "2027-01-09",
        "total_amount": "800.00",
        "balance": "800.00",
        "currency": "CAD",
        "status": "open",
        "url": "https://app.example.com/invoice/944",
        "online_url": null
      }
    ],
    "last_payment": { "date": "2026-11-18", "amount": "300.00" },
    "last_invoice": {
      "provider_ref": "944",
      "number": "INV-1077",
      "issue_date": "2026-12-10",
      "total_amount": "800.00"
    }
  }
}
```

- **Amounts** are decimal strings in `accounting.currency`. A negative
  `balance` means the customer is in credit. When a customer has open documents
  in several currencies (Xero), the totals and `accounting.currency` are
  `null`; each open invoice carries its own currency.
- **`url`** opens the customer or invoice in the accounting system. QuickBooks
  fills it; it is `null` on Xero. **`online_url`**, the page your customer's
  client can open, may be `null` too.
- **`last_invoice`** can be a voided invoice, with `total_amount` `0.00`.
- **`open_invoices`** lists up to 5, oldest due date first.
  `open_invoice_count` counts them all.
- **`active`** is `false` when the customer was made inactive in the accounting
  system. QuickBooks does that when a user deletes a customer.
- **`incomplete_fields`** lists what could not be read completely, by path (for
  example `accounting.unapplied_credit`). Show such an amount as unknown, never
  as zero.
- **`included_sub_records`** lists the sub-customers billed with this customer
  whose documents are part of the amounts.
- **`stale`** is `true` when a watched customer may have changed since
  `observed_at`. Show the summary as last known; an update is coming. It is
  `false` when we know of no change. We learn of most changes within minutes,
  and of all within about two hours on QuickBooks and four on Xero (see
  [watches](#watches)).
- **`sequence`** only grows for a connection. When two summaries arrive out of
  order, keep the one with the higher `sequence`; when they are equal, the one
  with the later `observed_at`, and when that is equal too, the later answer: the
  same summary can come back with `stale` `true`.

## Watches

A watch names a customer you want to hear about. When it changes in the
accounting system, we send
[`context.record.changed`](webhooks.md#contextrecordchanged) to your webhook
(add the event to the webhook's list first). The routes are:

- `PUT /v1/context/connections/{connection_id}/watches/customer/{provider_ref}`
  with the body `{"tenant_id": "..."}` starts a watch. It answers the
  connection's `sequence`. Start the watch first and read the summary second,
  so no change in between is missed.
- `DELETE` on the same path, with `tenant_id` in the query, ends it.
- `GET /v1/context/connections/{connection_id}/watches?tenant_id=...` lists
  them, up to 500 a page (`limit`), with `next_cursor`.

A connection can have 25,000 watched customers. A watch ends by itself when
the customer is merged into another, deactivated or deleted, and when the
connection is disconnected or moves to another company. A reconnect to the
same company keeps it.

The first summary is read in the background as soon as the watch starts.

On each event, read the customer's [summary](#summary) again. If that answer is
`stale`, one more event follows when the new summary is there. An event comes
when the customer record, or one of its invoices, payments, credits or
refunds, was added, changed or deleted. A change to a sub-customer billed with
the customer counts too. A deleted document sends an event when it was open or
the latest in a summary you read, or changed, since you started the watch. Any
other deletion that changes the customer's balance sends one within about a
day. Other events normally
arrive within a few minutes. When the accounting system does not tell us about
the change itself, they arrive within about two hours on QuickBooks and four on
Xero; on Xero, count on that in production for now. Until we read a change, a
watched customer's summary can show the older figures with `stale` `false`.

### Catch up after missed events

`GET /v1/context/connections/{connection_id}/changes?tenant_id=...&since=...`
lists the watched customers that changed since a point, each once with its last
change. Use it when your webhook was down.

```json
{
  "connection_id": "conn_example_1",
  "category": "accounting",
  "changes": [
    {
      "record_type": "customer",
      "provider_ref": "58",
      "sequence": 1766300000001,
      "change": "updated",
      "merged_into": null,
      "changed_at": "2026-12-22T10:15:02.118Z"
    }
  ],
  "next_since": "1766300000001",
  "has_more": false
}
```

- **`since`** is the last `next_since` you stored. The first time, send a UTC
  time before you went away, such as `2026-12-22T10:00:00Z`, or the `sequence`
  a watch started with. Do not send the `sequence` of the last event you
  handled: an earlier event of another customer may be the one you missed.
- **`next_since`** is what you send the next time. While `has_more` is `true`,
  read again with it at once. A page holds 100 changes, up to 500 with `limit`.
- **Customers that were merged, deactivated or deleted** stay listed for 30
  days. If you were away longer, compare your list with
  [`GET .../watches`](#watches).
- A watch started after `since` is listed as `updated`.

## New customers

When a customer is added in the accounting system, we send
[`context.record.created`](webhooks.md#contextrecordcreated). A phone number or
email address that matched nobody may match now, so look it up again. You need
no watch, only a lookup on the connection in the last 30 days.

## What works on a connection

`GET /v1/context/connections/{connection_id}/capabilities?tenant_id=...` says
what you can use on a connection now. It makes no call to the accounting system.

- **`lookup.by_phone`**, **`lookup.by_email`**, **`summary`** and
  **`change_events`** each have `available`, and a `reason` when it is `false`:
  `not_supported` (the provider cannot), `not_enabled` (switched off),
  `not_connected`, `reconnect_required`, `index_too_large` or
  `provider_unavailable` (the accounting system does not answer now; ask again in
  a few minutes). While it does not answer, `lookup` stays available on an index
  that is ready. Treat a reason you do not know as not available.
- **`summary.fields`** names each field of the summary's `accounting` block, and
  `url`. `false` means the provider never fills it, so hide it.
- **`change_events.usual_delay_seconds`** is how long an event usually takes
  when the accounting system tells us about the change, and
  `max_delay_seconds` how long it takes when it does not.
- **`index`** has the `status` (`none` until the first lookup), the number of
  customers, of phone numbers and emails it can match, and of phone numbers it
  cannot match because they are not valid.

## Errors

| Error | What to do |
| --- | --- |
| `400 request.validation_failed` | Fix the request: a field is missing, unknown or out of range (more than 10 phone numbers, a `default_region` that is not two capital letters). |
| `400 context.invalid_input` | Fix the request: a lookup with no phone or email, a `default_region` that is not a known country, or a `since` that is no `sequence` or UTC time. |
| `403 operation_not_enabled`, `403 tenant_operation_not_enabled` | Summaries, or watches, are switched off. Show the match without a summary; try the watch again later. |
| `404 context.connection_not_found` | Use the `connection_id` of a lookup result of the same tenant. |
| `404 context.record_not_found` | The customer is no longer there (merged into another, for example). Look the phone number or email address up again. A watch also answers this for a customer added moments ago: wait for [`context.record.created`](webhooks.md#contextrecordcreated), then start it. |
| `409 context.index_not_ready` | A watch needs the connection's index. Look the customer up, wait for [`context.index.ready`](webhooks.md), then start the watch again. |
| `409 context.index_too_large` | The connection has more than 100,000 customers, so none can be watched. |
| `409 context.watch_limit_reached` | The connection has 25,000 watched customers. End watches you no longer need. |
| `409 context.reconnect_required` | The accounting system no longer accepts the connection. Waiting does not help: ask the customer to [reconnect](webhooks.md#reconnect-a-customer). |
| `422 context.category_not_supported` | This provider has no summary, or no watches, yet. Show the match without them. |
| `429 context.rate_limited` | Wait for `Retry-After`, then ask again. |
| `503 context.provider_unavailable` | Ask once more. If it repeats, show the match without a summary. |

Lookup and summary only read, and starting or ending a watch twice changes
nothing more, so it is always safe to send a request again.

## SDK

The PHP SDK and Laravel package have the `Context` client from 1.20.0, and
`watch()`, `changes()`, `capabilities()` and the two events from 1.21.0. The
TypeScript and Python clients are not published yet.

PHP (Laravel: `IntegrationRuntime::context()`):

```php
$context = new Context($client);
$answer = $context->lookup($tenantId, phones: ['+14165550123'], defaultRegion: 'CA');
foreach ($answer['results'] as $result) {
    if ($result['status'] === 'matched') {
        $summary = $context->summary(
            $tenantId,
            $result['connection_id'],
            $result['matches'][0]['provider_ref'],
        );
    }
}
```

TypeScript:

```ts
const context = new Context(client);
const answer = await context.lookup(tenantId, { phones: ["+14165550123"] });
const result = answer.results.find((r) => r.status === "matched");
const match = result?.matches[0];
if (result && match) {
  const summary = await context.summary(tenantId, result.connection_id, match.provider_ref);
}
```

Python:

```python
context = Context(client)
answer = context.lookup(tenant_id, phones=["+14165550123"])
for result in answer["results"]:
    if result["status"] == "matched":
        summary = context.summary(
            tenant_id, result["connection_id"], result["matches"][0]["provider_ref"]
        )
```

Watches: `watch()`, `unwatch()` and `watches()`. Watch first, then read the
summary, and read it again on each change event. PHP (Laravel):

```php
$context = IntegrationRuntime::context();
$context->watch($tenantId, $connectionId, $providerRef);
$summary = $context->summary($tenantId, $connectionId, $providerRef);

// A listener for the Laravel package's event
public function handle(ContextRecordChanged $event): void
{
    // Skip an event whose $event->sequence is not higher than the last one
    // you handled for this customer: events can repeat or arrive late.
    if ($event->watchEnded()) {
        // merged, deactivated or deleted: stop showing the customer
        return;
    }
    // your own job, which reads the summary again
    RefreshCustomerCard::dispatch($event->tenantId, $event->connectionId, $event->providerRef);
}
```

`watch()` and `unwatch()` take the same arguments in TypeScript and Python.
`watches()` returns one page; pass `next_cursor` back until it is null:

- PHP: `$context->watches($tenantId, $connectionId, cursor: $next)`
- TypeScript: `context.watches(tenantId, connectionId, { cursor: next })`
- Python: `context.watches(tenant_id, connection_id, cursor=next)`

`changes()` takes the last `next_since` you stored, or a date:

- PHP: `$context->changes($tenantId, $connectionId, $since)`
- TypeScript: `context.changes(tenantId, connectionId, since)`
- Python: `context.changes(tenant_id, connection_id, since)`

`capabilities()` takes the tenant and the connection in all three. In Laravel,
listen for `ContextRecordCreated` to hear of new customers.

## What we store

When your app uses customer lookup on a QuickBooks or Xero connection, Integration Engine keeps a lookup index for that connection:

- **The index never holds phone numbers or email addresses.** It holds only a keyed hash (HMAC-SHA256) of each one. The key is random, belongs to that one connection, and is itself stored encrypted. Without the key, a hash cannot be turned back into the phone number or email, even by trying every possible number.
- **Customer display names** are stored encrypted (AES-256-GCM), so a lookup can answer without calling QuickBooks or Xero.
- **Summaries** your app reads (the customer's name, phone numbers, email addresses, balance, open invoices, last payment and last invoice) are kept encrypted (AES-256-GCM) for up to 15 minutes after they were read from QuickBooks or Xero, so repeat reads during a call answer at once. While your app keeps asking, a newly read summary replaces the older one. After that it is deleted.
- **Summaries of watched customers** are stored encrypted (AES-256-GCM) while your app watches the customer.
- Each record also keeps its QuickBooks or Xero id, whether it is active, its parent customer, and when it last changed in the accounting system.

Every stored item is tied to your app, the customer (tenant) and the connection. Another app, another tenant, or another connection cannot read it, and an encrypted value cannot be opened under another company.

### When it is built and deleted

- The index is built only after your app's first lookup on a connection.
- It is deleted within 24 hours after the connection is disconnected, or when it connects to a different company.
- It is deleted after 30 days with no lookup and no watched customer.

### What we never do

- We never write to QuickBooks or Xero for this feature. Every call is a read.
- We never put phone numbers, emails, names or summaries in logs, job records, audit rows or analytics. Those carry counts only.
