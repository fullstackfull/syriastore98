<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * THE STORE'S REFUND-POLICY TOGGLES, READ SERVER-SIDE. GAP-140 / P04-P6-04 / P4-F086.
 * =============================================================================================
 *
 * WHAT WAS WRONG. `order_refund_settings` holds three per-store switches a merchant sets on the
 * Settings screen's Refund tab, and before this class EVERY ONE OF THEM GATED MARKUP AND NOTHING
 * ELSE.
 *
 * RE-MEASURED AT THE PARENT COMMIT, because this paragraph's first form said "four files" and then
 * named three of them. `git grep -n 'OrderRefundSetting\|order_refund_settings' <parent> -- app/`
 * is TEN lines in FIVE files; outside the model's own file, EIGHT lines in FOUR files, and in not
 * one of them does a value decide anything a writer does:
 *
 *   AccountProfileController.php:31,1646   an import, then `order_refund()` handing an array to a VIEW
 *   OrderRefundController.php:7,289        an import, then `show()` handing an array to a VIEW
 *   OrderRefundController.php:311,319      `updateStatus()`, the writer of the rows THEMSELVES
 *   OrderDocumentAccessGuard.php:283       the table's name inside a COMMENT
 *   UserDeletionSafety.php:71              the table's name in the cascade-dependency list
 *
 * That last row is the one the first form missed, and it is the reason this one is a command
 * rather than a sentence: a census keyed on a count somebody remembered is not a census.
 * `UserDeletionSafety` reads the table as a FOREIGN KEY to `users`, never a toggle, so the claim
 * survives the correction -- but it had to be re-run to know that.
 *
 * So the server restored stock for a merchant who had switched restocking off, and stored
 * attachments for a merchant who had switched attachments off. That is worse than an absent
 * feature: the product showed each merchant a control, and the control did nothing.
 *
 * ABSENT IS OFF, AND THAT IS A MEASUREMENT RATHER THAN A CHOICE. Nothing seeds this table --
 * `is_active` defaults to 0, no seeder writes it, and `Utility::addNewData()` does not know the
 * table exists. A row appears only when somebody saves the Refund tab. The settings screen
 * renders an absent row as an OFF switch (`(int) ($order_refunds['manage_stock'] ?? 0) === 1`),
 * and so do both consuming views, so "never configured" and "configured off" are the SAME claim
 * to the merchant. A null-permissive reading here would contradict the screen.
 *
 * THE READ IS RAW, for two reasons -- **AND THE FIRST ONE IS NOT DEMONSTRABLE THROUGH THIS
 * PRODUCT'S OWN WRITER, which is worth saying where a reader will build on it** (`GAP-1102`).
 * `OrderRefundSetting` is one of the `Cachable` models (CLAUDE.md's census is the authority on
 * which are; the figure is deliberately not restated here), so *"an Eloquent read can serve a row
 * from before the merchant's own save -- and under `CACHE_STORE=array` it would live for the rest
 * of the request"* -- except that `OrderRefundController::updateStatus()` saves through Eloquent,
 * which flushes, and nothing in `app/` writes this table raw. MEASURED both ways: after an Eloquent
 * `save()` the screen's own read and this gate agreed (`0` and `false`); after a RAW
 * `DB::table()->update()` they diverged (`0` and `true`). So the hazard is real for a raw writer
 * and there is no raw writer, and a reader who took the first sentence at face value would have
 * believed a merchant's own save could leave their screen stale. The raw read is still the right
 * shape -- immune by construction rather than by a census of writers a future change can
 * invalidate. And `DB::table()` in a service outside `app/Models`,
 * `app/Models/Concerns`, `app/Scopes` and `app/Helper/helper.php` is outside
 * `ResidualTenancyExposureTest`'s raw-query inventory, so it does not put a row in a census of
 * SCOPE BYPASSES -- which this is not: the predicate is written here, explicitly, and
 * `OrderRefundSetting` carries no global scope to bypass in the first place.
 *
 * DUPLICATE ROWS ARE POSSIBLE AND THE LAST ONE WINS -- WHICH IS *NOT* "EXACTLY WHAT THE SCREEN
 * SHOWS", as this paragraph first claimed and an independent review refused.
 *
 * **AND SINCE `GAP-1102` THE MERCHANT'S REFUND SCREEN NO LONGER ASKS THIS QUESTION TWICE.** The
 * shipping box is rendered from `refundEntitlementLimit()`'s own `shipping_offered`, so the box,
 * the ceiling and the 422 are ONE answer and the direction that matters -- the screen renders the
 * box and the server refuses it -- is unexpressible rather than unlikely.
 *
 * **"ONE ANSWER" WAS TOO STRONG, AND `GAP-1221` IS THE DIFFERENCE -- THE SENTENCE ABOVE IS KEPT
 * VERBATIM BECAUSE IT IS TRUE OF THE AXIS IT NAMES.** The LITERAL property holds: the 422 fires
 * only when this toggle is off, the box rendered only when it was on, so no refusal ever
 * contradicted a rendered box. What did not hold is the stronger reading. The ceiling's shipping
 * ARM is `$wholeOrderReturned ? $this->toAmount($order->delivery_price ?? null) : 0.0` -- TWO
 * conditions -- and the box asked about this toggle and the plan's shipping method, looking at the
 * RETURN STATE not at all. So the box was on the screen of a PARTIALLY returned order, where the
 * ceiling grants no shipping whatever this setting says: ticking it added a delivery charge the
 * ceiling then clamped away, and the tick was recorded in `audit_logs` as a `shipping_zeroed`
 * column write that never happened. `refund_details.blade.php` now reads the entitlement's
 * `whole_order_returned` as well, so the box and the payout take BOTH of the ceiling's own answers
 * -- which is what the sentence above claimed and did not yet do.
 *
 * The three view reads of
 * this table are now `orderBy('id')` as well, so none of them inherits an engine's row order.
 * Measured on SQLite with two rows for one store, the unordered read and this gate both took the
 * higher id and AGREED, so the divergence is an engine-dependent possibility and not something
 * reproducible in this container -- stated that way rather than as a closed defect. What remains is
 * the WRITER's shape: a per-store setting stored per USER. Deduplicating existing rows is a data
 * decision and is recorded as `GAP-1112`, not taken here.
 *
 * `updateStatus()` writes one row per (store_id, user_id, name), so two users of one store
 * produce two rows per name; both consuming views read `where('store_id', ...)
 * ->pluck('is_active', 'name')` with NO user predicate, and an array key written twice keeps the
 * value written last -- but all three of those reads carry NO `ORDER BY`, while this gate pins
 * `orderBy('id')`. So with two rows for one store the screen and the gate CAN disagree, in either
 * direction, including the one that matters: the screen showing OFF while this door opens. Pinning
 * `id` makes the gate's own answer deterministic instead of inheriting whatever order an engine
 * happens to return, and that is all it does.
 *
 * The duplicate-row shape is a pre-existing wrinkle of the writer and is reported rather than
 * changed here: a gate is not the place to decide which of two merchants' choices is the store's,
 * and adding an `ORDER BY` to three view reads would change what merchants see.
 *
 * **THE WRITER WAS FIXED ON 2026-12-16 AND THE THREE PARAGRAPHS ABOVE ARE KEPT AS THE RECORD OF
 * WHY IT TOOK A SLICE RATHER THAN A LINE. `GAP-1112` AND `GAP-1009` ARE CLOSED IN THE WRITER.**
 * `OrderRefundController::updateStatus()` no longer resolves its row on `(store_id, user_id, name)`.
 * It resolves the row THIS GATE READS -- `(store_id, name)` at the highest id -- so a merchant's
 * own save is the answer every reader gives, and a store saved by one person holds one row per
 * name. The two sentences above that are now false of the writer are *"a per-store setting stored
 * per USER"* and *"reported rather than changed here"*; everything else in them still describes the
 * table, which is why they stay.
 *
 * **WHAT DID NOT CHANGE, AND WHY `orderBy('id')` IS STILL LOAD-BEARING HERE.** Rows the per-user
 * writer already left behind are NOT deleted or merged -- that is a destructive operation on live
 * data and the owner's, recorded in `GAP-1112` with the statement a human would run. So a store may
 * still hold two rows for one name, this gate must still pin the order, and the WRITER must resolve
 * the same row rather than merely the same pair: `first()` on `(store_id, name)` would take the
 * LOWEST id, i.e. the one row no reader answers with, and a merchant's save would stay invisible on
 * exactly the stores that have the problem. That mutation SURVIVED the first form of
 * `RefundSettingIsPerStoreTest`, and killing it is what
 * `test_a_merchants_save_reaches_the_gate_on_a_store_that_already_holds_duplicate_rows` is for.
 *
 * NO MONEY MOVED. No stored value, amount or meaning changed; what changed is which row a
 * merchant's own save lands on, and only when a merchant saves.
 *
 * `shiping_deduct` IS DELIBERATELY NOT A CONSTANT HERE, AND THE REASON IS STRONGER THAN THE ONE
 * FIRST WRITTEN DOWN. The first form said the server "cannot tell a total that already includes
 * shipping from one that does not", which is true of `$request->refund_amount` and beside the
 * point. The measured reason is a chain of two writes inside ONE transaction in
 * `OrderRefundController::RefundAmonut()`. NO LINE NUMBERS, deliberately -- the first form of this
 * paragraph cited two and my own edit to the same file moved both before it was committed; a test
 * asks the question instead, so the claim cannot go stale silently:
 *
 *   the flag's write       `if ($request->isTrendingChecked == 'true') { $order['delivery_price'] = 0.0; ... }`
 *   the total's recompute  `$grandTotal = ($lineTotal + (float) $order->delivery_price + ...` then
 *                          `$order->final_price = max(0.0, $grandTotal);`
 *
 * The second reads the column the first zeroed, and
 * `RefundPolicyEnforcementTest::test_the_shipping_flag_still_reaches_the_order_total` pins exactly
 * that ordering. So honouring a switched-off
 * `shiping_deduct` -- i.e. declining to zero `delivery_price` -- RAISES `orders.final_price` by
 * the delivery charge on every offline settlement where the merchant ticked the box. That is a
 * money-policy change reserved to the owner, so it is REPORTED and not implemented.
 * `isTrendingChecked` itself is applied unconditionally and that behaviour is unchanged by this
 * class.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════
 * WHICH FIGURE THAT ACTUALLY MOVES -- CORRECTED 2026-11-30 BY THE `wk/money` AUTHORIZATION
 * REVIEW (its FIX 3), AND THE PREMISE IT REPLACES WAS FALSE.
 * ═════════════════════════════════════════════════════════════════════════════════════════════
 *
 * This paragraph said `final_price` *"is the figure `OrderEntitlementReversal::reverse()` then
 * takes back off the merchant's entitlement"*, and used that to classify the toggle as a refund
 * AMOUNT decision. **It does not.** MEASURED by reading the file:
 * `OrderEntitlementReversal::amountToReverse()` takes the `order_paid` **wallet transaction**
 * amount (`store_wallet_transactions`, `reference_type = 'order'`, `type = 'order_paid'`,
 * `status = 'completed'`, latest id) and falls back to
 * `store_order_financials.paid_amount`. The ONLY occurrence of `final_price` anywhere in that
 * file is a payload field in the `Log::critical` inside its `catch`. So the wallet debit is
 * computed from what was COLLECTED, and this flag cannot move it.
 *
 * WHAT THE FLAG THEREFORE MOVES IS A REVENUE AND METRICS FIGURE, not a payout: `orders.final_price`
 * is read as revenue by `GrossMerchandiseValue`, `PlatformAnalyticsFigures`,
 * `Customer::total_spend()`, `ActivityLog::totalspend()`, `TopSellersByRevenue`, `CustomerDataTable`,
 * `OrderDataTable`, `OrderExport`, `CodCollectionService` and `ReportController` -- the same readers
 * `J39`-c found were being fed the tax of a fully refunded order.
 *
 * **THE DEFERRAL STANDS, ON THE CORRECTED PREMISE.** Changing what a client-supplied flag does to a
 * recorded order total is still a money-policy change and still the owner's. But the direction is
 * the BENIGN one -- no wallet debit and no customer payout depends on it -- and that is worth
 * having written down correctly, because an owner deferral resting on a false premise is a decision
 * nobody can take properly: read as stated, this looked like it could pay a merchant less than they
 * were owed, which it cannot. Pinned by
 * `RefundSettlementCarriesTheTaxTest::test_premise_the_entitlement_reversal_amount_does_not_come_from_the_order_total`,
 * so the claim cannot go stale the way the one it replaces did.
 *
 * Pinned by `RefundPolicyEnforcementTest::test_the_shipping_deduction_toggle_is_read_at_exactly_one_door`,
 * which asks the question over the whole of `app/` rather than over three files and fails in BOTH
 * directions -- a reader that removed the enforcement, and a second door that started consulting it.
 * That case is the INVERSION of the one that used to assert the toggle was read by no php at all;
 * the old name is deliberately not cited here, because a citation of a test that does not exist
 * sends a reader away believing a true claim is unproven.
 */
