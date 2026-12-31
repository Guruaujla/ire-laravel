# Meetings API

The provider-neutral Meetings API creates a video meeting on a tenant's
meeting connection and gives you its join link. Your code is the same for
every provider. Google Meet works today; Microsoft Teams and Zoom are not
available yet. Any app can use any meeting provider that is enabled for it;
nothing is tied to one product.

Requests carry your own meeting id (`external_ref`) and provider-neutral
details. They never carry provider ids.

> Google Meet is available. Microsoft Teams is not available yet: it cannot be
> connected. A provider's operations are switched on after its staging run;
> until then `POST /v1/meetings/operations` answers
> `403 meetings.operation_disabled`. `GET /v1/meetings/providers` lists the
> operations switched on (`operations_enabled`), and a provider is `enabled`
> only once `meeting.create` is: show the connect button only then.

## Steps

1. Sign every `/v1` request. Use an SDK: PHP (`Meetings`) or the Laravel
   package (`IntegrationRuntime::meetings()`).
2. Register or resolve the runtime `tenant_id` (`POST /v1/tenants`).
3. Connect a meeting provider: `GET /v1/providers?tenant_id=…` lists every
   provider with `category: "meetings"`; start the connection with
   `POST /v1/connections/connect-session` and that `provider_key`.
4. `GET /v1/meetings/providers?tenant_id=…` returns each meeting provider's
   capabilities and the tenant's active meeting `connections`. Store the
   `connection_id` the tenant chose. The account's email address is in
   `provider_account_name` here; `GET /v1/connections` leaves it `null` for
   meeting connections.
5. Create the meeting and store `meeting_ref` and `meeting.join_url`.

To disconnect a meeting connection, send
`POST /v1/connections/{id}/disconnect` with its `provider_key` and the
`provider_account_id` from `GET /v1/meetings/providers` or
`GET /v1/connections/{id}` (the SDK's
`Connections::disconnect()` takes it as an argument for meeting connections).

## Capabilities

Each provider in `GET /v1/meetings/providers` has:

| Field | Meaning |
|---|---|
| `operations` | `meeting.create`, `meeting.update`, `meeting.end` (what the provider supports) |
| `fields_honored` | Which optional details the provider applies (`title`, `start`, `end`, `timezone`, `access`) |
| `updatable_fields` | Which fields `meeting.update` can change |
| `access_levels` | Which `access` values it can apply |
| `link_revocable` | Whether ending a meeting stops its link from working |
| `personal_accounts` | Whether a personal (non-business) account can connect |
| `artifacts` | What the after-meeting read returns (`recordings`, `transcripts`, `view_links`), or `null` when the provider has none |

Next to `capabilities`, each provider has `operations_enabled`: the
operations switched on for your app now. An operation listed in
`operations` but not in `operations_enabled` answers
`403 meetings.operation_disabled`. `enabled` is `true` only when the provider
is set up for your app and `meeting.create` is switched on.

On create, a detail the provider does not store (for example `title` or the
times on Google Meet) is accepted and listed in `fields_ignored`. A provider that stores no
`timezone` does not check it either, so a zone that does not exist is only
listed there. Only an
`access` level outside `access_levels` is refused, with
`422 meetings.capability_unsupported` (the problem names the `field`). On
update, a field outside `updatable_fields` is refused the same way.

## Create a meeting

```http
POST /v1/meetings/operations
{
  "operation": "meeting.create",
  "tenant_id": "tnt_…",
  "connection_id": "conn_…",
  "idempotency_key": "appointment-42:create",
  "meeting": {
    "external_ref": "appointment-42",
    "title": "Site visit",
    "start": "2026-11-20T15:00:00-05:00",
    "end": "2026-11-20T15:30:00-05:00",
    "timezone": "America/Toronto",
    "access": "trusted"
  }
}
```

