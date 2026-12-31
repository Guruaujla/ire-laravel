# Calendar API

The provider-neutral Calendar API reads a person's calendars and events,
writes events (with the provider's own video link if you ask) and reads when
people are busy.
Each staff member connects their own calendar once; your code is the same for
every provider: Google Calendar first, then Microsoft Outlook. Any app can use
any calendar provider that is enabled for it; nothing is tied to one product.

> Google Calendar reads, event writes and free/busy are live.
> `GET /v1/calendar/providers` shows what a provider supports
> (`capabilities`) and what is switched on for your app
> (`operations_enabled`).

## Steps

1. Sign every `/v1` request. Use an SDK: PHP (`Calendar`) or the Laravel
   package (`IntegrationRuntime::calendar()`).
2. Register or resolve the runtime `tenant_id` (`POST /v1/tenants`).
3. Connect one person's calendar: `POST /v1/connections/connect-session` with
   `provider_key` `google-calendar` and `principal_ref`, your own id for that
   person (for example your user id), and optionally `principal_label`, the
   name your users know them by. Send the person to `authorize_url`.
   Store the returned `session_id` against the person. When they come back,
   read `GET /v1/connections/connect-session/{session_id}` from your server;
   when it says `completed`, store its `connection_id` for them. The
   `connection_id` in the first answer is only reserved for that attempt: if
   the person starts twice, each attempt has its own id, and the one they
   finish first is the connection. The other session stays `pending` and then
   becomes `expired`, so do not wait for it.
4. `GET /v1/calendar/providers?tenant_id=…` lists each calendar provider's
   capabilities and the tenant's calendar connections (with `status`), with their
   `principal_ref`, `principal_label` and what the person allowed
   (`granted_capabilities`, `consent`).
5. Read the person's calendars, then a calendar's events over a window.
6. Write events with `POST /v1/calendar/operations`, and read free/busy with
   `POST /v1/calendar/freebusy`.

Connecting the same `principal_ref` again (for example after the person
disconnected, or Google stopped honouring the grant) reconnects the same
`connection_id`. While a connection is connected, or only needs a reconnect,
it stays bound to its Google account: signing in with a different Google
account fails (the person returns to your `return_url` with `status=failed`
and `reason=principal_mismatch`). To switch a person to another Google
account, disconnect first, then connect again with the same `principal_ref`
and sign in with the other account: the same `connection_id` now uses that
account. Events written with the old account can no longer be changed through
it (`calendar.account_changed`). If the other Google account is already
connected for another person in the tenant, the connect fails with
`reason=grant_already_exists`. `principal_ref` is required for `google-calendar` and
refused for other providers (`400 connect.principal_ref_invalid`).

To disconnect a person's calendar, send
`POST /v1/connections/{id}/disconnect` with `provider_key` `google-calendar`
and the connection's `provider_account_id`. `GET /v1/calendar/providers`
lists every calendar connection with its `status` and `provider_account_id`,
including ones that need a reconnect (`provider_account_name` is `null`: the
permissions asked for do not include the address); store the value when the person
connects so a retried disconnect does not depend on it. The runtime
deletes its tokens; it never revokes the person's Google consent, because the
same Google account may be connected through another app.

## Tell people's calendars apart

A customer with ten staff has ten `google-calendar` connections. Each one
carries your `principal_ref` and, if you sent one, your `principal_label`
(1-120 characters, for example `Dr. Patel, front desk`). Both appear in
`GET /v1/calendar/providers`, on `GET /v1/connections` and
`GET /v1/connections/{id}` (with the calendar's `provider_account_id`), and in
the developer portal's Connections table, which can filter by provider and
pages 50 at a time. A later connect with a new `principal_label` replaces it;
a connect without one keeps the stored label. Send a display name only, never
an email address or other sensitive data. `principal_label` is refused for
providers that are not per person (`400 connect.principal_ref_invalid`).

## Check what the person allowed

Google's consent screen lets the person untick a permission. The connection
still connects, but a read, write or free/busy that needs the missing
permission answers `403 calendar.insufficient_scopes`. Check right after
the person returns from consent: each connection in
`GET /v1/calendar/providers` has

| Field | Meaning |
|---|---|
| `granted_capabilities` | `read_calendars`, `read_events`, `write_events`, `free_busy`: `true` when the person allowed it. `null` when unknown (for example before consent completes); do not treat `null` as refused |
| `consent` | `full` (the person allowed everything your app's scopes can use), `partial` (at least one of those is not allowed), or `null` (unknown) |

On `partial`, tell the person what is missing and send them through
connect-session again with the same `principal_ref`, asking them to leave
every box ticked.

## Capabilities

Each provider in `GET /v1/calendar/providers` has:

| Field | Meaning |
|---|---|
| `read_calendars` | `GET .../calendars` is supported |
| `read_events` | `GET .../events` is supported |
| `event_modes` | The `mode` values `GET .../events` accepts |
| `write_events` | `event.create`, `event.update` and `event.delete` are supported |
| `free_busy` | `POST /v1/calendar/freebusy` is supported |
| `conference` | `event.create` can add the provider's own video link (Google Meet) |
| `conference_removable` | `event.update` can take the video link off (`conference: {"remove": true}`) |
| `silent_attendee_writes` | The provider can write an event with guests without emailing them (`send_updates: "none"`). When `false`, a write that touches guests must send `send_updates: "all"`, or it is refused with `422 calendar.capability_unsupported` before anything is sent |
| `personal_accounts` | Whether a personal (non-business) account can connect |
| `max_page_size` | The largest `page_size` a read accepts |
| `max_window_days` | The longest `from`..`to` window an events read accepts |

Next to `capabilities`, each provider has `operations_enabled`
(`calendars.read`, `events.read`, `event.create`, `event.update`,
`event.delete`, `freebusy.read`): the operations switched on for your app now.
An operation not listed answers `403 calendar.operation_disabled`. `enabled` is
`true` only when the provider is set up for your app and both reads are on.

## Read calendars

```http
GET /v1/calendar/connections/{connection_id}/calendars?tenant_id=…&page_size=100
```

```json
{
  "connection_id": "0193…",
  "calendars": [
    {
      "calendar_id": "anna@example.com",
      "name": "Anna Smith",
      "primary": true,
      "access_role": "owner",
      "timezone": "America/Toronto",
      "color": "#9fe1e7"
    }
  ],
  "next_cursor": null
}
```

`page_size` and `cursor` work as in [Read events](#read-events).

Every calendar the person can see is listed, and any of them may be read.
The provider decides access; there is no selection step.

## Read events

```http
GET /v1/calendar/connections/{connection_id}/events?tenant_id=…
    &calendar_id=primary&from=2026-12-01T00:00:00-05:00&to=2026-12-08T00:00:00-05:00
```

| Query | Meaning |
|---|---|
| `calendar_id` | A `calendar_id` from `.../calendars`; default `primary` (the person's own) |
| `from`, `to` | Both required. RFC 3339 with an offset; `from` inclusive, `to` exclusive, at most 366 days apart |
| `mode` | `occurrences` (default): each occurrence of a repeating event is its own item, in start order. `series`: each series once with its `recurrence` lines, plus its changed or cancelled occurrences |
| `page_size` | 1 to `max_page_size` (250 for Google); default 100 |
| `limit` | The page size under the name the other APIs use, 1 to 100; default 100. `page_size` keeps working; send one of them |
| `cursor` | The previous page's `next_cursor`, sent with the same `calendar_id`, `from`, `to` and `mode` |

Each event:

| Field | Meaning |
|---|---|
| `event_id`, `calendar_id` | The provider's ids |
| `status` | `confirmed`, `tentative` or `cancelled` (a deleted or cancelled occurrence; remove it from your copy) |
| `title`, `description`, `location` | As the provider holds them; `null` when empty |
| `start`, `end` | `{date_time, date, timezone}`: `date_time` (RFC 3339) for a timed event, `date` (YYYY-MM-DD) for an all-day one. `end` is exclusive. `date_time` is an instant written in the event's own `timezone` offset (so its wall clock is the local time in that zone); compare instants, never the text |
| `all_day`, `timezone` | |
| `show_as` | `busy` or `free` |
| `visibility` | `default`, `public`, `private` or `confidential` |
| `organizer`, `attendees[]` | Email, name; attendees add `optional`, `response_status` (`needs_action`, `accepted`, `declined`, `tentative`), `organizer`, `resource` (a room) |
| `recurring_event_id` | For one occurrence of a repeating event: the series' `event_id` |
| `recurrence` | In `mode=series`: the series' RRULE, EXRULE, RDATE and EXDATE lines |
| `conference_url` | The event's video link (Google Meet, Teams) when it has one |
| `web_url` | The provider's own page for the event |
| `external_ref` | Your `external_ref` on an event written through the runtime; `null` otherwise |
| `ical_uid`, `created_at`, `updated_at` | |

Reads are live from the provider and never stored by the runtime.

## Write events

```http
POST /v1/calendar/operations
```

```json
{
  "tenant_id": "…",
  "operation": "event.create",
  "connection_id": "0193…",
  "idempotency_key": "booking-42-create",
  "send_updates": "all",
  "event": {
    "external_ref": "booking-42",
    "calendar_id": "primary",
    "title": "Consultation",
    "start": { "date_time": "2026-12-01T10:00:00-05:00" },
    "end": { "date_time": "2026-12-01T10:30:00-05:00" },
    "timezone": "America/Toronto",
    "attendees": [{ "email": "client@example.com", "name": "Sam Lee" }],
    "conference": { "create": true }
  }
}
```

Every write names the event by your own `external_ref` (1 to 128
characters), unique per calendar connection.

| Operation | Body | Effect |
|---|---|---|
| `event.create` | `event`: `external_ref`, `title`, `start`, `end`, and optionally `calendar_id` (default `primary`), `timezone`, `description`, `location`, `attendees`, `visibility`, `show_as`, `conference` | Creates the event |
| `event.update` | `external_ref`, `changes`: any of the create fields except `external_ref` and `calendar_id` | Sets those fields (absolute values; the last write wins) |
| `event.delete` | `external_ref` | Deletes the event |

Fields:

| Field | Meaning |
|---|---|
| `start`, `end` | `{"date_time": RFC 3339 with offset}` for a timed event, or `{"date": "YYYY-MM-DD"}` (a real date) for an all-day one; both the same kind, `end` after `start` (exclusive). On update, send both together. More than 3 fraction digits are cut to milliseconds |
| `timezone` | IANA name the platform knows, for example `America/Toronto`. An update that moves a timed event without `timezone` keeps the event's own zone. A start or end whose local time in the zone happens twice (the hour repeated when daylight saving ends) is refused with `400 request.validation_failed` before anything is sent: `errors[]` names the field and the instants it could mean |
| `attendees` | Up to 100 `{email, name?, optional?}` |
| `visibility` | `default`, `public` or `private` |
| `show_as` | `busy` or `free` |
| `conference` | `{"create": true}`: the provider adds its own video link (Google Meet); read it as `event.conference_url`. On an update of an event that already has a link, the link is kept (guests keep the one they were sent). `{"remove": true}` (update only): takes the link off, where `conference_removable` is `true` |
| `send_updates` | `none` (default): no emails. `all`: the provider emails the guests. Where `silent_attendee_writes` is `false`, a write that touches guests needs `all` |

The answer is the operation status. The runtime waits up to about 10 seconds
for the provider: `200` when the operation finished (check `status` and
`error`), otherwise `202`; poll `polling_url`
(`GET /v1/calendar/operations/{job_id}?tenant_id=…`) until `status` is
`completed`, `failed`, `dead_lettered`, `cancelled` or `manually_resolved`.

```json
{
  "job_id": "0194…",
  "operation": "event.create",
  "event_ref": "0194…",
  "external_ref": "booking-42",
  "connection_id": "0193…",
  "provider_key": "google-calendar",
  "status": "completed",
  "idempotent_replay": false,
  "polling_url": "/v1/calendar/operations/0194…?tenant_id=…",
  "error": null,
  "delete_result": null,
  "written_event": {
    "event_ref": "0194…",
    "external_ref": "booking-42",
    "connection_id": "0193…",
    "provider_key": "google-calendar",
    "calendar_id": "primary",
    "status": "active",
    "write_in_progress": false,
    "event": { "event_id": "ir…", "conference_url": "https://meet.google.com/abc-defg-hij", "…": "…" },
    "fields_ignored": [],
    "snapshot_truncated": false,
    "created_at": "2026-11-24T15:00:00.000Z",
    "updated_at": "2026-11-24T15:00:01.000Z"
  }
}
```

- `written_event.status`: `creating`, `active`, `deleted` or `failed` (the
  create did not happen: create it again with a new `idempotency_key`).
- `written_event.event` is the event as the provider's last answer showed it
  (the same shape as an events read), `null` until the create finishes and
  `null` again once its content was erased (see [Privacy](#privacy) below;
  `status` and the ids stay).
- `fields_ignored` lists fields the provider did not apply: a `timezone`
  change sent without new times, `start` or `end` when the provider's answer
  shows another instant than the one sent, or `conference` when a video link
  was asked for and is missing (or asked off and still there). A field in
  `fields_ignored` was not applied as sent: read the event and decide. New
  values may be added to this list; treat an unknown one as "not applied".
- `snapshot_truncated` is `true` when the stored `event` was shortened to
  fit (a very large guest list). The write itself is complete; read the full
  event with `GET /v1/calendar/connections/{id}/events`.
- A finished `event.delete` has `delete_result.already_gone`: `true` when the
  event was already gone at the provider. The deleted event reads with
  `event.status` `cancelled`.
- `error` (`code`, `provider_detail`, optional `message`) is set on a failed
  operation. Switch on `code`; it is always one of the codes in the table
  below (a provider reason with no code of its own is
  `calendar.provider_error`). `provider_detail` is opaque diagnostic text for
  support: log it, never switch on it.

### Failed writes

| Code | Disposition | SDK decision | Cause | What to do |
|---|---|---|---|---|
| `calendar.create_uncertain` | terminal | `review_and_resubmit` | The provider did not confirm the create (a server error or a lost answer); the event may exist. | Create it again with a new idempotency_key: the event is read back first, so it is never duplicated. |
| `calendar.update_uncertain` | terminal | `review_and_resubmit` | The provider did not confirm the update (a server error or a lost answer); it may have been applied. | Read the event; send the update again with a new idempotency_key if it is still needed. |
| `calendar.delete_uncertain` | terminal | `review_and_resubmit` | The provider did not confirm the delete (a server error or a lost answer); it may have been applied. | Send the delete again with a new idempotency_key; a delete of an event that is gone succeeds. |
| `calendar.event_gone` | terminal | `review_and_resubmit` | The event was deleted in the calendar itself (the provider answers it as gone or cancelled). | The event was deleted in the calendar itself; create a new event under a new external_ref if it is still needed. |
| `calendar.event_id_conflict` | terminal | `review_and_resubmit` | The provider holds another event under the id the runtime chose for this event. | Create the event under a new external_ref; report it to the runtime operator if it repeats. |
| `calendar.calendar_not_found` | terminal | `fix_request` | The person has no calendar with this calendar_id, or cannot see it. | Use a calendar_id the person has, then send the write with a new idempotency_key. |
| `calendar.calendar_read_only` | terminal | `fix_request` | The person can read this calendar but not write to it (provider 403 requiredAccessLevel or forbidden). | Write to a calendar the person can edit, or ask them for edit access, then send with a new idempotency_key. |
| `calendar.insufficient_scopes` | terminal | `fix_setup` | The person did not grant the calendar write permission on the consent screen. | Reconnect and grant the required scope. |
| `calendar.connection_not_active` | terminal | `fix_setup` | The provider refused the connection's token during the write, or the connection now holds another account. | Ask the person to reconnect (same principal_ref), then send the write with a new idempotency_key. |
| `calendar.operation_disabled` | terminal | `ask_operator` | The write operation was switched off by the runtime operator after admission. | The write is switched off; ask the runtime operator. |
| `calendar.rate_limit_exhausted` | terminal | `review_and_resubmit` | The provider throttled the write (HTTP 429 or a 403 rate reason) or refused it for a daily usage limit. Nothing was written; the runtime does not send it again by itself. | Nothing was written. Send the write again later (after the wait in message, when there is one) with a new idempotency_key. |
| `calendar.provider_unavailable` | bounded-retryable | `retry_same_request` | The provider or the runtime was temporarily unavailable; the runtime retries within its budget. | While the job runs the runtime retries; once the job has ended, send the write again with a new idempotency_key. |
| `calendar.provider_error` | terminal | `review_and_resubmit` | The provider refused the write for a reason with no code of its own, stayed unavailable until the runtime stopped retrying, or the runtime failed it. | Read message and provider_detail (opaque diagnostic text), fix the request, then send it with a new idempotency_key. |
| `calendar.result_unverifiable` | terminal | `review_and_resubmit` | The provider answered, but its answer could not be verified as this event. | Read the event, then send the write again with a new idempotency_key if it is still needed. |

`bounded-retryable` codes show only while the job still runs (`status` not
yet final); a finished job never ends with them.

The runtime never sends a write again by itself: one job makes one provider
call, and `POST /v1/sync-jobs/{id}/replay` refuses calendar jobs
(`409 sync_job.not_replayable`). When a job failed, send the write again with a new `idempotency_key`.
That is safe for every write:

- A throttle or usage limit (HTTP 429, or a 403 rate-limit or daily-limit
  reason) wrote nothing: the job ends `calendar.rate_limit_exhausted` at
  once, and `message` names the provider's wait when it sent one. Send the
  write again after it.
- A server error or a lost answer ends `calendar.create_uncertain`,
  `calendar.update_uncertain` or `calendar.delete_uncertain`. A create sent
  again with a new key reuses the same provider event id, so an event the
  first create did make is read back and linked, never duplicated. A delete
  sent again of an event that is already gone completes (`already_gone`
  `true`). An update sets absolute values, so sending it again is safe.

A job that ends because of the person's own calendar or connection
(`calendar.calendar_read_only`, `calendar.calendar_not_found`,
`calendar.event_gone`, `calendar.insufficient_scopes`,
`calendar.connection_not_active` after the token was refused, or
`calendar.rate_limit_exhausted`) still has `status` `dead_lettered`, but it
needs no runtime operator: fix the request and send it again.

Retrying after a lost answer: send the same body with the same
`idempotency_key`. It replays the same operation (`idempotent_replay`
`true`) and never writes twice. The same key with a different body is
`409 calendar.idempotency_conflict`. A create that may have reached the
provider is never duplicated: the next create of that `external_ref` (new
key) finds and links the event the earlier attempt made.

One write per event runs at a time; another write meanwhile is
`409 calendar.event_busy` (`written_event.write_in_progress` is `true`).

### Webhook when a write finishes

Every write is a sync job, so a [webhook](webhooks.md#sync_job) that receives
`sync_job.*` events is told when it ends:

| Write outcome | Event | `data.sync_job` |
| --- | --- | --- |
| `completed` | `sync_job.completed` | `status: "completed"`, `last_error_code: null` |
| `dead_lettered` | `sync_job.dead_lettered` | `status: "dead_lettered"`, `last_error_code` is the job's own error code (see below) |

- The job id is the write's `job_id`. Read the result with
  `GET /v1/calendar/operations/{job_id}?tenant_id=…`: the webhook carries no
  calendar event and `external_object_id` is `null`.
- `operation_key` names the provider and the write: `google-calendar.event.create`,
  `google-calendar.event.update` or `google-calendar.event.delete`.
  `object_type` is `calendar_event`.
- `last_error_code` is the sync job's raw code, not always the write's public
  `error.code`. For example, `calendar.provider_refused` is reported by the
  operation read as `calendar.provider_error`. Read the operation before you
  decide what to do.
- The event is also sent for a write that already answered `200` inline.
- `sync_job.failed` is never sent: a failed write is reported once, as
  `sync_job.dead_lettered`.
- Delivery is best effort. Keep polling the `polling_url` as the fallback for a
  write you are waiting on.

## Read a written event

```http
GET /v1/calendar/connections/{connection_id}/written-events/{external_ref}?tenant_id=…
```

The `written_event` body above, as stored after the last write through this
API (no provider call). For changes made in the calendar itself, read
`GET .../events`.

## Free/busy

```http
POST /v1/calendar/freebusy
```

```json
{
  "tenant_id": "…",
  "from": "2026-12-01T09:00:00-05:00",
  "to": "2026-12-01T17:00:00-05:00",
  "connections": [
    { "connection_id": "0193…" },
    { "connection_id": "0195…", "calendar_ids": ["primary", "team@example.com"] }
  ]
}
```

Up to 20 connections, each with up to 50 `calendar_ids` (default `primary`,
the person's own); the window is at most 62 days.

```json
{
  "from": "2026-12-01T09:00:00-05:00",
  "to": "2026-12-01T17:00:00-05:00",
  "connections": [
    {
      "connection_id": "0193…",
      "calendars": [
        {
          "calendar_id": "primary",
          "busy": [{ "start": "2026-12-01T15:00:00Z", "end": "2026-12-01T16:00:00Z" }],
          "error": null
        }
      ],
      "error": null
    }
  ]
}
```

Everything in the window outside `busy` is free. A connection that cannot be
read has `error` (`code`, `title`; for example
`calendar.connection_not_active`) and no calendars; a calendar the provider
cannot report has `error` `not_found` or `unavailable`. Either way treat that
time as unknown, never as free. Free/busy is read live and never stored.

## Errors

Switch on `code`, never on the title.

| Status | Code | What to do |
|---|---|---|
| 400 | `calendar.invalid_query` | Fix `calendar_id`, `from`, `to`, `mode`, `page_size` or `limit`; for free/busy the window (at most 62 days) or `connections` |
| 400 | `calendar.invalid_cursor` | Send the cursor with the same query, or start again without it |
| 400 | `calendar.request_rejected` | The provider refused the window or page token; start again without `cursor` |
| 400 | `request.validation_failed` | A request body that does not match the documented shape (a missing or unknown field, a wrong type, a date that does not exist, an unknown time zone, `end` not after `start`, a time in a daylight-saving change of `timezone`), or an unknown or repeated query parameter; fix it and send each documented parameter at most once |
| 400 | `connect.principal_ref_invalid` | `principal_ref` is required for `google-calendar` and refused for other providers |
| 403 | `calendar.insufficient_scopes` | The person did not allow calendar access on the consent screen: ask them to reconnect and allow it |
| 403 | `calendar.operation_disabled` | The read is switched off; ask the runtime operator |
| 403 | `calendar.provider_not_configured` | The provider is not set up or is switched off for your app; ask the runtime operator |
| 404 | `calendar.connection_not_found` | Use a `connection_id` from `GET /v1/calendar/providers`. A connection whose person never finished consent answers this too: send them through connect-session again |
| 404 | `calendar.calendar_not_found` | The person has no such calendar, or cannot see it |
| 404 | `calendar.event_not_found` | No event with this `external_ref` was written on this connection |
| 404 | `calendar.operation_not_found` | Check the `job_id` a write returned |
| 409 | `calendar.connection_not_active` | Ask the person to reconnect (same `principal_ref`) |
| 409 | `calendar.idempotency_conflict` | The key was used for a different write; use a new key |
| 409 | `calendar.account_changed` | The connection is now another Google account than when this key was first sent; reconnect that account, or use a new key |
| 409 | `calendar.event_exists` | The `external_ref` already names an event: change it with `event.update`. If you lost the answer of your own create and its key, read `GET .../written-events/{external_ref}` and treat the create as done when `status` is `active` |
| 409 | `calendar.event_deleted` | The event was deleted; create the new one with a new `external_ref` |
| 409 | `calendar.event_busy` | Another write of this event is running; read it and retry once it finishes |
| 409 | `calendar.calendar_mismatch` | An earlier create may have reached another calendar (named in `calendar_id`); create it again there |
| 409 | `calendar.request_superseded` | This write was never admitted and another write took the event; read it, then send again with a new key if still needed |
| 422 | `calendar.capability_unsupported` | The provider does not support this operation or option (see `capabilities`: `write_events`, `conference_removable`, `silent_attendee_writes`). Nothing was sent |
| 4xx | `calendar.provider_error` | The write was refused for a reason with no code of its own; read `provider_detail`, fix and send with a new key |
| 429 | `calendar.rate_limited` | The write was not admitted: wait `Retry-After` seconds, then re-sign and retry (a write with the same key). A provider throttle after admission ends the job `calendar.rate_limit_exhausted` (see Failed writes) |
| 503 | `calendar.provider_unavailable`, `calendar.state_unavailable` | The provider or the runtime could not complete the request: retry once with a freshly signed request (a write with the same key), then escalate with the request id |

## SDK

PHP:

```php
use Ezee\IntegrationRuntime\Calendar;

$calendar = new Calendar($client);
$session = $calendar->connect($tenantId, (string) $userId, $returnUrl, $state);
// Store $session['session_id'] and redirect to $session['authorize_url'].
// On return (after checking $state):
$result = $calendar->connectResult($tenantId, $storedSessionId);
if ($result['status'] === 'completed') {
    // store $result['connection_id'] for this user
}
$providers = $calendar->providers($tenantId);
$calendars = $calendar->calendars($tenantId, $connectionId);
$page = $calendar->events($tenantId, $connectionId, [
    'calendar_id' => 'primary',
    'from' => '2026-12-01T00:00:00-05:00',
    'to' => '2026-12-08T00:00:00-05:00',
]);
foreach ($page['events'] as $event) {
    // ...
}
// $page['next_cursor'] !== null: pass it as 'cursor' with the same query,
// or use $calendar->eachEvent(...) to follow every page.

$op = $calendar->createEvent($tenantId, $connectionId, 'booking-42-create', [
    'external_ref' => 'booking-42',
    'title' => 'Consultation',
    'start' => ['date_time' => '2026-12-01T10:00:00-05:00'],
    'end' => ['date_time' => '2026-12-01T10:30:00-05:00'],
    'conference' => ['create' => true],
], 'all');
// 202: poll $calendar->operation($tenantId, $op['job_id']) until it finishes.
$meetLink = $op['written_event']['event']['conference_url'] ?? null;
$calendar->updateEvent($tenantId, $connectionId, 'booking-42-rename', 'booking-42', ['title' => 'Follow-up']);
$calendar->deleteEvent($tenantId, $connectionId, 'booking-42-cancel', 'booking-42');
$stored = $calendar->writtenEvent($tenantId, $connectionId, 'booking-42');
$busy = $calendar->freeBusy($tenantId, '2026-12-01T09:00:00-05:00', '2026-12-01T17:00:00-05:00', [
    ['connection_id' => $connectionId],
]);

$calendar->disconnect($tenantId, $connectionId, $idempotencyKey);
```

Laravel: `IntegrationRuntime::calendar()->events($tenantId, $connectionId, [...])`.

## Answers for your customers

- **"Only invited test users can connect" / "Access blocked"**: while the
  runtime's Google app is in Testing mode, only listed test accounts can
  connect, and Google ends each connection after 7 days: the person
  reconnects weekly (`status` `reconnect_required`). This ends once the Google
  app is verified.
- **"My client didn't get an invite"**: writes default to
  `send_updates: none`, so guests get no email. Send `all` when guests
  should be told.
- **"I deleted it in Google but your app still shows it"**: the written-event
  read is the runtime's last write, not a live view. Read the event's
  calendar window with `GET .../events` to see what is there now.
- **"Booking failed with a permission error"**: the person unticked a
  permission (`consent` `partial`, above). Ask them to reconnect and leave
  every box ticked.
- **"I want to use my other Google account"**: disconnect, then connect again
  with the same `principal_ref` and sign in with the other account.

## Privacy

The runtime keeps the person's tokens (encrypted), the `principal_ref` you
sent, and your `principal_label` if you sent one. It does not store calendar, event or free/busy data it reads. For an
event written through this API it keeps your `external_ref` and the event as
the provider's last answer showed it, so you can read it back. `external_ref`
also appears in the runtime's operational logs and audit rows for writes, so
use an opaque id of your own (for example a booking id), never a person's name
or email address.

That event content (title, description, location, times, attendees) is
erased 90 days after the event is deleted or its write fails, and 90 days
after the connection is disconnected. The ids stay, so a retry with the same
`external_ref` still finds the event. After that, reading the written event
returns `event: null`; the event in Google is not touched. The stored result
of each write and the copy of the request it sent are erased with it, so a
finished write still reads as finished, with no error, and
`GET /v1/sync-jobs/{id}` shows `result: {"content_redacted": true}` for its
create or update job. An active event on a connected calendar keeps its
content. To have a tenant's or a person's
calendar content erased sooner, ask support. Google's consent
screen shows the person what the app may access: calendar list (read),
events (read and write, for event writes) and free/busy.
