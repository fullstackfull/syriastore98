<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `P05-09` / `MKT-001` / `MKT-008` — A MERCHANT'S CAMPAIGN, AND WHAT HAPPENED TO EACH RECIPIENT.
 * =================================================================================================
 *
 * `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s `P05-09` row is *"campaign management is not blocked;
 * campaign outcome measurement is"*, and nothing in the product composed a campaign at all: the
 * Marketing section offered coupons, flash sales, a newsletter list and a recovery queue, and no
 * way to write a message to a segment. These two tables are the record that lets that exist.
 *
 * DEVELOPMENT AND TEST ONLY. No production migration is authorised by this change and none has been
 * run. `down()` is a real drop here — unlike the referral and loyalty migrations, these tables hold
 * no money and no balance owed to anybody, and a campaign that cannot be re-created from the
 * merchant's own screen is a draft, not an obligation.
 *
 * -------------------------------------------------------------------------------------------------
 * THE RECIPIENT TABLE STORES NO ADDRESS, AND THAT IS THE DECISION WORTH READING
 * -------------------------------------------------------------------------------------------------
 *
 * `contact_hash` is {@see \App\Support\Marketing\ContactAddress::hash()} — the same per-store HMAC
 * the consent ledger keys on — and `contact_mask` is the display form
 * ({@see \App\Support\Marketing\ContactAddress::mask()}), e.g. `a****@example.com`. The real address
 * is never written here. Three consequences, all of them wanted:
 *
 *   1. **A campaign report is not a mailing list.** `MKT-008`'s own guide article records that an
 *      exported spreadsheet of addresses is the commonest way a small shop loses its customers'
 *      data; a per-recipient outcome table that carried addresses would be that spreadsheet with a
 *      different name, and one that every staff member holding `Manage Marketing` could read.
 *   2. **The hash is the join to consent.** "Why was this person excluded?" is answered by the same
 *      key the ledger uses, so the two cannot disagree about who a contact is.
 *   3. **The address is re-read from `customers` at send time, never from here.** A recipient row
 *      is a record of a past decision; it is not an instruction to send anywhere. So an edited row
 *      cannot redirect a message, which is the defect shape CLAUDE.md calls this codebase's most
 *      productive.
 *
 * `customer_id` IS NULLABLE BECAUSE A CONTACT NEED NOT BE A CUSTOMER ROW. Today every audience is
 * resolved from `customers`, but a newsletter subscriber who never registered is the obvious next
 * audience and would have no id; a column that forced one would have to be faked.
 *
 * -------------------------------------------------------------------------------------------------
 * `store_id` ON BOTH TABLES, AND NEITHER MODEL IS IN `config/tenancy.php`
 * -------------------------------------------------------------------------------------------------
 *
 * There is no model at all: {@see \App\Support\Marketing\Campaigns} is a `DB::table()` repository,
 * for the reason `ReferralRewards` records and CLAUDE.md states — `app/Models/` is censused against
 * a paragraph in CLAUDE.md, and a table whose every read already has to carry an explicit store
 * predicate gains nothing from a global scope that `null_tenant => 'open'` makes inert for a console
 * command. The predicate is written once, in that class, and asserted by its own tenancy test.
 *
 * `store_id` is carried on the CHILD table as well as the parent. Denormalised on purpose: the
 * sender writes a recipient row per contact and a per-row join to its campaign to learn the tenant
 * would be both slower and a place to get it wrong. `MarketingNudgeSend` and
 * `CustomerSegmentMember` both do the same.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('marketing_campaigns')) {
            Schema::create('marketing_campaigns', function (Blueprint $table) {
                $table->id();

                $table->unsignedBigInteger('store_id')->index();
                $table->unsignedBigInteger('created_by')->nullable();

                $table->string('name', 160);

                /*
                 * `channel` IS A COLUMN THOUGH ONLY ONE VALUE IS OFFERED. Email is the only channel
                 * with a wired consent seam and a canonical address identity
                 * (`config/marketing_consent.php` reads `enforce` as `report` for phone channels
                 * because phone identity is not canonical), so SMS and WhatsApp campaigns are not
                 * offered. Storing the channel now means the day one is offered, the existing rows
                 * do not have to be guessed at.
                 */
                $table->string('channel', 16)->default('email');

                $table->string('subject', 200);
                $table->text('body');

                /*
                 * NULL MEANS "EVERY CONSENTING CONTACT IN THE STORE" and it is a deliberate,
                 * nameable audience rather than an unset field: a merchant who has one list and no
                 * segments must be able to write to it. The composer labels it as such, and the
                 * preview counts it like any other audience, so it cannot be chosen by accident.
                 *
                 * NO FOREIGN KEY. `customer_segments` rows are deletable by the merchant, and a
                 * campaign already sent must keep saying which audience it was aimed at even after
                 * the segment is gone; `segment_name_at_send` is why the name is copied too.
                 */
                $table->unsignedBigInteger('segment_id')->nullable();
                $table->string('segment_name_at_send', 160)->nullable();

                $table->string('status', 16)->default('draft')->index();

                $table->timestamp('scheduled_at')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('finished_at')->nullable();

                /*
                 * THE FOUR COUNTS ARE A RECORD, NOT A CACHE. They are written once, when the send
                 * finishes, from the recipient rows the same run wrote — so the list screen does not
                 * run four aggregate queries per row. `CampaignCountsAgreeWithRecipientsTest`
                 * asserts they equal the rows, in both directions, because a figure stored twice is
                 * only safe when something checks it (CLAUDE.md §4.1).
                 */
                $table->unsignedInteger('eligible_count')->default(0);
                $table->unsignedInteger('sent_count')->default(0);
                $table->unsignedInteger('excluded_count')->default(0);
                $table->unsignedInteger('failed_count')->default(0);

                $table->timestamps();

                $table->index(['store_id', 'status']);
                $table->index(['status', 'scheduled_at']);
            });
        }

        if (! Schema::hasTable('marketing_campaign_recipients')) {
            Schema::create('marketing_campaign_recipients', function (Blueprint $table) {
                $table->id();

                $table->unsignedBigInteger('store_id')->index();
                $table->unsignedBigInteger('campaign_id')->index();
                $table->unsignedBigInteger('customer_id')->nullable();

                $table->string('channel', 16)->default('email');

                /* 64 lowercase hex. NEVER an address — see the class docblock. */
                $table->string('contact_hash', 64);
                $table->string('contact_mask', 191)->nullable();

                /** `sent`, `excluded` or `failed`. {@see \App\Support\Marketing\CampaignOutcome} */
                $table->string('outcome', 16)->index();

                /*
                 * WHY. `no_consent_recorded`, `withdrawn`, `suppressed`, `address_unusable`,
                 * `already_sent`, `transport_failed`. A refusal recorded without its reason is the
                 * trap the project skill numbers 14: "flag 0 and nothing stored" is also what a
                 * crash produces, so each exclusion names the rule that excluded it and a test
                 * asserts the reason rather than the count.
                 */
                $table->string('reason', 48)->nullable();

                $table->timestamp('sent_at')->nullable();
                $table->timestamps();

                /*
                 * ONE ROW PER CONTACT PER CAMPAIGN, enforced by the engine rather than by the
                 * sender's own bookkeeping. `MKT-007`'s requirement is *"without duplication"* and
                 * `NudgeLedger` already shows the shape: a unique index is what makes a second run
                 * of an interrupted send idempotent instead of a second message.
                 */
                $table->unique(['campaign_id', 'contact_hash'], 'mkt_campaign_recipient_unique');
                $table->index(['store_id', 'campaign_id']);
            });
        }
    }

    /**
     * A REAL DROP, and the contrast with the referral and loyalty migrations is the point: those
     * hold balances owed to people and their `down()` is a documented no-op. A campaign draft and
     * its outcome log hold neither.
     */
    public function down(): void
    {
        Schema::dropIfExists('marketing_campaign_recipients');
        Schema::dropIfExists('marketing_campaigns');
    }
};