Only `external_ref` is required. `start` and `end` go together. `access`:
`open` (anyone with the link), `trusted` (the organizer's organization and
invited people) or `restricted` (only invited people); the provider's default
when absent.

The answer is the operation status. `200` means it already finished
(`status: "completed"` with `meeting`, or `dead_lettered` with `error`); `202` means
it is still running: poll `GET /v1/meetings/operations/{job_id}?tenant_id=…`
(the `polling_url`).

```json
{
  "job_id": "job_…",
  "operation": "meeting.create",
  "meeting_ref": "6f1c…",
  "external_ref": "appointment-42",
  "provider_key": "google-meet",
  "status": "completed",
  "idempotent_replay": false,
  "existing_meeting": false,
  "meeting": {
    "meeting_ref": "6f1c…",
    "status": "active",
    "join_url": "https://meet.google.com/abc-defg-hij",
    "meeting_code": "abc-defg-hij",
    "dial_in": null,
    "fields_applied": ["access"],
    "fields_ignored": ["title", "start", "end", "timezone"],
    "scheduled_start": "2026-11-20T15:00:00-05:00",
    "scheduled_end": "2026-11-20T15:30:00-05:00"
  },
  "error": null,
  "warnings": []
}
```

`fields_ignored` lists details the provider accepted but did not apply.
`scheduled_start` and `scheduled_end` are the times you sent, kept even when
the provider stores no time; they tell the runtime when to look for
recordings. Send `start` and `end` for a meeting booked ahead, on every
provider. `warnings` lists `access_not_applied` when you asked for an
`access` level the provider did not apply.

### Retries and duplicates

- Resend the same body with the same `idempotency_key` after a lost response:
  you get the same operation (`idempotent_replay: true`). A different body
  under the same key is `409 meetings.idempotency_conflict`. A key that was
  answered with an existing meeting keeps that answer on retry.
- Meeting jobs cannot be replayed with `POST /v1/sync-jobs/{id}/replay`
  (`409 sync_job.not_replayable`). When a job failed, send the operation again
  with a new key; when it completed, there is nothing to send again.
- Native `POST /v1/operations/execute` refuses an `idempotency_key` that
  starts with `meetings:` (`400`); that prefix is reserved for meetings.
- One meeting per `external_ref` per tenant. A create naming an
  `external_ref` that already has a meeting (being created, active or ending)
  returns that meeting's create operation (`existing_meeting: true`) instead
  of creating another. If the first create has not been admitted yet you get
  `409 meetings.create_in_progress`; retry later. After a failed create, a new
  key creates a fresh meeting.
- An ended meeting's `external_ref` is used up: a create naming it answers
  `409 meetings.meeting_ended`. To book the appointment again, create with a
  new `external_ref` (for example `appointment-42:2`).
- A create or end whose first call never reached admission (for example it
  was refused with `operation_disabled`, or your call timed out first) holds
  the meeting for at most 2 minutes. After that, the next create, end or
  update may take it over, and retrying the first key answers
  `409 meetings.request_superseded`: read the meeting, then send again with a
  new key if it is still needed.
- If the tenant reconnected another account since a key was first sent,
  retrying that key answers `409 meetings.account_changed`; send again with a
  new key.

## Update a meeting

```http
POST /v1/meetings/operations
{
  "operation": "meeting.update",
  "tenant_id": "tnt_…",
  "connection_id": "conn_…",
  "idempotency_key": "appointment-42:update-1",
  "meeting_ref": "6f1c…",
  "changes": {
    "title": "Site visit (moved)",
    "start": "2026-11-21T10:00:00-05:00",
    "end": "2026-11-21T10:30:00-05:00",
    "access": "restricted"
  }
}
```

- `changes` needs at least one field. Each is an absolute value; a field you
  leave out stays as it is. `start` and `end` go together.
- Only fields in the provider's `updatable_fields` may change. Another field
  is refused up front with `422 meetings.capability_unsupported` (the problem
  names the `field`), and nothing is sent. `timezone` is accepted and
  reported in `fields_ignored`; an update with only `timezone` is refused.
