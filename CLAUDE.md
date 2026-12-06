# Store Syria — project instructions

Multi-tenant Laravel e-commerce SaaS. Laravel 11.57 on PHP 8.3, built on the vendored **WorkDo
eCommerceGo** addon platform (70 modules under `packages/workdo/`). A second repository,
`StoreSyria_app98`, is the shipped **admin** Flutter app. **Resuming or new account? Read `docs/development/PROJECT-STATE.md` first** — its NEXT EXECUTABLE ACTION block is the canonical handoff; scope is the WHOLE project, not just the branch's phase.

The full analysis lives in `docs/`. This file is the short version of what will bite you, and it
records only things verified by reading or executing the code.

---

## 1. Architecture facts that are counter-intuitive

Each of these has produced a real defect. Do not assume the framework default.

**Authorization**

- **Laratrust, not spatie.** `permissions_as_gates => false`, so **`@can('X')` and `$user->can('X')`
  are ALWAYS false** — measured. Use `$user->isAbleTo('Permission Name')`.
- **There is no super-admin bypass.** Operator status is a *string comparison* on `users.type`
  (`'super admin'` / `'admin'`). `isAbleTo()` alone **refuses the platform operator**, so an
  authorization check must test the operator first:
  ```php
  $isOperator = strtolower(trim((string) $user->type)) === 'super admin';
  if (! $user || (! $isOperator && ! $user->isAbleTo('Manage Order'))) { /* refuse */ }
  ```
- `User::creatorId()` returns `$this->id` for type `admin`/`super admin`, else `created_by`; a user whose type is `admin` is the root of their own tenant. **`created_by = 1` is NOT a tenant, and reading it as one was an account-takeover:** every merchant has `created_by = 1`, and a merchant can demote their own `type` through the product (`PUT /users/{self}` with a role they created), which drops `creatorId()` to 1 and used to make `sameTenant()` true against *every* merchant.
  `UserPolicy::sameTenant()` now requires the tenant root to be a **type-`admin`** row — full chain in `docs/security/P0-USER-DELETION-CASCADE.md` §7.
- **A HANDLER-LEVEL CHECK BEHIND AN `abort()`ING MIDDLEWARE IS INVISIBLE TO AN HTTP TEST.** The middleware answers 403 and the handler is never reached, so the route returns 403 whether or not the handler checks anything — `PlanController::planDisable` ADMITTED a `Customer` typed `super admin` (200, plan disabled) behind a gate whose HTTP tests were green (`GAP-307`). Call the handler directly. Two independent instances on 2026-11-26. And key a refusal assertion on the REASON: a gateless handler's own "not found" branch is also a 302, so a 302 from a missing row and a 302 from a gate are the same status and opposite facts.

**Tenancy**

- Shared database, `store_id` discriminator. `config/tenancy.php` allowlists models in
  `scoped_models` — **not every model is scoped**. **ELEVEN are**, listed in the table below;
  `Store`, `Order` and `Product` are not.
- **`null_tenant => 'open'`.** When no tenant resolves, the global scope **adds no predicate**. So
  a handler that relies on the scope for isolation is unprotected for any principal that doesn't
  resolve a tenant. Never let the scope be your only tenant check.
- A tenant predicate built from **caller-supplied input** (`$request->store_id`, a query-string
  `store_id`) is not a tenant check — it only compares the caller's own two values. This has
  produced four separate defects.

**Authentication**

- Three *session* guards: `web`, `customers`, `deliveryboy`, and **no `api` guard**. There **is** a
  `sanctum` one: `config('auth.guards')` has **four** at runtime, the config file three. **`getCurrentStore()` and `auth()->user()` read the DEFAULT guard (`web`): null for a shopper, and for one who also holds a panel login they answer for *that merchant*** -- a storefront handler takes its store from the route (`getStore($slug)`); P1-SEC-71 stored ticket edits in a folder no store's id is part of. `actingAs($c, 'customers')` makes `customers` the default guard and hides it: use `asAShopper()` (`PlatformUploaderDoorsTest`).
- `app/Http/Middleware/CustomAuth.php` (`custom.auth`) resolves a Sanctum token and logs its owner
  into whichever guard matches the **tokenable class**: `Customer`→`customers`, `User`→`web`,
  `DeliveryBoy`→`deliveryboy`. **A merchant's or driver's token passes `custom.auth` while
  `auth('customers')` stays null.** Any handler shaped
  `if (! auth('customers')->user()) { $id = $request->some_id; }` is therefore reachable by a
  non-customer and takes the attacker-controlled branch. This was the single most productive
  pattern in the codebase: five handlers in S16, then **twenty-six more** in S19. Always derive the
  target from the authenticated principal; never from request input. The storefront's shared
  predicate is `ApiController::resolveStoreCustomer()` — reuse it rather than copying the check.
- **A `-guest` route suffix does not mean the route is public.** `place-order-guest`,
  `cart-check-guest`, `product-detail-guest` and the rest all carry `custom.auth`, which refuses a
  missing bearer token before the handler runs. The suffix means "the handler has an
  `auth('customers')` fallback" — and that fallback was the defect.
- **A customer-token probe cannot test the trap.** A `Customer` token takes the *safe* branch, so a
  test that only drives one proves nothing. Drive a merchant and a driver token too.
- **A `web` login is not a role.** Registration is open and the `web` and `customers` guards are separate sessions, so a visitor holds both: decide "panel" by the route (`PlatformUploadPolicy::panelSession()`), never by `auth('web')->check()` (P1-SEC-73; measured at the refund-evidence door).
- **Sanctum tokens never expire** (no `config/sanctum.php`) and every one carries `['*']`.
  `CheckAbilities` is imported in `routes/api.php` and never used. There is **no refresh path for
  any client**, and `Api\AuthController::login` is **unrouted** — customers have no login endpoint.
  See `docs/security/P01-TOKEN-EXPIRY-PROPOSAL.md` before touching token lifetime.
- `ApiResponser::error()` returns **HTTP 200** with `{status: 0, ...}` by default. 401 must be
  passed explicitly — and the shipped Flutter app **forces a logout on any 401**, so a new 401 on a
  path a client calls is a user-visible regression.

**Routing**

- Admin routes are those inside `routes/api.php`'s single `Route::prefix('admin')->as('admin.')`
  `->group(...)` — paths `api/admin/<x>`, the admin app's base URL; outside it is the **storefront**
  API (`api/{slug}/...`), which no client calls. **This cited a line RANGE until 2026-11-30 and
  BOTH ends were stale**; the in-file note at `random-product` records a previous correction going
  stale twice in five minutes, so NO NUMBER belongs here — cite the declaration. A test asserts it.
- Later route declarations **replace** earlier ones for the same method+URI, silently dropping the
  earlier middleware. Check for duplicates before trusting a route's middleware.
- `APP_KEY` is in git history and unrotated, so **`Crypt::encrypt()` is an encoding, not a control** — an encrypted id in a URL is forgeable — and a `decrypt()` over request bytes is a deserialization door: the container's encrypter is `ObjectFreeEncrypter` (P1-SEC-77): it hands PHP nothing but plain data (`allowed_classes` alone does not stop an enum) and refuses the rest like a tampered payload, so never write `unserialize()` over input.

**Tests and modules**

