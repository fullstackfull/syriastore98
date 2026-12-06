# `INV-002` — the stock-holds admin API: the contract repo B has to read

**Status:** built and tested on the server side (2026-12-06). **Nothing in repo B
(`StoreSyria_app98`) has been changed by this slice** — this document is the specification the
Flutter lane needs, written because the admin app is a separate repository.

**Pinned by** `tests/Contract/Inv002StockHoldsApiContractTest` (12 cases, 141 assertions, covering
all three doors' key lists), `tests/Feature/Commerce/Inv002StockHoldApiDoorTest` (29 cases, 225
assertions), `tests/Feature/Commerce/Inv002StockHoldReleaseDoorTest` (23 cases, 178 assertions) and
`tests/Feature/Commerce/Inv002StockHoldPlaceDoorTest` (22 cases, 188 assertions). If a key, a type
or a refusal shape in this document is wrong, one of those four is red — the document is not the
authority on its own. **The counts in this paragraph are not themselves asserted by anything, so
re-measure rather than quote them;** they are here to say which files to run, and the file NAMES are
the part that matters.

**Sections 1–5 are the READ door (`GET`); section 6 is the release door
(`POST .../{hold}/release`); section 7 is the place door (`POST api/admin/stock-holds`).** All three
are methods on one controller, which is why the tenancy resolution, the permission pair and the
refusal vocabulary each have exactly one copy.

---

## 1. Why the endpoint exists, in one paragraph

`held`, `available` and `over_committed` occur **zero** times in `Api\DashboardController`. The admin
API publishes `products.product_stock` and nothing else, so from the day the merchant web screen for
stock holds shipped, a store with holds shows one number in the browser and a **larger** one in the
app. The merchant's conclusion is that the smaller figure is broken. Sections 1–5 are the read that closes
that divergence; §6 and §7 are the write doors that let the merchant act on what it shows, because a phone
that can display a problem and not fix it is half a feature.

**It is additive.** No existing route, key, value or failure shape changed. Nothing installed calls
it, so no installed copy can regress on it.

---

## 2. The request

```
GET /api/admin/stock-holds
Authorization: Bearer <token>
```

| parameter | required | meaning |
|---|---|---|
| `store_id` | no (yes for the platform operator) | A **selector** among the stores the authenticated principal owns. Outside that set it resolves nothing and the call is refused. Omitted, the server uses the merchant's own `users.current_store` when they own it, or their single store when they have exactly one. |
| `product_id` | no | One product: its own line **plus a line per variant**. Omitted, the lines are the ones that actually have live holds — which is the question the screen asks. |
| `limit` | no | Live holds to return, 1–100, default 50. |
| `lang` | no | The **device's** language (`ar`, `en`, `ar-SY`, …). Send it: the server cannot know what the user set the app to. Omitted, the merchant's `users.language` is used. |

There is no `variant_id` parameter, deliberately: a named product publishes its variants' lines, so
there is one fewer identifier to confine.

---

## 3. The response

`status: 1`, HTTP 200.

**One vendor quirk, named so the example below is not read as exhaustive:** `ApiResponser::success()`
merges a top-level `"max_price": 0` into every response it builds, because its `isset($max_price)`
test is true for the parameter's own default. It is meaningless here and it is present on every
`api/admin/*` success envelope in this application, so repo B already ignores it. It is NOT part of
this contract and nothing should read it.