class RefundPolicy
{
    /**
     * Does this store allow the refund screen's "Manage Stock" action to credit the goods back?
     *
     * Gates `OrderRefundController::RefundStock()`, which is what the button at
     * `resources/views/order/refund_details.blade.php:224` posts to.
     */
    public const MANAGE_STOCK = 'manage_stock';

    /**
     * Does this store accept files with a shopper's refund request?
     *
     * Gates the attachment block of `AccountProfileController::order_refund_request()`, which is
     * what the file input at `resources/views/front_end/pages/refund_order.blade.php:156` posts
     * to.
     */
    public const ATTACHMENT = 'attachment';

    /**
     * Does this store offer to refund the shipping amount at all?
     *
     * **ENFORCED SINCE THE OWNER'S `J1` RULING OF 2026-12-02** -- *"Honour the merchant's disclosed
     * deduct-shipping refund policy where applicable. Never deduct shipping twice."* Before it,
     * this toggle gated MARKUP AND NOTHING ELSE and the class docblock above records, at length,
     * why engineering declined to enforce it without a ruling. The ruling is the input that was
     * missing, so the analysis above stands as the reason the question needed asking rather than as
     * a live deferral.
     *
     * **GATES THE CEILING, NOT A CLIENT FLAG -- CORRECTED BY `GAP-1100`.** It read: *"Gates the
     * `isTrendingChecked` arm of `OrderRefundController::RefundAmonut()`"*, and that was the whole
     * of the first enforcement: the flag was refused and
     * `RefundIntegrityService::refundEntitlementLimit()`'s shipping arm granted the recorded
     * shipping regardless, so a request that never mentioned the flag was paid it. The single read
     * is now that shipping arm, and the controller's refusal and the screen's own render condition
     * both take the answer it reports. The "Refund Shipping Amount" box at
     * `resources/views/order/refund_details.blade.php` is rendered from the same answer, which is
     * why a request carrying the flag from a store with it off did not come from the screen.
     */
    public const SHIPPING_DEDUCT = 'shiping_deduct';

