# Email API

The provider-neutral Email API sends email from a person's own mailbox. Each
person connects their mailbox once; your app then sends on their behalf and
the message appears in their Sent folder. Your code is the same for every
provider: Gmail, and Outlook on Microsoft 365. Any app can use any email provider
that is enabled for it; nothing is tied to one product.

Requests carry your own message id (`external_ref`) and provider-neutral
fields. They never carry provider ids or raw headers.

Your coding agent can read this guide and check your app's setup, customers and
failed jobs through the
[Developer MCP server](https://api.integrationengine.ca/console/developer-docs/mcp.html).

Gmail sending is live. `GET /v1/email/providers` lists the operations
switched on (`operations_enabled`); show the connect button only when a
provider is `enabled`. Attachments are supported (see
[Attachments](#attachments)).

Not available yet:

- Outlook mailboxes (Microsoft 365) are coming next. The guide is ready
  ([Send email from Outlook](#send-email-from-outlook)), but production does
  not accept `microsoft-mail` yet: show its connect button only when the
  provider is `enabled`.
- [Reading a mailbox](#read-a-mailbox) and [new-mail webhooks](#new-mail) are
  coming next, for Outlook. Read only connections whose
  `granted_capabilities.read` is true, and only while the provider's
  `operations_enabled` lists `message.read`. Gmail mailboxes cannot be read or
  followed yet.
- [Marking messages read](#mark-messages-read-or-unread) is coming next, for
  Outlook, while `operations_enabled` lists `message.update`.
- Bounce detection is not available yet.

> **Google Testing mode.** Until Google finishes verifying the send
> permission, the Google app behind Gmail connections is in Testing mode:
>
> - Only Google accounts invited as test users can connect. There are at most
>   100 test users, and Gmail, Google Calendar and Google Meet share them.
>   Ask support to invite an account before that person connects.
> - Anyone else sees Google's "Access blocked" page and never comes back to
>   your app. The connect session stays `pending` and then `expired` (see
>   [Connect callback](#connect-callback)), so treat a session that is still
>   `pending` after a few minutes as "did not finish".
> - Invited people see an "unverified app" warning (they can continue).
> - A connection lasts 7 days. After that, sends end
>   `email.reconnect_required` and the person connects again.

## Steps

1. Sign every `/v1` request. Use an SDK: PHP (`Email`), the Laravel
   package (`IntegrationRuntime::email()`). The TypeScript and Python SDKs are not published
   to npm or PyPI yet; from those languages, sign the requests yourself.
   [SDK versions](#sdk-versions) has the version each feature needs.
2. Register or resolve the runtime `tenant_id` (`POST /v1/tenants`).
3. Connect each person's mailbox (see [Send email from Gmail](#send-email-from-gmail)).
4. `GET /v1/email/providers?tenant_id=…` returns each provider's capabilities
   and the tenant's mailbox `connections`: `connection_id`, `principal_ref`
   (your id for the person), the verified `mailbox` address and `status`.
   Store the `connection_id` against your user.
5. Send with `POST /v1/email/operations` and store `message_ref`.

## Send email from Gmail

Each person who will send connects their own Google account (Google Workspace
or personal Gmail).

1. Start a connect session for that person:

   ```json
   POST /v1/connections/connect-session
   {
     "tenant_id": "…",
     "provider_key": "google-mail",
     "principal_ref": "user-123",
     "principal_label": "Front desk",
     "return_url": "https://your-app.example/settings/email"
   }
   ```

   `principal_ref` is your own id for the person. Connecting the same
   `principal_ref` again reconnects their mailbox instead of adding one. The
   answer's `connection_id` is only reserved for this attempt: a second start
   before the first is finished has another id. Store the
   answer's `session_id` against the person who started it.
2. Send the person to `authorize_url`. Google asks them to allow "Send email on
   your behalf". They must leave that box ticked.
3. When they come back to your `return_url`, confirm the outcome from your
   server with `GET /v1/connections/connect-session/{session_id}` (see
   [Connect callback](#connect-callback)). Never trust `connection_id` from
   the URL.
4. `GET /v1/email/providers` lists the connection with
   `mailbox` (their address), `status` `connected` and
   `granted_capabilities.send`. If `send` is `false`, they unticked the box:
   ask them to connect again. A connection whose sign-in ended stays in the
   list with `status` `reconnect_required`: show a reconnect button that
   starts a connect session with the same `principal_ref`.

PHP (Laravel: `IntegrationRuntime::email()`):

```php
$session = $email->connect($tenantId, 'user-123', $returnUrl, $state, principalLabel: 'Front desk');
// store $session['session_id'] with the user, redirect to $session['authorize_url'].
// On return (after checking $state):
$result = $email->connectResult($tenantId, $storedSessionId);
if ($result['connection_id'] !== null && $result['principal_ref'] === 'user-123'
    && ($result['status'] === 'completed' || $result['reason'] === 'grant_already_exists')) {
    // store $result['connection_id'] for this user
}
// later:
$email->disconnect($tenantId, $connectionId, $disconnectKey);
```

TypeScript:

```ts
const email = new Email(client);
const session = await email.connect(tenantId, "user-123", returnUrl, state, {
  principalLabel: "Front desk",
});
// On return (after checking state):
const result = await email.connectResult(tenantId, storedSessionId);
// later:
await email.disconnect(tenantId, connectionId, disconnectKey);
```

Python:

```python
email = Email(client)
session = email.connect(tenant_id, "user-123", return_url, state, principal_label="Front desk")
# On return (after checking state):
result = email.connect_result(tenant_id, stored_session_id)
# later:
email.disconnect(tenant_id, connection_id, disconnect_key)
```

Check `result` exactly as in the PHP example before you store the connection.

The runtime asks Google only for permission to send (`gmail.send`) and the
person's address. It cannot read their mail.

A Gmail connection and a Google Calendar connection for the same person are
separate: each asks for its own permission, and connecting one does not
connect or change the other.

To disconnect, send `POST /v1/connections/{id}/disconnect` with
`provider_key` `google-mail` and the `provider_account_id` from
`GET /v1/email/providers` or `GET /v1/connections/{id}` (the SDK's
`disconnect()` reads it for you). Disconnecting stops all sending and deletes the
runtime's tokens; the app stays listed in the person's Google account
(myaccount.google.com/permissions) until they remove it there.

## Send email from Outlook

Each person who will send connects their own Microsoft 365 work or school
account. Personal accounts (outlook.com, hotmail.com) cannot connect, and
neither can a mailbox on a customer's own Exchange server.

Everything works as for Gmail, with `provider_key` `microsoft-mail`: the
connect session, the signed outcome, sending, results and disconnecting.

```php
$session = $email->connect($tenantId, 'user-123', $returnUrl, $state, 'microsoft-mail', 'Front desk');
```

```ts
const session = await email.connect(tenantId, "user-123", returnUrl, state, {
  providerKey: "microsoft-mail",
  principalLabel: "Front desk",
});
```

```python
session = email.connect(
    tenant_id, "user-123", return_url, state, "microsoft-mail", principal_label="Front desk"
)
```

What differs from Gmail:

- **An administrator usually approves first.** See
  [Microsoft administrator approval](#microsoft-administrator-approval).
- **Message size:** up to 35 MB as sent, the same as Gmail. Some organizations
  set a lower limit in Microsoft 365: a message over it ends
  `email.provider_refused` with nothing sent. Read `max_message_bytes` and
  `max_attachment_bytes` rather than a fixed number.
- **Large messages take longer:** over 3 MB, the runtime adds the files to the
  message one by one before it sends it. If one cannot be added, nothing is
  sent.
- **Replies** thread by their headers only: Outlook does not accept a
  conversation id, so `reply.thread_id` is returned in `fields_ignored`.
  `reply.internet_message_id` and `reply.provider_message_id` work as
  described in [Replies](#replies).
- **`from.email`** needs a send-as right on that address in Microsoft 365.
  Without it the send ends `email.send_as_denied` with nothing sent.
- The message is prepared as a draft and then sent, so it can be in the
  person's Drafts folder for a moment. A refused send removes its draft. After
  `email.send_uncertain`, or an `email.provider_error` caused by a lost answer
  from Outlook, a draft can stay there: before you send the message again, tell
  the person to delete that draft rather than send it.

The runtime asks Microsoft for permission to sign the person in, read their
name and address, send mail, and create the draft each send starts from
(`Mail.ReadWrite`). Microsoft has no smaller permission for creating a draft.
The same permission lets your app [read the mailbox](#read-a-mailbox). The
runtime reads it only when your app asks, and stores nothing it reads.

Disconnecting deletes the runtime's tokens. The app stays listed at
myapps.microsoft.com until the person or their administrator removes it.

### Microsoft administrator approval

By default Microsoft 365 does not let people approve mail permissions
themselves. Their administrator approves the app once for the whole
organization, and then everyone there can connect.

- `admin_consent_url` on the `microsoft-mail` entry of
  `GET /v1/email/providers` is the approval page. It is the same link for all
  of your customers and holds nothing secret. Show it in your settings page,
  so a customer can send it to their administrator before anyone connects.
- The administrator signs in, checks the permissions and accepts. They end on
  a page that says it is done.
- A person who connects before that sees Microsoft's "Need admin approval"
  page. If Microsoft sends them back, the connect fails with `reason`
  `admin_consent_required`: show the approval link. If they close the page
  instead, the session stays `pending` and then `expired`.

## Connect callback

After Google or Microsoft, the browser comes back to your `return_url` with these query
parameters:

| Parameter | Value |
|---|---|
| `status` | `connected`, `already_connected` (the same consent finished twice) or `failed` |
| `connection_id` | The connection, on success. On `failed` with `grant_already_exists`, the existing mailbox connection |
| `reason` | On `failed` only: why (table below) |
| `state` | Your own `state`, if you sent one: check it matches what you stored |

The `return_url` origin (scheme and host) must be registered under Return URLs
on your app page in the Console. Otherwise starting the connect session is
refused with `400 connect.return_url_not_allowed`.

**These parameters are not signed.** The person in the browser can change
them, for example to name another mailbox connection in the tenant. Before
you store a connection for a person, confirm the outcome from your server:

```json
GET /v1/connections/connect-session/{session_id}?tenant_id=…
{
  "session_id": "…",
  "provider_key": "google-mail",
  "status": "failed",
  "reason": "grant_already_exists",
  "connection_id": "…",
  "principal_ref": "user-456",
  "expires_at": 1764400000
}
```

Use the `session_id` you stored when you started the session for that person,
not one from the URL, and check `principal_ref` is that person. SDK:
`connectResult()` (PHP and Laravel), `Connections.result()` (TypeScript and
Python).

- `status`: `pending` (the person has not finished, or never came back),
  `completed`, `failed` or `expired`. A session that is still `pending` past
  `expires_at` reads `expired`: start a new one.
- `reason`: for `failed`, the same value the URL carried; `null` otherwise.
  (A late return carries `session_expired` on the URL and reads `expired`
  here; `callback_in_progress` reads `pending`.)
- `connection_id`: on `completed`, the person's connection. On `failed` with
  `grant_already_exists`, the tenant's existing connection for that mailbox
  (see [Team inboxes](#team-inboxes)). `null` otherwise.
- An unknown session id, or one from another tenant, answers
  `404 connect_session.not_found`.

This read works the same for every provider (accounting, calendar, meetings,
email).

Failure reasons for a mailbox connect, and what to tell the person:

| `reason` | Meaning | Tell the person |
|---|---|---|
| `access_denied` | They cancelled at Google or Microsoft, or their Google Workspace admin blocked the app | "You cancelled the connection, or your administrator blocked it. Try again, or ask your administrator to allow the app." |
| `admin_consent_required` | Outlook: their Microsoft 365 administrator must approve the app first (see [Microsoft administrator approval](#microsoft-administrator-approval)) | "Your administrator must approve this app. Send them this link, then connect again." |
| `principal_mismatch` | They signed in with a different account than the one this connection uses (see [A person leaves or switches account](#a-person-leaves-or-switches-account)) | "Sign in with the account you connected before, or disconnect it first to switch accounts." |
| `account_changed` | The account changed during the connect | "Connect again with the account you want to use." |
| `grant_already_exists` | That mailbox is already connected in this tenant by someone else. With `connection_id`, use that connection (see [Team inboxes](#team-inboxes)). Without it, the mailbox belongs to another person here | "This mailbox is already connected." |
| `refresh_token_required` | Google did not give a lasting sign-in | "Remove the app under your Google account's third-party access, then connect again." |
| `callback_in_progress` | The same consent is still finishing (for example a second tab). The session read stays `pending` | Wait a moment, then read the session again |
| `session_expired` | They came back after the connect link had expired. The session read says `expired` with no `reason` | "That took too long. Connect again." |
| `account_unverified` | Outlook: the account has no mailbox address, or Microsoft named another account | "Sign in with the work account that has your mailbox." |
| `verification_unavailable` | Outlook: Microsoft did not answer when the mailbox was checked | "Something went wrong while connecting. Try again in a few minutes." |
| `tenant_inactive`, `connection_changed`, `provider_error` | Something went wrong while connecting | "Something went wrong while connecting. Try again in a few minutes." |

If the person unticked "Send email on your behalf", the connect still
completes; `granted_capabilities.send` is `false` (ask them to connect again).

## Team inboxes

A Google account has one connection per tenant. Connect a shared mailbox (for
example support@) once, under a mailbox id of your own such as
`principal_ref` `mailbox:support`, not under one person's id. Then the
connection does not depend on that person: anyone who knows the mailbox's
Google sign-in can reconnect it later with the same `principal_ref`. In your
product, give each team member access to that `connection_id`; they do not
need to connect themselves.

If a team member connects the mailbox anyway, the connect fails with
`reason=grant_already_exists` and the [session read](#connect-callback)
returns the existing `connection_id`. Use that connection for them too;
nothing about it changes. Do not send members through connect again and
again: each try makes Google issue a new sign-in for the mailbox, and Google
keeps only a limited number per account, so many tries can end the stored
one (`reconnect_required`).

- Check the connection's `status` (`GET /v1/connections/{id}`). If it is not
  `connected` (for example its first connect is still finishing, or it was
  disconnected), reconnect it with the `principal_ref` it was first connected
  under.
- Sending is authorized per connection, not per person: everyone you give the
  id to sends as that mailbox.
- Disconnecting the mailbox, from anyone's screen, disconnects it for
  everyone using it. So does a support request to remove its stored content.
- On a first connect by a second person, the `connection_id` returned when
  that connect started is never created.
- Gmail delegated mailboxes and Google Groups inboxes cannot be connected.

## A person leaves or switches account

A connection stays bound to the Google account that connected it. While it is
connected, or only needs a reconnect, signing in with another Google account
fails with `reason=principal_mismatch`.

- **Someone leaves the company:** disconnect their connection
  (`POST /v1/connections/{id}/disconnect`, SDK `disconnect()`). Their sent
  messages stay readable with `sent()` for 90 days. A team inbox connected
  under a mailbox id (`mailbox:support`) is not affected.
- **Switch a person to another Google account:** disconnect first, then
  connect again with the same `principal_ref` and sign in with the other
  account. The same `connection_id` now sends from that account.
- If the other account is already connected for someone else in the tenant,
  the connect fails with `reason=grant_already_exists` (see
  [Team inboxes](#team-inboxes)).

## Capabilities

Each provider in `GET /v1/email/providers` has:

| Field | Meaning |
|---|---|
| `send` | `message.send` is supported |
| `send_mode` | `at_most_once`: a send whose answer was lost is never sent again by the runtime. `safe`: a lost send is found again before any retry |
| `read` | The mailbox's messages can be read (see [Read a mailbox](#read-a-mailbox)) |
| `mark_read` | Messages can be marked read or unread (see [Mark messages read or unread](#mark-messages-read-or-unread)) |
| `push` | New mail is announced as webhooks (see [New mail](#new-mail)) |
| `reply` | A reply can join the conversation in the sender's mailbox |
| `reply_threading` | `provider`: a reply joins the sender's provider thread (`reply.thread_id`, or a reply to a message sent here). `headers_only`: replies thread by `In-Reply-To`/`References` only |
| `attachments` | Attachments can be sent (see [Attachments](#attachments)) |
| `inline_attachments` | An attachment can be shown inside the HTML body (`content_id`) |
| `max_message_bytes` | The largest message, as sent: headers, bodies and attachments after base64 encoding (about 4/3 of the file sizes) |
| `max_attachment_bytes` | The largest single upload (the largest file that fits in one message) |
| `personal_accounts` | Personal (consumer) accounts can connect |
| `max_recipients` | The most recipients one message may name |

Gmail today: `send`, `reply`, `attachments` and `inline_attachments` true,
`reply_threading` `provider`, `send_mode` `at_most_once`, `read`,
`mark_read` and `push` false, `personal_accounts` true, `max_recipients` 500, `max_message_bytes`
35,000,000 (Gmail's 35 MB) and `max_attachment_bytes` 25,528,989 (about
25 MB, Gmail's attachment size).

Outlook: the same, except `read`, `mark_read` and `push` true, `reply_threading` `headers_only` and
`personal_accounts` false. Its provider entry also has
`admin_consent_url` (null for Gmail).

Each connection has its own `capabilities` (read these for that mailbox; the
provider's are the best case), `granted_capabilities` (what the person
allowed) and `consent` (`full` or `partial`; `null` when unknown).

## Send a message

```json
POST /v1/email/operations
{
  "tenant_id": "…",
  "connection_id": "…",
  "operation": "message.send",
  "idempotency_key": "invoice-1042-email-1",
  "message": {
    "external_ref": "invoice-1042-email-1",
    "to": [{ "email": "customer@example.com", "name": "Ana Lopez" }],
    "cc": [],
    "bcc": [],
    "reply_to": [{ "email": "billing@your-company.example" }],
    "from": { "name": "Ana from Maple Dental", "email": "billing@maple-dental.example" },
    "subject": "Your invoice 1042",
    "text": "Hello Ana, …",
    "html": "<p>Hello Ana, …</p>"
  }
}
```

PHP (Laravel: `IntegrationRuntime::email()->send(...)`):

```php
$email = new Email($client);
// null idempotency key: the SDK uses external_ref, so a resend replays.
$status = $email->send($tenantId, $connectionId, null, [
    'external_ref' => 'invoice-1042-email-1',
    'to' => [['email' => 'customer@example.com', 'name' => 'Ana Lopez']],
    'subject' => 'Your invoice 1042',
    'text' => 'Hello Ana, …',
]);
if (!Email::isFinished($status)) {
    $status = $email->waitFor($tenantId, $status['job_id'], timeoutSeconds: 60);
}
if (!Email::isFinished($status)) {
    // Still running: keep job_id and read it again later.
} else {
    $decision = Email::decisionFor($status); // null when it was submitted
}
```

TypeScript:

```ts
let status = await email.send(tenantId, connectionId, null, {
  external_ref: "invoice-1042-email-1",
  to: [{ email: "customer@example.com", name: "Ana Lopez" }],
  subject: "Your invoice 1042",
  text: "Hello Ana, …",
});
if (!Email.isFinished(status)) {
  status = await email.waitFor(tenantId, String(status.job_id), { timeoutSeconds: 60 });
}
const decision = Email.isFinished(status) ? Email.decisionFor(status) : null;
```

Python:

```python
status = email.send(tenant_id, connection_id, None, {
    "external_ref": "invoice-1042-email-1",
    "to": [{"email": "customer@example.com", "name": "Ana Lopez"}],
    "subject": "Your invoice 1042",
    "text": "Hello Ana, …",
})
if not Email.is_finished(status):
    status = email.wait_for(tenant_id, status["job_id"], timeout_seconds=60)
decision = Email.decision_for(status) if Email.is_finished(status) else None
```

The runtime waits briefly for the provider. `200` means the send finished:
read `message.status` and `error`. `202` means it is still running: poll
`polling_url` (`GET /v1/email/operations/{job_id}`; SDK: `waitFor()`).
`decisionFor()` gives the SDK decision for a finished send's `error.code`
(null when there is no error, including a send that has not finished, so
check `isFinished()` first). For `email.send_uncertain` the message may have
gone out: check the person's Sent folder or with the recipient before
sending it again. Any other `review_and_resubmit` code means nothing was
sent: fix what the code says and send again with a new `external_ref` and
`retry_of`.

Rules:

- `external_ref` is your id for this message, unique per connection.
- At least one recipient across `to`, `cc` and `bcc`, at most the provider's
  `max_recipients` (500 for Gmail and Outlook). More answers `400 email.too_many_recipients`.
- `subject` at most 998 bytes. `text` and/or `html`, at most 512 KB together.
  A message needs one of them, but an empty string counts: a template that
  renders to nothing sends a blank email, so check it before you send.
- Addresses are plain addresses (`person@example.com`); display names go in
  `name`. Non-English subjects and names are encoded for you, and
  international domains (`ana@exämple.com`) are converted for you.
- `from.name` sets the sender's display name. `from.email` sets the From
  address; without it the address is the connected mailbox. The runtime
  checks the address's syntax only and the provider decides whether the
  mailbox may send as it. Gmail sends from a verified
  [send-as alias](https://support.google.com/mail/answer/22370) of the
  account and may replace an unverified alias with the mailbox address; the
  runtime has send-only access, so it cannot read back which From Gmail
  used. `from.email` is part of the request, so a same-key retry with a
  different From answers `409 email.idempotency_conflict`.
- No line breaks or other control characters in the subject, names,
  addresses or ids.
- To reply in the same conversation, see [Replies](#replies).
- No custom headers.

## Attachments

Upload each file first, then name it in the message.

1. `POST /v1/email/attachments?tenant_id=…&connection_id=…` with the file's
   bytes as the body, its media type as `Content-Type`, and `Content-Length`
   (SDK: `uploadAttachment()` or `uploadAttachmentFile()`, which takes the
   media type from the file name; Python
   `upload_attachment()` or `upload_attachment_file()`). The answer is
   `201` with `attachment_ref`, `size`, `sha256` and `expires_at`.
2. Send with `message.attachments`:

```json
"attachments": [
  { "attachment_ref": "att_…", "filename": "invoice-1042.pdf" },
  { "attachment_ref": "att_…", "filename": "logo.png", "content_id": "logo" }
]
```

- `filename` is what the recipient sees (any language; encoded for you).
  `content_type` overrides the upload's media type.
- `content_id` makes the file inline: show it in `html` with
  `<img src="cid:logo">`. Leave it out for an ordinary attachment.
- An upload belongs to one connection and can be used by any number of its
  messages for 24 hours after the upload. A message copies the file when it is
  sent, so the upload expiring later never affects it.
- The whole message must fit `max_message_bytes`; a larger one is refused
  `413 email.message_too_large` and nothing is stored. A larger upload is
  refused `413 email.attachment_too_large`.
- An unknown, expired or unfinished `attachment_ref` is refused
  `409 email.attachment_not_found`: upload the file again.
- The same `idempotency_key` with different attachments (other bytes, file
  names, content types or `content_id`s) is `409 email.idempotency_conflict`.
  A retry that uploaded the same file again (a new `attachment_ref` with the
  same bytes), or that spells out the upload's own `content_type`, is the
  same request and replays.

## Replies

A reply threads in two places: the recipient's mail app (by the `In-Reply-To`
and `References` headers) and the sender's own mailbox (by the provider's
thread).

- **Replying to a message you sent here:** pass its `internet_message_id` as
  `reply.internet_message_id`, or its `provider_message_id` as
  `reply.provider_message_id`. The runtime fills in the whole `References`
  chain and joins the same thread in the sender's mailbox.
- **Replying to a message you read here** (see [Read a mailbox](#read-a-mailbox)):
  pass its `internet_message_id` as `reply.internet_message_id` and its
  `references` as `reply.references` (and, on a provider whose
  `reply_threading` is `provider`, its `thread_id` as `reply.thread_id`). Send
  to its `reply_to` (or `from` when that is empty), and keep the subject
  `Re: …`. Its `provider_message_id` is not enough: see below.
- **Replying to a customer's reply when the mailbox cannot be read** (Gmail):
  reply to your own sent message instead. Pass its `provider_message_id` as
  `reply.provider_message_id` and keep the subject `Re: …`. The reply joins
  the same conversation in the sender's mailbox and in the customer's mail
  app.
- **Replying to a message you received another way** (when you have its headers): pass its Message-ID header as
  `reply.internet_message_id`, its `References` header ids as
  `reply.references` (oldest first, at most 20), and, to join the sender's
  thread, its provider thread id as `reply.thread_id`. Without
  `reply.thread_id` the recipient still sees one conversation, but the reply
  starts a new thread in the sender's own Gmail.
- Keep the subject (`Re: …`): Gmail joins a thread only when it matches.
- Each sent message returns `thread_id`; store it to reply later.
- A `reply.provider_message_id` the runtime did not send on this connection
  (a message you received, for example) is returned in `fields_ignored`, and
  the reply then starts a new conversation unless you also pass
  `reply.internet_message_id`. `reply.thread_id` is always in
  `fields_ignored` on Outlook.
- After the 90-day content removal, a reply to that message still threads,
  with `References` holding only that message's own Message-ID.

## Read a mailbox

Three requests read a connected mailbox, live from the provider. Nothing they
return is stored by the runtime. Coming next, for Outlook only.

| Request | Answer |
|---|---|
| `GET /v1/email/connections/{connection_id}/messages` | A page of messages, newest first |
| `GET /v1/email/connections/{connection_id}/messages/{message_id}` | One message with its body and attachment list |
| `GET /v1/email/connections/{connection_id}/messages/{message_id}/attachments/{attachment_id}` | The file's bytes |

All take `tenant_id` in the query. Check `granted_capabilities.read` on the
connection first: false means the person must reconnect and allow it.

```php
$page = $email->messages($tenantId, $connectionId, ['unread' => true]);
foreach ($page['messages'] as $summary) {
    $message = $email->message($tenantId, $connectionId, $summary['provider_message_id'])['message'];
}
// The next page, with the same query:
$page = $email->messages($tenantId, $connectionId, ['unread' => true, 'cursor' => $page['next_cursor']]);

$file = $email->downloadAttachment($tenantId, $connectionId, $messageId, $attachmentId);
```

```ts
const page = await email.messages(tenantId, connectionId, { unread: true });
const { message } = await email.message(tenantId, connectionId, messageId);
const file = await email.downloadAttachment(tenantId, connectionId, messageId, attachmentId);
```

```python
page = email.messages(tenant_id, connection_id, unread=True)
message = email.message(tenant_id, connection_id, message_id)["message"]
file = email.download_attachment(tenant_id, connection_id, message_id, attachment_id)
```

### List

| Parameter | Meaning |
|---|---|
| `folder` | `inbox` (the default) or `sent` |
| `thread_id` | Every message of one conversation, received and sent, instead of a folder. Deleted and junk mail is left out. Not with `folder`, `q`, `unread` or `received_*` |
| `received_after`, `received_before` | ISO 8601 with an offset. From (included) and until (not included) |
| `unread` | `true`: only messages not read yet |
| `q` | Search text, up to 255 characters, passed to the provider's own search in the folder. Results come in the provider's order. Not with `unread` or `received_*` |
| `include` | `body`: each message carries its full body |
| `limit` | 1 to 100, default 50. With `include=body`: 1 to 20, default 20 |
| `cursor` | The previous page's `next_cursor`, with the same query |

- A bad parameter answers `400 request.validation_failed`; `errors` names it.
  For `query.cursor`, start the list again without `cursor`: it belongs to
  another query, or the provider no longer accepts it. When it names only
  `query`, `message` says why: a parameter this API does not know or that was
  sent twice, or a search or filter the provider refused.
- Read until `next_cursor` is `null`. A page can hold fewer messages than you
  asked for, or none, and still have a next page.
- New mail can arrive between two pages, so the same message can appear twice:
  match on `provider_message_id`, which stays the same when a message moves to
  another folder. When a message is deleted or moved between two pages, one
  message can be missed: list the newest pages again from time to time.
- With `thread_id`, only the messages within one page are in order (newest
  first). Pages of a long conversation are not in order among themselves: read
  them all, then sort by `received_at`.
- Drafts are never listed.
- `change_version` changes when the message changes, its read state included.
  Marking a message unread again can give an earlier value back. Compare it for
  equality to see whether your copy is current.
- `folder` on a message is where it is now: `inbox`, `sent` or `other`.
- To load older mail into your app, walk the pages in your own background job,
  a page at a time, and honor `Retry-After`.

### One message

- `body` has `html` and `text`. The provider keeps one format per message, so
  one of the two is `null`.
- **The HTML is exactly what the sender wrote. Sanitise it, and show it in a
  sandboxed frame.** It can load remote pictures that tell the sender it was
  opened.
- `body_truncated` true: the body was longer than 2 MB and was cut. In a list
  with `include=body` both formats are `null` when the page was too large: read
  that message on its own.
- Reading a message does not mark it as read.
- `attachments` has `attachment_id`, `kind`, `filename`, `content_type`,
  `size_bytes`, `is_inline` and `content_id`. Only `kind` `file` can be
  downloaded; `item` is an attached message or event and `link` a cloud file.
  For a picture inside the HTML (`<img src="cid:logo">`), download the
  attachment whose `content_id` is `logo`.

### Attachments

- The bytes are streamed, with the sender's file name in
  `Content-Disposition`. The name and type come from the sender: scan or treat
  the file as untrusted, and do not open it in your own origin.
- A download is cut after 15 minutes, 100 MiB, or 30 seconds without data. A
  cut download ends with an error, never as a short file.
- An `attachment_id` can stop working. On `404 email.message_not_found`, read
  the message again and use the `attachment_id` it gives now.
- At most 2 downloads of one mailbox run at once. A third answers
  `429 email.rate_limited` with `Retry-After`.

### Mark messages read or unread

`PUT /v1/email/connections/{connection_id}/messages/read-state` changes the state in the
mailbox itself, so the person sees it in Outlook too.

```php
$answer = $email->markRead($tenantId, $connectionId, [$messageId]);        // read
$answer = $email->markRead($tenantId, $connectionId, [$messageId], false); // unread
```

```ts
const { results } = await email.markRead(tenantId, connectionId, [messageId]);
```

```python
results = email.mark_read(tenant_id, connection_id, [message_id])["results"]
```

The body is `{"tenant_id": "…", "message_ids": ["…"], "is_read": true}` with 1
to 20 different ids. The answer is `200` with one result per message, in your
order:

```json
{
  "connection_id": "…",
  "results": [
    { "provider_message_id": "AAMk…", "is_read": true, "error": null },
    {
      "provider_message_id": "AAMl…",
      "is_read": null,
      "error": { "code": "email.rate_limited", "retryable": true }
    }
  ],
  "retry_after_seconds": 3
}
```

- Check every result: some messages can fail while others change.
- `retryable` true: send only those messages again, after
  `retry_after_seconds` (the `Retry-After` header says the same).
  Repeating a request is always safe, so it needs no idempotency key.
- When none was changed because of the provider's limits, the whole request
  answers `429 email.rate_limited` with `Retry-After`. When the provider is
  down it answers `503 email.provider_unavailable`: send it again.
- Check `granted_capabilities.mark_read` on the connection first.

### Pace

Read one mailbox one request at a time. Requests for the same mailbox run one
after another: up to 4 wait their turn for at most 2 seconds, and the rest
answer `429 email.rate_limited` with `Retry-After`. Different mailboxes do not
wait for each other. A mailbox also takes a burst of 20 provider reads, then 10
a second; a list is usually one, a search, a message or a download two, and marking
messages counts one for each message. A download gives
up its turn as soon as the file starts, so a long one does not hold up other
reads. The runtime's own look for [new mail](#new-mail) takes part in this pace.
A send takes the same turn, and one with large attachments can hold it
for several minutes: reads of that mailbox answer `429` until it is done. Reads
do not use up the mailbox's sending pace. To fill a list with bodies, use `include=body`
rather than one request per message.

## Limits

The runtime adds no limits of its own beyond what the request size needs:

- Gmail: about 2,000 messages a day per Google Workspace mailbox and 500 a
  day per personal Gmail account; 500 recipients per message. A mailbox that
  hits its daily limit ends sends `email.provider_limit`.
- Outlook: Microsoft's own limits are 30 messages a minute and 10,000
  recipients a day per mailbox, and 500 recipients per message by default. A
  mailbox over its daily limit ends sends `email.provider_limit`.
- Sends from one mailbox go out one at a time, and never faster than the
  provider's per-mailbox rate (Gmail about 60 a minute, Outlook 30). In practice one mailbox sends about 20
  a minute, because each send waits for the one before it. Different
  mailboxes send at the same time instead of waiting for each other.
- Sends over that pace wait and are retried for you for up to 30 minutes
  from when the send first started. A burst of a few hundred messages from
  one mailbox drains at about 15 to 20 a minute. A send still waiting after
  30 minutes, or one the provider itself throttles, ends
  `email.provider_rate_limited` with nothing sent.
- `POST /v1/email/operations` waits up to about 10 seconds for the provider.
  The first answer is often `202` (still sending): poll it, or send from a
  queued job (see [Laravel queued job](#laravel-queued-job)) rather than
  during a web request.
- `text` and `html` together at most 512 KB, and the request itself at most
  about 1 MB (attachments are uploaded separately, so they do not count).
- Attachments: the provider's own message size (`max_message_bytes`).
- `/v1` requests are limited to 3,000 a minute per app by default, shared by
  all its tenants; the runtime can raise one app's limit to a whole multiple
  of that. Over the limit, the answer is `429 rate_limit.quota_exceeded`
  (its `detail` states the limit for your app): wait for `Retry-After`, then
  retry with the same `idempotency_key`.

## Results

`message.status`:

| Status | Meaning | What to do |
|---|---|---|
| `sending` | In flight | Poll |
| `submitted` | The provider accepted the message for delivery | Done. A later bounce arrives in the person's inbox |
| `send_uncertain` | The provider's answer was lost: the message may or may not have gone out | Ask the person to check their Sent folder. To send it again, use a new `external_ref` with `retry_of` |
| `failed` | Nothing was sent | Act on `error.code` (see [Errors](#errors)), then send again with a new `external_ref` and `retry_of` |

A message is sent at most once. Retrying the same request with the same
`idempotency_key` after a lost response returns the same message and never
sends it twice. The runtime never sends a `send_uncertain` message again on
its own, because email has no way to check safely that the first try did not
arrive.

To send again, use a new `external_ref` and name the earlier one in
`retry_of`. Only a `send_uncertain` or `failed` message can be retried, and
only once (retry the latest attempt if that one also fails).

`GET /v1/email/connections/{id}/sent/{external_ref}` reads a message you sent
(SDK: `sent()`), for example after your own request timed out.

## Webhooks

### Webhook when a write finishes

Every send is a sync job, so a [webhook](webhooks.md#sync_job) that receives
`sync_job.*` events is told when it ends:

| `message.status` | Event | `data.sync_job` |
| --- | --- | --- |
| `submitted` | `sync_job.completed` | `status: "completed"`, `last_error_code: null` |
| usually `failed` or `send_uncertain` | `sync_job.dead_lettered` | `status: "dead_lettered"`, `last_error_code` is the job's own error code (see below) |

- The job id is the send's `job_id`. Read the result with
  `GET /v1/email/operations/{job_id}?tenant_id=…`: the event carries no
  message and `external_object_id` is `null`.
- `operation_key` names the provider: `google-mail.message.send` or
  `microsoft-mail.message.send`. `object_type` is `email_message`.
- `last_error_code` is the sync job's raw code, not always the send's public
  `error.code`. For example, `ccdo.backpressure` is reported by the
  operation read as `email.provider_rate_limited`.
- Always read the message before you decide whether to send again. In rare
  cases a message whose job ended `dead_lettered` was sent and reads
  `submitted`, and one whose job ended `completed` reads `send_uncertain`.
- The event is also sent for a send that already answered `200` inline.
- `sync_job.failed` is never sent: a failed send is reported once, as
  `sync_job.dead_lettered`.
- Delivery is best effort. Keep polling `polling_url` (SDK `waitFor()`), or
  read `sent()`, as the fallback for a send you are waiting on.

### Mailbox connection events

The [connection events](webhooks.md#connection) cover mailboxes too:
`connection.reconnect_required` (the mailbox's sign-in stopped working: ask
the person to reconnect), `connection.connected` and
`connection.disconnected`. They are sent only to webhooks that list them.
Laravel fires `ConnectionReconnectRequired` for the first.

### New mail

Coming next, for Outlook only. Your webhook learns when a message arrives in,
changes in or leaves the Inbox of a connected mailbox. List the five events on
a webhook; there is nothing else to switch on:

| Event | Do this |
|---|---|
| `email.message.received` | [Read the message](#one-message) by its `provider_message_id` and show it |
| `email.message.updated` | Read it again (`is_read` is in the event) |
| `email.message.removed` | Take it out of your Inbox view. It may be in another folder |
| `email.sync.reset` | When `sync.state` is `live` again, compare your list with the Inbox: add what is missing, take over `is_read` and drop what is no longer there |
| `email.sync.lost` | Show the mailbox as not up to date |

The events carry ids and times, never a subject, address or text. To show a new
message without reading it first, ask for its
[summary](webhooks.md#message-summary) when you add the webhook. The fields and
the rules for order and repeats are in [Webhooks](webhooks.md#email).

Laravel fires `EmailMessageChanged` for the first three (`$change` is
`received`, `updated` or `removed`; `$summary` is the summary or `null`) and `EmailSyncInterrupted` for the last two:

```php
Event::listen(function (EmailMessageChanged $e) {
    if ($e->change === 'received') {
        LoadMessage::dispatch($e->tenantId, $e->connectionId, $e->providerMessageId);
    }
});
```

Each connection in `GET /v1/email/providers` has `sync`:

| Field | Meaning |
|---|---|
| `state` | `off`: not followed, or not looked at yet; for example no active webhook of yours lists an `email.*` event. `initializing`: the first pass over the Inbox is running; new mail is announced already. `live`: everything is announced. `lost`: not read for an hour or more; the runtime keeps trying |
| `push` | `true`: the provider tells the runtime, so new mail normally arrives within about a minute. `false`: the runtime looks about every 5 minutes |
| `last_synced_at` | Every change before this time was announced. `null` until the first pass is done |

When `state` first becomes `live`, and after it was `off` (a paused webhook, a
reconnect), [list the Inbox](#list) and compare: what happened before is not
announced.

A mailbox connected twice in your app, or in two apps, is followed for each, but
perhaps only one of them has `push` `true`. Shared mailboxes are not followed.

## Laravel queued job

Send from a queued job so a slow provider never holds a web request. A retry
of the job uploads the file again and sends with the same `external_ref`: the
same bytes and fields replay the first send and never send twice.

```php
use Ezee\IntegrationRuntime\Email;
use Ezee\IntegrationRuntime\Laravel\Facades\IntegrationRuntime;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class SendInvoiceEmail implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(
        public string $tenantId,
        public string $connectionId,
        public int $invoiceId,
    ) {}

    public function handle(): void
    {
        $email = IntegrationRuntime::email();
        $upload = $email->uploadAttachmentFile(
            $this->tenantId, $this->connectionId, storage_path("invoices/{$this->invoiceId}.pdf"),
        );
        $status = $email->send($this->tenantId, $this->connectionId, null, [
            'external_ref' => "invoice-{$this->invoiceId}-email-1",
            'to' => [['email' => 'customer@example.com']],
            'subject' => "Your invoice {$this->invoiceId}",
            'text' => 'Your invoice is attached.',
            'attachments' => [
                ['attachment_ref' => $upload['attachment_ref'], 'filename' => "invoice-{$this->invoiceId}.pdf"],
            ],
        ]);
        if (! Email::isFinished($status)) {
            $status = $email->waitFor($this->tenantId, $status['job_id'], timeoutSeconds: 60);
        }
        if (! Email::isFinished($status)) {
            $this->release(60); // still sending: the retry replays it
            return;
        }
        // Record $status['message']['status'] and Email::decisionFor($status).
    }
}
```

The retry replays only if the file has the same bytes. A PDF rendered again
can differ (for example a timestamp inside it) and then the retry is
`409 email.idempotency_conflict`: render it once and keep the file with the
job, or read `sent()` with the `external_ref` first to see whether the first
try was recorded.

React to a mailbox that needs a reconnect:

```php
use Ezee\IntegrationRuntime\Laravel\Events\ConnectionReconnectRequired;
use Illuminate\Support\Facades\Event;

Event::listen(function (ConnectionReconnectRequired $e) {
    if (in_array($e->providerKey, ['google-mail', 'microsoft-mail'], true)) {
        // show "Reconnect your mailbox" to the person who owns $e->connectionId
    }
});
```

## Errors

Every code the Email API answers, as a request refusal (problem+json `code`)
or as a finished send's `error.code`. The set is closed: a failure with no
code of its own is `email.provider_error`, and the runtime's own reason is in
`provider_detail` (diagnostic only; never switch on it). On
`email.provider_refused`, `error.message` says what was wrong when we can tell,
and `error.provider_error_code` has the provider's own error word when it gave
one (for example `invalidArgument`). The SDKs'
`decision()` gives the same decision for each code.

<!-- generated from src/email/errors.ts; do not edit by hand -->
| Code | HTTP | Finished send | Sent? | SDK decision | Cause | What to do |
|---|---|---|---|---|---|---|
| `email.send_uncertain` | - | yes | maybe | `review_and_resubmit` | The provider's answer to the send was lost, so the message may or may not have gone out. The runtime never sends it again. | Check with the recipient or the person's Sent folder. To send it again, use a new external_ref and name this one in retry_of. |
| `email.provider_refused` | - | yes | no | `review_and_resubmit` | The provider refused the message (for example an address it rejects, a message too large, or an unknown thread). message says which when the runtime can tell, and provider_error_code has the provider's own error word when it gave one. | Fix the message, then send it with a new external_ref and retry_of. |
| `email.provider_limit` | - | yes | no | `review_and_resubmit` | The mailbox reached the provider's daily sending limit, or the app's provider project ran out of daily quota. Nothing was sent. When the provider said when sending is allowed again, the error message ends with "Retry after <time>." | Send again after the limit resets, with a new external_ref and retry_of. |
| `email.provider_rate_limited` | - | yes | no | `review_and_resubmit` | The provider throttled the mailbox's sending rate, or the mailbox stayed over the runtime's per-mailbox pace for longer than the runtime keeps retrying (30 minutes). Nothing was sent. | Send again later with a new external_ref and retry_of; spread sends from one mailbox. |
| `email.reconnect_required` | - | yes | no | `fix_setup` | The provider refused the connection's sign-in (it expired or was revoked). Nothing was sent. | Ask the person to reconnect their mailbox, then send with a new external_ref and retry_of. |
| `email.insufficient_scopes` | 403 | yes | no | `fix_setup` | The person did not allow this (sending email, or reading the mailbox) when they connected, or their organisation took the permission away. Nothing was sent. | Ask the person to reconnect and leave every box ticked. |
| `email.admin_blocked` | - | yes | no | `fix_setup` | The mailbox's organisation (for example a Google Workspace admin policy) does not allow this app. Nothing was sent. | Ask the organisation's admin to allow the app, then send with retry_of. |
| `email.send_as_denied` | - | yes | no | `review_and_resubmit` | The mailbox may not send from the address in from.email (it has no send-as right for it). Nothing was sent. | Leave from.email out, or ask the organisation's admin for the send-as right, then send with a new external_ref and retry_of. |
| `email.mailbox_unavailable` | 409 | yes | no | `fix_setup` | The connected account has no mailbox the provider's API can use (for example no Exchange Online licence, or a mailbox still on the customer's own server). Nothing was sent. | Ask the customer's admin to give the account a Microsoft 365 mailbox, or connect another account, then send with retry_of (or read again). |
| `email.connection_not_active` | 409 | yes | no | `fix_setup` | The mailbox connection is not connected, or now signs in as a different account. Nothing was sent. | Ask the person to reconnect their mailbox. |
| `email.operation_disabled` | 403 | yes | no | `ask_operator` | This operation (sending email, reading mailboxes, or marking messages read) is switched off for this provider. Nothing was sent. | Contact support. |
| `email.not_admitted` | 409 | yes | no | `review_and_resubmit` | The message was recorded but never queued for sending (its send was refused for good, or not retried within 24 hours). Nothing was sent. A same-key retry answers it as 409. | Send it with a new external_ref and retry_of. |
| `email.provider_error` | - | yes | no | `review_and_resubmit` | The send failed for a reason with no code of its own. Nothing was sent. provider_detail has the runtime's reason. | Send it again with a new external_ref and retry_of; contact support if it repeats. |
| `email.connection_not_found` | 404 | no | no | `fix_request` | No mailbox connection with this id for the tenant. | Check connection_id against GET /v1/email/providers. |
| `email.provider_not_enabled` | 403 | no | no | `fix_setup` | Your app is not set up for this email provider. | Enable the provider for your app in the developer portal. |
| `email.provider_unavailable` | 503 | no | no | `retry_same_request` | The provider or the runtime was briefly unavailable. Nothing was sent. | Retry the same request (a send with the same idempotency_key). |
| `email.state_unavailable` | 503 | no | no | `retry_same_request` | The runtime could not read or record the operation. | Retry with the same idempotency_key. |
| `email.rate_limited` | 429 | no | no | `retry_same_request` | Too many requests. | Wait for Retry-After, then retry the same request (a send with the same idempotency_key). |
| `email.idempotency_conflict` | 409 | no | no | `fix_request` | This idempotency_key was already used for a different request. | Use a new idempotency_key for a different message. |
| `email.external_ref_used` | 409 | no | no | `fix_request` | This external_ref was already sent on this connection. | To send it again, use a new external_ref and name the old one in retry_of. |
| `email.retry_of_not_found` | 404 | no | no | `fix_request` | retry_of names no message sent on this connection. | Check retry_of. |
| `email.retry_of_not_retryable` | 409 | no | no | `fix_request` | retry_of names a message that is still sending or was submitted; only a send_uncertain or failed message may be sent again. | Wait for the earlier send to finish, or do not send it again. |
| `email.retry_of_already_retried` | 409 | no | no | `fix_request` | retry_of names a message that was already sent again. | Retry the latest attempt instead. |
| `email.too_many_recipients` | 400 | no | no | `fix_request` | The message names more recipients than this provider accepts (max_recipients). | Split the message, or send to fewer recipients. |
| `email.message_too_large` | 413 | no | no | `fix_request` | The message as sent (headers, bodies and attachments after base64 encoding) is larger than this provider accepts (max_message_bytes). Nothing was stored. | Send fewer or smaller attachments, or a link to the file instead. |
| `email.attachment_not_found` | 409 | no | no | `fix_request` | An attachment_ref is not an upload on this connection, has expired (24 hours after the upload), or did not finish uploading. Nothing was stored. | Upload the file again with POST /v1/email/attachments and use the new attachment_ref. |
| `email.attachments_unsupported` | 409 | no | no | `fix_request` | This connection's provider does not send attachments (capabilities.attachments is false). | Send the message without attachments, or a link to the file instead. |
| `email.attachment_too_large` | 413 | no | no | `fix_request` | The upload is larger than one message of this provider can carry (max_attachment_bytes), or the received file is larger than one download may be (100 MiB). Nothing was stored. | Send a smaller file, or a link to the file instead. Open a received file this large in the mailbox itself. |
| `email.attachment_length_required` | 411 | no | no | `fix_request` | The upload had no Content-Length header. | Send the file's bytes as the request body with Content-Length (the SDK does this). |
| `email.admission_refused` | 409 | no | no | `ask_operator` | The runtime refused to queue the send for a reason with no code of its own. Nothing was sent; the message stays recorded and is ended email.not_admitted after 24 hours. | Contact support with the request_id. |
| `email.operation_not_found` | 404 | no | no | `fix_request` | No email operation with this job id for the tenant. | Check job_id and tenant_id. |
| `email.message_not_found` | 404 | no | no | `fix_request` | No message with this external_ref on this connection for the tenant; or, when reading a mailbox, no message or attachment with this id (it may have been deleted). | Check the ids. A message you listed earlier that is now gone was deleted. |
| `email.reading_unsupported` | 409 | no | no | `fix_request` | This connection's provider does not let the runtime read the mailbox, or mark its messages read (capabilities.read or capabilities.mark_read is false). | Read only connections whose capabilities.read is true, and mark messages only where capabilities.mark_read is true. |
| `email.attachment_not_downloadable` | 409 | no | no | `fix_request` | The attachment has no file to download: it is an attached message or event (kind item) or a link to a cloud file (kind link). | Download only attachments whose kind is file. |

## Privacy and retention

- The message as sent (its body and attachments) is stored only until the
  send ends, then deleted (within about an hour). An uploaded file is deleted
  24 hours after the upload.
- The subject, addresses and file names of a sent message are kept so
  `sent()` can show them. They are removed 90 days after the send ended, or
  90 days after the mailbox was disconnected; ids and status stay. After
  that, `sent()` answers `content_removed: true` with the subject, addresses
  and attachments `null`.
- Mail your app [reads](#read-a-mailbox) passes through and is not stored.
- Logs and the activity feed never contain a subject, body or address.
- On request, support can remove a tenant's stored message content at once.
  Uploaded file bytes are removed within 24 hours of that request.
- A team inbox (`support@`) has one connection per tenant, so removing its
  content or disconnecting it affects everyone who uses it (see
  [Team inboxes](#team-inboxes)).

## SDK versions

| Feature | PHP SDK and Laravel package | TypeScript and Python SDKs (0.2.0 is not published yet) |
|---|---|---|
| Connect, send, `waitFor()`, `decisionFor()`, `sent()` | 1.16.0 or later | 0.2.0 or later |
| Attachments (`uploadAttachment()`, `uploadAttachmentFile()`) | 1.17.0 or later | 0.2.0 or later |
| `connectResult()` (signed connect outcome) | 1.17.0 or later | 0.2.0 or later |
| Outlook (`microsoft-mail`) | 1.22.0 or later | 0.2.0 or later |
| Reading a mailbox (`messages()`, `message()`, `downloadAttachment()`) | 1.22.0 or later | 0.2.0 or later |

With an older SDK, call the endpoint directly with a signed request. The
TypeScript SDK has no `uploadAttachmentFile()` (it runs in browsers and
Workers too): read the file and pass its bytes to `uploadAttachment()`.
Python names follow Python style (`connect_result()`, `wait_for()`,
`decision_for()`, `upload_attachment()`).