- Only an `active` meeting can be updated. One still being created answers
  `409 meetings.meeting_not_started`: send the same request again in a few
  seconds. Any other answers `409 meetings.meeting_not_active`. Update it from the account that created it
  (`409 meetings.account_changed`).
- One write at a time per meeting. While an update is in flight, another
  update gets `409 meetings.update_in_progress`; retry once it finishes. The
  meeting shows `update_in_progress: true` meanwhile. An end takes priority
  over an update whose job has not started sending it yet (for example one
  still queued): that update then fails with `meetings.update_superseded`.
  An end sent once the update is being sent, or retried, gets
  `409 meetings.update_in_progress`; retry once it finishes.
- The answer is the operation status, as for create. Once it finished,
  `update_result` lists what this update changed (`fields_applied`) and what
  the provider did not apply (`fields_ignored`). `meeting` shows the
  meeting's `title`, `start`, `end` and `access` as the provider's answer
  showed them, never just what you sent.
- An update the provider did not confirm (timeout, 5xx, 429) is never sent
  again on that key: it fails with `meetings.update_uncertain`, and the
  meeting keeps its stored values. Send it again with a new key; that is safe
  because an update sets absolute values.
- An update whose first call never reached admission for 2 minutes may be
  taken over by an end or another update; retrying its key then answers
  `409 meetings.update_superseded`. Send it again with a new key.
- If another write takes the meeting after an update was accepted but before
  it ran, the update's operation fails with `meetings.update_superseded` and
  nothing is sent to the provider.

## End a meeting

```http
POST /v1/meetings/operations
{
  "operation": "meeting.end",
  "tenant_id": "tnt_…",
  "connection_id": "conn_…",
  "idempotency_key": "appointment-42:end",
  "meeting_ref": "6f1c…"
}
```

Only an `active` meeting can be ended. One still being created answers
`409 meetings.meeting_not_started`: send the same end again in a few seconds, or
the meeting stays open. Any other answers `409 meetings.meeting_not_active`.
Both carry `meeting_status`.
Ending a meeting that was already ended is safe: it answers `200` with the first
end's job and `existing_meeting: true`, also under a new key.

Once the end finished, `end_result.link_restricted` says whether the provider
locked the link. When it did not (Google Meet on an account that cannot
restrict access), `warnings` lists `link_still_open`: the link still works for
its previous audience, so tell your user. A Google Meet space that no longer
exists at Google is treated as ended.

### Webhook when a write finishes