    /**
     * HAS THE MERCHANT CONFIRMED THAT THEIR STORED SHIPPING-REFUND PREFERENCE IS WHAT THEY MEANT?
     *
     * **THE OWNER'S `J371` OF 2026-12-03**, verbatim: *"Require merchants to confirm their actual
     * shipping-refund policy once. Correct the misleading labels in Arabic and English. Do not
     * assume old stored settings necessarily represent the merchant's intention. Preserve
     * historical refunds; do not retroactively alter completed settlements."*
     *
     * **WHY A SECOND NAME AND NOT A READING OF THE FIRST.** The `shiping_deduct` switch's label was
     * **backwards** — *"Shipment amount deduct during"* in English and Arabic both — on a setting
     * this class reads as *"shipping MAY be refunded"* (`GAP-1114`, corrected to *"Refund the
     * shipping amount"*). So a row written before that correction may mean the OPPOSITE of what the
     * merchant intended, in either direction, and since `J1` that choice decides a payout. *"A row
     * exists"* therefore cannot stand in for *"the merchant has disclosed this deliberately"*,
     * which is the whole content of `J371`'s third sentence.
     *
     * **IT MOVES NO MONEY, AND THAT IS DELIBERATE.** {@see allows()} is unchanged and the ceiling is
     * exactly what shipped: an explicit 1 grants the recorded shipping, an absent row, an explicit 0
     * and an unreadable table all withhold it. Narrowing a ceiling a merchant already had, because a
     * confirmation is outstanding, would be the retrospective financial change `J371` and `J332`
     * both forbid in terms. What this marker decides is whether the merchant is **asked** — on the
     * Refund tab, on the refund-details screen and on an exchange — and it is recorded on an
     * exchange row so a reader can tell a figure resting on a confirmed preference from one resting
     * on an unconfirmed one.
     *
     * Written by `OrderRefundController::updateStatus()`, which stores one row per posted name, so
     * the Refund tab's own hidden field records the confirmation when the merchant saves it. Read by
     * {@see shippingRefundDisclosure()}. (That writer said *"with no change"* here until 2026-12-16;
     * it keyed the row on the saving USER as well, so a staff member's confirmation outranked the
     * owner's withdrawal of it -- see {@see REQUIRE_INSPECTION} and `GAP-1112`.)
     */
    public const SHIPPING_POLICY_CONFIRMED = 'shipping_policy_confirmed';