- **A module is LOADED and REACHABLE by two different mechanisms, and this said only one.** Most WorkDo modules load only if the test inserts an `add_on_managers` row, so the suite is structurally blind to their code: a test that "passes" against such a surface may never have reached it. **But `LynomiaChat` and `LandingPage` are in `PackageServiceProvider::register()`'s `$staticAddons`, so their provider, routes and views resolve with that table EMPTY** — measured 2026-11-26, both directions asserted. What the row controls is *reachability*: `ActivatedModule()` intersects the owner's activations with `Module::getByStatus(1)`, which IS `AddOnManager::where('is_enable', …)`, so a merchant with the table empty resolves nothing and every gate answers `redirect()->route('dashboard')` — **HTTP 200 on the dashboard, which a status-code assertion photographs as the screen.** So assert the LANDED PATH, not the status, and add a premise test for whichever half you depend on. Three further traps, each one red run: `XSS::handle()`'s updater gate sends a `super admin` to `LaravelUpdater::welcome` under `RefreshDatabase` (98 pending migrations) — reuse `SecurityTestCase::satisfyUpdaterGate()`; that helper calls `allModules()` in `setUp`, and `Module::find()` is `Cache::rememberForever`, so a row inserted afterwards changes nothing anything reads; and `module_is_active()` resolves its principal from `Auth::check()` first, so from a test body with nobody signed in it returns false while the row count, `has`, `isEnabled` and `getByStatus` all read true.
- **`ReportController`'s MySQL-only constructs are GONE as of 2026-12-01, and the figures below are HISTORICAL — do not quote them as current.** Re-measured three times that day by two lanes and the integrator: `MONTH(`, `YEAR(`, `DATE_FORMAT(` and `DAYNAME(` occur **ZERO** times in the whole file once comments are stripped with `token_get_all()`, `selectRaw(` went **35 -> 1**, and `payment_status` is **0** even raw. **The 8 remaining raw grep hits are all INSIDE COMMENTS** — this file's own prose about the constructs it used to contain, which is the census-reads-comments trap arriving in the paragraph that warns about it; a naive per-handler walk attributes 6 of them to `reports_chart`. `ChartReportsSuiteReachabilityTest` now drives all three chart handlers **on SQLite** and passes. Two consequences worth carrying: the 34 raw projections that left moved `BuilderRawQueryVisibilityTest`'s `projection` bucket **112 -> 78** and re-shaped an `AnalyticsEloquentTenancyCensusTest` disposition key, and NEITHER guard moved with the change — the red landed on the integrator two merges later, because `tests/Feature/Tenancy` is in no lane's per-slice set; and three rows in `PHASE-2.5-COVERAGE-MATRIX.md` still give "a MySQL dev fixture" as their remediation, which is now stale. **THE HISTORICAL CLAIM, kept because it is why the hazard class exists:** there were 37 `MONTH(`/10 `YEAR(` in `selectRaw`, absent from SQLite, so those handlers answered **HTTP 500** in a Feature test. That is how 3,660 lines with zero `payment_status` predicates and an 18-site date-boundary bug survived 9,112 tests. **"AT ALL" was too strong and cost a real disposition** (2026-11-21): `order_category_reports` (2281-2797) and `order_brand_reports` (2871-3426) hold **0** MySQL-only constructs, so those two ARE suite-reachable — check your handler's own range before concluding it is untestable.

**Model caching**

- **78 of the 124 models in `app/Models/` are `Cachable`** — assume cached; the **46** exceptions are `AnalyticsReportSchedule`, `AuditLog`, `CurrencyRate`, `CustomerSegment`, `CustomerSegmentMember`, `DeliveryBoy{Device,Notification}`, `DeliveryEarning`, `Kyc{Document,Verification}`, `LoyaltyPointTransaction`, `Marketing{ConsentEvent,ContactState,NudgeSend,RecoveryCandidate,UnsubscribeToken}`, `MerchantFavouritePage`, `ModuleReviewRecord`, `OperatorActionApproval`, `OtpIntegration`, `Permission`, `Platform{ControlChange,FeatureFlag,FeatureFlagTarget,Incident,IncidentEvent,MaintenanceAnnouncement,PilotGroupMember}`, `Product{Collection,CollectionPlacement,Customisation,CustomisationValue}`, `Role`, `SavedView`, `Store{Device,Notification,Wallet,WalletTransaction,Withdrawal}`, `SupportAccess{Approval,Grant}`, `Theme{PublicationEvent,PublishedVersion,Version}`, `Zid{Event,Store}`. **This read "79 of 95" with 16 exceptions until 2026-11-26 — wrong by 11 files and 12 exceptions, and wrong in the direction that bites:** this paragraph tells you to assume cached and trust the list, so a reader would have believed `ThemeVersion` or `MarketingNudgeSend` was cached and written a raw-write-then-Eloquent-read test that reads clean for the wrong reason. Nothing asserted it; `tests/Unit/Tenancy/ClaudeMdCachableModelClaimTest` now does, in both directions — **and that ratchet imposes a standing cost worth knowing before you hit it: NO WORKSTREAM CAN ADD A FILE TO `app/Models/` WITHOUT AN EDIT TO THIS PARAGRAPH**, because the totals are asserted against `glob('app/Models/*.php')`. Two workstreams met it on 2026-11-27 and both handled it correctly: one asked the integrator for the three-line edit rather than evading it, and one chose a raw `DB::table()` service over a model on the merits *and* recorded the census as the second reason. **Neither evasion is acceptable** — making a new model `Cachable` to avoid the exception list reintroduces the stale-read hazard `AuditLog` exists to avoid, and putting it in a subdirectory hides it from a census whose whole purpose is to say which models are cached — and it has fired **seven times in two days** — and on 2026-11-27 the figure it guards had **drifted back into 11 sites across 10 `app/` files**, five of them arriving with branches merged AFTER the commit that removed it, so a merge can undo a sweep; `tests/Unit/Tenancy/CachableFigureIsNotRestatedTest` now asserts the absence itself as workstreams merged, each time on a model the merging workstream had declared correctly and this paragraph had not. **DO NOT RESTATE THIS FIGURE ELSEWHERE.** Eleven files in `app/` carried "79 of 95" in a docblock, all stale, none asserted by anything; they now say "most models" and point here, which is the same rule as citing a METHOD rather than a line. A raw write (`DB::table('products')->update()`) leaves Eloquent reads, **route-model binding included**, serving the pre-write row, and under `CACHE_STORE=array` it lives for the rest of the test: **three measured false readings**. **BUT `Model::query()->decrement()` IS NOT THE SAME SHAPE, AND THE DIFFERENCE ARRIVES AS A LEAD ON A MONEY PATH.** `ProductStockService` performs five builder writes on the stock columns, which fire no model event and so look like exactly this hazard — i.e. "can a later request oversell?". Measured 2026-11-27, both directions, after warming the cache with an Eloquent read: `Product::query()->whereKey($id)->decrement(...)` → Eloquent **7**, table 7 — **FLUSHED**; `DB::table('products')->where(...)->decrement(...)` → Eloquent **10**, table 7 — **STALE**. `Model::query()` returns the caching package's `CachedBuilder`, which invalidates on its own write methods; `DB::table()` never reaches the model layer. **So the oversell lead is REFUTED** — and guessing is wrong in both directions: a manual `flushCache()` beside those five writes is harmless noise, while "simplifying" one to `DB::table()` on the belief they are equivalent would introduce the stale read that is not there. `tests/Feature/Commerce/BuilderWriteCacheFlushTest` asserts both halves, so the negative cannot decay and a change in the package's behaviour says so instead of passing. Write through Eloquent (it flushes) or `(new User)->flushCache()`; `$model->timestamps = false` keeps an explicit past `updated_at`.
- Several handlers read the platform admin via `Cache::remember('admin_details', 3600, ...)`, so `Cache::forget('admin_details')` between a fixture and a request or it sees the pre-fixture `User`.
- **Compiled Blades are a THIRD cache and reverse mutation results.** Blade recompiles only when the source's mtime is **newer**, and `shutil.copy` does not preserve mtime — so copy→run→`move` back renders the *previous* version. Measured 2026-11-21: a reverted `<th scope="row">` mutation stayed live, failing a test against correct source; the other direction reads as **CAUGHT** when the test never saw it. Use `tests/Support/bin/mutate.py` (restores mtime, runs `view:clear`); by hand, `php artisan view:clear`.
- **The Blade COMPILER is a second trap: three 500s and a FOURTH form that is not a 500 at all, none of whose messages mentioned a comment.** `compileString()` runs `storeUncompiledBlocks()` **before** `compileComments()`, both non-greedy over the whole file — so the raw-PHP directive's NAME inside a `{{-- --}}` comment opens a raw block to the next closing directive, a comment delimiter inside a comment makes the prose after it live, and `storePhpBlocks()` ignores which form opened a block, so a paired block in a one-line-form file pairs `@endphp` with an assignment far above (`kanban-card.blade.php` is one-line-only for this). **The fourth form was measured 2026-12-06 and its SYMPTOM is the reason it belongs here: a directive compiles wherever it appears, a JavaScript `//` comment inside `<script>` included, and the result was NINE RISKY tests rather than a 500** — so the three forms above teach you to look for a fatal error and this one never produces one. A census or a status assertion reads clean through it. `php -l` the APPLICATION's compiled output; a standalone compiler lacks `@permission` and misleads.

