# Lane N → Lane J — the client-side rows, and the three server changes the app can now use

**Why this file exists in THIS repository.** Lane J's register,
`docs/development/LANE-J-BACKEND-CONTRACT-REQUESTS.md`, lives in the **app** repository
(`StoreSyria_app98`), which this lane may read and **must not write**. Everything below is written
to be folded into it verbatim, section by section; until it is, this file is the server-side record
so that nothing lives only in a controller docblock. Nothing here is a request to the server: the
server half of each row is already implemented and tested on `claude/p-n-apicontract`.

Every citation is a **method or a symbol**, never a line number.

---

## N-C1 · The 404 ↔ `deviceOnly` row — **CLOSED CLIENT-SIDE, and it left an obligation on the server**

**For Lane J §1 (`P02-K12`).**

The row as it was reported by the server lane: the implemented
`POST api/admin/notification/mark-as-read` answers **404** for an absent row, an unparseable id and
a row of a type or tenant the caller may not read — which is what §1 asks for — while the app read
**404 alone** as *"this server does not have the endpoint"* and stopped writing read state for the
rest of the session.

**That half is already fixed in the app, and the server lane's own docblock was stale about it.**
Measured by reading the app repository on 2026-12-06:

| app symbol | what it now does |
|---|---|
| `NotificationReadState.supportAfterFailure(current, reason, {required carriedApiEnvelope})` | latches `NotificationReadSupport.deviceOnly` only when `FailureReason.notFound` arrives **and** `carriedApiEnvelope` is false |
| `apiEnvelopePresent(body)` (`lib/network/result.dart`) | whitelists a recognised `status` / `success` key; an empty body, a proxy's HTML page, a JSON array and Laravel's own `{"message":"The route … could not be found."}` are all routing answers by default |
| `Failure.carriedApiEnvelope` | set by the network layer only where a body parsed, so a transport fault cannot look like a routing answer |

So a stale notification id now costs **one row**, not the session — and the two readings of 404 are
no longer a disagreement.

**WHAT IT LEAVES ON THE SERVER, WHICH IS NEW AND IS NOW PINNED.** The app's discriminator is the
**body**, not the status code. This door's 404 must carry the `ApiResponser` envelope.
`MerchantNotificationController::apiMarkRead()` answers through `ApiResponser::error(…, 404)`, which
emits `{status: 0, …}`; an `abort(404)` or a `noContent(404)` in its place would be the same status
code, would satisfy every status-code assertion already in
`tests/Feature/Security/NotificationReadStateApiDoorTest`, and would turn server-backed read state
off for a whole session in the shipped app — silently.

That requirement is now asserted by **reason** rather than by status code in
`tests/Contract/NotificationRefusalCarriesTheApiEnvelopeContractTest`, across all three ways this
door reaches 404, with a positive control. Verified red on exactly the `abort(404)` substitution.

**Nothing is asked of Lane J here** beyond recording the row as closed and keeping the envelope
requirement visible on the server side, which is where it can be broken.

---

## N-C2 · Brand and label: **two new routes, two keys on create, two keys on update** — ready for the app

**For Lane J, as a new section.** The app's `ProductModel.fromJson()` already parses `brand_id` and
`label_id` and `toJson()` already posts them; before this lane the create door discarded both and
there was no way to list the merchant's brands or labels, so the app could show the merchant nothing
to choose from. Three changes, all additive:

```
GET   api/admin/productbrandlist?store_id=<id>
      success  {"status": 1, "data": [{"id","name","slug","logo","status","is_popular"}, …]}
      empty    {"status": 1, "data": []}            (an empty catalogue is NOT a refusal)
      refusals 403 — no access to that store, or no `Manage Product Brand`

GET   api/admin/productlabellist?store_id=<id>
      success  {"status": 1, "data": [{"id","name","slug","status"}, …]}
      refusals 403 — no access to that store, or no `Manage Product Label`
```

`product_labels` carries no `logo` and no `is_popular` column — checked against the table, not
inferred from the brand row — so the label row is three keys and not five. Rows are ordered by
`name`. A **disabled** brand is listed with its `status` rather than hidden, so the picker can show
it as unavailable instead of losing a product's current brand from the list.

```
POST  api/admin/addproduct      + optional brand_id, label_id
POST  api/admin/updateproduct   + optional brand_id, label_id
      refusal  HTTP 200 {"status": 0, "data": {"message": "Brand not found." | "Label not found."}}
```

**THE RULE THE CLIENT MUST KNOW, because it is the difference between an edit and a data loss:**

| what the client sends | what the server stores |
|---|---|
| no `brand_id` key at all | **keeps** whatever is stored — an older build cannot blank a brand |
| `brand_id` present and empty (`""`, or the four characters `null`) | **clears** it |
| `brand_id` present and owned by this tenant | stores it |
| `brand_id` present and another tenant's, or unparseable | **refuses the whole save**; nothing is written |

`App\Support\Commerce\ProductTaxonomyOwnership::wasPosted()` is the presence test and
`::brandId()` / `::labelId()` the ownership one; both are shared by the admin API's create and
update doors and by the two web writers, so the four surfaces cannot drift.

Two notes the app may rely on:

- **One message for "another tenant's" and "does not exist".** Deliberate: a separate wording would
  make the door an existence oracle over every tenant's brand ids. The client cannot distinguish
  them and should not try.
- **A brand stamped with the merchant's OTHER store is valid.** `AddProductBrand` stamps
  `store_id = users.current_store`, which is not required to equal the `store_id` in the request, so
  the server vouches a posted id against **every store of that tenant**. A client-side filter keyed
  on one `store_id` would hide brands the merchant legitimately owns.

---

## N-C3 · Two paths that answered **401** to a non-merchant token now answer **403**

**For Lane J, beside the §1 note on the 401-forces-logout hazard.** Under an explicit owner ruling,
`GET api/admin/customer/orders` (`Api\DashboardController::getCustomerOrdersApi()`) and
`GET api/admin/Top_orders` (`::Top_orders()`) now answer **403** with the body unchanged in kind
where they previously answered 401.

**The direction matters: this REMOVES a 401, it does not add one.** Both are reached with a valid
bearer token whose owner is a `Customer` or a `DeliveryBoy` — `custom.auth` authenticates the token
and logs its owner into the guard matching the **tokenable class**, so `auth()->user()` (the default
`web` guard) is null for a fully authenticated non-merchant. The old 401 made the shipped app's
global handler force a logout. No merchant token reaches that limb; a request carrying **no** token
still gets `custom.auth`'s own 401, which is correct and unchanged. Pinned in both directions by
`tests/Feature/Security/NonUserTokenIsRefusedWithoutAForcedLogoutTest`.

**Not closed, and not a client row:** seventeen sibling handlers in the same controller still answer
401 on the identical limb. They were censused with a real token rather than swept, and they are an
owner decision because each one changes a status code a shipped client already sees.

---

## Status

| row | server | client | where it is enforced |
|---|---|---|---|
| N-C1 envelope on a 404 | done | **already done in the app** | `NotificationRefusalCarriesTheApiEnvelopeContractTest` |
| N-C2 brand and label | done | not started | `ProductTaxonomyContractTest`, `ProductTaxonomyApiDoorTest`, `AdminApiProductTaxonomyUpdateTest` |
| N-C3 403 instead of 401 | done | nothing to do | `NonUserTokenIsRefusedWithoutAForcedLogoutTest` |

**Fold into `StoreSyria_app98/docs/development/LANE-J-BACKEND-CONTRACT-REQUESTS.md` at integration.**
This file is not a second plan tree: it holds only cross-repo rows, and the ledger stays
authoritative for status.
