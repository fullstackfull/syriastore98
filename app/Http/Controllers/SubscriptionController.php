<?php

namespace App\Http\Controllers;

use App\Models\Plan;
use App\Models\User;
use App\Support\Saas\PlanEntitlements;
use App\Support\Saas\SubscriptionCancellations;
use App\Support\Saas\SubscriptionInvoices;
use App\Support\Saas\SubscriptionLifecycle;
use Illuminate\Http\Request;

/**
 * SAAS-001 / SAAS-002 — THE MERCHANT'S OWN BILLING SCREEN, WHICH THIS PRODUCT DID NOT HAVE.
 * =================================================================================================
 *
 * WHAT A MERCHANT COULD SEE ABOUT THEIR OWN SUBSCRIPTION BEFORE THIS SCREEN, MEASURED.
 *
 *   - `plan.index` — the plan CATALOGUE. It lists what they could buy. `PlanController::index()`
 *     shows a merchant `Plan::where('is_disable', 1)->get()` and the operator everything.
 *   - `plan.order.show` — one bank-transfer payment's modal, behind `PlatformOperatorOnly`.
 *   - the dashboard's plan card — a name and a date.
 *
 * There was no surface that answered the four questions a subscriber actually asks: *what am I on,
 * until when, what am I using of it, and what have I paid?* Upgrades and downgrades work
 * (`User::assignPlan()`), renewal works, the 14-day grace period works, and none of it was legible
 * to the person paying for it. `SAAS-001`'s invoicing limb and `SAAS-002`'s whole journey were both
 * recorded as outstanding for exactly that reason.
 *
 * -------------------------------------------------------------------------------------------------
 * THE AUTHORIZATION IS OPERATOR-FIRST, ON AN EXISTING PERMISSION NAME.
 * -------------------------------------------------------------------------------------------------
 *
 * CLAUDE.md §1: Laratrust runs with `permissions_as_gates => false`, so `@can()` and `$user->can()`
 * are ALWAYS false here, and there is **no super-admin bypass** — `isAbleTo()` alone REFUSES the
 * platform operator, because operator status is a string comparison on `users.type`. So the check
 * tests the operator first and then `isAbleTo()`.
 *
 * `Manage Plan` AND NOT A NEW NAME. A permission no row exists for can be held by no role, so
 * gating on an invented name would be a permanent 403 for every merchant. `Manage Plan` is seeded
 * into the merchant `admin` role by `Utility::addNewData()`'s `$companyNewPermission`, and it is
 * already what `PlanController::index()` requires — the same door this screen links to.
 *
 * -------------------------------------------------------------------------------------------------
 * THE SUBJECT IS THE TENANT ROOT, AND THE OPERATOR IS READ-ONLY HERE.
 * -------------------------------------------------------------------------------------------------
 *
 * A subscription belongs to the account that pays for it, so every figure is resolved through
 * `User::creatorId()`: a staff member holding `Manage Plan` sees their merchant's subscription, not
 * a blank one of their own.
 *
 * **AND AN OPERATOR MUST NOT WRITE THROUGH THIS SCREEN.** CLAUDE.md records that
 * `getCurrentStore()` answers a hard-coded `1` for a `super admin` with no `current_store`, and
 * **store 1 is a real merchant's shop** — so a platform operator reaching `cancel()` here would
 * cancel whichever account `creatorId()` happened to resolve, which for an operator is their own
 * row and not a merchant's. Both write doors therefore refuse an operator outright with a stated
 * reason: the operator's view of a merchant's subscription is Store 360, and cancelling on a
 * merchant's behalf is a different act that needs its own audited door.
 *
 * -------------------------------------------------------------------------------------------------
 * NOTHING ON THIS SCREEN COMPUTES A SUBSCRIPTION FACT OF ITS OWN.
 * -------------------------------------------------------------------------------------------------
 *
 * The state comes from `SubscriptionLifecycle::stateFor()`, the quotas from `PlanEntitlements`, the
 * paid period on each invoice from `PaidPeriod`, the grace length from
 * `SubscriptionLifecycle::graceDays()`. `GAP-353` records six surfaces each doing their own expiry
 * arithmetic and disagreeing — three of them cutting a merchant off on the day they paid for — so a
 * seventh spelling on a billing screen is the one thing this file must not contain.
 */
class SubscriptionController extends Controller
{
    /** The permission a merchant or their staff needs. An EXISTING seeded name; see the docblock. */
    private const PERMISSION = 'Manage Plan';

