# Shipping API

**Not available in production yet.** The provider-neutral Shipping API gets
prices, buys labels, voids them and follows parcels on your customer's own
carrier account. Your code is the same for every carrier. UPS is the first one,
and it is not open to every app: ask support before you build on it.

`GET /v1/shipping/providers` says what is switched on. `GET /v1/providers` lists
UPS only for an app that is set up for it. Offer a carrier only when
its `enabled` is true, and an action only when `operations_enabled` lists it:
`rates`, `tracking`, `shipments`, `voids` or `recovery`. Until then
creating, voiding and following a parcel answer
`403 shipping.provider_unavailable` or `403 shipping.operation_disabled`, and
rates answer `200` with that code in `errors`. What was already made can still be
read.

What UPS takes today:

- Shipments from Canada, to Canada or the United States.
- Labels as PDF (`4x6`, `letter`) or ZPL (`4x6`).
- To the United States, a `phone` on both addresses.
- One reference of your own on a shipment (`max_references`).
- At most 35 characters in a `name`, a `company`, a street line and a reference,
  and 30 in a `city`. An item's `description` fills at most 3 lines of 35.
- [Letters that UPS can print](#letters-that-ups-can-print).
- No return labels, no return address, and no `insurance` option: put a
  `declared_value` on each parcel instead.

A field the carrier cannot take is refused by name (`shipping.unsupported_field`
or `shipping.invalid_field`) before the carrier is called. Nothing is shortened.
Rates check the addresses and `customs` as creating the shipment does, but do not
refuse a missing `phone` or missing `customs`.

### Letters that UPS can print

UPS sells a label for any text, and then prints an empty box or a `?` for a letter
it does not have. So the runtime refuses such text with `shipping.invalid_field`
before the label is bought. The `title` names the field and the character's code,
for example `U+738B`.

| Printed on | Letters |
|---|---|
| PDF label | Latin letters with any accent (French, Polish, Vietnamese and so on), Greek and Cyrillic |
| ZPL label | Western European letters as they are (`é`, `ü`, `ñ`). Other European accents print as the plain letter: `Łukasz` prints as `LUKASZ`. Not Vietnamese, Greek or Cyrillic |
| Customs invoice to the United States | Western and Central European letters, some as the plain letter. Checked for both addresses and the item descriptions, on top of the label |

- Chinese, Japanese, Korean, Arabic, Hebrew and Indian letters and emoji are always
  refused. Send the name in Latin letters.
- Rates do not know the label format yet. They check against the PDF label.
- Curly quotes and long dashes are printed as `'`, `"` and `-`. Invisible characters
  are left out.
- `external_ref` is printed as "Invoice No" on the customs invoice. When it is longer
  than 35 characters or cannot be printed, the invoice carries the runtime's own
  reference instead.

## Steps

1. Sign every `/v1` request. Use an SDK: PHP (`Shipping`), the Laravel package
   (`IntegrationRuntime::shipping()`). The TypeScript and Python SDKs are not published
   to npm or PyPI yet; from those languages, sign the requests yourself. See
   [SDK versions](#sdk-versions).
2. Register or resolve the runtime `tenant_id` (`POST /v1/tenants`).
3. Your customer [connects their carrier account](#connect-a-ups-account).
4. [Ask for rates](#rates), or skip this and name a `service`.
5. [Create the shipment](#create-a-shipment) and
   [save its label](#labels-and-other-files).
6. [Show the tracking](#tracking) from your own database, kept up to date by
   [webhooks](#webhooks).

## Connect a UPS account

A connection is one carrier account. A tenant can have one UPS connection for
now.

1. Start a connect session from your server:

   ```json
   POST /v1/connections/connect-session
   {
     "tenant_id": "…",
     "provider_key": "ups",
     "return_url": "https://your-app.example/settings/shipping",
     "state": "…"
   }
   ```

   Store the answer's `session_id` and send the customer to `authorize_url`.
   Redirect the customer there from your own page. The link works once, for a
   short time and in one browser only, so do not send it by email or chat.
2. The customer first sees our page: they accept the UPS terms and type their UPS
   account number. UPS then asks them to sign in with the UPS login that owns
   that account.
3. When they come back to your `return_url`, check `state`, then confirm the
   outcome from your server with
   `GET /v1/connections/connect-session/{session_id}`. Never trust the
   `connection_id` in the URL. `completed` carries the `connection_id` to store;
   `failed` carries a `reason`. For `verification_unavailable`, ask them to try
   again in a few minutes.

SDK: `Connections::start(…, 'ups')` and `Connections::result()`. When the
sign-in ends later, the connection's `status` becomes `reconnect_required`: start
a new connect session for the same tenant.

## Rates

```json
POST /v1/shipping/rates
{
  "tenant_id": "…",
  "connection_ids": ["…"],
  "ship_from": {
    "name": "Main warehouse", "company": "Example Ltd",
    "street": ["100 King St W"], "city": "Toronto",
    "province_code": "ON", "postal_code": "M5X 1A9", "country_code": "CA",
    "phone": "416-555-0100"
  },
  "ship_to": {
    "name": "Ana Lopez", "street": ["200 Kent St"], "city": "Ottawa",
    "province_code": "ON", "postal_code": "K1A 0E6", "country_code": "CA",
    "residential": true
  },
  "parcels": [
    {
      "weight": { "value": "2.5", "unit": "kg" },
      "dimensions": { "length": "30", "width": "20", "height": "10", "unit": "cm" }
    }
  ]
}
```

- Name 1 to 10 connections. Each answers for itself: its prices are in `rates`,
  or its refusal is in `errors` with the connection's id and a `code`. Show the
  prices you have, even when one carrier refused.
- Weights, sizes and amounts are decimal text with their unit or currency. There
  is no default unit.
- A shipment that leaves the country needs `customs`. Rates come back without it
  too, but then `transit_days` and `estimated_delivery` are `null`; creating the
  shipment is refused.
- Send the full address of `ship_to`, as for the shipment. The carrier decides
  from the street whether it is a home, and a home can cost more.
- A rate is good for 30 minutes. Send its `rate_id` when you create the shipment.
- `published_fallback: true` means the carrier gave its published price, not the
  account's own. Say so when you show it.
- The same request within 5 minutes is answered without asking the carrier again.

## Create a shipment

```json
POST /v1/shipping/shipments
{
  "tenant_id": "…",
  "idempotency_key": "order-1042-label-1",
  "connection_id": "…",
  "rate_id": "…",
  "label": { "format": "pdf", "size": "4x6" },
  "external_ref": "order-1042",
  "ship_from": { … }, "ship_to": { … }, "parcels": [ … ]
}
```

- **`idempotency_key`**: your key for this one label, 8 to 128 characters without
  spaces. Store it before you send. The same key with the same body answers the
  same shipment and never buys a second label.
- Give exactly one of `rate_id` and `service` (a code from
  `capabilities.services`). With a `rate_id`, send the same shipment as in
  the rate request: addresses, parcels, `ship_date`, `options`, `customs` and
  `payer`. Another place, parcel, date, option, payer or customs value answers
  `409 shipping.rate_mismatch`. Another name, street, phone or email in the same
  postal code is not noticed, because we keep none of them with a rate; another
  street can then make `charged` differ from `quoted`.
- `external_ref` is your order's id. Several shipments may share it, and
  `GET /v1/shipping/shipments?external_ref=…` lists them.
- `references` are printed on the label where the carrier does that. On a UPS
  label, reference 1 is ours (we find a lost shipment by it) and yours is
  reference 2.

The answer is the shipment. The call waits up to 10 seconds for the carrier, so
give your HTTP client a longer timeout (every SDK default is 15 seconds or more):

| `status` | Meaning | Do |
|---|---|---|
| `created` | The label is bought | [Save the files](#labels-and-other-files) |
| `creating` | The carrier has not answered yet (HTTP `202`) | Read the shipment until it changes, or wait for the webhook |
| `failed` | Nothing was bought; `error` says why | Fix the cause and send it with a new `idempotency_key` |
| `uncertain` | The carrier's answer was lost: a label may exist | See [A lost answer](#a-lost-answer) |
| `voiding`, `voided`, `void_uncertain` | See [Void a shipment](#void-a-shipment) | |

`label_status` says whether the files of a `created` shipment are ready:
`stored` (download them), `pending` (wait a moment and read the shipment again)
or `failed` (at least one was lost, see
[Labels and other files](#labels-and-other-files)). The call waits for the files
too, so it is normally `stored` at once. It is `null` while the
shipment is `failed` or `uncertain`, and `tracking_status` is also `null` while it
is `creating`: no label is known to exist.

`quoted` is the price behind your `rate_id`, `charged` is what the carrier
answered. The carrier decides: when `quote_expired` is true the two may differ.

PHP (Laravel: `IntegrationRuntime::shipping()`):

```php
$shipping = new Shipping($client);
$rates = $shipping->rates($tenantId, [$connectionId], $details); // ship_from, ship_to, parcels
$shipment = $shipping->createShipment($tenantId, 'order-1042-label-1', $details + [
    'connection_id' => $connectionId,
    'rate_id' => $rates['rates'][0]['rate_id'],
    'label' => ['format' => 'pdf', 'size' => '4x6'],
    'external_ref' => 'order-1042',
]);
if (!Shipping::isSettled($shipment)) {
    $shipment = $shipping->waitFor($tenantId, $shipment['id']);
}
// PHP 1.22.0 does not wait for the files: read again until they are ready.
for ($try = 0; $try < 10 && $shipment['label_status'] === 'pending'; $try++) {
    sleep(1);
    $shipment = $shipping->shipment($tenantId, $shipment['id']);
}
foreach ($shipment['documents'] as $document) {
    if ($document['status'] === 'stored') {
        $file = (string) $shipping->downloadDocument($tenantId, $shipment['id'], $document['id'])->getBody();
        // save $file
    }
}
```

TypeScript:

```ts
const shipping = new Shipping(client);
let shipment = await shipping.createShipment(tenantId, "order-1042-label-1", {
  ...details, // ship_from, ship_to, parcels
  connection_id: connectionId,
  service: "ups_standard",
  label: { format: "pdf", size: "4x6" },
  external_ref: "order-1042",
});
if (!Shipping.isSettled(shipment)) {
  shipment = await shipping.waitFor(tenantId, String(shipment.id));
}
const documents = shipment.documents as { id: string; status: string; format: string }[];
for (const document of documents) {
  if (document.status === "stored") {
    const answer = await shipping.downloadDocument(tenantId, String(shipment.id), document.id);
    const file = new Uint8Array(await answer.arrayBuffer());
    // save file
  }
}
```

Python:

```python
shipping = Shipping(client)
shipment = shipping.create_shipment(
    tenant_id,
    "order-1042-label-1",
    {
        **details,  # ship_from, ship_to, parcels
        "connection_id": connection_id,
        "service": "ups_standard",
        "label": {"format": "pdf", "size": "4x6"},
        "external_ref": "order-1042",
    },
)
if not Shipping.is_settled(shipment):
    shipment = shipping.wait_for(tenant_id, shipment["id"])
for document in shipment["documents"]:
    if document["status"] == "stored":
        answer = shipping.download_document(tenant_id, shipment["id"], document["id"])
        file = answer.content  # save file
```

`isSettled()` is true once the carrier has answered and the files are ready or
lost. In PHP 1.22.0 it does not look at the files, so the PHP sample reads the
shipment again while `label_status` is `pending`.

### A lost answer

When the connection to the carrier breaks after the request was sent, nobody
knows if the label was made. The shipment becomes `uncertain`, and the runtime
**never sends it again**. It searches the carrier for the shipment within about
five minutes, then after about an hour and a day:

- Found: the shipment becomes `created`, with its tracking number and label but
  without a price (`charged` is null). If it was voided at the carrier, it
  becomes `voided`.
- Not found: it stays `uncertain`. That does not prove there is no label.

Wait for the search when you can. If the parcel must leave now, look in the
carrier account first. Then create a new shipment with a new `idempotency_key`
and the first one's id in `retry_of`. If the first one is found after all, you
get `shipping.shipment.duplicate_found`: read both, and void one once both are
`created`.

If your own call timed out, send the same request with the **same**
`idempotency_key`, or list the shipments of your `external_ref`.

## Labels and other files

A shipment lists its files in `documents`: a `label` for each parcel, and a
`commercial_invoice` when the carrier made one.
`GET /v1/shipping/shipments/{shipment_id}/documents/{document_id}` answers the
file itself.

| `status` | Meaning |
|---|---|
| `stored` | Ready to download |
| `pending` | On its way. The download answers `409 shipping.document_not_ready` |
| `failed` | It was lost and the runtime will ask the carrier for it again |
| `unavailable` | The carrier did not give it and will not be asked again. Print it from the carrier's own site |
| `purged` | Deleted after 90 days |

- **Files are kept for 90 days.** Save your own copy when you get them.
- Use the document's `format` for the file type. When a PDF could not be made,
  the label is a `gif`.

## Void a shipment

`POST /v1/shipping/shipments/{shipment_id}/void` with `tenant_id` and a new
`idempotency_key` voids the whole shipment, not one parcel.

- `voided`: done.
- `voiding` (HTTP `202`): read the shipment again shortly.
- `created` with an `error`: the void did not happen and the label is still
  valid. `error` says why.
- `void_uncertain`: the carrier did not confirm it. Void it again with a new
  `idempotency_key`; a second void does no harm.

## Tracking

Reading tracking never asks the carrier. You get what we hold, and each parcel's
`next_check_at` says when the runtime asks the carrier next: about every 4 hours
while the parcel moves, every hour on delivery day, once a day before pickup, and
never after delivery. Read as often as you like; it does not make the answer
newer.

- `GET /v1/shipping/shipments/{shipment_id}/tracking`: every parcel of a
  shipment. They are followed as soon as the label is bought.
- `POST /v1/shipping/trackers`: follow a parcel you did not create here, by its
  tracking number. The first answer comes within about five minutes. The number
  is not checked: one the carrier does not know stays `unknown` and is dropped
  after 30 days without news. There is no call to stop following a parcel.
- `GET /v1/shipping/tracking?connection_id=…&tracking_number=…`: that parcel.

`status` is `label_created`, `in_transit`, `out_for_delivery`, `delivered`,
`available_for_pickup`, `exception`, `returned`, `cancelled` or `unknown`.
`finished: true` means it is no longer checked: it was delivered, returned or
cancelled, or the carrier said nothing new for 30 days.

## Webhooks

All `shipping.*` events are opt-in: list them on your webhook. They carry ids and
codes only, so read the shipment for the rest. See the
[webhook guide](webhooks.md) for signatures and retries.

| Event | When |
|---|---|
| `shipping.shipment.created` | The label was bought, also when that is only found out later |
| `shipping.shipment.failed` | Nothing was bought |
| `shipping.shipment.uncertain` | The carrier's answer was lost |
| `shipping.shipment.voided` | The void is confirmed |
| `shipping.shipment.void_failed` | The void did not happen, and the label is still valid |
| `shipping.shipment.void_uncertain` | The void's answer was lost |
| `shipping.shipment.duplicate_found` | A lost shipment was made after all, beside its `retry_shipment_id` |
| `shipping.tracking.updated` | A shipment or followed parcel has a new status |

Deliveries can arrive out of order: keep the tracking status with the newest
`occurred_at`. In Laravel, listen for `ShippingShipmentChanged` (`$change`,
`$shipmentId`, `$errorCode`) and `ShippingTrackingUpdated` (`$status`,
`$shipmentId` or `$trackingNumber`).

Shipments are not in the [activity log](accounting-erp-screens.md#7-integration-activity-log):
it shows when a carrier account is connected or needs a new sign-in, and
accounting operations.

## Errors

A refused request is a problem+json with a `code`. A shipment that did not work
carries the code in its `error`, and a connection that gave no rates has it in
`errors[]`. The SDKs give the decision: `decision()` on the exception,
`Shipping::decisionFor()` for a shipment. The exception's message holds only the
HTTP status and the code, so that no carrier text or address ends up in your logs
by accident. The reason in words is the problem's `title`:
`$e->problem['title']` in PHP, `error.problem?.title` in TypeScript and
`error.problem["title"]` in Python.

| Code | Decision | What to do |
|---|---|---|
| `shipping.invalid_field` | `fix_request` | Fix the field that the problem's `title` names (in `errors[]` of rates: its `message`). The carrier was not called |
| `shipping.unsupported_field` | `fix_request` | Leave the named field out: this carrier cannot take it |
| `shipping.carrier_refused` | `fix_request` | The problem's `title`, or the shipment's `error.message`, holds the carrier's own words. Fix the request; a shipment needs a new `idempotency_key` |
| `shipping.account_mismatch` | `fix_request` | Leave `shipper_account` out, or name the connection's own account |
| `shipping.connection_not_found` | `fix_request` | Use one of the tenant's own carrier connections |
| `shipping.shipment_not_found` | `fix_request` | Check the shipment id and the tenant |
| `shipping.tracker_not_found` | `fix_request` | Follow the parcel on this connection first |
| `shipping.document_not_found` | `fix_request` | Use an id from the shipment's `documents` |
| `shipping.rate_not_found` | `fix_request` | Rates are kept for 24 hours. Ask again, or name the `service` |
| `shipping.rate_mismatch` | `fix_request` | The rate was for another shipment. Ask for this shipment's rates |
| `shipping.idempotency_conflict` | `fix_request` | The key was used for another request. Use a new key for a new request |
| `shipping.not_voidable` | `fix_request` | Only a `created` or `void_uncertain` shipment can be voided |
| `shipping.connection_not_active` | `fix_setup` | Ask the customer to reconnect the carrier account |
| `shipping.reconnect_required` | `fix_setup` | The same. Nothing was sent; use a new `idempotency_key` after it |
| `shipping.carrier_auth_failed` | `fix_setup` | The carrier refused the sign-in. Reconnect if it continues |
| `shipping.account_changed` | `fix_setup` | The connection now uses another carrier account than this shipment's. Reconnect the first one |
| `shipping.connection_read_only` | `fix_setup` | Allow writes on the connection |
| `shipping.state_unavailable` | `retry_same_request` | Send the same request again, with the same `idempotency_key` |
| `shipping.rate_limited`, `shipping.carrier_rate_limited` | `retry_same_request` | Wait a minute |
| `shipping.carrier_unavailable`, `shipping.carrier_answer_unreadable` | `retry_same_request` | Ask again later. Nothing was done |
| `shipping.document_not_ready` | `retry_same_request` | Ask again later |
| `shipping.not_sent`, `shipping.connection_busy` | `review_and_resubmit` | Nothing was sent. Send it again with a new `idempotency_key` |
| `shipping.request_changed` | `review_and_resubmit` | Nothing was sent. Read the shipment, then send it again with a new key |
| `shipping.void_uncertain` | `review_and_resubmit` | Void it again with a new key |
| `shipping.create_uncertain`, `shipping.answer_unconfirmed` | `stop_and_reconcile` | See [A lost answer](#a-lost-answer) |
| `shipping.retry_of_not_retryable` | `stop_and_reconcile` | `retry_of` must name an `uncertain` shipment of this connection. Read it: its label may exist now |
| `shipping.already_retried` | `stop_and_reconcile` | It was shipped again already. Read the shipment that the problem's `title` names |
| `shipping.document_purged`, `shipping.document_unavailable` | `do_not_sync` | The file will not come back. Use your own copy, or the carrier's site |
| `shipping.provider_unavailable`, `shipping.operation_disabled` | `ask_operator` | This carrier or action is switched off for your app |
| `shipping.platform_refused` | `ask_operator` | The carrier refused our access, not the customer's. Reconnecting does not help |
| `shipping.command_mismatch`, `shipping.invalid_carrier_reference` | `ask_operator` | Contact support with the id |

## Privacy and retention

- Names, companies, streets, phones and emails are removed from a shipment 180
  days after it was made (`redacted: true`). City, province, postal code and
  country stay.
- Label files are deleted after 90 days.
- Webhooks and jobs carry no address.
- Do not put personal data in `metadata`, `references` or `external_ref`.

## SDK versions

`Shipping` comes with 1.22.0 of the PHP SDK and the Laravel package, and with
0.2.0 of the TypeScript and Python SDKs. Those two are not published yet: until
then, use PHP or call the API directly.