```json
{
  "status": 1,
  "message": "stock holds",
  "data": {
    "ledger_installed": true,
    "store_id": 7,
    "locale": "ar",
    "holds": [
      {
        "id": 41,
        "line_key": "118:0",
        "product_id": 118,
        "variant_id": 0,
        "name": "Kettle",
        "quantity": 5,
        "holder_type": "order_fulfilment",
        "holder_type_label": "طلب في انتظار التنفيذ",
        "holder_id": "order-9001",
        "expires_at": "2026-12-09 00:00:00",
        "note": "Collecting Friday"
      }
    ],
    "holds_count": 1,
    "lines": [
      {
        "line_key": "118:0",
        "product_id": 118,
        "variant_id": 0,
        "name": "Kettle",
        "recorded": 2,
        "available": 0,
        "held": 5,
        "over_committed": 3,
        "reserved": 0,
        "on_hand": 2,
        "undetermined_orders": 0,
        "tracked": true,
        "exists": true,
        "reserved_agrees": true,
        "held_agrees": true,
        "over_committed_sentence": "عدد الوحدات الموعودة يزيد بـ 3 عمّا تملكه الآن. أفرِج عن حجز أو استلم مخزوناً إضافياً."
      }
    ],
    "over_committed_lines": 1,
    "over_committed_units": 3,
    "lines_truncated": false
  }
}
```

### 3.1 The nine figures, and what each one means on a screen

| key | type | meaning |
|---|---|---|
| `recorded` | int | `products.product_stock` / `product_variants.stock` **exactly as stored**. CAN BE NEGATIVE, and the negative is kept on purpose: it is the merchant's only signal that the shop oversold. It is also the only figure the sale gate reads. |
| `available` | int | `max(0, recorded - held)` — what may still be promised. **CLAMPS AT ZERO.** |
| `held` | int | Units promised through the hold ledger. |
| `over_committed` | int | How many units are promised **beyond** what is now recorded. **Read this with `available`, always** (see §3.2). |
| `reserved` | int | Units on orders that already took stock and whose goods provably have not left. A **floor**, not an exact figure. |
| `on_hand` | int | `recorded + reserved` — the units physically in the shop. It does **not** subtract `held`, because a hold is a promise and the goods are still standing there. |
| `undetermined_orders` | int | Orders whose shipping position cannot be determined, so their units are in neither `reserved` nor the floor. **If this is non-zero, `reserved` is a floor and the UI should say so** rather than printing it as exact. |
| `tracked` | bool | Whether this row counts stock at all. A product with `track_stock` off has figures that mean nothing. |
| `exists` | bool | Whether the row exists in this store. `false` with all-zero figures means "no such row here", not "zero stock". |

### 3.2 `available` is silent — this is the one behaviour to get right

`available` clamps, so **"0 free" and "nothing is promised" are the same reading.** A screen that
shows `available` alone cannot distinguish them, and that is precisely the confusion this endpoint
exists to end.

So: **whenever `over_committed > 0`, show `over_committed_sentence`.** It is already translated into
the response's `locale` and it is the *same sentence the web screen prints*, so the two clients
explain one situation identically. When `over_committed == 0` the key is **`null`** — not `""`, and
not absent — so a null check is all that is needed and there is no empty banner to guard against.

`over_committed_lines` and `over_committed_units` are aggregates **over the lines in this response
only**. They are there so a screen can badge without re-deriving anything. **Do not add them across
requests** and do not treat either as a store total.

### 3.3 `holder_type` vs `holder_type_label`

`holder_type` is the **stable machine string** and is never translated:
`merchant_commitment`, `order_fulfilment`, `cart_line`, `unpaid_order`. Round-trip **this** value if
a release endpoint is ever added; a client that sent back the label would name a holder type that
exists in no vocabulary. `holder_type_label` is display text in the response's `locale`.

### 3.4 Honesty keys that should reach the UI rather than be dropped

| key | what it tells the app |
|---|---|
| `ledger_installed` | `false` means **this installation cannot hold anything** — a different fact from "nothing is held", and today the production state. Say "not available on this store" rather than showing an empty table with no explanation. |
| `reserved_agrees`, `held_agrees` | `false` means the figure's two independent readers disagree. Rare and worth surfacing quietly; do not pick a number. |
| `lines_truncated` | `true` means more lines exist than were returned; ask narrower (`product_id`) rather than paging blind. |

