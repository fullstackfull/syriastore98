<?php

use App\Support\Database\ProductCustomisationSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `PRD-003` — TEXT, FILE AND COLOUR CUSTOMISATIONS THAT ATTACH TO A PRODUCT.
 * =================================================================================================
 *
 * The decision, verbatim from `docs/development/master-plan/DECISION-ID-REGISTER.md`:
 *
 *     PRD-003  متغيرات وخيارات وتخصيصات نصية وملفات وألوان.
 *              Variants, options, and text/file/colour customisations
 *
 * Variants and options were already built. `tests/Unit/Commerce/PrdCustomisationAndCollectionsTest`
 * measured the three that were not, and this migration answers them:
 *
 *   TEXT    ORDER-LEVEL ONLY. The vendored `AdditionalFieldInCheckout` collects its fields ONCE
 *           at checkout and stores them in `checkout_additional_fields(order_id, field_name,
 *           value)`. There is no product column, so a merchant cannot say *"this mug takes an
 *           engraving"* — only *"every order may carry one note"*, for the whole basket.
 *   FILE    ORDER-LEVEL ONLY, and worse: `checkout_attachments(product_order_id, attachment)` is
 *           ONE attachment per order, so two personalised items in one basket cannot both carry
 *           their own artwork.
 *   COLOUR  ABSENT from both field-type vocabularies — and both live under `packages/workdo/`,
 *           which this project does not edit. The colour type is therefore declared in a
 *           first-party vocabulary, {@see \App\Support\Catalogue\CustomisationFieldType}, and the
 *           two vendored lists are untouched.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * TWO TABLES: THE OFFER AND THE ANSWER
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 *   `product_customisations`        what THIS PRODUCT may be customised with — the merchant's
 *                                   definition. One row per field per product.
 *   `product_customisation_values`  what ONE SHOPPER asked for on ONE line — the answer.
 *
 * They are separate because they have different lifetimes and different owners. A merchant renames
 * "Engraving" to "Personalisation" and every past order must keep saying what it said; a merchant
 * deletes a field and the orders that used it must not lose their text. So the answer row SNAPSHOTS
 * `label` and `type` at the moment it is written and never reads them back through the definition.
 * That is the same split `order_fulfilment_stages` made for actor history and the one
 * `carts.product_name_snapshot` already makes for a delisted product's name.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * WHERE THE CUSTOMISATION **PRICE** WOULD GO — `PRD-004`, DELIBERATELY ABSENT
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `PRD-004` is *«حفظ خيارات التخصيص والسعر في سجل الطلب»* — store the customisation choice AND ITS
 * PRICE in the order record. The choice is what this migration stores. **The price is not here**,
 * because that same missing column is `PRICE-003`'s object and is being built by another
 * workstream; two tables gaining the same column from two directions is how two answers to one
 * question get written. No price, surcharge, amount or fee column is created here, and no existing
 * price column is read or altered.
 *
 * The shape is chosen so the price is an ADDITIVE change rather than a rewrite, and the two places
 * are named so whoever does it does not have to re-derive them:
 *
 *   1. **The offer.** A per-OPTION surcharge is a third key inside the existing `options` JSON
 *      (`{value, label}` → `{value, label, surcharge}`): no migration at all. A per-FIELD surcharge
 *      that does not vary by option is one nullable decimal column on `product_customisations`.
 *   2. **The record.** One nullable decimal column on `product_customisation_values`, written by
 *      the same code that already writes `label_snapshot` and `type_snapshot` beside it. THAT is
 *      what makes `PRD-004`'s *"in the order record"* true — and it is the reason the answer row is
 *      per ORDER LINE rather than per order. An order-level answer, which is what the two vendored
 *      tables store today, has nowhere to put a price that belongs to one line of the basket.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * `order_id` AND `cart_id` ARE BOTH NULLABLE, AND EXACTLY ONE IS SET
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * A shopper answers the fields when the line goes into the BASKET, and the line becomes an order
 * later — so the answer has to outlive the cart row and attach to the order when there is one.
 * `App\Services\ProductCustomisationAnswers` writes `cart_id` first and re-points the same rows to
 * `order_id` at checkout, which keeps ONE row per answer for its whole life rather than copying it
 * and leaving two records that can disagree. A CHECK constraint forcing exactly one is deliberately
 * not added: MariaDB and SQLite disagree about enforcement and the invariant is the service's,
 * which is where it can produce a readable refusal.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * `store_id` ON BOTH, NO FOREIGN KEYS, AND EVERY PREFIX A SAFE STATE
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `Product` is NOT in `config/tenancy.php`'s `scoped_models`, so `StoreScope::isActiveFor()`
 * short-circuits and adds **no predicate for any principal**; `null_tenant => 'open'` adds none
 * when no tenant resolves either. So both tables carry `store_id`, every statement names it, and
 * the value comes from the PRODUCT ROW or `getCurrentStore()` — never from `$request->store_id`.
 *
 * No foreign keys, for `order_fulfilment_stages`' reason: `products` and `orders` are read by 70
 * vendored modules and a real FK changes what a `DELETE` does for all of them.
 *
 * Schema grammars here inherit `$transactions = false`, so a partial run leaves what it leaves. The
 * two statements are ordered offer-then-answer and each creates a whole table, so the reachable
 * states are: nothing; the definitions alone; both.
 * `App\Services\ProductCustomisationAnswers::available()` answers false unless BOTH are present and
 * every entry point asks it first, so a half-run leaves the feature absent rather than half-wired.
 */