    /** The merchant has confirmed their shipping-refund preference. `J371` is satisfied. */
    public const DISCLOSURE_CONFIRMED = 'confirmed_by_the_merchant';

    /**
     * No confirmation is on record, so the stored preference — or its absence — is AMBIGUOUS and
     * `J371`'s confirmation is required before anything treats it as a deliberate disclosure.
     */
    public const DISCLOSURE_AWAITING_CONFIRMATION = 'awaiting_merchant_confirmation';

    /**
     * Does this store require a returned item to be INSPECTED before its units go back on sale?
     *
     * **THE OWNER'S `J40` OF 2026-12-02**, verbatim: *"Implement return inspection and explicit
     * restock eligibility. **Support optional inspection policies without silently blocking existing
     * merchants.** Never restock damaged, unreceived or otherwise ineligible inventory as though it
     * were available."*
     *
     * `RET-002` shipped the recorded-verdict half under `GAP-363`: a merchant who records *"damaged"*
     * keeps those units off the shelf at all three restock doors. What it did not build was
     * *requiring* an inspection, and the `J40` entry of `OWNER-DECISION-PACKAGE.md` recommended
     * against it with a measurement: *"every store on the platform has zero verdicts, so mandating
     * inspection would stop every restock everywhere on day one"*. The ruling overrules the
     * recommendation and answers the measurement in the same sentence — the policy is **OPTIONAL**,
     * so it stops nothing for a merchant who has not asked for it.
     *
     * **ABSENT IS OFF, AND THAT IS WHAT MAKES IT NON-BREAKING.** This class's own posture is
     * default-deny for every toggle, and here default-deny means *"this store does not require
     * inspection"* — which is the pre-ruling behaviour, byte for byte, for every store that has
     * never saved the Refund tab. That is every store on the platform. The read failing is the same
     * answer for the same reason.
     *
     * Read by `App\Services\ReturnInspection::restockEligibility()`, which is the single gate all
     * three restock doors consult; the merchant sets it on the Settings screen's Refund tab beside
     * the other three.
     *
     * **THIS SAID `OrderRefundController::updateStatus()` *"needed no change because it writes one
     * row per posted name"*, WHICH WAS TRUE ABOUT MECHANICS AND MISSED THE `user_id` IN ITS KEY.**
     * It wrote one row per posted name PER USER, so a second staff member's save created a second
     * row and this gate -- highest id wins -- answered with theirs for good. On this value that
     * meant a merchant who could not switch inspection off had their own returned goods withheld
     * indefinitely. Raised as `GAP-1009` by the independent review of `GAP-1000` and fixed in the
     * writer on 2026-12-16; the sentence is kept because the error was in reading a writer's shape
     * from what it writes rather than from what it keys on.
     *
     * **IT ALSO DECIDES THE GATE'S FAILURE DIRECTION, which nothing else in this codebase does.**
     * `ReturnInspection` fails OPEN on an unreadable verdict table — it blocks an action rather than
     * refusing one, so failing closed would withhold a merchant's own goods on no evidence. For a
     * store that has switched THIS on, the direction inverts: they have said *"do not return goods
     * to sale until somebody has looked"*, and *"I could not read whether anybody looked"* is not
     * somebody having looked. Both halves are driven by
     * `J40RestockEligibilityTest::test_an_unreadable_table_*`.
     */
    public const REQUIRE_INSPECTION = 'require_inspection';

