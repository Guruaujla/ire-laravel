# Changelog: ezee/laravel-integration-runtime

Releases are published to `Guruaujla/ire-laravel` as `v` tags.

## 1.23.0 (2026-12-31)

Requires `ezee/integration-runtime-sdk` `^1.23.0`, with which a renamed customer
can connect.

- The Laravel ERP example registers a workspace once and then uses its stored
  `tenant_id`, so a renamed workspace can connect. It also tells the customer to
  try again in a minute when another provider's sign-in is finishing.
- `integration-runtime:check` no longer prints "HTTP 404" when the setup is good.
- `docs/`: every link opens. Links to pages that are not in this package go to the
  developer docs in the Console, after sign-in, or to the public API file.

## 1.22.0 (2026-12-29)

Requires `ezee/integration-runtime-sdk` `^1.22.0`.
Parts for the Shipping API and Outlook mailboxes are in this version too, but
those APIs are not available in production yet; see Coming next below.

- The default request timeout is 30 seconds instead of 15
  (`INTEGRATION_RUNTIME_TIMEOUT`).
  A save can wait up to 15 seconds for its turn before the runtime answers, so
  15 seconds could give up on a request that was then accepted. After a timeout,
  send the same request again with the same `idempotency_key`: it returns the
  same job and never writes twice. If you published
  `config/integration-runtime.php`, change the 15 in it yourself.
- `IntegrationRuntime::calendar()`: the calendar and event lists take `limit` (1 to 100) as well as
  `page_size`.
- `MeetingArtifactsReady`: `$stage` can be `updated`, a new file after `final`.
  Older versions dispatch it too.

### Coming next (not available in production yet)

- `IntegrationRuntime::shipping()`: rates, labels, voids and tracking on a customer's own carrier
  account (UPS first). The Shipping API is not available in production yet.
- New events `ShippingShipmentChanged` (`shipping.shipment.*`) and `ShippingTrackingUpdated`
  (`shipping.tracking.updated`), both opt-in on the webhook. `docs/shipping.md`: the guide.
- `docs/email.md`: connecting Outlook mailboxes (Microsoft 365), and reading
  them. Not in production yet.
- New `EmailMessageChanged` event for `email.message.received`,
  `email.message.updated` and `email.message.removed`, and `EmailSyncInterrupted`
  for `email.sync.reset` and `email.sync.lost` (all opt-in). `$summary` of the
  first is the new message as a list shows it, for a webhook added with
  `email_summary`. Not in production yet.

## 1.21.0 (2026-12-23)

The two events are live in production since 2026-12-23. Requires `ezee/integration-runtime-sdk` `^1.21.0`.

- New `ContextRecordChanged` event for `context.record.changed` (opt-in): a
  watched customer changed in the accounting system.
- New `ContextRecordCreated` event for `context.record.created` (opt-in): a
  customer was added in the accounting system.

## 1.20.0 (2026-12-22)

- `IntegrationRuntime::context()` (customer lookup by phone or email) and the
  `ContextIndexReady` event for `context.index.ready` (opt-in). Live in
  production since 2026-12-23. Requires `ezee/integration-runtime-sdk`
  `^1.20.0`.
- `docs/context.md`: the Context API guide.
- `docs/telephony.md`: packages, trunks and greetings lists and the ring
  group `greeting`.
- New `ConnectionHealthChanged` event for `connection.health_changed`
  (opt-in): `health` (`failing` or `recovered`), `providerKey`,
  `lastErrorCode`, `occurredAt`; `isFailing()` and `isRecovered()`.

## 1.19.0 (2026-12-10)

- `IntegrationRuntime::telephony()` returns the PHP SDK's new `Telephony`
  (PBX servers). In production only the reads are live; `sipCredentials()`,
  writes and onboarding jobs are refused there until they are switched on.
  Requires `ezee/integration-runtime-sdk` `^1.19.0`.
- `docs/telephony.md`: the Telephony API guide.

## 1.18.0 (2026-12-06)

### Upgrading

