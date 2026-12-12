# Store Syria — First-Party Architecture Knowledge Graph

**Project:** Store Syria (`syriastore98`) — Laravel 11 multi-tenant e-commerce SaaS, built on the
vendored WorkDo eCommerceGo platform.

| | |
|---|---|
| **Source commit** | `423d4d1656244e7533a81ec74792df63f9bf6186` |
| **Branch** | `claude/mp-wave1-cust003-synonyms-1796756101` (wave branch off the integration base) |
| **Generated (UTC)** | 2026-12-12 |
| **Tool / version** | local static-analysis script v1 — PHP tokenizer comment-strip (`strip.php`) + Python graph builder (`build_graph.py`) + self-contained viewer (`generate_html.py`) |
| **Graph direction** | directed |
| **Paths** | repo-relative only (machine prefix stripped) |

> The third-party `graphifyy` (v0.9.129) tool installed cleanly via `uv`, but a purpose-built local
> script was used instead so the graph could be scoped to first-party architecture, carry Laravel
> semantics (routes-to, model relationships, policy bindings, middleware aliases), use repo-relative
> paths, and ship a viewer with zero external network calls. Building locally is the owner-endorsed
> and sufficient option. No repository source or data was sent to any external service.

---

## 1. What was mapped (scope)

**Included (first-party):**
- `app/Http/Controllers/**` — controllers
- `app/Models/**` — Eloquent models + relationships
- `app/Services/**`, `app/Support/**` — services / support classes
- `app/Policies/**` — authorization policies
- `app/Http/Middleware/**` — middleware
- `app/Scopes/**` — query scopes (`StoreScope`)
- `app/Providers/**` — service providers
- `app/Payments`, `app/Coingate`, `app/Khalti`, `app/Xendit` — payment gateway code
- `app/{Notifications,Mail,Events,Listeners,Observers,Rules,Console,…}` — supporting layers
- `routes/*.php` — route definitions (web, api, customer, auth, console, channels)
- `config/tenancy.php`, `bootstrap/app.php` — tenancy config + middleware aliases
- `docs/development/master-plan/**` — Master Plan document references