Every write is a sync job, so a [webhook](webhooks.md#sync_job) that receives
`sync_job.*` events is told when it ends:

| Write outcome | Event | `data.sync_job` |
| --- | --- | --- |
| `completed` | `sync_job.completed` | `status: "completed"`, `last_error_code: null` |
| `dead_lettered` | `sync_job.dead_lettered` | `status: "dead_lettered"`, `last_error_code` is the job's own error code (see below) |

- The job id is the write's `job_id`. Read the result with
  `GET /v1/meetings/operations/{job_id}?tenant_id=…`: the event carries no
  meeting and `external_object_id` is `null`.
- `operation_key` names the provider and the write: `google-meet.meeting.create`,
  `google-meet.meeting.update` or `google-meet.meeting.end`; Teams keys start
  with `microsoft-teams.` instead.
  `object_type` is `meeting`.
- `last_error_code` is the sync job's raw code, not always the write's public
  `error.code`. For example, `operational.write_uncertain` is reported by
  the operation read as `meetings.write_uncertain`. Read the operation before you
  decide what to do.
- The event is also sent for a write that already answered `200` inline.
- `sync_job.failed` is never sent: a failed write is reported once, as
  `sync_job.dead_lettered`.
- Delivery is best effort. Keep polling the `polling_url` as the fallback for a
  write you are waiting on.

## Read a meeting

`GET /v1/meetings/connections/{id}/meetings/{meeting_ref}?tenant_id=…`
returns `status` (`creating`, `active`, `ending`, `ended`, `failed`), the join
link, meeting code and dial-in numbers, the `title`, `start`, `end` and
`access` as the provider last confirmed them (`null` when it stores none, and
for meetings created before updates shipped), `scheduled_start` and
`scheduled_end` (what you sent on create), and `update_in_progress`.

### What the runtime keeps, and for how long

A meeting's title and times (`title`, `start`, `end`, `scheduled_start`,
`scheduled_end`) are erased 90 days after the meeting ended (or its create
failed), and 90 days after the connection is disconnected. The request you
sent (which may hold the title) and the runtime's copy of it are erased 90
days after it finished. After that, reading the meeting returns those fields
as `null`; the meeting at the provider is not touched. The ids stay:
`meeting_ref`, your `external_ref`, `provider_meeting_id`, `join_url`,
`meeting_code`, `dial_in`, `access` and `status`, so a retry with the same
`external_ref` still finds the meeting and polling an old operation still
answers. An active meeting on a connected account keeps its content, and so
does a meeting whose recordings are still being checked (the first 24 hours
after it). To have a tenant's or a connection's meeting content erased
sooner, ask support. `external_ref` appears in logs and audit rows, so use an
opaque id of your own, never a person's name or email address.

## List meetings

`GET /v1/meetings/connections/{id}/meetings?tenant_id=…` returns the
connection's meetings, newest first, as stored (no provider call). A disconnected
connection still lists its meetings; an id that is not a meeting connection of
the tenant answers `404 meetings.connection_not_found`.

| Query | Meaning |
|---|---|
| `external_ref` | Only the meeting for this record of yours (find a lost `meeting_ref`) |
| `status` | Only meetings with this status |
| `limit` | 1 to 100; default 50 |
| `cursor` | The previous page's `next_cursor` |

The answer is `{ "meetings": [...], "next_cursor": "…" }`; `next_cursor` is
`null` on the last page. A meeting still `creating` or `ending` is shown as
stored; read it by `meeting_ref` to settle it. After a reconnect to another
account, list `status=active` to find the meetings the old account still
holds.

## After the meeting

`GET /v1/meetings/connections/{id}/meetings/{meeting_ref}/artifacts?tenant_id=…`
returns the meeting's recording and transcript links and when each call
started and ended:

```json
{
  "meeting_ref": "6f1c…",
  "status": "available",
  "reason": null,
  "final": true,
  "stale": false,
  "conferences": [{ "started_at": "2026-11-21T15:00:04Z", "ended_at": "2026-11-21T15:31:40Z" }],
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
  "checked_at": "2026-11-21T15:45:02Z",
  "next_check_at": null
}
```

| `status` | Meaning |
|---|---|
| `available` | At least one recording or transcript is ready |
| `pending` | A call is running, a file is still processing, the meeting is not over yet, or it ended under an hour ago and a file may still appear. Check again later |
| `none` | Nothing was recorded. `reason` is `not_recorded_or_not_permitted` (nobody recorded, or the account cannot record; Google Meet cannot tell which) `processing_timeout` (a file was still processing 24 hours after the meeting) or `not_all_calls_checked` (nothing was found, but there were more calls than one read covers) |
| `unsupported` | This provider has no recordings or transcripts read (`capabilities.artifacts` is `null`) |

- **Links only.** The runtime never downloads, stores or passes on a
  recording or transcript. Open `view_url` in a browser. Who can open it
  follows the organizer's own sharing rules at the provider (for Google Meet,
  their Drive: the organizer, the person who recorded and people in their
  organization by default; anyone else sees "request access").
