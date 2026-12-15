<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `P04-CH-01` / `CHAN-001`…`CHAN-004` OBLIGATION 1 — THE CENTRAL CATALOGUE'S PER-CHANNEL RULES.
 *
 * The master plan's §04-G (القنوات والتكاملات التجارية), first bullet, verbatim from
 * `docs/development/master-plan/MASTER-PRODUCT-PLAN-v1.0-BASE.md` and repeated in
 * `DECISION-ID-REGISTER.md`:
 *
 *     - كتالوج مركزي مع قواعد ظهور ونشر وتسعير حسب القناة.
 *       A central catalogue, with rules of VISIBILITY, PUBLICATION and PRICING per channel.
 *
 * `CHAN-001`…`CHAN-004` map to §04-G at FAMILY level only — the section has five bullets against
 * four ids, so no per-id pairing is derivable and the register says so itself. The owner closed
 * that pairing question (`I2`, 2026-12-02: *"No new definition is needed — adopt the recovered
 * plan's §04-G"*) and REFUSED the recommended reduction to obligations 3 and 5 (`J55`), so this
 * obligation is built from the text above rather than deferred.
 *
 * **DEVELOPMENT AND TEST ONLY, exactly as `product_warehouse_stock`, `order_return_inspections`,
 * `module_payment_initiations` and `plan_purchase_intents` are, and for the reason their headers
 * give:** the restriction is on who may run a migration against production, which is the owner's
 * decision and not a property of this file. Nothing here has been run against production and
 * nothing may be without that decision. `ChannelCatalogue::available()` answers false where the
 * tables are absent, so production behaviour is unchanged until somebody decides otherwise.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT WAS THERE BEFORE: NOTHING, MEASURED
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * A census over `app/` and `database/migrations/` for `sales_channel`, `channel_price`,
 * `per_channel` and a channel-visibility expression returns NOTHING — the finding
 * `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s `P04-CH-01` row already records for this obligation
 * (*"NOTHING. No `sales_channel`, `channel_price`, `per_channel` or channel-visibility column or
 * expression anywhere"*). The only `channel` hits in `app/` are `ChannelOrderConflicts`
 * (obligation 3) and the notification channel vocabulary, which is a different subject.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * THE GOVERNANCE DIRECTION, WHICH IS THE WHOLE POINT OF THE WORD «مركزي» (CENTRAL)
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `products` REMAINS the single authoritative catalogue. A row here is a RESTRICTION a channel
 * applies on top of it, never a second catalogue:
 *
 *   - a channel rule may WITHHOLD a product the central catalogue publishes;
 *   - a channel rule may NOT publish a product the central catalogue does not sell.
 *
 * `ChannelCatalogue::publicationFor()` enforces exactly that asymmetry and
 * `ChannelCataloguePerChannelRulesTest` mutation-proves it. `ARCH-002` («عدم تكرار محركات المنتجات
 * والمخزون والطلبات والتسعير.» / no duplicate product, inventory, order or pricing engines) and
 * `EX-002` are why: a table that could publish what the catalogue does not sell would be a second
 * catalogue, and something would then have to reconcile the two.
 *
 * The same asymmetry is why `price_override` is NULLABLE rather than defaulted. Absence means
 * "the central catalogue's own price", which is `Product::ProductPrice()`'s rule including owner
 * decision `J17` (a stored `0` in `sale_price` means *no* sale price). Nothing here changes what a
 * shopper is charged: see `ChannelCatalogue`'s header for the control that pins it.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * THE TYPES, EACH CHOSEN AGAINST A MEASURED FACT
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 *   - `store_id` is `unsignedBigInteger`, matching `products.store_id` and `stores.id`. **It is a
 *     StoreSyria `stores.id` and that is a deliberate difference from `zid_orders.store_id`,
 *     which is ZID's own `varchar(191)` identifier.** `ChannelOrderConflicts`'s header records
 *     that `zid_orders` has no column a tenant predicate could be written against, which is why
 *     any surface over it must be operator-only. These tables do not inherit that problem: every
 *     row here names the tenant, so a merchant-facing surface over them is possible.
 *   - `price_override` is `decimal(14,4)`, NOT a float. `products.price` is `$table->float()`,
 *     which CLAUDE.md records as emitting a MySQL `double` that round-trips `2500000.49` exactly —
 *     so the base column is not the hazard its type suggests. An override is nonetheless a figure
 *     a merchant types and a channel would be charged against, and `decimal` is what this platform
 *     uses where it had the choice (`zid_orders.total`, the wallet columns). The override REPLACES
 *     the base rather than being added to it, so the two types never meet in one expression.
 *   - `publication_state` is a `string(20)` holding a closed vocabulary rather than a MySQL `enum`.
 *     An `enum` needs a schema change to add a state and SQLite does not have one, so the
 *     vocabulary lives in `ChannelCatalogue::PUBLICATION_STATES` and the write door refuses
 *     anything outside it. `ChannelCataloguePerChannelRulesTest` reads that constant rather than
 *     restating the list, so the pair cannot drift.
 *   - NO FOREIGN KEYS, matching `product_warehouse_stock` and the GATE F tables: a `channel_id`
 *     pointing at a deleted channel is answered by the join in every read, and a cascade here
 *     would delete a merchant's pricing on an unrelated delete.
 *
 * `is_ready` carries OBLIGATION 5 («عزل التكاملات غير الجاهزة حتى لا توقف المتجر» / isolate
 * integrations that are not ready so they do not stop the store) into the registry: a channel is
 * NOT ready until somebody records that it is, and `ChannelCatalogue` answers no publishable
 * product for one that is not. `catalogue_authority` carries OBLIGATION 2's «ملكية واضحة للبيانات»
 * / clear data ownership — see `ChannelDataOwnership`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sales_channels')) {
            Schema::create('sales_channels', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id')->index();
                $table->string('code', 64);
                $table->string('name', 191);

                // The merchant's switch. A disabled channel keeps its rules and publishes nothing.
                $table->boolean('is_enabled')->default(true);

                /*
                 * OBLIGATION 5. Default FALSE on purpose: an integration is not ready until
                 * somebody records that it is, so a half-finished connection cannot start
                 * publishing a merchant's catalogue by being merely present.
                 */
                $table->boolean('is_ready')->default(false);

                /*
                 * OBLIGATION 2 — who owns catalogue data for this channel.
                 * `ChannelDataOwnership::AUTHORITIES` holds the vocabulary; the write door refuses
                 * anything outside it.
                 */
                $table->string('catalogue_authority', 20)->default('platform');

                // Applied to a product with no rule row of its own. `withheld` is the safe default.
                $table->string('default_publication', 20)->default('withheld');

                $table->timestamp('created_at')->nullable();
                $table->timestamp('updated_at')->nullable();

                $table->unique(['store_id', 'code'], 'sales_channels_store_code_unique');
            });
        }

        if (! Schema::hasTable('channel_product_rules')) {
            Schema::create('channel_product_rules', function (Blueprint $table) {
                $table->id();

                /*
                 * DENORMALISED ON PURPOSE. `store_id` is derivable by joining `sales_channels`,
                 * and it is stored here anyway so that EVERY statement in `ChannelCatalogue` can
                 * name the tenant in its own WHERE clause. `Product` and `Category` are NOT in
                 * `config/tenancy.php`'s `scoped_models`, so no global scope supplies a predicate
                 * for any principal, and `null_tenant => 'open'` adds nothing when no tenant
                 * resolves. A predicate that had to be reached through a join is a predicate a
                 * future reader can forget.
                 */
                $table->unsignedBigInteger('store_id');
                $table->unsignedBigInteger('channel_id');
                $table->unsignedBigInteger('product_id');

                // This codebase's own spelling for "the product itself, not a variant" is 0,
                // matching `product_warehouse_stock.variant_id`.
                $table->unsignedBigInteger('variant_id')->default(0);

                // «ظهور» — may the channel show it at all.
                $table->boolean('is_visible')->default(true);

                // «نشر» — is it published to the channel. Closed vocabulary, see the header.
                $table->string('publication_state', 20)->default('withheld');

                // «تسعير» — NULL means "the central catalogue's own price". See the header.
                $table->decimal('price_override', 14, 4)->nullable();

                $table->timestamp('created_at')->nullable();
                $table->timestamp('updated_at')->nullable();

                $table->unique(
                    ['channel_id', 'product_id', 'variant_id'],
                    'channel_product_rules_target_unique'
                );
                $table->index(['store_id', 'channel_id'], 'channel_product_rules_store_channel_index');
            });
        }
    }

    public function down(): void
    {
        /*
         * These two tables are created by THIS migration and exist in no production database, so
         * dropping them destroys nothing live — the opposite of the GATE F tables, whose `down()`
         * is a documented no-op because two drafts once dropped a column BECAUSE it existed and a
         * rollback destroyed 45 `products.cost_price` values.
         *
         * The ORDER matters and is not alphabetical: rules first, registry second, so a rollback
         * never leaves rules pointing at a registry that is gone.
         */
        Schema::dropIfExists('channel_product_rules');
        Schema::dropIfExists('sales_channels');
    }
};