return new class extends Migration
{
    public function up(): void
    {
        /* Assert compatibility rather than trust the name — see the collections migration's header. */
        ProductCustomisationSchema::assertCompatible();

        if (! Schema::hasTable('product_customisations')) {
            Schema::create('product_customisations', function (Blueprint $table) {
                $table->bigIncrements('id');

                /* The tenancy predicate. Not inherited from a scope — see the header. */
                $table->unsignedBigInteger('store_id');

                /*
                 * THE COLUMN THAT MAKES THIS A PER-PRODUCT CUSTOMISATION. Its absence from
                 * `checkout_additional_fields` and `checkout_attachments` is the whole gap.
                 */
                $table->unsignedBigInteger('product_id');

                /* One of `App\Support\Catalogue\CustomisationFieldType` — `colour` among them. */
                $table->string('type', 16);

                /* What the shopper reads above the input. */
                $table->string('label', 191);

                $table->string('help_text', 255)->nullable();

                /* Whether the line may be added to the basket without an answer. */
                $table->boolean('required')->default(false);

                $table->unsignedInteger('position')->default(0);

                /* 1 offered, 0 withdrawn. Withdrawn rather than deleted keeps past answers readable. */
                $table->tinyInteger('status')->default(1);

                /*
                 * The merchant's own ceiling for a text answer, so an engraving plate that fits 20
                 * characters can say so. NULLABLE — no ceiling beyond the column's own.
                 */
                $table->unsignedInteger('max_length')->nullable();

                /*
                 * The choice list for `select` and the swatch list for `colour`: a JSON list of
                 * `{value, label}`. `CustomisationFieldType::cleanOptions()` is the only writer and
                 * puts every colour through the SHARED colour rule, so a swatch cannot carry
                 * anything a style sink would not accept.
                 *
                 * NO PRICE KEY — see the header. A per-option surcharge is a third key here when
                 * `PRICE-003` lands, which is why this is JSON and not two more columns.
                 */
                $table->json('options')->nullable();

                $table->timestamps();

                /*
                 * The product editor's read is "this store's fields for this product, offered
                 * ones first". `store_id` leads because it is the predicate every statement names.
                 */
                $table->index(['store_id', 'product_id', 'status'], 'product_customisations_store_product_index');
            });
        }

        if (! Schema::hasTable('product_customisation_values')) {
            Schema::create('product_customisation_values', function (Blueprint $table) {
                $table->bigIncrements('id');

                $table->unsignedBigInteger('store_id');

                /* The field answered. Kept even after the field is withdrawn — see the header. */
                $table->unsignedBigInteger('customisation_id');

                /* Denormalised from the field so a line's answers read without a second join. */
                $table->unsignedBigInteger('product_id');

                /* Exactly one of these two is set; the service holds the invariant. */
                $table->unsignedBigInteger('order_id')->nullable();
                $table->unsignedBigInteger('cart_id')->nullable();

                /*
                 * THE SNAPSHOTS. What the field was CALLED and what TYPE it was at the moment this
                 * was answered. Renaming or retyping the definition must not rewrite history, and
                 * a merchant reading a two-year-old order must see the words the shopper saw.
                 */
                $table->string('label_snapshot', 191);
                $table->string('type_snapshot', 16);

                /*
                 * The answer. `text` rather than `string` because a `textarea` gift message is not
                 * 255 characters; a `colour` holds the cleaned CSS colour and a `select` the chosen
                 * option's `value`.
                 */
                $table->text('value')->nullable();

                /*
                 * A `file` answer's stored path. SEPARATE from `value` and not overloaded onto it,
                 * because a path is judged by `App\Services\StoredPathPolicy` and a free-text answer
                 * is not — one column holding both would mean one of the two rules is applied to
                 * the wrong rows.
                 */
                $table->string('file_path', 255)->nullable();

                $table->timestamps();

                /* The merchant's order screen: "every answer on this order". */
                $table->index(['store_id', 'order_id'], 'pcv_store_order_index');

                /* The basket: "every answer on this cart line". */
                $table->index(['store_id', 'cart_id'], 'pcv_store_cart_index');

                /*
                 * One answer per field per line. The conflict target `upsert()` needs, and the
                 * reason a double-submitted basket form cannot leave two engravings on one mug.
                 * `cart_id` is in the key rather than `order_id` because the row is written at the
                 * basket and only re-pointed later; a NULL in a MySQL unique key does not collide,
                 * which is exactly right once the row has moved to an order and the service's own
                 * `order_id` predicate takes over.
                 */
                $table->unique(['cart_id', 'customisation_id'], 'pcv_cart_customisation_unique');
            });
        }
    }

    /**
     * A DOCUMENTED NO-OP, for the reason every data table here has one.
     *
     * `product_customisation_values` holds WHAT A SHOPPER ASKED FOR ON AN ORDER THEY PAID FOR — the
     * name engraved on a gift, the artwork uploaded for a print. Nothing reconstructs it: the two
     * vendored tables that used to hold a weaker version of it are not written by this code and
     * never held a per-line answer at all. A `down()` that dropped this would destroy the only
     * record of what a merchant has to make.
     *
     * Two GATE F drafts dropped a column *because* it existed and a rollback destroyed 45 real
     * `cost_price` values. Removing these tables is a deliberate operator action, not a rollback.
     */
    public function down(): void
    {
        // Intentionally empty. See the method docblock.
    }
};
