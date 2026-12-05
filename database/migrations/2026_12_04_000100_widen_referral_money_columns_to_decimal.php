<?php

use App\Support\Referrals\ReferralPrecisionSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `GAP-962` — REFERRAL MONEY AND REFERRAL RATES GET DECIMAL PRECISION. DEVELOPMENT AND TEST ONLY.
 * =================================================================================================
 *
 * The owner authorised this on 2026-12-04: *"Authorize development and test implementation of
 * correct decimal precision for referral reward rates and monetary balances. Preserve legitimate
 * fractional rewards. Do not round a 2.5% configured rate into 3%. Do not lose fractional
 * recoveries. Maintain consistent semantics between host and vendored-module consumers. Do not
 * introduce unauthorized vendor modifications. Prepare the correct migration and compatibility
 * approach. Preserve historical financial evidence. Do not invent historical compensation amounts."*
 * **Independent financial review is required, and no production migration or retrospective
 * adjustment is authorised.** Nothing in this change has been run against any production database.
 *
 * WHICH COLUMNS, WHAT THEY BECOME, WHY EACH TARGET TYPE IS DERIVED RATHER THAN CHOSEN, AND WHY THE
 * GUARD REFUSES INSTEAD OF CLAMPING are all in {@see ReferralPrecisionSchema} — one table of
 * targets, read by this migration and by `verify-referral-decimal-precision-on-mysql.php`, because
 * a duplicated figure is only safe when something checks it.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY A SEPARATE MIGRATION RATHER THAN CORRECTING THE THREE `2026_12_02_*` FILES
 * -------------------------------------------------------------------------------------------------
 *
 * Those three files guard on `hasTable()` / `hasColumn()`, so in any environment where they have
 * already run — or where the VENDORED module created the tables first — editing them changes
 * nothing at all: the guard returns early and `migrate:status` still reports "Ran". A new migration
 * is the only form that reaches an environment whose tables already exist, whichever migration built
 * them. It is also the only form that can carry the historical-evidence guard, which is a question
 * about ROWS and therefore cannot live in a `create`.
 *
 * -------------------------------------------------------------------------------------------------
 * THE VENDORED MIGRATIONS DO NOT UNDO IT — CHECKED, NOT ASSUMED, BECAUSE IT IS THE WHOLE COMPATIBILITY CLAIM
 * -------------------------------------------------------------------------------------------------
 *
 * A host column wider than the module's would be worthless if the module's own migration narrowed it
 * back on the next `migrate`. It cannot, and the reason is in each vendored file's own guard:
 *
 *   - `2024_09_18_033247_create_affiliate_settings_table.php` — `if (!Schema::hasTable(...))`
 *   - `2024_09_18_033330_create_affiliate_transactions_table.php` — `if (!Schema::hasTable(...))`
 *   - `2024_09_18_033433_add_affiliate_code_to_customers_table.php` — `if (!Schema::hasColumn('customers', 'affiliate_code'))`
 *     around the `Schema::table` block that declares all three columns
 *
 * Each returns early once the structure exists, so none of them re-declares a type. `migrate` is
 * forward-only and these are `create`/`add` migrations; there is no path by which they run against
 * a table they already built. Pinned by hash in
 * `tests/Support/Database/referral-substrate-hashes.json`, so an upstream change that added a
 * `->change()` would fail the build and send a reader here rather than quietly narrowing a balance.
 *
 * -------------------------------------------------------------------------------------------------
 * AND NO VENDORED **CODE** NEEDED CHANGING, WHICH IS THE OTHER HALF OF "CONSISTENT SEMANTICS"
 * -------------------------------------------------------------------------------------------------
 *
 * Every vendored reader of these four columns was read before this was written. All of them do PHP
 * arithmetic or print the value, and PHP 8 compares and multiplies numeric strings numerically, so a
 * `decimal` arriving as `"12.35"` behaves exactly as the `12` did — only correctly:
 *
 *   - `ProductAffiliateController::affiliateTransactionData()`  `$currency . ($t->final_price * $t->commission) / 100`
 *   - `ProductAffiliateController::store()`                     `$setting->percentage = $request->percentage`
 *   - `ProductAffiliateController::requestedAmountSent()`       `$user->commission_amount - $paidAmount`
 *   - `ProductAffiliateController::requestedAmount()`           `$user->commission_amount - $paidAmount`, then
 *                                                               `$transaction->req_amount <= $minAmount`
 *   - `resources/views/pages/tabs_view.blade.php`                prints the balance, the net and the minimum
 *   - `resources/views/index.blade.php`                          the settings form's two text inputs
 *
 * `store()` is the one that carries the owner's clause directly: it assigns the merchant's posted
 * text straight to the column with no numeric rule, so `2.5` became `3` in the engine. After this
 * migration the same unmodified vendored line stores `2.50`. **The merchant's 2.5% stops becoming 3%
 * without a single byte of `packages/workdo/` changing.**
 *
 * -------------------------------------------------------------------------------------------------
 * THE DEPLOY-ORDER QUESTION, ASKED AND ANSWERED BY MEASUREMENT RATHER THAN BY AN INSTRUCTION
 * -------------------------------------------------------------------------------------------------
 *
 * A two-part change invites one obvious question, and the independent authorization review of this
 * slice asked it: **what happens if the code half reaches a MySQL environment before this migration
 * does?** {@see \App\Support\Referrals\ReferralRewards::grant()} no longer casts the rate to
 * `int`, so on an unmigrated engine it would hand `2.5` to an `integer`
 * `affiliate_transactions.commission`, which this engine ROUNDS to `3` — and `reverse()` recomputes
 * the granted amount from that row, so it would recover 30.00 against a 25.00 grant. That is the
 * OPPOSITE direction from the defect being fixed, and the worse one: it debits a referrer who was
 * credited less.
 *
 * **It is not reachable, and the reason is one column upstream rather than a rule anybody has to
 * follow.** `affiliate_settings.percentage` is an `integer` in the same *before* schema, so a
 * merchant posting 2.5 has **3** stored and `rewardRule()` can read only a whole number out of it.
 * On an unmigrated engine there is no fractional rate for `grant()` to write. Both consistent
 * states are internally consistent — integer+integer grants and reverses at the rounded rate, which
 * is `GAP-962`'s recorded loss and not a new one; decimal+decimal grants and reverses at the
 * configured rate.
 *
 * **THE SENTENCE THAT USED TO CLOSE THIS PARAGRAPH WAS FALSE, AND IT WAS THE ONE THE CONCLUSION
 * RESTED ON.** It read: *"this migration moves all four columns in one pass, so a half-state is not
 * something an operator can be in."* An independent authorization review refuted it and the
 * measurement is in §[9] of the harness: `up()` was one loop that asserted and applied per target,
 * so a refusal on target 3 left targets 1 and 2 ALREADY ALTERED with no transaction and no rollback
 * — i.e. the guard DOING ITS JOB produced exactly the `percentage` decimal + `commission` int half
 * state described above, in which a referrer is over-debited. **What makes the half state
 * unreachable is now the TWO-PASS `up()` below, which is a control, rather than a property of the
 * column list, which was never one.** The replacement claim is asserted in both directions: 51
 * checks / 1 failed against the single-pass version, 51 / 0 against this one.
 *
 * **AND "ALL-OR-NOTHING" IS STILL TOO STRONG, WHICH THE SAME REVIEW SAID NEXT (`F-4`).** The two
 * passes are all-or-nothing **with respect to the guard's refusal**, and nothing more: pass 2
 * issues one `ALTER TABLE` per present target across three tables with no transaction, so a
 * lock-wait timeout, a privilege error, a dropped connection or a `Ctrl-C` between two of them
 * still leaves a half-applied schema — and by then the guard has already said yes. What IS
 * delivered is this, stated exactly:
 *
 *   1. **No refusal can leave a column altered.** Every present target is asked before any is
 *      written, so the guard doing its job changes nothing. That is the two passes.
 *   2. **No interruption can leave the half state that loses money.** Pass 2 applies in
 *      `ReferralPrecisionSchema::applyOrder()`: the two widenings first, then the rate column that
 *      only RECORDS a rate, and the column a merchant CONFIGURES last of all — so every prefix of
 *      the sequence is a safe state, and `percentage` decimal with `commission` still `int` is not
 *      one of them.
 *   3. **Two residuals remain and are not closable here.** A non-guard failure part-way through
 *      pass 2 leaves some columns `integer` (safe by (2), but not finished), and the window
 *      between pass 1's last assertion and pass 2's first `ALTER` is a TOCTOU: a 5,000% rate
 *      written in those milliseconds is clamped by the engine. Both need transactional DDL, which
 *      neither MySQL nor SQLite gives. Re-running a part-applied migration is safe — pass 1 asks
 *      again and `->change()` to a type a column already has is a no-op.
 *
 * Measured, not argued: `verify-referral-decimal-precision-on-mysql.php` §[1] writes `2.5` to the
 * unmigrated settings column on the real engine and asserts it does not survive, with a failure
 * message saying what would become true if that column were ever widened on its own. So there is no
 * deployment-ordering constraint to enforce — which is the useful form of the answer, since nobody
 * could have enforced one.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS NARROWS, AND IT IS FOR THE FINANCIAL REVIEW TO ACCEPT RATHER THAN FOR ENGINEERING
 * -------------------------------------------------------------------------------------------------
 *
 * `affiliate_settings.percentage` becomes `decimal(5,2)`, so **999.99 is the new maximum** where an
 * `int` reached 2,147,483,647. The guard above refuses to apply the change if any STORED row would
 * lose its value, so no historical configuration is rewritten — but from then on the ceiling is
 * real, and on production's `'strict' => false` connection a merchant posting 5000 would have been
 * **clamped to 999.99 with a warning**: the same silent rewrite this migration refuses to perform,
 * arriving at write time instead. The only writer is the vendored
 * `ProductAffiliateController::store()`, whose rule for that field is `'required'` and nothing else
 * (`packages/workdo/ProductAffiliate/src/app/Http/Controllers/ProductAffiliateController.php:112-118`,
 * assigned raw at `:137`).
 *
 * {@see \App\Http\Middleware\AffiliateRateRangeGuard} closes that, host-side, with no vendored
 * edit: it turns the clamp into a named validation error. **It therefore narrows what a merchant
 * may configure on a shipped surface** — 5000% is accepted today and refused after it — which is a
 * change to a money rule and is named here, and in the lane's report, for the independent financial
 * review this authorisation already requires. Every value a real programme uses is unaffected, and
 * an out-of-range row is the one thing that makes this migration refuse, so the guard is also what
 * stops new ones being created.
 *
 * **AND THE RANGE IS NOT ALL THE GUARD NARROWS (`F-6`).** The rule is `numeric|min:0|max:<limit>`,
 * so on both fields it also newly refuses a **negative** rate — `$table->integer('percentage')` is
 * signed, so `-5` is storable today — and any **non-numeric** value, including the comma decimal
 * `2,5` and the Arabic-Indic `٢٫٥` that a bilingual product really receives, where MySQL's
 * string-to-number coercion takes a leading numeric prefix instead (`2` and `0`) and says nothing.
 * Both refusals are improvements and both are behaviour changes on a shipped surface, so they
 * belong in what the financial review accepts rather than in a bug-fix note. What is **not**
 * newly refused, measured rather than assumed: an empty string, because Laravel skips a
 * non-implicit rule for `''` and the vendored `'required'` keeps that decision; and `'0'`, which
 * is a legitimate zero-commission configuration. Both directions are pinned by
 * `AffiliateRateRangeGuardTest`.
 *
 * -------------------------------------------------------------------------------------------------
 * `down()` IS A DOCUMENTED NO-OP, AND HERE THE REASON IS SHARPER THAN USUAL
 * -------------------------------------------------------------------------------------------------
 *
 * A `down()` that restored `integer` would be the data-destroying rollback this project has already
 * paid for once — Gate F's two drafts and the 45 lost `cost_price` values — except that here the
 * engine would not even error: it would round every referrer's balance to whole units and warn.
 * A rollback must never be the thing that loses the cents this migration exists to keep.
 */