**Excluded (never read into or emitted):** `vendor/`, `packages/workdo/` (70 vendored WorkDo
modules — third-party), `node_modules/`, `storage/`, `bootstrap/cache`, `public/uploads` (merchant
uploads), `*.sql` dumps, build artifacts/caches, `.env` and any secret/key/token, customer PII, and
anything under incident #120. Comments were stripped with PHP's tokenizer before parsing so no node
derives from prose inside a comment (the codebase's "census reads comments" hazard).

---

## 2. Counts

**Nodes: 2099 · Edges: 4545**

### Nodes by category
| Category | Count | | Category | Count |
|---|--:|---|---|--:|
| support | 334 | | provider | 8 |
| controller | 233 | | policy | 7 |
| service | 198 | | observer | 5 |
| model | 127 | | request | 5 |
| route | 970 | | listener | 6 |
| middleware | 56 | | mail | 11 |
| payment | 18 | | event | 13 |
| console | 23 | | rule | 1 |
| scope | 1 | | notification | 2 |
| external_base | 8 | | masterplan_doc | 4 |
| other | 69 | | | |

`external_base` nodes are a small curated set of framework base classes (Eloquent `Model`, base
`Controller`, `FormRequest`, `ServiceProvider`, `Notification`, `Mailable`, `Authenticatable`,
`Console Command`, Eloquent `Scope`) retained only to show first-party inheritance structure.

### Edges by type
| Edge type | Count | Meaning |
|---|--:|---|
| `uses` | 2562 | class imports another first-party class (dependency) |
| `extends` | 410 | class inheritance |
| `routes_to` | 959 | route → controller action |
| `has_middleware` | 467 | route → middleware class (inline middleware, resolved via alias map) |
| `relationship` | 111 | Eloquent model relationship (see §5) |
| `implements` | 30 | class implements a first-party interface |
| `policy_for` | 6 | policy governs a model (from `AuthServiceProvider::$policies`) |

---

## 3. Architecture overview

**Request flow.** `routes/*.php` (970 route definitions) dispatch to **233 controllers**. Controllers
pull in **198 services** and **334 support classes**, which operate over **127 Eloquent models**.
Authorization and tenancy are enforced by **56 middleware** and **7 policies**, with a single global
query scope (`StoreScope`).

**Highest-connectivity nodes (hubs)** — these are the structural centre of the codebase:

| Degree | Category | Node |
|--:|---|---|
| 248 | controller | `Controller` (base) |
| 217 | middleware | `CustomAuth` (`custom.auth`) |
| 181 | model | `User` |
| 164 | controller | `DashboardController` |
| 142 | middleware | `AdminApiLog` |
| 120 | controller | `ApiController` (storefront + admin API hub) |
| 109 | model | `Store` |
| 103 | model | `Product` |
| 90 | model | `Plan` |
| 88 | model | `Order` |
| 81 | middleware | `APILog` |
| 73 | model | `Utility` |
| 69 | policy | `UserPolicy` |

`CustomAuth` being the single most-connected middleware matches the project's documented auth model:
it resolves a Sanctum token into the guard matching the tokenable class — the pattern behind many of
the documented tenant-isolation defects. `ApiController` is the Flutter/admin API hub.

---

## 4. Authorization, tenancy & middleware

**Middleware aliases** (from `bootstrap/app.php`), resolved to classes for the `has_middleware`
edges:

`setlocate`, `themelanguage`, `APILog`, `AdminApiLog`, `xss`, `activeTheme`, **`custom.auth`**,
`PlanModuleCheck`, `verified`, `guest`, `2fa` (vendored PragmaRX Google2FA), `demo_mode`,
`theme.editor`, `theme.draft.preview`, `theme.draft`, `finance.permission`.

**Policies (7 classes).** `OrderPolicy`, `OrderNotePolicy`, `PlanOrderPolicy`, `RolePolicy`,
`SavedViewPolicy`, `StorePolicy`, `UserPolicy`. Six are explicitly bound in
`AuthServiceProvider::$policies` (`UserPolicy→User`, `RolePolicy→Role`, `OrderPolicy→Order`,
`PlanOrderPolicy→PlanOrder`, `SavedViewPolicy→SavedView`, `StorePolicy→Store`). **`OrderNotePolicy`
exists as a class but is not in the explicit `$policies` map** (relies on default resolution or
direct use) — noted as an observation, not a defect.

**Tenancy (from `config/tenancy.php`).**
- `null_tenant => open` — when no tenant resolves, the global scope adds **no** predicate.
- **11 store-scoped models** (listed on `scoped_models`): `Cart`, `Customer`, `DeliveryBoy`,
  `FlashSaleCondition`, `Menu`, `NotifyUser`, `OrderNote`, `OrderRefund`, `SupportConversion`,
  `SupportTicket`, `ThemeCustomizeOrder`. Each scoped model node carries `scoped: true` (ringed
  white in the viewer). Notably `Product`, `Category`, `Order`, `Store` are **not** scoped — the
  documented source of several isolation defects.

**Model caching.** **78 of 127** model nodes are flagged `cached: true` (they `use` the `Cachable`
trait). This matches the project instruction's "78 ... are `Cachable`". The 49 non-cached models are
visible by filtering the model category and reading the `cached` flag per node.

---

## 5. Model relationships

111 relationship edges were extracted, each tagged with its Eloquent kind:

| Relationship | Count |
|---|--:|
| `hasOne` | 48 |
| `belongsTo` | 34 |
| `hasMany` | 22 |
| `morphMany` | 6 |
| `belongsToMany` | 1 |

(Relationship edges resolve the related model class from `->hasMany(Model::class, …)` style calls,
including multi-line forms and `self::class`.)

---

## 6. Payment / financial workflows

- **18 nodes** in the dedicated `payment` category (`app/Payments`, `app/Coingate`, `app/Khalti`,
  `app/Xendit` gateway code).
- **502 nodes** carry a heuristic `financial: true` flag (name/URI matches
  payment/order/invoice/transaction/wallet/refund/coupon/plan/subscription/billing/payout/
  withdraw/earning/price/checkout/cod). Toggle **"Financial / payment only"** in the viewer to
  isolate this subgraph. Representative hubs: `Order`, `Plan`, `PlanOrder`, `PlanCoupon`,
  `PlanUserCoupon`, `GatewaySecretRedactor`, `SecretSetting`.

The flag is a discovery aid (a broad keyword net), not an authoritative classification.

---

## 7. Routes / API contract

- **970 route definitions** parsed across the 6 route files.
- **959** resolve to a controller action (`routes_to` edge); **4** are closures; the remainder could
  not be resolved to a first-party controller.
- **734** carry an explicit `->name(...)`; **269** declare inline middleware (group-level middleware
  is not fully expanded — see Limitations).
- Each route node stores verb, URI and route name; `api/admin/*` is the admin app's base, the rest
  of `api/*` is the storefront API.

---

## 8. Master Plan document references

Four `masterplan_doc` nodes point at `docs/development/master-plan/`:
- Recovered Approved Master Plan + Later Approved Amendments
- الخطة الرئيسية المعتمدة (Arabic master plan — Unicode preserved)
- The 181 decision IDs — recovered content, mapping confidence, and reconciliation
- The recovered Master Product Plan — provenance

---

## 9. Sanitization / secret scan of the artifacts

Scanned `graph.json` and `graph.html` for the required patterns:

| Pattern | Result |
|---|---|
| `/home/user` (absolute machine paths) | **0 hits** — all paths repo-relative |
| `APP_KEY` | **0 hits** |
| `BEGIN … PRIVATE KEY` | **0 hits** |
| `.env` | **1 hit** — the string `.env/secrets` inside the graph's own `excluded` metadata list (documenting the exclusion); not file content |
| `password` (substring) | present only as **architectural identifiers** — controller/service/notification class names (`NewPasswordController`, `PasswordResetLinkController`, `CustomerPasswordResetService`, `CustomResetPasswordNotification`) and route URIs/names (`forgot-password`, `reset-password/{token}`). No credential values. |
| `secret` (substring) | present only as **identifiers** — class names (`GatewaySecretRedactor`, `SecretSetting`) and payment route URIs/names (`/payment-setting/secret/confirm`). No secret values. |

**No actual secrets, credentials, tokens, keys, `.env` contents, customer PII, or absolute machine
paths are present in any artifact.** The `password`/`secret` substrings are the expected vocabulary
of an auth/payment architecture graph (class and route names).

The HTML viewer was additionally scanned for external references: **0** `http(s)://` URLs, no
external `src=`/`href=`, no CDN, no web fonts. All data is embedded inline; it opens offline.

---

## 10. Viewer (`graph.html`)

Self-contained single file (no network). Canvas renderer with:
- drag to pan, wheel to zoom, **Fit** / **Reset** buttons;
- per-category and per-edge-type filter toggles (with live counts and colour legend);
- "Financial / payment only" filter;
- search box (class / route / model / URI) that focuses and centres a node;
- hover tooltip (category, kind, degree, file, tags) and a click-through detail panel listing a
  node's incoming/outgoing neighbours grouped by edge type.

Headless render verification (Chromium via Playwright): page loaded with **0 JS errors**, 2099 nodes,
21 category filters, 7 edge-type filters, stats populated, search returns results.

---

## 11. Limitations (honest)

- **Routes:** group-level middleware and prefixes (`Route::group`, `Route::middleware([...])->group`)
  are not fully propagated onto member routes; only inline `->middleware()` is captured as edges. 11
  of 970 routes did not resolve to a first-party controller (closures or unresolved short names).
- **`uses` edges** are import-level (a `use` statement for a first-party class), attributed to the
  file's primary class — they indicate a dependency, not a specific call site.
- **External dependencies** (Illuminate/vendor classes) are deliberately omitted except the curated
  `external_base` anchors, keeping the graph first-party.
- **Financial flag** is a keyword heuristic, not a verified classification.
- Static analysis only — no runtime/DI-container resolution, so dynamically-bound relations or
  facade indirection may be under-counted.

---

## 12. Flutter admin app

The second repository `StoreSyria_app98` (the shipped admin Flutter app) is **not checked out in
this session**, so its graph is **deferred to the integrator**.

---

### Artifacts
- `graphify-out/graph.json` — nodes + edges + metadata (repo-relative paths)
- `graphify-out/graph.html` — self-contained offline viewer
- `graphify-out/GRAPH_REPORT.md` — this report
