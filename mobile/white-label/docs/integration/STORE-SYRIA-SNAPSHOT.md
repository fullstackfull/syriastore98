# Store Syria Snapshot

The reference snapshot of the Store Syria backend that every statement in `docs/integration/` is measured against. Store Syria is **read-only** for this project and its API is a **moving target**; this file lets any future session detect drift and regenerate the compatibility report instead of trusting stale conclusions.

## Exactly what was audited

| Item | Value | Evidence |
|---|---|---|
| Repository | `fullstackfull/syriastore98` (read-only reference; nothing was committed or pushed there) | — |
| Commit | **`1eebc721463c85aaf527ff7f669371e9fa1d050f`** — "Merge pull request #8 from fullstackfull/claude/lynomia-events-ingress-ceiling", 2026-10-19 01:28:30 +0300 | VERIFIED `git rev-parse HEAD` |
| Branches present | `main`, `claude/nice-babbage-5zey5s` (both at the audited commit at session start) | VERIFIED |
| Working tree | clean | VERIFIED |
| Clone shape | **shallow**: ≈176 commits reachable, 8 grafted root commits (2026-08-27, 2026-10-12..16). `git log -- <file>` therefore cannot date a change that predates the graft; prefer hash comparison (below) | VERIFIED by the digest reader |
| Product | customised WorkDo **eCommerceGo SaaS 8.8.2** on Laravel 11 / PHP ≥ 8.2, 70 addon modules under `packages/workdo/`, three storefront themes | VERIFIED |
| Prior audits | `docs/discovery/*` (2026-10-11, baseline `efe05d9f`) and `docs/STABILIZATION-REGISTER.md` (final closure 2026-10-13) describe a **different Flutter repo, the merchant admin app `StoreSyria_app98`**, not this app. They are used here only for backend facts, never as statements about app-unlock | VERIFIED (front-matter) |
| Date of this snapshot | 2026-10-20 | — |

## Drift observed on 2026-10-28 (read-only; the snapshot is NOT moved)

The snapshot commit stays `1eebc721`, because every statement in `docs/integration/` was measured against it and moving the anchor without regenerating those statements would make them silently wrong. What the drift check found, so nobody reads the matrix as today's contract:

| Measurement | Value |
|---|---|
| `origin/main` now | `bf383bdb` — "Merge pull request #121 from fullstackfull/claude/store-syria-p02-merchant-experience" |
| Commits since the snapshot | **305** |
| Commits touching the contract-defining paths | **85** |
| `routes/api.php` | **unchanged** |
| `routes/customer.php` | changed (+18/−…) |
| `app/Models/Customer.php`, `app/Models/Store.php` | changed (+55, +27) |
| `app/Helper/helper.php` | changed (+157) |
| `app/Http/Controllers/Api` | 5 files changed |
| `app/Http/Middleware` | 23 files changed |
| `database/migrations` | 16 files changed |
| `packages/workdo/Api` | unchanged |

**Consequence:** `API-CONTRACT-MATRIX.md`, `BACKEND-GAP-REGISTER.md` and the evidence dossiers describe the backend **as of `1eebc721`**. The customer route file and the two models that carry customer identity have moved since, so any integration work must re-measure first — which is what the owner directive defers anyway (Store Syria integration is out of scope until its own development plan is finished). Nothing in that repository was written to: its checkout here is clean and has no local commits.

## Drift detection (run at the start of every integration session)

```bash
B=../syriastore98        # path of the read-only checkout
git -C "$B" fetch --depth=200 origin main
git -C "$B" log --oneline 1eebc721..origin/main -- \
  routes/api.php routes/customer.php app/Http/Controllers/Api app/Http/Middleware \
  app/Traits/ApiResponser.php app/Models/Customer.php app/Models/Store.php \
  app/Helper/helper.php database/migrations packages/workdo/Api
```

Because the clone is shallow, also compare content hashes of the files that define the customer-facing contract (first 16 hex digits of SHA-256, computed at the audited commit):

| File | sha256 (prefix) |
|---|---|
| `routes/api.php` (407 lines, 210 route registrations, 81 `{slug}/…` customer routes) | `5d3c8b069156786f` |
| `routes/customer.php` (web storefront) | `566de55407f0f8e2` |
| `app/Http/Controllers/Api/ApiController.php` | `be9a19dc951cb8f5` |
| `app/Http/Controllers/Api/AuthController.php` | `e5e4a2d7cd2ca3e6` |
| `app/Http/Controllers/Api/DashboardController.php` (merchant admin API) | `30f08a7871ed6ad8` |
| `app/Http/Controllers/Api/DeliveryBoyApiController.php` | `e0e5f1e945e376ba` |
| `app/Http/Controllers/Api/DeliverySyriaOrderController.php` | `4fcda64e0f4ad8c1` |
| `app/Http/Middleware/CustomAuth.php` | `d5b8c23b3ae43a63` |
| `app/Http/Middleware/APILog.php` | `91ca3117e3d55286` |
| `app/Traits/ApiResponser.php` | `9c624ecc1ce42aff` |
| `app/Models/Customer.php` | `b2e1fde513b2ab89` |
| `app/Models/Store.php` | `ac7a2bf0368484d9` |
| `app/Helper/helper.php` | `4da8735a22ac1552` |

