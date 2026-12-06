# `INV-002` — `GET api/admin/stock-holds`: the contract repo B has to read

**Status:** built and tested on the server side (2026-12-06). **Nothing in repo B
(`StoreSyria_app98`) has been changed by this slice** — this document is the specification the
Flutter lane needs, written because the admin app is a separate repository.

**Pinned by** `tests/Contract/Inv002StockHoldsApiContractTest` (6 cases, 67 assertions) and
`tests/Feature/Commerce/Inv002StockHoldApiDoorTest` (29 cases, 223 assertions). If a key, a type or
a refusal shape in this document is wrong, one of those two is red — the document is not the
authority on its own.

---

## 1. Why the endpoint exists, in one paragraph

`held`, `available` and `over_committed` occur **zero** times in `Api\DashboardController`. The admin
API publishes `products.product_stock` and nothing else, so from the day the merchant web screen for
stock holds shipped, a store with holds shows one number in the browser and a **larger** one in the
app. The merchant's conclusion is that the smaller figure is broken. This endpoint is the read that
closes that divergence.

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

### What is NOT in this slice

**There is no release-over-API write door.** Releasing a promise is a write with its own refusal
set and belongs behind `Edit Products`; the merchant web screen already offers it
(`POST stock-hold/{hold}/release`). If the app needs it, it is a separate slice and a separate
contract — do not infer one from this document.

Placing a hold from the app is likewise not here.