    /**
     * The merchant's subscription, usage, invoices and cancellation state.
     */
    public function index()
    {
        [$refusal, $actor] = $this->gate();

        if ($refusal !== null) {
            return $refusal;
        }

        $owner = $this->tenantRoot($actor);
        $plan = Plan::find($owner->plan_id);

        $entitlements = PlanEntitlements::forOwner($owner);
        $state = SubscriptionLifecycle::stateFor($owner, $plan);
        $expiry = SubscriptionLifecycle::readableExpiryDate($owner->plan_expire_date);

        /*
         * `SAAS-001`. THE TRIAL'S OWN END DATE, WHICH IS A DIFFERENT FACT FROM THE PLAN PERIOD'S.
         *
         * `PlanController::planTrial()` writes `users.trial_expire_date` from the plan's
         * `trial_days`; `User::assignPlan()` then writes `plan_expire_date` from the plan's
         * `duration`. The two are therefore different facts and can be a year apart, and this
         * screen was printing the period's date under the Trial badge -- the one date that does NOT
         * govern. The per-duration measurement is NOT restated here: it is in
         * `Tests\Feature\Saas\MerchantTrialEndDateIsTheTrialsTest`, whose fixture asserts the two
         * dates differ before it asserts anything about the screen, so the figures stay in the one
         * place something checks them.
         *
         * IT GOVERNS BECAUSE FOUR SITES ENFORCE IT, not because the column is named after it:
         * `SetLocate::handle()` runs on the whole `web` group and calls `assignPlan(1)` once the
         * trial date has passed, as do both registration paths and
         * `AuthenticatedSessionController::store()`. So the account really is moved to the free
         * plan the day after this date, whatever the plan period says.
         *
         * READ THROUGH THE AUTHORITY AND NOT PARSED HERE. `SubscriptionLifecycle` is the only place
         * that turns a stored value into a date and counts days against it -- this class's own
         * docblock records that a second implementation of the day count had the merchant's phone
         * and browser disagreeing by one, so a second date parse here would be the same shape.
         */
        $trialExpiry = SubscriptionLifecycle::readableExpiryDate($owner->trial_expire_date);

        /*
         * THE FREE PLAN'S OWN FIGURES, so that "what happens when this ends" is a measurement and
         * not prose. `AuthenticatedSessionController::store()` assigns plan 1 to a lapsed account,
         * so plan 1 IS the answer — and when there is no plan 1 row the screen says it cannot tell
         * rather than inventing an allowance.
         */
        $fallbackPlan = Plan::find(1);

        return view('subscription.index', [
            'owner' => $owner,
            'plan' => $plan,
            'entitlements' => $entitlements,
            'quotaRows' => $entitlements->rows(),
            'features' => $entitlements->moduleNames(),
            'state' => $state,
            'expiry' => $expiry,
            'trialExpiry' => $trialExpiry,
            'graceDays' => SubscriptionLifecycle::graceDays(),
            'daysRemaining' => $this->daysRemaining($expiry),
            'trialDaysRemaining' => $this->daysRemaining($trialExpiry),
            'cancellation' => SubscriptionCancellations::current($owner->getKey()),
            'cancellationHistory' => SubscriptionCancellations::historyFor($owner->getKey()),
            'effectiveAt' => SubscriptionCancellations::effectiveAt($owner),
            'invoices' => SubscriptionInvoices::forMerchant($owner->getKey()),
            'fallbackPlan' => $fallbackPlan,
            'fallbackEntitlements' => $fallbackPlan === null ? null : $this->limitsOf($fallbackPlan),
            'isOperator' => $this->isOperator($actor),
        ]);
    }

    /**
     * One invoice, printable.
     *
     * THE NUMBER IS CALLER-SUPPLIED AND IS NOT A TENANT PREDICATE. `SubscriptionInvoices::find()`
     * takes the owner id as well and predicates on it, so guessing `SS-2026-000001` answers null
     * rather than another merchant's document. CLAUDE.md records four separate defects from a
     * predicate built out of caller-supplied input, and `plan_invoices` has no global scope to fall
     * back on.
     *
     * AN OPERATOR READING A MERCHANT'S INVOICE IS NOT SERVED HERE EITHER, for the same reason the
     * write doors refuse one: `creatorId()` resolves an operator to their own row, so the answer
     * would be an empty set that LOOKS like "no such invoice". The refusal says which it is.
     */
    public function invoice(string $number)
    {
        [$refusal, $actor] = $this->gate();

        if ($refusal !== null) {
            return $refusal;
        }

        if ($this->isOperator($actor)) {
            return redirect()->route('subscription.index')->with(
                'error',
                __('A merchant invoice is read from that merchant\'s own account. Open the store in Store 360.')
            );
        }

        $owner = $this->tenantRoot($actor);

        $invoice = SubscriptionInvoices::find($number, $owner->getKey());

        if ($invoice === null) {
            return redirect()->route('subscription.index')->with('error', __('That invoice was not found in your account.'));
        }

        return view('subscription.invoice', [
            'invoice' => $invoice,
            'owner' => $owner,
        ]);
    }