    /**
     * Is the named toggle switched on for this store?
     *
     * Default-deny: an unresolvable store, an absent row, a non-numeric value and an explicit 0
     * all answer false, which is what the three screens already show.
     */
    public static function allows(string $name, mixed $storeId): bool
    {
        if (empty($storeId) || $name === '') {
            return false;
        }

        /*
         * FAILS CLOSED RATHER THAN THROWING, AND THE REASON IS A MEASURED REGRESSION IN THE
         * STOREFRONT DOOR -- not defensive habit.
         *
         * The first form of this method had no catch. Running the refund blast radius found
         * `Feature\Commerce\RefundStockIdempotencyTest` building a minimal schema by hand with no
         * `order_refund_settings` table, so the read raised
         * `SQLSTATE[HY000]: 1 no such table: order_refund_settings` out of a GATE. At the restock
         * door that is only a worse status (500 where 403 was meant, before any write).
         *
         * AT THE STOREFRONT DOOR IT IS WORSE-SHAPED, and this sentence is a correction: its first
         * form said a throw "loses the whole request", which MUTATING THE CATCH AWAY disproved.
         * `AccountProfileController::order_refund_request()` builds and saves the refund at :1959,
         * and reads this policy at :2007 -- AFTER it. So the return is already COMMITTED and a
         * throw hands the shopper HTTP 500 over a refund that WAS recorded: they cannot tell, and
         * the natural move is to send it again. A 500 after a commit is a half-written state, not
         * a refusal.
         *
         * `audit_logs` is the precedent this project already records -- applied to production out
         * of band, its migration a documented no-op there -- so the schema a request path depends
         * on is not something this code can assert. `order_refund_settings` does have a real
         * migration (2024_02_07_090422) and is in the production dump's CASCADE list
         * (`UserDeletionSafety::CASCADE_DEPENDENCIES`), so absence is not a production state I can
         * demonstrate; the measured one is a harness, and the storefront cost of being wrong is
         * the shopper's return.
         *
         * DENY IS THE SAFE DIRECTION FOR BOTH DOORS and it is already this class's answer for an
         * absent row: no stock is credited, no file is stored, and nothing about an amount, a
         * status or the refund record moves either way. It is logged at `warning` rather than
         * swallowed, because a refusal whose reason nobody can read is the trap this repository
         * keeps re-finding -- `docs/security/P01-OBSERVABILITY-INVENTORY.md` carries the line.
         *
         * `\Throwable` AND NOT `QueryException`, WHICH IS A CORRECTION AN INDEPENDENT REVIEW
         * FORCED. The first form caught `\Illuminate\Database\QueryException` and the paragraph
         * above claimed the gate "cannot throw". That claim was wider than the catch: a missing
         * table and an absent column were covered, but `\Error`/`\TypeError`, the
         * `LogicException` that `Connection::reconnect()` raises on a lost connection, and a throw
         * from the `Log::warning` in this very catch all escaped. At the storefront door that is
         * the exact half-written state the paragraph above says this catch exists to prevent --
         * the refund is already committed when the policy is read -- so the narrow catch was
         * defending against one cause of the outcome it names and not the outcome.
         */
        try {
            $value = DB::table('order_refund_settings')
                ->where('store_id', $storeId)
                ->where('name', $name)
                ->orderBy('id')
                ->pluck('is_active')
                ->last();
        } catch (\Throwable $e) {
            \Log::warning('A store refund policy could not be read; the action was refused', [
                'name' => $name,
                'store_id' => $storeId,
                'error' => $e->getMessage(),
            ]);

            return false;
        }

        return is_numeric($value) && (int) $value === 1;
    }

