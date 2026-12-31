# Telephony API

> **Reads and writes are live in production.** Connecting a PBX server, its
> settings and capabilities, the reads and the audio downloads (since
> 2026-12-10), the `sip-credentials` read and the single [Writes](#writes)
> (since 2026-12-14) and the onboarding jobs (`/workflows/...`) work in
> production. The PHP SDK and Laravel package
> have the [SDK](#sdk) methods from 1.19.0.

The Telephony API connects your app to a customer's own PBX server, reads it
and changes it with the same code for every PBX. Two PBX products are supported:
FusionPBX (`fusionpbx`) and PBXware (`pbxware`).

How the words map:

- Your **app** is your communication software.
- A **tenant** is one of your customers (`tenant_id`), as in every other API.
- A **connection** is one PBX server, connected with its address and an API
  key. A tenant can connect several PBX servers.
- A **PBX tenant** is a customer domain inside that PBX server
  (`pbx_tenant` in paths). One PBX server can hold many PBX tenants.

Reads go to the PBX live and are never stored. The API key is checked with
the server, stored encrypted and never returned.

## Steps

1. Sign every `/v1` request. Use an SDK: PHP (`Telephony`), the Laravel
   package (`IntegrationRuntime::telephony()`), TypeScript or Python
   (`Telephony`; not published yet). See [SDK](#sdk).
2. Register or resolve the runtime `tenant_id` (`POST /v1/tenants`).
3. Connect the customer's PBX server (see [Connect a PBX server](#connect-a-pbx-server)).
   Store the `connection_id`.
4. Read what the connection can do (see [Capabilities](#capabilities)).
5. Read PBX tenants, extensions, numbers, call records and audio (see
   [Reads](#reads)).
6. To change the PBX, turn the connection's write switch on (see
   [Settings](#settings)), then send writes (see [Writes](#writes)).

## Connect a PBX server

A PBX connection needs two values: the server's host (its public DNS name,
for example `pbx.example.com`) and an API key created on that server. There
are two ways to send them.

### From your backend

Send the host and key yourself when your app already holds them:

```json
POST /v1/connections/credentials
{
  "tenant_id": "…",
  "provider_key": "pbxware",
  "credentials": { "host": "pbx.example.com", "api_key": "…" },
  "idempotency_key": "connect-pbx-42",
  "version": "7.2",
  "min_versions": { "pbxware": "7.0" },
  "required_capabilities": ["extensions.list", "cdrs.list"]
}
```

- Send no `environment` for a PBX: each server is its own environment.
- The host must be the server's public DNS name on port 443 or 8443.
  Internal names, IP addresses and Cloudflare service hosts are refused with
  `credentials.host_not_allowed`.
- `idempotency_key` is required. A refusal tells you which key to use next
  (see [Errors](#errors)):
  - A final answer (the connection, or a refusal such as
    `credentials.rejected` or `telephony.capability_required`) is stored.
    Sending the same key and body again returns it without calling the
    server again, even after you fixed the cause; the same key with another
    body is `409 credentials.idempotency_conflict`. After fixing the cause,
    send the request with a **new** `idempotency_key`.
  - A refusal that may pass on its own (`credentials.provider_unreachable`,
    `credentials.busy`, `503 telephony.capability_unverified`) is not stored:
    retry the same request with the same key.
- The answer is `201` with the connection: `connection_id`, `provider_key`,
  `environment` (`none`), `status` (`connected`), `account` (the server
  host), `credential_version`, `credentials_set_at`, and, when known,
  `provider_version` and `version_source`.
- To replace the key of a connection, send the same request with its
  `connection_id` and a new idempotency key. The host must stay the same (a
  different host is `credentials.account_mismatch`: connect it as a new
  connection). The answer is `200`.

### Through the hosted form

Let the customer type the host, key and (optionally) version into a form the
runtime hosts, so the key never passes through your app:

```json
POST /v1/connections/credentials/connect-session
{
  "tenant_id": "…",
  "provider_key": "fusionpbx",
  "return_url": "https://your-app.example/settings/pbx",
  "state": "…",
  "min_versions": { "fusionpbx": "5.3" }
}
```

1. The answer has `session_id`, `connect_url`, `expires_at` and
   `connection_id` (fixed now, usable once the session completes). Store
   `session_id` with the person who started it.
2. Send the customer's browser to `connect_url`. It is single use, valid for
   15 minutes and a secret: do not log or share it.
3. When the browser comes back to `return_url`, confirm the outcome from
   your server with `GET /v1/connections/connect-session/{session_id}`.
   `status` `completed` means the connection is ready. Never trust the query
   parameters on the return URL alone.

Send no `environment` for a PBX (it is refused with
`credentials.invalid_fields`). Send `connection_id` to let the customer
replace the key of an existing connection; they must enter the same host.

### Server versions

A PBX server has a version. It is read from the server when its credentials
are checked, where the server reports it; otherwise it is the version you or
the customer declared.

- `version` declares it (dotted numeric: `7.2`, `5.5.9`). Where the server
  reports its own version, a declared version that disagrees is refused with
  `telephony.version_mismatch`. A shorter declared version (`7.2`) agrees
  with a longer reported one (`7.2.0.1`).
- `min_versions` sets the lowest version you accept, per provider key. A
  lower version is refused with `telephony.version_not_allowed`. With no known
  version at all, the connect is refused with `credentials.field_required`:
  send `version`.
- Nothing is stored on a refusal.

### Required capabilities

`required_capabilities` lists operation ids the API key must be able to do
(see [Capabilities](#capabilities)). They are checked against the server with
the submitted key, on connect and on key replacement:

- Any it cannot do: `422 telephony.capability_required`, with `missing`
  listing them (comma-separated). Give the key those permissions on the PBX,
  then connect again with a new `idempotency_key`.
- The check did not finish: `503 telephony.capability_unverified`; retry the
  same request after `Retry-After`.
- The server's answer cannot be judged: `502 telephony.capability_unverified`
  with `reason` (`malformed_answer`, or `no_pbx_tenant` when the key can see
  no PBX tenant to test with). A retry with the same key answers the same;
  fix the cause, then use a new key.

Nothing is stored on any of these refusals.

## Settings

Each PBX connection has three settings:

- `writes_enabled`: whether your app may change this PBX through the API
  (see [Writes](#writes)). Off until you turn it on. While it is off, every
  write is refused with `403 telephony.writes_disabled`.
- `server_admin_writes_enabled`: the server owner's switch. Whether your app
  may also change the PBX server itself: rename, suspend, resume and delete
  PBX tenants. Off until an owner of your app turns it on in the developer
  portal; it cannot be set through the API. It only counts while
  `writes_enabled` is on.
- `version`: the declared server version, only for a server that does not
  report its own (`version_source` is not `probed`).

`GET /v1/telephony/connections/{connection_id}/settings?tenant_id=…` answers:

```json
{
  "data": {
    "writes_enabled": false,
    "server_admin_writes_enabled": false,
    "version": "5.3.2",
    "version_source": "declared",
    "version_checked_at": "2026-12-08T10:00:00.000Z",
    "capabilities_checked_at": "2026-12-08T10:00:00.000Z"
  },
  "meta": { "request_id": "…", "connection_id": "…", "provider_key": "fusionpbx" }
}
```

`PATCH` the same path with `writes_enabled`, `version` or both. Fields left
out keep their value. (`tenant_id` can be in the body instead of the query.) Turning writes on needs a connected connection; turning
them off works in any connection status. Sending `server_admin_writes_enabled`
is `422 telephony.field_not_supported`: an app owner sets it in the developer
portal, and only while `writes_enabled` is on. Setting `version` on a server
that reports its own is `409 telephony.version_probed`;
a version the stored probe of the current key contradicts is
`422 telephony.version_mismatch`.

## Capabilities

`GET /v1/telephony/connections/{connection_id}/capabilities?tenant_id=…`
says what this server and API key can do:

```json
{
  "data": {
    "vendor": "pbxware",
    "version": "7.2.0.1",
    "checked_at": "2026-12-08T10:00:00.000Z",
    "operations": {
      "extensions.list": { "supported": true },
      "recordings.audio": { "supported": false, "reason": "vendor_limitation" },
      "conferences.list": {
        "supported": false,
        "reason": "instance_permission",
        "missing": ["conference.list"]
      }
    }
  },
  "meta": { "request_id": "…", "connection_id": "…", "provider_key": "pbxware" }
}
```

- Each operation id is `supported`, or names a `reason`:
  `vendor_limitation` (this PBX product cannot do it), `instance_permission`
  (the API key lacks the permissions in `missing`), `operation_disabled`
  (switched off by the runtime), `writes_disabled` (the connection's write
  switch is off), `server_admin_writes_disabled` (a PBX tenant update or
  delete while the server owner's switch is off) or `not_available` (an
  onboarding job, where onboarding jobs are not switched on in this
  environment).
  Treat an unknown reason as not supported.
- `unsupported_fields`, `required_fields` and `field_rules` describe fields
  this PBX handles differently.
- The answer reads the stored probe of the current key. `refresh=true` (or
  no stored probe yet) probes the server first. A failed probe keeps the last
  stored one and adds a warning in `meta.warnings`; an operation the probe
  could not test is listed in a warning starting `unverified:`. For an agent on
  the [developer MCP](https://api.integrationengine.ca/console/developer-docs/mcp.html#read-tools), the PBX is checked at most once in
  60 seconds per connection, failed checks included; other calls answer from
  the stored check with a warning starting `refresh_skipped:`.

## Reads

Every read is a `GET` under
`/v1/telephony/connections/{connection_id}` with `?tenant_id=…`. `{pbx_tenant}`
is a PBX tenant `id` from the PBX tenant list.

| Path | What it returns |
|---|---|
| `/pbx-tenants` | PBX tenants (customer domains) on this server |
| `/pbx-tenants/{pbx_tenant}` | One PBX tenant |
| `/packages` | The server's service packages (PBXware): the values of a PBX tenant's `package` |
| `…/{pbx_tenant}/extensions` and `/extensions/{extension}` | Extensions |
| `…/{pbx_tenant}/extensions/{extension}/sip-credentials` | An extension's SIP sign-in details |
| `…/{pbx_tenant}/extensions/{extension}/voicemail/messages` | An extension's voicemail messages |
| `…/{pbx_tenant}/voicemail-boxes` and `/voicemail-boxes/{box}` | Voicemail boxes |
| `…/{pbx_tenant}/dids` and `/dids/{did}` | Phone numbers (DIDs) and where they route |
| `…/{pbx_tenant}/ring-groups` and `/ring-groups/{ring_group}` | Ring groups |
| `…/{pbx_tenant}/ivrs` and `/ivrs/{ivr}` | IVR menus |
| `…/{pbx_tenant}/queues` and `/queues/{queue}` | Call queues |
| `…/{pbx_tenant}/queue-agents` and `/queue-agents/{agent}` | Queue agents |
| `…/{pbx_tenant}/conferences` and `/conferences/{conference}` | Conference rooms |
| `…/{pbx_tenant}/trunks` | Trunks the PBX tenant can use; on PBXware, the ids a DID takes as `trunk_id` |
| `…/{pbx_tenant}/greetings` | Sound files of the PBX tenant usable as an IVR or ring group `greeting` (FusionPBX) |
| `…/{pbx_tenant}/cdrs` | Call records in a time window |
| `…/{pbx_tenant}/recordings` | Call recordings in a time window |
| `…/{pbx_tenant}/stats` | Call counts in a time window |
| `…/{pbx_tenant}/recordings/{recording}/audio` | A recording's audio (see [Audio](#audio)) |
| `…/{pbx_tenant}/extensions/{extension}/voicemail/messages/{message}/audio` | A voicemail message's audio |

A read answers `{ "data": …, "meta": { "request_id", "connection_id",
"provider_key" } }`. Ids are opaque strings: store them as they are and do
not parse them. A field this PBX cannot supply is `null`.

Time windows are RFC 3339 with seconds and an offset
(`2026-12-01T00:00:00-05:00`):

- `cdrs` needs `start` and `end`, at most 31 days apart, and also takes
  `extension` and `direction` (`inbound`, `outbound`, `local`; PBXware
  takes only `inbound` and `outbound`, and refuses `local` with
  `422 telephony.field_not_supported`). On PBXware send `direction` together
  with an `extension` number; without one it is refused with
  `422 telephony.validation_failed`.
  On PBXware `extension` alone returns every call of that extension, also the
  ones it made with another caller ID.
  See [Calls, records and times](#calls-records-and-times) and
  [Caller ID in call records](#caller-id-in-call-records).
- `recordings` takes `start` and `end` (both or neither, at most 31 days);
  without them it reads the last 31 days.
- `stats` needs `start` and `end`, at most 366 days apart.
- On PBXware, `cdrs`, `recordings` and `stats` read the call records of the
  window plus one day on each side, and at most 10,000 of them. A busier
  window is refused with `422 telephony.validation_failed`: send a shorter
  one (for `stats`, add up several shorter windows).

`sip-credentials` answers carry the
extension's SIP password. They are sent
with `Cache-Control: no-store` and never logged or stored by the runtime. Do
not log them either.
Send `sip-credentials` the PBX tenant `id` and the extension `id`. On
PBXware it takes ids only: an extension number or a PBX tenant code or name
is not looked up (no matching id answers `404 telephony.not_found`),
because an old PBXware id can equal another extension's number.

### Calls, records and times

One call can have several records: one per leg or retry. On PBXware a call can
have one to the number rung and one to the phone, or a second one with
`to_number` `s`, an internal step of the PBX.

| Field | FusionPBX | PBXware |
|---|---|---|
| `id` | The id of the record | The id of the record |
| `call_id` | Always `null`: the PBX does not link the records of a call | The id of the call, the same on all its records |
| `duration_seconds` | Talk time | Talk time |
| `ring_seconds` | Time before the answer | Time before the answer |
| `billable_seconds` | The same as `duration_seconds` | The same as `duration_seconds` |

- Store call records by `id`. Group them by `call_id` where it is not `null`.
  `null` does not mean that the call has one record.
- PBXware does not link those two records. We group them only when caller, times
  and ids all match. When one differs, they keep two `call_id` values and `stats`
  counts two calls. Records with `to_number` `s` can do this: their start or
  length is not always that of the first record.
- On PBXware `answer_time` and `extension` are always `null`, and `direction` is
  `null` unless you filter by it.
- `to_number` is `null` when a script of FusionPBX took the call (not in
  production yet: today it reads `lua`).
- Times are RFC 3339. The two PBXs write them differently
  (`2026-12-30T04:34:21+00:00` and `2026-12-30T04:34:21.000Z`), so compare them
  as times, not as text.
- With paging, the records of one call can fall on two pages. Read all pages
  before you group.
- On PBXware the `id` of a record can change when the PBX adds a longer record of
  the same call later. So read a call again some minutes after it ended, and
  replace all records of its `call_id`.
- Talk time starts when something answers: a person, a menu or voicemail. It is
  `0` when nothing answered; `ring_seconds` is then the whole length of the call.
- `duration_seconds` and `ring_seconds` together are the time from `start_time`
  to `end_time`.
- `stats` counts calls: records with the same `call_id` are one call, and talk
  time that runs side by side counts once. A record without a `call_id` counts
  as a call. A call whose records start on both sides of the window's edge
  counts in both windows.
- FusionPBX can mark a call `missed` that has an `answer_time` and talk time:
  the PBX says the phone missed it, but something answered. `stats` counts such
  a call as missed and includes its talk time in `total_duration_seconds`, not in
  the average.
- The `duration_seconds` of a recording is the length the PBX reports for the
  recording. On PBXware it includes ringing, so it can be more than the talk time.

### Caller ID in call records

Five fields of a `cdrs` record.

| Field | FusionPBX | PBXware |
|---|---|---|
| `caller_id_number` | Outbound calls: the outside number the PBX sent | Outbound calls: the same |
| `caller_id_name` | The name sent with it | The name sent with it |
| `dialed_number` | Inbound calls: the outside number the caller rang, when the PBX recorded it | Always `null`: `to_number` can be the number rung or the phone that rang |
| `sip_call_id` | The SIP Call-ID of the leg that started the call | Always `null` |
| `hangup_cause` | The PBX's own text, such as `NORMAL_CLEARING` | Always `null` |

- `caller_id_number` is never an extension. It is `null` when the PBX recorded
  no outside number, for example when the extension has no outbound caller ID.
- It is the number the PBX handed to the carrier. A carrier can replace it, and
  the call record does not show that.
- `sip_call_id` is the phone's own leg on outbound and local calls. On inbound
  calls it is the carrier's leg, so it does not match the phone that answered.
- `from_number` did not change. On FusionPBX it holds the extension while no
  outbound caller ID is set, and the outside number once one is. Use
  `extension` to know who called.

### Default caller ID of an extension

An extension has `caller_id_number` and `caller_id_name`: the outside number and
name its outbound calls go out with. FusionPBX only; on PBXware both read `null`
and a write that has them is refused with `422 telephony.field_not_supported`.

- Set them when you create or update the extension. Send `null` to clear one; an
  empty string is refused.
- The number is 7 to 15 digits, with or without a leading `+`, and is sent as
  you write it. Use the form your carrier expects.
- A read can show a value that a write refuses, such as a short number set on the
  PBX itself (`4000`). Leave the field out of an update to keep it.
- `null` means the extension has no number of its own. The PBX can still use one
  that is set for the whole PBX tenant, which this API does not show.

### Lists for writes

- `packages` (PBXware): each package's `name` is what a PBX tenant create or
  update takes as `package`. FusionPBX has no packages: `capabilities`
  reports `vendor_limitation`.
- `trunks`: on PBXware, the trunks assigned to the PBX tenant (primary,
  secondary, tertiary, emergency and its trunk list); send a trunk's `id` as
  a DID's `trunk_id`. Trunks are matched by name, so two server trunks with
  one assigned name answer `409 telephony.conflict` (rename one). On FusionPBX, the gateways of the PBX tenant plus the
  server-wide ones (gateways with no domain, which appear in every PBX
  tenant's list), with `status` the registration state (`REGED`). A
  FusionPBX DID takes no `trunk_id`, so this list is for display.
- `greetings` (FusionPBX): the sound files uploaded to the PBX tenant; send
  a greeting's `file_name` as `greeting`. It does not list the PBX's built-in
  sounds. PBXware has no list of sounds: `capabilities` reports
  `vendor_limitation`, and a PBXware greeting is named `greeting-<name>` as
  it appears in the PBXware screen.
- On PBXware, `packages` and `trunks` read the server's master tenant: the
  connection's API key must be allowed on it, otherwise they answer
  `403 telephony.forbidden`, and `capabilities` reports them
  `instance_permission` with `missing: ["master_tenant"]`.
- SDKs: `packages()` and the `trunks` and `greetings` lists are in the PHP SDK
  and Laravel package from 1.20.0.

### Paging

Lists answer one page. Send `limit` (1 to 200, default 50).
`meta.next_cursor` is the cursor for the next page, `null` on the last page:
send it as `cursor` with the same filters. A cursor sent with other filters,
another connection or another PBX tenant is refused with
`400 telephony.invalid_cursor`; start again without it.

```text
GET …/pbx-tenants/5/extensions?tenant_id=…&limit=100
GET …/pbx-tenants/5/extensions?tenant_id=…&limit=100&cursor=<meta.next_cursor>
```

## Audio

The two `/audio` reads download a recording or voicemail message. The audio
streams from the PBX through the runtime and is never stored.

- The answer is `200` with the whole file, or `206` with `Content-Range` when
  you send one `Range` header (`bytes=0-1023`, `bytes=1024-`, `bytes=-1024`)
  to resume or seek. Several ranges are refused with `400`. A range outside
  the file is `416 telephony.range_not_satisfiable`.
- `Content-Type` is the PBX's `audio/*` type, otherwise
  `application/octet-stream`. Answers carry `Cache-Control: no-store` and
  `Content-Disposition: attachment`.
- At most 4 downloads per connection are open at once. Another one is
  `429 telephony.rate_limited` with `reason` `stream_limit`; retry after
  `Retry-After`.
- A download is cut after 15 minutes or 100 MiB, or when the PBX sends nothing
  for 30 seconds. Resume with a `Range` from the last byte you received.
- Give the download time: a large file can take minutes. The TypeScript SDK
  sets no client timeout on audio downloads (pass `timeoutSeconds` or a
  `signal` to set your own). With the PHP SDK, your HTTP client's timeout
  applies; most PSR-18 clients read the whole body before returning.
- PBXware has no audio download (`capabilities` reports
  `vendor_limitation`).

## Writes

Writes create, change and delete objects on the PBX. Each write is applied
on the PBX as it is written: there is no separate "apply" or "reload" step.

| Method and path (under `/v1/telephony/connections/{connection_id}`) | Operation |
|---|---|
| `POST /pbx-tenants` | `pbx_tenants.create` |
| `PATCH /pbx-tenants/{pbx_tenant}` | `pbx_tenants.update` (server owner's switch, see below) |
| `DELETE /pbx-tenants/{pbx_tenant}?confirm_code=…` | `pbx_tenants.delete` (server owner's switch, see below) |
| `POST …/{pbx_tenant}/<resource>` | `<resource>.create` |
| `PATCH …/{pbx_tenant}/<resource>/{id}` | `<resource>.update` |
| `DELETE …/{pbx_tenant}/<resource>/{id}` | `<resource>.delete` |
| `DELETE …/{pbx_tenant}/extensions/{extension}/voicemail/messages/{message}` | `voicemail_messages.delete` |

`<resource>` is one of `extensions`, `dids`, `ring-groups`, `ivrs`,
`conferences`, `queues`, `queue-agents` and `voicemail-boxes` (the operation
ids use `_`: `ring_groups.create`). Every write takes `?tenant_id=…` like the
reads. The [full API reference](https://api.integrationengine.ca/console/developer-docs/reference.html) lists each body's fields.

What every write needs:

- The connection's write switch on (`writes_enabled`), and the operation
  `supported` in [Capabilities](#capabilities).
- An `Idempotency-Key` header: 8 to 128 printable ASCII characters, no
  spaces. Use a new key for each change you mean to make. Without it the write
  is `400 request.validation_failed`.
- A `POST` or `PATCH` can carry both in its
  JSON body instead, as `tenant_id` and `idempotency_key`, like the other APIs.
  A value sent in both places must be the same in both. A `DELETE` keeps the
  query parameter and the header.
- A JSON body for `POST` and `PATCH`, sent with
  `Content-Type: application/json` (otherwise
  `415 telephony.json_required`). `PATCH` changes only the fields you send.
  A field this API does not know, or this PBX does not support, is
  `422 telephony.field_not_supported` with the names in `fields`.
- Fields this PBX requires on a write that the API leaves optional, and
  values this PBX's own rules refuse (see [PBX differences](#pbx-differences)),
  are `422 telephony.validation_failed` with the names in `fields`, before
  anything is stored: fix the request and send it again, even with the same
  key. On PBXware:
  `password`, `email` and `name` on an extension create, `trunk_id` on a DID
  create, `members` on a ring group create, `greeting` and `options` on an
  IVR create, `country` and `extension_length` on a PBX tenant create, and
  `agents` on a queue update. On FusionPBX: `domain` on a PBX tenant create.
  `capabilities` lists these as `required_fields`.
- Secret fields (SIP `password`, `voicemail_pin`, `pin`) are encrypted until
  the write is sent, never returned and never logged.

The answer is the write's outcome:

```json
{
  "job_id": "…",
  "operation": "extensions.create",
  "connection_id": "…",
  "provider_key": "fusionpbx",
  "status": "completed",
  "idempotent_replay": false,
  "polling_url": "/v1/telephony/operations/…?tenant_id=…",
  "result": { "id": "…", "resource": { "number": "201" }, "recovered": false, "applied": true },
  "error": null
}
```

- The runtime waits up to about 10 seconds. `200` means the write finished:
  `status` is `completed` (with `result`) or `failed` (with `error`). `202`
  means it is still running (`queued` or `processing`): read
  `GET /v1/telephony/operations/{job_id}?tenant_id=…` (the `polling_url`),
  which also answers `202` while the write runs and `200` once `status` is
  `completed` or `failed`. A PBXware PBX tenant create takes
  about 90 seconds.
- `result.id` is the PBX's id of the object. `result.resource` is the object
  as the PBX answered the write. It is `null` when the write was found by a
  read-back (`recovered: true`) or the answer was too large to keep: read the
  object for it.

### Idempotency and unknown outcomes

A write is sent to the PBX at most once.

- The same `Idempotency-Key` with the same request answers the same write
  (`idempotent_replay: true`), finished or not. The same key with a different
  request is `409 telephony.idempotency_conflict`.
- A key is remembered for **30 days** after its request. Sent again after that,
  it is a new write and reaches the PBX again.
- If your own call ends without an answer (a timeout, a dropped connection),
  send the same request again with the same key. It finds the write or starts
  it, and never sends it twice. A write can take up to about 3 minutes to
  start, and longer while the PBX is busy. While the answer is `202`, keep
  polling: the write is not lost, and a new key could change the PBX twice.
- Every `failed` outcome carries `error.may_have_been_sent`:
  - `true`: the write may have reached the PBX (for example
    `telephony.outcome_unknown`, the PBX's answer was lost). Send the same
    request again with the **same** key, never a new one. The runtime reads
    the object back on the PBX, never sends the write a second time, and
    answers a new `job_id` with the result.
  - `false`: nothing more can happen under this key. Fix the cause (see
    `error.message` and `error.fields`), then send the change with a new key.
- `telephony.partially_applied` means the object exists on the PBX
  (`error.id`) but the parts in `error.fields` were not stored (a PBXware
  queue created without its agents, a FusionPBX DID or IVR whose routing an
  older server dropped). Finish it with an update of `error.id`; do not
  create it again. A retried or replayed write that finds the object already
  written reads those parts back first: while the PBX still holds none of
  them it reports `telephony.partially_applied` again; once they are set
  (by you or anyone) it completes. If that read cannot run (for example the
  key cannot read that object), it completes, so check the object if in
  doubt. Creating DIDs and IVRs (FusionPBX) or queues (PBXware) therefore
  also needs read permission on them.

### Writes on the same object

- Wait for the answer to one change before you send the next change to the
  same object. Changes sent within a few seconds of each other can be applied
  in another order than you sent them, so an earlier one can be the one that
  stays.
- To replace an object, wait for the final answer of the delete before you
  create the same number or name again. Sent at the same moment, the two can
  run in the wrong order, and the new object can be missing.
- The same holds for a create that you follow with an update or delete: use the
  `result.id` of the finished create.

### Webhook when a write finishes

Every write is a sync job, so a [webhook](webhooks.md#sync_job) that
receives `sync_job.*` events is told when it ends. You can use this instead
of polling a `202`:

| Write outcome | Event | `data.sync_job` |
| --- | --- | --- |
| `completed` | `sync_job.completed` | `status: "completed"`, `last_error_code: null` |
| `failed` | `sync_job.dead_lettered` | `status: "dead_lettered"`, `last_error_code` is the job's own error code (see below) |

- The job id is the write's `job_id`. Read the result with
  `GET /v1/telephony/operations/{job_id}?tenant_id=…`: the event carries no
  `result` and no PBX ids (`external_object_id` is `null`).
- `operation_key` names the PBX: `fusionpbx.extensions.create`,
  `pbxware.dids.update`. `provider_key` is `fusionpbx` or `pbxware`, and
  `object_type` is the object, such as `extension`. Use them to tell
  telephony writes from your other jobs.
- `last_error_code` is the sync job's raw code, not always the write's
  public `error.code`. It is usually the same (`telephony.conflict`), but a
  write that ran out of retries can carry an internal code such as
  `ccdo.backpressure` or `operational.readback_pending`, which the operation
  read reports as `telephony.outcome_unknown`. Read the operation for the
  public `error` and its `may_have_been_sent` before you decide what to do.
- The event is also sent for a write that already answered `200` inline.
- `sync_job.failed` is never sent: a failed write is reported once, as
  `sync_job.dead_lettered`.
- Delivery is best effort. Keep polling the `polling_url` as the fallback
  for a write you are waiting on.

Checked on staging on 2026-12-21 against both PBXs: extension create,
update, delete and a create of a number already taken each sent its event.

### PBX tenants

- `pbx_tenants.update` and `pbx_tenants.delete` change a whole customer
  domain. Besides `writes_enabled`, they need the server owner's switch
  (`server_admin_writes_enabled`), which an owner of your app turns on in the
  developer portal. While it is off they are refused with
  `403 telephony.server_admin_writes_disabled` (a write whose switch went off
  before it was sent ends `failed` with that code, nothing sent), and
  `capabilities` reports reason `server_admin_writes_disabled`.
- PBX tenant `country`, `extension_length`, `national_prefix` and
  `international_prefix` are write-only: reads do not return them.

### PBX differences

- PBXware cannot remove a key from an IVR menu. An IVR update whose
  `options` leave out a key the menu has now is refused before anything is
  stored: `422 telephony.field_not_supported` with `fields=options` and the
  missing keys in `keys`. Send every current key, or leave `options` out.
- PBXware takes only the letters A to Z, digits, spaces and `_` in an IVR name.
  An accented letter, a hyphen or other punctuation is refused with
  `422 telephony.validation_failed` before anything is sent.
- PBXware stores an IVR key to a queue and one to a ring group in the same way.
  The API compares the number with the PBX tenant's queues, and answers `queue`
  or `ring_group`.
- PBXware does not check that an IVR's `greeting` exists: the write completes
  with a wrong name too. Check the name on the PBXware screen first.
- PBXware queue names are 1 to 64 letters, digits, `-` and `_`, without spaces,
  and queue numbers are 3 digits. `max_wait_seconds` is sent to the PBX, but
  reads answer `null`.
- A DID or IVR key that goes to something this API has no type for reads
  `destination: null` (a DID) or `options: null` (a PBXware IVR). A DID without a
  destination reads `null` too: look at the PBX to tell them apart.
- PBXware extension passwords are 8 to 128 letters, digits and `% * ! _ -`,
  with at least one upper-case letter, one lower-case letter, one digit and
  one of `% * ! _ -`; e-mails use letters, digits and `. _ % + -`; voicemail
  PINs are exactly 4 digits; queue `agents` are extension numbers, each once.
  Another value is refused before anything is stored:
  `422 telephony.validation_failed` with the field in `fields`.
  `capabilities` states these rules in `field_rules`.
- A DID's `trunk_id` is required on PBXware and not taken by FusionPBX.
- A ring group's `strategy` is `simultaneous` or `round_robin` on PBXware, and
  `simultaneous`, `sequential` or `random` on FusionPBX. The other values are
  refused before anything is sent; `capabilities` states them in `field_rules`.
- A ring group's `greeting` plays before the members ring.
  On PBXware it is `greeting-<name>` and the file must already exist on
  the PBX (otherwise `422 telephony.validation_failed` with
  `fields=greeting`); on FusionPBX it is a `file_name` from `greetings` or a
  sound path such as `ivr/ivr-welcome.wav`. Neither PBX can clear a greeting
  through the API. On PBXware a ring group list, and the answer to a write,
  leave `greeting`, `strategy` and `ring_timeout_seconds` `null`; read one ring
  group to see them.

## Health notifications

Subscribe a webhook to
[`connection.health_changed`](webhooks.md#connectionhealth_changed) to hear
when calls to a PBX server keep failing (`health: "failing"`) and when a call
succeeds again (`health: "recovered"`), once per change, not once per call.
On a server shared by many PBX tenants, every PBX tenant on that connection
shares the one notification. It is driven by real calls: a PBX nobody calls
sends nothing, even when it is down.

## Errors

Switch on `code`, never on the title. Every answer carries a `request_id`;
give it to support when you escalate. A refusal with a `telephony.*` code also
carries `decision` (what to do) and `retryable` (`true` when the same request can
succeed later).

Connecting (`POST /v1/connections/credentials` and the hosted form):

| Status | Code | What to do |
|---|---|---|
| 400 | `credentials.invalid_fields` | Send `host` and `api_key` only, and no `environment` |
| 400 | `credentials.provider_not_supported` | Use `fusionpbx` or `pbxware` |
| 403 | `authz.provider_not_enabled` | The `provider_key` is unknown or not enabled for your app: check its spelling first |
| 404 | `connection.not_found` | The `connection_id` to replace does not exist for this tenant |
| 409 | `credentials.account_mismatch` | The host differs from the connection's: connect it as a new connection, with a new key |
| 409 | `credentials.connection_exists` | This key or form link already created the connection named in `connection_id`; read it, or send a new idempotency key to connect again |
| 409 | `credentials.idempotency_conflict` | The key was used with a different body; use a new key |
| 409 | `credentials.version_conflict` | The connection's key changed since this request was first sent; send a new idempotency key |
| 409 | `credentials.busy` | Another change to this connection is running; retry the same request shortly |
| 422 | `credentials.rejected` | The server refused the API key: fix the key or its permissions, then send with a new `idempotency_key` |
| 422 | `credentials.host_not_allowed` | Use the server's public DNS name on port 443 or 8443, with a new `idempotency_key` |
| 422 | `credentials.field_required` | No version is known and `min_versions` needs one: send `version`, with a new `idempotency_key` |
| 422 | `telephony.version_mismatch` | The declared version disagrees with the server's: fix or leave out `version`, with a new `idempotency_key` |
| 422 | `telephony.version_not_allowed` | The server is older than your `min_versions`; after an upgrade, connect with a new `idempotency_key` |
| 422 | `telephony.capability_required` | The key cannot do the operations in `missing`: give it those permissions on the PBX, then send with a new `idempotency_key` |
| 429 | `credentials.attempts_exceeded` | Too many failed attempts; nothing was sent to the server. Wait `Retry-After` |
| 502 | `credentials.provider_unreachable` | The server did not answer; check the host, then retry the same request |
| 502 | `telephony.capability_unverified` | The capability check cannot be judged (`reason`); the same key answers the same: fix the cause, then use a new `idempotency_key` |
| 503 | `telephony.capability_unverified` | The capability check did not finish; retry the same request after `Retry-After` |

Settings, capabilities and reads:

| Status | Code | What to do |
|---|---|---|
| 400 | `request.validation_failed` | Fix the query (an unknown parameter, a bad window, `limit` out of range) |
| 400 | `telephony.invalid_cursor` | Send the cursor with the same filters, or start again without it |
| 403 | `authz.tenant_mismatch` | The `tenant_id` is not one of your app's tenants |
| 403 | `telephony.forbidden` | The PBX refused this read for this API key (PBXware "Tenant not allowed" too; was `502 telephony.provider_error`) |
| 404 | `connection.not_found` | No such PBX connection for this tenant |
| 404 | `telephony.not_found` | No such PBX tenant or resource on the server. Read the PBX tenant first to see which of the two is missing |
| 409 | `telephony.connection_not_active` | The connection is not connected, or its key changed during the read: reconnect it, or retry |
| 409 | `telephony.version_probed` | The server reports its own version; it cannot be set |
| 409 | `telephony.settings_conflict` | The connection's key changed while the change ran; retry |
| 416 | `telephony.range_not_satisfiable` | The range lies outside the audio file |
| 422 | `telephony.capability_not_supported` | This connection cannot do the read (`reason`, and `missing` permissions as a comma-separated string) |
| 422 | `telephony.field_not_supported` | This PBX does not support a filter value (PBXware `direction=local`) |
| 422 | `telephony.validation_failed` | The PBX refused the request (PBXware tenant code out of range, or a missing audio file, with `fields`; was `502`), or a PBXware window has more than 10,000 call records: send a shorter window |
| 422 | `telephony.version_mismatch` | The declared version disagrees with the stored probe |
| 429 | `telephony.rate_limited` | This connection's request budget is spent, or (`reason` `stream_limit`) 4 downloads are open: retry after `Retry-After` |
| 502 | `telephony.provider_error` | The PBX did not answer usably; retry later, then escalate with the request id |
| 503 | `telephony.provider_unavailable` | The PBX is failing or busy; retry after `Retry-After` |

Writes (refused before anything is sent):

| Status | Code | What to do |
|---|---|---|
| 400 | `request.validation_failed` | Send an `Idempotency-Key` of 8 to 128 printable characters, and fix the body |
| 403 | `telephony.not_available` | Onboarding jobs are not switched on in this environment; use the single writes |
| 403 | `telephony.writes_disabled` | Turn on the connection's write switch |
| 403 | `telephony.operation_disabled` | This write is switched off by the runtime |
| 409, on `/workflows/...` 422 | `telephony.idempotency_conflict` | The key was used for another request; use a new key |
| 409 | `telephony.request_superseded` | A retry of this key replaced the request; send the same request again |
| 415 | `telephony.json_required` | Send the body with `Content-Type: application/json`. When the operation has required fields, a body without it answers `400 request.validation_failed` instead |
| 422 | `telephony.field_not_supported` | Leave out the fields in `fields` (`keys`: the PBXware IVR keys to keep) |
| 422 | `telephony.validation_failed` | Fix the fields in `fields`: this PBX requires them or refuses their value |
| 422 | `telephony.capability_not_supported` | This connection cannot do the write (`reason`, `missing`) |
| 503 | `telephony.state_unavailable` | Retry the same request with the same key |

The reads table above applies to writes too (`connection.not_found`,
`telephony.connection_not_active`, `telephony.rate_limited`,
`telephony.provider_unavailable` and so on).

A write's `error.code` once it ran (`status` `failed`):

| Code | What happened |
|---|---|
| `telephony.outcome_unknown` | The answer was lost. Send the same request with the same key |
| `telephony.write_not_started` | Nothing reached the PBX (a check before the write kept failing, or the write waited more than 30 minutes to be sent). If you have not changed the object since, send the same request with the same key: it is sent once, as the newest write |
| `telephony.outcome_unverifiable` | An update may have applied but cannot be read back (it sets a password or PIN, or the read kept failing). Send it again with a new key |
| `telephony.write_unrecorded` | The write may have reached the PBX but the runtime could not record it (`may_have_been_sent` is true). Check the PBX before sending anything again; the key is closed |
| `telephony.partially_applied` | The object exists (`error.id`) but `error.fields` were not stored; update `error.id` to finish it |
| `telephony.conflict` | The PBX already has an object like this (for example the number is taken) |
| `telephony.not_found` | The object to change or delete is not on the PBX |
| `telephony.validation_failed` | The PBX refused a value (`error.fields` when known) |
| `telephony.forbidden` | The PBX's API key may not do this (for example on this PBX tenant) |
| `telephony.field_not_supported` | This PBX cannot make this change |
| `telephony.provider_refused` | The PBX refused the change and made none; `error.message` has its words |
| `telephony.write_not_applied` | The PBX did not make the change |
| `telephony.writes_disabled` | The write switch was turned off before the write was sent |
| `telephony.operation_disabled` | The write was switched off by the runtime |
| `telephony.provider_error` | The PBX or the runtime failed; treat any other code the same way |

`error.message` says what to do and, for a PBX refusal, includes the PBX's
own words when they are safe to show. Before you send a change again, read
`error.may_have_been_sent`, as
[Idempotency and unknown outcomes](#idempotency-and-unknown-outcomes) says:
`true` means the same key only, never a new one.

## Build with an agent

The [Developer MCP server](https://api.integrationengine.ca/console/developer-docs/mcp.html) lets a coding agent (Claude Code, Codex,
Cursor and others) build and debug this integration with you, on sandbox
(staging) and production. See
[Build a PBX integration](https://api.integrationengine.ca/console/developer-docs/mcp.html#build-a-pbx-integration) for the steps.

- **Plan.** `list_telephony_operations` lists every operation with its path,
  the PBX products that support it, the switches it needs and whether it is
  live. `get_telephony_operation_example` gives a complete request; with
  `vendor` it meets that PBX's own field rules.
- **Check.** `validate_telephony_request` checks a method, path, query and
  body and answers with the error code this API would give, without sending
  anything.
- **Connect and try.** `create_pbx_connect_link` gives a 15-minute link where
  a person types the PBX address and API key; the agent never sees the key.
  `run_telephony_read` runs one read on that connection (never audio or
  `sip-credentials`), at most 30 per connection per hour, and counts against
  the PBX's request budget.
- **Debug.** `list_telephony_requests` and `get_telephony_request` show your
  app's failed requests of the last 72 hours (at most the newest 1,000 per
  customer), with the code, the refused
  fields and the `X-Request-Id`. Successful requests and requests refused
  before the signature and customer check are not kept. `explain_error` says
  what a code means and, for a write, whether to send it again with the same
  `Idempotency-Key`, a new one, or not at all.
- **Switch writes on.** An app owner's agent can call `set_telephony_writes`.
  The switch for PBX tenant edits (`server_admin_writes_enabled`) stays in
  the developer portal.

No tool takes or returns a PBX API key or a SIP password. Your app's own code
sends the `/v1/telephony` requests with its service key.

## SDK

PHP SDK and Laravel package 1.19.0 and later. The TypeScript and Python
clients are not published yet.

PHP (Laravel: `IntegrationRuntime::telephony()`):

```php
use Ezee\IntegrationRuntime\Telephony;

$telephony = new Telephony($client);
$connection = $telephony->connect($tenantId, 'pbxware', 'pbx.example.com', $apiKey, 'connect-pbx-42',
    minVersions: ['pbxware' => '7.0'], requiredCapabilities: ['extensions.list']);
$connectionId = $connection['connection_id'];

// Or the hosted form:
$session = $telephony->connectSession($tenantId, 'fusionpbx', $returnUrl, $state);
// Redirect to $session['connect_url']; on return:
$result = $telephony->connectResult($tenantId, $storedSessionId);

$capabilities = $telephony->capabilities($tenantId, $connectionId);
$pbxTenants = $telephony->pbxTenants($tenantId, $connectionId, limit: 100);
$packages = $telephony->packages($tenantId, $connectionId);           // PBXware
$trunks = $telephony->list($tenantId, $connectionId, $pbxTenantId, 'trunks');
$greetings = $telephony->list($tenantId, $connectionId, $pbxTenantId, 'greetings'); // FusionPBX
$cursor = null;
do {
    $page = $telephony->list($tenantId, $connectionId, $pbxTenantId, 'extensions',
        array_filter(['limit' => 100, 'cursor' => $cursor]));
    foreach ($page['data'] as $extension) {
        // ...
    }
    $cursor = $page['meta']['next_cursor'] ?? null;
} while ($cursor !== null);

$calls = $telephony->list($tenantId, $connectionId, $pbxTenantId, 'cdrs', [
    'start' => '2026-12-01T00:00:00-05:00',
    'end' => '2026-12-08T00:00:00-05:00',
]);
$audio = $telephony->recordingAudio($tenantId, $connectionId, $pbxTenantId, $recordingId);
file_put_contents('/tmp/recording.wav', $audio->getBody()->getContents());

$telephony->updateSettings($tenantId, $connectionId, version: '5.3.2');

// Writes: turn the switch on once, then use a new key for each change.
$telephony->updateSettings($tenantId, $connectionId, writesEnabled: true);
$outcome = $telephony->create($tenantId, $connectionId, $pbxTenantId, 'extensions', 'ext-201-create',
    ['number' => '201', 'name' => 'Front desk', 'email' => 'desk@example.com', 'password' => $sipPassword]);
if (! Telephony::isFinished($outcome)) {
    $outcome = $telephony->waitFor($tenantId, $outcome['job_id']);
}
if ($outcome['status'] === 'failed') {
    if (Telephony::mayHaveBeenSent($outcome)) {
        // Send the same request with the same key: read back, never sent twice.
    } elseif (($id = Telephony::partiallyAppliedId($outcome)) !== null) {
        // The object exists as $id: update it with the fields in Telephony::errorFields($outcome).
    } else {
        // Fix the cause ($outcome['error']['message'], Telephony::errorFields($outcome)), then use a new key.
    }
}
$telephony->update($tenantId, $connectionId, $pbxTenantId, 'ring-groups', $ringGroupId, 'rg-7-rename', ['name' => 'Sales']);
$telephony->delete($tenantId, $connectionId, $pbxTenantId, 'extensions', $extensionId, 'ext-201-delete');
```

TypeScript:

```ts
const telephony = new Telephony(client);
const connection = await telephony.connect(tenantId, "pbxware", "pbx.example.com", apiKey, "connect-pbx-42", {
  requiredCapabilities: ["extensions.list"],
});
const page = await telephony.list(tenantId, connectionId, pbxTenantId, "extensions", { limit: 100 });
const audio = await telephony.recordingAudio(tenantId, connectionId, pbxTenantId, recordingId, {
  range: "bytes=0-",
});
const bytes = new Uint8Array(await audio.arrayBuffer());

let outcome = await telephony.create(tenantId, connectionId, pbxTenantId, "extensions", "ext-201-create", {
  number: "201",
  name: "Front desk",
});
if (!Telephony.isFinished(outcome)) outcome = await telephony.waitFor(tenantId, String(outcome.job_id));
if (outcome.status === "failed" && Telephony.mayHaveBeenSent(outcome)) {
  // Send the same request with the same key, never a new one.
}
```

Python:

```python
telephony = Telephony(client)
connection = telephony.connect(
    tenant_id, "pbxware", "pbx.example.com", api_key, "connect-pbx-42",
    required_capabilities=["extensions.list"],
)
page = telephony.list(tenant_id, connection_id, pbx_tenant_id, "extensions", {"limit": 100})
audio = telephony.recording_audio(tenant_id, connection_id, pbx_tenant_id, recording_id)
data = audio.content

outcome = telephony.create(
    tenant_id, connection_id, pbx_tenant_id, "extensions", "ext-201-create",
    {"number": "201", "name": "Front desk"},
)
if not Telephony.is_finished(outcome):
    outcome = telephony.wait_for(tenant_id, outcome["job_id"])
if outcome["status"] == "failed" and Telephony.may_have_been_sent(outcome):
    pass  # send the same request with the same key, never a new one
```

Other methods: `connectSession`/`connect_session`, `connectResult`,
`settings`, `updateSettings`/`update_settings`, `capabilities`,
`pbxTenant`/`pbx_tenant`, `get` (one resource by id), `sipCredentials`,
`voicemailMessages`, `stats`, `voicemailAudio`, `createPbxTenant`/
`create_pbx_tenant`, `deleteVoicemailMessage`/`delete_voicemail_message`,
`operation`, `isOutcomeUnknown`/`is_outcome_unknown`,
`mayHaveBeenSent`/`may_have_been_sent`,
`partiallyAppliedId`/`partially_applied_id` and
`errorFields`/`error_fields`. `updatePbxTenant`
and `deletePbxTenant` need the server owner's switch (see [PBX tenants](#pbx-tenants)).
