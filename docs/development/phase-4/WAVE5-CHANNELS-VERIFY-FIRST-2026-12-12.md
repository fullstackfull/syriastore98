# Wave 5 sales-channels lane — VERIFY-FIRST disposition for `CHAN-001` / `CHAN-002` / `CHAN-004`

**Branch:** `claude/mp-wave5-channels-1797076476` · **base:** integration `claude/affectionate-mendel-298yrd` @ `621104914` · **2026-12-12.**

## Finding, in one line

This lane was dispatched to BUILD obligations 1, 2 and 4 of §04-G as "the gap". **All three are
already built in the base tree and were verified by execution in this worktree. Nothing was rebuilt.**
This is the same inversion `CLAUDE.md` §4.1 and the filters lane's CUST-003 pass record: a dispatch
written against a stale absence, where the built work was delivered on 2026-12-02…2026-12-06 and the
dispatch had not re-read the tree. The authoritative assessment is the traceability matrix's
`P04-CH-01` row (`IMPLEMENTED - VERIFICATION INCOMPLETE`) and the `CHAN-001 … CHAN-004` family row;
this note is the verification receipt, not a second source of truth.

## Per-obligation disposition

| Obligation | State | First-party code (not vendored) | Dev/test migration (prod-inert) | Verified here |
|---|---|---|---|---|
| **CHAN-001** per-channel visibility / publication / pricing | **already built** | `app/Support/Channels/ChannelCatalogue.php` — three separate rules `is_visible`, `publication_state`, `price_override`; `priceFor()`/`centralPriceFor()` are the OUTBOUND price and the storefront price is left untouched | `2026_12_02_000100_create_sales_channel_tables.php` (`sales_channels`, `channel_product_rules`) | Unit suite green |
| **CHAN-002** governed two-way sync with clear data ownership | **already built** (outbound provider-answer verification is credential-dependent and out of scope — see below) | `ChannelDataOwnership.php` (authority per field, inbound filter, `inboundConflicts()`), `ChannelOutboundSync.php` (`push()` refuses `refused_no_verified_credential` / `refused_no_provider_write_capability` before any egress), `app/Services/ShopifyAdminApi.php::write()` | `2026_12_06_000100_create_channel_sync_states_table.php` | Unit + Feature suites green |
| **CHAN-004** external order import without duplication | **already built** | `ChannelOrderImporter.php` (writes a real `orders` row via `OrderTotalReconciler` / `ProductStockService` / `Order::create` / `OrderBillingDetail` / `OrderNote`, stamped `Order::SOURCE_CHANNEL`), `ExternalOrderImport.php` (the dedup ledger) | `2026_12_02_000200_create_channel_order_imports_table.php` | Unit + Feature suites green; 23/23 mutants caught |

### The dedup key (CHAN-004)

The guard is a **UNIQUE index**, not an application check-then-insert:
`channel_order_imports_external_unique` over **`(channel_code, channel_store_id, external_order_id)`**.
`ExternalOrderImport::claim()` INSERTs and reads the violation as the answer, so two concurrent
importers cannot both decide an order is new. The key is namespaced by the channel's own shop id
(`channel_store_id`), which is wider than a bare `(channel, external id)` and is correct: two shops'
order `#9001` have different tuples and do not collide. A claim with no `local_id` is a seen-but-
unfinished import and is resumable; a resume is re-checked inside the transaction with the row locked
(`lockedLinkFor()`). Zid is NOT routed through this ledger — `zid_orders.zid_order_id`'s own unique
index keeps deciding there — and that separation is asserted.

### Per-channel visibility semantics (CHAN-001)