`expires_at` is a plain SQL datetime string — `YYYY-MM-DD HH:MM:SS`, **no `T`, no `Z`, no offset**.
Measured and pinned by pattern in the contract test, because a client written against an ISO-8601
`Z` form throws on every row. It is never null on a live hold: expiry is what makes a hold end
without a cron, so a row with a null expiry is treated as expired and is not returned at all.
`note` is a string or **null**, never `""`.
| `undetermined_orders` | see §3.1 — `reserved` is a floor when this is non-zero. |
| `exists` | `false` means the product row is **gone** while its holds remain — the ledger joins nothing, so deleting a product leaves its promises behind and the merchant must still see them. `name` then falls back to the `line_key`. **Check this before printing `over_committed_sentence`**: on a deleted product `over_committed` equals the whole held quantity, and the sentence would tell the merchant to receive stock for something that no longer exists. |

### 3.5 `lines` and `holds` are JSON **arrays**

Always arrays, never objects, even when the only line is for product id `0`-adjacent keys. The line
key travels **inside** each entry as `line_key` (`"<product_id>:<variant_id>"`, variant `0` for a
simple product). This is deliberate: a payload keyed by line key would serialise as a JSON array or
a JSON object depending on which rows happened to be present.

---

## 4. Refusals — and the one rule that must not be broken

**Every refusal is HTTP 200 with `status: 0` and a human sentence in `message`. There is no 401 from
the handler, on any path.** The app force-clears its session on any 401, so a refusal that answered
401 would log a merchant out of the whole app because a driver's token touched a stock endpoint.
The only 401 on this path is `custom.auth`'s, for a missing or invalid bearer token, which is the
same contract every other `api/admin/*` route already has.

| `message` | cause |
|---|---|
| `You do not have permission to perform this action.` | The principal is not a `User` (a shopper's or a driver's token), or lacks `Manage Products`. |
| `No store is selected.` | No store resolved: the `store_id` is outside the principal's own stores, or none was sent and none could be derived. |
| `Product not found.` | `product_id` names no row at all. |
| `That product belongs to another store.` | `product_id` names a row in another tenant's catalogue. |

The last two are **different sentences on purpose**: both are HTTP 200 with `status: 0`, so the
status can say neither, and sending a merchant to look for a product that is sitting in somebody
else's shop is a worse answer than telling them.

---

## 5. What repo B needs to do

1. A response model over §3 — the keys and types are pinned by the contract test, so a Dart model
   written against this document will not drift silently.
2. On the stock / product detail screen: `recorded`, `available`, `held`, and
   **`over_committed_sentence` whenever `over_committed > 0`**.
3. A holds list from `holds`: name, quantity, `holder_type_label`, `holder_id`, `expires_at`, `note`.
4. Send `lang` with the device's locale; render RTL for `ar`.
5. Handle `ledger_installed == false` as "not available here", not as an empty list.
6. **No new 401 handling is needed**, and none should be added: refusals arrive as `status: 0`.

---

## 6. `POST api/admin/stock-holds/{hold}/release` — the release door

**Added 2026-12-06.** An earlier version of this document said there was no release-over-API door
and that one must not be inferred. There is one now, and this section is it. Pinned by
`tests/Contract/Inv002StockHoldsApiContractTest` and
`tests/Feature/Commerce/Inv002StockHoldReleaseDoorTest` (23 cases).

    POST api/admin/stock-holds/{hold}/release
    Authorization: Bearer <merchant token>
    optional query: store_id, lang   (read exactly as the GET door reads them)

`{hold}` is the `id` of a hold from the GET door's `holds[]`. **Permission: `Edit Products`** — the
write half of the pair, narrower than the read door's `Manage Products`, so a merchant who may look
at the ledger is not automatically allowed to empty it.

### 6.1 A second release is a SUCCESS, not an error — the one behaviour to get right

A double-tap on a phone is the ordinary case. A retry answers **`status: 1`** with the **same key
set**, `released: false`, `already_released: true` and the EARLIER `released_at`. Do not show a red
banner, do not retry-with-backoff into an error state, and do not treat it as a conflict.

