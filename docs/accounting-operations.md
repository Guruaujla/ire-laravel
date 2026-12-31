# Accounting operations reference

The provider-neutral accounting API. The ERP integrates once; QuickBooks is the
first provider and Xero the second (see [Xero](#xero)), and adding or swapping a
provider later is runtime work, not ERP work. Requests carry ERP ids, ERP codes and decimal-string money only. The
runtime resolves the tenant's accounting connection, maps ERP ids and codes to
the provider's records, and admits the provider's native operation with every
native guard (release gates, duplicate protection, tax verification, rate
limits, read-back).

Every request below is also in machine-readable form in
[accounting-operations.json](accounting-operations.json). That file is checked
in CI against the runtime's own request schema, so a request copied from it has
the right shape. The ids and amounts in it are made up.

For the ERP screens to build on top of this API (connection, settings, record
matching, code mappings, sync status), see
[accounting-erp-screens.md](accounting-erp-screens.md#erp-screens-for-accounting).

A valid request does not mean the operation is enabled. A write refused by a
release gate returns `403 accounting.operation_disabled`; do not loop on it.

## Before any write

1. Sign every `/v1` request. Use an SDK: PHP (`Accounting`) or the Laravel
   package (`IntegrationRuntime::accounting()`).
2. Register or resolve the runtime `tenant_id` for your workspace
   (`POST /v1/tenants`, `GET /v1/tenants/by-external-id/{external_tenant_id}`).
3. Connect the provider (`POST /v1/connections/connect-session`). Then
   `GET /v1/accounting/providers?tenant_id=…` returns the tenant's accounting
   `connection` and each provider's capabilities and mapping kinds.
4. Onboard master data:
   - Customers, items and tax codes: `GET …/records/{entity}` lists provider
     records, `POST …/records/{entity}/match` proposes matches by email, SKU or
     name, `POST …/records/{entity}/bind` binds ERP ids to provider records.
     Or create customers and items with the upsert operations.
   - Prepayments entered in the provider (opening balances):
     `records/prepayment` lists, matches and binds a customer's open credits
     (see [Opening balances](#opening-balances-credits-entered-in-the-provider)).
   - Codes (tax codes, payment methods, deposit/refund/income accounts):
     `GET …/reference-data/{kind}/options` pages the provider records a code
     kind (`payment_method`, `deposit_account`, `refund_account`,
     `income_account`) can point at, for a mapping dropdown (`items`,
     `next_cursor`; inactive ones are included, offer only active ones; tax
     codes are listed by `records/tax_code`),
     `GET …/reference-data/{kind}?provider_ref=…` or `?name=…` looks up one
     by its exact id or name, and `PUT …/mappings/{kind}/{erp_code}` maps an
     ERP code to it. A QuickBooks `income_account` can be an Income or an
     Other Income account; a Xero one can be any revenue-class account.
5. Check `GET …/settings`: a new document created before `sync_start_date`
   is refused with `accounting.before_sync_start` (send `erp_created_at` so the
   runtime judges by creation, not the document date; see
   [The envelope](#the-envelope)), and a write of a disabled record type with
   `accounting.record_type_disabled`.
6. Read `GET …/capabilities` (`Accounting::capabilities`) to decide which
   actions to show. See [Capabilities](#capabilities).

`…` is `/v1/accounting/connections/{connection_id}`. A missing mapping is
refused with `409 accounting.mapping_missing`, naming the kind and code.
`GET …/mappings/{kind}/{erp_code}` checks a code mapping (payment method,
deposit, refund or income account) against the provider on every read and
reports `state` `inactive` (archived or inactive there) or `drifted` (gone, or
no longer usable for the kind, such as an account whose type changed). When
the provider cannot be read (rate limit, outage) it reports the stored state.

Customer and item upserts are checked against the provider before they are
accepted, so a clash is refused at submit rather than as a failed job.
QuickBooks: a customer create whose name a customer, vendor or employee
already uses (letter case ignored), or an item create whose name an item
uses, is `409 accounting.document_exists`; an item update whose `type`
differs from the QuickBooks item is `409 accounting.unsupported_change`. When
QuickBooks cannot be read at submit, the job runs the same checks, and a
QuickBooks duplicate-name refusal answers `accounting.document_exists` too.

## The envelope

Every write is `POST /v1/accounting/operations`:

| Field | Value |
| --- | --- |
| `tenant_id` | Runtime tenant ID. |
| `connection_id` | Optional. Without it the tenant's one active accounting connection is used. |
| `operation` | One of the operations below. |
| `erp_id` | Your ERP document id for this operation (invoice id, payment id, refund id, ...). |
| `idempotency_key` | Derive it once from the business event, store it, and reuse it unchanged on every retry. Up to 255 characters (the PHP SDK and Laravel package accept up to 128). |
| `payload` | Operation-specific; see the examples. |
| `erp_created_at` | Optional, creates only (`invoice.create`, `payment.create`, `refund.create`, `credit_memo.create`, `credit_memo.apply`, `prepayment.create`, `prepayment.refund`). When the ERP created the document, RFC 3339 with the tenant's local offset (`2026-11-18T09:12:00-05:00`). See [Sync start date](#sync-start-date). |

The `202` returns `job_id` and `polling_url`. Persist both with the ERP
document before anything else.

Every date is `YYYY-MM-DD` and must be a day that exists. `2026-02-30` is
refused with `400 request.validation_failed`, and nothing is written.

### Sync start date

Each connection has a `sync_start_date` (`GET …/settings`), set to the day the
customer connected. It keeps history that is already in the provider from
being written again. It applies only to new documents:

- With `erp_created_at`, a create is refused only when the ERP **created** the
  document before that day. An invoice created on 18 Nov but dated 12 Nov, on
  a connection made on 17 Nov, goes through. The date compared is the
  calendar date in the offset you send, so send the tenant's local offset (a
  `Z` time can land on the previous or next day).
- Without it, the document date is compared, so a backdated document is
  refused. Send `erp_created_at` on every create.
- Updates, voids and deletes of an invoice, and voids, deletes and changes of
  a payment, are never checked against it: the document is already in the
  provider. The provider's closing date still applies to them.

`erp_created_at` is not part of the request's identity. A document refused
with `accounting.before_sync_start` was never accepted, so you can resend it
with `erp_created_at` added under the same idempotency key (or a new one).

## Operations

| Operation | `erp_id` | Payload |
| --- | --- | --- |
| `accounting.customer.upsert` | ERP customer id | `customer` {name, email?, currency, phone?, first_name?, last_name?, company_name? (QuickBooks only), billing_address?, shipping_address?}; an address is {line1, line2?, city?, region?, postal_code?, country?} and replaces the stored one (omitted parts are cleared); phone, names and addresses are written but not read back |
| `accounting.item.upsert` | ERP item id | `item` {name, type `service` or `non_inventory`, income_account (ERP code), unit_price, description?, sku? (QuickBooks only)}; an update keeps the item's QuickBooks type; a different type (or an Inventory item) is refused with `409 accounting.unsupported_change` |
| `accounting.invoice.create` | ERP invoice id | `invoice` {number?, issue_date, due_date?, currency, customer.erp_id, reference?, lines}, `expected_totals` (see [Invoice reference](#invoice-reference)) |
| `accounting.invoice.update` | ERP invoice id | `change_id`, the full new `invoice` (same customer, issue date, items, tax codes and line ids; reference?), `expected_totals`, `before` {expected_revision, totals} |
| `accounting.invoice.void` | ERP invoice id | `void_id`, `invoice` {issue_date, currency, customer, expected_revision, before_totals} |
| `accounting.invoice.delete` | ERP invoice id | `delete_id`, `invoice` {issue_date, currency, customer, expected_revision, before_totals} (QuickBooks only) |
| `accounting.payment.create` | ERP payment id | `payment` {date, amount, currency, customer, payment_method?, deposit_account?, reference?}, `invoice` {erp_id, expected_revision, expected_balance} (see [Payment method and deposit account](#payment-method-and-deposit-account)) |
| `accounting.payment.void` | ERP payment id | `void_id`, `payment.expected_revision` |
| `accounting.payment.delete` | ERP payment id | `delete_id`, `payment.expected_revision` |
| `accounting.payment.update` | ERP payment id | `change_id`, `payment.expected_revision`, and any of `payment.amount`, `.date`, `.payment_method`, `.deposit_account`, `.reference` |
| `accounting.refund.create` | ERP refund id | `refund` {number, date, lines with `original_erp_line_id`, payment_method?, refund_account}, `expected_totals`, `original_invoice` {erp_id, before_totals}, `original_payment.erp_id` |
| `accounting.credit_memo.create` | ERP credit memo id | `credit_memo` {number, date, lines with `original_erp_line_id`}, `expected_totals`, `original_invoice` {erp_id, before_totals}; or, for a standalone credit, no `original_invoice` and no `original_erp_line_id` (see [Standalone credit memos](#standalone-credit-memos)) |
| `accounting.credit_memo.apply` | ERP application id | `application` {date, amount, currency, customer}, `credit_memo.erp_id`, `invoice` {erp_id, before_totals} |
| `accounting.prepayment.create` | ERP prepayment (top-up) id | `prepayment` {date, amount, currency, customer, deposit_account?, payment_method?, reference?, private_note?} (see [Retainers and wallets](#retainers-and-wallets)) |
| `accounting.prepayment.apply` | ERP application id | `prepayment.erp_id`, `invoice.erp_id`, `application` {amount, date?} |
| `accounting.prepayment.unapply` | ERP application id | `unapply_id` |
| `accounting.prepayment.refund` | ERP refund id (on QuickBooks, not containing `#link#`) | `prepayment.erp_id`, `refund` {date, amount, refund_account, reference?} |
| `accounting.prepayment.void` | ERP prepayment id | `void_id` (QuickBooks only) |

Rules that apply to all of them:

- Document numbers (`invoice.number`, `credit_memo.number`, `refund.number`)
  and the `reference` of a payment, prepayment or prepayment refund are at most
  21 characters. Spaces around them, and around a line's `description`, are
  removed before anything is written, because QuickBooks does not keep them; one
  that is only spaces counts as left out. Not in production yet: the result of an
  invoice create or update, a credit memo and a refund carries `number`, the number
  the provider stored, and so does the invoice document read.
- **Known limit (QuickBooks):** an invoice that was sent with spaces around a line's
  `description` before the runtime removed them has no verified line ids here, so
  its refund, credit memo and update answer `409 accounting.document_unlinked`.
  A payment on it and its void work. Make the change in QuickBooks, or void the
  invoice and send it again under a new `erp_id` and a new number.
- Money is a decimal string with at most two decimals (`"113.00"`) and never
  negative. Lines are
  tax-exclusive; `expected_totals` is what the ERP computed and must match the
  provider's verified totals.
- Tax is compared in exact cents; there is no tolerance. When you leave out
  `expected_totals.tax_lines`, the runtime works out the tax from the mapped
  tax codes and `total_tax` must equal it: for each line, the line `amount`
  times the rate, rounded half-up to the cent, then summed. Each component
  of the tax code is rounded on its own (a line at GST 5% + QST 9.975% is two
  rounded amounts), the same on QuickBooks and Xero. Compute tax per line and
  per component with the provider's exact rate, not on the document subtotal
  and not with one combined rate; a one-cent difference is `409
  accounting.tax_mismatch`.
  One exception: `accounting.invoice.update` on QuickBooks rounds once per
  component on that component's whole taxable base (the sum of the lines that
  carry it), which is how QuickBooks recalculates an edited invoice. Two
  `10.05` lines at 13% are `2.62` on create and `2.61` on update. Xero updates
  round per line, as creates do. Sending `tax_lines` replaces this
  calculation with your own per-component amounts. On a QuickBooks
  `accounting.invoice.create`, `tax_lines` must still fit the rounding the
  invoice is created with, or the request is `409 accounting.tax_mismatch`
  before anything is sent (until now it failed later, as a job).
- `expected_totals.tax_rounding` says how you rounded: `per_line` (the
  default, above) or `per_rate` (one half-up amount per component on that
  component's whole taxable base, "total-first"). `per_rate` is for
  `accounting.invoice.create`, `accounting.credit_memo.create` (linked or
  standalone) and `accounting.refund.create` on QuickBooks where the
  connection's capabilities show `tax.rounding_per_rate`; Xero refuses it with `422
  accounting.capability_unsupported`. With `per_rate`, `total_tax` (and
  `tax_lines`, when sent) must equal that calculation in exact cents. When it
  gives the same amounts as per-line rounding, the invoice is created exactly
  as a `per_line` one. Otherwise the runtime sends your per-rate tax to
  QuickBooks, after checking it against the company's live tax rates: if they
  differ (for example a rate changed in QuickBooks), the job fails with
  `accounting.tax_mismatch` (`provider_detail`
  `quickbooks.invoice_tax_override_rate_changed`) and nothing is sent; refresh
  the tax code mapping, recompute and resend with a new idempotency key (the
  same `erp_id` is fine). A credit memo or refund takes its own
  `tax_rounding` (default `per_line`); nothing links it to the invoice's.
  Send the invoice's rounding on its reversals so that a full reversal
  matches it to the cent: with the other rounding, a full reversal can come
  out a cent over (refused as `accounting.amount_exceeded`) or a cent under.
- Partial reversals, `tax_rounding` `remainder` (QuickBooks). When you lower an order and refund or credit the
  difference, your tax is often "tax before minus tax after": two rounded
  amounts subtracted. That can be one cent off the tax on the refunded net.
  Example: invoice net `93.38`, HST 13% `12.14`; after the edit net `64.19`,
  tax `8.34`; the refund is net `29.19` with tax `3.80`, while 13% of
  `29.19` rounds to `3.79`. Send `expected_totals.tax_rounding` `remainder`
  on `accounting.refund.create` or `accounting.credit_memo.create` with
  `original_invoice`, together with `tax_lines`. Each component's tax may then
  be the `per_rate` amount or exactly one cent above or below it (a 0%
  component stays `0.00`); anything wider is `409 accounting.tax_mismatch`
  and nothing is sent. `tax_lines` are required, and a standalone credit memo
  cannot use it (both `400 request.validation_failed`). All reversals of an invoice together still can
  never carry more net, tax or total than the invoice (`accounting.amount_exceeded`),
  so the cent cannot add up past the invoice's tax. Before sending, the
  runtime checks the tax against the company's live rates, as with
  `per_rate`. Tax equal to the `per_line` result is sent as a `per_line`
  document, and tax equal to the `per_rate` result as a `per_rate` one (which
  needs `tax.rounding_per_rate` when it differs from per-line). Only tax that
  differs from both needs `tax.rounding_remainder` in the connection's
  capabilities; otherwise it is refused with
  `accounting.capability_unsupported` before anything is sent. Xero refuses
  `remainder` with `422 accounting.capability_unsupported`.
- Lines carry `erp_line_id`. The result maps each to a `provider_line_id`;
  refunds and credit memos name the original line by `original_erp_line_id`.
- `accounting.refund.create` and credit memo `erp_id`s use only letters,
  digits and `_ . : -`.
- Writes to an existing document carry the ERP's own last `revision` and
  before-state. The runtime never fills them in. A mismatch is `409
  accounting.revision_conflict`: refresh the document, show the difference to
  a person, and build a new business event. Never retry it blindly.
- A `change_id` names one change of an invoice for good. A retry of the same
  request reuses it with the same idempotency key. A `change_id` whose earlier
  request failed after the update was prepared is used up: a request under it
  with a new idempotency key is answered `409 accounting.revision_conflict` at
  submit, with nothing admitted or sent. A request with another body under a
  `change_id` that is completed or still in progress is admitted, then fails
  as a job with `accounting.revision_conflict`, and nothing is sent. Either
  way, send the change under a new `change_id` and a new idempotency key. A
  new `change_id` is always safe to use.
- The provider's closing date is checked on every write; a write dated on or
  before it is `409 accounting.period_closed`.
- QuickBooks and Xero: CAD home currency only; unmapped tax codes are refused.
- QuickBooks tax rates with a history (for example "PST (SK) on sales": 5%
  until 2017-03-22, then 6%) can be mapped. The runtime uses the rate in force
  today: PST SK shows `rate_percent` 6 and GST/PST SK shows 11 (GST 5% plus
  PST 6%). Because QuickBooks charges such a rate by the document date, an
  `accounting.invoice.create`, `accounting.credit_memo.create` (linked or
  standalone) or `accounting.refund.create` dated before the current rate
  started (2017-03-23 for Saskatchewan PST) is `409 accounting.tax_mismatch`,
  and nothing is sent. A refund or credit memo is checked on its own date. A
  lines change to an invoice dated before it fails as a job with
  `accounting.tax_mismatch` (`provider_detail`
  `quickbooks.invoice_update_tax_rate_date`); a lines change naming a rate
  with no single rate in force today (ended, or a change scheduled for a
  future date) fails the same way with
  `quickbooks.invoice_update_tax_rate_unusable`. Voids, deletes, payments,
  applies and unapplies are not affected. A tax code whose rate has ended (the
  old "HST NB", "HST NL" and "HST PE" codes, replaced by the "2016" codes)
  stays `usable: false`, with an `unusable_detail` naming the end date; map
  the current code instead. A rate with a change scheduled for a future date
  cannot be used until that date passes.

### Retainers and wallets

**Rolling out.** The `accounting.prepayment.*` operations are in the contract
and the SDKs. `prepayment.create`, `prepayment.apply`, `prepayment.unapply`
and `prepayment.refund` are built for QuickBooks and Xero, and
`prepayment.void` for QuickBooks; each stays disabled until it is qualified
and enabled for your app (`403 accounting.operation_disabled` until then).
Xero `prepayment.void` answers `422 accounting.capability_unsupported` with
`reason` `provider_unsupported` and `alternative` `accounting.prepayment.refund`.
`GET .../capabilities` shows what is available. Until
then, keep wallet top-ups in your ERP and sync them later (their dates are
kept). Do not post them as income.

Money a customer pays before the invoice (a retainer, deposit or wallet
top-up) is a **prepayment**: customer credit, not income. Income and tax are
recorded on the real invoice; applying the prepayment settles it.

| | QuickBooks | Xero |
| --- | --- | --- |
| `prepayment.create` | A payment with no invoice (unapplied; customer credit in Accounts Receivable) | An overpayment (customer credit in Accounts Receivable) |
| `prepayment.apply` | The payment is applied to the invoice | An allocation of the overpayment to the invoice |
| `prepayment.unapply` | That application is removed; the invoice reopens | The allocation is deleted; the invoice reopens |
| `prepayment.refund` | A cheque from `refund_account`, linked to the payment | A refund payment against the overpayment |
| `prepayment.void` | Voids the payment; refused while it has an open application or refund | Unsupported (`alternative` `accounting.prepayment.refund`): Xero cannot delete it |

- **No revision to send.** Unlike other writes to an existing document,
  `apply`, `unapply`, `refund` and `void` carry no `revision` or
  before-state: the runtime reads the prepayment and invoice fresh, one write
  at a time per connection, so concurrent applications queue instead of
  conflicting.
- **Settings.** The `payment` record type gates `create`, `apply`, `unapply`
  and `void`; the `refund` record type gates `refund`.
- **One prepayment per call.** A wallet draw that spends several top-ups is
  one `apply` per top-up, oldest first.
- **QuickBooks refund and Accounts Receivable.** The refund cheque is coded
  to the Accounts Receivable account the payment used. When the payment names
  none, the runtime uses the company's one active A/R account in the
  payment's currency, so a multicurrency company with a USD A/R account
  beside its CAD one works. With several A/R accounts in that currency, or
  none, the refund is refused before anything is written
  (`prepayment.ar_account_unconfirmed`).
- **Limits are the provider's.** An application is at most the prepayment's
  remaining credit and the invoice's open balance; the customer and currency
  must match. On QuickBooks the runtime reads both fresh and refuses an
  `apply` over either with `accounting.amount_exceeded` before anything is
  sent (QuickBooks itself would silently cap an amount over the invoice's
  balance). Only the part QuickBooks has not already applied by itself
  counts.
- **QuickBooks "Automatically apply credits".** When this QuickBooks setting
  is on, QuickBooks applies open credit to every new invoice for the customer
  by itself. `apply` then completes without a second write, and every result
  and event reports the applications QuickBooks actually holds. If your
  wallet decides which invoices to pay, turn the setting off in QuickBooks
  (Settings, Account and settings, Advanced, Automation). We recommend it off
  for every wallet user. The capability feature `prepayment.auto_apply_credit`
  says the connection reports these automatic applications.
- **Application date.** Xero records it: `application.date`, or when you
  send none, the later of the invoice and prepayment dates (Xero moves an
  earlier date to the later one). The result's `application.date` is the date
  Xero stored. QuickBooks has none, and the prepayment keeps its own date.
- **Xero connections made before prepayments need a reconnect.** A Xero
  prepayment is a bank transaction, which needs Xero's
  `accounting.banktransactions` scope. Connections consented before the
  runtime asked for it do not hold it: `prepayment.create` on such a
  connection is refused `409 accounting.reconnect_required` (`missing_scopes`
  `accounting.banktransactions`, `provider_detail` `xero.scope_missing`)
  before anything is sent, and `GET .../capabilities` shows it unavailable
  with `reason` `reconnect_required`. Ask the customer to reconnect Xero (the
  same connect-session flow), then resend the same request. Nothing else
  needs a reconnect: invoices, payments, credit memos, refunds, `apply` and
  `unapply` keep working on the older grant.
- **Xero.** A prepayment is an overpayment into the mapped `deposit_account`
  (required), with `reference` as its Reference; `payment_method` and
  `private_note` are accepted and ignored. `apply` allocates a prepayment
  written through this API to an invoice written through this API; `unapply`
  deletes that allocation. If Xero no longer holds the allocation, nothing is
  written and the result's `application.amount` is `0.00`. Only one apply or
  unapply per prepayment runs at a time.
- **Result.** A prepayment result carries `total_amount`, `remaining` (credit
  not yet applied) and `applications` (`invoice_provider_id`, `amount`) as the
  provider holds them, with `document_type` `prepayment`. An `apply` or
  `unapply` result has `document_type` `prepayment_application`, with
  `application` (`amount`, and `auto_applied_amount`: the part QuickBooks had
  already applied by itself), `prepayment` (`erp_id`, `provider_id`) and the
  invoice it touched. Its `provider_id` is the prepayment's for QuickBooks and
  Xero's AllocationID for Xero. `GET .../documents/prepayment/{erp_id}`
  refreshes a prepayment from either provider; its `balance` is the credit not
  yet applied.
- **Refund.** `refund` returns part or all of the remaining credit as cash.
  The amount is at most the prepayment's remaining credit, and the refund
  date must be after the provider's closing date; both are the provider's own
  limits, checked before anything is written. QuickBooks records it in two
  writes: a cheque from `refund_account`, then the cheque linked to the
  prepayment. If the cheque was written but the link was not, the refund ends
  `accounting.refund_incomplete` with `candidate_provider_id` naming the
  cheque: fix the cause, then resume with the same `erp_id`, a new
  idempotency key and the same body. Only the link is sent; the cheque is
  never written twice. A link QuickBooks refused after it was sent is never
  re-sent under the same attempt: the resume sends a fresh one. Until it
  completes, a refund whose cheque exists blocks on that prepayment any
  `apply` that would write (an `apply` QuickBooks had already made by itself
  still records), any other `refund`, and `void`. `unapply` stays available,
  so applied credit can still be freed. A refund result has `document_type` `refund`,
  `provider_id` the cheque, `prepayment` (`erp_id`, `provider_id`), and the
  prepayment's `remaining`, `applications` and `refunds` (`provider_id`,
  `amount`) after it. A prepayment create result lists `refunds` too when
  the prepayment holds any (a create replayed after a refund), and on
  QuickBooks carries `status` `voided` with `total_amount` `0.00` once the
  prepayment was voided.
  Xero records the refund in one write: a refund payment against the
  overpayment from `refund_account`, and the result's `provider_id` is that
  payment's PaymentID. Only one refund per prepayment runs at a time, and
  none while an `apply` or `unapply` of it is pending. A Xero refund that may
  have reached Xero is never sent again: it ends `accounting.write_uncertain`
  for an operator.
- **Void.** `void` drops the prepayment to zero. QuickBooks would silently
  reopen any invoice or cheque linked to it, so a prepayment with any linked
  line (an application, including one QuickBooks applied by itself, or a
  refund) is refused with `accounting.unsupported_change`: unapply or refund
  first. `void_id` names one void; a void refused for good can be retried
  under a new `void_id`. The result has `document_type` `prepayment` and
  `status` `voided`.
- **Application ids are never reused.** An application id names one
  application for good. To apply again after an `unapply`, send a new
  application id; the unapplied one is refused with
  `409 accounting.document_exists`. An `unapply` refused for good can be
  retried under a new `unapply_id` (any id of 1-255 characters).
- **Tax.** No tax is recorded on a prepayment. If a retainer is taxable when
  paid (ask the accountant), issue a retainer invoice and record its payment
  with `accounting.invoice.create` and `accounting.payment.create` instead.

#### Opening balances: credits entered in the provider

A customer's credit the accountant entered in QuickBooks or Xero by hand (an
opening balance from before the ERP) can be bound to an ERP prepayment id.
After that, `prepayment.apply`, `prepayment.unapply`, `prepayment.refund`
and `prepayment.void` work on it as on a credit `prepayment.create` wrote,
within what the provider allows (Xero has no prepayment void). Binding reads
the provider only and writes nothing there.

1. Bind the customer first (`records/customer`).
2. `GET …/records/prepayment?tenant_id=…&customer=<erp customer id>` lists
   that customer's open credits, read live: QuickBooks payments with an
   unapplied amount, Xero overpayments with remaining credit. Each record has
   `provider_ref`, `credit_type` (`payment` or `overpayment`), `currency`,
   `date`, `reference`, `total_amount`, `open_amount`, `usable` and
   `bound_erp_id` (the ERP id holding it now, or null). Follow `next_cursor`.
   An unbound customer is `409 accounting.mapping_missing`; `source=snapshot`
   and `q` are not offered for prepayments.
3. Optional: `POST …/records/prepayment/match` with up to 25
   `{erp_id, name, customer, amount?}` suggests credits by amount. It never
   returns `matched`: a person confirms each one.
4. `POST …/records/prepayment/bind` with `{erp_id, provider_ref, customer}`
   rows. The runtime reads each credit on the connection's current company
   and binds it only if it belongs to that customer, is in CAD, has open
   credit, and is not held by another ERP id (bound, or written by
   `prepayment.create`). A bound row has `prepayment` with `origin` (`bound`,
   or `runtime` when the ERP id already holds the credit it created),
   `change` (`linked`, `rebound` or `unchanged`), `previous_provider_ref`,
   `total_amount` and `open_amount`. Its `mapping.revision` is the binding's
   version stamp: it changes on every re-bind; compare it for equality only.

Refused rows carry `reason`: `customer_mismatch`, `no_open_credit`,
`not_usable_for_kind` (not CAD, or a Xero credit that is not a customer
overpayment), `currency_unknown` (the provider reported no currency for the
credit, so the runtime cannot verify it is CAD; listed with `currency` null), `bound_to_other_record` (with `bound_erp_id`),
`record_already_bound` (the ERP id holds a different credit it created; with
`bound_provider_ref`), `has_applications`, `create_failed` (this ERP id's
own `prepayment.create` failed: bind the credit under a new erp_id), or
`pending_change` (with `accounting.provider_unavailable`). A bound ERP id can
be re-bound to another credit until the runtime has applied, unapplied,
refunded or voided it; after that the bind is refused with
`has_applications`. While an apply, unapply, refund or void of the ERP id is
queued or running, a re-bind is refused with `pending_change`. An apply,
refund or void accepted before a re-bind but not yet queued is cancelled
instead and answered `409 accounting.document_unlinked` with
`reason` `mapping_changed`; nothing is sent. Resend it under a new
`idempotency_key`. The 409 carries the cancelled job's `job_id` and
`polling_url`. The same request again answers the same 409, and
`GET /v1/accounting/operations/{job_id}` shows the job `cancelled` with
`error.reason` `mapping_changed`. No webhook fires for a cancelled job, so
only the 409 and the GET carry the reason.

- **Writes in flight.** While a payment or prepayment write on the connection
  may have reached the provider and is not settled, the credits it could hold
  are listed with `usable: false` and `unusable_reason` `pending_change`, and
  their bind is refused with `pending_change`. A write with no provider id yet
  could hold any credit, so it holds every credit of the connection until it
  settles (one in doubt until it is reconciled). A write that failed holds
  nothing, unless recovery may still treat it as sent: a QuickBooks write that
  failed within a minute of its first call (a retry re-sends it with the same
  request id), or one refused for an expanded case. Retry later.
- **No create.** `prepayment.create` under a bound ERP id is refused with
  `409 accounting.document_exists` before anything is sent; a create admitted
  before the bind fails without writing.

**Which credits the bind finds.** Only two credit types: QuickBooks
unapplied payments (a Payment with an unapplied amount) and Xero
overpayments (a customer overpayment with remaining credit). Other credits
are not listed and cannot be bound:

- **Xero prepayments** (the Xero "prepayment" document). A Xero prepayment
  can carry tax lines, so allocating one to an invoice could record the tax
  twice. Allocate them in Xero itself.
- **QuickBooks credit memos.** Not covered by this bind yet.

### Standalone credit memos

A credit memo does not have to reverse an invoice. Leave out
`original_invoice`, and leave `original_erp_line_id` off every line, to give
a customer credit with no money moving and no invoice behind it: a goodwill
credit, or wallet credit for a retainer. Each line names a mapped item and
tax code, as on an invoice. The customer then draws on it with
`accounting.credit_memo.apply` against any open invoice of the same customer;
apply it in several parts, across invoices, until the credit is used.

```json
{ "operation": "accounting.credit_memo.create", "erp_id": "cm_2001",
  "idempotency_key": "cm_2001-create",
  "payload": {
    "credit_memo": { "number": "CM-2001", "date": "2026-11-21",
      "currency": "CAD", "customer": { "erp_id": "cus_17" },
      "lines": [ { "erp_line_id": "l1", "item": { "erp_id": "svc_goodwill" },
        "description": "Goodwill credit", "quantity": "1",
        "unit_price": "50.00", "amount": "50.00", "tax_code": "HST_ON" } ] },
    "expected_totals": { "net_amount": "50.00", "total_tax": "6.50",
      "total_amount": "56.50" } } }
```

- Send `original_erp_line_id` on every line with `original_invoice`, and on
  none without it; a mix is `400 request.validation_failed` (its `errors`
  name the line).
- The amount must be positive, the currency CAD (the home currency), and
  every tax code mapped (`409 accounting.mapping_missing` otherwise).
- One `erp_id` is one credit: an id already sent as a credit against an
  invoice cannot be sent again as a standalone credit, nor the reverse
  (`409 accounting.document_exists`). The check runs again just before the
  write is sent, one write at a time per connection, so two requests that
  race under one id never both create a credit: the later one fails with
  `accounting.document_exists` and nothing is sent.
- QuickBooks writes a CreditMemo
  (`quickbooks.credit_memo.create_standalone`); Xero writes an AUTHORISED
  `ACCRECCREDIT` credit note (`xero.credit_note.create_standalone`). Both are
  read back and verified before the result is published, and both **ship
  disabled**: until enabled for your app the request is refused with `403
  accounting.operation_disabled`. A credit memo with `original_invoice` is
  not affected. `features` reports `credit_memo.standalone`.
- The result is the credit memo's: `provider_id`, `total_amount` and
  `balance` (the credit not yet applied).
- `accounting.credit_memo.apply` on a standalone credit must name an
  invoice of the credit's customer (`400 accounting.invalid_input`
  otherwise). The amount may not exceed the credit left after every earlier
  application, on any invoice (`accounting.amount_exceeded`).
- **QuickBooks "Automatically apply credits".** A standalone credit memo is
  open customer credit. If your QuickBooks shows this setting (Intuit offers
  it in US companies) and it is on, QuickBooks may apply the credit to the
  customer's invoices by itself. The runtime allows this and reports it:
  when a read-back finds less credit left than was written, or an `apply`
  finds QuickBooks' own application of the credit on the invoice, it
  records `accounting.credit_memo.auto_apply_detected`, with the amounts,
  in its logs and audit trail. An `apply` that QuickBooks already made by itself, to
  that invoice for that amount, completes with no second write; its
  `provider_id` is the QuickBooks payment that holds the application. Any
  other `apply` is capped by the credit QuickBooks has left
  (`accounting.amount_exceeded`). Whenever the credit is partly applied,
  an `apply` checks the invoice's payments not made through this API
  before it writes, whatever earlier applies did. If the invoice has more
  of them than one `apply` checks (three), the `apply` is refused with
  `accounting.revision_conflict` and nothing is written. Resending does not
  help while the invoice has those payments: make that application in
  QuickBooks directly. If an earlier attempt's answer was lost and the
  retry cannot check them all, the `apply` ends `accounting.write_uncertain`
  instead: the earlier attempt may have landed, so do not resend or apply it
  by hand; the operator reconciles it. If your system decides which invoices a
  credit pays, turn the setting off in QuickBooks. The capability feature
  `credit_memo.auto_apply_credit` says the connection reports these
  automatic applications; Xero never applies a credit note by itself.
- If the credit is written but its read-back does not match what was sent,
  or its `erp_id` is already indexed to another document, the job fails with
  `accounting.write_uncertain` and is not sent again: the credit exists in
  the provider but is not published, and cannot be applied until support
  reconciles it against the provider's record.

### Reversing payments and invoices

Four operations reverse or change a document written through this API:
`accounting.payment.void`, `accounting.payment.delete`,
`accounting.payment.update` and `accounting.invoice.delete`. Each one ships
disabled. It becomes available for your app only once it is qualified and
then enabled for the app; until then it answers
`403 accounting.operation_disabled`. `GET /v1/accounting/providers` lists the
operations each provider supports, which is not the same as enabled: check
your app's **Operations** section in the developer Console before you offer
one of them in the ERP.

What each provider does with each operation:

| Operation | QuickBooks | Xero |
| --- | --- | --- |
| `accounting.payment.void` | Allowed (`quickbooks.payment.void`). The payment stays in QuickBooks with `total_amount` `0.00`; the result `status` is `voided`. | Allowed, as a delete (`xero.payment.delete`). Xero has no void: the payment is set `DELETED` and the result `status` is `deleted`. |
| `accounting.payment.delete` | Allowed (`quickbooks.payment.delete`). The result `status` is `deleted`. | Allowed (`xero.payment.delete`). The result `status` is `deleted`. |
| `accounting.payment.update` | Allowed (`quickbooks.payment.update`). | Refused: `422 accounting.capability_unsupported`. Xero has no payment update: delete the payment, then create a new one under a new `erp_id`. |
| `accounting.invoice.delete` | Allowed (`quickbooks.invoice.delete`). The result `status` is `deleted`. | Refused: `422 accounting.capability_unsupported`. Xero deletes only draft invoices: void the invoice instead (`accounting.invoice.void`). |

"Allowed" means the runtime translates the operation to that native write.
The provider can still refuse a particular document. Such a refusal writes
nothing, and the job's `error.code` is one of these:

| Case | QuickBooks | Xero | Do |
| --- | --- | --- | --- |
| The payment is in a bank deposit | `409 accounting.unsupported_change` (QuickBooks fault 6540, "Deposited Transaction cannot be changed") | Not applicable | Remove the payment from the deposit in QuickBooks first, then send a new reversal id with a new key. |
| The payment is reconciled | Not applicable | `409 accounting.unsupported_change` | Unreconcile it in Xero first, then send a new reversal id with a new key. |
| The payment is part of a batch payment | Not applicable | `409 accounting.unsupported_change` ("Payments within a batch cannot be deleted") | Remove it from the batch in Xero first, then send a new reversal id with a new key. |
| The document is dated on or before the closing date | `409 accounting.period_closed` (also QuickBooks fault 6200, "Account Period Closed") | `409 accounting.period_closed` (the lock date) | Reopen the period in the provider, then send a new reversal id with a new key. |
| QuickBooks still refuses an updated amount against the payment's charges | `409 accounting.unsupported_change` (QuickBooks fault 6000, "can't be less than the selected charges") | Not applicable (no update) | Nothing changed. Refresh the payment in QuickBooks and review it with a person before sending a new `change_id`. A lowered amount normally lowers the invoice application with it, so this is not expected. |
| A refund written through this API names the payment | `409 accounting.unsupported_change` | `409 accounting.unsupported_change` | The payment cannot be voided, deleted or updated. Keep it. |

The date checked is the payment's own date, or the invoice's date for an
invoice delete. A payment update that changes `date` checks both the current
and the new date.

Rules that hold on both providers:

- **An `erp_id` is never reused after a delete.** A create under the
  `erp_id` of a deleted invoice or payment is
  `409 accounting.document_exists` (for a QuickBooks invoice, also while its
  delete is in flight). Create the new document under a new `erp_id`.
- **A payment named by a runtime refund cannot be reversed.** A void, delete
  or update of a payment that a refund written through this API returns is
  `409 accounting.unsupported_change`. Credit memos do not count: they belong
  to the invoice, not to the payment.
- **One reversal at a time.** While a void, delete or update of a payment is
  in flight, another one of the same payment is
  `409 accounting.operation_in_progress`.
- **A second reversal of a reversed payment.** Repeating the same kind (a
  void of a voided payment, a delete of a deleted one) completes with
  `voided` or `deleted` and writes nothing: on QuickBooks when the runtime has
  recorded that state, on Xero whenever Xero shows the payment deleted (on
  Xero a void and a delete are the same delete). On QuickBooks a delete of a
  voided payment is `409 accounting.unsupported_change`. A void of a deleted
  payment, or a delete of a payment QuickBooks no longer has whose delete the
  runtime has not recorded, is `409 accounting.revision_conflict`: refresh the
  payment.
- **QuickBooks leaves the payment unapplied.** When QuickBooks voids or deletes
  an invoice that has a payment, the payment stays as customer credit with no
  linked invoice. Its new state arrives as an
  `accounting.document.status_changed` event, and it can still be voided or
  deleted. Xero refuses to void such an invoice
  (`409 accounting.invoice_has_payment`): delete the payment first.
- **A reversal made in the provider is recorded too.** A payment voided or
  deleted in the provider's own screens is recorded and sent as an
  `accounting.document.status_changed` event.

### Deleting an invoice

`accounting.invoice.delete` deletes an invoice written through this API.
QuickBooks only; Xero deletes only draft invoices and answers
`422 accounting.capability_unsupported` (void the invoice instead). It ships
disabled and is available for an app only once qualified and enabled (see
[Reversing payments and invoices](#reversing-payments-and-invoices)).

- `delete_id` is your stable id for this delete; retries reuse it. The
  `invoice` before-state is the same as a void's.
- An invoice you voided through this API cannot be deleted, and an invoice
  sent with a total of `0.00` can be neither voided nor deleted:
  `409 accounting.unsupported_change`.
- A payment applied to the invoice stays in QuickBooks, unapplied, as
  customer credit. Its new state is sent as an
  `accounting.document.status_changed` event, and it can still be voided or
  deleted. An invoice with a refund or credit memo written through this API,
  an invoice dated on or before the closing date, and a stale
  `expected_revision` are refused (`409`). A void and a delete of the same
  invoice exclude each other: while one is in flight the other is
  `409 accounting.operation_in_progress`, and after one succeeded it is
  `409 accounting.unsupported_change`.
- A delete or void QuickBooks refuses (a closed period, a stale revision)
  writes nothing, and its `delete_id` or `void_id` is finished: a retry of
  that id is `accounting.provider_refused`, naming the original refusal in
  `provider_detail`. Fix the cause, then send a new business event with a new
  `delete_id` (or `void_id`) and a new key; the refused one no longer blocks
  the invoice.
- The result is the invoice with `status` `deleted`; its `revision` is the
  last one you sent. The runtime counts the delete done only when QuickBooks
  answers with the deleted invoice, or its change log shows it deleted; an
  invoice that merely cannot be found is never taken as deleted.
- A deleted invoice's `erp_id` is never reused: a create under it is
  `409 accounting.document_exists`, whether or not you polled the original
  create job, and while the delete is still in flight. Create the new invoice
  under a new `erp_id`.

### Voiding or deleting a payment

`accounting.payment.void` and `accounting.payment.delete` reverse a payment
written through this API (its `erp_id` is the payment's). On QuickBooks they
are a void and a delete. Xero has no void, so on Xero both delete the payment
(see [Xero](#xero) below). Both ship disabled and are available for an app
only once qualified and enabled for each provider (see
[Reversing payments and invoices](#reversing-payments-and-invoices)).

- `void_id` / `delete_id` is your stable id for this reversal; retries reuse
  it. `payment.expected_revision` is the payment's last `revision`.
- The payment must be applied to one invoice or to none. A payment over
  several invoices, a credit application, and a payment with a refund written
  through this API are `409 accounting.unsupported_change`; a payment dated on
  or before the closing date is `409 accounting.period_closed`. A second void
  or delete of the same payment is refused while the first is in flight
  (`409 accounting.operation_in_progress`). After one succeeded, the same kind
  again completes with no write, and on QuickBooks a delete of a voided
  payment is `409 accounting.unsupported_change` (see
  [Reversing payments and invoices](#reversing-payments-and-invoices)).
- The provider can refuse it too: a QuickBooks payment in a bank deposit
  (fault 6540) and a Xero payment that is reconciled or part of a batch
  payment are `409 accounting.unsupported_change`. Remove it from the deposit,
  unreconcile it, or remove it from the batch in the provider first, then send
  a new `void_id` or `delete_id` with a new key.
- A deleted payment's `erp_id` is never reused: a create under it is
  `409 accounting.document_exists`.
- The result is the payment with `status` `voided` (its `total_amount` is
  `0.00`) or `deleted`, and the payment's new `revision`. A deleted Xero
  payment has no revision: its `revision` is the literal `deleted`.
- A void or delete done in the provider itself is recorded too, and sent as an
  `accounting.document.status_changed` event.

### Updating a payment

`accounting.payment.update` changes a payment written through this API.
QuickBooks only; Xero has no payment update and answers
`422 accounting.capability_unsupported` (delete the payment and create a new
one under a new `erp_id`). It ships disabled and is available for an app
only once qualified and enabled (see
[Reversing payments and invoices](#reversing-payments-and-invoices)).

- `change_id` is your stable id for this change; retries reuse it.
  `payment.expected_revision` is the payment's last `revision`. Send at least
  one of `amount`, `date`, `payment_method`, `deposit_account` and
  `reference`; anything you leave out stays as it is.
- A new `amount` is applied to the payment's invoice up to that invoice's
  open balance plus what this payment already applies, and the rest stays
  unapplied as customer credit. There is no cap. Lowering the amount lowers
  the invoice application with it in the same write. A payment applied to no
  invoice changes only its total. An update never moves a payment to another
  invoice.
- If QuickBooks still refuses the amount against the payment's charges
  (fault 6000), the job fails with `accounting.unsupported_change` and nothing
  changes.
- When `date` changes, both the current and the new date must be after the
  closing date.
- The same targets are refused as for a void (`409`): several invoices, a
  credit application, a refund written through this API, a payment voided or
  deleted, or another void, delete or update of it still in flight. Changing
  the amount of a payment that has several lines is refused too.
- The result is the payment with its new `revision`, `total_amount` and
  `unapplied_amount`, and its invoice's `balance` and `revision`. The
  invoice's new balance is also sent as an `accounting.document.status_changed`
  event.

### Payment method and deposit account

`payment.payment_method` and `payment.deposit_account` on
`accounting.payment.create`, and `refund.payment_method` on
`accounting.refund.create`, may be left out. `refund.refund_account` is
always required.

- **QuickBooks.** A ref you leave out is not sent, and QuickBooks applies its
  own default. A payment then has no payment method, and without
  `deposit_account` QuickBooks deposits it to its default account, normally
  Undeposited Funds. Money in Undeposited Funds needs a later Bank Deposit in
  QuickBooks before it reaches a bank account; the runtime does not make that
  deposit. The payment is verified with no payment method and with a deposit
  account present, and its result carries the account QuickBooks chose as
  `deposit_account_ref_observed`. A refund without `payment_method` has none.
- Leaving a ref out is a separate case that is enabled for each app on its
  own. Until it is, a new job fails with `accounting.invalid_input` on its
  first attempt, and its error message names the ref to send (for example
  `payment.deposit_account`). Nothing is sent to QuickBooks or kept for that
  payment or refund. Send it again with the named ref and a new idempotency
  key. A payment or refund that sends every ref is not affected. A payment
  across several invoices needs that case too: while it is not enabled for
  the app, the job fails with `accounting.capability_unsupported` instead;
  once it is, only the left-out ref is refused, as above. Sending the named ref clears this refusal, but the job can still be
  refused for another expanded case, for example a refund with mixed funding,
  which is decided only after the runtime reads the payment from QuickBooks.
- The case is checked once, before the first attempt. A job that was admitted
  keeps that admission: if the case is withdrawn later, its retries and
  recovery still send the same request with the same request id, so a write
  that may already exist in QuickBooks is finished, not abandoned.
- **Xero.** `payment_method` is ignored. A payment without `deposit_account`
  is refused with `400 accounting.invalid_input`.

## Capabilities

`GET /v1/accounting/connections/{connection_id}/capabilities?tenant_id=…`
(`Accounting::capabilities`, `Accounting::supports($caps, $name)`) answers for
this tenant's connection right now, in provider-neutral names. Show or hide an
action from it; never branch on `provider_key`.

```json
{ "connection_id": "c1", "provider_key": "xero", "provider_account_id": "…",
  "operations": [
    { "operation": "accounting.payment.update", "available": false,
      "reason": "provider_unsupported", "alternative": "accounting.payment.delete",
      "detail": "Xero has no payment update: …", "performed_as": null, "side_effects": [] },
    { "operation": "accounting.payment.void", "available": true, "reason": null,
      "alternative": null, "detail": null,
      "performed_as": "accounting.payment.delete", "side_effects": [] } ],
  "features": [
    { "feature": "invoice.reference", "supported": true, "reason": null,
      "alternative": null, "detail": null } ] }
```

- `operations` lists every neutral operation. `available` is whether it passes
  admission now: the provider supports it, it is enabled for every tenant, the
  tenant has not killed or disarmed it, the kill switch is off, and the
  connection's settings sync its record type.
- `features` are behaviours: `invoice.reference`, `invoice.update_lines` (add,
  remove or re-item lines), `invoice.update_amounts_when_paid`,
  `invoice.lower_below_paid`, `invoice.lower_below_paid_multi_payment`,
  `payment.multi_invoice`,
  `payment.deposit_account_optional`, `payment.payment_method_optional`,
  `refund.payment_method_optional`, `credit_memo.standalone` (a credit memo
  with no `original_invoice`), `credit_memo.auto_apply_credit` (the
  connection reports credit the provider applied by itself),
  `tax.rounding_per_rate` (`expected_totals.tax_rounding` `per_rate` on
  invoice, credit memo and refund creates; QuickBooks, once qualified for
  your app), `tax.rounding_remainder` (`tax_rounding` `remainder` on a refund
  or credit memo of an invoice; QuickBooks, once qualified for your app). New
  ones may be added. On QuickBooks,
  `invoice.lower_below_paid` (one payment) and
  `invoice.lower_below_paid_multi_payment` (two or more) are each supported
  once that case is qualified for your app (see [Updating a paid invoice](#updating-a-paid-invoice)).
- `reason` when not available: `provider_unsupported` (the provider has no
  such thing; use `alternative` when set), `not_offered_yet`,
  `not_enabled_for_app`, `disabled` (off for every tenant),
  `disabled_for_tenant`, `disabled_for_connection` (the connection's settings
  turn the record type off, or a per-connection case is not granted),
  `misconfigured` (ask support; retrying does not help), `reconnect_required`
  (the connection was consented before the operation needed a scope it now
  needs; `detail` names it; reconnect, then read again), `read_only` (the
  connection was connected with `access: "read"`; reconnect it with
  `access: "full"` to write), `unavailable` (could not be read; read again
  later). Treat an unknown reason as not available.
- `performed_as`: the operation the provider actually performs, when it
  differs. Xero has no payment void, so `accounting.payment.void` deletes the
  payment and the result `status` is `deleted`. No other operation is emulated.
- `side_effects`: what the operation can do to other documents.
  `applied_payments_left_unapplied` (QuickBooks invoice void or delete: an
  applied payment stays, unapplied), `excess_left_unapplied` (QuickBooks
  payment update, and an invoice update below the amount paid), `credit_note_created` (Xero refund: a credit note plus a
  cash refund).

It is advisory. Every write still runs its own checks (sync start date, closed
period, mappings, revisions, tax, company currency). Read it again after a
connect or reconnect, and when a write is refused with
`accounting.operation_disabled` or `accounting.capability_unsupported`.

Those two refusals carry `reason` (same values) and, when the provider has a
replacement, `alternative`, as problem extensions on the synchronous `422`/`403`
and as `error.reason` on a failed operation's status.

## Getting the result

Poll `GET /v1/accounting/operations/{job_id}?tenant_id=…` (`Accounting::status`),
or listen for the `sync_job.completed` / `sync_job.dead_lettered` webhooks (same
`job_id`) and then read the status. A completed status has `result`:

```json
{ "provider_key": "quickbooks", "document_type": "invoice", "erp_id": "INV-1001",
  "provider_id": "101", "revision": "0", "provider_account_id": "1234567890",
  "currency": "CAD", "net_amount": "100.00", "total_tax": "13.00", "total_amount": "113.00",
  "tax_lines": [{ "tax_code": "HST", "component": "HST ON", "rate_percent": "13",
    "taxable_amount": "100.00", "tax_amount": "13.00" }],
  "lines": [{ "erp_line_id": "L1", "provider_line_id": "1" }], "provider_verified": true }
```

A completed `result` also has `side_effects`: the effects the verified write
had on other documents (`type`, `document_type`, `erp_id`, `provider_id`,
`amount`), or `[]`. Today: `excess_left_unapplied` on a payment update that
leaves part of the payment as customer credit, and `credit_note_created` on a
Xero refund (the credit note is `provider_id`). Effects a result cannot measure
are listed per operation in [Capabilities](#capabilities).

A failed or dead-lettered status has `error`: `code` (the neutral code to
branch on), `provider_detail` (the native code) and `message` (a readable
reason, when the runtime has one it can share; for a provider refusal, what
the provider said, e.g. QuickBooks' Fault message, detail and error number).
`message` is for logs and your user; it may be absent, and you never branch
on it.

Missed a webhook? `GET /v1/sync-jobs?tenant_id=…&completed_since=<epoch ms>`
lists every job that finished at or after that time, with its `status` and
`last_error_code`, newest first (page with `cursor`). Next time, pass the
largest `completed_at` you saw minus at least 5 minutes, and skip job ids you
already handled (jobs can become visible slightly out of order). Then read
each job's status as above.

Store `revision`; the next write to that document sends it back. A payment or
credit application also returns the invoice's new `balance`.

Invoice create and update results also carry `tax_lines`: the tax the
provider stored, one entry per tax component of each ERP tax code, in the
same shape as `expected_totals.tax_lines`. Store `net_amount`, `total_tax`,
`total_amount` and `tax_lines` with `revision`, and send them back unchanged
as the next update's `before.totals` (or a void's, refund's or credit memo's
`before_totals`). Each entry names your ERP tax code and the provider's
component (QuickBooks: the tax rate's name; Xero: the tax rate component's
name). Xero stores tax per line, not per component, so for Xero each tax
code's stored tax is split across its components by their rates (largest
remainder); the parts always add up to Xero's stored tax. `tax_lines` is
left out when a provider rate is no longer mapped to an ERP tax code. The
field is additive: results stored before it existed do not have it.

An invoice update result also carries `due_date` (YYYY-MM-DD): the due date
the provider stored, from the verified read-back, so you can confirm what was
saved. It is absent on results stored before it was added.

An invoice create or update whose request carried `reference` also has
`reference` in its result: the reference the provider stored, from the
verified read-back (`""` when an update cleared it).

### Invoice reference

`invoice.reference` is optional text printed on the invoice, such as the
ERP's invoice title, at most 255 characters.

- The runtime cleans it before anything else: line breaks and tabs become one
  space, other control characters (U+0000-U+001F) are removed, and leading and trailing spaces
  are trimmed. The cleaned value is what is sent, checked on read-back and
  returned in the result. A title with a trailing space or a line break is
  accepted, not refused.
- **Create:** leave it out, or send `""` (or only spaces), for no reference.
- **Update:** leave it out to keep the provider's current reference; send `""`
  (or only spaces) to clear it.
- **Xero:** the invoice's `Reference`. **QuickBooks:** the invoice's
  `CustomerMemo` (the message displayed on the invoice).
- The reference is checked on the provider read-back like every other field.
  A mismatch is the same uncertain outcome as any other mismatch.
- It is gated per provider by the capability rows `xero.invoice.reference`
  and `quickbooks.invoice.reference`, which ship disabled. While the row is
  disabled, a request that carries `reference` is refused `403
  accounting.operation_disabled` (with `provider_detail`), and nothing is
  frozen or sent. Send the request without `reference` to write the invoice.
  A request without `reference` behaves exactly as before.

### Updating a paid invoice

- **QuickBooks:** an invoice with payments can be updated when every
  invoice-level link is a Payment and the new total is at least the amount
  paid (total minus balance). The payments stay applied and the result's
  `balance` is the new total minus the amount paid; when that balance is
  `0.00` the result has no `status` (refresh the document to read it). A link
  to anything other than a Payment (a deposit, an estimate, ...) is
  `409 accounting.unsupported_change`. All other update rules are unchanged.
  - A payment written through this API blocks updates of its invoice only
    while it is in flight or its outcome is uncertain. Once the payment is
    completed, or has failed, the invoice can be updated under the rule
    above. A payment that failed does not block other invoices either.
  - A credit memo applied in QuickBooks (in QuickBooks itself or through its
    API) is applied through a Payment, so the invoice shows it as a Payment
    link. QuickBooks lets such an invoice be edited, so the update is allowed
    and the applied credit counts as paid. A credit memo or refund written
    through this API still blocks updates of its invoice.
- **QuickBooks, new total below the amount paid:** allowed for an invoice
  with one payment (`invoice.lower_below_paid`) or with two or more
  (`invoice.lower_below_paid_multi_payment`), once that case is qualified for
  your app (otherwise `409 accounting.unsupported_change`). The payments stay
  applied only up to the new total, so the result's `balance` is `0.00`. The
  excess stays on the payments as unapplied credit for the customer.
  QuickBooks may apply that credit automatically to the same customer's other
  open invoices; the runtime never moves or refunds it.
  - With several payments, QuickBooks decides which payment gives up how
    much (in tests: the latest-dated payment first, and on the same date the
    one it recorded last). A payment cut to `0.00` is removed from the
    invoice. The runtime checks the outcome, not the order: the amounts the
    payments apply add up to the new total and none applies more than before.
  - The result's `payments` lists each payment that was applied before the
    update: `provider_id`, `kind` (`prepayment` or `payment` when written
    through this API, else `unknown`), `erp_id`, `applied_before`,
    `applied_amount` and `unlinked`. `side_effects` has one
    `excess_left_unapplied` per payment that was cut, with the amount.
  - A prepayment's entry also has `application_ids`: the applications this
    API holds applied to the invoice. When the prepayment is `unlinked`,
    send `accounting.prepayment.unapply` for each of them so your ledger and
    ours close; it writes nothing and its `application.amount` is `0.00`. For
    a prepayment that was only cut, unapply is optional (unapply, then apply
    the amount you keep under a new id). Until then, a new apply of the same
    prepayment to the same invoice may report less `auto_applied_amount`
    than QuickBooks applied by itself, by up to the amount cut.
  - The result stays within its size limit: when `payments` would not fit,
    `application_ids` are left out first, then the whole list.
    `application_ids` are also left out, never cut short, when a prepayment
    has more than 1,000 applications to the invoice. Your own
    records of applications to the invoice then tell you what to unapply.
  - Such an update waits while a change to one of its payments is in
    progress (a prepayment apply, unapply, refund or void, or a payment void,
    delete or update): `accounting.operation_in_progress`. The job retries by
    itself for a while; if it still fails, resend it later with a new
    `change_id` and key. When that other change needs our support team first,
    the job fails at once with the same code. In the other direction, while
    such an update of the invoice is in progress, an apply or unapply of a
    prepayment to the invoice, and a void, delete or update of one of its
    payments or a refund or void of one of its prepayments, waits the same
    way.
- **Xero:** Xero locks amounts on a paid, part-paid or credited invoice. Such
  an invoice takes only a `due_date` change and line `description` changes:
  send the same lines, quantities, prices, tax codes and `expected_totals` as
  the invoice already has. The runtime sends every line back with the values
  Xero holds (and its tracking) and only the new descriptions, then checks
  that Xero kept the descriptions and due date. This works whether the payment
  or credit was written through this API or entered in Xero. While one written
  through this API is not finished or not confirmed (or a delete of such a
  payment), the change ends `accounting.revision_conflict` and nothing is
  sent: wait for that job, then send the change under a new `change_id`. In
  the other direction, a delete of such a payment waits while the change is in
  progress (`accounting.operation_in_progress`). Any
  change to a quantity, unit price, amount, tax code or total is
  `409 accounting.unsupported_change`; remove the payment first to change them.
- **QuickBooks** voids an invoice with a payment applied: the payment stays,
  unapplied, as customer credit, its new state is sent as an
  `accounting.document.status_changed` event, and it can still be voided or
  deleted. An invoice with a refund or credit memo written through this API
  is refused (`409`).
- **Xero** voids only invoices with nothing applied. A void of an invoice
  with a payment or credit applied is refused with
  `409 accounting.invoice_has_payment` on the submit, before the revision
  check, so a stale `expected_revision` does not hide it. Nothing is sent.
  Remove the payment in Xero first and resend the void with a new key, or
  credit the invoice instead.

### Adding and removing invoice lines

On Xero, an unpaid AUTHORISED invoice can have lines added, removed or
re-itemed (a different `item_code` or tax code) through the same
`accounting.invoice.update`. Send the full new line list: keep the
`erp_line_id` of every line you keep, give each new line a new `erp_line_id`,
and leave out the lines to remove. A new or re-itemed line needs an active
item mapping with a sales account. The update runs as its own operation,
`xero.invoice.update_lines`, which **ships disabled**: until it is enabled the
request is refused with `403 accounting.operation_disabled` (an update that
keeps the same lines is not affected).

- A paid, part-paid or credited invoice is `409 accounting.unsupported_change`
  (Xero locks its lines).
- The result carries `lines`: every current line with its `erp_line_id` and
  new `provider_line_id`. The runtime records that map, so later updates,
  refunds and credit memos name the current lines.
- If the invoice's lines changed in Xero since the runtime last recorded them,
  the update is `409 accounting.document_unlinked` (nothing is sent); fix the
  invoice in Xero to match, or ask support to reconcile it.
- If Xero changed the lines between your read and the write, the job ends
  `xero.revision_conflict`; refresh and resend with a new key.

On QuickBooks the same request works on an unpaid invoice (no payment or
other transaction linked, and the balance equals the total). It runs as
`quickbooks.invoice.update_lines`, which also **ships disabled** (`403
accounting.operation_disabled` until enabled). The runtime recomputes the
invoice's tax lines from the QuickBooks tax codes of the new line set and
refuses the write if they differ from your `after.totals`.

- An invoice with a payment or other link is `409
  accounting.unsupported_change`. If one is added after admission, the job
  ends `quickbooks.invoice_lines_update_not_unpaid`; nothing is sent.
- If the invoice's lines changed in QuickBooks since your read, the job ends
  `quickbooks.invoice_update_source_mismatch` or
  `quickbooks.invoice_update_stale_revision`; refresh and resend with a new
  key.
- The result carries `lines` with the new `provider_line_id`s, and the
  runtime re-records the line map, as for Xero.

On QuickBooks, a change to quantity, unit price or amount that keeps the same
lines also runs as `quickbooks.invoice.update_lines` when the invoice is
unpaid and has more than one line, more than one tax code, or a non-taxable
line. The result shape is the same as any update, plus `lines`. A paid or
part-paid invoice keeps its payments and runs as `quickbooks.invoice.update_sparse`
under the [paid invoice rules](#updating-a-paid-invoice); this works for several
lines, mixed tax codes and non-taxable lines too, with no per-company step
for ERP apps.
An unpaid invoice that the runtime cannot read from QuickBooks at submit also
runs as `update_sparse`.

Other reads:

- `GET …/documents/{invoice|payment|prepayment}/{erp_id}?tenant_id=…` re-reads the
  provider: current `revision`, `status`, `total_amount`, `balance` (for a
  prepayment, the credit not yet applied; `0.00` once an invoice or prepayment
  is `voided`). For an
  invoice it also returns `net_amount`, `total_tax` and `tax_lines` from that
  read (`tax_lines` is `null` when a rate on the invoice is not mapped to an
  ERP tax code), so you can backfill `before.totals` for invoices created
  before results carried `tax_lines`. For Xero this read makes one more Xero
  call (the tax rates). Whenever `tax_lines` is left out of a result or is
  `null` on a read, the runtime records why (`accounting.tax_lines.omitted`).
  A QuickBooks document that QuickBooks no longer has is
  `410 accounting.document_deleted`, whoever deleted it. In Xero a voided
  invoice or a deleted payment can still be read and answers its `status`.
- `GET …/documents/invoice/{erp_id}/online-link?tenant_id=…` returns the
  customer's online view-and-pay link of an invoice the runtime wrote
  (`provider_key`, `erp_id`, `provider_id`, `url`): QuickBooks `InvoiceLink`,
  Xero `OnlineInvoiceUrl`. `url` is `null` when the provider has none for the
  invoice now, for example QuickBooks online payments are off or the invoice
  has no customer email, or a Xero invoice is not yet approved. It is a
  fresh provider read (one call) each time, so read it again before you send
  it rather than storing it. PHP SDK: `onlineLink()`.
- `GET …/documents/{invoice|credit_memo}/{erp_id}/pdf?tenant_id=…` returns the
  PDF the provider renders now (`application/pdf`; QuickBooks invoice or
  credit memo, Xero invoice or credit note) for a document the runtime wrote.
  The response header `X-IR-Provider-Id` names the provider document. At most
  4 MiB; a larger PDF is `503 accounting.provider_unavailable`. A document
  deleted in the provider is `410 accounting.document_deleted` here and on the
  online-link read. One provider
  call each time; the runtime does not keep the file. PHP SDK: `pdf()`.
- `accounting.document.status_changed` webhook (opt in by listing it in the
  endpoint's `event_types`): `data.document` has the same shape, for documents
  the runtime wrote. The Laravel package (1.3.0 and later) verifies it and
  fires `AccountingDocumentStatusChanged`; the PHP SDK's `WebhookVerifier`
  returns it with `document`, `connectionId()` and `sequence()`. Older SDK
  receivers refuse it, so upgrade before subscribing. Treat the event as a
  signal: re-read the document and store that read, one read per document at
  a time (for example under a lock) so a slower read cannot overwrite a newer
  one. Do not store `data.document` itself: deliveries repeat and arrive out
  of order, and `data.sequence` orders events only among themselves, not
  against a write's own result. The exception is `status` `deleted`: the
  document cannot be read back, the deletion is verified and final, so store
  it as is.

## Invoices created through quickbooks()

`PUT …/documents/invoice/{erp_id}/link` records the ERP line ids of an invoice
the runtime created through the native API, so update, refund and credit memo
can name its lines. Send every line, either with the `provider_line_id` from the
old result or exactly as it was created. After a Xero lines change, send the
current lines, each with its `provider_line_id`. Invoices created outside the runtime
are `accounting.document_unlinked`. See
[accounting-migration.md](accounting-migration.md#moving-from-quickbooks-to-accounting).

## Xero

Xero is the second provider behind this API. The ERP sends the same requests
and reads the same results; only the limits below differ. Each Xero write is
switched on separately; one that is off is refused with
`403 accounting.operation_disabled`. [Capabilities](#capabilities) shows which
are on for a connection. `GET /v1/accounting/providers` lists
Xero (with `enabled: false` until the app has a Xero provider configuration),
its capabilities, mapping kinds and per-operation limits (call costs
included).

### Connect

- A new self-serve app gets a Xero provider configuration automatically
  once Xero is in that environment's provider catalog. An app created before
  that, or by an operator in the console, gets it from an operator. Without it, a Xero connect is refused
  `403 authz.provider_not_enabled`.
- Start a Xero connection with the same signed
  `POST /v1/connections/connect-session` request as QuickBooks, with
  `provider_key: "xero"`. It returns an `authorize_url` for Xero's consent
  screen; the callback, reconnect and disconnect are the same flows. With the
  PHP SDK (1.4.0 or later), pass the provider as the fourth argument:
  `connections()->start($tenantId, $returnUrl, $state, 'xero')`. Earlier
  versions always send `quickbooks`; send the request yourself for Xero there.
- Xero uses a fixed scope set: `openid profile email offline_access
  accounting.invoices accounting.payments accounting.banktransactions
  accounting.contacts accounting.settings` (Xero's granular scopes).
  `accounting.banktransactions` was added for prepayments; a connection
  consented before that keeps working for everything else and is refused
  only for `accounting.prepayment.create` until it reconnects (see
  [Retainers and wallets](#retainers-and-wallets)). Send no `scopes`
  (recommended), or exactly that set; any other set is refused `400
  connect.scopes_not_permitted` and no session is created.
- A read-only connect (`access: "read"`, see
  [Read-only connections](https://api.integrationengine.ca/console/developer-docs/index.html#read-only-connections)) asks Xero for the
  read set instead: `openid profile email offline_access
  accounting.contacts.read accounting.invoices.read accounting.payments.read
  accounting.settings.read`. Send no `scopes`, or exactly that set. A
  reconnect without `access` keeps the connection's mode and its scope set.
- `503 connect.provider_not_configured` means the runtime is not configured
  for Xero in this environment. Do not retry automatically; contact the
  runtime operator.
- The customer picks one Xero organisation on Xero's consent screen. The
  connection's `provider_account_id` is that organisation's Xero tenant id.
  A reconnect accepts only the connection's own organisation.
- The callback refuses the organisation and stores nothing when the consent
  selected several organisations (`reason=multiple_orgs_selected`), when a new
  connect added no organisation that is not already connected, or when the
  organisation's Xero connection is already in use by another live connection
  of this integration (both `reason=organisation_already_connected`), or when
  the organisation's base currency is not CAD (`reason=unsupported_currency`).
  A read-only connect accepts any base currency: the CAD check protects
  writes, and a read-only connection refuses every write. Reconnecting such an
  organisation with `access: "full"` runs the CAD check again; a non-CAD
  organisation is refused and the read-only connection stays as it was.
  A reconnect of a full-access connection with `access: "read"` is refused
  (`reason=access_change_blocked`) while that connection still has writes in
  progress or waiting; the connection keeps its full access. Retry once they
  finish.
  The browser comes back to your `return_url` with `status=failed`, that
  `reason`, and your `state` when you sent one, so you can match the return to
  the connect that started it.
- For `organisation_already_connected`, tell the customer: "This organisation
  is already connected through this integration. If it should be free,
  disconnect it from the other system first. Do not remove the app in Xero
  unless you know no other system uses it."
- When the customer starts connecting one accounting provider and then starts
  another, the newest choice wins: the older sign-in, if they never came back
  from it, ends with `reason=session_replaced`. If they finish the older one
  anyway, tell the customer: "You started connecting {the other provider} after
  this. Finish that one, or start again."

### Disconnect

`POST /v1/connections/{id}/disconnect` (`connections()->disconnect()` in the PHP
SDK 1.7.0+) accepts `provider_key: "xero"` with the connection's Xero tenant id
as `provider_account_id`. The runtime never
revokes a Xero token (one revoke would end every grant of that Xero user,
across organisations). It removes only this organisation's Xero connection.

- `204` is complete. The connection is `disconnected` either way.
- `204` with `X-IR-Provider-Cleanup: customer_action_required` means the
  Xero grant was already dead, so the runtime disconnected locally only and
  the organisation may still list the app. The Xero user who connected it
  can review it at https://apps.xero.com/connected; ask them to remove the
  app there only if no other system uses it.
- A plain `204` can also mean another live connection of this integration
  shares the same Xero connection (several connections may share one
  organisation, never one Xero connection); the runtime then leaves it in
  place on purpose, also when this connection's own grant was dead.
- Status events still undelivered when the connection becomes
  `disconnected` are not delivered: status delivery requires a connected
  connection, so pending events are retired and a queued delivery is dropped
  as stale. Changes made in Xero after the last status event are not seen
  either. Re-read the documents you care about (`GET /v1/accounting/...`)
  before you disconnect.
- `409 connection.recovery_pending` means writes to this connection are
  still running or in doubt. The body counts them (`invoice_writes`,
  `adjustment_writes`, `master_commands`); nothing was changed. Wait until your
  own jobs on the connection have ended, then retry with the same idempotency
  key. If it is still refused, an operator must settle the writes first.
- `503 oauth.disconnect_retryable` means retry with the same idempotency key
  and fresh HMAC values.

### Operations

The operations below translate to a native Xero write. `accounting.payment.update` is not supported (Xero has no
payment update) and answers `422 accounting.capability_unsupported`.
`accounting.invoice.delete` is not supported either (Xero deletes only draft
invoices; void the invoice instead) and answers the same.

- `accounting.customer.upsert` → `xero.contact.upsert` (a Xero Contact). The
  billing address is the contact's POBOX address and the shipping address its
  STREET address; the phone is its DEFAULT phone. `company_name` is not sent
  (the contact name is the company).
- `accounting.item.upsert` → `xero.item.upsert` (a Xero Item). `service` and
  `non_inventory` are both an untracked Xero item; `sku` is not sent.
- `accounting.invoice.create`, `.update`, `.void` → `xero.invoice.create`,
  `xero.invoice.update`, `xero.invoice.void` (ACCREC invoices, created
  AUTHORISED)
- `accounting.payment.create` → `xero.payment.create`
- `accounting.payment.void` and `accounting.payment.delete` →
  `xero.payment.delete` (Xero has no void; both set the payment `DELETED`).
  The `void_id` or `delete_id` is the request id, and on Xero they share one
  idempotency namespace: a void and a delete with the same id are one
  request, so never reuse a `void_id` as a `delete_id` (or the reverse) for
  a different reversal. A payment Xero already shows deleted answers
  `deleted` without a write. Xero refuses a reconciled payment and a payment
  in a batch payment: both are `409 accounting.unsupported_change`; unreconcile
  it, or remove it from the batch, in Xero first. The lock date is checked
  against the payment's own date. A delete whose outcome is uncertain is never
  re-sent; only a read showing the payment deleted completes it.
- `accounting.credit_memo.create` → `xero.credit_note.create`, or
  `xero.credit_note.create_standalone` without `original_invoice` (see
  [Standalone credit memos](#standalone-credit-memos))
- `accounting.credit_memo.apply` → `xero.credit_note.allocate`
- `accounting.refund.create` → `xero.refund.create`
- `accounting.prepayment.create` → `xero.prepayment.create` (an overpayment;
  see [Retainers and wallets](#retainers-and-wallets))
- `accounting.prepayment.apply` → `xero.prepayment.allocate`
- `accounting.prepayment.unapply` → `xero.prepayment.allocation.delete`
- `accounting.prepayment.refund` → `xero.prepayment.refund` (a refund
  payment against the overpayment)

The native Xero invoice, payment, credit note, refund and prepayment
operations are reachable only through this API: `POST /v1/operations/execute`
refuses them.

### Limits

- **CAD home currency only.** A non-CAD organisation is refused at connect.
  The closing date is the later of Xero's `PeriodLockDate` and
  `EndOfYearLockDate`, re-checked just before each invoice, payment, credit
  memo, credit application and refund write.
- **One organisation per connection.**
- **Daily call budget.** Xero allows 1,000 calls a day per organisation on
  the runtime's tier; the runtime counts them per organisation over a rolling
  25 UTC hours, so connections to the same organisation share them. Reads stop
  at 80% of the day, keeping the last 20% for writes. 25% of the day (250
  calls) is held for background status reads (webhook re-reads and the
  3-hourly reconcile), so interactive reads can stop at 55% when the background share
  is unused; reaching the background share only delays status events. A read
  refused by the budget answers `accounting.rate_limited`. Each connection's
  calls are paced under Xero's 60 a minute; that pacing is per connection, not
  per organisation.
- **No automatic re-send.** Until Xero confirms in writing how long it keeps
  an `Idempotency-Key`, the runtime's replay bound for Xero is 0: a write that
  may have reached Xero is never sent again by the runtime. It ends
  `accounting.write_uncertain` and an operator reconciles it.
- **Tax codes.** Every line needs a mapped tax code (a Xero sales tax rate);
  an unmapped one is refused with `accounting.mapping_missing`. Tax rates with
  a compound component are not supported.
- **No payment method.** Xero has no payment method mapping kind;
  `payment_method` is accepted and ignored. A payment must name its
  `deposit_account`: without one it is `400 accounting.invalid_input`.
- **A prepayment needs a bank account.** Xero takes payments into other
  accounts too, so `deposit_account` options list them as `usable`, but it
  refuses a prepayment into one (`accounting.provider_refused`, nothing
  written). Map the prepayment's `deposit_account` to an option with
  `recommended: true`: those are the bank accounts.
- **Tax codes are the ones Xero allows on sales.** Xero can allow a rate with
  "purchases" in its name on sales; it is listed too. Pick by name and rate.
- **Refunds are two writes.** A refund is a credit note for the refunded lines,
  then a cash refund of that credit note's whole total from the mapped
  `refund_account`. The credit note is never allocated to the invoice. When the
  credit note is written and the cash refund is not, the refund ends
  `accounting.refund_incomplete` (see the errors below). Credit memos and
  refunds share Xero's one credit note number space.

### Status events

For Xero connections the runtime sends `accounting.document.status_changed`
(see [Getting the result](#getting-the-result)) for documents the runtime
wrote, with
`document_type` `invoice`, `payment` or `credit_application`. A credit note is
never sent itself; the allocations the runtime made from it are sent as
`credit_application`. An
approved or paid invoice with a zero total has status `zero_value`. A payment
or credit application is `deleted` when Xero reads it as deleted, or when it is
missing from two reads at least 5 minutes apart (a payment also only once its
invoice's own read no longer lists it).

The runtime learns of changes two ways, both read-only:

- Xero webhooks for invoices and credit notes. The runtime re-reads each
  document by id before it sends an event.
- A reconcile every 3 hours per connection that lists invoices, payments and credit
  notes changed since its last run, for changes no webhook reported. Its first
  run looks back to the oldest document the runtime wrote, at most 7 days.

## Errors

Branch on the problem `code`, or on `RuntimeProblemException::decision()` in
the PHP SDK and Laravel package (1.3.1 and later), never on the message.

Every refusal in the table below that has a documented decision also carries
its guidance in the body (`accounting.provider_refused` does not: its action
depends on the provider's reason): `decision` (the same value as
`decision()`), `retryable` (`true` only for `retry_same_request`: resending
the same request later can succeed)
and, for a `fix_setup` refusal, `resend_when`: what has to happen before you
resend the same request unchanged.

| `resend_when` | Codes | Resend when |
| --- | --- | --- |
| `mapping_ready` | `accounting.mapping_missing` | The named mapping is fixed (a person maps it in your ERP, or a bind): the [`accounting.mapping.ready`](webhooks.md#accountingmappingready) webhook, or `status=ready` on [waiting writes](#writes-waiting-on-a-mapping). |
| `document_linked` | `accounting.document_unlinked` | The parent document is linked: its `accounting.document.status_changed` webhook, or its own job completed. |
| `setting_changed` | `accounting.record_type_disabled` | Your ERP turns the record type on with `PUT …/settings`. |
| `connection_changed` | `accounting.no_accounting_connection`, `accounting.multiple_accounting_connections`, `accounting.connection_exists`, `accounting.reconnect_required` | The customer connects, disconnects the extra connection, or reconnects (`connection.*` webhooks). |

A `fix_setup` refusal fails identically until then. Do not resend it on a
timer (see [the outbox pattern](#reliable-delivery-the-outbox-pattern)).
`accounting.mapping_missing` names one missing mapping at a time: after you
map it, the next attempt can name another (for example the invoice's items
after its customer), so map everything the document uses before resending.
In the PHP SDK, `$e->retryable()` and `$e->resendWhen()` read these members
(TypeScript `retryable()` / `resendWhen()`; Python `retryable()` /
`resend_when()`), and fall back to the SDK's own table for an older runtime.

A refusal that repeats an earlier one (the same request body, under any
idempotency key) also carries `repeat_count`: how many times it was refused.
It is still a `409` with the full checks run, so a resend after the mapping
is written is accepted at once; a growing `repeat_count` means something
resends on a timer.

### Writes waiting on a mapping

`GET /v1/accounting/connections/{id}/waiting-writes?tenant_id=…&status=open|ready`
lists the writes refused with `accounting.mapping_missing`, grouped by the
mapping they wait on: `kind`, `erp_code`, `refusal_count`, `waiting_writes`
and up to 25 `writes` (`operation`, `erp_id`, `attempts`, `last_attempt_at`).
`status=open` (the default) lists what to map now; `status=ready` lists
mappings fixed since their last refusal (mapped, mapped to another provider
record, or reactivated): resend those writes once. Newest wait first; follow
`next_cursor` (`limit` 1 to 100, default 50). A write that succeeds, or that is
refused for another reason (other than a temporary `429` or `503`), leaves
the list; a wait with no refusal for 30
days expires.
Only the connection's current company is listed.

Use it when your ERP does not take the
[`accounting.mapping.ready`](webhooks.md#accountingmappingready) webhook, or to
show a person what to map. SDKs: PHP `Accounting::waitingWrites()`,
TypeScript `waitingWrites()`, Python `waiting_writes()`. The Console shows the
same list per customer under **Stuck writes**.

| Code (HTTP) | Meaning | Do | `decision()` |
| --- | --- | --- | --- |
| `accounting.mapping_missing` (409) | An ERP customer, item or code has no usable mapping. `mapping_kind`, `mapping_erp_code` and `mapping_state` say what to map; `mapping_state` `inactive` or `drifted` means the mapped provider record was archived, deleted or is no longer usable for the kind. | Map it, then resend the same request. | `fix_setup` |
| `accounting.record_type_disabled` (409) | The connection's settings exclude this record type. | Turn it on with `PUT …/settings` if it should sync, then resend the same request. | `fix_setup` |
| `accounting.document_unlinked` (409) | The referenced invoice (or the payment a refund returns) has no verified provider document on this connection. | Create it through the runtime, or link one created through `quickbooks()`, then resend. | `fix_setup` |
| `accounting.document_deleted` (410) | The provider no longer has the document this connection wrote (it was deleted there). Returned by the online-link and PDF reads, and for QuickBooks by the document read. | Treat the document as gone in the provider; do not retry. | `do_not_sync` |
| `accounting.no_accounting_connection`, `accounting.multiple_accounting_connections` (409) | The tenant has no, or several, accounting connections. | Connect one, or disconnect the extra one (`connections()->disconnect()` in the PHP SDK 1.7.0+, with its stored `provider_account_id`); passing `connection_id` does not resolve several. | `fix_setup` |
| `accounting.connection_exists` (409, from `POST /v1/connections/connect-session`) | The customer already has an active connection to a different accounting provider; `connection_id` and `provider_key` name it. With `reason` `sign_in_in_progress` (no `connection_id`), a sign-in at that provider started at the same moment or is being completed. | Disconnect it first (`POST /v1/connections/{id}/disconnect`; `connections()->disconnect()` in the PHP SDK 1.7.0+), then connect the new provider. Its documents stay in the old provider. With `reason` `sign_in_in_progress`, send the same request again in a minute; the body's `decision` is then `retry_same_request`. | `fix_setup` |
| `accounting.revision_conflict` (409) | The document changed since your revision or before-state. As a job error with `provider_detail` `quickbooks.operator_confirmed_provider_changed`: a write had no confirmed result and support ended it, because the QuickBooks record has changed and does not hold the write as sent; part of it may be there. | Refresh, reconcile with a person, send as a new business event with a new key (and a new id when support ended the write). Never retry it blindly. | `review_and_resubmit` |
| `accounting.invoice_has_payment` (409) | A Xero void of an invoice that has a payment or credit applied. Xero voids only invoices with nothing applied; nothing was sent. QuickBooks voids and deletes such an invoice and leaves the payment unapplied. | Remove the payment in Xero, then resend the void with a new key; or credit the invoice instead. | `review_and_resubmit` |
| `accounting.amount_exceeded` (409) | A refund over what was paid, a returned or credited line over what remains, or a prepayment `apply` over the invoice's open balance or the prepayment's remaining credit (QuickBooks: refused before anything is sent). | Refresh the invoice (or the prepayment) and reduce the amount; new key (for `apply`, a new application id). | `review_and_resubmit` |
| `accounting.tax_mismatch` (409) | The ERP's tax does not match the mapped tax codes; nothing was written (a difference found after the write is `accounting.write_uncertain`). With `provider_detail` `quickbooks.invoice_tax_override_rate_changed`, a `per_rate` invoice's tax differs from the company's live QuickBooks rates; nothing was sent. On QuickBooks, a document dated before a mapped tax rate's current rate started (a rate with a history, such as Saskatchewan PST) is also refused this way (`provider_detail` `quickbooks.invoice_update_tax_rate_date` on an invoice lines change). | Recompute tax from the mapped codes (or send `tax_rounding` that matches how you rounded); new key. For `quickbooks.invoice_tax_override_rate_changed` and `quickbooks.invoice_update_tax_rate_unusable`, refresh the tax code mapping first (`fix_setup`). For a document dated before the current rate (`quickbooks.invoice_update_tax_rate_date`, or the same refusal at submit), change the date or use a tax code for the earlier rate. | `review_and_resubmit` |
| `accounting.document_exists` (409) | The invoice number already exists in the provider (voided ones count), or a customer name or item code does (archived ones count), or a create names the `erp_id` of an invoice or payment that was deleted (an `erp_id` is never reused), or (Xero, as the job's error) a create with other content names the `erp_id` of an invoice already written; `candidate_provider_id` is that invoice, and to change it send `accounting.invoice.update`; or an `accounting.prepayment.apply` names an application id that was already used, also when it was unapplied since. On QuickBooks a customer's name must also be unused by any vendor or employee (letter case ignored); the title names the record type and id. A Xero refund the operator closed (left as customer credit, or reconciled by linking a cash refund made by hand) also returns this code. Returned by the submit itself or as the job's error; `candidate_provider_id` names it when known (for a name, only a customer or item you could bind). | For a closed Xero refund, record the final disposition against the original `erp_id` and stop retrying: `candidate_provider_id` names the credit note left as customer credit, or the linked cash refund. For a used application id, send a new application id with a new key. Otherwise renumber in the ERP and send with a new key; for a name, rename the record in the ERP, or bind the existing customer or item instead of creating. A Xero credit memo whose number Xero itself refused after the send keeps that answer for its `erp_id`: resend it renumbered under a new `erp_id`. `link` can adopt it only if the runtime created it through `quickbooks()` on this connection; an invoice entered in the provider cannot be linked. | `review_and_resubmit` |
| `accounting.period_closed` (409) | Dated on or before the provider's closing date. A payment reversal checks the payment's own date, an invoice delete the invoice's date, and a payment update that changes `date` both dates; the provider's own closed-period refusal (QuickBooks fault 6200, the Xero lock date) answers this too. | Re-date it, or reopen the period in the provider, then send with a new key (a reversal cannot be re-dated: reopen the period, then send a new reversal id). A Xero refund whose credit note is already written ends `accounting.refund_incomplete` instead: reopen the period, then resume it with its frozen date. | `review_and_resubmit` |
| `accounting.before_sync_start` (409) | A new document created before the connection's `sync_start_date`: judged by `erp_created_at` when sent, else by the document date. `compared` says which (`erp_created_at` or `document_date`). | If it was created on or after that day but dated earlier, resend it with `erp_created_at` (same key is fine). Otherwise keep it in the ERP only, or move `sync_start_date` earlier (settings PUT) after matching the period's existing provider records. | `do_not_sync` |
| `accounting.capability_unsupported` (422) | The provider does not support this operation or currency (QuickBooks: CAD only), or the request needs a QuickBooks expanded case (such as a payment across several invoices, a refund with mixed funding, or an expanded invoice update) that is not qualified for the app. Xero answers it for `accounting.payment.update` (delete the payment, then create a new one under a new `erp_id`) and `accounting.invoice.delete` (void instead). No write was sent. | Read `GET …/capabilities` before offering the action; the refusal's `reason` and `alternative` say why and what to use instead. Do not retry; the request succeeds only after the case is qualified for the app. | `do_not_sync` |
| `accounting.operation_disabled` (403) | A release gate refused the operation. | Check your app's **Operations** section in the developer Console; if it says Off for everyone, contact support. Do not loop. | `ask_operator` |
| `accounting.reconnect_required` (409) | The connection's grant lacks a scope this operation needs: it was consented before the operation needed it (Xero `accounting.prepayment.create` needs `accounting.banktransactions`). `missing_scopes` lists them, space-separated. Nothing was sent. | Ask the customer to reconnect the connection, then resend the same request unchanged. | `fix_setup` |
| `accounting.idempotency_conflict` / `idempotency_key_conflict` (409) | Same key, different request, or the connection now points at another company. | Stop. Resend the original request unchanged; never mint a new key to get past it. After the customer deliberately switched company (disconnect, then connect another one), a write to the new company is a new business event: send it with a new key. | `stop_and_reconcile` |
| `accounting.operation_in_progress` (409) | A customer or item write for this ERP id (a QuickBooks customer or item write that QuickBooks refused with a validation error frees the ERP id, so a corrected resend under a new key is accepted), or (Xero) another update or void, or another credit memo, credit application or refund, of this invoice, or (QuickBooks) a void or delete of this invoice or another adjustment of it, or (QuickBooks, not in production yet: today `accounting.amount_exceeded`) for a void, delete, refund or credit memo, an earlier update of this invoice that is not confirmed or that left QuickBooks with other details than were sent (`message` names its `change_id`; wait until it is settled, which for the second kind support does, then refresh the invoice and send yours under a new id and key), or (Xero) a resume of a refund whose job is still running, or a void, delete or update of this payment (for a refund: of the payment it returns), or (QuickBooks) another apply or unapply of this prepayment, is still pending at the provider (a prepayment change QuickBooks answered in another state waits for operator reconciliation). | Poll it to completion, then resend the same request. | `retry_same_request` |
| `accounting.write_uncertain` (409, job error) | A write may have reached the provider but was not confirmed: for example the provider answered with a server error, or our own service stopped, after the call had started. Or the provider holds a document that differs from what was sent (`provider_detail` ends in `verification_mismatch`): `candidate_provider_id` names the document in QuickBooks, and `message` says what differs. With `provider_detail` `recipe.external_id_map_not_linked`, the provider call ran but the runtime could not record the link to the new record; `message` says so. The runtime never re-sends it. A customer or item ERP id answers `accounting.operation_in_progress` until an operator reconciles it; an invoice stays with its reservation for the operator. With `reason` `company_unknown` (on a submit refusal) or `provider_detail` `reservation.company_unknown` (on a job error), the runtime holds a record of this `erp_id` from before it stored companies, so it cannot tell which company has it; nothing was sent (see [Switching company](accounting-erp-screens.md#switching-company)). | Do not resend, and do not resend the document under a new key. Check the document in the provider and ask the operator to reconcile. | `stop_and_reconcile` |
| `accounting.write_not_applied` (409, job error) | A QuickBooks write had no confirmed result; support then checked QuickBooks and ended it, because QuickBooks never applied it. Nothing of it is in QuickBooks. A resend with the same ERP id answers it again. | Refresh the record and check the change is still wanted, then send it with a new idempotency key under a new id: a new `change_id`, `void_id` or `delete_id` for a change, a new `erp_id` for a new document (a refund or credit sent through `quickbooks()` also needs a new `source_return_id`). | `review_and_resubmit` |
| `accounting.refund_incomplete` (409, job error) | A QuickBooks prepayment refund is two writes: a cheque, then its link to the prepayment. The cheque was written and verified; the link was not completed. `candidate_provider_id` names the cheque. Or: a Xero refund is two writes: a credit note, then its cash refund. The credit note was written and verified; the cash refund was proved not written. `candidate_provider_id` names the open credit note, and the refund keeps its budget against the invoice and payment. | When the cash refund was refused before it was sent (no step-2 row, or one with no provider-call clock; the message says `was not written`): fix the cause in Xero, then resume with the same `erp_id`, a new key and the same credit-note part (`refund_account` and `reference` may change): only the cash refund is sent. A cause of `xero.period_closed` (a lock date moved after the credit note) keeps the refund's frozen `date`: reopen the period in Xero, then resume. When Xero refused the cash refund after it was sent (the message says `was refused by Xero`), it is never re-sent for that `erp_id` and a resume sends nothing: ask the operator. Or ask the operator to reconcile it. Never resubmit the refund under a new `erp_id`. A refund credit note that did not verify answers `accounting.write_uncertain` instead, and is resumed only after the operator reconciles it. For a QuickBooks prepayment refund: fix the cause in QuickBooks (an open closing date, enough remaining credit), then resume with the same `erp_id`, a new key and the same body; only the link is sent, under a fresh attempt. | `stop_and_reconcile` |
| `accounting.link_conflict` (409) | The invoice is linked with a different line map, or its provider invoice is linked to another ERP id. | Send the recorded line map, or ask support to correct it. | `stop_and_reconcile` |
| `accounting.provider_unavailable` (503) | Provider not enabled for the app, or a provider read was not confirmed. A refused bind may say why in `reason`: `pending_change` or `connection_changed`. | Retry the same request later; escalate if it persists. | `retry_same_request` |
| `accounting.rate_limited` (429) | Provider or app quota exhausted. | Wait for `Retry-After`, then resend the same request. | `retry_same_request` |
| `accounting.snapshot_refresh_too_soon` (409), `accounting.snapshot_conflict` (409), `accounting.snapshot_capacity` (503) | A new record snapshot (refresh, or restart after a failure) inside 15 minutes of the last one (`snapshot_id` names it), a lost start race, or snapshot storage is full. | Use the named snapshot, or wait for `Retry-After` and resend the same request. | `retry_same_request` |
| `accounting.snapshot_not_enabled` (403), `accounting.snapshot_refused` (the status of the refusal in `provider_detail`, for example 400 or 403) | Record snapshots are not enabled for this app or tenant, or the snapshot job was not admitted (`provider_detail` says why). | Use the paged records list and match routes; contact support. Do not loop. | `ask_operator` |
| `accounting.snapshot_unsupported` (422), `accounting.snapshot_not_found` (404) | Snapshots are not available for this provider or record type, or none is ready (a `source: snapshot` match or a `q` search). | Use the paged records list or `source: live`, or start a snapshot with `POST …/snapshots`. | `fix_request` |
| `accounting.snapshot_not_ready` (409) | A match or list asked for a snapshot (or `auto`) while its pull is still running; `snapshot_id` names it. | Wait for the snapshot job's `sync_job.completed` webhook or `Retry-After`, then resend; or use `source: live`. | `retry_same_request` |
| `accounting.match_too_many` (422) | A live match was sent more than 100 records (`max_records`). | Send at most 100 per live call, or match against a ready snapshot (1,000 per call). | `fix_request` |
| `accounting.bind_job_in_progress` (409) | A bind job is already running on this connection; `job_id` names it when known. | Wait for its `sync_job.completed` or `sync_job.dead_lettered` webhook, then send the next job. | `retry_same_request` |
| `accounting.bind_job_not_enabled` (403), `accounting.bind_job_refused` | Bind jobs are not enabled for this app or tenant, or the bind job was not admitted (`provider_detail` says why). | Use `POST …/bind` (25 rows per call); contact support. Do not loop. | `ask_operator` |
| `accounting.bind_job_unsupported` (422), `accounting.bind_job_too_large` (413), `accounting.bind_job_not_found` (404) | Bind jobs cover customers and items only, take at most 5,000 rows, and keep results 7 days after they end. | Bind other types with `POST …/bind`, split larger sets, or check the `job_id`. | `fix_request` |
| `accounting.settings_conflict` (409) | The settings changed since your `expected_revision`. | `GET` the settings again, reapply the change and resend with the new revision. | `fix_request` |
| `accounting.mapping_conflict` (409) | The provider record is bound to another ERP id, or the record is ambiguous or changed during verification. Binding an ERP id that is already bound to a different record re-binds it on every provider. | Read `reason` (same values on every provider): `bound_to_other_record` (`bound_erp_id` holds the record: unmap or rebind that ERP id, or choose another record), `record_already_bound` (no longer returned by a bind: keep `bound_provider_ref`), `not_usable_for_kind` or `ambiguous` (choose another record). | `fix_request` |
| `accounting.reference_invalid` (409), `accounting.reference_not_found` (404) | The provider record is unusable for this kind (`reason`: `inactive` or `not_usable_for_kind`), or does not exist. | Choose an active record of the right type. | `fix_request` |
| `accounting.unsupported_change` (409) | The change is not supported, e.g. deleting a company-bound customer or item mapping, or an update of a paid invoice the provider does not allow (see "Updating a paid invoice"), or a QuickBooks item update whose `type` differs from the provider item (on the submit, or as the job's error if the item changed in between), or a payment void, delete or update the runtime or the provider does not allow (the job's error): a payment over several invoices, a credit application, a payment named by a refund written through this API, a QuickBooks delete of a voided payment, a QuickBooks payment in a bank deposit (fault 6540), a QuickBooks payment update whose amount QuickBooks still refuses against the payment's charges (fault 6000), or a Xero payment that is reconciled or part of a batch payment; or a QuickBooks invoice void or delete after the other one succeeded. See [Reversing payments and invoices](#reversing-payments-and-invoices). | Rebind to the correct provider record instead; for a paid invoice, change only what the provider allows, or remove the payment in the provider first; for a deposited payment, remove it from the deposit in QuickBooks first (for a reconciled or batch Xero payment, unreconcile it or remove it from the batch in Xero first), then resend with a new reversal id and a new key. A payment named by a runtime refund cannot be reversed. | `fix_request` |
| `accounting.mapping_not_found` (404) | No mapping for this kind and ERP code. | Create it with `PUT …/mappings/{kind}/{erp_code}`. | `fix_request` |
| `accounting.connection_not_found` (404) | The connection id is not this tenant's accounting connection. | Read it from `GET /v1/accounting/providers`. | `fix_request` |
| `accounting.operation_not_found` (404) | Unknown `job_id` for this tenant. | Use the `job_id` from the `202`. | `fix_request` |
| `accounting.invalid_input` (400) | An unknown or duplicate field or query parameter. For QuickBooks, also a payment that leaves out `payment_method` or `deposit_account`, or a refund that leaves out `payment_method` (its only optional ref), before leaving it out is enabled for the app; the job fails on its first attempt, its message names the field, and no write was sent. | Send only documented neutral fields. For a left-out ref, send the named field under a new idempotency key; the job can still be refused for another expanded case, such as a refund with mixed funding, which is decided after QuickBooks reads. | `fix_request` |
| `accounting.provider_refused` (native status) | Refused for a reason with no neutral code; `provider_detail` has the native code. Nothing was written: a job whose write may be in the provider answers `accounting.write_uncertain` instead. A retry of a QuickBooks invoice `void_id` or `delete_id` QuickBooks already refused answers this too (`provider_detail` `quickbooks.adjustment_claim_refused`). A Xero prepayment write Xero refused authorisation for (HTTP 401 or 403 on its first send) ends as a failed job with `provider_detail` `xero.authorisation_refused`: nothing was written. | Read `provider_detail`; fix the request or escalate. For a refused void or delete, fix the cause and send a new id with a new key. For `xero.authorisation_refused`, reconnect if the connection lacks access, then send it under a new `erp_id` (or application or `unapply_id`) with a new key. | by HTTP status |

The enum is open: handle unknown codes as "stop and show to a person"
(`decision()` returns `stop_and_reconcile` for any unknown `accounting.*`
code, whatever its HTTP status).

## Retry rules

1. One `idempotency_key` per business event, stored before the first call.
2. Persist the request, then submit. A retry resends the same request.
3. A `5xx`, timeout or lost response: retry the same request. An exact retry
   returns the original job (`idempotent_replay: true`).
4. A dead-lettered or unknown financial outcome is reconciled, not resubmitted
   under a new key.
5. A Xero refund is never resubmitted under a new `erp_id`. A refund ended
   `accounting.refund_incomplete` whose cash refund was not sent is resumed
   with the same `erp_id`, a new key and the same credit-note part; one whose
   cash refund Xero refused after the send is never re-sent, so it goes to the
   operator. A generic sync-job replay of either is refused
   `refund.replay_requires_continue`.

## Reliable delivery: the outbox pattern

The runtime can only act on what reaches it. If the ERP's own trigger, queue
or worker drops a send, there is no job, no error and nothing in the activity
feed. Make every send durable on the ERP side:

1. **Write a pending outbox row in the same database transaction** as the
   invoice or payment, with the `erp_id`, the idempotency key (generated once,
   here) and `erp_created_at`. Store the built request
   (`Accounting::buildRequest`) if you can.
2. **A scheduler sends rows that have no `job_id`**, every few minutes, with
   the row's key unchanged. A resend of a request already accepted returns
   the same job (`idempotent_replay: true`), so this never writes twice. The
   resend's `status` always reads `queued`; read the real state from the job.
3. **Once a row has a `job_id`, poll it** (`GET /v1/accounting/operations/{job_id}`)
   or use the job webhook. Do not resend it.
4. **Set the row's state from the error**, with `OutboxDecision::for($e)` for
   a send that threw, or `OutboxDecision::forJobError($code)` for a failed job
   (TypeScript `outboxDecisionFor` / `outboxDecisionForJobError`; Python
   `outbox_decision_for` / `outbox_decision_for_job_error`):

   | State | From | Do |
   | --- | --- | --- |
   | `pending` | A send that threw `retry_same_request`, any 5xx, network error or timeout | Resend later with the same key; honour `Retry-After`. Count attempts and escalate a row that stays pending. |
   | `waiting` | A send that threw an accounting `fix_setup` refusal (a missing mapping, a payment whose invoice is not linked yet, a record type turned off, a connection problem) | Do **not** resend on the pending schedule: the same request fails until the setup changes. Show the row to a person ("Map customer C-123"). Resend it with the same key when the setup is fixed: when the body's `resend_when` happens (for a missing mapping, on the [`accounting.mapping.ready`](webhooks.md#accountingmappingready) webhook or a [`waiting-writes`](#writes-waiting-on-a-mapping) read with `status=ready`), else on a slow fallback of 1 hour, 6 hours, then every 24 hours (`OutboxDecision::nextAttemptAt()`). |
   | `failed` | `fix_request`, `review_and_resubmit`; `accounting.before_sync_start` with `compared` `document_date`; and every failed job that is not `skipped` or `needs_person` (a same-key resend returns the same failed job) | Show the reason. After the fix (for a backdated create: add `erp_created_at`), send it with a **new** key and the same `erp_id`; the runtime never creates a second provider document for one `erp_id`. |
   | `skipped` | `do_not_sync` | Keep it in the ERP only; do not resend. |
   | `needs_person` | `stop_and_reconcile`, `ask_operator`, `fix_credentials`, anything unknown | Stop. Never resend under a new key. |

5. **Send in order**: an invoice before its payments, refunds and credit
   memos.
6. **Alert on age**: a `pending` row still without a `job_id` after about 30
   minutes means a send is not getting through. A `waiting` row is not a
   delivery fault: show it to the person who can fix the setup instead of
   alerting on it.

`OutboxDecision::nextAttemptAt($state, $attempts, $now)` (TypeScript
`outboxNextAttemptAt`; Python `outbox_next_attempt_at`) returns when the
scheduler may next resend a row: 5 minutes for `pending` (or `Retry-After`
when longer), 1 hour, 6 hours, then 24 hours for `waiting`, and never for
`failed`, `skipped` and `needs_person`.

A "send again" action for several documents is a loop over their rows; the
runtime rate-limits per connection and answers `429` with `Retry-After`. The
[Retry rules](#retry-rules) above still apply to every send.