**Scoped models — check before asserting absence**

**`getGlobalScopes()` is not the same question as "is it scoped".** Two checks, both needed:

| Model | `StoreScope` registered | In `scoped_models` | Actually filters |
|---|---|---|---|
| `Customer` | yes (+ SoftDeletingScope) | yes | **yes** |
| `Cart` | yes | yes | **yes** |
| `DeliveryBoy` | yes | yes | **yes** |
| `Menu`, `SupportTicket`, `SupportConversion`, `FlashSaleCondition`, `ThemeCustomizeOrder`, `NotifyUser`, `OrderRefund`, `OrderNote` | yes | yes | **yes** |
| `Product`, `Category` | yes | **no** | **NO** |
| `Order`, `Store`, `Wishlist`, `DeliveryAddress`, `User`, `ActivityLog`, `Testimonial`, `ProductImage` | no | no | no |

**Wrong about `DeliveryBoy` and silent about eight more until 2026-11-24, when an adversarial verifier refused it; `tests/Unit/Tenancy/ClaudeMdScopedModelClaimTest` now re-measures every row against the booted container, in both directions.**

`StoreScope::isActiveFor()` short-circuits for a model that is not in `config/tenancy.php`'s
`scoped_models`, so **`Product` and `Category` add no predicate for ANY principal** — yet
`getGlobalScopes()` answers `[StoreScope]` for both, so checking *that* asks the wrong question.
`Product::find($id)` reaches every tenant's catalogue (the S19 stock drain) and `Category` is why
`sub_category` needed a predicate (GAP-234); **no scope at all** is how a bare `find($id)` deleted any store's review (GAP-242) and priced a quote from any customer's address (GAP-243/235).

The ELEVEN that *do* filter matter for **assertions** (this said "two"): a plain
`Customer::find()`, `Cart::find()` or `SupportTicket::find()` in a test answers against whichever
tenant happens to be resolved, not against the table, so an "it is gone" assertion passes whether
or not the fix works. That cost a real false reading — a cart test reported a store-B row deleted
while the raw table still held it. Assert through `withoutGlobalScopes()`.

**Schema**

- **The migrations are not the schema, and a migration's WORDING is not its column.** This file claimed `delivery_boys` lacks both commission columns; the dump refuted it. And **`$table->float()` emits a MySQL `double`** — measured on MariaDB 10.11, `2500000.49` round-trips exactly — so money off such a column is NOT `MetricCaveat::FLOAT_PRECISION`'s basis; a caveat was attached and withdrawn on exactly that. Check `Schema::hasColumn()`, a dump, and `SHOW CREATE TABLE`.
- `customers.password_otp` is `INTEGER` but the web reset writes a 60-char bcrypt hash (P01-SEC-13,
  migration prepared, **not applied**).
- **GATE F is CLOSED (2026-11-02).** All 15 tables and 3 columns have migrations whose structure is
  **measured, not inferred** (`App\Support\Database\GateFProductionSchema` carries
  `docs/GATE-F-VERIFIED-SCHEMA.md` §2 verbatim). Promotion is a **no-op against production by
  design**: it aligns *fresh* environments and reconciles nothing live. Each migration calls
  `GateFSchemaGuard::assertCompatible()` rather than trusting `hasTable()` and **throws** naming
  every disagreement; every `down()` is a documented no-op — two drafts dropped a column *because*
  it existed and a rollback destroyed 45 `cost_price` values. Proved on a real server by
  `verify-gate-f-migrations-on-mysql.php` (29 checks, 0 failed).
- **A ROW LOCK TAKEN BEFORE A PLAIN `COUNT(*)` IS WORSE THAN NO LOCK, AND "PUT THE LOCK FIRST" IS
  NOT THE CORRECTION** (2026-12-06, measured on MariaDB 10.11 by
  `verify-coupon-redemption-cap-on-mysql.php`, 8 concurrent redemptions of a coupon capped at 1).
  Under InnoDB's REPEATABLE READ a plain read answers the snapshot pinned at the transaction's
  **first** consistent read; only a locking read (`FOR UPDATE`) sees the latest committed version.
  So `lockForUpdate()` on the parent row followed by plain counts wrote **8** of 1 — more than the
  unguarded code wrote in the same run (**5**) and more than the same guard with no transaction at
  all (**3**) — because unlocked writers merely interleave and some lose by luck, while every
  waiter on a lock wakes holding a pre-queue snapshot, which makes the duplicate *deterministic*.
  **The lock goes on the COUNTS the decision rests on, and the snapshot is pinned by whatever the
  caller read FIRST** (`Coupon::findByExactCode()` there), so re-ordering the lock cannot fix it.
  Both broken shapes are kept as permanent controls in that harness. Two corollaries: a locking read
  over a JOIN onto an **unindexed** table locks every row it EXAMINES — measured, the whole of
  `order_billing_details`, i.e. every tenant's, so lock the side you have an index on and read the
  join plain; and `lockForUpdate()` compiles to **nothing** on SQLite, which is single-writer, so no
  Feature test in this repository can fail for any of the above.
---

## 2. Phase 02 — streamlined working rules (owner instruction, 2026-10-25)

**Three standing principles**

1. Preserve every approved change; inventory existing work and do not blindly merge experimental or redundant branches.
2. Preserve Flutter and Lynomia Chat compatibility, including their API contracts, and existing WorkDo functionality.
3. Green CI is necessary evidence, not proof that a production release is ready.

**Autonomous execution:** Phase 02 Merchant Experience design and isolated engineering are authorised. Review existing Discovery/design work, implement small coherent slices, run relevant tests, perform independent review on risky changes, and commit/push to a dedicated Phase 02 branch **without repeated owner check-ins**. Prefer targeted UI/contract tests per slice; run the complete required CI gates at integration milestones and final review. Do not manufacture green results or weaken checks.

