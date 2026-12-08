<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Models\StoreWallet;
use App\Models\StoreWalletTransaction;
use App\Models\StoreWithdrawal;
use App\Services\Kyc\KycWithdrawalRestriction;
use App\Services\OrderFinancialService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class StoreFinanceController extends Controller
{
    /** The value a wallet-change claim holds while the change is being written. */
    private const WALLET_CHANGE_WRITING = 'writing';

    /**
     * How long one manual wallet change's claim survives.
     *
     * Shorter than the till's 120s, and deliberately: a manual deposit is a deliberate act typed
     * into a modal, so the window only has to cover a double-click and a resubmit of the same
     * form. A genuine second change of the same amount with the same description a minute later
     * is then accepted rather than refused.
     */
    private const WALLET_CHANGE_CLAIM_SECONDS = 60;

    /**
     * F270 — A DOUBLE SUBMIT CREDITED THE WALLET TWICE, AND THE LOCK DID NOT STOP IT.
     *
     * `addBalance()` and `deductBalance()` each wrap their work in `DB::transaction()` around a
     * `StoreWallet::where('store_id', $storeId)->lockForUpdate()->firstOrFail()`, which is correct
     * and is not the problem. A row lock SERIALISES two writes; it does not make the second one
     * redundant. So two submits of the same manual deposit took the lock one after the other and
     * credited the wallet twice, writing two `manual_deposit` rows that are indistinguishable from
     * two deliberate deposits.
     *
     * AND THE FORM INVITES IT. `finance/index.blade.php:466-487` is a plain
     * `<form method="POST">` with a submit button and NO disable-on-submit, inside a Bootstrap
     * modal — a double-click submits twice. Nothing client-side would be a control anyway.
     *
     * THE CONTROL IS THE SAME ATOMIC CLAIM F269 AND F226 USE, taken before the transaction opens
     * and released only on a path that wrote nothing. `Cache::add()` is a single put-if-absent; on
     * the production `database` store it is an INSERT against the `cache` table's primary key, so
     * exactly one of two concurrent submits can take it.
     *
     * THE FINGERPRINT IS SERVER-DERIVED where it matters — the resolved store and the
     * authenticated actor — and canonicalises the amount, so `100`, `100.00` and `100.000` are one
     * deposit rather than three. The direction is part of it, so a credit and a debit of the same
     * figure never collide.
     *
     * FIVE CLAIM SITES NOW SHARE THIS PRIMITIVE BY CONVENTION RATHER THAN BY CODE —
     * `Concerns\GuardsGatewayReturn`, `PaymentController` (twice), `Api\DashboardController`,
     * `PosController` and here. Extracting a shared concern would mean editing four already
     * reviewed and tested payment handlers, which is a larger change than this slice, so it is
     * RECORDED rather than done.
     */
    private function walletChangeFingerprint(
        string $direction,
        $storeId,
        int $actorId,
        $amount,
        $description
    ): string {
        return 'wallet_change:' . hash('sha256', json_encode([
            'store' => (string) $storeId,
            'actor' => $actorId,
            'direction' => $direction,
            'amount' => number_format((float) $amount, 2, '.', ''),
            'description' => trim((string) $description),
        ]));
    }

    /** The one answer a refused duplicate gets, so both handlers cannot drift apart. */
    private function refuseDuplicateWalletChange(string $direction, $storeId)
    {
        Log::warning('Manual wallet change refused as a duplicate submission', [
            'direction' => $direction,
            'store_id' => $storeId,
            'user_id' => auth()->id(),
        ]);

        return redirect()
            ->route('finance.index')
            ->with(
                'error',
                __('A wallet change with the same amount and description was recorded a moment ago. This submission was ignored, so the balance has not been changed twice.')
            );
    }
    /**
     * Authorize a finance action.
     *
     * Routed through the `finance` gate (AuthServiceProvider), NOT through
     * User::isAbleTo() directly. The difference is the whole point:
     *
     *   isAbleTo('Add Finance Balance')  -- false for EVERY user who has not been
     *                                       GRANTED the permission, the platform
     *                                       operator included, because Laratrust
     *                                       resolves strictly through the
     *                                       role/permission pivot tables and has
     *                                       no super-admin bypass.
     *   Gate::allows('finance', $p)      -- true for a super admin regardless of
     *                                       seeding or grant, and the normal
     *                                       Laratrust answer for everyone else.
     *
     * CORRECTED 2026-11-04 (finance null-store guard slice). The first line used
     * to read "false for EVERY user on a database built from source, because
     * Utility::addNewData() never creates any permission row containing
     * 'Finance'". THAT IS NO LONGER TRUE: addNewData() now seeds all six finance
     * names (the FINANCE block in its $arrPermissions; measured:
     * `grep -c -i finance app/Models/Utility.php` === 18). The rows are created
     * and granted to no role by design, so the CONCLUSION survives -- an
     * ungranted user, operator included, is still denied by isAbleTo() -- but the
     * REASON has changed from "the row cannot exist" to "the row exists and is
     * not granted". That distinction is load-bearing: the old wording said the
     * delegated limb was unreachable on any from-source database, which is a
     * written reason not to test the one principal who can hold a finance
     * permission and resolve no store. See AuthServiceProvider's `finance` gate
     * for the same correction and for which copies of it remain uncorrected.
     *
     * The operator half was verified by execution on a fresh sqlite schema:
     * isAbleTo() returned false for a super admin on all six finance names while
     * this gate returned true.
     */
    protected function canFinance(string $permission): bool
    {
        return \Illuminate\Support\Facades\Gate::allows('finance', $permission);
    }

    /**
     * THE PERMISSIONS A WITHDRAWAL STATE CHANGE REQUIRES -- all of them.
     *
     * NEW-withdrawal-view-permission-authorises-state-change. approveWithdrawal,
     * rejectWithdrawal and payWithdrawal were each gated on the single
     * permission 'View Finance Withdrawal Requests', in the route file AND here
     * in the controller. That is a VIEW permission authorising three
     * state-changing, money-moving actions: whoever could READ the withdrawal
     * list could APPROVE and PAY. Read must not imply write.
     *
     * 'Edit Finance Payment Status' is added rather than a new name because a
     * name absent from Utility::addNewData() cannot exist as a ROW, and this
     * controller is the exact place that lesson was learned: all six finance
     * names were gated on while none was seeded, so every finance mutator was
     * 403 for every user including the platform operator. A seventh unseeded
     * name would recreate that lockout for delegated users. Of the six seeded
     * names (the FINANCE block in Utility::addNewData()'s $arrPermissions -- named
     * rather than cited by line, because the old "Utility.php:2881-2886" here had
     * drifted to :3001-3006 by 2026-11-04) it is the only one denoting a change to a
     * finance record's payment state, which is precisely what approving,
     * rejecting and paying a withdrawal is.
     *
     * A dedicated 'Approve Finance Withdrawal' permission remains the clean
     * split and is reported as an owner decision, because it needs a seeder
     * entry in a file this workstream does not own.
     *
     * ONE SOURCE OF TRUTH. routes/web.php builds its `finance.permission:`
     * parameter list from this constant, so the route-level guard and the
     * controller-level guard cannot drift apart -- which is how approve/reject/
     * pay came to have the route guard and the controller guard disagree in the
     * first place.
     */
    public const WITHDRAWAL_REVIEW_PERMISSIONS = [
        'View Finance Withdrawal Requests',
        'Edit Finance Payment Status',
    ];

    /**
     * ALL-OF. Returns false on the first permission the caller lacks.
     *
     * Deliberately not a loose `||`: the whole defect being repaired is a single
     * weak permission standing in for a stronger one.
     */
    protected function canFinanceAll(array $permissions): bool
    {
        if ($permissions === []) {
            return false;
        }

        foreach ($permissions as $permission) {
            if (!$this->canFinance($permission)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The tenant whose finance records this request may touch.
     *
     * Returned separately from the authorization decision so that "you may not
     * do this" (403) stays distinguishable from "no store is selected", which
     * previously surfaced as a confusing ModelNotFound 404 from a
     * `where('store_id', null)` lookup.
     */
    protected function financeStoreId()
    {
        $storeId = getCurrentStore();

        return empty($storeId) ? null : $storeId;
    }

    /**
     * JSON refusal for the /api/admin/wallet/* endpoints, which reach this
     * controller through `custom.auth` and must never emit an HTML redirect.
     */
    protected function financeApiDenied(string $message, int $status = 403)
    {
        return response()->json([
            'status'  => 0,
            'message' => 'fail',
            'data'    => ['message' => $message],
        ], $status);
    }

    /**
     * OWNER DECISION 7 -- HAS THE CALLER ACTUALLY CHOSEN THE TENANT WHOSE MONEY THIS WOULD MOVE?
     *
     * The owner's words: *"An operator who has not explicitly selected a merchant must not create
     * a wallet, credit a wallet, approve a payment, or perform a tenant-specific money operation
     * merely because getCurrentStore() falls back to store ID 1."*
     *
     * WHAT WAS MEASURED, because the sibling null-store slice's "pure hardening" argument DOES NOT
     * TRANSFER HERE and the difference is the whole finding. That slice was right that a NULL store
     * moves nothing: `store_id` is `NOT NULL` in all three money tables, so `store_id IS NULL`
     * matches no row and the matching INSERT cannot succeed. The operator's store is not NULL. It
     * is the HARDCODED LITERAL 1. Driven through the real route against a store 1 owned by a
     * DIFFERENT merchant (`tests/Feature/Security/OperatorImplicitStoreFinancialGuardTest`):
     *
     *     POST /finance/add-balance  amount=77.00, operator with current_store = NULL
     *       -> 302 /finance, flash "Balance added successfully."
     *       -> store_wallets.available_balance for store 1: 100.00 -> 177.00
     *       -> store_wallet_transactions: 0 rows -> 1 row, type manual_deposit
     *
     * A COMPLETED CROSS-TENANT CREDIT of another merchant's wallet by a principal who named no
     * merchant. No null, no refused insert, no exception -- the money simply landed in whoever
     * owns store 1. This is not low-severity hardening.
     *
     * THE DISTINCTION IS NOT AVAILABLE FROM `getCurrentStore()`'s RETURN VALUE, and that is why
     * the column is read instead. An operator who CHOSE store 1 and an operator who chose NOTHING
     * both see `1` come back, so a comparison against 1 would have broken the authorized case --
     * which is the owner's second requirement, not an edge case.
     *
     * WHY READING THE COLUMN IS RELIABLE, which was the owner's STOP CONDITION:
     *
     *   1. `getCurrentStore()` (helper.php:758-782) reaches the literal 1 on exactly one branch:
     *      `empty($user->current_store)` AND `$user->type == 'super admin'`. Nothing else returns
     *      that value, so the fallback is a function of this column plus the type.
     *   2. THIS GUARD USES THE IDENTICAL `empty()` TEST ON THE IDENTICAL COLUMN off the same
     *      authenticated user, so the guard and the helper cannot disagree about whether the
     *      fallback was taken. That is load-bearing rather than tidy: `empty()` is also false-y for
     *      `0` and `'0'`, and because the helper uses the same test, such a value is "unset" to
     *      BOTH -- the guard refuses exactly the inputs for which the helper defaults.
     *   3. Nothing writes a sentinel into the column. All nine persisted writes assign a real
     *      `Store->id` (`Api\DashboardController:4860/:5039/:5111`,
     *      `Auth\RegisteredUserController:147/:284`, `StoreController:297/:715/:869`,
     *      `UserController:161/:802`), and the migration declares it
     *      `unsignedBigInteger()->nullable()` with no default, so a fresh operator is NULL.
     *      THE ONE NON-NUMERIC ASSIGNMENT IS NOT A WRITE: `UserController:190` sets
     *      `current_store` to a store NAME to shape `json_encode($user)` for a webhook, AFTER
     *      `$user->save()` at :168, and the method returns a redirect with no further save. If
     *      anyone ever adds a save there the column would hold a name, `empty()` would be false,
     *      and `getCurrentStore()` would return the name -- so this guard would stop refusing at
     *      exactly the point the helper stopped defaulting. That hazard is the helper's; it is
     *      reported rather than fixed here, because the owner excluded rewriting the helper.
     *
     * THE SHAPE IS COPIED FROM `unreconciledCaptures()` IN THIS SAME FILE rather than invented.
     * That handler already refuses this principal, for the reason stated there -- a money REVIEW
     * must not silently default to an arbitrary tenant -- and consistency with an existing in-repo
     * decision beats a new mechanism.
     *
     * THE OPERATOR TEST IS `UserPolicy::isOperator`, AND THAT IS A CORRECTION TO THIS SLICE'S OWN
     * FIRST DRAFT, which carried `strtolower(trim((string) $caller->type)) === 'super admin'`
     * copied from `unreconciledCaptures`. `OperatorCheckCensusTest` records a MEASURED defect of
     * exactly that shape: `OrderController::fileExport` used the shared helper while
     * `mayUseOrderScreen` carried its own `strtolower(trim(...))`, and for `users.type` =
     * `' super admin'` the two ANSWERED DIFFERENTLY -- the order screen admitting a principal the
     * document guard refused. P1-SEC-11 criterion 3 exists to end that: *"the operator is defined
     * once: normalised comparison, one helper"*. A ninth hand-rolled spelling beside the helper is
     * the defect, not extra safety.
     *
     * AND `rtrim` LOSES NOTHING HERE, which is the part worth checking rather than assuming.
     * `rtrim(' ')` is what MySQL's PAD SPACE collation actually treats as equal, so the helper
     * agrees with `User::where('type', 'super admin')` and with every SQL-side operator check;
     * `trim` would have claimed `' super admin'` is the operator while the ENGINE says it is not.
     * The guard is still a strict SUPERSET of the fallback condition: PHP's `==` between two
     * non-numeric strings is a plain string comparison, so `getCurrentStore()`'s
     * `$user->type == 'super admin'` is true for the exact literal and nothing else -- and
     * `isOperator('super admin')` is true for that literal. SO EVERY INPUT THAT REACHES THE
     * FALLBACK IS REFUSED.
     *
     * THE EXTRA REFUSALS ARE A SET, NOT ONE CASE, and this paragraph understated them until an
     * independent review measured it: `isOperator()` LOWERCASES as well as rtrims, so `Super
     * Admin`, `SUPER ADMIN` and `Super Admin ` are operators to the guard, while `helper.php`'s
     * `$user->type == 'super admin'` admits none of them. For every one of those the helper falls
     * through to the user's OWN store (or to null, which the `empty($storeId)` guard above already
     * refuses), so the guard refuses a caller the helper would have resolved correctly.
     *
     * THE GUARD IS STILL THE RIGHT SIDE OF THAT DISAGREEMENT. On MySQL's `utf8mb4_unicode_ci` --
     * case- and accent-insensitive, PAD SPACE -- those rows ARE the operator to every SQL query in
     * this codebase, so `isOperator()` agrees with the engine and the helper's `==` is the
     * component that is out of step. Refusing a row the database calls an operator is fail-closed;
     * admitting it would not be. Reaching it also needs a hand-edited `users.type`: the only
     * writers are `'admin'`, `'customer'`, the seeder's exact `'super admin'`, and role names
     * gated by `RolePolicy::RESERVED_NAMES` -- AND a granted finance permission, because such a
     * row fails `AuthServiceProvider:117`'s strict `===` operator limb and reaches these handlers
     * only on the delegated `isAbleTo()` limb.
     *
     * `Services\MerchantQuickActions:143` already pairs the same helper with the same
     * `empty($user->current_store)` for the same question.
     *
     * `unreconciledCaptures` STILL CARRIES THE OLD SPELLING and is deliberately left alone: it is
     * outside this decision's scope, converting it would change a refusal boundary the owner did
     * not authorise touching, and it is reported instead. Note that NEITHER spelling is counted by
     * `OperatorCheckCensusTest::PATTERNS`, whose three PCREs require `type` immediately followed by
     * the operator -- `type)) === 'super admin'` does not match. That is census-failure mode 1 from
     * the project skill (keyed on spelling) and is reported, not silently relied upon.
     *
     * NOT A MERCHANT'S PROBLEM. `getCurrentStore()` falls through to
     * `Store::where('created_by', $user->id)->first()` for a non-operator, so a merchant with no
     * selection resolves THEIR OWN single tenant -- a legitimate implicit resolution that the
     * owner's "normal merchant -> unchanged" requires this guard to leave alone. The operator limb
     * is therefore part of the predicate and not a convenience.
     */
    private function operatorHasChosenNoStore(): bool
    {
        $caller = auth()->user();

        return $caller !== null
            && \App\Policies\UserPolicy::isOperator($caller)
            && empty($caller->current_store);
    }

    /**
     * THE ONE REFUSAL, so eight handlers cannot drift apart in message or in logging.
     *
     * The caller passes its OWN redirect target, because each of these handlers already has a
     * settled one and the null-store slice's reasoning for each still applies: `index()` must
     * terminate at `dashboard` (`back()` loops there, because Laravel 11's
     * `StartSession::storeCurrentUrl()` sets the previous URL on every GET with a matched route
     * including one that answers a redirect, and `finance.index` IS that handler); the three
     * mutators that answer `route('finance.index')` keep it; and the four that answer `back()`
     * keep that. A refused POST's `back()` resolves to the last GET, so it cannot loop.
     *
     * THE MESSAGE IS THIS CONTROLLER'S EXISTING `__('No store is selected.')`, reused rather than
     * replaced, for two reasons. It is literally the condition -- for an operator who has chosen
     * nothing, no store IS selected -- and it is already translated in `resources/lang/ar.json`,
     * where a newly invented string would not be. A more directive wording ("choose a merchant
     * first") would need an `ar.json` entry owned by the open finance-translation task, so it is
     * reported rather than taken. NOTE that `approveWithdrawal`, `rejectWithdrawal` and
     * `payWithdrawal` phrase their own PRE-EXISTING null-store refusal as
     * `__('No store selected.')` -- a different string, and one with NO Arabic translation
     * (measured). That is left exactly as it was; this guard answers with the translated form.
     *
     * IT IS LOGGED. A platform operator attempting a money write against an unchosen tenant is
     * precisely the event the security log inventory exists for, and this file already sets that
     * precedent in `refuseDuplicateWalletChange()`. One log site, so one inventory row.
     */
    private function refuseUnchosenOperatorStore(
        string $handler,
        \Illuminate\Http\RedirectResponse $redirect
    ): \Illuminate\Http\RedirectResponse {
        Log::warning('Financial action refused: operator has selected no merchant store', [
            'handler' => $handler,
            'user_id' => auth()->id(),
            'fallback_store_id' => getCurrentStore(),
        ]);

        return $redirect->with('error', __('No store is selected.'));
    }

    public function updateFinancialPaymentStatus(Request $request, $id)
    {
        if (!$this->canFinance('Edit Finance Payment Status')) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        /*
         * P4-F128 -- A REASON IS REQUIRED, AND IT IS NOT COSMETIC.
         *
         * Owner decision: "finance-screen adjustment needs authz + reason + auditable event." This
         * handler already had the authz (canFinance, operator-first through the `finance` gate). It
         * had neither of the other two.
         *
         * WHY THE REASON IS REQUIRED RATHER THAN OPTIONAL. This is the surface that creates the
         * divergence F128 is about: it moves store_order_financials AND the wallet, and it does not
         * touch the order, so afterwards the customer's settlement and the merchant's entitlement
         * disagree and no screen shows it. That is sometimes exactly right -- cash arrived outside
         * the gateway -- and sometimes a mistake. Which one it was is a fact only the person
         * clicking holds, and five minutes later nobody can recover it. An optional field would be
         * left blank precisely when it matters.
         *
         * WHERE IT IS STORED: the AuditLog row below, NOT a new column. `store_order_financials`
         * has no reason and no actor column, and adding one is a GATE F schema change -- a separate
         * owner decision, and not one this fix needs, because AuditLog already carries actor, store,
         * subject, before/after, IP and user agent.
         */
        /*
         * THE ENCODING RULE IS NOT DECORATION -- IT CLOSES AN AUDIT-EVASION PATH.
         *
         * MEASURED, by driving it: a `reason` carrying a malformed UTF-8 byte sequence
         * ("bad \xC3\x28 bytes") passes `string` (is_string) and `max` (mb_strlen), reaches the
         * AuditLog write, and json_encode() returns false -- so Eloquent throws
         * JsonEncodingException. By then markFinancialAsPaid has COMMITTED inside its own
         * transaction, and this handler opens no outer one. Result: money moved, NO AUDIT ROW,
         * HTTP 500. The principal who benefits is the one this slice exists to hold to account.
         *
         * This route carries no `xss` middleware, and Laravel's TrimStrings falls back to plain
         * trim() when its /u preg_replace fails, so nothing upstream normalises the bytes.
         *
         * IT IS FIXED IN THE VALIDATOR, BEFORE ANY MONEY MOVES -- deliberately NOT by wrapping the
         * audit write in a catch. A silently dropped audit row is the same evasion with no 500 to
         * notice it by.
         */
        /*
         * THE ACCEPTED SET IS READ FROM THE HELPER THE FORM READS -- `P05-01`.
         *
         * It was the literal `in:paid,unpaid`, which is what
         * `EntitlementStateLabel::selectable()` returns today, so this changes no behaviour. What
         * it removes is the SECOND COPY: the view offers exactly the options that helper admits
         * (`resources/views/finance/index.blade.php`), and the two lists agreed only because
         * nobody had changed either. Widening the form alone would have produced a 422 on an
         * option the product itself rendered; narrowing it alone would have left this door
         * accepting a value no form offers.
         *
         * THE RESTRICTION ITSELF IS DELIBERATE AND STAYS. `cancelled` and `refunded` are written
         * by the engine (`P4-F124`, `P4-F127`), and `P5-FIN-3` settled that a refund REQUEST is
         * not a completion -- so a dropdown declaring either by hand would be a business-rule
         * change, which is the owner's. Both directions are pinned by
         * `FinanceAdjustmentAccountabilityTest`.
         */
        $request->validate([
            'payment_status' => ['required', \Illuminate\Validation\Rule::in(
                \App\Support\Finance\EntitlementStateLabel::selectable()
            )],
            'reason' => [
                'required',
                'string',
                'max:255',
                function ($attribute, $value, $fail) {
                    if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
                        $fail(__('The reason must be valid text.'));
                    }
                },
            ],
        ], [], [
            /*
             * GAP-149 -- THE REFUSAL MUST NAME THE FIELD IN THE MERCHANT'S OWN LANGUAGE.
             *
             * Laravel derives `:attribute` from the FIELD NAME, so a refusal on this door read, in
             * Arabic, `القيمة المحددة لـ payment status غير صحيحة.` -- an Arabic sentence with the
             * raw snake-cased column name in the middle of it. Measured by driving the route, not
             * reasoned: `resources/lang/ar/validation.php` has `'attributes' => []`, so there is
             * nothing for the framework to substitute and it falls back to the column.
             *
             * THIS IS REACHED BY ORDINARY USE, which is why it is worth a line here. A
             * `<option ... selected disabled>` submits NO value, so on any of the four
             * engine-written states a merchant who presses Update without first choosing `paid` or
             * `unpaid` sends no `payment_status` and lands on `required`. P5-R4 widened the control
             * from the two reversals to all four, which turned a rare dead end into a routine one.
             *
             * `Payment Status` IS THE SCREEN'S OWN WORD FOR THIS COLUMN -- it is the table header
             * two cells to the left -- and it is already translated in both languages
             * (`resources/lang/ar.json`: 'حالة الدفع'), so this introduces no new string and
             * invents no Arabic. Declared HERE rather than in `ar/validation.php`'s `attributes`
             * array deliberately: that array is global, and `payment_status` is also a column on
             * `orders` and on `plan_orders`, where the phrase a merchant should read is a
             * SETTLEMENT and not an entitlement. The two must not be given one name by a global
             * rule -- the whole of P4-F124 is that they are different facts.
             *
             * `reason` is deliberately NOT given one. The only candidate key, `Reason`, is in
             * neither language file, so naming it here would substitute one untranslated English
             * word for another while reading as though it had been fixed. It is reported as a key
             * to add instead.
             */
            'payment_status' => __('Payment Status'),
        ]);

        $storeId = getCurrentStore();

        /*
         * Same guard and the same reasoning as index(), which carries the full account.
         *
         * THIS HANDLER ALREADY REFUSED a storeless caller, so what changes is only the
         * DIAGNOSIS. `where('store_id', null)` compiles to `store_id IS NULL`, and
         * `store_order_financials.store_id` is NOT NULL, so no row matched and the answer was
         * `__('Financial record not found.')` below -- measured. That message blames the RECORD
         * for a condition of the SESSION and sends a merchant looking for an order that is
         * perfectly present. `back()` is how this handler's two other refusals answer.
         */
        if (empty($storeId)) {
            return redirect()
                ->back()
                ->with('error', __('No store is selected.'));
        }

        // OWNER DECISION 7. "Approve a payment" is named in the decision verbatim, and that is
        // what marking a financial paid is: OrderFinancialService::markFinancialAsPaid() moves
        // store_wallets.total_income and available_balance for the tenant the id belongs to.
        // `back()` is this handler's own refusal shape, used by its two others.
        if ($this->operatorHasChosenNoStore()) {
            return $this->refuseUnchosenOperatorStore(
                'updateFinancialPaymentStatus',
                redirect()->back()
            );
        }

        $financial = DB::table('store_order_financials')
            ->where('id', $id)
            ->where('store_id', $storeId)
            ->first();

        if (!$financial) {
            return back()->with(
                'error',
                __('Financial record not found.')
            );
        }

        try {

            if ($request->payment_status === 'paid') {

                app(OrderFinancialService::class)
                    ->markFinancialAsPaid((int) $financial->id);

            } else {

                app(OrderFinancialService::class)
                    ->markFinancialAsUnpaid((int) $financial->id);
            }

        } catch (\Exception $e) {

            return back()->with(
                'error',
                $e->getMessage()
            );
        }

        /*
         * P4-F128 -- the auditable event, written only after the move succeeded.
         *
         * AFTER the try/catch on purpose: a failed adjustment moved no money, and recording one as
         * though it had would make the audit trail lie in the direction that matters most.
         *
         * WHAT IT DELIBERATELY RECORDS. `settlement_unchanged` is the order's own payment_status,
         * captured here and written into the audit row even though this handler does not touch it.
         * That is the point: it makes the divergence this adjustment CREATES visible at the moment
         * it is created, from the audit trail alone, without needing the reconciliation report to
         * find it later. A reader of this row can see both sides and the stated reason together.
         */
        \App\Models\AuditLog::record(
            'finance.financial_payment_status.updated',
            null,
            [
                'financial_id' => (int) $financial->id,
                'order_id' => (int) $financial->order_id,
                'entitlement_state' => $financial->payment_status,
                'paid_amount' => $financial->paid_amount,
            ],
            [
                'financial_id' => (int) $financial->id,
                'order_id' => (int) $financial->order_id,
                /*
                 * THE STATE THAT RESULTED, RE-READ -- not the state that was requested.
                 *
                 * Recording `$request->payment_status` here was wrong, and ordinary use reaches it:
                 * markFinancialAsUnpaid writes NOTHING unless the row is exactly 'paid', so an
                 * adjustment to 'unpaid' on a `cancelled`, `refunded`, `pending` or
                 * `partially_paid` row is a complete no-op. And the screen's select offers only
                 * unpaid/paid, so on a cancelled row NEITHER option carries `selected` and the
                 * browser submits the first one -- 'unpaid'. A merchant clicking Update on a
                 * cancelled row would have signed a reasoned audit entry describing a movement
                 * that did not happen.
                 *
                 * Both values are kept: `requested_state` is what was asked for, and
                 * `entitlement_state` is what is actually in the row afterwards. Where they differ,
                 * the audit row shows the request was a no-op instead of hiding it.
                 */
                'requested_state' => $request->payment_status,
                'entitlement_state' => DB::table('store_order_financials')
                    ->where('id', $financial->id)
                    ->where('store_id', $storeId)
                    ->value('payment_status'),
                'reason' => $request->input('reason'),
                /*
                 * SCOPED BY store_id, and the raw-query tenancy inventory is what insisted.
                 *
                 * The first draft read the order by id alone, reasoning that `$financial` was
                 * already fetched `where('store_id', $storeId)` so its order_id must belong here.
                 * That reasoning is exactly what leg 1 of the new reconciliation exists to DOUBT:
                 * D4 reports financial rows whose order belongs to another store. If such a row
                 * exists, the unscoped read would have copied another tenant's settlement into
                 * this tenant's audit log.
                 *
                 * Scoped, that case yields null instead -- which reads correctly as "the order
                 * this row names is not ours", and is the honest answer.
                 */
                'settlement_unchanged' => optional(
                    DB::table('orders')
                        ->where('id', $financial->order_id)
                        ->where('store_id', $storeId)
                        ->first()
                )->payment_status,
            ]
        );

        return back()->with(
            'success',
            __('Financial payment status updated successfully.')
        );
    }


    /**
     * D4 / D-29.4 — THE REVIEW PATH FOR A COLLECTED PAYMENT THAT HAS NO ORDER.
     *
     * The owner's decision is a REFUSAL first and a feature second: *"a merchant's statement alone
     * is not payment proof."* Where no gateway verification exists, the capture must stay in a
     * review / pending-settlement state, show a needs-follow-up status, keep the reference and the
     * available information without disclosing secrets, create no duplicate order, declare no
     * capture success without evidence, release or restore no stock on a guess, and not release the
     * replay claim unsafely. What D4 then asks for is *"a documented review path with permissions
     * and an audit log"*.
     *
     * SO THIS HANDLER IS DEFINED BY WHAT IT CANNOT DO, and that is the whole design rather than
     * caution about an unfinished one:
     *
     *   - It is a GET. There is no POST sibling, no form and no action column, because every action
     *     a reviewer might want — mark paid, create the order, release the claim, restore stock —
     *     is a thing D-29.4 forbids doing without evidence. An empty action column would invite
     *     somebody to fill it.
     *   - It never writes to `order_gateway_references`. `GatewayReference` has no `markPaid`, no
     *     claim release and no stock movement, and this handler adds none.
     *   - It never touches the replay claims. A capture appearing here means the claim did its job.
     *
     * PERMISSION: `View Finance Dashboard`, which is SEEDED (`Utility::addNewData()`) and is a VIEW
     * name for a VIEW surface. Both halves matter. A name absent from the seeder cannot exist as a
     * row, and this controller is where that was learned — all six finance names were gated on
     * while none was seeded, so every finance mutator was 403 for everyone including the operator.
     * And this file's own `WITHDRAWAL_REVIEW_PERMISSIONS` exists because a VIEW permission had been
     * authorising three money-moving actions: read must not imply write. A read-only surface takes
     * a read permission, and no new name is invented that would need a seeder entry to work.
     *
     * The gate is `canFinance()`, i.e. `Gate::allows('finance', ...)`, which is operator-first and
     * then `isAbleTo()` — the ordering CLAUDE.md requires, because `isAbleTo()` alone REFUSES the
     * platform operator.
     *
     * TENANT ISOLATION comes from `getCurrentStore()`, never from request input: a predicate built
     * from a caller-supplied `store_id` only compares the caller's own two values, which has
     * produced four separate defects here.
     *
     * THE AUDIT ENTRY IS OF THE REVIEW ITSELF. Nothing is changed, so there is no before-and-after
     * to record; what is worth recording is that somebody LOOKED, and at how many unresolved
     * captures. D4 asks for an audit log on the review path, and a read is the only thing this path
     * does.
     */
    /**
     * A refusal that distinguishes "no store" from "no captures", in both response shapes.
     *
     * It returns BEFORE the audit write, deliberately: an audit row saying a review happened, when
     * the handler could not establish whose money it was reviewing, is a false record of a control
     * having been exercised.
     */
    private function unresolvedStoreRefusal(Request $request, string $reason)
    {
        if ($request->expectsJson()) {
            return response()->json([
                'status' => 'fail',
                'message' => __('No store is selected, so collected payments cannot be reviewed.'),
                'reason' => $reason,
            ], 409);
        }

        return redirect()->back()->with(
            'error',
            __('No store is selected, so collected payments cannot be reviewed.')
        );
    }

    public function unreconciledCaptures(Request $request)
    {
        if (!$this->canFinance('View Finance Dashboard')) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        /*
         * THE STORE MUST RESOLVE EXPLICITLY, AND A MONEY REVIEW IS WHERE THAT MATTERS MOST.
         *
         * Three findings from an independent review of this handler, all of them about
         * `getCurrentStore()` answering something other than "the caller's store":
         *
         *   F157 — for an operator whose `current_store` is empty (the normal state for one who has
         *   never used the store switcher) the helper returns the HARDCODED LITERAL 1. So the
         *   operator was shown one arbitrary tenant's collected payments, with that tenant's
         *   gateway references, AND the audit row was stamped with that tenant's id.
         *
         *   A STAFF user whose `current_store` was never set falls through to
         *   `Store::where('created_by', $user->id)->first()` — and staff do not create stores — so
         *   it returns NULL. `GatewayReference::unreconciled()` then short-circuits on
         *   `! is_numeric($storeId)` and returns an empty collection, so an authorised reviewer was
         *   told "no payments are awaiting review" WHILE THEIR EMPLOYER HAD COLLECTED MONEY WITH NO
         *   ORDER. That is the worst possible wrong answer on this page: it is the one that makes a
         *   reviewer stop looking.
         *
         * An empty list is indistinguishable from a clean one, so the only safe behaviour is to
         * REFUSE rather than render. The refusal says which condition failed, because "no store"
         * and "no captures" are different facts and the merchant can act on the first.
         */
        $storeId = getCurrentStore();

        if (! is_numeric($storeId) || (int) $storeId <= 0) {
            return $this->unresolvedStoreRefusal($request, 'no store is selected');
        }

        /*
         * AND THE OPERATOR MUST HAVE CHOSEN ONE. `getCurrentStore()` cannot distinguish "the
         * operator picked store 1" from "the operator picked nothing and the helper defaulted", so
         * the column is read directly here. An operator who has selected a store is served
         * normally — the operator is not refused from the surface, only from an unchosen default.
         */
        $caller = auth()->user();

        if ($caller
            && strtolower(trim((string) $caller->type)) === 'super admin'
            && empty($caller->current_store)) {
            return $this->unresolvedStoreRefusal($request, 'select a store first');
        }

        $captures = \App\Services\GatewayReference::unreconciled($storeId);

        /*
         * NO SECRETS LEAVE THIS HANDLER. D-29.4: "keep the reference and available information
         * without disclosing secrets". The table holds no key or token -- `gateway` is a name,
         * `amount` and `capture_state` are values the merchant already owns -- so the projection
         * below is explicit rather than passing the row through, and a column added to that table
         * later does not reach a screen by default.
         *
         * `reference` IS NO LONGER ALWAYS "THE GATEWAY'S OWN PUBLIC TRANSACTION ID", AND THIS
         * ARGUMENT SAID IT WAS -- `F8` of the third independent financial review. Since `P01-D2`'s
         * durable replay claim, a return on a gateway that sends no reference of its own is keyed
         * on the SERVER's `checkout_nonce`, written as `checkout:<uuid>`, and one whose reference
         * exceeds `varchar(191)` is keyed on `sha1:<digest>` (`F9`). So three shapes reach this
         * screen, not one.
         *
         * THE NO-SECRETS CONCLUSION IS UNCHANGED, and that is why this is a correction to the
         * REASONING rather than to the projection. A `checkout_nonce` is a server-generated UUID
         * that identifies a checkout attempt and authorises nothing -- it is not a session id, not
         * a token, and holding it grants no access -- and a SHA-1 digest discloses less than the
         * value it stands for. What was wrong was the justification, which rested on every
         * reference being the gateway's; the merchant is the store's own owner reading their own
         * store's captures either way.
         */
        $rows = collect($captures)->map(fn ($row) => [
            'gateway' => (string) ($row->gateway ?? ''),
            'reference' => (string) ($row->reference ?? ''),
            'amount' => (string) ($row->amount ?? ''),
            'capture_state' => (string) ($row->capture_state ?? 'unknown'),
            'seen_at' => (string) ($row->created_at ?? ''),
        ])->values();

        \App\Models\AuditLog::record(
            'finance.unreconciled_captures.reviewed',
            null,
            [],
            ['count' => $rows->count(), 'store_id' => $storeId]
        );

        if ($request->expectsJson()) {
            /*
             * `record_available` IS NOT DECORATION. The D-29.3 migration is dev/test-only until the
             * owner authorises it, so in production `order_gateway_references` DOES NOT EXIST — and
             * `GatewayReference::unreconciled()` returns an empty collection when the table is
             * absent. Without this key the JSON branch answered
             * `200 {"status":"success","needs_follow_up":0,"captures":[]}` on exactly the
             * environment where the record cannot be consulted: a caller or an integration reads
             * that as "no collected payment is unresolved", which is the one conclusion the data
             * cannot support. The HTML branch already said so in a warning; the JSON branch said
             * nothing. Measured by an independent review with the table dropped.
             */
            return response()->json([
                'status' => 'success',
                'record_available' => \App\Services\GatewayReference::available(),
                'needs_follow_up' => $rows->count(),
                'captures' => $rows,
            ]);
        }

        return view('finance.unreconciled-captures', [
            'captures' => $rows,
            'tableIsAvailable' => \App\Services\GatewayReference::available(),
        ]);
    }

    public function index(Request $request)
    {
        if (!$this->canFinance('View Finance Dashboard')) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        $storeId = getCurrentStore();

        /*
         * NO STORE, NO DASHBOARD. THE ACCOUNT FOR ALL FOUR OF THESE GUARDS LIVES HERE.
         *
         * Six handlers on this controller already refuse a principal for whom `getCurrentStore()`
         * answers nothing -- addBalance and deductBalance under the F270 rationale,
         * approveWithdrawal / rejectWithdrawal / payWithdrawal through `financeStoreId()`, and
         * unreconciledCaptures. Four did not: this one, requestWithdrawal(), withdrawals() and
         * updateFinancialPaymentStatus(). The shape is copied from addBalance rather than
         * invented, and each of the four answers the way that handler's OWN existing refusals
         * answer, which is already true of all six siblings.
         *
         * WHAT WAS REALLY WRONG, AND WHAT WAS NOT. `store_id` is NOT NULL in `store_wallets`,
         * `store_withdrawals` AND `store_order_financials` -- the measured production structure in
         * `App\Support\Database\GateFProductionSchema::DDL`, reconciled against a restored copy of
         * the production dump. So `where('store_id', null)`, which compiles to `store_id IS NULL`,
         * matches NO ROW IN ANY TENANT, there is no shared null-store wallet to credit, and the
         * matching INSERT cannot succeed at all. Nothing was disclosed and no money could move:
         * this is HARDENING, and an exposure read into it would be wrong.
         *
         * What it actually was, measured by driving each handler with a delegated principal who
         * holds a real Finance permission row and resolves no store
         * (tests/Feature/Security/FinanceNullStoreGuardTest):
         *
         *   here                            HTTP 500. The lazy `StoreWallet::create()` below
         *                                   violates NOT NULL, so the finance dashboard was an
         *                                   error page.
         *   requestWithdrawal()             flashed the raw ModelNotFoundException text, naming
         *                                   `App\Models\StoreWallet` to the user.
         *   withdrawals()                   an empty result set -- see the note there.
         *   updateFinancialPaymentStatus()  refused, but blamed the record.
         *
         * IT IS A PURE GUARD: it refuses only requests that already fail, because the insert it
         * stands in front of is one the database rejects. THE LAZY CREATE ITSELF IS DELIBERATELY
         * LEFT for a RESOLVED store, whose wallet may predate StoreController's own
         * `firstOrCreate` (:179-191, :336); that path is untouched and a positive control pins it.
         *
         * THE OPERATOR IS NOT AFFECTED, AND THAT IS A DECISION RATHER THAN AN OVERSIGHT.
         * `getCurrentStore()` (helper.php:767-781) returns the HARDCODED LITERAL 1 for a
         * 'super admin' whose `current_store` is empty, so such an operator never reaches this
         * branch: store 1's wallet is created for them today and still is. Refusing it would
         * REMOVE a capability that works, which is an owner decision and is escalated rather than
         * taken here. unreconciledCaptures DOES refuse that case, for a reason stated there -- a
         * money REVIEW must not silently default to an arbitrary tenant -- and the asymmetry is
         * intentional.
         *
         * WHY THE TARGET IS `dashboard` AND NOT addBalance's `finance.index` OR the siblings'
         * `back()`. THIS HANDLER *IS* finance.index, so addBalance's target is a redirect to
         * itself. And `back()` -- the shape approveWithdrawal, rejectWithdrawal, payWithdrawal and
         * unreconciledCaptures all use -- IS A LOOP HERE, which is not obvious and was nearly
         * shipped: Laravel 11's `StartSession::storeCurrentUrl()` (:200-209) sets the previous URL
         * on EVERY GET with a matched route, INCLUDING ONE THAT ANSWERS A REDIRECT, so for a
         * merchant whose last page was /finance -- the common case, since losing a store happens
         * after using it -- `back()` returns /finance and the two bounce forever. A 302 chain is
         * worse than the 500 it replaces, so the target has to be a route outside this surface.
         *
         * With this handler terminating at /dashboard, withdrawals() and requestWithdrawal() can
         * keep their own `route('finance.index')` and updateFinancialPaymentStatus() its `back()`:
         * every finance refusal now ends here, and here ends outside finance.
         *
         * HONEST ABOUT WHAT THE MERCHANT THEN SEES, because the dashboard is NOT a working page
         * for this principal either: `/dashboard` is itself a 500 for a storeless caller --
         * measured -- because `partision/header.blade.php` hands the resolved store to
         * `HomeController::getThemeUrl()`, which reads `$store->slug` on null. THE SHARED CHROME
         * IS BROKEN FOR EVERY MERCHANT SCREEN A STORELESS PRINCIPAL OPENS, and that is reported
         * separately; it is not finance's to fix and this guard does not claim to. What this guard
         * does buy is real and bounded: no impossible INSERT against a money table, no
         * exception text on screen, no silently empty money list, and a flash message that names
         * the true condition for the moment the chrome is repaired.
         */
        if (empty($storeId)) {
            return redirect()
                ->route('dashboard')
                ->with('error', __('No store is selected.'));
        }

        /*
         * OWNER DECISION 7 -- AND THIS HANDLER IS A WRITE, WHICH IS EASY TO MISS ON A DASHBOARD.
         *
         * The lazy `StoreWallet::create()` a few lines below is the FIRST thing the owner's
         * decision names: *"must not create a wallet"*. So an operator who has chosen no merchant
         * opening /finance was creating a wallet row for whoever owns store 1.
         *
         * THIS SUPERSEDES THE PARAGRAPH ABOVE that reads "THE OPERATOR IS NOT AFFECTED, AND THAT
         * IS A DECISION RATHER THAN AN OVERSIGHT ... Refusing it would REMOVE a capability that
         * works, which is an owner decision and is escalated rather than taken here." That
         * escalation is what produced owner decision 7, and the owner decided to refuse. The
         * paragraph is kept rather than deleted because it records why the earlier slice stopped
         * where it did, and because its reading of the severity was WRONG in a way worth keeping
         * visible: "store 1's wallet is created for them today and still is" treated the fallback
         * as harmless, when store 1 belongs to a merchant who did not ask for it.
         *
         * `dashboard` is this handler's own target, for the reason given above: `back()` loops
         * here and `finance.index` IS this handler.
         */
        if ($this->operatorHasChosenNoStore()) {
            return $this->refuseUnchosenOperatorStore('index', redirect()->route('dashboard'));
        }

        $currencyCode = Setting::where('store_id', $storeId)
            ->where('name', 'defult_currancy')
            ->value('value') ?? 'USD';

        $wallet = StoreWallet::where(
            'store_id',
            $storeId
        )->first();

        if (!$wallet) {

            $wallet = StoreWallet::create([
                'store_id' => $storeId,
                'currency_code' => $currencyCode,
                'available_balance' => 0,
                'pending_balance' => 0,
                'withdrawal_pending_balance' => 0,
                'total_income' => 0,
                'total_withdrawn' => 0,
            ]);
        }

        $query = StoreWalletTransaction::where(
            'store_id',
            $storeId
        );

        // ==========================================
        // 🔍 معالجة البحث الذكي حسب الحقل المحدد
        // ==========================================
        if ($request->filled('search_field') && $request->filled('search_value')) {
            $field = $request->search_field;
            $value = $request->search_value;

            switch ($field) {
                case 'id':
                    $query->where('id', $value);
                    break;

                case 'created_at':
                    $query->whereDate('created_at', $value);
                    break;

                case 'type':
                    $query->where('type', $value);
                    break;

                case 'description':
                    $query->where('description', 'LIKE', "%{$value}%");
                    break;

                case 'currency_code':
                    $query->where('currency_code', 'LIKE', '%' . strtoupper($value) . '%');
                    break;

                case 'credit':
                    $query->where('direction', 'credit')
                          ->where('amount', $value);
                    break;

                case 'debit':
                    $query->where('direction', 'debit')
                          ->where('amount', $value);
                    break;

                case 'balance_before':
                    $query->where('balance_before', $value);
                    break;

                case 'balance_after':
                    $query->where('balance_after', $value);
                    break;

                case 'status':
                    $query->where('status', $value);
                    break;
            }
        }

        // ==========================================
        // 📅 معالجة الفلاتر التقليدية (التاريخ، النوع، الحالة)
        // ==========================================
        if ($request->filled('from_date')) {
            $query->whereDate(
                'created_at',
                '>=',
                $request->from_date
            );
        }

        if ($request->filled('to_date')) {
            $query->whereDate(
                'created_at',
                '<=',
                $request->to_date
            );
        }

        if ($request->filled('type')) {
            $query->where(
                'type',
                $request->type
            );
        }

        if ($request->filled('status')) {
            $query->where(
                'status',
                $request->status
            );
        }

        $transactions = $query
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString();

        $orderFinancials = DB::table(
            'store_order_financials'
        )
            ->where('store_id', $storeId)
            ->orderByDesc('id')
            ->paginate(
                15,
                ['*'],
                'orders_page'
            )
            ->withQueryString();

        /*
         | P5-10 / ANA-006, the SECOND profit figure on this screen. The per-order table prints
         | `gross_profit` raw, and `product_cost` is `decimal(15,2) NOT NULL DEFAULT '0.00'`, so
         | a row whose cost was never captured reports the WHOLE order value as margin.
         |
         | Counted over the store's entire ledger rather than the visible page: the table
         | paginates 15 at a time, and a caveat that changed as the merchant paged would be
         | describing the page instead of the books.
         |
         | `store_order_financials` has NO model, so no global scope will add a tenant predicate
         | here -- the explicit `store_id` below is the only one there is.
         */
        $orderFinancialsTotal = (int) DB::table('store_order_financials')
            ->where('store_id', $storeId)
            ->count();

        $orderFinancialsWithoutCost = (int) DB::table('store_order_financials')
            ->where('store_id', $storeId)
            ->where('product_cost', '<=', 0)
            ->count();

        /*
         |--------------------------------------------------------------------------
         | Inventory
         |--------------------------------------------------------------------------
         |
         | GAP-150 item 1 / owner decision `P05-02`: **no controller computes money inline** --
         | the metric layer is the single definition. These six figures were computed here, in a
         | nested PHP loop over every product of the store and, for a variant product, over every
         | one of its variants: one query for the catalogue plus one per variant product, with the
         | arithmetic, the branch choice, the rounding and the tenant predicate all inline on a
         | money surface.
         |
         | They are now read from `App\Support\Metrics\StoreInventoryValuation`, which aggregates
         | them in the DATABASE in two queries, carries the `store_id` predicate on both sides of
         | its variant join, and states its own caveats -- that `products.cost_price` cannot
         | distinguish a cost of zero from a cost nobody entered (measured
         | `decimal(15,2) NOT NULL DEFAULT 0.00`), and that the retail figures rest on `double`
         | columns while the cost figure does not (both measured on MariaDB, not read off a
         | migration). Read-only; it writes nothing.
         |
         | THE SCOPE IS DERIVED FROM THE AUTHENTICATED PRINCIPAL AND NEVER FROM REQUEST INPUT.
         | `$storeId` is `getCurrentStore()`, and the two guards above have already refused a
         | principal who resolves no store at all and an operator who has chosen no merchant --
         | so by this line the tenant is the caller's own. `MetricScope` cannot be built empty,
         | which matters because `whereIn('store_id', [])` compiles to `0 = 1` and would report a
         | figure indistinguishable from a store holding no stock.
         |
         | EVERY FIGURE IS UNCHANGED, and that is the whole point of the change rather than a
         | hope: `tests/Feature/Reports/StoreInventoryValuationMetricTest` pins all seven against
         | the values the loop produced, measured before the extraction, over a fixture that
         | drives both branches, a zero-stock product, a product with no recorded cost, a variant
         | product with no variants, and a second store -- including a variant row of that second
         | store hung off this store's product.
         */

        $inventory = \App\Support\Metrics\StoreInventoryValuation::forStore((int) $storeId);

        $inventoryUnits = $inventory->units();
        $inventoryCost = $inventory->cost();
        $inventoryRetailValue = $inventory->retailValue();
        $inventoryPotentialProfit = $inventory->potentialProfit();

        /*
         | ANA-006's disclosure, from the same read rather than a second pass. Only products the
         | figures actually VALUED are counted: an out-of-stock product contributes nothing to the
         | tiles, so it must not appear in the caveat that qualifies them. The count and the amount
         | are measured and self-adjusting -- they shrink as merchants fill cost in and the
         | disclosure disappears on its own -- which is why the view branches on the count rather
         | than printing a fixed sentence.
         */
        $inventoryValuedProducts = $inventory->valuedProducts();
        $inventoryUncostedProducts = $inventory->uncostedProducts();
        $inventoryUncostedRetail = $inventory->uncostedRetail();

        /*
         | GAP-152 / P05-04. THE INVENTORY CAVEATS TRAVEL WITH THE FIGURES INSTEAD OF BEING
         | RE-DECIDED IN THE VIEW.
         |
         | `StoreInventoryValuation` attaches `MONEY_FLOAT_PRECISION` unconditionally -- the retail
         | columns are `double`, measured on MariaDB (§16) -- and `COST_UNKNOWN` when a valued
         | product records no cost. Measured 2026-11-25: this controller passed the seven NUMBERS to
         | the view and dropped the caveat list, so the view disclosed the cost gap in its own prose
         | and the precision caveat reached NO surface in the product at all.
         |
         | `CaveatedFigure::forFigures()` is the set form of the carrier -- seven figures, one caveat
         | list, no single value -- and its `hint()` is composed FROM that list, so a caveat added to
         | the valuation arrives on this screen without this file or the view changing.
         |
         | THE COST CAVEAT IS ANSWERED IN THIS SURFACE'S OWN WORDS, and `PHASE-05-METRIC-DEFINITIONS.md`
         | §16 requires exactly that: `COST_UNKNOWN`'s sentence is written for §8's per-ORDER margin
         | ("for some orders ... those rows") and this screen counts PRODUCTS. The sentence below is
         | the one the view has shown since ANA-006, unchanged and under the same translation key --
         | it moves here only so that the carrier knows which caveat it discharges. The declaration
         | cannot be silent: `CaveatedFigure` refuses an empty answer.
         */
        $inventoryDisclosure = \App\Support\Metrics\CaveatedFigure::forFigures(
            __('right now'),
            $inventory->caveats(),
            [],
            $inventory->hasCaveat(\App\Support\Metrics\MetricCaveat::COST_UNKNOWN)
                ? [
                    \App\Support\Metrics\MetricCaveat::COST_UNKNOWN => __('Cost is not recorded for :uncosted of :valued in-stock products. Those products contribute :amount of retail value with no cost subtracted, so Potential Profit is overstated by up to that amount.', [
                        'uncosted' => number_format($inventoryUncostedProducts),
                        'valued' => number_format($inventoryValuedProducts),
                        'amount' => number_format($inventoryUncostedRetail, 2),
                    ]),
                ]
                : [],
        );

        /*
         | P5-16 / owner decisions D1 and D2. `Payments received` and `Estimated gross profit`, read
         | through the metric layer over the period the ledger can vouch for (LedgerCoverage), with the
         | start stated. See App\Support\Metrics\FinanceLedgerFigures. Read-only.
         */
        $ledgerFigures = \App\Support\Metrics\FinanceLedgerFigures::forStore((int) $storeId, (string) $currencyCode);

        /*
         | GAP-222. `Available to withdraw` is the third of D2's four figures and was the only one
         | printed as a bare decimal -- right number, no currency, on the tile whose currency is the
         | likeliest on this page to differ, because `store_wallets.currency_code` is written once at
         | provisioning and nothing rewrites it when `defult_currancy` changes. Read-only; converts
         | nothing. See App\Support\Metrics\WalletEntitlementFigure.
         */
        $walletFigure = \App\Support\Metrics\WalletEntitlementFigure::forStore((int) $storeId, (string) $currencyCode);

        /*
         | `D-29`, ruled 2026-12-06. The merchant's own view of what a lapsed verification costs:
         | `$kycWithdrawalsBlocked` hides the withdrawal form (the door refuses a POST anyway), and
         | `$kycWithdrawalNotices` is the ruling's *"notice before the cliff, not at it"* — records
         | that are STILL VALID today and stop being inside the renewal-notice window. Both come
         | from `KycWithdrawalRestriction`, which reads the GATE's own `isCurrent()` rather than a
         | second date arithmetic, and `$storeId` is the principal's own store resolved above.
         */
        $kycWithdrawalsBlocked = KycWithdrawalRestriction::blocks((int) $storeId);
        $kycWithdrawalRefusal = $kycWithdrawalsBlocked
            ? KycWithdrawalRestriction::refusalMessage((int) $storeId)
            : '';
        $kycWithdrawalNotices = KycWithdrawalRestriction::lapsingSoonFor((int) $storeId);

        return view(
            'finance.index',
            compact(
                'kycWithdrawalsBlocked',
                'kycWithdrawalRefusal',
                'kycWithdrawalNotices',
                'ledgerFigures',
                'walletFigure',
                'wallet',
                'transactions',
                'orderFinancials',
                'inventoryUnits',
                'inventoryCost',
                'inventoryRetailValue',
                'inventoryPotentialProfit',
                'inventoryValuedProducts',
                'inventoryUncostedProducts',
                'inventoryUncostedRetail',
                'inventoryDisclosure',
                'orderFinancialsTotal',
                'orderFinancialsWithoutCost'
            )
        );
    }


    public function addBalance(Request $request)
    {
        if (!$this->canFinance('Add Finance Balance')) {
            return redirect()->route('finance.index')->with('error', __('Permission denied.'));
        }


        $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'description' =>
                'required|string|max:255',
        ]);

        $storeId = getCurrentStore();

        /*
         * F270. NO STORE, NO WRITE — and this is not defensive padding.
         * `where('store_id', null)` compiles to `store_id IS NULL`, so a principal who resolves
         * no store would either fail on `firstOrFail()` or, if a wallet row with a null
         * `store_id` exists, CREDIT THAT ROW. A fingerprint keyed on an empty store would also
         * put every such principal onto one shared claim.
         */
        if (empty($storeId)) {
            return redirect()
                ->route('finance.index')
                ->with('error', __('No store is selected.'));
        }

        /*
         * OWNER DECISION 7 -- *"must not ... credit a wallet"*, named verbatim. THIS IS THE PATH
         * THAT WAS MEASURED MOVING MONEY: 100.00 -> 177.00 on another merchant's wallet.
         *
         * BEFORE THE CLAIM, DELIBERATELY. `Cache::add()` below is a put-if-absent that is released
         * only on a path which wrote nothing, so taking it first and then refusing would burn a
         * 60-second idempotency claim on a request that did nothing -- and the operator's genuine
         * retry, after choosing a merchant, would be refused as a duplicate of a credit that never
         * happened. The F270 note below has the full argument for why that release rule matters.
         */
        if ($this->operatorHasChosenNoStore()) {
            return $this->refuseUnchosenOperatorStore(
                'addBalance',
                redirect()->route('finance.index')
            );
        }

        $walletClaim = $this->walletChangeFingerprint(
            'credit',
            $storeId,
            (int) auth()->id(),
            $request->amount,
            $request->description
        );

        if (! Cache::add($walletClaim, self::WALLET_CHANGE_WRITING, now()->addSeconds(self::WALLET_CHANGE_CLAIM_SECONDS))) {
            return $this->refuseDuplicateWalletChange('credit', $storeId);
        }

        try {

        DB::transaction(function () use (
            $request,
            $storeId
        ) {

            $wallet = StoreWallet::where(
                    'store_id',
                    $storeId
                )
                ->lockForUpdate()
                ->firstOrFail();

            $currencyCode =
                $wallet->currency_code
                ?? 'USD';

            $before =
                (float) $wallet->available_balance;

            $amount =
                (float) $request->amount;

            $after = $before + $amount;

            $wallet->available_balance = $after;

            $wallet->total_income =
                (float) $wallet->total_income
                + $amount;

            $wallet->save();

            StoreWalletTransaction::create([
                'store_id' => $storeId,
                'wallet_id' => $wallet->id,
                'currency_code' => $currencyCode,

                'type' => 'manual_deposit',
                'direction' => 'credit',

                'amount' => $amount,

                'balance_before' => $before,
                'balance_after' => $after,

                'reference_type' => 'manual',
                'reference_id' => null,

                'description' =>
                    $request->description,

                'status' => 'completed',

                'created_by' => auth()->id(),
            ]);
        });

        } catch (\Throwable $e) {
            /*
             * THE TRANSACTION ROLLED BACK, so nothing was written and the claim must not hold.
             * Releasing only here is the point: a claim is released on a path that wrote nothing
             * and NEVER on a path that wrote something, which is what keeps a retry after a
             * successful write from crediting twice. The exception is re-thrown so the outcome
             * for the caller is exactly what it was before this guard existed.
             */
            Cache::forget($walletClaim);

            throw $e;
        }

        return redirect()
            ->route('finance.index')
            ->with(
                'success',
                __('Balance added successfully.')
            );
    }


    public function deductBalance(Request $request)
    {
        if (!$this->canFinance('Deduct Finance Balance')) {
            return redirect()->route('finance.index')->with('error', __('Permission denied.'));
        }

        $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'description' =>
                'required|string|max:255',
        ]);

        $storeId = getCurrentStore();

        /* F270, same reasoning as addBalance: `where('store_id', null)` compiles to `IS NULL`. */
        if (empty($storeId)) {
            return redirect()
                ->route('finance.index')
                ->with('error', __('No store is selected.'));
        }

        /*
         * OWNER DECISION 7 -- a debit of another merchant's wallet is squarely the decision's
         * *"tenant-specific money operation"*. Before the claim, for the reason given in
         * addBalance: a refused request must not burn the idempotency claim.
         */
        if ($this->operatorHasChosenNoStore()) {
            return $this->refuseUnchosenOperatorStore(
                'deductBalance',
                redirect()->route('finance.index')
            );
        }

        $walletClaim = $this->walletChangeFingerprint(
            'debit',
            $storeId,
            (int) auth()->id(),
            $request->amount,
            $request->description
        );

        if (! Cache::add($walletClaim, self::WALLET_CHANGE_WRITING, now()->addSeconds(self::WALLET_CHANGE_CLAIM_SECONDS))) {
            return $this->refuseDuplicateWalletChange('debit', $storeId);
        }

        try {

            DB::transaction(function () use (
                $request,
                $storeId
            ) {

                $wallet = StoreWallet::where(
                        'store_id',
                        $storeId
                    )
                    ->lockForUpdate()
                    ->firstOrFail();

                $currencyCode =
                    $wallet->currency_code
                    ?? 'USD';

                $before =
                    (float) $wallet->available_balance;

                $amount =
                    (float) $request->amount;

                if ($amount > $before) {
                    throw new \Exception(
                        __('Insufficient wallet balance.')
                    );
                }

                $after = $before - $amount;

                $wallet->available_balance = $after;

                $wallet->total_withdrawn =
                    (float) $wallet->total_withdrawn
                    + $amount;

                $wallet->save();

                StoreWalletTransaction::create([
                    'store_id' => $storeId,
                    'wallet_id' => $wallet->id,
                    'currency_code' => $currencyCode,

                    'type' => 'manual_withdrawal',
                    'direction' => 'debit',

                    'amount' => $amount,

                    'balance_before' => $before,
                    'balance_after' => $after,

                    'reference_type' => 'manual',
                    'reference_id' => null,

                    'description' =>
                        $request->description,

                    'status' => 'completed',

                    'created_by' => auth()->id(),
                ]);
            });

        } catch (\Exception $e) {

            /*
             * F270. NOTHING WAS WRITTEN — `DB::transaction` rolled back — so the claim is
             * released. "Insufficient wallet balance." reaches here, and an admin who tops the
             * wallet up and retries the SAME figure must not be refused as a duplicate of a
             * deduction that never happened.
             */
            Cache::forget($walletClaim);

            return redirect()
                ->route('finance.index')
                ->with(
                    'error',
                    $e->getMessage()
                );
        }

        return redirect()
            ->route('finance.index')
            ->with(
                'success',
                __('Balance deducted successfully.')
            );
    }


    public function requestWithdrawal(Request $request)
    {
        if (!$this->canFinance('Request Finance Withdrawal')) {
            return redirect()->route('finance.index')->with('error', __('Permission denied.'));
        }

        $request->validate([
            'amount' =>
                'required|numeric|min:0.01',
            'payment_method' =>
                'required|string|max:100',
            'payment_details' =>
                'required|string|max:2000',
            'store_note' =>
                'nullable|string|max:500',
        ]);

        $storeId = getCurrentStore();

        /*
         * Same guard and the same reasoning as index(), which carries the full account.
         *
         * Without it the `StoreWallet::where('store_id', $storeId)->lockForUpdate()
         * ->firstOrFail()` below threw a ModelNotFoundException into this handler's own
         * `catch (\Exception $e)`, which flashes `$e->getMessage()` -- so the merchant was shown
         * `No query results for model [App\Models\StoreWallet].`, an internal class name on a
         * money screen. Measured, not inferred.
         *
         * `route('finance.index')` is addBalance's target verbatim, and is where this handler's
         * permission refusal above already sends a caller.
         */
        if (empty($storeId)) {
            return redirect()
                ->route('finance.index')
                ->with('error', __('No store is selected.'));
        }

        /*
         * OWNER DECISION 7. This writes THREE rows for the resolved tenant -- it moves
         * `available_balance` into `withdrawal_pending_balance`, inserts a `store_withdrawals` row
         * and inserts a `withdrawal_request` ledger row -- so it is a *"tenant-specific money
         * operation"* under any reading. `route('finance.index')` is this handler's own target.
         */
        if ($this->operatorHasChosenNoStore()) {
            return $this->refuseUnchosenOperatorStore(
                'requestWithdrawal',
                redirect()->route('finance.index')
            );
        }

        /*
         * `D-29`, ruled 2026-12-06: A LAPSED VERIFICATION RESTRICTS WITHDRAWALS AND NOTHING ELSE.
         *
         * The store keeps trading and keeps accruing; money cannot LEAVE until it re-verifies.
         * `KycWithdrawalRestriction`'s docblock carries the ruling, the per-authority configuration
         * and the rule that makes it shippable — a lapse is a verification that WAS valid and
         * stopped being, never the ABSENCE of one, because four of the six document-kind cells are
         * deliberately empty and "not verified" counting as a lapse would block every withdrawal
         * on the platform.
         *
         * REFUSED AT THE DOOR AND NOT ONLY IN THE UI, which is the ruling's own instruction: the
         * screen hides the form, and this is what happens to a POST that arrives anyway.
         *
         * `$storeId` IS `getCurrentStore()`, resolved above from the authenticated principal's own
         * `current_store` and already refused when empty — never a request value. The refusal sits
         * ABOVE the transaction, so nothing is moved, locked or written on this path.
         */
        if (KycWithdrawalRestriction::blocks((int) $storeId)) {
            return redirect()
                ->route('finance.index')
                ->with('error', KycWithdrawalRestriction::refusalMessage((int) $storeId));
        }

        try {

            DB::transaction(function () use (
                $request,
                $storeId
            ) {

                $wallet = StoreWallet::where(
                        'store_id',
                        $storeId
                    )
                    ->lockForUpdate()
                    ->firstOrFail();

                $currencyCode =
                    $wallet->currency_code
                    ?? 'USD';

                $amount =
                    (float) $request->amount;

                if (
                    $amount >
                    (float) $wallet->available_balance
                ) {
                    throw new \Exception(
                        __('Insufficient available balance.')
                    );
                }

                $before =
                    (float) $wallet->available_balance;

                $wallet->available_balance -=
                    $amount;

                $wallet->withdrawal_pending_balance +=
                    $amount;

                $wallet->save();

                $withdrawal = StoreWithdrawal::create([
                    'store_id' => $storeId,
                    'wallet_id' => $wallet->id,

                    'amount' => $amount,

                    'status' => 'pending',

                    'payment_method' =>
                        $request->payment_method,

                    'payment_details' =>
                        $request->payment_details,

                    'store_note' =>
                        $request->store_note,

                    'requested_by' =>
                        auth()->id(),

                    'requested_at' => now(),
                ]);

                StoreWalletTransaction::create([
                    'store_id' => $storeId,
                    'wallet_id' => $wallet->id,
                    'currency_code' => $currencyCode,

                    'type' => 'withdrawal_request',
                    'direction' => 'debit',

                    'amount' => $amount,

                    'balance_before' => $before,
                    'balance_after' =>
                        $wallet->available_balance,

                    'reference_type' => 'withdrawal',
                    'reference_id' =>
                        $withdrawal->id,

                    'description' =>
                        'Withdrawal request #' .
                        $withdrawal->id,

                    'status' => 'pending',

                    'created_by' => auth()->id(),
                ]);
            });

        } catch (\Exception $e) {

            return redirect()
                ->route('finance.index')
                ->with(
                    'error',
                    $e->getMessage()
                );
        }

        return redirect()
            ->route('finance.index')
            ->with(
                'success',
                __('Withdrawal request submitted successfully.')
            );
    }


    public function withdrawals()
    {
        if (!$this->canFinance('View Finance Withdrawal Requests')) {
            return redirect()->route('finance.index')->with('error', __('Permission denied.'));
        }

        $storeId = getCurrentStore();

        /*
         * Same guard and the same reasoning as index(), which carries the full account. THIS IS
         * THE ONE HANDLER WHOSE BEHAVIOUR ACTUALLY CHANGES, and the reason to change it is
         * already written a few hundred lines above: `store_withdrawals.store_id` is NOT NULL, so
         * the `store_id IS NULL` predicate matched nothing and the query answered an EMPTY LIST --
         * "the worst possible wrong answer on this page: it is the one that makes a reviewer stop
         * looking" (unreconciledCaptures). A storeless caller now gets a refusal that names the
         * condition they can act on.
         *
         * AND A CORRECTION TO THE REVIEW THIS CAME FROM, which described the pre-guard answer as
         * `200` with that empty table. The QUERY returned nothing, but THE PAGE never reached 200:
         * `partision/header.blade.php` resolves the current store and hands it to
         * `HomeController::getThemeUrl()`, which reads `$store->slug` -- null here -- so the real
         * answer was a 500 out of the shared chrome. That chrome defect is not finance's and is
         * reported separately; it affects every merchant screen a storeless principal opens.
         * Refusing here is right under either reading, and both are strictly worse than a
         * refusal.
         */
        if (empty($storeId)) {
            return redirect()
                ->route('finance.index')
                ->with('error', __('No store is selected.'));
        }

        $withdrawals = StoreWithdrawal::with(
                'wallet'
            )
            ->where('store_id', $storeId)
            ->orderByDesc('id')
            ->paginate(25);

        return view(
            'finance.withdrawals',
            compact('withdrawals')
        );
    }


    public function approveWithdrawal($id)
    {
        // ALL of WITHDRAWAL_REVIEW_PERMISSIONS, not just the view permission.
        // See the constant for the evidence; the route-level guard in
        // routes/web.php is built from the same constant.
        if (!$this->canFinanceAll(self::WITHDRAWAL_REVIEW_PERMISSIONS)) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        $storeId = $this->financeStoreId();

        if ($storeId === null) {
            return redirect()->back()->with('error', __('No store selected.'));
        }

        /*
         * OWNER DECISION 7. Approving a withdrawal is the clearest reading of the decision's
         * *"approve a payment"*: it moves the withdrawal to `approved` and completes the
         * `withdrawal_request` ledger row, which is what makes it payable.
         *
         * `financeStoreId()` is NOT a second control against this principal: it is
         * `getCurrentStore()` with `empty()` mapped to null, so it answers 1 for an operator who
         * chose nothing and `=== null` is false. The existing
         * `->where('store_id', $storeId)` predicate is likewise no help -- it faithfully scopes to
         * the FALLBACK tenant. `back()` is this handler's own refusal shape, and a refused POST's
         * `back()` resolves to the last GET, so it cannot loop.
         */
        if ($this->operatorHasChosenNoStore()) {
            return $this->refuseUnchosenOperatorStore(
                'approveWithdrawal',
                redirect()->back()
            );
        }

        try {

            /*
             * P4-F128 -- THE TRANSACTION RETURNS WHAT THE AUDIT ROW NEEDS.
             *
             * `use (...)` captures BY VALUE, so nothing the closure computes -- the amount, the
             * wallet it belongs to, the status it moved from -- is visible after the commit. The
             * alternative, re-reading the row once the transaction has closed, would read a row
             * another request may already have moved, and would record THAT instead of what this
             * call did. Returning the facts out of the closure is the in-file precedent at
             * `$result = DB::transaction(...)` further down this controller.
             */
            $audit = DB::transaction(function () use (
                $id,
                $storeId
            ) {

                $withdrawal =
                    StoreWithdrawal::where(
                        'id',
                        $id
                    )
                    ->where(
                        'store_id',
                        $storeId
                    )
                    ->lockForUpdate()
                    ->firstOrFail();

                if (
                    $withdrawal->status !== 'pending'
                ) {
                    throw new \Exception(
                        'Withdrawal request is not pending.'
                    );
                }

                $withdrawal->status = 'approved';
                $withdrawal->reviewed_by =
                    auth()->id();
                $withdrawal->reviewed_at = now();

                $withdrawal->save();

                StoreWalletTransaction::where(
                        'store_id',
                        $storeId
                    )
                    ->where(
                        'reference_type',
                        'withdrawal'
                    )
                    ->where(
                        'reference_id',
                        $withdrawal->id
                    )
                    ->where(
                        'type',
                        'withdrawal_request'
                    )
                    ->update([
                        'status' => 'completed',
                        'updated_at' => now(),
                    ]);

                return [
                    'withdrawal_id' => (int) $withdrawal->id,
                    'wallet_id' => $withdrawal->wallet_id,
                    'amount' => (float) $withdrawal->amount,
                ];
            });

        } catch (\Exception $e) {

            return back()->with(
                'error',
                $e->getMessage()
            );
        }

        /*
         * P4-F128 -- WHO APPROVED THIS PAYOUT, AND WHEN.
         *
         * Owner decision: a finance-screen action needs authz + reason + an auditable event. The
         * authz was already here and operator-first. This is the auditable event.
         *
         * AFTER the catch, so only a transition that COMMITTED is recorded -- the same placement
         * the F128 adjustment uses, and for the same reason: an audit trail that records attempts
         * as movements lies in the direction that matters most.
         *
         * WHAT THIS HANDLER DOES AND DOES NOT DO, recorded here because the distinction is easy to
         * get backwards: approval MOVES NO MONEY. It writes no `store_wallets` column and inserts
         * no ledger row; it marks the existing `withdrawal_request` row completed, which makes the
         * amount PAYABLE. The money leaves in payWithdrawal(). A new ledger row here would be a
         * fabricated movement, not a missing one.
         *
         * NO REASON IS RECORDED, AND THAT IS AN OPEN OWNER QUESTION, not an oversight. Requiring
         * one would change merchant-visible behaviour on the payout path, and the form here is a
         * single button whose `onclick="return confirm(...)"` is pinned by two ratchets that exist
         * because that guard is SYNCHRONOUS where the shared dialog handler is not. See
         * docs/finance/P4-F128-SETTLEMENT-ENTITLEMENT-RECONCILIATION.md section 4.
         */
        \App\Models\AuditLog::record(
            'finance.withdrawal.approved',
            null,
            ['withdrawal_id' => $audit['withdrawal_id'], 'status' => 'pending'],
            [
                'withdrawal_id' => $audit['withdrawal_id'],
                'status' => 'approved',
                'wallet_id' => $audit['wallet_id'],
                'amount' => $audit['amount'],
                'moved_money' => false,
            ]
        );

        return back()->with(
            'success',
            __('Withdrawal approved.')
        );
    }


    public function rejectWithdrawal(
        Request $request,
        $id
    ) {
        // ALL of WITHDRAWAL_REVIEW_PERMISSIONS, not just the view permission.
        // See the constant for the evidence; the route-level guard in
        // routes/web.php is built from the same constant.
        if (!$this->canFinanceAll(self::WITHDRAWAL_REVIEW_PERMISSIONS)) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        $storeId = $this->financeStoreId();

        if ($storeId === null) {
            return redirect()->back()->with('error', __('No store selected.'));
        }

        /*
         * OWNER DECISION 7. A rejection RESTORES the amount to the tenant's `available_balance`
         * and releases its `withdrawal_pending_balance`, so it moves money just as surely as an
         * approval does.
         *
         * THIS IS THE ONLY ONE OF THE EIGHT PLACED BEFORE ITS VALIDATOR, and an earlier draft of
         * this comment claimed the opposite -- "for the same reason the other seven sit as early
         * as they do". MEASURED: `updateFinancialPaymentStatus` (:365 before :391), `addBalance`
         * (:953 before :984), `deductBalance` (:1090 before :1110) and `requestWithdrawal` (:1227
         * before :1264) all validate FIRST; `index`, `approveWithdrawal` and `payWithdrawal` have
         * no validator at all. The ordering here is still deliberate -- a refusal that cannot name
         * the tenant should not first argue about the shape of an admin note -- but it is a
         * difference from its siblings rather than a symmetry with them. The one observable
         * consequence: a refused caller who posts an over-500-character `admin_note` now sees the
         * store refusal instead of a validation error.
         */
        if ($this->operatorHasChosenNoStore()) {
            return $this->refuseUnchosenOperatorStore(
                'rejectWithdrawal',
                redirect()->back()
            );
        }

        /*
         * P4-F128 -- THE NOTE IS REQUIRED NOW, AND IT IS THE REASON.
         *
         * This handler RETURNS MONEY to the merchant's wallet: it draws down
         * `withdrawal_pending_balance`, raises `available_balance` and writes a
         * `withdrawal_refund` ledger row. `admin_note` was `nullable`, so a payout could be
         * refused and the money moved back with nothing at all recorded about why. The owner's
         * F128 decision -- authz + reason + auditable event -- is what this closes.
         *
         * IT IS CHEAP HERE AND ONLY HERE, which is why its two siblings are not changed in the
         * same way: the textarea already exists in the reject modal, and three tests already post
         * the field. Approve and pay have no field and no room for one; see the note on
         * approveWithdrawal.
         *
         * THE ENCODING RULE IS NOT DECORATION -- the F128 adjustment proved it by execution. The
         * note lands in an AuditLog `json`-cast column below; a malformed UTF-8 byte sequence
         * passes `string` and `max`, then makes json_encode() return false AFTER the money has
         * already moved, so the movement happens with no audit row at all.
         *
         * THE GUARD STILL RUNS FIRST, deliberately, and this is the one place the F128 precedent
         * must NOT be copied: there the validator precedes the store guard. Three security tests
         * assert `session('error') === __('No store is selected.')`, and a Laravel validation
         * failure is ALSO a 302 carrying session errors -- so validating first would leave them
         * green while measuring the wrong refusal.
         */
        $request->validate([
            'admin_note' => [
                'required',
                'string',
                'max:500',
                function ($attribute, $value, $fail) {
                    if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
                        $fail(__('The reason must be valid text.'));
                    }
                },
            ],
        ]);

        try {

            // P4-F128: the closure captures by value, so the amount and the balances it moved are
            // invisible after the commit. Returned out, as approveWithdrawal does.
            $audit = DB::transaction(function () use (
                $request,
                $id,
                $storeId
            ) {

                $withdrawal =
                    StoreWithdrawal::where(
                        'id',
                        $id
                    )
                    ->where(
                        'store_id',
                        $storeId
                    )
                    ->lockForUpdate()
                    ->firstOrFail();

                if (
                    !in_array(
                        $withdrawal->status,
                        ['pending', 'approved']
                    )
                ) {
                    throw new \Exception(
                        'This withdrawal cannot be rejected.'
                    );
                }

                $wallet = StoreWallet::where(
                        'id',
                        $withdrawal->wallet_id
                    )
                    ->where(
                        'store_id',
                        $storeId
                    )
                    ->lockForUpdate()
                    ->firstOrFail();

                $currencyCode =
                    $wallet->currency_code
                    ?? 'USD';

                $amount =
                    (float) $withdrawal->amount;

                if (
                    (float) $wallet
                        ->withdrawal_pending_balance
                    < $amount
                ) {
                    throw new \Exception(
                        'Invalid withdrawal pending balance.'
                    );
                }

                $before =
                    (float) $wallet->available_balance;

                $wallet
                    ->withdrawal_pending_balance -=
                    $amount;

                $wallet->available_balance +=
                    $amount;

                $wallet->save();

                $withdrawal->status = 'rejected';

                $withdrawal->admin_note =
                    $request->admin_note;

                $withdrawal->reviewed_by =
                    auth()->id();

                $withdrawal->reviewed_at = now();

                $withdrawal->save();

                StoreWalletTransaction::create([
                    'store_id' =>
                        $withdrawal->store_id,

                    'wallet_id' =>
                        $wallet->id,

                    'currency_code' =>
                        $currencyCode,

                    'type' =>
                        'withdrawal_refund',

                    'direction' => 'credit',

                    'amount' => $amount,

                    'balance_before' => $before,

                    'balance_after' =>
                        $wallet->available_balance,

                    'reference_type' =>
                        'withdrawal',

                    'reference_id' =>
                        $withdrawal->id,

                    'description' =>
                        'Rejected withdrawal #' .
                        $withdrawal->id .
                        ' returned to wallet',

                    'status' => 'completed',

                    'created_by' => auth()->id(),
                ]);

                StoreWalletTransaction::where(
                        'store_id',
                        $storeId
                    )
                    ->where(
                        'reference_type',
                        'withdrawal'
                    )
                    ->where(
                        'reference_id',
                        $withdrawal->id
                    )
                    ->where(
                        'type',
                        'withdrawal_request'
                    )
                    ->update([
                        'status' => 'cancelled',
                        'updated_at' => now(),
                    ]);

                return [
                    'withdrawal_id' => (int) $withdrawal->id,
                    'wallet_id' => $withdrawal->wallet_id,
                    'amount' => (float) $withdrawal->amount,
                    'available_before' => (float) $before,
                    'available_after' => (float) $wallet->available_balance,
                ];
            });

        } catch (\Exception $e) {

            return back()->with(
                'error',
                $e->getMessage()
            );
        }

        /*
         * P4-F128 -- the auditable event for a REFUSAL THAT MOVED MONEY BACK.
         *
         * After the catch, so only a committed reversal is recorded. It carries both balances, so
         * a reader can see the movement itself rather than infer it, and the now-required
         * `admin_note` as the stated reason.
         */
        \App\Models\AuditLog::record(
            'finance.withdrawal.rejected',
            null,
            [
                'withdrawal_id' => $audit['withdrawal_id'],
                'status' => 'pending',
                'available_balance' => $audit['available_before'],
            ],
            [
                'withdrawal_id' => $audit['withdrawal_id'],
                'status' => 'rejected',
                'wallet_id' => $audit['wallet_id'],
                'amount_returned' => $audit['amount'],
                'available_balance' => $audit['available_after'],
                'reason' => $request->input('admin_note'),
            ]
        );

        return back()->with(
            'success',
            __('Withdrawal rejected and balance returned.')
        );
    }


    public function payWithdrawal($id)
    {
        // ALL of WITHDRAWAL_REVIEW_PERMISSIONS, not just the view permission.
        // See the constant for the evidence; the route-level guard in
        // routes/web.php is built from the same constant.
        if (!$this->canFinanceAll(self::WITHDRAWAL_REVIEW_PERMISSIONS)) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        $storeId = $this->financeStoreId();

        if ($storeId === null) {
            return redirect()->back()->with('error', __('No store selected.'));
        }

        /*
         * OWNER DECISION 7. This is the handler that actually pays money OUT: it draws the
         * tenant's `withdrawal_pending_balance` down and writes the `withdrawal_paid` ledger row.
         * The last place an unchosen tenant should be acceptable.
         */
        if ($this->operatorHasChosenNoStore()) {
            return $this->refuseUnchosenOperatorStore(
                'payWithdrawal',
                redirect()->back()
            );
        }

        /*
         * `D-29` AGAIN, AND THIS IS THE HALF THAT MAKES THE CONTROL REAL RATHER THAN COSMETIC.
         *
         * Blocking only the merchant's REQUEST is bypassed by timing: a request made the day before
         * an expiry would pay out the day after it, and this handler is where money actually leaves
         * (`withdrawal_pending_balance` drawn down, `withdrawal_paid` written). The ruling says a
         * store with a lapsed verification *"cannot withdraw until it re-verifies"*, so the refusal
         * belongs at the moment of payment too.
         *
         * `approveWithdrawal` and `rejectWithdrawal` are deliberately NOT restricted. Neither moves
         * money out: approval is a review step, and REJECTION returns the held amount to the
         * merchant's available balance — restricting that would strand the merchant's own money
         * inside a control meant to protect it, which is the opposite of `D-29`'s purpose. So a
         * pending request on a lapsed store can always be unwound, and the restriction is
         * self-clearing the moment a current document is approved.
         *
         * `$storeId` is `financeStoreId()`, derived from the principal, and the withdrawal row is
         * loaded under that same predicate inside the transaction below.
         */
        if (KycWithdrawalRestriction::blocks((int) $storeId)) {
            return redirect()
                ->back()
                ->with('error', KycWithdrawalRestriction::refusalMessage((int) $storeId));
        }

        try {

            // P4-F128: returned out of the closure for the audit row below -- `use (...)` captures
            // by value, and re-reading after the commit would read whatever the row is by then.
            $audit = DB::transaction(function () use (
                $id,
                $storeId
            ) {

                $withdrawal =
                    StoreWithdrawal::where(
                        'id',
                        $id
                    )
                    ->where(
                        'store_id',
                        $storeId
                    )
                    ->lockForUpdate()
                    ->firstOrFail();

                if (
                    $withdrawal->status !== 'approved'
                ) {
                    throw new \Exception(
                        'Withdrawal must be approved first.'
                    );
                }

                $wallet = StoreWallet::where(
                        'id',
                        $withdrawal->wallet_id
                    )
                    ->where(
                        'store_id',
                        $storeId
                    )
                    ->lockForUpdate()
                    ->firstOrFail();

                $currencyCode =
                    $wallet->currency_code
                    ?? 'USD';

                $amount =
                    (float) $withdrawal->amount;

                if (
                    (float) $wallet
                        ->withdrawal_pending_balance
                    < $amount
                ) {
                    throw new \Exception(
                        'Invalid withdrawal pending balance.'
                    );
                }

                $wallet
                    ->withdrawal_pending_balance -=
                    $amount;

                $wallet->total_withdrawn =
                    (float) $wallet->total_withdrawn
                    + $amount;

                $wallet->save();

                $withdrawal->status = 'paid';
                $withdrawal->paid_at = now();

                $withdrawal->save();

                StoreWalletTransaction::create([
                    'store_id' =>
                        $withdrawal->store_id,

                    'wallet_id' =>
                        $wallet->id,

                    'currency_code' =>
                        $currencyCode,

                    'type' => 'withdrawal_paid',

                    'direction' => 'debit',

                    'amount' => $amount,

                    /*
                     * available balance لم يتغير هون
                     * لأنه انحجز من وقت الطلب.
                     */
                    'balance_before' =>
                        $wallet->available_balance,

                    'balance_after' =>
                        $wallet->available_balance,

                    'reference_type' =>
                        'withdrawal',

                    'reference_id' =>
                        $withdrawal->id,

                    'description' =>
                        'Withdrawal #' .
                        $withdrawal->id .
                        ' paid',

                    'status' => 'completed',

                    'created_by' => auth()->id(),
                ]);

                return [
                    'withdrawal_id' => (int) $withdrawal->id,
                    'wallet_id' => $withdrawal->wallet_id,
                    'amount' => (float) $withdrawal->amount,
                    'total_withdrawn_after' => (float) $wallet->total_withdrawn,
                    'pending_after' => (float) $wallet->withdrawal_pending_balance,
                ];
            });

        } catch (\Exception $e) {

            return back()->with(
                'error',
                $e->getMessage()
            );
        }

        /*
         * P4-F128 -- THE AUDIT ROW FOR THE HANDLER THAT ACTUALLY PAYS MONEY OUT.
         *
         * Of the three withdrawal surfaces this is the one where money leaves: it draws
         * `withdrawal_pending_balance` down and raises `total_withdrawn`. Until now it recorded
         * WHO only in the ledger row's `created_by`, and nothing at all about the action itself.
         *
         * `available_balance` is deliberately NOT in this row, because this handler does not touch
         * it -- the amount was reserved out of it when the withdrawal was REQUESTED. That is also
         * why the `withdrawal_paid` ledger row carries balance_before == balance_after, and why a
         * reconciliation that sums it a second time reports phantom drift (see leg 4 of
         * SettlementEntitlementReconciliation).
         *
         * NO REASON IS RECORDED HERE EITHER, for the same open owner question as approval.
         */
        \App\Models\AuditLog::record(
            'finance.withdrawal.paid',
            null,
            ['withdrawal_id' => $audit['withdrawal_id'], 'status' => 'approved'],
            [
                'withdrawal_id' => $audit['withdrawal_id'],
                'status' => 'paid',
                'wallet_id' => $audit['wallet_id'],
                'amount_paid_out' => $audit['amount'],
                'total_withdrawn' => $audit['total_withdrawn_after'],
                'withdrawal_pending_balance' => $audit['pending_after'],
            ]
        );

        return back()->with(
            'success',
            __('Withdrawal marked as paid.')
        );
    }
    
    ///api
    
    
    
