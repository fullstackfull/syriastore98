<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PHASE 05 MKT-005 / GAP-191 — A MEMBERSHIP TIER IS A SEGMENT THE MERCHANT HAS PUBLISHED.
 * =================================================================================================
 *
 * APPROVED FOR DEVELOPMENT AND ISOLATED DATABASE TESTING. **Not applied to production, and applying
 * it needs the owner's separate authorisation** — the same posture as `create_customer_segments_tables`,
 * the three D8 consent tables and the GAP-219 nudge ledger.
 *
 * WHY FOUR COLUMNS ON AN EXISTING TABLE RATHER THAN A `vip_tiers` TABLE. `ARCH-002` forbids a second
 * engine, and `GAP-191` already settled that the VIP half is a segment RULE (`min_loyalty_points`,
 * `min_spend`) rather than a parallel mechanism. A tier therefore needs no assignment machinery of
 * its own: the segment engine already decides who is in it, statically or by rule, and a second
 * membership store would be the thing that disagrees with the first. What was missing is not
 * assignment — it is that **no tier had a shopper-facing identity**, so a merchant could not
 * configure one and a shopper could never see one.
 *
 * THE INTERNAL NAME IS NOT A SHOPPER-FACING NAME, AND THAT IS THE WHOLE REASON `tier_public_name`
 * EXISTS AS A SECOND COLUMN. `customer_segments.name` is what the merchant calls the set on their
 * own screens — "Whales", "Chase in January", "High refund rate" are all legitimate internal names
 * — and the owner has ruled that a shopper-facing surface must not disclose customer-segment
 * definitions. Reusing `name` would have published whatever a merchant happened to type for
 * themselves, in a product where that text was never written for a customer to read. So a tier
 * becomes visible only when the merchant deliberately authors a NAME FOR SHOPPERS and a SENTENCE
 * saying what the tier gives, and switches it on. Three separate acts, and nothing is published by
 * default: `tier_published` is `0`, and a row that predates this migration is therefore private.
 *
 * `tier_benefit` IS WRITTEN BY THE MERCHANT AND NEVER DERIVED. The obvious alternative — generating
 * the sentence from whichever price list the segment governs — would disclose the segment's pricing
 * arrangement to the shopper and, on a shared screen, another customer's price. The merchant says
 * what the benefit is in their own words; the product never infers it from the commercial setup.
 *
 * `tier_rank` BREAKS THE TIE THAT A PROGRAMME MUST BE ABLE TO ANSWER. A shopper can match several
 * published tiers at once — "spent at least 500" and "spent at least 5,000" are both true of the
 * same person — and a page that lists both answers the question "which tier am I in?" with two
 * answers. The highest rank wins, so the merchant orders their own ladder; the default `0` means an
 * unordered set still resolves deterministically (by name) rather than arbitrarily.
 *
 * NO DEFAULT IS A BUSINESS RULE. No threshold, no tier name and no benefit ships with this change:
 * what counts as a VIP is a marketing judgement, and this project does not invent those. The columns
 * are inert until a merchant fills them.
 *
 * ADDITIVE AND REVERSIBLE-IN-PRINCIPLE, REFUSED IN PRACTICE WHEN POPULATED. `down()` drops the four
 * columns only while no row uses them: dropping a published tier's public name would take a shopper-
 * facing label off every storefront that is using it and leave the segment silently private. Two
 * earlier drafts in this repository dropped a column *because* it existed and a rollback destroyed
 * 45 `cost_price` values (CLAUDE.md, GATE F), which is why this refuses instead.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('customer_segments')) {
            return;     // create_customer_segments_tables has not run; nothing to extend.
        }

        // Each column is guarded on its own, so a partially-applied run (MySQL DDL is not
        // transactional) can be completed by re-running rather than failing on the first one.
        Schema::table('customer_segments', function (Blueprint $table) {
            if (! Schema::hasColumn('customer_segments', 'tier_published')) {
                /* The opt-in. 0 = private, which is what every existing row is. */
                $table->boolean('tier_published')->default(false);
            }

            if (! Schema::hasColumn('customer_segments', 'tier_public_name')) {
                /* 60, matching `name`: a tier name is a label, not a sentence. */
                $table->string('tier_public_name', 60)->nullable();
            }

            if (! Schema::hasColumn('customer_segments', 'tier_benefit')) {
                /* 255: one sentence a shopper reads, written by the merchant. */
                $table->string('tier_benefit', 255)->nullable();
            }

            if (! Schema::hasColumn('customer_segments', 'tier_rank')) {
                $table->unsignedSmallInteger('tier_rank')->default(0);
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('customer_segments')) {
            return;
        }

        if (! Schema::hasColumn('customer_segments', 'tier_published')) {
            return;     // never applied here
        }

        $published = Schema::getConnection()->table('customer_segments')
            ->where('tier_published', true)
            ->exists();

        if ($published) {
            throw new RuntimeException(
                'Refusing to drop the programme-tier columns: at least one segment is published to '
                .'shoppers, and dropping them would remove a live storefront label with no record of '
                .'what it said.'
            );
        }

        Schema::table('customer_segments', function (Blueprint $table) {
            $table->dropColumn(['tier_published', 'tier_public_name', 'tier_benefit', 'tier_rank']);
        });
    }
};