| | first call | retry |
|---|---|---|
| `status` | 1 | **1** |
| `data.released` | `true` | `false` |
| `data.already_released` | `false` | `true` |
| `data.released_at` | this call's stamp | **the same stamp, unchanged** |
| `message` | `Stock released.` | `That reservation had already ended.` |

Exactly one of `released` / `already_released` is true; they are complements, guaranteed by
`UNIQUE (store_id, holder_type, holder_id, line_key)` on the ledger. **There is no idempotency
header and none is accepted** — the key is the row's own `released_at`, which the server owns. Do
not invent one; a client-supplied key would be ignored.

### 6.2 The response

```json
{
  "max_price": 0,
  "status": 1,
  "message": "Stock released.",
  "data": {
    "ledger_installed": true,
    "store_id": 12,
    "locale": "en",
    "hold": {
      "id": 41,
      "line_key": "88:0",
      "product_id": 88,
      "variant_id": 0,
      "name": "Electric kettle",
      "quantity": 5,
      "holder_type": "order_fulfilment",
      "holder_type_label": "An order waiting to be fulfilled",
      "holder_id": "order-9001",
      "expires_at": "2026-12-09 00:00:00",
      "note": "Collecting Friday"
    },
    "released": true,
    "already_released": false,
    "released_at": "2026-12-06 11:42:03",
    "line": {
      "line_key": "88:0", "product_id": 88, "variant_id": 0, "name": "Electric kettle",
      "recorded": 2, "available": 2, "held": 0, "over_committed": 0,
      "reserved": 0, "on_hand": 2, "undetermined_orders": 0,
      "tracked": true, "exists": true,
      "reserved_agrees": true, "held_agrees": true,
      "over_committed_sentence": null
    }
  }
}
```

**`hold` and `line` are the SAME shapes the GET door publishes** — asserted against the same two
constants in the contract test. One Dart model for a hold and one for a line, whichever door
answered. `released_at` is the same format as `expires_at` (`Y-m-d H:i:s`), so one parser.

**`line` is the REFRESHED line, computed after the write**, so the screen can repaint without a
second GET — and `available` never arrives without `over_committed` beside it. Releasing is what
*fixes* an over-commitment, so on a store that was over-committed `over_committed` drops and
`over_committed_sentence` becomes `null`; show that immediately rather than leaving the old warning
on screen.

### 6.3 Refusals

Same rule as the read door: **every refusal is HTTP 200 with `status: 0` and `data: []`. Never a
401.** No new 401 handling, and none should be added.

| `message` | what happened | what the app should do |
|---|---|---|
| `You do not have permission to perform this action.` | not `Edit Products`, or not a panel principal at all | hide the release button for this user |
| `No store is selected.` | no store resolved, or a `store_id` outside the caller's own | ask which store; never retry with another id |
| `Reserved stock is not available on this installation.` | the ledger table is absent | hide the whole holds feature |
| `That reservation no longer exists.` | no row with that id anywhere | refresh the list |
| `That reservation is not in your store.` | the row exists in **another** tenant | refresh the list; this is not a retryable error |

The last two are different sentences on purpose, for the same reason as the product refusals in §4.

### 6.4 What repo B needs to do for the release door

1. A Release action on each row of the holds list, behind `Edit Products` if the app knows the
   caller's abilities; otherwise let the refusal hide it.
2. **Treat `already_released: true` as a success.** Show `message`, refresh the row, and keep
   `released_at` as the time it ended.
3. Replace the row's figures from `data.line` rather than re-fetching the whole list.
4. Send `holder_type` back untouched if any future endpoint asks for it — it is the stable machine
   value; `holder_type_label` is display-only and is translated.

---

## 7. `POST api/admin/stock-holds` — the place door

```
POST api/admin/stock-holds
Authorization: Bearer <token>        (custom.auth, as both other doors)
```

**`POST` and `GET` on this one URI are two routes and neither replaces the other.** Laravel's
replacement rule is per method+URI, so the read door's `GET` is untouched by this declaration —
asserted in both directions by
`Inv002StockHoldPlaceDoorTest::test_both_doors_on_this_uri_survive_with_their_own_actions_and_middleware`,
because a `Route::any` here *would* have swallowed the read door silently.

