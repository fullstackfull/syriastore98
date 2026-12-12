# PRICE-002 — first-party price lists: RESERVED design record (no code built)

**Status:** OWNER-RESERVED. **No code was built or shipped for this.** This file records the design
of the clean additive price-list slice so it is ready to build *when `J18` lands*, as the wave-3
disposition requires.

**Authority / why reserved:**
`docs/development/MASTER-PLAN-WAVE-3-DISPOSITION-2026-12-12.md` (committed `b6b7d794f`), PRICE-002:

> additive tier/price-list work already present (`DiscountStackPolicy`, `WholesaleLinePrice`,
> `PriceExplanation`). **A new first-party price-list structure is owner-reserved on `J18` (stacking
> order) + engine-identity `GAP-346` — building it now would be a conflicting second engine plus
> persistent schema.** The clean additive slice is documented for when `J18` lands.

The hard boundaries (architecture/production, not stale reservations):
- `ARCH-002` / `PRICE-001`: **one central pricing engine** — a new first-party price-list structure
  that governs the base is a conflicting second engine; `GAP-347` is explicit that *"which engine
  should charge is `J18`'s territory and a material money decision — do not close `PRICE-001` by
  choosing an engine."*
- **No new persistent production schema** — a `price_lists`-type table/migration is the production
  boundary (`CLAUDE.md` §2 reserves persistent migrations to the owner; cf. the same disposition's
  `MKT-005`: *"a `vip_tiers` table would violate `ARCH-002`"*).
- **No stacking-order change** — which layer replaces/suppresses which is `J18`.

---

## 1. Verify-first: what ALREADY exists (do not rebuild)

- `app/Support/Commerce/DiscountStackPolicy.php` — declares `LAYER_PRICE_LIST = 'price_list_tier'`
  at **priority 1** (*"it REPLACES the engine, it does not discount its output"*), the stacking
  modes (`STACK_ALL` default / `HIGHEST_PRIORITY_ONLY`), the legacy-compatibility vs explicit
  regimes, and `higherPriorityLayersFor()` / `couponIsSuppressedFor()`.
- `app/Support/Commerce/WholesaleLinePrice.php` — the host-side seam over the vendored
  `WholesaleProduct` quantity-tier engine (the **tier** axis of PRICE-002), with `J17` applied.
- `app/Services/Commerce/PriceExplanation.php` — `PRICE-006`, renders the breakdown for either
  engine.
- The **channel** axis is a registry (`channel_product_rules.price_override`) that `ChannelCatalogue`
  deliberately keeps off every shopper path.

What is genuinely absent (`GAP-186`): a first-party **named price list / per-customer-group** base
price. The disposition's ruling is that building it now crosses the reserved boundaries, so it is
recorded here rather than built.

---

## 2. The clean additive slice to build WHEN `J18` LANDS (design, not built)

This is the slice to implement once the owner has decided `J18` (stacking order) and the `GAP-346`
engine-identity question. It must satisfy: off-by-default, charge-preserving with no configured
list, tenant-safe, no model-cache hazard, and it must fit the existing `LAYER_PRICE_LIST` slot
rather than standing up a parallel engine.

1. **Storage** — a per-store, optionally per-customer-group base price for a product:
   `(store_id, product_id, variant_id DEFAULT 0, customer_group_id NULLABLE, unit_price, is_active,
   priority)`. NULL `customer_group_id` = every customer of the store. `decimal(14,4)` unit price
   (merchant-typed, matching `channel_product_rules.price_override`, not `float`). No FKs
   (match `channel_product_rules`/GATE F). **This table is the owner-reserved persistent schema and
   must only be created with owner authorisation to run the migration** — it is NOT added here.
2. **Reader** — a `DB::table()`-backed `App\Support\Commerce` reader (NOT an Eloquent model: avoids
   the `Cachable` stale-read hazard and the model-caching census). One query, explicit `store_id`
   predicate, the customer-group `OR` inside a `where(Closure)` so `store_id`/`product_id` are not
   annihilated (the `GAP-341` shape). `try`/`catch` → null when the table is absent. A stored
   `unit_price <= 0` or `is_active = 0` reads as "not configured" (the `J17` discipline). "Most
   specific wins": a group row beats a store-wide row.
3. **Value object** — a no-I/O `PriceListRate` (unit price + `customer_group_id` + `variant_id`),
   so the charge path and the preview can name the applied price without a query behind them.
4. **Slot wiring** — consulted as `LAYER_PRICE_LIST` on the host engine `Product::ProductPrice()`
   base resolution, for a non-variant line where the engine resolves the base itself. **Whether a
   configured list SUPPRESSES the sale price / flash sale (replace) or compounds, and in which
   order relative to the wholesale tier, is exactly the `J18` stacking-order decision** — so this
   wiring is only correct to land once `J18` fixes it. `higherPriorityLayersFor()` and
   `PriceExplanation::explainProductPrice()` extend to report/reconcile the `price_list` layer the
   same way they already do for the quantity tier.
5. **Per-customer-group dimension** — the schema + reader carry it; the membership source is the
   first-party `customer_segments` / `customer_segment_members` (MKT-004, Phase 05). The
   shopper money-path should resolve store-wide lists until segment-membership → money is wired
   (a separate follow-up). Reusing `customer_segments` avoids a new group entity (`ARCH-002`).

A reference implementation of exactly this slice (migration + reader + VO + the three wiring edits
+ a full bite/regression test) was prototyped in this lane and **reverted in full** on receiving the
wave-3 guardrail, because it crossed the reserved boundaries (persistent schema + a base-replacing
second source + a stacking decision). It is recoverable from this lane's history if the owner
authorises the slice after `J18`.

---

## 3. What this lane KEPT vs RECORDED-AS-RESERVED

- **KEPT (code):** nothing. No pricing engine was added; no persistent `price_lists` schema or
  migration was added; the discount/price stacking order was not changed; no existing file's
  behaviour changed. `git status` for this lane is this document only.
- **RECORDED-AS-RESERVED:** the first-party price-list structure (table + reader + base-replacing
  slot wiring + customer-group dimension), reserved on `J18` (stacking order) and `GAP-346` /
  `GAP-347` / `PRICE-001` (engine identity), per the committed wave-3 disposition. Section 2 is the
  ready-to-build design.

Confirmed: **no new pricing engine, no persistent price-list schema, no stacking-order change.**
