# Integration — Deferred Work

Everything here is **DEFERRED on purpose**: Store Syria's customer API is unfinished and moving, and the compatibility matrix found **0 of 167 distinct Flutter calls compatible** at `1eebc721`. Nothing below was started, except that two of the app-side regression-protection items at the end (API-1, API-2) are done. Ids (`GAP-nnn`) refer to [`BACKEND-GAP-REGISTER.md`](BACKEND-GAP-REGISTER.md); statuses to [`API-CONTRACT-MATRIX.md`](API-CONTRACT-MATRIX.md); app-side ids (`SS-n`) to `docs/project/IMPLEMENTATION-BACKLOG.md`.

## What is explicitly not done in Phase 0/1 (and why)

| Not done | Reason |
|---|---|
| Any Store Syria endpoint, host or payload shape in the app | rule `backend-integration.md`: only after the matrix marks an endpoint `EXISTS_COMPATIBLE` at a recorded commit **and** a fixture-based contract test exists |
| Replacing or "adapting" the legacy API calls | the legacy backend stays the backend of record; adapters are second implementations behind the existing repository interfaces |
| Changing the app to fit today's backend (e.g. removing screens for missing APIs) | feature preservation: gaps go to the register, features stay |
| A remote `MerchantConfigSource` | no per-store app-config endpoint exists (GAP-006/GAP-140 family); the model, validation and resolver are implemented, the source is not |
| Any write to the Store Syria repository | read-only by project rule |

## Preconditions the backend must meet before any adapter is worth building

Taken from the register's own ordering (Waves 0–1); an adapter for a flow can start when its row set is `EXISTS_COMPATIBLE`.

1. **Access model** — a way to sign in again (login route was deleted, GAP-020) and anonymous/guest access or a public bootstrap (GAP-001); today every `*-guest` route still requires a Bearer token.
2. **Contract** — a stable response/error envelope with real HTTP statuses (GAP-002) and token-bound customer identity: every customer endpoint derives the customer from the bearer token and ignores any client-supplied customer id, and the adapter drops the legacy customer id (account-delete path segment, digital-payment body field) (GAP-004, with authorization fixes GAP-080/101/103; details withheld from the public repository (D-023); see the owner's private security record).
3. **Public per-store configuration** — a stable store key, bootstrap config (name, branding, languages, currencies, features, `min_app_version`) (GAP-006/007/140; see `docs/architecture/CONFIGURATION-CONTRACT.md` for the wire format proposed by the app).
4. **Security fixes that exist today on the customer surface** — they must be closed before real shopper traffic reaches them: GAP-005 (logging/privacy), GAP-022 (authentication), GAP-029 (authorization), GAP-062 (input validation), GAP-105 (secrets handling), GAP-025 (authentication). Details withheld from the public repository (D-023); see the owner's private security record; status as recorded in the private record.
5. **Owner decisions** that gate whole families: guest access (GAP-001), envelope policy (GAP-002), order writer (GAP-100), customer wallet vs the contained GATE F tables (GAP-107), loyalty/referral model (GAP-090/122), native chat vs external channel (GAP-121), theme authoring surface (GAP-143), single store vs marketplace (GAP-147), Firebase project custody (GAP-008).

## Adapter work, in the order the backend can unblock it

| Id | Adapter (app side) | Blocked by | First deliverable when unblocked |
|---|---|---|---|
| SS-1 | Remote merchant-config source with ETag/revision cache and schema-version fallback | per-store config endpoint, stable store key | `MerchantConfigSource` implementation + recorded-fixture tests (no network in CI) |
| SS-2 | Auth adapter: register, login, forgot-password/OTP, logout, delete account | GAP-001/002/004/020/022, OTP provider decision | contract tests on recorded responses; Firebase/OTP strategy decided |
| SS-3 | Catalogue adapter: categories, brands, products, details, search, related, reviews | GAP-060..063, 070, public (guest) access | mapping from `{status,message,data}` + raw Eloquent rows + root-relative image paths |
| SS-4 | Cart/coupon/shipping/checkout adapter | GAP-083/084/088/100..103/105/106 | server-quoted totals; payment-method list (method id, name, enabled flag) |
| SS-5 | Orders/tracking/returns/refunds adapter | GAP-080/081/104/111/112 | order list/detail/track mapping |
| SS-6 | Notifications: FCM token registration, topics | GAP-008 (Firebase custody), per-customer token table | multi-device tokens; topic naming per store |
| SS-7 | Wallet, loyalty, chat, support, referral adapters | GATE F (wallet), GAP-090/121/122 | each stays behind its `AppFeature` flag until the backend supports it |
| SS-8 | Dynamic-theme payload provider (`/theme/home`-style) | GAP-143 (theme authoring surface); today the app's theme engine consumes a custom endpoint that Store Syria does not provide | schema parity tests against `test/dynamic_theme_*` fixtures |

## Regression protection to put in place first (all app-side, no backend needed)

- `API-1`: typed `LegacyEndpoints` catalogue behind the existing golden test (159 paths now; 158 when API-1 landed, API-2 added `/api/v1/cash`). **DONE** on this branch (backlog API-1).
- `API-2`: extract `DioClient` caching/dedupe into a testable class and add header/cache/dedupe tests; route the five multipart repositories through it (OI-027). **DONE** on this branch (backlog API-2, C-020); multipart uploads now go through `sendMultipart`, enforced by `test/transport_guard_test.dart`. OI-043 (availability; details withheld from the public repository (D-023), see the owner's private security record) and OI-046 (architecture debt: the twelve repositories that still import `main.dart` or use `Get.context`) remain open.
- Envelope-agnostic response mapping layer, so a Store Syria `{status,message,data}` envelope can be translated without touching controllers.
- Contract-test harness that replays recorded fixtures from `docs/integration/evidence/` rows.

## Review cadence

At the start of each integration session run the drift check in `STORE-SYRIA-SNAPSHOT.md`. If any contract-defining file changed, re-derive the affected matrix rows before building anything, and record the new commit in `docs/project/CHANGELOG.md`.