    /**
     * Record that this account will not renew. END OF TERM, never immediate.
     */
    public function cancel(Request $request)
    {
        [$refusal, $actor] = $this->gate();

        if ($refusal !== null) {
            return $refusal;
        }

        if ($this->isOperator($actor)) {
            return redirect()->route('subscription.index')->with(
                'error',
                __('A platform operator cannot cancel a subscription from this screen. It belongs to the merchant\'s own account.')
            );
        }

        $owner = $this->tenantRoot($actor);

        if (! SubscriptionCancellations::isCancelled($owner->getKey())) {
            SubscriptionCancellations::cancel($owner, $actor, (string) $request->input('reason'));
        }

        $effective = SubscriptionCancellations::effectiveAt($owner);

        return redirect()->route('subscription.index')->with(
            'success',
            $effective === null
                ? __('Your subscription is marked not to renew. Your plan has no end date, so nothing changes until you choose a different plan.')
                : __('Your subscription is marked not to renew. It stays active until :date and nothing is deleted.', ['date' => $effective])
        );
    }

    /**
     * Withdraw a cancellation.
     */
    public function resume()
    {
        [$refusal, $actor] = $this->gate();

        if ($refusal !== null) {
            return $refusal;
        }

        if ($this->isOperator($actor)) {
            return redirect()->route('subscription.index')->with(
                'error',
                __('A platform operator cannot cancel a subscription from this screen. It belongs to the merchant\'s own account.')
            );
        }

        $owner = $this->tenantRoot($actor);

        $withdrawn = SubscriptionCancellations::resume($owner, $actor);

        /*
         * THE TWO OUTCOMES ARE DIFFERENT FACTS AND GET DIFFERENT WORDS. CLAUDE.md: a refusal and a
         * "nothing to do" are the same redirect and the opposite fact, so the flash is the
         * discriminator.
         */
        return redirect()->route('subscription.index')->with(
            $withdrawn ? 'success' : 'error',
            $withdrawn
                ? __('Your subscription will renew as usual.')
                : __('There was no cancellation to withdraw.')
        );
    }

    // ---------------------------------------------------------------------------------- internals

    /**
     * The operator-first authorization check.
     *
     * @return array{0: \Illuminate\Http\RedirectResponse|null, 1: User|null}
     */
    private function gate(): array
    {
        $actor = auth()->user();

        /*
         * `instanceof User` FIRST. `GAP-307`: `'type'` is in `Customer::$fillable`, so a `Customer`
         * row carrying the word `super admin` on the default guard satisfies a class-blind operator
         * test — measured on `PlanController::planDisable`, which admitted one and disabled a plan.
         */
        if (! $actor instanceof User) {
            return [redirect()->route('login')->with('error', __('Permission denied.')), null];
        }

        if (! $this->isOperator($actor) && ! $actor->isAbleTo(self::PERMISSION)) {
            return [redirect()->back()->with('error', __('Permission denied.')), null];
        }

        return [null, $actor];
    }

    private function isOperator(?User $user): bool
    {
        return $user instanceof User
            && strtolower(trim((string) $user->type)) === 'super admin';
    }

    /**
     * The account whose subscription this is.
     *
     * `creatorId()` is `$this->id` for a type-`admin` or `super admin` row and `created_by`
     * otherwise. An unreadable root resolves to the actor rather than to null, so the screen shows
     * the actor's own (empty) subscription instead of failing — a billing page must render.
     */
    private function tenantRoot(User $actor): User
    {
        $rootId = $actor->creatorId();

        if ((int) $rootId === (int) $actor->getKey()) {
            return $actor;
        }

        return User::find($rootId) ?? $actor;
    }

    /**
     * Whole days from today to the expiry, or null when there is no expiry.
     *
     * INCLUSIVE OF THE EXPIRY DATE ITSELF, which is the half `GAP-353` got wrong at three auth
     * sites: `diff(...)->format('%r%a') <= 0` was true ON the expiry date, so a merchant was cut
     * off on a day they had paid for. A merchant whose plan expires today has **1** day left here,
     * and `SubscriptionLifecycle` agrees — it is the authority and this only counts.
     */
    private function daysRemaining(mixed $expiry): ?int
    {
        /*
         * DELEGATED 2026-12-06, and the counter moved rather than being copied. The shipped admin
         * app's plan screen was counting the same thing EXCLUSIVELY -- 0 on the expiry date where
         * this screen said 1 -- so the merchant's phone and the merchant's browser disagreed by a
         * day about how long they had left. A second implementation on an API handler is the same
         * `GAP-353` shape as the six expiry spellings this class was built to replace, so the
         * arithmetic now lives in the authority and both callers ask it.
         */
        return SubscriptionLifecycle::daysRemaining($expiry);
    }

    /**
     * A plan's four limits, for the "what changes when this ends" comparison.
     *
     * Read through `PlanEntitlements` so the sentinel reading (`-1` unlimited, `0` a real zero) is
     * the one every quota door uses, rather than a fifth reading on a screen.
     *
     * @return array<string, float|null>
     */
    private function limitsOf(Plan $plan): array
    {
        $probe = new User();
        $probe->plan_id = $plan->id;

        $entitlements = PlanEntitlements::forOwner($probe);

        $limits = [];

        foreach (PlanEntitlements::QUOTAS as $quota) {
            $limits[$quota] = $entitlements->limit($quota);
        }

        return $limits;
    }
}