- `Ezee\\IntegrationRuntime\\OutboxDecision::for()` now returns `waiting` (new constant
  `OutboxDecision::WAITING`) for an accounting `fix_setup` refusal such as
  `accounting.mapping_missing`; it returned `pending`. Handle the new state
  wherever you switch on outbox states (a `match` with no default arm throws
  `UnhandledMatchError` on it), and widen an outbox status column that is an
  enum or has a CHECK constraint. Do not resend `waiting` rows on the pending
  schedule: resend them when the setup is fixed, or when
  `OutboxDecision::nextAttemptAt()` says (1 hour, 6 hours, then every 24
  hours). Meetings, calendar and email `fix_setup` stay `pending`.
- Nothing changes for an app until it upgrades: an older SDK keeps such a
  row `pending` and resends it on its usual schedule. The runtime's new
  `retryable: false` and `resend_when` members tell it the same thing.

- New event `AccountingMappingReady`, fired for an `accounting.mapping.ready`
  delivery (`connectionId`, `providerKey`, `readyAt`, `mappings`, `more`).
- Requires `ezee/integration-runtime-sdk` 1.18.0 (`waiting`,
  `retryable()`, `resendWhen()`).
- Docs: outbox pattern, errors table and sync-issues screen updated for
  `waiting` and the new problem members.
- `docs/email.md`: `message.from.email` sets the From address (Gmail
  send-as alias); no package code change.

## 1.17.1 (2026-12-01)

- Allows Guzzle 8 (`guzzlehttp/guzzle` `^7.8 || ^8.0`), so the package installs
  on a Laravel 13 app that resolved Guzzle 8. No code change.

## 1.17.0 (2026-11-29)

- Requires `ezee/integration-runtime-sdk` 1.17.0 or later (attachments and
  `connectResult()`).
- `IntegrationRuntime::email()->uploadAttachment()` and
  `uploadAttachmentFile()` (needs the PHP SDK release with them);
  `docs/email.md` covers attachments.
- `IntegrationRuntime::email()->connectResult()` and
  `connections()->result()`: the signed outcome of a connect session; trust
  it, not the return URL. `docs/email.md` adds the connect callback, team
  inboxes, a person leaving, Google Testing mode and a queued send job.

## 1.16.0 (2026-11-27)

- Requires `ezee/integration-runtime-sdk` 1.16.0 or later.
- `IntegrationRuntime::email()` (PHP SDK `Email`): connect one person's
  Gmail mailbox and send email from it, at most once, with `waitFor()` and
  `decisionFor()` for results. `docs/email.md` covers the steps, fields,
  results and errors.

## 1.15.0 (2026-11-26)

- Requires `ezee/integration-runtime-sdk` 1.15.0 or later: `calendar()` and
  `meetings()` use SDK classes that older SDK releases do not have.

- `docs/accounting-operations.md`: a QuickBooks refund uses the A/R account
  the payment used, or the company's one active A/R account in the payment's
  currency; several or none is refused (`prepayment.ar_account_unconfirmed`).

- `IntegrationRuntime::calendar()` (PHP SDK `Calendar`): connect one person's
  Google Calendar, read their calendars and events, create, update and
  delete events (with a Google Meet link if asked) and read free/busy.
  `docs/calendar.md` covers the steps, fields and errors.

## 1.14.0 (2026-11-23)

- `IntegrationRuntime::meetings()->list()` and `->findByExternalRef()` (PHP
  SDK): page a connection's meetings, or find the one for your record.
  `decision()` on a runtime problem now knows the `meetings.*` codes.
  `docs/meetings.md` covers listing meetings, `operations_enabled`, end
  warnings, booked times on Google Meet and late recordings.

- `docs/accounting-operations.md` and `docs/quickbooks-operations.md` cover
  standalone credit memos: `accounting.credit_memo.create` without
  `original_invoice` (customer credit with no invoice behind it), applied
  with `accounting.credit_memo.apply` to any invoice of the same customer.

- `docs/accounting-operations.md`: a standalone QuickBooks credit memo
  QuickBooks applies by itself ("Automatically apply credits") is reported,
  with the capability feature `credit_memo.auto_apply_credit`; a standalone
  credit that fails its read-back ends `accounting.write_uncertain`.

- `docs/accounting-operations.md`: a QuickBooks `accounting.prepayment.refund`
  `erp_id` cannot contain `#link#`.

- `docs/accounting-operations.md`: a prepayment create result lists
  `refunds` when the prepayment holds any, and a QuickBooks one carries
  `status` `voided` with `total_amount` `0.00` once it was voided.