### 7.1 The request

| field | type | required | notes |
|---|---|---|---|
| `product_id` | integer | yes | must be a product **in the caller's own store** |
| `variant_id` | integer | no | `0` or absent means the product itself; otherwise must belong to that product |
| `quantity` | integer ≥ 1 | yes | must be ≤ the line's current `available` |
| `holder_type` | string | yes | **only `merchant_commitment` or `order_fulfilment`** |
| `holder_id` | string, 1–64 | yes | the merchant's own reference for what the units are for |
| `expires_at` | `YYYY-MM-DD` | yes | stored as the **end** of that day; at most `StockHolds::MAX_DAYS` ahead |
| `note` | string | no | trimmed and bounded to 191 characters by the server |

`store_id` is accepted **only as a query parameter and only from the platform operator**, exactly as
on the read door. A `store_id` in the BODY selects nothing:
`Inv002StockHoldPlaceDoorTest::test_a_store_id_in_the_body_cannot_select_a_store` drives the two
outcomes so that they are opposite rather than merely both-successful.

**`cart_line` and `unpaid_order` are refused here even though `StockHolds::place()` accepts them.**
Those belong to a shopper-side producer that does not exist yet; letting a merchant mint one would
mean a cart event later releasing a promise out from under them. The narrowing is a property of the
door, not of the service — `StockHolds::MERCHANT_HOLDER_TYPES` is the list.

### 7.2 The response

`data` carries five keys, and `hold` and `line` are the **same two shapes all three doors publish**:

```json
{
  "status": 1,
  "message": "Stock reserved.",
  "data": {
    "ledger_installed": true,
    "store_id": 7,
    "locale": "en",
    "hold": { "id": 41, "line_key": "…", "product_id": 12, "variant_id": 0, "name": "…",
              "quantity": 4, "holder_type": "merchant_commitment",
              "holder_type_label": "A promise I have made to a customer",
              "holder_id": "walk-in-204", "expires_at": "2026-12-11 23:59:59", "note": null },
    "line": { "…the sixteen keys of §3…" }
  }
}
```

Two consequences for repo B, both of them reasons not to echo the request back:

1. **`hold.id` is the one value the client cannot derive**, and it is what a later release call needs.
   A response without it would force a list request between placing and releasing.
2. **`hold.expires_at` is the STORED value, not the string sent.** A `2026-12-11` becomes
   `2026-12-11 23:59:59`, in the same format the read door uses, so one parser serves all three
   doors. Pinned by `test_the_response_reports_the_stored_expiry_and_not_the_string_sent`.

`line` arrives with the write so the row can be repainted without a second call — and so `available`
is never published without `over_committed` beside it (§3.2).

### 7.3 Re-confirming the same promise amends one row

`product_stock_holds` carries `UNIQUE (store_id, holder_type, holder_id, line_key)` and
`StockHolds::place()` is an `updateOrInsert` on exactly those columns. So a merchant tapping twice
**amends** the hold; the second response is a SUCCESS carrying the SAME `hold.id` and the amended
quantity.

**A client that read a second success as a second hold would double-count its own promises.** Pinned
by `Inv002StockHoldsApiContractTest::test_re_confirming_the_same_promise_answers_the_same_row`,
which asserts the row count as well as the figure, because a `held` of 6 is also what a second row
of 2 would have produced.

### 7.4 Refusals — nine reasons, nine sentences

Every one is HTTP **200** with `status: 0`, as everywhere else in this API, so **the sentence is the
only thing that distinguishes them** and they are asserted mutually distinct rather than merely
non-empty.