- A `state` of `processing` has no `view_url` yet.
- **Stop checking once `final` is `true`.** Until then, read again at
  `next_check_at`, not on a fixed timer: it is 5 minutes away right after the
  meeting and up to 8 hours later on. Better, use the
  [webhook](#get-told-instead-of-polling) and do not poll. The runtime asks the
  provider at most once a minute per meeting and answers from its last read in
  between.
- **When an answer becomes final.** A meeting you ended through the API: when
  its files are ready, or about an hour after the last call when there are none.
  A meeting nobody ended: 24 hours after its `end` (the one you sent on create
  when the provider stores none). A meeting with no `end`: 24 hours after its
  last call, or 7 days after its create when no call was held. An answer does
  not become final while a call is running.
- **`final` is about the recordings, not the meeting.** The meeting stays
  `active` and its link keeps working until you
  [end it](#end-a-meeting).
- **Files that appear after `final`.** If the link is used again, or Google lists
  a file late, the runtime finds it for 7 days after the meeting (it looks once a
  day) and sends the webhook with stage `updated`. A read you make more than 6
  hours after the last one asks the provider again too. The answer stays `final`
  all the while, also during a new call on the same link. If you use a link again
  after its answer became final, [end the meeting](#end-a-meeting) when you are
  done: the runtime then checks it as often as any meeting that just ended, and
  for 7 days from that end.
- `stale: true` means the provider could not be asked just now (rate limit,
  outage, or the connection is not active) and this is the last answer read.
  With nothing read before, the read answers `429 meetings.rate_limited`
  (honor `Retry-After`), `409 meetings.connection_not_active` or
  `503 meetings.provider_unavailable`.
- A meeting still `creating` answers `409 meetings.meeting_not_started`: read
  again later. A `failed` meeting answers `409 meetings.meeting_not_active`:
  reading again cannot help; create it again. If the tenant reconnected another
  account, the read answers `409 meetings.account_changed`.
- `all_calls_checked: false` means the meeting had more calls than one read
  covers: the files of the 10 newest calls are listed, plus those an earlier
  read already found.

### Get told instead of polling

Subscribe a webhook to the opt-in event
[`meeting.artifacts_ready`](webhooks.md#meetingartifacts_ready). The runtime
checks meetings in the background: ended meetings from when they were ended,
and meetings never ended from their scheduled end (else their start; the time
you sent on create when the provider stores none, else when the meeting was
created). Every meeting gets one event with stage `final` when its answer is
final. Before it, stage `available` when a file is ready and more may follow.
After it, stage `updated` each time a new file appears. Each carries the same
links as the read above.

To be told about a meeting booked ahead, send its `start` and `end` on create
(Google Meet keeps them for this even though it stores no time), or end it
through the API when it is over.

## Google Meet

| Capability | Value |
|---|---|
| `fields_honored` | `access` |
| `updatable_fields` | `access` |
| `access_levels` | `open`, `trusted`, `restricted` |
| `link_revocable` | `false` |
| `personal_accounts` | `true` |
| `artifacts` | `recordings`, `transcripts`, `view_links` all `true` |

- A Meet link is not a calendar event: `title`, `start`, `end` and
  `timezone` are accepted and reported in `fields_ignored`. Put the
  `join_url` on your own appointment or calendar event. Send `start` and
  `end` anyway: the runtime keeps them as `scheduled_start` and
  `scheduled_end` and checks for recordings after that time, however far
  ahead it is booked. These hints are set on create only: a Meet update
  cannot move them. If the appointment moves by more than a few hours and
  you want the `meeting.artifacts_ready` event, create a new meeting for the
  new time (and end the old one); you can always read the artifacts on
  demand.
- `meeting_code` is the Meet code (`abc-defg-hij`); `dial_in` is `null`.
- An update can change only `access` (a title or time change is refused,
  since Meet stores none). It is in `fields_applied` only when Google's answer
  shows the new access type. A personal Google account refuses
  `restricted`: an update fails with `meetings.provider_refused`, and a create
  fails the same way and makes no meeting. Use `open` or `trusted` there.
- `access` is in `fields_applied` only when Google's answer shows it was
  applied; otherwise it is in `fields_ignored`.
- Ending a meeting ends any call in progress, then sets the space to
  `restricted` so only invited people can join. If Google refuses that change
  (some accounts cannot restrict access), the meeting still ends, the link
  stays open to its previous audience, and the operation has
  `end_result.link_restricted: false` and the warning `link_still_open`. The
  link itself is never deleted (`link_revocable: false`).
- While the Google app behind the connection is in Google's Testing mode,
  Google expires the tenant's access after 7 days and the connection moves to
  `reconnect_required`; the tenant reconnects.
- A Google Cloud project out of Meet API quota answers like an outage: a
  create can fail with `meetings.create_uncertain`. Create again with a new
  key later.
- The tenant connects a Google account (Workspace or personal) with the
  Meet scope; the runtime only creates, reads and ends spaces it made.
- Recordings and transcripts exist only when someone pressed Record or
  turned on transcripts in the call, on an account that allows it (many
  Google Workspace editions and some Google One plans). A personal account
  that cannot record always ends `none`. Recordings are Drive files and
  transcripts are Google Docs in the organizer's Drive; Google can take a
  while (sometimes hours) to finish one. No extra Google consent is needed.
- A create or end Google did not confirm (timeout, 5xx, 429) is never sent
  again. The operation fails with `meetings.create_uncertain` (the meeting is
  `failed`; create again with a new key; the link of any space Google made is
  never returned, so at most one unused space that nobody was given can
  exist) or `meetings.end_uncertain` (the meeting stays
  `active`; end it again with a new key).

## Microsoft Teams

Not available yet. This is how it will work once it is.

| Capability | Value |
|---|---|
| `fields_honored` | `title`, `start`, `end`, `access` |
| `updatable_fields` | `title`, `start`, `end`, `access` |
| `access_levels` | `open`, `trusted`, `restricted` |
| `link_revocable` | `false` |
| `personal_accounts` | `false` |
| `artifacts` | `null` (the read answers `unsupported` for now) |

- The meeting is a Teams online meeting (not a calendar event): `title` is
  its subject and `start`/`end` its times. `timezone` is reported in
  `fields_ignored` (times are instants with an offset).
- `access` sets who skips the lobby: `open` everyone, `trusted` people in the
  tenant's organization, `restricted` only the organizer. If Teams refuses or
  ignores that change, the meeting is still created and `access` is in
  `fields_ignored`.
- An update changes the subject, the times and the lobby in one call. The
  times are meeting details only: Teams sends nobody a notice, and the link
  does not stop working at `end`. Tell attendees yourself, or use a
  calendar event. Times come back in UTC (`2026-11-21T15:00:00.000Z`).
- `meeting_code` is the Teams meeting ID; `dial_in` lists the toll and
  toll-free numbers when the organizer has audio conferencing, else `null`.
- Ending a meeting first sets its lobby so only the organizer joins
  directly (best effort), then deletes it in Teams. Teams does not stop a
  call already in progress, and a deleted meeting's link may still open, so
  the link is not revocable (`link_revocable: false`). A meeting the
  organizer already deleted counts as ended.
- The tenant connects a work or school Microsoft 365 account (personal
  Microsoft accounts are refused) and consents to `OnlineMeetings.ReadWrite`.
  Some organizations require an admin to approve the app first.
- A create Teams did not confirm (timeout, 5xx, 429) is never sent again on
  that key: the operation fails with `meetings.create_uncertain`. Create
  again with a new key and the same `external_ref` on the same connection:
  Teams returns the meeting it already made, so no second meeting exists. A
  Teams answer whose meeting cannot be verified fails with
  `meetings.result_unverifiable`. An end Teams did not
  confirm fails with `meetings.end_uncertain` (the meeting stays `active`;
  end it again with a new key).

## Help text for your customers

Your customers connect their own Google or Microsoft account, so some
problems are theirs to fix. These are short answers you can show them.

When a connect fails, the browser returns to your `return_url` with
`status=failed` and a `reason`:

| `reason` | Tell your customer |
|---|---|
| `access_denied` | "You cancelled the connection, or your account administrator blocked it. Try again, or ask your administrator to allow the app." |
| `admin_consent_required` (Microsoft Teams; not in production yet, where it is `access_denied` or `provider_error`) | "Your Microsoft 365 administrator must approve this app before you can connect it." |
| `effective_scopes_unavailable` | "Google asked which permissions to give and the meeting permission was unticked. Connect again and leave every box ticked." |
| `refresh_token_required` | "The connection could not be kept signed in. Remove the app under your Google account's third-party access, then connect again." |
| `principal_mismatch` | "We could not confirm which account signed in. Connect again with the account you want to use." |
| `account_changed` | "You signed in with a different account than the one connected before. Reconnect with the original account, or disconnect first to switch accounts (meetings made by the old account can no longer be changed here)." |
| `session_expired` | "That took too long. Connect again." |
| `callback_in_progress` | "Still finishing. Wait a moment." Then read the session again. |
| `tenant_inactive`, `connection_changed`, `provider_error` | "Something went wrong while connecting. Try again in a few minutes." |

After connecting:

- **"People can still join after I ended the meeting" (Google Meet).** A
  Meet link is never deleted. Ending it locks it to invited people, except on
  accounts that cannot restrict access: then the end operation's `warnings`
  has `link_still_open`, and the link stays open to its earlier audience.
- **"I have to reconnect every week" (Google Meet).** The app behind the
  connection is still in Google's Testing mode, where Google expires access
  after 7 days. Reconnecting fixes it until Google verifies the app.
- **"Restricted access is refused" (Google Meet).** Personal Google accounts
  cannot restrict a meeting to invited people; use a Workspace account, or
  open or trusted access.
- **"No recording showed up."** Someone must press Record (or turn on
  transcripts) during the call, on a plan that allows it. Google can take
  hours to finish a recording; it shows on a later read.
- **"I connected a different account and can't change my old meetings."**
  Meetings belong to the account that created them. Reconnect that account to
  change or end them.

## Errors

| Status and code | What to do |
|---|---|
| 404 `meetings.connection_not_found` | The connection is not a meeting connection of this tenant; list connections again |
| 409 `meetings.connection_not_active` | Ask the tenant to reconnect the provider |
| 503 `meetings.provider_unavailable` | The provider is not enabled for your app; contact support |
| 403 `meetings.operation_disabled` | The operation is not enabled yet; do not loop. Retry later with the same key: a create or end stays reserved for it (a refused update holds nothing) |
| 422 `meetings.capability_unsupported` | Drop the named `field` |
| 409 `meetings.idempotency_conflict` | Use a new key for a different request |
| 409 `meetings.create_in_progress` | Retry later |
| 409 `meetings.external_ref_conflict` | The `external_ref` belongs to a meeting on another connection |
| 409 `meetings.meeting_ended` | The `external_ref`'s meeting was ended; create with a new `external_ref` |
| 409 `meetings.request_superseded` | This create or end was never admitted and another write took the meeting; read it, then send again with a new key if still needed |
| 404 `meetings.meeting_not_found` | Wrong `meeting_ref` or connection |
| 409 `meetings.meeting_not_active` | Nothing to update or end (read `meeting_status`); on an artifacts read, the create failed |
| 409 `meetings.update_in_progress` | Another update of this meeting is in flight; retry once it finishes |
| 409 `meetings.update_superseded` | This update was never sent and another write took the meeting; send it again with a new key |
| 409 `meetings.account_changed` | The tenant reconnected another account; reconnect the account that created the meeting to update, end or read it |
| 409 `meetings.meeting_not_started` | The meeting's create is in flight; send the same update or end again, or read again, in a few seconds |
| 404 `meetings.operation_not_found` | No operation with this `job_id` for the tenant |
| 429 `meetings.rate_limited` | Wait for `Retry-After`, then retry (with the same key for a write) |
| 503 `meetings.state_unavailable` | Retry with the same key |
| other status, `meetings.provider_error` | The operation could not be queued for another reason; read `detail`, then send again with a new key |
| 400 (validation) | Fix the request body |

A finished operation that did not produce a meeting has `error.code` in its
status:

| `error.code` | What to do |
|---|---|
| `meetings.provider_refused` | The provider refused (for example the account cannot create meetings); `error.message` says why. Fix it, then send again with a new key |
| `meetings.reconnect_required` | The provider no longer accepts the connection's access (for example the user removed the app from their account), so the operation did not complete. When the provider revoked the refresh token, the connection also moves to `reconnect_required` and you get a `connection.reconnect_required` webhook. The tenant must reconnect, then send again with a new key |
| `meetings.connection_not_active` | The connected account changed or is not usable; ask the tenant to reconnect |
| `meetings.operation_disabled` | The operation was switched off; do not loop |
| `meetings.create_uncertain` | The provider did not confirm the create; the meeting is `failed`. Create again with a new key |
| `meetings.end_uncertain` | The provider did not confirm the end; the meeting stays `active`. End again with a new key |
| `meetings.update_uncertain` | The provider did not confirm the update; the meeting keeps its stored values. Send it again with a new key |
| `meetings.result_unverifiable` | The provider's answer could not be verified (a create is `failed`: create again with a new key; an end leaves the meeting `active`; an update changes nothing stored) |
| `meetings.update_superseded` | An end took the meeting before this update was sent; nothing was sent |
| `meetings.provider_error` | Another provider failure; `error.message` says why. Send again with a new key |

`error.message`, when present, is safe to show your user. The SDKs'
`decision()` on a runtime problem maps every code in the first table to an
action.

## SDK

```php
use Ezee\IntegrationRuntime\Laravel\Facades\IntegrationRuntime;

$meetings = IntegrationRuntime::meetings();
$op = $meetings->create($tenantId, $connectionId, "appointment:{$id}:create", [
    'external_ref' => "appointment-{$id}",
    'title' => 'Site visit',
]);
if ($op['status'] !== 'completed') {
    $op = $meetings->operation($tenantId, $op['job_id']); // poll later, e.g. in a queued job
}
$joinUrl = $op['meeting']['join_url'] ?? null;

// Lost the meeting_ref? Find it by your own id (PHP SDK 1.14.0 or later).
$m = $meetings->findByExternalRef($tenantId, $connectionId, "appointment-{$id}");

// Move it (Teams: title and times; Google Meet: access only).
$op = $meetings->update($tenantId, $connectionId, "appointment:{$id}:update:{$version}", $meetingRef, [
    'start' => '2026-11-21T10:00:00-05:00',
    'end' => '2026-11-21T10:30:00-05:00',
]);

// After the meeting: listen for MeetingArtifactsReady (webhook event
// meeting.artifacts_ready), or read it yourself (e.g. a scheduled job every
// time at next_check_at, until final).
$a = $meetings->artifacts($tenantId, $connectionId, $meetingRef);
foreach ($a['recordings'] as $r) {
    if ($r['state'] === 'ready') { /* store $r['view_url'] on the appointment */ }
}
$done = $a['final'];
```

```php
use Ezee\IntegrationRuntime\Laravel\Events\MeetingArtifactsReady;
use Illuminate\Support\Facades\Event;

Event::listen(function (MeetingArtifactsReady $e) {
    // $e->stage is 'available' (more may follow) or 'final'; $e->status 'available' or 'none'.
    foreach ($e->recordings as $r) {
        if ($r['state'] === 'ready') { /* store $r['view_url'] on appointment $e->externalRef */ }
    }
});
```