- `docs/accounting-operations.md` and `docs/accounting-erp-screens.md` cover
  binding a credit entered in QuickBooks or Xero (an opening balance) to an
  ERP prepayment id with `accounting()->listRecords(..., 'prepayment', customer: ...)`
  and `bindRecords(..., 'prepayment', ...)`.

- `docs/accounting-operations.md` documents the Xero prepayment refund (a
  refund payment against the overpayment; built, disabled until qualified).
  Xero prepayment void stays unsupported, with `alternative`
  `accounting.prepayment.refund`.

- `docs/accounting-operations.md` documents QuickBooks prepayment refund and
  void (built, disabled until qualified), the `refunds` result field, and how
  to resume a refund that ended `accounting.refund_incomplete`.

## 1.13.0 (2026-11-20)

- New event `MeetingArtifactsReady`, fired for a verified `meeting.artifacts_ready`
  delivery (opt-in: list the event on the webhook): `tenantId`, `connectionId`,
  `meetingRef`, `externalRef`, `providerKey`, `stage` (`available` or `final`),
  `status`, `reason`, `final`, `recordings`, `transcripts`. See
  `docs/webhooks.md` "meeting.artifacts_ready".

- `docs/accounting-operations.md` documents the Xero connection scopes
  (`accounting.banktransactions` added for prepayments), the new
  `accounting.reconnect_required` (409, `decision()` `fix_setup`) and
  capability reason `reconnect_required` for a Xero connection consented
  before it, and a first-send Xero 401/403 on a prepayment write as a
  definite refusal (`provider_detail` `xero.authorisation_refused`).

- `IntegrationRuntime::meetings()->artifacts($tenantId, $connectionId, $meetingRef)`
  (from the PHP SDK): a meeting's recording and transcript links after it.
  See `docs/meetings.md` "After the meeting".

- `docs/accounting-operations.md` documents Xero prepayment create, apply and
  unapply (built, disabled until qualified), the Xero application date and
  the prepayment document refresh.

## 1.12.0 (2026-11-20)

- `docs/meetings.md` covers updating a meeting (`meetings()->update(...)`),
  per-provider `updatable_fields`, `meetings.update_in_progress`,
  `meetings.update_uncertain` and Teams time semantics.

- `docs/accounting-operations.md` documents QuickBooks prepayment apply and
  unapply (built, disabled until qualified) and recommends turning off
  QuickBooks "Automatically apply credits" for wallet users. An
  `unapply_id` may be any id of 1-255 characters.

- `docs/accounting-operations.md` covers customer prepayments (retainers and
  wallet top-ups), reached through `IntegrationRuntime::accounting()` with
  the SDK's new prepayment methods. Not offered by any provider yet.

- `IntegrationRuntime::meetings()` returns the SDK's `Meetings` client
  (`/v1/meetings/*`): create, end and read video meetings with the same code
  for every provider. Needs `ezee/integration-runtime-sdk` with `Meetings`.

- Docs: new `docs/meetings.md` (Meetings API), including the Google Meet
  and Microsoft Teams provider sections and the operation `error.code` table.

## 1.11.0 (2026-11-19)

- `IntegrationRuntime::accounting()` create helpers accept `$erpCreatedAt`
  and the SDK's `OutboxDecision` is available (needs
  `ezee/integration-runtime-sdk` with both). docs/accounting-operations.md
  gains "Sync start date" and "Reliable delivery: the outbox pattern".

- `IntegrationRuntime::providers()` returns the SDK's `Providers` client
  (`GET /v1/providers`): the providers your app can connect, by category.
  Needs `ezee/integration-runtime-sdk` with `Providers`.

## 1.10.0 (2026-11-18)

- `IntegrationRuntime::activity()` returns the SDK's `Activity` client for the
  tenant activity log (`GET /v1/activity`). Needs `ezee/integration-runtime-sdk`
  with `Activity`.

- Docs: `accounting-erp-screens.md` has a new "Integration activity log"
  screen.

## 1.9.0

- No package code changes. Use with `ezee/integration-runtime-sdk` 1.9.0 for
  `IntegrationRuntime::accounting()->voidPayment()`, `deletePayment()`,
  `updatePayment()` and `deleteInvoice()`.