| sentence | means | what the app should do |
|---|---|---|
| `You do not have permission to perform this action.` | not `Edit Products`, or not a panel principal | hide the Reserve action |
| `No store is selected.` | no store resolved, or a `store_id` outside the caller's own | ask which store |
| `Choose what the units are being held for.` | `holder_type` missing, unknown, **or one of the two the merchant may not place** | re-present the two choices |
| `Give a product, a quantity and what the units are for.` | a required field missing or unusable | field-level validation |
| `That product no longer exists.` | no such product | refresh the catalogue |
| `That product is not in your store.` | the product belongs to another tenant | refresh; not retryable |
| `That option does not belong to that product.` | `variant_id` is not that product's | re-present the options |
| `You do not have that many units free to reserve.` | `quantity` exceeds the line's `available` | show `available` from the read door |
| `Say when the reservation ends.` | no usable `expires_at` | require the date |
| `Choose a date that has not already passed.` | expiry in the past | require a future date |
| `A reservation cannot be kept that long.` | beyond `StockHolds::MAX_DAYS` | show the ceiling |

Two pairs share a sentence **on purpose**, because a merchant acts identically on either: the two
holder-type reasons, and the two malformed ones. They are asserted equal as pairs and excluded from
the distinctness set rather than silently inflating the count.

**A tenth reason exists and cannot be driven here.** `Reserved stock is not available on this
installation.` fires only when `product_stock_holds` is absent; the migration always runs in this
suite, so no request can reach that branch. What is asserted instead is that the branch exists,
comes first, and has its own sentence in the one vocabulary —
`test_the_ledger_absent_refusal_is_not_drivable_here` says so by name rather than covering nine
quietly.

**Every refusal writes nothing.** Asserted against the raw table, not the status, because a 200 with
`status: 0` and a row in `product_stock_holds` would be a refusal that reserved the stock anyway.

### 7.5 What repo B needs to do for the place door

1. A Reserve action on a product line, behind `Edit Products`; let the refusal hide it otherwise.
2. Offer **only** the two merchant holder types, by their `holder_type_label`, and send the
   `holder_type` machine value.
3. Bound `quantity` in the UI by the line's `available` from the read door — but **treat the server's
   refusal as authoritative**, since another writer may have taken the headroom in between.
4. Treat a repeat of the same `holder_type` + `holder_id` + line as an AMENDMENT, and key the local
   row on the returned `hold.id`.
5. Parse `hold.expires_at` with the same parser as the read door's.

### 7.6 Concurrency: this door adds no transaction, deliberately

`StockHolds::place()` already owns the only transaction, and inside it the product row is
**locked first** and the other holds summed **plain afterwards** — the ordering that is sound under
InnoDB's REPEATABLE READ, because a locking read sees the latest committed version while a plain
read answers the snapshot pinned by the transaction's first consistent read.

**An outer `DB::transaction()` in this controller would turn that into a savepoint** and let any
plain read here pin the snapshot *before* the lock — the shape measured writing 8 redemptions of a
coupon capped at 1, i.e. worse than no guard at all. So the controller opens no transaction and takes
no lock, and because `lockForUpdate()` compiles to **nothing** on SQLite, no test in this suite could
ever fail for it: the property is held by a source census,
`test_the_handler_opens_no_transaction_of_its_own`, which forbids the four spellings in the
controller *and* requires the lock to still be in the service.

The engine-level evidence is `tests/Support/Security/bin/verify-inv002-stock-holds-on-mysql.php`
§G1–G3, which drives concurrent placements against a real MariaDB. It is not duplicated for this
door, because the door adds no new decision resting on a count — it forwards one.

---

### What is NOT in this slice

**The shopper-side holder types are not placeable from anywhere yet.** `cart_line` and
`unpaid_order` exist in `StockHolds::HOLDER_TYPES` for a producer that has not been built; no door
admits them.

**Nothing in any of the three doors can make or break a sale.** `products.product_stock` remains the single
authoritative sellable total and `ProductStockService`'s conditional UPDATE remains the only gate
that decides whether a sale proceeds; neither reads the ledger. The worst a mistaken release can do
is make the shop look *less* committed than it is, which the merchant fixes by placing the hold
again.
