# Calendar API

The provider-neutral Calendar API reads a person's calendars and events.
Each staff member connects their own calendar once; your code is the same for
every provider: Google Calendar first, then Microsoft Outlook. Any app can use
any calendar provider that is enabled for it; nothing is tied to one product.

> Google Calendar reads are available. Creating, updating and deleting
> events, and free/busy, come next; `GET /v1/calendar/providers` shows what a
> provider supports today (`capabilities`) and what is switched on
> (`operations_enabled`).

## Steps

1. Sign every `/v1` request. Use an SDK: PHP (`Calendar`) or the Laravel
   package (`IntegrationRuntime::calendar()`).
2. Register or resolve the runtime `tenant_id` (`POST /v1/tenants`).
3. Connect one person's calendar: `POST /v1/connections/connect-session` with
   `provider_key` `google-calendar` and `principal_ref`, your own id for that
   person (for example your user id). Send the person to `authorize_url`.
   Store the returned `connection_id` against the person; it works once they
   finish consent.
4. `GET /v1/calendar/providers?tenant_id=…` lists each calendar provider's
   capabilities and the tenant's calendar connections (with `status`), with their
   `principal_ref`.
5. Read the person's calendars, then a calendar's events over a window.

Connecting the same `principal_ref` again (for example after the person
disconnected, or Google stopped honouring the grant) reconnects the same
`connection_id`. A connection stays bound to the Google account first
connected: reconnecting with a different Google account fails (the person
returns to your `return_url` with `status=failed` and `reason=principal_mismatch`). To move a person to another
Google account, use a new `principal_ref`. `principal_ref` is required for `google-calendar` and
refused for other providers (`400 connect.principal_ref_invalid`).

To disconnect a person's calendar, send
`POST /v1/connections/{id}/disconnect` with `provider_key` `google-calendar`
and the connection's `provider_account_id`. `GET /v1/calendar/providers`
lists every calendar connection with its `status` and `provider_account_id`,
including ones that need a reconnect; store the value when the person
connects so a retried disconnect does not depend on it. The runtime
deletes its tokens; it never revokes the person's Google consent, because the
same Google account may be connected through another app.

## Capabilities

Each provider in `GET /v1/calendar/providers` has:

| Field | Meaning |
|---|---|
| `read_calendars` | `GET .../calendars` is supported |
| `read_events` | `GET .../events` is supported |
| `event_modes` | The `mode` values `GET .../events` accepts |
| `write_events` | Creating, updating and deleting events (not yet) |
| `free_busy` | Free/busy (not yet) |
| `personal_accounts` | Whether a personal (non-business) account can connect |
| `max_page_size` | The largest `page_size` a read accepts |
| `max_window_days` | The longest `from`..`to` window an events read accepts |

Next to `capabilities`, each provider has `operations_enabled`
(`calendars.read`, `events.read`): the reads switched on for your app now. A
read not listed answers `403 calendar.operation_disabled`. `enabled` is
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
| `from`, `to` | RFC 3339 with an offset; `from` inclusive, `to` exclusive, at most 366 days apart |
| `mode` | `occurrences` (default): each occurrence of a repeating event is its own item, in start order. `series`: each series once with its `recurrence` lines, plus its changed or cancelled occurrences |
| `page_size` | 1 to `max_page_size` (250 for Google); default 100 |
| `cursor` | The previous page's `next_cursor`, sent with the same `calendar_id`, `from`, `to` and `mode` |

Each event:

| Field | Meaning |
|---|---|
| `event_id`, `calendar_id` | The provider's ids |
| `status` | `confirmed`, `tentative` or `cancelled` (a deleted or cancelled occurrence; remove it from your copy) |
| `title`, `description`, `location` | As the provider holds them; `null` when empty |
| `start`, `end` | `{date_time, date, timezone}`: `date_time` (RFC 3339) for a timed event, `date` (YYYY-MM-DD) for an all-day one. `end` is exclusive |
| `all_day`, `timezone` | |
| `show_as` | `busy` or `free` |
| `visibility` | `default`, `public`, `private` or `confidential` |
| `organizer`, `attendees[]` | Email, name; attendees add `optional`, `response_status` (`needs_action`, `accepted`, `declined`, `tentative`), `organizer`, `resource` (a room) |
| `recurring_event_id` | For one occurrence of a repeating event: the series' `event_id` |
| `recurrence` | In `mode=series`: the series' RRULE, EXRULE, RDATE and EXDATE lines |
| `conference_url` | The event's video link (Google Meet, Teams) when it has one |
| `web_url` | The provider's own page for the event |
| `external_ref` | Your `external_ref` on an event written through the runtime (event writes come next); `null` otherwise |
| `ical_uid`, `created_at`, `updated_at` | |

Reads are live from the provider and never stored by the runtime.

## Errors

Switch on `code`, never on the title.

| Status | Code | What to do |
|---|---|---|
| 400 | `calendar.invalid_query` | Fix `calendar_id`, `from`, `to`, `mode` or `page_size` |
| 400 | `calendar.invalid_cursor` | Send the cursor with the same query, or start again without it |
| 400 | `calendar.request_rejected` | The provider refused the window or page token; start again without `cursor` |
| 400 | `request.validation_failed` | An unknown or repeated query parameter; send each documented parameter at most once |
| 400 | `connect.principal_ref_invalid` | `principal_ref` is required for `google-calendar` and refused for other providers |
| 403 | `calendar.insufficient_scopes` | The person did not allow calendar access on the consent screen: ask them to reconnect and allow it |
| 403 | `calendar.operation_disabled` | The read is switched off; ask the runtime operator |
| 403 | `calendar.provider_not_configured` | The provider is not set up or is switched off for your app; ask the runtime operator |
| 404 | `calendar.connection_not_found` | Use a `connection_id` from `GET /v1/calendar/providers` |
| 404 | `calendar.calendar_not_found` | The person has no such calendar, or cannot see it |
| 409 | `calendar.connection_not_active` | Ask the person to reconnect (same `principal_ref`) |
| 429 | `calendar.rate_limited` | Wait `Retry-After` seconds, then re-sign and retry |
| 503 | `calendar.provider_unavailable`, `calendar.state_unavailable` | The provider or the runtime could not complete the read: retry once with a freshly signed request, then escalate with the request id |

## SDK

PHP:

```php
use Ezee\IntegrationRuntime\Calendar;

$calendar = new Calendar($client);
$session = $calendar->connect($tenantId, (string) $userId, $returnUrl, $state);
// Redirect to $session['authorize_url']; store $session['connection_id'].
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
$calendar->disconnect($tenantId, $connectionId, $idempotencyKey);
```

Laravel: `IntegrationRuntime::calendar()->events($tenantId, $connectionId, [...])`.

## Privacy

The runtime keeps the person's tokens (encrypted) and the `principal_ref` you
sent. It does not store calendar or event data it reads. Google's consent
screen shows the person what the app may access: calendar list (read),
events (read and write, for event writes) and free/busy.