public function walletTransactionsApi(Request $request)
{
    try {
        $adminUser = auth()->user();
        /* OWNER RULING [2026-12-06]: 403, not 401. The principal that reaches this limb passed
           `custom.auth`, so it is AUTHENTICATED -- a token whose owner is not a `User` lands
           in another guard by tokenable class and leaves `auth()->user()` null. An
           authorization answer in a 401 signed a real user out of the shipped app, which
           force-clears its session on any 401. This removes a 401 and adds none; the reasoning
           in full is in `getCustomerOrdersApi()`, and the ratchet is
           `AdminApiNeverAnswers401ToAnAuthenticatedPrincipalTest`. */
        if (!$adminUser) {
            return response()->json([
                'status' => 0,
                'message' => 'fail',
                'data' => ['message' => __('You do not have permission to perform this action.')]
            ], 403);
        }

        // /api/admin/wallet/transactions reaches this method through
        // `custom.auth` only -- api.php applies no permission middleware -- so
        // before this check any authenticated token holder could read any
        // store's wallet ledger that they owned. The ownership test below
        // bounded WHICH store; nothing bounded WHETHER the caller may read
        // wallet data at all.
        if (!$this->canFinance('View Finance Dashboard')) {
            return $this->financeApiDenied(
                'Permission denied. You do not have permission to view wallet transactions.'
            );
        }

        $storeId = $request->query('store_id');

        \Validator::make(['store_id' => $storeId], [
            'store_id' => 'required|integer|exists:stores,id'
        ])->validate();

        $store = \App\Models\Store::where('id', $storeId)
            ->where('created_by', $adminUser->id)
            ->first();

        if (!$store && $adminUser->type !== 'super admin') {
            return response()->json([
                'status' => 0,
                'message' => 'fail',
                'data' => ['message' => 'You do not have permission to access this store.']
            ], 403);
        }

        $wallet = \App\Models\StoreWallet::where('store_id', $storeId)->first();

        if (!$wallet) {
            $wallet = \App\Models\StoreWallet::create([
                'store_id' => $storeId,
                'currency_code' => 'USD',
                'available_balance' => 0,
                'pending_balance' => 0,
                'withdrawal_pending_balance' => 0,
                'total_income' => 0,
                'total_withdrawn' => 0,
            ]);
        }

        $currencyCode = $wallet->currency_code ?? 'USD';

        $currencyRate = \App\Models\CurrencyRate::where('store_id', $storeId)
            ->where('currency_code', $currencyCode)
            ->where('is_active', 1)
            ->first();

        $currencySymbol = $currencyRate ? $currencyRate->symbol : ($currencyCode === 'USD' ? '$' : $currencyCode);

        $query = \App\Models\StoreWalletTransaction::where('store_id', $storeId);

        if ($request->filled('search_field') && $request->filled('search_value')) {
            $field = $request->search_field;
            $value = $request->search_value;

            switch ($field) {
                case 'id':
                    $query->where('id', $value);
                    break;

                case 'type':
                    $query->where('type', $value);
                    break;

                case 'description':
                    $query->where('description', 'LIKE', "%{$value}%");
                    break;

                case 'status':
                    $query->where('status', $value);
                    break;
            }
        }

        if ($request->filled('from_date')) {
            $validator = \Validator::make(['from_date' => $request->from_date], [
                'from_date' => 'required|date|date_format:Y-m-d'
            ]);
            
            if (!$validator->fails()) {
                $query->whereDate('created_at', '>=', $request->from_date);
            }
        }

        if ($request->filled('to_date')) {
            $validator = \Validator::make(['to_date' => $request->to_date], [
                'to_date' => 'required|date|date_format:Y-m-d'
            ]);
            
            if (!$validator->fails()) {
                $query->whereDate('created_at', '<=', $request->to_date);
            }
        }

        if ($request->filled('type')) {
            $query->where('type', $request->type);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $transactions = $query
            ->orderByDesc('id')
            ->paginate($request->per_page ?? 25);

        return response()->json([
            'status' => 1,
            'message' => 'Wallet data retrieved successfully',
            'data' => [
                'store_id' => (int) $storeId,
                'available_balance' => number_format((float) $wallet->available_balance, 2),
                'currency_code' => $currencyCode,          // ✅ كود العملة الحالي
                'currency_symbol' => $currencySymbol,      // ✅ رمز العملة الديناميكي والصحيح
                'filters_applied' => [
                    'from_date' => $request->from_date ?? null,
                    'to_date' => $request->to_date ?? null,
                    'type' => $request->type ?? null,
                    'search_field' => $request->search_field ?? null,
                    'search_value' => $request->search_value ?? null,
                ],
                'transactions' => $transactions->map(function ($transaction) {
                    return [
                        'id' => $transaction->id,
                        'type' => $transaction->type,
                        'direction' => $transaction->direction,
                                                'currency_code' => $transaction->currency_code,
                        'amount' => number_format((float) $transaction->amount, 2),
                        'balance_before' => number_format((float) $transaction->balance_before, 2),
                        'balance_after' => number_format((float) $transaction->balance_after, 2),
                        'description' => $transaction->description,
                        'status' => $transaction->status,
                        'created_at' => $transaction->created_at->toDateTimeString(),
                    ];
                }),
                'pagination' => [
                    'total' => $transactions->total(),
                    'per_page' => $transactions->perPage(),
                    'current_page' => $transactions->currentPage(),
                    'last_page' => $transactions->lastPage(),
                    'has_more' => $transactions->hasMorePages(),
                ],
            ]
        ], 200);

    } catch (\Illuminate\Validation\ValidationException $e) {
        return response()->json([
            'status' => 0,
            'message' => 'fail',
            'data' => [
                'message' => 'Validation failed.',
                'errors' => $e->errors()
            ]
        ], 422);

    } catch (\Exception $e) {
        \Log::error('API Wallet Transactions Error: ' . $e->getMessage() . ' | File: ' . $e->getFile() . ' | Line: ' . $e->getLine());

        return response()->json([
            'status' => 0,
            'message' => 'fail',
            'data' => [
                'message' => 'Failed to retrieve wallet data: ' . $e->getMessage()
            ]
        ], 500);
    }
}    
    
    public function addBalanceApi(Request $request)
{
    try {
        $adminUser = auth()->user();
        /* OWNER RULING [2026-12-06]: 403, not 401. The principal that reaches this limb passed
           `custom.auth`, so it is AUTHENTICATED -- a token whose owner is not a `User` lands
           in another guard by tokenable class and leaves `auth()->user()` null. An
           authorization answer in a 401 signed a real user out of the shipped app, which
           force-clears its session on any 401. This removes a 401 and adds none; the reasoning
           in full is in `getCustomerOrdersApi()`, and the ratchet is
           `AdminApiNeverAnswers401ToAnAuthenticatedPrincipalTest`. */
        if (!$adminUser) {
            return response()->json([
                'status' => 0,
                'message' => 'fail',
                'data' => ['message' => __('You do not have permission to perform this action.')]
            ], 403);
        }

        if (!$this->canFinance('Add Finance Balance')) {
            return response()->json([
                'status' => 0,
                'message' => 'fail',
                'data' => ['message' => 'Permission denied. You do not have permission to add balance.']
            ], 403);
        }

        $storeId = $request->query('store_id');

        \Validator::make(['store_id' => $storeId], [
            'store_id' => 'required|integer|exists:stores,id'
        ])->validate();

        $store = \App\Models\Store::where('id', $storeId)
            ->where('created_by', $adminUser->id)
            ->first();

        if (!$store && $adminUser->type !== 'super admin') {
            return response()->json([
                'status' => 0,
                'message' => 'fail',
                'data' => ['message' => 'You do not have permission to access this store.']
            ], 403);
        }

        \Validator::make($request->all(), [
            'amount' => 'required|numeric|min:0.01',
            'description' => 'required|string|max:255',
        ])->validate();


        /*
         * F270. THE API TWIN CARRIES THE SAME DEFECT, and leaving it would be half a fix: the
         * shipped Flutter admin posts here (`wallet_repository.dart:28-43`), and its submit
         * button has no in-flight guard either.
         *
         * THE CLAIM IS TAKEN AFTER THE OWNERSHIP CHECK, DELIBERATELY. `$storeId` arrives as
         * `$request->query('store_id')` — caller-supplied — and the block above is what ties it
         * to this caller. Claiming before that check would let any authenticated caller name
         * ANOTHER store's id and evict or block its claim, which is this codebase's standing
         * rule: a predicate built from caller input is not a control until it has been checked.
         *
         * THE REFUSAL IS A 409 IN THE API'S OWN ENVELOPE. The Flutter client's error parser
         * prefers `data.message` (`network.dart:242-246`), so the refusal text reaches the
         * merchant's toast through the existing `onFailure` branch with no app change; 409 falls
         * into that parser's `default` arm, so it neither logs the merchant out (401) nor arms
         * the rate-limit backoff (429).
         */
        $walletClaim = $this->walletChangeFingerprint(
            'credit',
            $storeId,
            (int) $adminUser->id,
            $request->amount,
            $request->description
        );

        if (! Cache::add($walletClaim, self::WALLET_CHANGE_WRITING, now()->addSeconds(self::WALLET_CHANGE_CLAIM_SECONDS))) {
            Log::warning('Manual wallet change refused as a duplicate submission', [
                'direction' => 'credit',
                'store_id' => $storeId,
                'user_id' => $adminUser->id,
            ]);

            return response()->json([
                'status' => 0,
                'message' => __('A wallet change with the same amount and description was recorded a moment ago. This submission was ignored, so the balance has not been changed twice.'),
                'data' => ['message' => __('A wallet change with the same amount and description was recorded a moment ago. This submission was ignored, so the balance has not been changed twice.')]
            ], 409);
        }

        $result = DB::transaction(function () use ($request, $storeId, $adminUser) {
            
            $wallet = \App\Models\StoreWallet::where('store_id', $storeId)
                ->lockForUpdate()
                ->first();

            if (!$wallet) {
                $currencyCode = \App\Models\Setting::where('store_id', $storeId)
                    ->where('name', 'defult_currancy')
                    ->value('value') ?? 'USD';

                $wallet = \App\Models\StoreWallet::create([
                    'store_id' => $storeId,
                    'currency_code' => $currencyCode,
                    'available_balance' => 0,
                    'pending_balance' => 0,
                    'withdrawal_pending_balance' => 0,
                    'total_income' => 0,
                    'total_withdrawn' => 0,
                ]);
            }

            $currencyCode = $wallet->currency_code ?? 'USD';
            $before = (float) $wallet->available_balance;
            $amount = (float) $request->amount;
            $after = $before + $amount;

            $wallet->available_balance = $after;
            $wallet->total_income = (float) $wallet->total_income + $amount;
            $wallet->save();

            $transaction = \App\Models\StoreWalletTransaction::create([
                'store_id' => $storeId,
                'wallet_id' => $wallet->id,
                'currency_code' => $currencyCode,
                'type' => 'manual_deposit',
                'direction' => 'credit',
                'amount' => $amount,
                'balance_before' => $before,
                'balance_after' => $after,
                'reference_type' => 'manual',
                'reference_id' => null,
                'description' => $request->description,
                'status' => 'completed',
                'created_by' => $adminUser->id,
            ]);

            return [
                'wallet' => $wallet,
                'transaction' => $transaction,
            ];
        });

        return response()->json([
            'status' => 1,
            'message' => 'Balance added successfully',
            'data' => [
                'store_id' => (int) $storeId,
                'wallet' => [
                    'id' => $result['wallet']->id,
                    'available_balance' => number_format((float) $result['wallet']->available_balance, 2),
                    'total_income' => number_format((float) $result['wallet']->total_income, 2),
                    'currency_code' => $result['wallet']->currency_code ?? 'USD',
                ],
                'transaction' => [
                    'id' => $result['transaction']->id,
                    'type' => $result['transaction']->type,
                    'direction' => $result['transaction']->direction,
                    'amount' => number_format((float) $result['transaction']->amount, 2),
                    'balance_before' => number_format((float) $result['transaction']->balance_before, 2),
                    'balance_after' => number_format((float) $result['transaction']->balance_after, 2),
                    'description' => $result['transaction']->description,
                    'status' => $result['transaction']->status,
                    'created_at' => $result['transaction']->created_at->toDateTimeString(),
                ],
            ]
        ], 200);

    } catch (\Illuminate\Validation\ValidationException $e) {
        return response()->json([
            'status' => 0,
            'message' => 'fail',
            'data' => [
                'message' => 'Validation failed.',
                'errors' => $e->errors()
            ]
        ], 422);

    } catch (\Exception $e) {

        /*
         * F270. The transaction rolled back, so nothing was written and the claim must not hold.
         * Released ONLY here — never on a path that wrote something, which is what stops a retry
         * after a successful write from changing the balance twice.
         *
         * `isset` BECAUSE THIS CATCH IS WIDER THAN THE CLAIM. It also catches a throw from the
         * store lookup ABOVE the claim — `QueryException` extends `Exception` — and at that point
         * `$walletClaim` does not exist yet. Forgetting an undefined variable would turn a
         * database error into a second, misleading one.
         */
        if (isset($walletClaim)) {
            Cache::forget($walletClaim);
        }

        \Log::error('API Add Balance Error: ' . $e->getMessage() . ' | File: ' . $e->getFile() . ' | Line: ' . $e->getLine());

        return response()->json([
            'status' => 0,
            'message' => 'fail',
            'data' => [
                'message' => 'Failed to add balance: ' . $e->getMessage()
            ]
        ], 500);
    }
}
public function deductBalanceApi(Request $request)
{
    try {
        $adminUser = auth()->user();
        /* OWNER RULING [2026-12-06]: 403, not 401. The principal that reaches this limb passed
           `custom.auth`, so it is AUTHENTICATED -- a token whose owner is not a `User` lands
           in another guard by tokenable class and leaves `auth()->user()` null. An
           authorization answer in a 401 signed a real user out of the shipped app, which
           force-clears its session on any 401. This removes a 401 and adds none; the reasoning
           in full is in `getCustomerOrdersApi()`, and the ratchet is
           `AdminApiNeverAnswers401ToAnAuthenticatedPrincipalTest`. */
        if (!$adminUser) {
            return response()->json([
                'status' => 0,
                'message' => 'fail',
                'data' => ['message' => __('You do not have permission to perform this action.')]
            ], 403);
        }

        // THE EMPTY GAP. addBalanceApi checks 'Add Finance Balance' at the
        // equivalent point; these three blank lines are where the matching
        // check for the DEDUCT endpoint should always have been. Deducting is
        // the more dangerous of the two -- it removes merchant funds -- and it
        // was the one left unguarded.
        if (!$this->canFinance('Deduct Finance Balance')) {
            return $this->financeApiDenied(
                'Permission denied. You do not have permission to deduct balance.'
            );
        }

        $storeId = $request->query('store_id');

        \Validator::make(['store_id' => $storeId], [
            'store_id' => 'required|integer|exists:stores,id'
        ])->validate();

        $store = \App\Models\Store::where('id', $storeId)
            ->where('created_by', $adminUser->id)
            ->first();

        if (!$store && $adminUser->type !== 'super admin') {
            return response()->json([
                'status' => 0,
                'message' => 'fail',
                'data' => ['message' => 'You do not have permission to access this store.']
            ], 403);
        }

        $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'description' => 'required|string|max:255',
        ]);


        /*
         * F270. THE API TWIN CARRIES THE SAME DEFECT, and leaving it would be half a fix: the
         * shipped Flutter admin posts here (`wallet_repository.dart:28-43`), and its submit
         * button has no in-flight guard either.
         *
         * THE CLAIM IS TAKEN AFTER THE OWNERSHIP CHECK, DELIBERATELY. `$storeId` arrives as
         * `$request->query('store_id')` — caller-supplied — and the block above is what ties it
         * to this caller. Claiming before that check would let any authenticated caller name
         * ANOTHER store's id and evict or block its claim, which is this codebase's standing
         * rule: a predicate built from caller input is not a control until it has been checked.
         *
         * THE REFUSAL IS A 409 IN THE API'S OWN ENVELOPE. The Flutter client's error parser
         * prefers `data.message` (`network.dart:242-246`), so the refusal text reaches the
         * merchant's toast through the existing `onFailure` branch with no app change; 409 falls
         * into that parser's `default` arm, so it neither logs the merchant out (401) nor arms
         * the rate-limit backoff (429).
         */
        $walletClaim = $this->walletChangeFingerprint(
            'debit',
            $storeId,
            (int) $adminUser->id,
            $request->amount,
            $request->description
        );

        if (! Cache::add($walletClaim, self::WALLET_CHANGE_WRITING, now()->addSeconds(self::WALLET_CHANGE_CLAIM_SECONDS))) {
            Log::warning('Manual wallet change refused as a duplicate submission', [
                'direction' => 'debit',
                'store_id' => $storeId,
                'user_id' => $adminUser->id,
            ]);

            return response()->json([
                'status' => 0,
                'message' => __('A wallet change with the same amount and description was recorded a moment ago. This submission was ignored, so the balance has not been changed twice.'),
                'data' => ['message' => __('A wallet change with the same amount and description was recorded a moment ago. This submission was ignored, so the balance has not been changed twice.')]
            ], 409);
        }

        $result = DB::transaction(function () use ($request, $storeId, $adminUser) {
            
            $wallet = \App\Models\StoreWallet::where('store_id', $storeId)
                ->lockForUpdate()
                ->first();

            if (!$wallet) {
                throw new \Exception(__('Wallet not found for this store.'));
            }

            $currencyCode = $wallet->currency_code ?? 'USD';
            $before = (float) $wallet->available_balance;
            $amount = (float) $request->amount;

            if ($amount > $before) {
                throw new \Exception(__('Insufficient wallet balance.'));
            }

            $after = $before - $amount;

            $wallet->available_balance = $after;
            $wallet->total_withdrawn = (float) $wallet->total_withdrawn + $amount;
            $wallet->save();

            $transaction = \App\Models\StoreWalletTransaction::create([
                'store_id' => $storeId,
                'wallet_id' => $wallet->id,
                'currency_code' => $currencyCode,
                'type' => 'manual_withdrawal',
                'direction' => 'debit',
                'amount' => $amount,
                'balance_before' => $before,
                'balance_after' => $after,
                'reference_type' => 'manual',
                'reference_id' => null,
                'description' => $request->description,
                'status' => 'completed',
                'created_by' => $adminUser->id,
            ]);

            return [
                'wallet' => $wallet,
                'transaction' => $transaction,
            ];
        });

        return response()->json([
            'status' => 1,
            'message' => 'Balance deducted successfully',
            'data' => [
                'store_id' => (int) $storeId,
                'wallet' => [
                    'id' => $result['wallet']->id,
                    'available_balance' => number_format((float) $result['wallet']->available_balance, 2),
                    'total_withdrawn' => number_format((float) $result['wallet']->total_withdrawn, 2),
                    'currency_code' => $result['wallet']->currency_code ?? 'USD',
                ],
                'transaction' => [
                    'id' => $result['transaction']->id,
                    'type' => $result['transaction']->type,
                    'direction' => $result['transaction']->direction,
                    'amount' => number_format((float) $result['transaction']->amount, 2),
                    'balance_before' => number_format((float) $result['transaction']->balance_before, 2),
                    'balance_after' => number_format((float) $result['transaction']->balance_after, 2),
                    'description' => $result['transaction']->description,
                    'status' => $result['transaction']->status,
                    'created_at' => $result['transaction']->created_at->toDateTimeString(),
                ],
            ]
        ], 200);

    } catch (\Illuminate\Validation\ValidationException $e) {
        return response()->json([
            'status' => 0,
            'message' => 'fail',
            'data' => [
                'message' => 'Validation failed.',
                'errors' => $e->errors()
            ]
        ], 422);

    } catch (\Exception $e) {

        /*
         * F270. The transaction rolled back, so nothing was written and the claim must not hold.
         * Released ONLY here — never on a path that wrote something, which is what stops a retry
         * after a successful write from changing the balance twice.
         *
         * `isset` BECAUSE THIS CATCH IS WIDER THAN THE CLAIM. It also catches a throw from the
         * store lookup ABOVE the claim — `QueryException` extends `Exception` — and at that point
         * `$walletClaim` does not exist yet. Forgetting an undefined variable would turn a
         * database error into a second, misleading one.
         */
        if (isset($walletClaim)) {
            Cache::forget($walletClaim);
        }

        \Log::error('API Deduct Balance Error: ' . $e->getMessage() . ' | File: ' . $e->getFile() . ' | Line: ' . $e->getLine());

        return response()->json([
            'status' => 0,
            'message' => 'fail',
            'data' => [
                'message' => 'Failed to deduct balance: ' . $e->getMessage()
            ]
        ], 500);
    }
}}