    /**
     * Is this store's shipping-refund preference a CONFIRMED disclosure, or is it ambiguous?
     *
     * `J371` / `J332`. Two values and no third, because the question the owner asked has two
     * answers: the merchant has confirmed their shipping-refund policy once, or they have not and
     * must be asked. Returns {@see DISCLOSURE_CONFIRMED} or
     * {@see DISCLOSURE_AWAITING_CONFIRMATION}.
     *
     * **AMBIGUOUS COVERS BOTH POPULATIONS, and that is `J371`'s own framing rather than a widening
     * of it.** A store that has never opened the Refund tab has disclosed nothing — *"never
     * configured"* and *"configured off"* are the same claim to the merchant, as this class's
     * docblock records. And a store that HAS saved the tab may have saved it while the switch's
     * label said the opposite of what the code reads (`GAP-1114`). `J371`: *"Do not assume old
     * stored settings necessarily represent the merchant's intention."* Both are settled by the one
     * confirmation the ruling authorises.
     *
     * **IT IS NOT A SECOND READ OF `SHIPPING_DEDUCT`.** This asks about a different stored name, so
     * the platform still has exactly one door that consults the shipping toggle itself —
     * `RefundIntegrityService::refundEntitlementLimit()`, pinned by
     * `RefundPolicyEnforcementTest::test_the_shipping_deduction_toggle_is_read_at_exactly_one_door`.
     * A second opinion about one merchant's disclosed terms is the defect that test exists to
     * prevent; asking whether the terms were confirmed is a different question with its own answer.
     *
     * Fails to AMBIGUOUS on an unreadable table, for the direction {@see allows()} argues at
     * length: the consequence of being wrong here is a merchant being asked to confirm something
     * they have already confirmed, which costs a prompt. The consequence of the other direction is
     * treating a value nobody confirmed as a deliberate disclosure of a money policy.
     */
    public static function shippingRefundDisclosure(mixed $storeId): string
    {
        if (empty($storeId)) {
            return self::DISCLOSURE_AWAITING_CONFIRMATION;
        }

        try {
            /*
             * `orderBy('id')` and `last()`, exactly as `allows()` reads. `updateStatus()` keyed its
             * row on (store_id, user_id, name) until 2026-12-16, so two users of one store produced
             * two rows per name; the writer now resolves the row this read answers with, and the
             * rows it already left behind are not deleted (`GAP-1112`), so the order still must not
             * be an engine's. The LAST confirmation wins, which is the same rule the toggle follows.
             */
            $value = DB::table('order_refund_settings')
                ->where('store_id', $storeId)
                ->where('name', self::SHIPPING_POLICY_CONFIRMED)
                ->orderBy('id')
                ->pluck('is_active')
                ->last();
        } catch (\Throwable $e) {
            \Log::warning('A store shipping-refund policy confirmation could not be read; the policy is treated as unconfirmed', [
                'store_id' => $storeId,
                'error' => $e->getMessage(),
            ]);

            return self::DISCLOSURE_AWAITING_CONFIRMATION;
        }

        return is_numeric($value) && (int) $value === 1
            ? self::DISCLOSURE_CONFIRMED
            : self::DISCLOSURE_AWAITING_CONFIRMATION;
    }
}