return new class extends Migration
{
    public function up(): void
    {
        /*
         * TWO PASSES, AND THE SEPARATION IS THE CONTROL RATHER THAN A TIDINESS.
         * =========================================================================================
         *
         * This was ONE loop that per target asserted and then applied, and an independent
         * authorization review measured what that produces. `ReferralPrecisionSchema::TARGETS` puts
         * `affiliate_settings.percentage` FIRST and `affiliate_transactions.commission` THIRD, so a
         * refusal on target 3 fired only after targets 1 and 2 had already been altered -- and
         * NOTHING ROLLS THEM BACK. MySQL's and SQLite's schema grammars inherit
         * `protected $transactions = false` (only `PostgresGrammar` and `SqlServerGrammar` set it
         * true), so `Migrator` does not wrap `up()` in a transaction on either engine; a thrown
         * `up()` is never recorded in the `migrations` table, so the next `migrate` re-runs it,
         * refuses again, and the half state persists until somebody resolves the row by hand.
         *
         * **AND THE HALF STATE IS THE ONE SHAPE OF THIS SCHEMA THAT LOSES A REFERRER MONEY.** With
         * `percentage` decimal and `commission` still `int`, a merchant can store 2.5% while the log
         * column cannot: {@see \App\Support\Referrals\ReferralRewards::grant()} credits 25.00 on a
         * 1,000.00 basket and the row rounds to 3, and
         * {@see \App\Support\Referrals\ReferralRewards::reverse()} recomputes 1,000 * 3 / 100 and
         * debits 30.00 for a 25.00 grant -- or, where the entitlement caps at the grant, writes a
         * FALSE 5.00 shortfall into the one ledger `J310` is to be decided on, which is `GAP-1142`'s
         * error arriving by the route this migration exists to close. It is the direction the
         * deploy-order section of this docblock calls the worse one, and it was reachable from a
         * REFUSAL -- i.e. from the guard doing its job.
         *
         * So every present target is asked FIRST and nothing is applied until all of them pass.
         * `assertNoRowWouldLoseItsValue()` is a read, so asking it four times before writing costs
         * four `SELECT MAX(ABS(...))`s and buys all-or-nothing without a transaction the engine
         * will not give. Measured in both directions by
         * `verify-referral-decimal-precision-on-mysql.php` §[9], which poisons target **3** -- §[7]
         * poisons target 1, whose "nothing was changed" check passes for a structural reason that
         * does not generalise, which is why the defect survived a harness written to look for it.
         */
        $present = [];

        foreach (ReferralPrecisionSchema::TARGETS as $target) {
            if (! ReferralPrecisionSchema::isPresent($target)) {
                /*
                 * NOT AN ERROR. The referral substrate is vendored, so in an environment where
                 * neither the module nor the host's own `2026_12_02_*` migrations have created a
                 * table there is simply nothing to widen. `available()` in
                 * {@see \App\Support\Referrals\ReferralRewards} already treats a partial substrate
                 * as "no referral programme", and per-column is how that class asks.
                 */
                continue;
            }

            // THROWS, naming the rows, rather than letting the engine clamp them. See the guard.
            ReferralPrecisionSchema::assertNoRowWouldLoseItsValue($target);

            $present[] = $target;
        }

        /*
         * AND THE SECOND PASS GOES IN THE SAFEST ORDER, WHICH IS THE OTHER HALF OF THE SAME ANSWER.
         * =========================================================================================
         *
         * `F-4`. The two passes above are all-or-nothing **with respect to the guard's refusal**,
         * and that is all they are: pass 2 still issues one untransacted `ALTER TABLE` per target
         * across three tables, so a lock-wait timeout, a privilege error, a dropped connection or a
         * `Ctrl-C` BETWEEN two of them leaves a half-applied schema that nothing rolls back -- and
         * the guard cannot help, because by then it has already said yes.
         *
         * What is left to control is which half states are reachable at all.
         * `ReferralPrecisionSchema::applyOrder()` puts the two widenings first and the column a
         * merchant CONFIGURES last, so every prefix of the sequence is a safe state and the one
         * the pass-1 comment above calls the shape that loses a referrer money -- `percentage`
         * decimal while `commission` is still `int` -- cannot be reached by an interruption.
         * `TARGETS` is left as it is: it is the declaration, and this is a statement about this
         * loop.
         *
         * THE RESIDUAL, NAMED RATHER THAN REMOVED: a failure part-way through pass 2 still leaves
         * SOME of the four columns `integer`, and the window between the last assertion of pass 1
         * and the first `ALTER` of pass 2 is a real TOCTOU -- a merchant writing a 5,000% rate in
         * those milliseconds has it clamped by the engine, which is what the guard refuses to do.
         * Neither is closable without a transactional DDL engine, and both are smaller than the
         * defect the ordering closes. A re-run of a part-applied migration is safe: pass 1 asks
         * every present target again and `->change()` to the type a column already has is a no-op.
         */
        foreach (ReferralPrecisionSchema::applyOrder($present) as $target) {
            Schema::table($target['table'], function (Blueprint $table) use ($target) {
                $column = $table->decimal($target['column'], $target['precision'], $target['scale']);

                /*
                 * THE DEFAULT IS RESTATED BECAUSE `change()` REPLACES THE WHOLE DEFINITION.
                 * Laravel 11 drops any modifier the new definition does not carry, so omitting
                 * `->default(0)` here would leave `customers.commission_amount` NOT NULL with no
                 * default — and every `Customer::create()` in the product omits the column.
                 */
                if ($target['default'] !== null) {
                    $column->default($target['default']);
                }

                $column->change();
            });
        }
    }

    /** A DOCUMENTED NO-OP. See the class docblock: a rollback must not round away the cents. */
    public function down(): void
    {
        // Intentionally empty.
    }
};
