# QuickBooks operations reference

> New ERP accounting code should use the provider-neutral API in
> [accounting-operations.md](accounting-operations.md#accounting-operations-reference); the SDK's `quickbooks()`
> helper for these native recipes is deprecated since 1.3.0. Moving existing
> code: [accounting-migration.md](accounting-migration.md#moving-from-quickbooks-to-accounting).

> **CAD only.** QuickBooks Invoice, refund and credit memo writes need a company with
> **CAD** home currency, **multicurrency off** and **sales tax on** (see
> [Supported scope](#supported-scope)); payments have their own checks. Other companies
> connect and read, but those writes are refused before QuickBooks writes anything. The
> developer Console's **Connections** list shows each QuickBooks connection's **Writes**
> badge, so you can see this before the first write.

One page per question an ERP developer (or their coding agent) asks: *which
request do I send, with which identity, and what do I do with the answer?*
Every request below is also in machine-readable form in
[quickbooks-operations.json](quickbooks-operations.json). That file is checked
in CI against the runtime's own admission and payload validators, so a request
copied from it has the right shape. The IDs, rates and amounts in it are made
up. Use the connected company's real references.

A valid request shape does not mean the operation is enabled. Financial writes
also need app-wide release qualification and global enablement. Explicit tenant
Kill/Disarm still refuses them. A refused write returns `403
operation_not_enabled` or `tenant_operation_not_enabled`; do not loop on it.

## Before any write

1. Sign every `/v1` request (see [Authentication](https://api.integrationengine.ca/console/developer-docs/index.html#authentication-hmac-signed-requests)).
   Use the PHP SDK or the Laravel package, or your own signer built to that contract.
2. Register or resolve the runtime `tenant_id` for your workspace
   (`POST /v1/tenants`, `GET /v1/tenants/by-external-id/{external_tenant_id}`).
3. Connect QuickBooks (`POST /v1/connections/connect-session`, then
   `GET /v1/connections/{id}`). Use only a connection whose status is `connected`.
4. Resolve native references for that company. Do not guess them:
   `GET /v1/connections/{id}/quickbooks/master/{Customer|Item|TaxCode|TaxRate}?tenant_id=…&name=…`
   or `…&external_id=…`. Alternatively, create Customers and Items with the
   upsert operations below.

## Supported scope

| Constraint | Rule |
| --- | --- |
| Currency | CAD home currency, multicurrency off. Other companies fail closed with `financial_write_currency_unsupported`. Omit `CurrencyRef` on Invoices. |
| Tax | `GlobalTaxCalculation: "TaxExcluded"`, one `tax_declarations` entry per line, existing `TaxCodeRef`. Unmapped tax codes are refused. Never send `TxnTaxDetail`. |
| App | QuickBooks recipes are admitted for any active app whose product kind is ERP / accounting. Other product kinds get `operation_app_not_permitted`. |
| Money movement | None. Payment and Refund record accounting transactions; they never charge or refund a card. |

## The envelope

Every operation is a `POST /v1/operations/execute` with this envelope:

| Field | Value |
| --- | --- |
| `tenant_id` | Runtime tenant ID (not your ERP's customer ID). |
| `provider_key` | `quickbooks` |
| `connection_id` | The tenant's connected company. |
| `recipe_key`, `recipe_version`, `trigger_type`, `object_type` | Fixed per operation; see the table below. |
| `internal_object_id` | Your stable ERP document ID for this business event. |
| `idempotency_key` | **Required for every financial write.** Derive it once from the business event (for example `erp_invoice_42:create`), store it, and reuse it unchanged on every retry. Max 128 characters. |
| `payload` | Operation-specific; see the examples. |

| Operation | `recipe_key` | ver | `trigger_type` | `object_type` |
| --- | --- | --- | --- | --- |
| `quickbooks.invoice.create` | `erp.quickbooks.invoice.created` | 5 | `erp.invoice.created` | `invoice` |
| `quickbooks.invoice.update_sparse` | `erp.quickbooks.invoice.updated` | 1 | `erp.invoice.updated` | `invoice_update` |
| `quickbooks.invoice.void` | `erp.quickbooks.invoice.voided` | 1 | `erp.invoice.voided` | `invoice_void` |
| `quickbooks.invoice.delete` | `erp.quickbooks.invoice.deleted` | 1 | `erp.invoice.deleted` | `invoice_delete` |
| `quickbooks.payment.create` | `erp.quickbooks.payment.created` | 2 | `erp.payment.created` | `payment` |
| `quickbooks.payment.void` | `erp.quickbooks.payment.voided` | 1 | `erp.payment.voided` | `payment_void` |
| `quickbooks.payment.delete` | `erp.quickbooks.payment.deleted` | 1 | `erp.payment.deleted` | `payment_delete` |
| `quickbooks.payment.update` | `erp.quickbooks.payment.updated` | 1 | `erp.payment.updated` | `payment_update` |
| `quickbooks.refund.create` | `erp.quickbooks.refund.created` | 3 | `erp.refund.created` | `refund_receipt` |
| `quickbooks.credit_memo.create` | `erp.quickbooks.credit_memo.created` | 1 | `erp.credit_memo.created` | `credit_memo` |
| `quickbooks.credit_memo.create_standalone` | `erp.quickbooks.credit_memo.standalone_created` | 1 | `erp.credit_memo.created` | `standalone_credit_memo` |
| `quickbooks.credit_memo.apply` | `erp.quickbooks.credit_memo.applied` | 1 | `erp.credit_memo.applied` | `credit_application` |
| `quickbooks.customer.upsert` | `erp.quickbooks.customer.sync` | 1 | `erp.customer.sync` | `master_customer_command` |
| `quickbooks.item.upsert` | `erp.quickbooks.item.sync` | 1 | `erp.item.sync` | `master_item_command` |

Invoice create uses version 5 here. The runtime admits versions 4, 5 and 6 for
a new Invoice (3 and earlier are retired for new work). All three take the same
payload. Version 4 publishes no result, so a v4 job never tells you the Invoice
ID; version 5 publishes the verified QuickBooks Invoice ID in the job `result`;
version 6 also refuses a `DocNumber` QuickBooks already has and a `TxnDate` on
or before the closing date, and is the version `POST /v1/accounting/operations`
uses.

A successful admission returns `202 { job_id, polling_url, status: "queued" }`.
Store both. Never change a recipe version, payload or key for a job that has
already been accepted.

## Operations

### Invoice create

`payload.invoice` uses native `CustomerRef`, `ItemRef` and `TaxCodeRef`. Send no
`Id`, `SyncToken` or `sparse`. `payload.invoice_verification` holds the
accounting-approved `net_amount`, `total_tax`, `total_amount` and per-rate
`tax_lines`. The runtime refuses the write if QuickBooks computes different tax.

### Invoice update (sparse)

For an open Invoice. An Invoice with payments can be updated when every
invoice-level `LinkedTxn` is a Payment and the new total is at least the amount
paid (`TotalAmt - Balance`); the read-back then checks `Balance` is the new
total minus the amount paid. A new total below the amount paid is the qualified
expanded case `invoice_update_below_paid` (Invoices with exactly one linked
Payment): where it is granted, QuickBooks keeps the Payment linked, it applies
only the new total (`Balance` 0), and the
excess stays on the Payment as unapplied customer credit. QuickBooks may apply
that credit automatically to the same customer's other open Invoices; the
runtime never moves or refunds it. The read-back checks the new total, a
`Balance` of 0 and the same Payment links. Where the case is not granted, the
update is refused with `quickbooks.invoice_update_below_paid` before any write.
Any other link (a deposit or an estimate) is refused with
`quickbooks.invoice_update_linked_unsupported`. A credit memo
applied in QuickBooks is applied through a Payment, shows as a Payment link and
is allowed, as QuickBooks allows. A Payment written through this runtime blocks
updates of its Invoice only while its outcome is open (reserved, sent or
uncertain); once it is linked or recorded as failed it no longer blocks. A
Payment still in flight whose Invoice the runtime has not yet recorded blocks
every update on the connection until it resolves. The result's `status` is
`open`, `partially_paid` or `paid` (`zero_value` for a zero total). Send
`original_invoice` with the evidence approved at creation, and `invoice` with
`Id`, the current `SyncToken`, `sparse: true` and every existing line `Id`,
`ItemRef` and `TaxCodeRef`, each exactly once. `invoice_verification` holds the
new totals. Use one `idempotency_key` and `internal_object_id` per ERP change.

### Invoice void

`invoice_void` contains only `Id` and the current `SyncToken`, plus
`original_invoice`. A Payment applied to the Invoice stays, unapplied; an
Invoice with a refund or credit memo written through this API is refused. A
stale SyncToken is a conflict: re-read the Invoice and ask the user. Never
refetch the token and void automatically.

### Invoice delete

`invoice_delete` has the same shape as `invoice_void` ({`Id`, `SyncToken`},
plus `original_invoice`) and the same rules. Seeded disabled. The result is
the Invoice with `status: deleted`; it is proven only by QuickBooks' deleted
answer for the same `Id`, or its change log, never by the Invoice no longer
being found. A Payment applied to the Invoice stays, unapplied. A closed
period (fault 6200) is `quickbooks.period_closed`.

### Payment

`payment` has `CustomerRef`, positive `TotalAmt`, `CurrencyRef: CAD`,
`DepositToAccountRef`, `PaymentMethodRef` and `TxnDate` (YYYY-MM-DD).
`linked_invoice` names one already-linked Invoice with its company, `external_id`,
current `sync_token` and `expected_balance`. Overpayment is refused.

### Payment void and delete

Seeded disabled. Prefer `accounting.payment.void` / `.delete`, which build
this payload for you. `payment_reversal` holds `kind` (`void` or `delete`,
matching the operation), `provider_account_id`, `payment_id`, `payment_erp_id`
(or `null`) and `expected_sync_token`. `internal_object_id` is your id for this
void or delete, never starting with `provider:`. The Payment must be applied to
one Invoice or to none, dated after the closing date, and have no refund
written through the runtime. A stale SyncToken is a conflict: re-read and ask
the user. A deleted Payment cannot be voided, and a voided Payment is not
deleted. QuickBooks refuses a Payment in a bank deposit (fault 6540: remove it
from the deposit in QuickBooks first) and a Payment in a closed period
(fault 6200, `quickbooks.period_closed`).

### Payment update

Seeded disabled. Prefer `accounting.payment.update`. The payload is the same
`payment_reversal` with `kind: "update"` and a `change` object holding at
least one of `total_amount` (positive, two decimals), `txn_date`,
`payment_method_ref`, `deposit_account_ref` (QuickBooks ids) and `reference`
(1-21 characters). `internal_object_id` is your change id. In the CCDO slot the
runtime reads the Payment fresh (and its Invoice when the amount changes),
freezes the resulting fields, claims the payment and only then sends one sparse
update with the frozen SyncToken. The applied amount is the smaller of the new
total and the Invoice's open balance plus what the Payment already applies;
the rest stays unapplied. Both the current and the new date must be after the
closing date. The same refusals as for a void apply. A lower total lowers the
application in the same update. If QuickBooks still refuses the total against
the Payment's charges (fault 6000), the job fails and nothing changes.

These reversal operations are available for an app only once each one is
qualified and enabled for it; until then they are refused at the release gate.
The neutral guide's
[decision table](accounting-operations.md#reversing-payments-and-invoices)
shows what each provider allows.

### Refund

`refund` is a RefundReceipt with `DocNumber` (the stable ERP return ID, max 21
characters), `DepositToAccountRef` (an active CAD Bank or Other Current Asset
account) and `PaymentMethodRef`. Also send `original_invoice`, the positive-cash
`original_payment.external_id`, `source_return_id`, `adjustment_verification`, and one
`allocations` entry per line naming the original Invoice line.

### Credit memo create and apply

Create uses the same shape as Refund under `credit_memo`, without the account,
method and `original_payment`. Apply sends `credit_application` with
`TotalAmt: 0` and exactly two equal lines: one linked to the original Invoice
and one to the CreditMemo.

A standalone credit memo (`quickbooks.credit_memo.create_standalone`, customer
credit with no original Invoice) sends `credit_memo` (CustomerRef, DocNumber,
TxnDate?, PrivateNote?, `GlobalTaxCalculation: TaxExcluded` and sales lines on
existing Item and TaxCode references), `tax_declarations`,
`adjustment_verification`, `source_credit_id` (equal to
`internal_object_id`) and `provider_account_id`. It ships disabled. Its apply
is the same `quickbooks.credit_memo.apply`, naming any Invoice of the same
customer in `original_invoice`.

### Customer and Item upsert

`payload.master` is a command: `command_id` (equal to `internal_object_id`),
`erp_id`, `action` (`create` or `update`; updates also need
`expected_external_id` and `expected_sync_token`), `expected_company_id`,
`entity_type`, and `record`. Use the key format
`master:{company}:{Customer|Item}:{command_id}`. Read the stable mapping with
`GET /v1/connections/{id}/quickbooks/master/mappings/{entity}/{erp_id}?tenant_id=…`.

## Getting the result

You can get the result two ways. Use both: webhooks are faster, and polling is
the source of truth.

- **Poll** the returned `polling_url` exactly as given, with a freshly signed GET.
  `completed` is success. The QuickBooks ID is in `result`: `result.external_id`
  (Invoice create/update/void, refund, credit memos), `result.payment.id`
  (Payment) or `result.record.external_id` (Customer/Item).
  `external_object_id` is usually null; do not rely on it.
  `failed`, `dead_lettered`, `cancelled` and `manually_resolved` are terminal.
  `queued` and `processing` mean keep polling the same URL.
- **Webhooks**: the runtime POSTs signed `sync_job.completed`,
  `sync_job.dead_lettered` and `sync_job.resolved` events to an endpoint you
  add on your app page (**Webhooks**; its Name is the key ID). Verify the signature over the raw body, dedupe
  on `delivery_id`, return 2xx quickly, then read the job (the webhook body carries no `result`). The SDKs ship a verifier
  (PHP `WebhookVerifier`; Laravel verifies the route automatically). Delivery is
  at-least-once, can arrive out of order, and can occasionally be lost, so keep a
  slow poll as a backstop.
- **Status of a document**:
  `GET /v1/connections/{id}/quickbooks/status/{Invoice|Payment}/{external_id}?tenant_id=…`
  returns balance and paid state; `&refresh=1` re-reads QuickBooks.

## Retry rules agents must follow

1. Transport retry: always send a fresh nonce, timestamp and signature.
2. Business retry: send the **same** body and the **same** `idempotency_key`. An exact
   replay returns the original `job_id`. It never creates a second document.
3. `409 idempotency_key_conflict`: something in the body changed. Stop. Do not mint
   a new key to get past it.
4. `403 *_not_enabled`: a release gate refused the write. Do not retry; ask the operator.
5. `dead_lettered` or unknown outcome on a financial write: reconcile with the
   operator before any new submission.

Full error table: [Errors and retry decisions](https://api.integrationengine.ca/console/developer-docs/index.html#errors-and-retry-decisions).