**Only escalate genuine decisions:** ask the owner for production deployment, merges to `main`, persistent migrations or destructive live-data operations, secret/credential rotation, material changes to prices/payments/stock/business rules or public API compatibility, vendor licence issues, or departures from the six-phase approved scope. Existing approved decisions need no repeated approval.

**Safety boundaries:** Keep tenant isolation, permissions, payments and personal data protected. Do not rewrite history or force-push. Never commit secrets, dumps, or real customer data. Do not edit vendored `packages/workdo/` (except first-party `LynomiaChat`) as a shortcut. Coordinate security incident P1-SEC-40 (#120) independently; UI work does not remediate the database dump exposure. No production access, migration or deployment is implied by this Phase 02 authorisation.

**Scope precedence:** The owner-approved six-phase Master Product Plan / Decision Register v1.0 (2026-10-14) defines the product scope. Phase 02 is Merchant Experience for both merchant web and Flutter; Phase 03 is Storefront, Phase 04 Commerce, Phase 05 Marketing & Analytics, Phase 06 SaaS & Super Admin. Discovery and `docs/design-system/` supply evidence and reusable foundations; older differently numbered roadmaps do not override the approved plan.

---

## 3. Tests

```bash
php artisan test --testsuite=Unit        # 8934 passed +1 skip, ~7 min. CI RUNS THIS AND BLOCKS
php artisan test --testsuite=Contract    # 74 passed — the Flutter API contract. Also blocking
php artisan test --testsuite=Feature     # 16416 passed, 1 skip, ~45 min. SKIPPED if Unit is red
/tenant-check                            # tenancy + security suites (see .claude/commands)
```

**Those counts are indicative, Unit re-measured 2026-12-02 on the integrated tree (8763 passed, 1 skipped, 0 failed) after eight lanes merged, and on 2026-12-01 it read 7903 passed after it had drifted to 7487 against a real 7863 and then 7903 inside one day; nothing asserts them (§4's per-phase figures ARE ratcheted), so they drift — and they drifted AGAIN by 139, 6 and 156 inside the single session that had just corrected them, which is the honest argument for re-measuring rather than quoting. The Feature suite is not green and is not meant to be.** It has **0 accepted failures and 1
accepted skip** (the failure set emptied 2026-11-25 when GAP-014 closed the registration defect its
last entry recorded; an empty set is NOT a licence to park the next red test there) (2 until 2026-11-20, 17 until GATE F closed), declared by name in `.github/known-test-outcomes.json`,
which *requires* a resolved entry to be deleted. The gate asserts the
outcome *set* in both directions — an undeclared failure *and* an unexpectedly-passing declared
failure both fail it:

```bash
php artisan test --testsuite=Feature \
  --log-junit storage/logs/feature-junit.xml \
  --log-teamcity storage/logs/feature-teamcity.txt
php .github/scripts/assert-known-test-outcomes.php \
  storage/logs/feature-junit.xml .github/known-test-outcomes.json \
  storage/logs/feature-teamcity.txt
```

Tests run on **SQLite `:memory:`** with `CACHE_STORE=array` (`phpunit.xml`). Production is MySQL
with `CACHE_STORE=database`. **SQLite's type affinity hides real MySQL defects** — that is how
P01-SEC-13 survived. **A REAL MySQL IS NOT ALWAYS AVAILABLE, AND THIS PARAGRAPH HAS NOW BEEN WRONG IN BOTH DIRECTIONS — WHICH IS THE POINT: IT IS A CLAIM ABOUT A CONTAINER, NOT ABOUT THE PROJECT, SO RE-MEASURE IT RATHER THAN BELIEVING OR DISMISSING IT.** Measured 2026-12-01 in the container of the December account transfer, independently by FOUR lanes and the integrator: no `mysqld`, `mariadbd`, `mysql` or `mysqladmin` on `PATH` or in `/usr/sbin`, no `/var/lib/mysql`, no `/etc/mysql`, `service mariadb start` -> *"mariadb: unrecognized service"*, `apt-get install mariadb-server` -> *"Unable to locate package"*, and the only MySQL package present is `php8.3-mysql`, the client extension. **THAT LAST MEASUREMENT WAS TAKEN WITHOUT `apt-get update` FIRST, AND IT IS THE ONE THAT MADE THE WHOLE PARAGRAPH READ AS A BLOCKER — RE-MEASURED 2026-12-03 IN A CONTAINER WITH THE SAME EMPTY STARTING STATE: `apt-get update -qq` then `apt-get install -y mariadb-server` INSTALLS, `service mariadb start` brings up 10.11.14-MariaDB on `/run/mysqld/mysqld.sock`, and `verify-refund-entitlement-cap-on-mysql.php` then ran 93 checks / 0 failures there.** "Unable to locate package" from a stale index is indistinguishable in the output from a package that is genuinely absent, and four lanes plus the integrator read it the second way; `apt-cache search mariadb-server` after the update lists it. So the FIRST thing to do in a container with no `mysqld` is `apt-get update`, not to conclude the roster cannot run — a row whose residual is a real-engine check is **not** blocked by the absence of a server binary. **TWO THINGS THAT ARE AVAILABLE THERE AND WERE ASSUMED ABSENT, BOTH MEASURED:** Playwright resolves and launches Chromium from the repository with no local `node_modules` (one lane concluded the opposite from an empty `node_modules/` and a second lane then drove a real browser harness successfully — the global install resolves), and **the pinned Flutter 3.47.7 is installable**: `flutter_linux_3.47.7-stable.tar.xz` downloads, and the whole admin app then verifies in place — `pub get --enforce-lockfile` exit 0 with the lockfile byte-identical, `analyze` 0 errors / 0 warnings / 248 infos at the ceiling, `flutter test` 2548 passed / 80 skipped / 0 failed. **The paragraph below is the PREVIOUS container's measurement, kept because it is the one that shows what to do when a MySQL IS present:**  Measured 2026-12-01: `service mariadb start`, then `verify-sec13-migration-on-mysql.php` → **31 checks, 0 failures on 10.11.14-MariaDB**, creating and dropping its own throwaway database. A migration run builds **162 tables** and the committed dev seeder completes. **The one obstacle reads like a permissions failure and is not:** MariaDB's `root` authenticates by **unix socket**, so the CLI works while PDO over `127.0.0.1` answers *"Access denied for user 'root'@'localhost'"* — pass the socket (`/run/mysqld/mysqld.sock`; the scripts take `SEC13_MYSQL_SOCKET` and `config/database.php` already reads `DB_SOCKET`). **So "needs a real MySQL" is NOT an environment blocker here, and any row or decision resting on that premise should be re-measured before it is believed.** **ALL 21 WERE RE-MEASURED ON 2026-12-01 AND NOT ONE WAS BLOCKED BY AN ENGINE — but the lesson is the OPPOSITE of "the rows were lazy", because the premise was hiding two live defects and four dead instruments.** (a) **FOUR HARNESSES WERE ON THE ROSTER AND ASSERTING NOTHING**, which no registration census can see: they built `new PDO("mysql:host=…")` or required a TCP `ssprobe` account nothing creates, so each printed a skip or a precondition banner against a running server — and the one that said *"SKIP: no MySQL reachable at 127.0.0.1"* was being handed `MYSQL_SOCK` by the runner all along. A reader concluded the container had no MySQL; the truth was that the script could not use the one it had. The roster is now **0 failed and 0 SKIPPED** (`docs/development/phase-1/evidence/MYSQL-ROSTER-2026-12-01.md`), the first run in which every harness measured something; **the zero is the fact and the PASS COUNT IS DELIBERATELY NOT QUOTED HERE** — it drifted from 92 to 93 inside this very session, by one harness added after the first run, which is the duplicated-figure hazard this file records elsewhere arriving in the paragraph that was recording it. (b) `P05-GATE-01`'s nine-day-old unverified claim that the settlement reconciler's third leg *"got a SQL error on an empty database"* is **TRUE**: `SQLSTATE 1463 Non-grouping field 'currency_code' is used in HAVING clause`, because `currency_code` sits on all three tables in that leg's FROM and **MariaDB resolves a `HAVING` field by its BARE NAME against the grouping list, discarding the qualifier** — so a qualified ambiguous name matches nothing there even when both columns ARE grouped. Both instruments were blind: the only tool that runs it against a real server ships `'strict' => false`, and SQLite has no `ONLY_FULL_GROUP_BY`. (c) **A HARNESS CAN BE DATE-DEPENDENT, AND THE REQUIRED RUN THEN READS AS A MONEY REGRESSION.** `verify-ana005-sales-collection-on-mysql` seeded its clamp scenario at `startOfMonth()+3` with an unrowed order "yesterday": on the **1st** both anchors leave the month, so 22 checks / 4 failed against *correct* behaviour — same commit, same server, 22 / 0 the day before. Fixed by moving the scenario to an explicit window and its own store; on day 1 no offset inside `this-month` can seed "before the clamp" at all. **So re-measure such a row rather than believing OR dismissing it: three of these four classes are invisible to any census that reads source.** What remains genuinely blocked is blocked by something else, and the rows now say which: human acceptance (`P01-G9`), owner authorisation plus the APP_KEY rotation (`GAP-030`/`GAP-050`), a **restored production copy** that incident #120 forbids bringing here (`P04-FIN-04`, `D-N40`), a browser capture that is memory-bound (`P05-17`), or an owner decision on a CI MySQL service (`P05-03`/`GAP-151`). For anything schema-sensitive, use a real MySQL: `tests/Support/Security/bin/verify-sec13-migration-on-mysql.php` shows the pattern.
**And `php artisan test` is NOT SAFE TO RUN TWICE CONCURRENTLY IN ONE WORKTREE:** a `Storage::fake()` disk lives at `storage/framework/testing/disks/`, shared by every PHPUnit process in that tree, so two runs collide and `PlatformUploaderTypeTest`'s `assertSame([], $this->stored())` fails like a regression — diagnosed, not retried; alone the suite is 7,039 passed, 0 failed (`GAP-314`). **One worktree per concurrent run — and that is the whole restriction: runs in DIFFERENT worktrees are safe, each having its own `storage/`, so parallel integration across worktrees is fine. **AND THE INTEGRATOR BREAKS THIS MOST EASILY, because their run is in the BACKGROUND:** measured 2026-11-26, the consolidated gates' Feature suite was running in `/home/user/wt/int` while the same session ran `php artisan test tests/Unit/Governance` there a dozen times to iterate on document figures, and the gates run had to be discarded and re-run. The rule is not "two SUITES" — it is **two `php artisan test` PROCESSES in one worktree**, and a backgrounded gate is one of them. **AND TWO PROCESSES IS NOT THE WHOLE OF IT: A `git merge` INTO A WORKTREE WHILE A SUITE RUNS THERE CORRUPTS THE MEASUREMENT JUST AS BADLY, AND NOTHING WARNS YOU.** PHPUnit collects the test list up front but reads source **lazily**, so a run spanning a merge measures a MIXTURE of trees. Measured 2026-12-01 by the integrator on its own 67-minute Feature run: **10 failed** against a tree that moved under it, **6** on the settled tree — `SecurityLogInventoryTest`, `StateChangingGetInventoryTest` (both methods) and `DeliveredScreenReachabilityTest` all passed on re-run, and one of them had been about to be escalated as a seven-route security finding. **So a long run is a measurement of one tree only if nothing merges into that worktree while it runs** — and the integrator is the one person who is always tempted to merge meanwhile. Re-verify any failure individually before believing it, or freeze the tree for the duration.** **AND THE WORKTREES ARE ISOLATED WHILE THE SCRATCHPAD IS NOT, WHICH PUT ANOTHER LANE'S DESCRIPTION ON A LANE'S OWN COMMIT.** Measured 2026-12-02: the session scratchpad is one directory shared by every lane, so a lane writing `commit-msg.txt` there and then running `git commit -F` that path committed a *different* lane's message over its own files — caught only because it read `git log` straight afterwards, and amended before pushing. **The rule that keeps suites honest (one worktree each) does not extend to the scratchpad**, so a generic filename there is a race between lanes: a commit message, a suite log a figure is later read back from, a probe script. Pass a commit message on **stdin** (`git commit -F -` with a heredoc), which cannot collide, and give every other scratchpad file a name carrying the branch. The integrator's own history was unaffected for exactly that reason, and all fourteen messages of that batch were verified against their diffs before the push.

**A CENSUS THAT READS COMMENTS CAN BE SATISFIED — OR BROKEN — BY PROSE ABOUT THE THING IT MEASURES.** Hit **eight times**, four on 2026-11-21 alone, in three syntaxes: a PHP docblock naming `MerchantPermissions::allowsAny`, a Blade comment containing the literal `` `<a>` `` while explaining that the call was moved *out* of an anchor, and a CSS comment recording that a draft had used `position: relative`. Use `Tests\Support\StripsSourceComments::sourceWithoutComments()` for PHP; strip `{{-- --}}` for Blade and `/* */` for CSS (`ProductActionOverlayTest` has both). **A SAFE-SET CENSUS HAS TWO AXES AND INVERTING ONLY THE FIRST IS NOT ENOUGH: what counts as SAFE, and how the thing is RECOGNISED.** Measured 2026-12-01: a route-coverage gate inverted the safe set correctly — *a path named by some test* — and then keyed that set on **one spelling of the path**, `/api/admin/<path>` literals. Two harnesses do not write the prefix (one names its **entire** data table bare, so a whole census's coverage was invisible; the other passes relative paths to a helper), and the gate reported **13 undriven routes where there are ZERO** — a figure that reached a requirement row and an owner-facing report before it was withdrawn. *"A path written with the `/api/admin/` prefix"* is a dangerous-spellings list wearing a safe-set costume. **The cheap check is a sanity one: a census that credits none of a known census's coverage should be suspected on that alone.** **AND WHEN A CENSUS HUNTS FOR SOMETHING DANGEROUS, ENUMERATE THE SAFE SET INSTEAD.** A list of dangerous spellings is always short by the one nobody thought of: a concatenation census keyed on `'literal' . $var` was blind to `sprintf`, `implode` and a bare variable as the whole expression, and reported **one** dynamic raw-SQL site where there are **fifteen** — after a live cross-tenant injection had already been found among them (`GAP-338`, `GAP-341`). Inverted to whitelist STATIC (constant strings joined only by `.`), anything else is dynamic **by default** and an unthought-of spelling is caught; validated on a fixture carrying all five shapes plus five static controls. **Scope the search to the block too:** an assertion over a whole 7,000-line stylesheet answers "does this string exist anywhere", and a mutation dropping one component's 44px target survived because another component had the same rule. **AND AN ABSOLUTE LINE CITATION GOES STALE ON ANY INSERTION ABOVE IT — only the ones a TEST covers will say so.** **THE LINE-KEYED CLASS WAS COUNTED AND THE COUNT WAS WRONG, SO DO NOT TRUST A NUMBER HERE — READ THE CENSUS.** This file said SIX inventories were line-keyed and enforced and a SEVENTH — `PaymentController`'s `(Measured anchors: …)` docblock — was *"guarded by NOTHING"*. **Both halves were wrong, and the second in the direction that matters: it WAS guarded, by `PaymeraPostCommitClaimTest`, which holds no citation of its own** — it `strstr`s the marker out of `app/` at run time and reads the key from there, so a ratchet whose key is loaded from somewhere else is invisible to every detector, all of which look for a citation *written in* the file they scan. **The spelling nobody thought of was "no spelling"**, which is the safe-set lesson one step further out than the paragraph above it. Proved by reverting the conversion: the old test is RED on a 190-line insertion, *"Expected: `}` / To contain: DB::beginTransaction"*. So the classification was **EIGHT enforced**, and the practical consequence ran the OPPOSITE way from the one drawn: the seventh was not the cheap case, it was the one where a conversion had to replace a live assertion with a better one. **TWO ARE NOW CONVERTED TO METHOD KEYS (2026-12-02) and the conversion is the thing to copy:** the gateway table's 114 cells across 57 rows are keyed `` `Class::method()` → `anchor` `` — the anchor, not a bare method, because a bare method key collapses three citations that say different things into one cell and **silently empties two set comparisons that are satisfied by two empty arrays**, which is a reduction in what the document states — and the docblock names its four anchors by method and **ORDER**, which asserts the claim the line key never did (the prose says `remember()` is the LAST statement of the tail; *"line 4917 contains remember"* never checked that). Measured at **zero line delta** (6,527 before and after), so none of the 22 observability rows below it moved and no resync was needed — the second reason to convert. Both survived a merge the same day in which another lane re-pointed the OLD keys and moved the file: the method keys passed, 32 cases / 7,206 assertions, and the line numbers would have been wrong again. **TWO this file listed are NOT line-keyed at all** — `StoredFilePathSafetyTest` is keyed by file and count, `OwnedPathRawQueryInventoryTest` on a statement fragment that survives any insertion. **Converting something already safe is wasted risk, so the list mattered in both directions.** Census: `docs/development/evidence/line-keyed-inventory-census-2026-12-01.md` (1,651 PHP files tokenizer-stripped, 475 Markdown, 5,129 citations probed). **A re-pointing tool is the wrong answer anyway: it keeps the key.** Convert instead, and `Tests\Support\ScansPhpMethods` is the shared scanner to use — a second copy of a brace walk is the same hazard as a second copy of a figure, and the second copy was wrong AND passing (`"a{$x}b"` tokenises as `T_CURLY_OPEN`, an ARRAY token whose text is `{`, closing with a plain `}`, so a walk counting `$token === '{'` ends a method inside the string literal: 85 methods truncated, 157,827 characters of `app/` never scanned). And the documentary population is far larger and entirely silent: **147 hard-stale citations across 104 test files and 1,364 across 112 docs — a FLOOR, not accuracy**, since a citation can be stale while still pointing at plausible code, which is the 12-of-13 case where every claim was true and every number wrong. **THE DECISIVE ARGUMENT FOR CITING A SYMBOL: a `\Log::warning` moved from `AccountProfileController.php:2014` to `:2096` — same file, same message, same call — and the ratchet reported it as UNDOCUMENTED. The entry did not rot; the KEY rotted.** The sixth is `tests/Feature/Commerce/GatewayClassificationInventoryTest`, found by an independent review rather than by the change that broke it; the SEVENTH is `SettingsRefusalNamesEveryFieldTest`/`StoreAndStaffRefusalNamesEveryFieldTest`, whose `REPAIRED` map is `line => handler` — lines inserted above the pinned ones in `SettingController` left it citing `'mail_username' => 'required|string|max:50'` where it expects a joined-expression, and it was found by a lane running an unrelated suite, THREE RED TESTS DEEP IN THE REQUIRED FEATURE GATE. The figure in this sentence has now been wrong twice in one day, which is the argument for counting them rather than believing it.** A slice inserted 18 lines of docblock above two cited lines in `NMIPayController`, so `PHASE-04-P5-01-GATEWAY-CLASSIFICATION.md`'s citations at `:322` and `:348` pointed at nothing — a document whose own line 6 says it is ratcheted in both directions by that test, which is **not in the diff that broke it**. **AND A REMOVAL BREAKS A LINE-KEYED INVENTORY TOO, WHICH IS THE HALF NOBODY EXPECTS:** `e0133187d` removed six `SET FOREIGN_KEY_CHECKS` statements from `Utility.php` and reddened THREE censuses, because a removal reads as a tidy-up rather than a census edit. The same commit's author was the integrator and did not notice. Worst variant measured: **12 of 13 citations in one census stale, one by 341 lines, while every entry's CLAIM was still true** — which is what makes a stale citation worse than a wrong one, because it sends a reader to the wrong place to verify a correct statement and they conclude the statement is wrong. A 14-line guard at `Setting.php:29` (2026-11-26) broke all eight `Setting.php:<n>` citations in docs and comments; the gateway table's ratchet caught the one it tests, 35 minutes into a REQUIRED CI job, and the other seven were silent. Measure drift against the commit's own parent (`git show <sha>^:<file>`) — `HEAD~1` is past it once later commits leave the file alone. **BETTER, AND NOW THE CONVENTION: cite the METHOD, not the line.** `ApiController::place_order()` cannot drift and a grep finds it. Measured repo-wide for one method: **four of five `place_order:<n>` citations were stale**, each by a different amount, against a real `3402`; one workstream's own citations went stale four times inside a single task, twice by the change that was citing them (`GAP-304`). **AND A CENSUS OVER SOURCE IS A CENSUS OF A DIFFERENT DOCUMENT THAN THE READER GETS — read the RENDERER.** `Str::markdown` is *GitHub-flavoured* here, so a bare URL, a bare `www.host` (as an **insecure `http://`**) and a bare email all become real anchors a Markdown regex never sees, `html_input => strip` makes a pasted `<a href>` vanish with no link and no error, and `allow_unsafe_links => false` leaves an anchor with **no `href`** rather than no anchor: four regexes over `resources/docs/` missed six link shapes, wrongly refused three, never resolved a cross-article fragment, and shipped a "good link" fixture naming a heading that does not exist (`DocumentationCorpusLinkTest` reads the DOM). **AND DO NOT PIPE A LONG SUITE THROUGH `tail` — THE WAIT GOES BLIND.** Measured 2026-12-01 three times, by three workstreams: `php artisan test ... | tail -N` buffers the WHOLE run, so a backgrounded job's output file sits at **0 bytes** until exit, indistinguishable from a hang. One lane watched a suite **40+ minutes with no byte flushed** and could start nothing else (one process per worktree); another lost a 12-minute run; the integrator's own checkpoint read 0 bytes for ten minutes while progressing normally (598s for 8,038 tests). **Redirect to a file** (`> storage/logs/run.txt 2>&1`) and read that. **And `pgrep -f 'artisan test'` CANNOT tell you whether one is running** — it matches the watcher's own command line, so a loop built on it never exits and reports itself; the integrator read 12-15 phantom processes that way. Wait on the real pid (`kill -0 <pid>`).

**THIS CONTAINER HAS OUTBOUND EGRESS, AND A DOCUMENT SAYING OTHERWISE SENT A FABRICATED BEARER TOKEN TO A LIVE PAYMENT PROVIDER.** Measured 2026-12-02: `https_proxy`/`HTTPS_PROXY` are set to a local agent proxy and `api.paystack.co` is **not** in `no_proxy`, so a PHP `curl_exec()` from a test reaches the internet. `E14-PAYMENT-CALLBACK-REVIEW.md` said *"this environment makes no outbound call to Paystack"* — a claim about the CONTAINER written from a claim about one REVIEW — and a lane acting on it drove a gateway route with a valid plan id, so **every run really sent a probe and a fake credential to `api.paystack.co`**. The lane caught it and rebuilt the case to name a plan id with no row, refused ABOVE the `try` that holds the curl: zero egress, and the refusal flash is a signature only that handler gives (a bare 302 is also what `['auth','xss','setlocate','verified']` gives). **So to drive a gateway handler, choose an input refused BEFORE the outbound call — never a credential-shaped placeholder, never a live provider host — and prove reachability with a signature the handler alone emits rather than a status code.** The corrected sentence is in that document; the general rule is here because it is a property of the machine, not of one review.

Evidence that cannot live in the suite goes in `tests/Support/Security/bin/` as an executable script stating its own preconditions — a conditionally-skipped test would break the declared set.

---

## 4. The six phases — owner-approved product plan

| Phase | Scope | State |
|---|---|---|
| 01 Foundation | security, CI, regression gates, design-system foundation | engineering complete (2026-10-24), **NOT release-ready or accepted** |
| 02 Merchant Experience | merchant dashboard, product/order UX, preferences, search, notifications, onboarding, web and Flutter parity | **owner authorised isolated engineering (2026-10-25); not authorised to merge/release** |
| 02.5 Premium Merchant UI/UX | a separately approved FUTURE polish stage over Phase 02's surfaces | engineering under way; **33 of 52** requirements verified (`MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s per-phase row; NOT asserted — only 03, 04 and 05/06 are). **This read "not started" until 2026-12-02**, against 52 tracked rows, 33 of them VERIFIED COMPLETE, and 72 documents under `docs/development/phase-2.5/` — the same error this table records making for 03–06 until 2026-11-26, in the one row that was left out of the fix. **Still must not be merged into Phase 02**, which is a scope rule and was never the stale part |
| 03 Storefront | themes, visual editor, shopper experience, checkout UX, SEO, **plus a separately scoped Official Website and a bilingual Documentation Center** | engineering under way on the branch; **22 of 38** requirements verified. Not authorised to merge or release |
| 04 Commerce | products, multi-warehouse stock, pricing, fulfilment, COD, returns, channels | engineering under way on the branch; **24 of 48** requirements verified. Not authorised to merge or release |
| 05 Marketing & Analytics | campaigns, loyalty, reports and trustworthy analytics | engineering under way on the branch; counted with 06 below. Not authorised to merge or release |
| 06 SaaS & Super Admin | SaaS subscriptions, support, controls, operations, platform admin, **plus premium Super Admin UX** | engineering under way on the branch (33 documents under `docs/development/phase-6/`, asserted); **05 and 06 together: 6 of 64** requirements verified. Not authorised to merge or release |

This table read "not started" for 03–06 until 2026-11-26, with 48 requirements already verified against 03 and 04 — one "State" column cannot carry §4.1's four states. Figures come from `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s per-phase rows **and are now asserted against them** (`MasterPlanTraceabilityCountsTest::test_the_instruction_file_quotes_the_per_phase_figures`). They were stale on 2026-11-27 — 03 read 36 against a real 38, 04 read 43 against 48, and 05/06 read **1 of 35 against a real 3 of 57**, wrong by 22 recovered requirements. Nothing asserted them, which is the same shape as the eleven docblocks that carried a stale model-caching figure: **a duplicated figure is only safe if something checks it.** **No phase after 02 is authorised to merge or release.** **"Phase 6" names three different things here** (`GAP-181`) — this phase, `docs/discovery/09-DEVELOPMENT-ROADMAP.md` §9's "Arabic & Storefront Experience" (older 0–9 roadmap, subject matter Phase **03**'s), and the Lynomia project's own. A completion report for either of the others is not Phase 06 delivery; all three quoted from source in `docs/development/phase-6/README.md`.

Phase 02 engineering may proceed on its own branch; this does **not** waive Phase 01 acceptance criteria or authorise release to production.

### 4.1 Original-plan traceability is mandatory — never reduce the approved scope

**Before declaring any phase or milestone complete, reconcile every original owner-approved
requirement against `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`. Missing, partial, unverified and
deferred items need explicit dispositions. CI success alone does not establish product-scope
completeness. Never silently reduce the approved scope.**

**The original plan IS in this repository now** — recovered 2026-11-16, committed verbatim under
`docs/development/master-plan/`: the base plan, the same text plus three approved amendments, and
`DECISION-ID-REGISTER.md` with all **181** decision IDs (25 families, 19 previously unknown) and the
12 `EX-*` exclusions. **Three texts are still missing (1 GOV, 2 ARCH) and must not be invented**; 64
ids have family-level content only; the source calls itself a *reorganization*, not the unedited
original — so a figure is alignment with the RECOVERED plan and must say which. **20 recovered
requirements were never tracked at all** — `GAP-182`…`GAP-199` plus `GAP-231`/`GAP-232` (2026-11-24; missed by the census that found the first eighteen).

**Four states, never one label:** engineering complete · original requirement coverage · human
acceptance · production readiness. An engineering-complete phase may still have incomplete original
requirements — Phases 01, 03 and 04 do.

**Two assessments before any completion claim.** A: engineering. B: original-plan coverage — every
requirement accounted for, every deviation and partial named, **every deferral grounded in an actual
owner decision; an engineering report deferring something is not one**. Give **exact totals**, never
a percentage or a sample. If requirements are missing, say so **even when every test is green**.

**Phase 02 keeps its original Merchant Experience scope.** Phase 2.5, 03 and 06 are separate and
must not be started during it, nor absorbed into it — see *Scope boundaries* in the ledger. Phase 02
is not complete until every master-prompt requirement has a verified status or an authorised
exception; `PHASE-02-COVERAGE-AUDIT-2026-10-25.md` traces which do and which do not. Preserve and separately track the outstanding release gates in `docs/development/phase-1/PHASE-01-CLOSURE-EXECUTION.md` and the security incident #120.

---

## 5. Where to look

| | |
|---|---|
| **the plan, and traceability** (read all four) | **`docs/development/master-plan/`** — base (historical, unchanged), +amendments (consolidated), `DECISION-ID-REGISTER.md` (181 ids, exclusions, reconciliation) — then `docs/development/MASTER-PLAN-{SOURCE-VERIFICATION,REQUIREMENT-TRACEABILITY,GAP-REGISTER}.md`: 386 requirements, **208 verified complete, 178 not, +20 recovered and untracked = 198 open** |
| open security findings | `docs/security/P01-SECURITY-WORK-QUEUE.md` |
| the next work package | `docs/development/phase-1/10-NEXT-WORK-PACKAGES.md` |
| token lifetime | `docs/security/P01-TOKEN-EXPIRY-PROPOSAL.md` |
| the OTP-length decision | `docs/security/P01-OTP-LENGTH-COMPATIBILITY.md` |
| design system | `docs/design-system/README.md` |
| schema gaps | **`docs/GATE-F-VERIFIED-SCHEMA.md`** (measured), `docs/GATE-F-SCHEMA-EXPORT.md`, `_gate_f_pending/README.md` |
| phase plan and evidence | `docs/development/phase-1/` |
| **what Phase 02 was actually asked for** | **`docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md`** — the owner's master execution prompt, verbatim and not to be edited. Workstreams A–K, slices P2-00…P2-08, and the completion criteria. Later clarifications are appended to it in their own dated section; status lives in `PHASE-02-TASK-LEDGER.md`, never there. |
| **which master-prompt requirements are tracked** | **`docs/development/phase-2/PHASE-02-COVERAGE-AUDIT-2026-10-25.md`** — the A–K requirement-to-row trace. 50 tracked, 23 partial, **31 missing**; the missing ones became ledger rows in the same change |
| Phase 02 status, evidence, parity, handoff | `docs/development/phase-2/` |
| the Phase 02 acceptance report | `docs/development/phase-2/PHASE-02-ACCEPTANCE-REPORT-AR.md` (Arabic, for the owner) |
| the Phase 0 audit | `docs/discovery/` |

---

## 6. Skills and tooling

### What the repository owns, and therefore what you actually have

**Committed, so it works in every environment:**

- **`.claude/skills/store-syria-laravel-tenancy/`** — the counter-intuitive facts of this codebase
  (Laratrust vs spatie, the operator-first ordering, which models are really scoped, which request
  key a handler reads, the four ways a test passes for the wrong reason, how censuses fail). Read
  it before adding a controller, policy, middleware or query scope, and before reviewing anything
  that touches authorization or tenancy.
- **`.claude/agents/tenant-authz-reviewer.md`** — the read-only reviewer. Use it before committing
  any change to authorization, tenancy, a route's middleware, an order, a payment, or a handler
  that reads an id from request input. Three of the last four packages had a defect found only by
  this review, two of them *in the fix itself*.
- **`.claude/commands/tenant-check.md`** — `/tenant-check`.

**Vendored from `superpowers` (MIT), owner-approved as a three-skill subset. Committed, so these
work everywhere too** — pinned by content hash with every modification disclosed in
`.claude/skills/PROVENANCE.md`:

- **`test-driven-development`** — failing test first. **This project is stricter:** after the fix,
  revert it and confirm the test fails again. The skill's rule catches a test that never ran; ours
  catches a test that passes for the wrong reason, which is the one that has actually bitten here.
- **`systematic-debugging`** — root cause before fix, one hypothesis at a time, stop and reconsider
  the architecture after three failed fixes. Its `root-cause-tracing.md` was localised on vendoring
  to name the pollution this codebase really produces: a process-global Composer `ClassLoader` after
  `loadAddons()`, `Cachable` models under `CACHE_STORE=array`, and memoised container bindings.
- **`verification-before-completion`** — evidence before claims. The same rule as "claim only what
  you executed" below, and worth having twice.

Twelve of upstream's fifteen were rejected, most for a second plan tree beside the ledger, two for
running `git merge`/`git push`. **There is no vendored planning skill, deliberately** — use the ledger.

**Design skills, committed on the owner's instruction (Phase 02), so these work everywhere too:**
`frontend-design` (hash-pinned in `skills-lock.json`), `ui-ux-pro-max`, `design`, `design-system`,
`ui-styling`, `brand`, `banner-design`, `slides`. `frontend-design` for aesthetic direction,
`ui-ux-pro-max` for patterns, typography and accessibility. They **advise** the Store Syria Design
System (`public/css/store-syria-ds.css`, `docs/design-system/`), which stays authoritative.

**Unlike the vendored subset they are not egress-free** — they reference external documentation,
font and API hosts, one of them an AI image API behind a credential. The host set is ratcheted by
`ClaudeConfigurationTest::test_the_design_skills_declare_every_external_host_they_reference`: a new
host fails CI so somebody reads it. Phase 02 has called none of them.

**Still absent, so do not write against them:** `laravel-best-practices`,
`claude-automation-recommender`. This section has been wrong in BOTH directions, so a test asserts it.

The full evaluation of twelve candidates — each read from its real upstream for license, install
mechanics, hooks, egress and credentials — is `docs/tooling/SKILLS-MANIFEST.md`, with routing rules
and nine prohibitions in `docs/tooling/SKILL-USAGE-POLICY.md`. **One is
adopted** (the superpowers subset above). Every other candidate is rejected or deferred, and all of
them are now settled by an owner decision recorded in the manifest — so do not re-ask, and do not
install anything else without a new one.

Two standing conditions worth knowing without opening the policy: **`context7` is permitted for
public framework documentation only** — a query may name a package and version, never this
repository's code, schema, config or customer data; and **`gstack`, `claude-mem` and `strix` must
not be installed**, by owner decision.

The **merchant admin** is **Blade + the vendored Bootstrap 5 WorkDo theme + `public/css/store-syria-ds.css`** — **not Tailwind**. Measured: `@vite` appears in **zero** views, `resources/css/app.css` is referenced nowhere, and there is no `public/build`, so the Tailwind **build** toolchain is installed and never loaded. **The STOREFRONT is different, and this file claimed otherwise until Phase 03 M2 measured it.** Every storefront layout loads `themes/<theme>/assets/js/tailwind.js`, the **runtime JIT CDN**, and the theme markup carries colour as utility classes. Measured on a rendered page: `window.tailwind` is defined and **270–294 rules are injected inline at runtime**. So (a) a utility beats the theme stylesheet on **source order** at equal specificity — tokenising `main-style.css` is necessary and **not sufficient**, which is why `public/css/storefront-appearance.css` exists; and (b) a theme may declare its brand colour **twice**, as `--primary-color` in CSS and again as Tailwind's `primary` in its JS or layout, and the JS value is the one that paints. greentic's two drifted and **18 contrast failures survived a stylesheet that had already been fixed**. techzonix reads the token instead (`hsl(var(--primary))`) and is the pattern to copy. Both are pinned by `tests/Unit/Ui/StorefrontDarkModeLayerTest` and `StorefrontAccessibleNamesTest`; the full analysis is `docs/development/phase-3/PHASE-03-M2-PREMIUM-STOREFRONTS.md`. **There are FOUR copies of `front_end/layouts/app.blade.php`** — one per theme plus the `resources/views` fallback — and the theme's own wins via `Theme::set()` → `prependLocation()`, so a layout-level storefront change must be made four times. `config('theme.active')` is `stylique`, so a store with an empty `theme_id` renders **stylique's** views, not the fallback's. **On the ADMIN side, a layout that `@yield`s never prints a `$slot` it was handed.** Measured 2026-11-10: `layouts/app.blade.php` and `layouts/guest.blade.php` are the WorkDo layouts and contain **zero** `$slot` references, so the two Breeze views still in the `<x-*-layout>` shape rendered **nothing** — perfect chrome, HTTP 200, empty content area, in all four combinations. Both are fixed. **Do not write a new view in that shape**; `tests/Unit/Ui/SlotLayoutViewsRenderTest` fails on it, because the failure is otherwise invisible. Bilingual **Arabic (RTL) and English (LTR)**.
Any UI change must be checked in both directions, and contrast-checked — Claude B's verification
found option names rendering at 1.00:1 white-on-white in dark mode. **MEASURE WITH `APP_DEBUG` OFF.** With it on, a contrast harness measures `span.phpdebugbar-badge` at 3.89:1 and reports extra findings per theme that are not in the product. **The COUNT is however many badges the bar happens to show** — four on one surface, measured **three** on the operator's plan-coupon screens — so the control is the setting, never a number, and a harness that subtracts a constant is wrong on the next surface. Exclude `.phpdebugbar` by ancestor, and say which setting the run used. And a quick colour probe is NOT the instrument: one reported FAIL twice where the real harness read clean, because it measured an anchor's inherited colour on an element that no longer has text, and an un-composited 15% tint. The compositing text-node walk is the instrument.