```bash
cd "$B" && sha256sum routes/api.php routes/customer.php app/Http/Controllers/Api/*.php \
  app/Http/Middleware/CustomAuth.php app/Http/Middleware/APILog.php app/Traits/ApiResponser.php \
  app/Models/Customer.php app/Models/Store.php app/Helper/helper.php | awk '{print substr($1,1,16), $2}'
```

If any hash differs or the `git log` above prints anything: re-read the changed files, update the affected rows of `API-CONTRACT-MATRIX.md` and `BACKEND-GAP-REGISTER.md`, bump the "Commit" row of this file, and record the change in `docs/project/CHANGELOG.md`.

## Contract-relevant facts at this commit (CONFIRMED unless marked)

**API families** (`routes/api.php`, mounted under `/api`):
1. *Customer/storefront mobile API* — `POST /api/{slug}/<action>`, 81 routes, controller `Api/ApiController` and `Api/AuthController`, middleware `custom.auth` + `APILog`.
2. *Merchant admin API* — `/api/admin/*` (`Api/DashboardController`, `custom.auth` + `AdminApiLog`) used by the merchant console app. Not a customer surface.
3. *Delivery* — `/api/admin/delivery-*`, `/api/delivery-syria/*`.
Plus `routes/customer.php` — web storefront (Blade, session), not an API.

**Store identity.** A store is addressed by `stores.slug` in the URL path. `stores.id` is the only immutable identifier; **`slug` is renameable**. There is no UUID / public store key. Design constraint for any client: the slug is renameable, so a client addresses a store through the stable store key (`STORE_KEY`, GAP-007), never through the slug alone. The API never resolves a store from the Host header. Custom domains are per-store settings rows and only drive web redirects. Store-lookup aspects (input validation, configuration): details withheld from the public repository (D-023); see the owner's private security record.

**Authentication.** Laravel Sanctum personal access tokens, wire format `Bearer {id}|{secret}`, validated by the `custom.auth` middleware. Three principal classes exist: Customer, merchant `User`, `DeliveryBoy`. A customer token is currently issued in the `{slug}/register` response. **There is no customer login route** (`{slug}/login` was deleted in commit `f33e8525`; `AuthController::login` is unrouted), so a registered customer cannot sign in again. **Every `*-guest` route requires a token**, so anonymous browsing is impossible. Token lifetime and revocation policy are not specified by the backend: an adapter must treat a 401 as the end of the session (clear the stored credentials) and must not assume a refresh path. Related gap items: GAP-001 (access model) and GAP-004 (token-bound customer identity); details withheld from the public repository (D-023); see the owner's private security record.

**Envelope.** `App\Traits\ApiResponser`: success `{ [count], max_price, status:1, message, data }`, error `{ status:0, message, data:{ message } }`, HTTP 200 by default except explicit 401s. The legacy 6Valley shape the app expects is different (HTTP status carries the outcome; errors are `{errors:[{code,message}]}`).

**Pagination.** Hard-coded `paginate(10|6|1000)`; only `page` is client-controllable.

**Locale.** No locale negotiation on the API (messages use `APP_LOCALE`).

**Rate limiting and logging.** The whole API group is behind the framework throttle middleware (`throttle:120,1`, i.e. 120 requests per minute); an adapter must budget its calls against that limit. The named limiter `throttle:auth` is defined as 10 requests per minute per ip|email; the new customer login route is required to use it (GAP-020). Further availability, abuse-protection and logging/privacy aspects (GAP-005): details withheld from the public repository (D-023); see the owner's private security record.

**Stabilization state (DOC, 2026-10-13..17).** Backend is in a stabilization programme (CI gate red until the PayHere dependency decision; GATE F: six money tables have no migration and are contained; further items in the areas of secrets handling (status: owner-deferred, risk accepted) and configuration: details withheld from the public repository (D-023); see the owner's private security record). Owner statements: no WorkDo module edits, Laravel 11 stays, no customer wallet/withdrawal API assumptions. These decisions constrain what can be requested of the backend (see BACKEND-GAP-REGISTER.md).

## Regenerating the compatibility report

1. Run the drift detection above and record the result in `PROJECT-STATE.md`.
2. Re-derive the Flutter side from `test/goldens/legacy_endpoints.txt` (159 paths) and `docs/discovery/04-API-INVENTORY.md`.
3. For each domain in `API-CONTRACT-MATRIX.md`, re-read the cited controller methods at the new commit; change the row status, never delete the old evidence without noting the commit.
4. Update `FEATURE-COMPATIBILITY-MATRIX.md` and `BACKEND-GAP-REGISTER.md`; add or close gaps; keep gap ids stable.
5. If an endpoint becomes `EXISTS_COMPATIBLE`, add a recorded-fixture contract test in the app **before** wiring any adapter (backend-integration rule).