Governance is one-directional and load-bearing: a channel rule may **withhold** a product the central
catalogue publishes, and may **not** publish one the catalogue does not sell (the alternative is a
second catalogue, which `ARCH-002` / `EX-002` forbid). A non-positive price override prices nothing,
on the read side and at the door (`J17`'s rule applied to the new column). The storefront shopper
price is unchanged by any override — pinned by
`Tests\Feature\Commerce\ChannelCatalogueLeavesTheStorefrontPriceAloneTest`.

### What obligation 2 still needs (not completable in this lane)

- **Provider answer to an outbound write** — that a real Shopify/Woo endpoint accepts the payload and
  the scope suffices. The client and door exist; no credential with `write_products` exists here, and
  the door refuses before egress. This is a hard boundary (no real external-provider call from a test
  or build step), so it is separated from missing code exactly as the owner ruling asked. WooCommerce
  has no outward write client at all and refuses with a deliberately different reason.
- **`J294`** — the missing column tying a Zid store to a Store-Syria tenant. Until it exists there is
  no merchant-facing channel conflict report or channel order list, and `channel_order_imports.store_id`
  is never back-filled for a Zid claim. Owner decision; not engineering's.
- **`J290`/`J291`/`J292`/`J293`** — the inbound default authority, the half-sent-push retry policy and
  who triggers a push, all material changes to prices/stock reserved to the owner.

## Verification by execution (this worktree)

- `php artisan test tests/Unit/Commerce/{ChannelOrderImport,ExternalOrderImport,ChannelCataloguePerChannelRules,ChannelDataOwnership,ChannelOutboundSync,ChannelSyncLedger,MerchantChannelAccess,ChannelImportMutationRosterIsLive}Test` → **152 passed, 5141 assertions**.
- `php artisan test tests/Feature/Commerce/{ZidExternalOrderImport,ChannelInboundOwnership,ChannelCatalogueLeavesTheStorefrontPriceAlone,ChannelOrderConflicts,ChannelInstallIsolation,MerchantChannelScreen,MerchantChannelImportScreen,MerchantChannelSyncScreen,Ord007ManualOrderChannel}Test` → **103 passed, 532 assertions**.
- `python3 tests/Support/bin/mutate-chan004-external-order-import.py` → **ALL CAUGHT (23/23)**, the
  independent bite-test that the obligation-4 guard is load-bearing in every limb. The exact
  twice-import regression this lane was asked to add already exists:
  `Tests\Unit\Commerce\ChannelOrderImportTest::test_importing_the_same_external_order_twice_creates_one_order`
  (first `IMPORTED`, second `ALREADY_IMPORTED`, exactly one `orders` row, stock moved once), with the
  end-to-end Shopify variant
  `Tests\Unit\Commerce\ChannelOrderImportTest::test_a_shopify_order_body_is_imported_once_however_often_it_is_fetched`
  and the shared-namespace guard
  `Tests\Unit\Commerce\ChannelOrderImportTest::test_a_second_store_sharing_a_shop_identifier_is_refused_and_not_handed_the_first_stores_order`.

## Tenancy caveat carried forward (unchanged, restated so a later surface is bound by it)

`zid_orders.store_id` is **Zid's own store id**, not a `stores.id`, and `zid_stores` links it to a
Delivery Syria account rather than to a tenant. Any channel conflict/import/report surface that joins
on it must stay **operator-only** and must not become a merchant report without `J294`'s column.
`ChannelOrderImporter` never derives a tenant from the channel's strings — `$storeId` is the resolved
principal from `MerchantChannelAccess::storeIdFor()`, and `channel_store_id` / `external_order_id` key
the dedup claim only. Every catalogue read carries an explicit `store_id` because `Product` and
`Category` add no tenant predicate.

## For the integrator (one carry-forward, not actioned here)

`P04-CH-01` records that `IMPLEMENTATION-BACKLOG-2026-12-02.md` Bucket 2 #11 and its Bucket 4 row
still describe obligation 4 as outstanding and delivery as two of five; all five are built and the
label is the only thing understating it. Re-terming the backlog, the `P04-CH-01` status term and the
`GAP-189` next-action belongs to the integrator in one place (the per-status totals and the per-phase
table are asserted against each other and against `CLAUDE.md`), so this lane left them unedited and
records the discrepancy here instead.
