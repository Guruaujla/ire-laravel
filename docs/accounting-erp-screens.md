# ERP screens for accounting

What to build in the ERP so an admin can connect an accounting provider,
onboard master data and see each document's sync state. There is no frontend
SDK. The runtime accepts only signed calls from your backend, so every screen
below is an ordinary ERP page whose controller calls the PHP SDK
(`IntegrationRuntime::accounting()` in Laravel). Apart from the connect
button, nothing here names QuickBooks.

Request and response shapes, and every error code, are in
[accounting-operations.md](accounting-operations.md#accounting-operations-reference). The example Laravel app
in the Laravel package repository
([`examples/laravel-erp`](https://github.com/Guruaujla/ire-laravel/tree/main/examples/laravel-erp))
implements the backend side:
connect, match, bind, push and document state.

| Screen | Who | SDK calls |
| --- | --- | --- |
| 1. Accounting connection | Admin | `connections()->start`, `connections()->get`, `providers`, `connections()->disconnect` |
| 2. Sync settings | Admin | `settings`, `updateSettings` |
| 3. Match and bind records | Admin | `startSnapshot`, `latestSnapshot`, `listRecords`, `matchRecords`, `bindRecords`, `startBindJob`, `bindJobResults` |
| 4. Code mappings | Admin | `referenceOptions`, `listRecords('tax_code')`, `setMapping`, `getMapping`, `deleteMapping` |
| 5. Document sync status | Staff | your outbox row, `status`, `refresh` |
| 6. Sync issues | Admin | your outbox rows |

Show screens 1 to 4 and 6 to admins only. Never show tokens, signatures or
service-key material on any screen.

## Rules every screen follows

- **Read the connection's capabilities, do not hard-code them.**
  `capabilities($tenantId, $connectionId)` lists every operation with
  `available` and every feature with `supported`, with a `reason` and an
  `alternative` when not. Offer an action only when
  `Accounting::supports($caps, $name)` is true; when it is not and
  `alternative` is set, offer that instead (Xero: void instead of delete).
  Never branch on the provider name. `providers($tenantId)` still returns each
  provider's `limits` and `mapping_kinds`; show `limits` as text.
- **Branch on the code or `decision()`, never on the message.** A call
  refused at once throws `RuntimeProblemException`; switch on
  `$e->decision()`. An unknown `accounting.*` code returns
  `stop_and_reconcile`: show it to a person.
- **Paginate with `next_cursor`.** Lists return one page and a cursor. A full
  page can be followed by an empty one.
- **Treat unknown enum values as "not usable".** Connection `status`,
  mapping `state` and match `status` are open enums.

## 1. Accounting connection

Show one card with the provider name, the connected company's name
(`connection.provider_account_name`; it can be null, for example for a
connection made before the field existed, until the next reconnect) and the
connection state.

**What to store.** When a connect is confirmed, call `providers($tenantId)`
and store its `connection`: `connection_id`, `provider_key` and
`provider_account_id`. `providers()` returns `connection` only while the
connection is `connected`. A disconnect needs the stored company id later,
including when the connection needs a reconnect.

Read the state from your stored `connection_id`:

| State | How you know | Show |
| --- | --- | --- |
| Not connected | No stored connection, or `connections()->get(...)['status'] === 'disconnected'` | A **Connect** button. |
| Connected | `status === 'connected'` | Provider name, company, a **Disconnect** button. |
| Needs reconnect | `status === 'reconnect_required'` | A warning, a **Reconnect** button (same flow as Connect) and **Disconnect**. |
| Disabled | `status === 'disabled'` | "Paused by the operator". No buttons. |
| Several connections | `providers()['connection_state'] === 'multiple'` | An error: writes are refused until one is disconnected. Find them with `connections()->list($tenantId)`. |

If you lost the stored id, `connections()->list($tenantId)` returns the
tenant's connections (`id`, `provider_key`, `status`). It does not return the
company id, so a lost row can be found but not disconnected from the ERP; ask
support.

**Connect** calls `connections()->start($tenantId, $returnUrl, $state)` (add
`'xero'` as a fourth argument to connect Xero, SDK 1.4.0 or later) and
redirects to `authorize_url`. On return, check the one-time `state`, then
confirm with `connections()->get()`. The redirect's `status` is only a hint.
The example app's `AccountingController::connect` and `return` do exactly
this. Without the fourth argument `start()` connects QuickBooks; offer one
**Connect** button per provider the app is configured for (see
`providers`).

**Reconnect** answers `connection.reconnect_required`:
`connections()->reconnect($tenantId, $connectionId, $returnUrl, $state)`. It
is `start()` for the connection's own provider, and the connection keeps its
`connection_id`. The customer must pick the same company or organisation
(another one fails with `account_changed`; disconnect first to change it).
Every mapping and customer, item and tax code binding stays usable after a
reconnect to the same company, so there is nothing to bind again.

**One provider per customer.** If the customer already has a connection to
a different accounting provider that is not disconnected (including one that
needs a reconnect), `start` throws `accounting.connection_exists`. The
problem's `connection_id` and `provider_key` name that connection. Show
"Disconnect {provider} first". Its documents stay in the old provider.

A customer who left one provider's sign-in unfinished can connect the other one
at once: the newest choice wins. (Not in production yet, where the unfinished
sign-in blocks the other provider for 17 minutes.) If they still finish the
older sign-in, they come back with `status=failed` and
`reason=session_replaced`: show "You started connecting {the other provider}
after this. Finish that one, or start again." (That return carries the `state`
of the older start.) Only while a sign-in is being completed, or when both
providers are started at the same moment, does `start` throw
`accounting.connection_exists` with `reason` `sign_in_in_progress` and no
`connection_id`: show "Try again in a minute". `retryable()` is then true.

**Disconnect** is `connections()->disconnect()` (SDK 1.7.0 or later). It
reads the connection's `provider_key` for you. Make a new key for each
disconnect the admin confirms, and store it. Reuse that key only to retry the
same attempt. Reusing an old key, for example after a reconnect, returns the
earlier result and disconnects nothing.

```php
use Ezee\IntegrationRuntime\Exception\RuntimeProblemException;

$key = $link->disconnect_key ??= 'disconnect:' . Str::uuid(); // new per confirmed attempt
$link->save();
try {
    $result = IntegrationRuntime::connections()->disconnect(
        $link->tenant_id,
        $link->connection_id,
        $key,
        $link->provider_account_id,
    );
    $link->update(['disconnect_key' => null]);   // done
    // $result['provider_cleanup'] === 'customer_action_required': a Xero
    // disconnect that was local only; see "Xero" in accounting-operations.md.
} catch (RuntimeProblemException $e) {
    // oauth.lifecycle_busy (409) or oauth.disconnect_retryable (503):
    // retry later with the same $key. Anything else: show $e->problemCode to the admin.
}
```

Pass the stored `provider_account_id`. Without it the SDK reads `providers()`
for it, which works only while this is the tenant's one connected accounting
connection, not for an extra connection or one that needs a reconnect. Ask the
admin to confirm first: writes stop at once.

### Switching company

A customer can disconnect one company and connect another, with the same
provider or a different one. The runtime keeps each ERP document's `erp_id`
per company, so a switch never moves or overwrites anything:

- Documents already written stay in the old company, with their results and
  provider ids. Keep the old `provider_account_id` with each synced row.
- Reads for an `erp_id` (status, links, PDFs) answer for the company the
  connection holds now. A document written only to the old company reads as
  not synced in the new one.
- To put a document into the new company, send it again with its same
  `erp_id` and a new idempotency key. It becomes a new provider document
  there, and the old company's document is left as it was. Switching back
  to the old company finds its documents again; a resend there replays the
  stored result rather than writing a second document.
- Show the admin which company each synced row went to, from the stored
  `provider_account_id`, so a row from the old company is not mistaken for a
  missing one.

A record kept from before the runtime stored companies cannot be matched to
either company. A write for that `erp_id` ends `accounting.write_uncertain`,
with `reason` `company_unknown` on a submit refusal or `provider_detail`
`reservation.company_unknown` on a job error, and nothing is sent. Show "Needs review" and
contact support. Do not resend it under a new key or a new `erp_id`.

## 2. Sync settings

`settings($tenantId, $connectionId)` returns `sync_start_date`,
`record_types`, `historical_sync` and `revision`.

- Show `sync_start_date` as "Documents created before this date are not
  synced". It is set to the day the customer connects. Send `erp_created_at`
  on every create: documents created earlier are refused with
  `accounting.before_sync_start` (`do_not_sync`), while one created after
  connecting but dated earlier goes through. Edits, voids and deletes of
  documents already synced are not checked against it.
- To sync older documents, let the admin move the date earlier with
  `updateSettings($tenantId, $connectionId, null, $settings['revision'],
  '2026-01-01')`. First match or link the provider's existing records of that
  period (section 3), or documents already in the provider may be written
  twice. Moving it later refuses new documents created before the new date;
  edits, voids and deletes of synced documents are not affected.
- Show one toggle per record type: invoice, payment, credit memo, refund.
  Save with `updateSettings($tenantId, $connectionId, $enabledTypes,
  $settings['revision'])`.
- On `accounting.settings_conflict`, read the settings again and ask the
  admin to reapply the change.
- The provider's closing date is checked live on every write
  (`accounting.period_closed`), so it has no setting.

## 3. Match and bind records

One tab each for customers, items and tax codes. Its job is to link ERP
records to existing provider records, so the first sync does not create
duplicates.

1. Load a page of ERP records and send them to `matchRecords($tenantId,
   $connectionId, $entity, $records)`, at most 100 per call. Send customers
   as `{erp_id, name, email?, tax_number?, account_number?}`, items as
   `{erp_id, name, sku?}` and tax codes as `{erp_id, name, rate_percent?}`.
   A customer's `tax_number` and `account_number` only ever suggest, never
   match: Xero compares `account_number` live and both from a snapshot;
   QuickBooks has neither, so they come back in `unsupported_keys`. Tax names rarely match between an ERP
   and the provider ("GST" vs Xero's "AB - GST on Sales"), so send the ERP
   rate (`"5"`, `"14.975"`): a tax code whose name matches nothing is
   `suggested` the active sales tax codes with the same rate. On both
   QuickBooks and Xero the active tax codes listed are sales codes only, each
   with its `rate_percent` (on QuickBooks, the sum of the code's sales rates);
   inactive codes are listed with `usable: false`.
2. Show one row per result:

   | `status` | Show |
   | --- | --- |
   | `matched` | Preselect `provider_ref`. Show `matched_on` (email, SKU or name). A customer with no email, or an item with no SKU, is matched by name where the provider keeps names unique (QuickBooks customers and items, Xero contacts): show "matched by name". |
   | `suggested` | A picker of `candidates`. Nothing is preselected. |
   | `none` | "No match". Offer "Create in provider" (`upsertCustomer` / `upsertItem`), or leave it for later. |

   Disable a candidate whose `bound_erp_id` is another ERP id, because it
   already belongs to another record. Grey out a candidate with
   `usable: false` and show its `unusable_reason` (`inactive`: archived in
   the provider; `not_usable_for_kind`: for example a QuickBooks Category
   item, or a QuickBooks tax code whose rate has ended). When a tax code has
   `unusable_detail`, show it: it names the date the rate ended and says to
   use the current code. Show each candidate's `match_reasons` (`email`, `sku`, `name`,
   `tax_number`, `account_number`, `loose_name` when the names are equal
   only once punctuation and spacing are ignored, or `rate` for a tax code
   offered by its rate). A `loose_name`, `tax_number` or `account_number`
   candidate is never preselected. Loose names are compared against a
   snapshot and tax codes; a live customer or item match finds rows by exact
   keys only. A provider email field holding several addresses (QuickBooks
   allows `a@x.com, b@y.com`) equals each of them as an email key, so it can
   be `matched` on one; a live QuickBooks match finds such a customer by its
   name (the email search is exact), a snapshot by any address. When a result has a
   `not_matched_reason`, show it next to the picker:

   | `not_matched_reason` | Show |
   | --- | --- |
   | `shared_with_other_record` | "Another ERP record in this list matched the same provider record; pick one." |
   | `ambiguous` | "Several provider records match; pick one." |
   | `bound_to_other_record`, `inactive`, `not_usable_for_kind` | As for a bind refusal below. |

   If `unsupported_keys` holds `email` or `sku`, say "matched by name only";
   `tax_number` or `account_number` there means that key was not compared.
   A result
   with `unsearchable_keys` has a value the provider cannot search (for
   example a Xero name containing `"`); offer a manual search.
3. **Bind** sends only the rows a person confirmed, at most 25 per call:
   `bindRecords($tenantId, $connectionId, $entity, [['erp_id' => ..., 'provider_ref' => ...], ...])`.
   For tax codes, add `treatment`; preselect the record's
   `suggested_treatment` when it has one. A batch that names one
   `provider_ref` twice is refused with `400` before anything is bound, and
   `errors` names each repeat.
4. Show each row's result `status`. `bound` is done. Retry `rate_limited`
   (after `retry_after` seconds) and `not_attempted`. Show `refused` with its
   `reason`, which has the same values on every provider:

   | `reason` | Show |
   | --- | --- |
   | `bound_to_other_record` | "Already used by" the ERP record `bound_erp_id`. Unmap or rebind that one, or pick another. |
   | `record_already_bound` | No longer returned by a bind (binds re-bind). Show "Already mapped to `bound_provider_ref`". |
   | `not_usable_for_kind` | "Can't be used here" (for example a purchase-only tax rate or a category item). Pick another. |
   | `inactive` | "Inactive in the provider." Pick another, or reactivate it there. |
   | `ambiguous` | "Matches several provider records." Pick a specific one. |
   | `pending_change`, `connection_changed` | Retry (these come with `accounting.provider_unavailable`). |
   | absent or anything else | Show `code`. |

   Binding an ERP record that is already bound to another provider record
   re-binds it, on every provider. Only invoices written after the re-bind
   use the new record. It waits (`pending_change`) while a create or update
   of that ERP record, or another change of its mapping, is running.

`listRecords($tenantId, $connectionId, $entity, $cursor)` pages through all
provider records. Use it for a "browse provider records" view. Inactive
records are included, so mark them.

### Opening balance credits

For a customer whose credit the accountant entered in the provider by hand,
add a "Link existing credit" action to the ERP prepayment screen:

1. `listRecords($tenantId, $connectionId, 'prepayment', customer: $erpCustomerId)`
   lists that customer's open credits. Show `date`, `reference`,
   `total_amount`, `open_amount`, and mark rows with `bound_erp_id` set or
   `usable` false.
2. A person picks one; send
   `bindRecords($tenantId, $connectionId, 'prepayment', [['erp_id' => $erpPrepaymentId, 'provider_ref' => ..., 'customer' => $erpCustomerId]])`.
3. Show `refused` rows with their `reason` as above, plus
   `customer_mismatch` ("Belongs to another customer"), `no_open_credit`
   ("Already used up"), `has_applications` ("Already applied, refunded or
   voided; can't be moved"), `record_already_bound` ("This ERP prepayment already holds
   the credit it created"), `create_failed` ("This prepayment's create
   failed; bind the credit under a new ERP prepayment"), `currency_unknown`
   ("The provider reported no currency for this credit") and
   `pending_change` ("A payment is still being recorded; try again
   shortly"). List rows with `unusable_reason` `pending_change` the same way.

Then apply, unapply, refund and void the ERP prepayment as usual (Xero has no
prepayment void). Details:
[Opening balances](accounting-operations.md#opening-balances-credits-entered-in-the-provider).

If a customer or item is neither bound nor created with `upsertCustomer` or
`upsertItem`, an invoice that uses it is refused with
`accounting.mapping_missing`.

### Large customer and item lists

For thousands of customers or items, read the provider once with a snapshot
and bind in a background job, instead of matching and binding page by page
against the provider. Customers and items only; tax codes stay on the steps
above. Snapshots and bind jobs are off until the runtime operator enables
them for your app (`accounting.snapshot_not_enabled` /
`accounting.bind_job_not_enabled`); until then use the steps above.

1. **After connect**, start one snapshot per record type:
   `startSnapshot($tenantId, $connectionId, 'customer')` and the same for
   `'item'`. It returns `{snapshot_id, job_id, status}` and runs in the
   background. Keep `job_id`. If the pull fails, the job sends
   `sync_job.dead_lettered` instead of `sync_job.completed`, and
   `latestSnapshot(...)` shows `status: failed` with `error_code`; start a new
   one after 15 minutes.
2. **When it is ready** (the `sync_job.completed` webhook for that `job_id`,
   or `latestSnapshot(...)['status'] === 'ready'`), match in batches of up to
   1,000 against it:
   `matchRecords($tenantId, $connectionId, $entity, $records, 'snapshot')`.
   Pass `'snapshot'`: the default source (`auto`) reads the snapshot only
   while its `as_of` (when the pull started) is under 24 hours old, and
   otherwise reads the provider, which takes at most 100 records per call
   (`accounting.match_too_many`). The response says `source` and `as_of`.
   Store the results in your own tables and render the screen from them. A
   409 `accounting.snapshot_not_ready` means the pull is still running: wait
   for the webhook. A snapshot match returns at most 20 candidates per email,
   SKU or name: when more snapshot records share a record's key (one email on
   hundreds of customers), its result carries `candidates_truncated: true`,
   is never `matched` on that key, and shows only some of them. Let the user
   pick with the search in step 3.
3. **Change** a match with a search over the snapshot:
   `listRecords($tenantId, $connectionId, $entity, null, null, null, $q)`.
   `$q` is an exact email (customers, contains `@`) or a name prefix of at
   least 3 characters. Snapshot records show no email or SKU.
4. **Accept all matched** sends the confirmed pairs in one job, up to 5,000
   rows: `startBindJob($tenantId, $connectionId, $entity, [['erp_id' => ...,
   'provider_ref' => ...], ...])`. It returns `{job_id, status}`. One bind job
   runs per connection at a time (`accounting.bind_job_in_progress`).
5. **When it ends** (`sync_job.completed`, or `sync_job.dead_lettered` when the
   job failed), page `bindJobResults($tenantId, $connectionId, $entity,
   $jobId, $cursor)` until `next_cursor` is null and store each row: `bound`
   is done; `refused` carries `code` (and `bound_provider_ref` on
   `accounting.mapping_conflict`) as in step 4 of "Match and bind records"; `not_attempted` was never
   tried, so send it again in a new job. A job that fails with
   `accounting.bind_job_connection_changed` (the connection was reconnected or
   switched company) keeps the rows bound before it; match again before
   resending the rest.
6. **Refresh** reads the provider again:
   `startSnapshot($tenantId, $connectionId, $entity, true)`, at most once per
   15 minutes per record type. A snapshot expires after 48 hours.

Both jobs report progress while running: `waiting_on` says why a running job
is paused (`duty_cycle`, `slot` or `daily_budget`). Large Xero organisations
may take more than a day, because background jobs share a small part of
Xero's daily call allowance. A job that waits for provider capacity for more
than 24 hours in total fails with `accounting.snapshot_budget_exhausted` or
`accounting.bind_job_budget_exhausted`; start it again later (a bind job:
only the rows that are `not_attempted`).

A snapshot also stops being usable when the runtime operator rotates its
encryption key, because snapshot emails are stored only as a keyed hash. A
ready snapshot from before the rotation then reads as `expired` and matching
falls back as if none were ready; a pull running across the rotation fails
with `accounting.snapshot_key_changed`. Start a new snapshot in both cases.

## 4. Code mappings

One section per entry in `mapping_kinds` whose `granularity` is `code`. For
QuickBooks these are payment method, deposit account, refund account and
income account; for Xero, the same without payment method. Tax codes are
`record` on every provider: match and bind them on the screen above, or map
them here with a treatment. Use `label` as the heading, and `required_for`
to say which operations need it.

For each ERP code (for example your `HST-ON` tax code or `VISA` payment
method), show a dropdown of provider records:

- Payment method and accounts: `referenceOptions($tenantId, $connectionId,
  $kind, $cursor, 50)`. It returns `items` (`provider_ref`, `name`,
  `active`, `usable`) and `next_cursor`. Offer only `usable` ones. Accounts
  also carry `account_type` and `account_code`: show them beside the name, so
  an equity or expense account is not picked for deposits by mistake. The
  usual picks (a bank account, or QuickBooks Undeposited Funds, for deposits
  and refunds) carry `recommended: true` and come first; label them
  "Recommended". Any listed account still maps.
- Tax codes: `listRecords($tenantId, $connectionId, 'tax_code', $cursor)`.
  Add a treatment select: `taxable`, `zero_rated`, `exempt`,
  `not_applicable`.

Save with `setMapping($tenantId, $connectionId, $kind, $erpCode,
$providerRef, $treatment)`. Show the mapping `state` beside each code.
`getMapping($tenantId, $connectionId, $kind, $erpCode)` checks a payment
method or account mapping against the provider each time (one provider read),
so an account archived or changed in the provider shows `inactive` or
`drifted` here before a write fails on it. When the provider cannot be read
(rate limit, outage) it returns the stored state; read it again later rather
than in a loop.

| `state` | Show |
| --- | --- |
| `active` | Mapped. |
| `inactive`, `drifted` | "The provider record changed or was deactivated: choose again." |
| `missing`, `incomplete`, `pending`, or anything else | "Not usable: map it." |

To unmap a code, `deleteMapping($tenantId, $connectionId, $kind, $erpCode)`. For a
tax code this also frees the provider tax code or rate, so another ERP code can
use it, or this code can be mapped again.

```php
// Controller for one dropdown page (Laravel)
public function options(string $kind, Request $request)
{
    $link = $this->link($request);
    $page = IntegrationRuntime::accounting()->referenceOptions(
        $link->tenant_id, $link->connection_id, $kind, $request->query('cursor'), 50,
    );

    return [
        'options' => array_values(array_filter($page['items'], fn ($o) => $o['usable'] ?? $o['active'])),
        'next_cursor' => $page['next_cursor'],
    ];
}
```

## 5. Document sync status

On each invoice, payment, credit memo and refund page, show a badge from your
own outbox row. That row holds the request, `job_id`, status and error code
you stored when you submitted. Do not call the runtime on every page view.

| Outbox state | Badge | Action |
| --- | --- | --- |
| Not submitted | "Not synced" | **Sync** (if the record type is enabled and the operation is `available` in the connection's capabilities). |
| `queued`, `processing` | "Syncing" | None. The poller or webhook updates it. |
| `completed` | "Synced", plus the provider id (`provider_id`) and `total_amount` | **Refresh from provider**. |
| Refused or failed | The problem in plain words | See screen 6. |

**Refresh from provider** calls `refresh($tenantId, $connectionId, 'invoice' or 'payment', $erpId)`
and stores the read (`status`, `total_amount`, `balance`, `revision`). Store
the `revision`, because the next write to that document must send it. When
an `accounting.document.status_changed` webhook arrives, do the same refresh,
one at a time per document (for example under a row lock) so a slower read
cannot overwrite a newer one. Do not store the webhook body, with one
exception: `status` `deleted` cannot be read back, so store it as is.

## 6. Sync issues

A list of outbox rows that need a person, each with one clear next step.
A row gets there in one of two ways:

- **Refused at submit.** The SDK threw `RuntimeProblemException`. Group by
  `$e->decision()`, using the first table below.
- **Failed after it was accepted.** `status()` returned a terminal state
  other than `completed`, with `error.code`. `decision()` is not available
  for these. Use the second table.

| `decision()` | Message and action |
| --- | --- |
| `fix_setup` | The setup is missing something; the outbox row is `waiting`. For `accounting.mapping_missing`, say "Map {mapping_kind} {mapping_erp_code}" and link to screen 3 or 4. For a disabled record type, link to screen 2. For an unlinked document or a connection problem, link to screen 1. Do not retry on a timer. After the fix (the body's `resend_when`), **Retry** resends the same stored request; resend the row automatically when a person saves the mapping. One mapping is named at a time, so the retry can name the next one. |
| `review_and_resubmit` | Show the problem: revision conflict, amount, tax, duplicate number or closed period. The person corrects the ERP document. **Resubmit** sends a new request with a new event id. |
| `do_not_sync` | "Kept in the ERP only", with the reason: before the sync start date, or unsupported by the provider. No retry, except `accounting.before_sync_start` with `compared` `document_date`: if the document was created on or after the sync start date, resend it with `erp_created_at`. |
| `retry_same_request` | "Will retry automatically". Resend the same request after `Retry-After`. |
| `ask_operator` | "Contact support". A release gate refused it. Do not retry. |
| `fix_credentials` | "Integration credentials are wrong". This is for your developers, not the admin. |
| `stop_and_reconcile` | "Needs review", with the code. No retry button. A person checks the provider first. |
| `fix_request` | A developer-facing error. Log it with the code. |

| Job `status` | Message and action |
| --- | --- |
| `failed` with a documented `accounting.*` `error.code` | Use that code's action from the errors table in [accounting-operations.md](accounting-operations.md#errors). Offer **Resubmit** only for codes whose action is to correct and resend with a new key, which proves nothing was written. |
| `dead_lettered`, or `failed` with an unfamiliar code | "Needs review". The provider outcome may be unknown. Reconcile with the operator. Never resubmit under a new key. |
| `manually_resolved` with a `result` | An operator confirmed the write in the provider and the runtime verified it. Treat it like `completed`: record `provider_id` and `lines`. No retry. |
| `cancelled`, `manually_resolved` without a `result` | "Needs review". Use the operator's reconciliation result. No retry. |

Never offer a button that mints a new idempotency key for the same business
event. A new key is only for a corrected resubmit after
`review_and_resubmit`, or a failed job whose documented code proves nothing
was written.

## 7. Integration activity log

A timestamped log your customer can read, for example on the accounting
settings page or under one invoice: "Invoice INV-1 updated in QuickBooks",
"QuickBooks reports invoice INV-1 is paid", "Payment PAY-7: create failed in
Xero. The accounting period is closed in Xero.", "QuickBooks needs to be
reconnected."

Read it from `GET /v1/activity` (`(new Activity($client))->list()` or
`->each()` in the PHP SDK, `IntegrationRuntime::activity()` in Laravel). Do
not build it from your own outbox: the runtime also records changes made in
the provider, which your outbox never sees.

```php
$activity = new Activity($client);
foreach ($activity->each($tenantId, ['erp_id' => 'INV-1', 'limit' => 50], maxPages: 2) as $event) {
    // $event['occurred_at'], $event['summary'], $event['type'], $event['error']
}
```

Each event, newest first:

| Field | Meaning |
| --- | --- |
| `id` | Stable. Use it to avoid showing an event twice. |
| `type` | `operation`, `document.changed`, `connection.connected`, `connection.reconnect_required` or `connection.disconnected`. New types may be added: show an unknown type by its `summary`. |
| `occurred_at` | ISO-8601 UTC. An operation's is when you sent it; see `operation.completed_at` for when it finished. |
| `summary` | One customer-safe English sentence. It never contains provider text. Show it as is, or write your own from the fields below. |
| `operation` | For `operation`: `name` (for example `accounting.invoice.update`), `job_id`, `outcome` and `completed_at`. |
| `document` | `type`, `erp_id` (your id), `provider_id` (for a finished `operation`, the `provider_id` of its result; for an apply or unapply that is not the id of the application on QuickBooks) and, for `document.changed`, the provider `status` (`open`, `partially_paid`, `paid`, `voided`, `deleted`). |
| `connection` | For `connection.*`: `status`, `previous_status`, `reason`. |
| `error` | For a failed operation: `code` (the same neutral code `status()` returns), a customer-safe `message`, and `reason` (for `accounting.operation_disabled` and `accounting.capability_unsupported`, the same reason the capabilities read gives; otherwise null). |

`operation.outcome` is `pending`, `succeeded`, `failed`, `resolved` (support
marked it resolved, which does not by itself prove the write happened) or
`cancelled`. An operation is one event whose outcome is updated in place, so
re-read recent pages to show the latest outcome.

Filters: `connection_id`; `erp_id` (that document plus the payments, refunds
and credit applications that name it as their invoice; connection events are
left out); `types` (`operation`, `document`, `connection`, comma-separated);
`since` and `until` in Unix epoch milliseconds (default the last 90 days, at
most 366 days apart); `limit` up to 100. Follow `next_cursor` with the same
filters until it is null. A page can hold fewer events than `limit`, even
none, while `next_cursor` is set.

What it covers and for how long:

- Operations sent through `POST /v1/accounting/operations`. Native
  `/v1/operations/execute` jobs, record matching and the other APIs (calendar,
  meetings, email, PBX, shipping) are not included. A
  replay of a failed operation runs as a new job and does not change the
  original's event.
- Document changes the provider reported for documents the runtime wrote on
  that connection. When the `accounting.document.status_changed` webhook was
  sent for a change, the event has the same id. The feed also keeps changes
  recorded before a reconnect or disconnect that the webhook no longer sends.
  After your own write, the provider read-back can add a `document.changed`
  event too.
- Connection changes, filtered as the `connection.*` webhooks are (a
  disconnect of a connection that never connected is left out). These are
  kept for 90 days; operations and document changes are kept longer.
- An operation's time is when its request was first received. A request that
  was refused and then accepted on a later retry keeps that first time, so
  re-read recent pages rather than relying on the cursor alone to find new
  events.