- Docs: `accounting-operations.md` has a new "Reversing payments and
  invoices" section: a table of what QuickBooks and Xero each allow for the
  four reversal operations, the provider refusals and their error codes
  (deposited, reconciled or batch payment, closed period, a payment named by
  a refund), how a second reversal of a reversed payment is answered, that a
  lower payment amount lowers its application, and the rules (an
  `erp_id` is never reused after a delete; a payment named by a runtime
  refund cannot be reversed). The errors table covers these cases.
  `quickbooks-operations.md` notes the native QuickBooks faults.
- Docs: `accounting-erp-screens.md` and `accounting-operations.md` document
  the matching and binding fields (`match_reasons`, `not_matched_reason`,
  `unsupported_keys`, `unsearchable_keys`, `usable`, `recommended`,
  QuickBooks tax code rates, `tax_number`/`account_number` match inputs), bind
  refusal `reason`, QuickBooks re-bind, live mapping `state`, and the
  QuickBooks name pre-checks at submit. The dropdown example offers only
  `usable` options.
- Docs: `accounting-operations.md` documents the Xero payment void and
  delete (both delete the payment in Xero).
- Docs: `accounting-operations.md` documents `accounting.invoice_has_payment`,
  the job status `error.message`, and `GET /v1/sync-jobs?completed_since=`.

## 1.8.0

- No package code changes. `docs/accounting-operations.md` describes the
  new `tax_lines` on invoice create and update results and on the invoice
  document read (send them back as `before.totals`), and updates of paid
  invoices: QuickBooks when every link is a Payment and the new total is at
  least the amount paid; Xero due date and line descriptions only.
  `docs/quickbooks-operations.md` describes the native update rule and its two
  new refusals. Results are pass-through arrays, so `IntegrationRuntime`
  callers see the new fields with no upgrade.

## 1.7.0

- Requires `ezee/integration-runtime-sdk` `^1.7.0` (was `^1.6.0`).
- `IntegrationRuntime::connections()->disconnect($tenantId, $connectionId,
  $idempotencyKey, $providerAccountId)` disconnects an accounting connection
  (needs `ezee/integration-runtime-sdk` 1.7.0). `docs/accounting-erp-screens.md`
  and `docs/accounting-operations.md` use it instead of a hand-built
  `client()->send()` call.

## 1.6.1

- `composer.json` requires `ezee/integration-runtime-sdk` `^1.6.0` (was
  `^1.3.1`), so the bulk onboarding methods, `Connections::reconnect()` and the
  `connection.*` webhook parsing are always present. Run `composer update
  ezee/integration-runtime-sdk`. No package code changes.
- With SDK 1.6.1, `IntegrationRuntime::jobs()->wait()` and `->get()` also
  accept an `accounting()` receipt's `polling_url`. `IntegrationRuntime::track()`
  already handled it.

## 1.6.0

- No package code changes. The bulk onboarding methods need
  `ezee/integration-runtime-sdk` 1.6.0 or later (`composer update
  ezee/integration-runtime-sdk`) (`startSnapshot`, `latestSnapshot`, `startBindJob`,
  `bindJobResults`, and the `source`/`q` arguments of `matchRecords` and
  `listRecords`).
- `docs/accounting-erp-screens.md` adds "Large customer and item lists"; the
  example app adds snapshot, search and bind-job routes.

## 1.5.1

- No code changes. `docs/accounting-operations.md` and
  `docs/accounting-erp-screens.md` describe `bound_provider_ref` on
  `accounting.mapping_conflict` bind refusals, and that a binding made before
  the last reconnect no longer blocks binding the ERP id again.

## 1.5.0

- The webhook receiver fires `ConnectionStatusChanged` for every
  `connection.connected`, `connection.reconnect_required` and
  `connection.disconnected` delivery (`tenantId`, `connectionId`,
  `providerKey`, `status`, `previousStatus`, `reason`), and also
  `ConnectionReconnectRequired` (a subclass) for `connection.reconnect_required`.
  The events are opt-in: tick them on the webhook in the Console. Subscribe
  after upgrading to 1.5.0; with 1.4.0 the deliveries are acknowledged and
  only fire `WebhookReceived`.
- The receiver fires `WebhookTestReceived` (`tenantId`, `endpointKey`) for a
  `webhook.test` delivery an owner sends from the Console.
