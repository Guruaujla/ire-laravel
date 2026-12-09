# Telephony API

> **Not available yet.** The Telephony API is being built. No PBX server can
> be connected in production yet, so every call below answers
> `404 connection.not_found` there. This page describes the API as it will
> ship, so you can plan your integration. Changing a PBX (creating
> extensions, numbers, ring groups and so on) comes later and is not on this
> page yet.

The Telephony API connects your app to a customer's own PBX server and reads
it with the same code for every PBX. Two PBX products are supported:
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
   (`Telephony`). See [SDK](#sdk).
2. Register or resolve the runtime `tenant_id` (`POST /v1/tenants`).
3. Connect the customer's PBX server (see [Connect a PBX server](#connect-a-pbx-server)).
   Store the `connection_id`.
4. Read what the connection can do (see [Capabilities](#capabilities)).
5. Read PBX tenants, extensions, numbers, call records and audio (see
   [Reads](#reads)).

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

Each PBX connection has two settings:

- `writes_enabled`: whether your app may change this PBX through the API.
  Off until you turn it on. Writes are not available yet, so this only
  matters later.
- `version`: the declared server version, only for a server that does not
  report its own (`version_source` is not `probed`).

`GET /v1/telephony/connections/{connection_id}/settings?tenant_id=…` answers:

```json
{
  "data": {
    "writes_enabled": false,
    "version": "5.3.2",
    "version_source": "declared",
    "version_checked_at": "2026-12-08T10:00:00.000Z",
    "capabilities_checked_at": "2026-12-08T10:00:00.000Z"
  },
  "meta": { "request_id": "…", "connection_id": "…", "provider_key": "fusionpbx" }
}
```

`PATCH` the same path with `writes_enabled`, `version` or both. Fields left
out keep their value. Turning writes on needs a connected connection; turning
them off works in any connection status. Setting `version` on a server that
reports its own is `409 telephony.version_probed`; a version the stored probe
of the current key contradicts is `422 telephony.version_mismatch`.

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
  (switched off by the runtime) or `writes_disabled` (the connection's write
  switch is off). Treat an unknown reason as not supported.
- `unsupported_fields`, `required_fields` and `field_rules` describe fields
  this PBX handles differently.
- The answer reads the stored probe of the current key. `refresh=true` (or
  no stored probe yet) probes the server first. A failed probe keeps the last
  stored one and adds a warning in `meta.warnings`; an operation the probe
  could not test is listed in a warning starting `unverified:`.

## Reads

Every read is a `GET` under
`/v1/telephony/connections/{connection_id}` with `?tenant_id=…`. `{pbx_tenant}`
is a PBX tenant `id` from the PBX tenant list.

| Path | What it returns |
|---|---|
| `/pbx-tenants` | PBX tenants (customer domains) on this server |
| `/pbx-tenants/{pbx_tenant}` | One PBX tenant |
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
  `422 telephony.field_not_supported`).
- `recordings` takes `start` and `end` (both or neither, at most 31 days);
  without them it reads the last 31 days.
- `stats` needs `start` and `end`, at most 366 days apart.
- On PBXware, `cdrs`, `recordings` and `stats` read the call records of the
  window plus one day on each side, and at most 10,000 of them. A busier
  window is refused with `422 telephony.validation_failed`: send a shorter
  one (for `stats`, add up several shorter windows).

`sip-credentials` answers carry the extension's SIP password. They are sent
with `Cache-Control: no-store` and never logged or stored by the runtime. Do
not log them either.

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

## Errors

Switch on `code`, never on the title. Every answer carries a `request_id`;
give it to support when you escalate.

Connecting (`POST /v1/connections/credentials` and the hosted form):

| Status | Code | What to do |
|---|---|---|
| 400 | `credentials.invalid_fields` | Send `host` and `api_key` only, and no `environment` |
| 400 | `credentials.provider_not_supported` | Use `fusionpbx` or `pbxware` |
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
| 403 | `telephony.forbidden` | The PBX refused this read for this API key |
| 404 | `connection.not_found` | No such PBX connection for this tenant (in production: no PBX can be connected yet) |
| 404 | `telephony.not_found` | No such PBX tenant or resource on the server |
| 409 | `telephony.connection_not_active` | The connection is not connected, or its key changed during the read: reconnect it, or retry |
| 409 | `telephony.version_probed` | The server reports its own version; it cannot be set |
| 409 | `telephony.settings_conflict` | The connection's key changed while the change ran; retry |
| 416 | `telephony.range_not_satisfiable` | The range lies outside the audio file |
| 422 | `telephony.capability_not_supported` | This connection cannot do the read (`reason`, and `missing` permissions as a comma-separated string) |
| 422 | `telephony.field_not_supported` | This PBX does not support a filter value (PBXware `direction=local`) |
| 422 | `telephony.validation_failed` | The PBX refused the request, or a PBXware window has more than 10,000 call records: send a shorter window |
| 422 | `telephony.version_mismatch` | The declared version disagrees with the stored probe |
| 429 | `telephony.rate_limited` | This connection's request budget is spent, or (`reason` `stream_limit`) 4 downloads are open: retry after `Retry-After` |
| 502 | `telephony.provider_error` | The PBX did not answer usably; retry later, then escalate with the request id |
| 503 | `telephony.provider_unavailable` | The PBX is failing or busy; retry after `Retry-After` |

## SDK

The SDK methods are in the next SDK releases. Writes come later.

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
```

Other methods: `connectSession`/`connect_session`, `connectResult`,
`settings`, `updateSettings`/`update_settings`, `capabilities`,
`pbxTenant`/`pbx_tenant`, `get` (one resource by id), `sipCredentials`,
`voicemailMessages`, `stats` and `voicemailAudio`.