- SDK minimums: `composer.json` still allows `ezee/integration-runtime-sdk`
  `^1.3.1`, but the receiver needs 1.3.3 or later to accept these deliveries
  (1.3.2 and earlier answer `401` to an event type they do not know). The
  events read the verified body directly, so 1.3.3 is enough for them;
  `Connections::reconnect()` (the Reconnect button) needs SDK 1.5.0. Run
  `composer update ezee/integration-runtime-sdk`.
- Docs: `docs/webhooks.md` documents the `connection.*` events and a
  "Reconnect a customer" recipe (a Reconnect button and an email template);
  the README event table lists the new events.

## 1.4.0

- No code changes in this package. With `ezee/integration-runtime-sdk` 1.4.0,
  `IntegrationRuntime::connections()->start($tenantId, $returnUrl, $state, 'xero')`
  starts a Xero connection; without the fourth argument it connects
  QuickBooks, as before.
- `docs/accounting-operations.md` and `docs/accounting-erp-screens.md` show
  the Xero connect call.
- Docs: new `docs/webhooks.md`, the webhook receiver contract (event catalog,
  payloads, headers, signature verification, retries, dedupe), linked from the
  README. No code changes.
- Docs: `docs/webhooks.md` describes the `webhook.test` event an app owner can
  send from the Console. The receiver answers `200` to it with
  `ezee/integration-runtime-sdk` 1.3.3 or later (`composer update
  ezee/integration-runtime-sdk`); with 1.3.2 or earlier it answers `401`.

## 1.3.4

- The Laravel ERP example now ships in this repository, at
  `examples/laravel-erp`, so each release tag carries the example tested with
  it. Copy its files into your Laravel 12/13 app; see its README. Composer
  does not install `examples/` into `vendor/` (`export-ignore`).
- `docs/accounting-erp-screens.md` links the example at its new location.
- No code changes in this package. 1.3.4 is the first tag with
  `examples/laravel-erp`; earlier tags have no `examples/` folder.

## 1.3.3

- Webhooks: with `ezee/integration-runtime-sdk` 1.3.3 (run
  `composer update ezee/integration-runtime-sdk`), the receiver accepts
  `quickbooks.transaction.status_changed` and event types this version does
  not know yet, and fires `WebhookReceived` for them. Before, an endpoint
  subscribed to all events answered 401 to those deliveries.
- Docs and config comments: add the webhook in the Console on your app page
  (**Webhooks**); its Name is `INTEGRATION_RUNTIME_WEBHOOK_KEY_ID`.
- No code changes in this package; works with `ezee/integration-runtime-sdk ^1.3.1`.

## 1.3.2

- Docs: new `docs/accounting-erp-screens.md` (the ERP screens to build:
  connection, settings, record matching, code mappings, sync status), linked
  from the README and `docs/accounting-operations.md`.
- `docs/accounting-operations.md` errors table: adds
  `accounting.write_uncertain` (`stop_and_reconcile`) and widens
  `accounting.document_exists` and `accounting.operation_in_progress` to the
  cases the runtime now returns.
- No code changes; works with `ezee/integration-runtime-sdk ^1.3.1`
  (1.3.2 adds the explicit `write_uncertain` mapping).

## 1.3.1

- Requires `ezee/integration-runtime-sdk ^1.3.1` for the accounting-aware
  `RuntimeProblemException::decision()` (`fix_setup`, `review_and_resubmit`,
  `do_not_sync`).
- `integration-runtime:agent-rules` installs the skill as
  `.claude/skills/accounting-integration-runtime/` and removes the copy that
  earlier versions wrote under `quickbooks-integration-runtime/` only when its
  SKILL.md is byte-identical to a shipped version. An edited copy is kept and
  reported; other files in that directory, hidden ones included, are kept.
- `integration-runtime:check --tenant=` also reports the tenant's accounting
  connection (connected, none or multiple). It never fails on it, including
  on an unreadable response.
- `accounting()->referenceOptions()` (from the SDK).
- README: neutral listener examples, `AccountingDocumentStatusChanged` in the
  event table, accounting decisions in the error table.

## 1.3.0

- `IntegrationRuntime::accounting()`, the provider-neutral accounting API.
- `AccountingDocumentStatusChanged` event for
  `accounting.document.status_changed` webhooks.
- `quickbooks()` is deprecated; see `docs/accounting-migration.md`.

## 1.2.0 and earlier

Laravel 12/13 package: signed client, typed QuickBooks operations, webhook
events, the queued poller and agent rules. See the git history.
