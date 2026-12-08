<?php

namespace App\Support\Saas;

/**
 * ONE VOCABULARY FOR `SubscriptionLifecycle`'s STATES, SO TWO SCREENS CANNOT DISAGREE.
 * =================================================================================================
 *
 * `SubscriptionLifecycle::stateFor()` answers with a machine constant. Two surfaces now have to
 * put that constant into words -- the merchant's own `subscription/index.blade.php` and the
 * operator's Store 360 (`ADM-002`) -- and a support conversation in which the merchant reads
 * *"Ended -- in the grace period"* while the operator looking at the same row reads *"Expired"* is
 * a product defect even though both sentences are derived from the same constant. The mapping
 * therefore lives here and in no view.
 *
 * WHY THE WORDS ARE THE SAME ON BOTH SIDES rather than a merchant set and an operator set: the
 * operator's job on this screen is to answer the merchant's question, and the cheapest way to get
 * that wrong is to hold two glossaries. Where the operator needs MORE than the state -- which
 * store cannot sell, and why -- that is a separate fact (`SubscriptionLifecycle::restrictsNewSelling()`
 * and `::whyNotRestricted()`), not a different word for the same state.
 *
 * `tone()` returns a Store Syria Design System status tone and never a colour, and no sentence here
 * carries colour as its only signal: every call site prints the label as text.
 */
final class SubscriptionStateText
{
    /**
     * Every state this class has words for. A state missing from here falls to the `default`
     * branches below, which is why `SubscriptionStateTextCoverageTest` compares this list against
     * `SubscriptionLifecycle`'s own constants in both directions -- a new state added to the
     * lifecycle without a word here would otherwise render as "Not available" on both screens.
     *
     * @return list<string>
     */
    public static function states(): array
    {
        return [
            SubscriptionLifecycle::ACTIVE,
            SubscriptionLifecycle::NO_EXPIRY,
            SubscriptionLifecycle::TRIALLING,
            SubscriptionLifecycle::IN_GRACE,
            SubscriptionLifecycle::PAST_GRACE,
            SubscriptionLifecycle::NO_PLAN,
            SubscriptionLifecycle::EXPIRED_GRACE_UNDEFINED,
            SubscriptionLifecycle::EXPIRY_UNREADABLE,
            SubscriptionLifecycle::NOT_A_MERCHANT,
        ];
    }

    /** The state in words, translated. */
    public static function label(string $state): string
    {
        return match ($state) {
            SubscriptionLifecycle::ACTIVE => __('Active'),
            SubscriptionLifecycle::NO_EXPIRY => __('Active, with no end date'),
            SubscriptionLifecycle::TRIALLING => __('Trial'),
            SubscriptionLifecycle::IN_GRACE => __('Ended — in the grace period'),
            SubscriptionLifecycle::PAST_GRACE => __('Ended — new selling is stopped'),
            SubscriptionLifecycle::NO_PLAN => __('No subscription'),
            SubscriptionLifecycle::EXPIRED_GRACE_UNDEFINED => __('Ended'),
            SubscriptionLifecycle::EXPIRY_UNREADABLE => __('We cannot read this subscription\'s end date'),
            SubscriptionLifecycle::NOT_A_MERCHANT => __('Not a merchant account'),
            default => __('Not available'),
        };
    }

    /** The design-system status tone for the state. */
    public static function tone(string $state): string
    {
        return match ($state) {
            SubscriptionLifecycle::ACTIVE, SubscriptionLifecycle::NO_EXPIRY => 'success',
            SubscriptionLifecycle::TRIALLING => 'info',
            SubscriptionLifecycle::IN_GRACE => 'warning',
            SubscriptionLifecycle::PAST_GRACE => 'danger',
            default => 'neutral',
        };
    }

    /**
     * THE SELLING CONSEQUENCE, IN THE OPERATOR'S WORDS.
     *
     * `SAAS-004`'s ruling (2026-12-06) stops NEW selling once the grace period has passed:
     * `LapsedSubscriptionMerchantSellingGuard` refuses the merchant's own order, POS and admin-app
     * order doors, and the shopper-side guard refuses a storefront checkout. That refusal is a
     * flash message the merchant sees and the operator never does, so a support call about it
     * arrives as *"my store will not take orders"* with nothing on any operator screen to confirm
     * it. This sentence is that confirmation.
     *
     * `$restricted` is null when there is no merchant row to ask about, which is a different fact
     * from "not restricted" and says so.
     */
    public static function sellingSentence(?bool $restricted, ?string $whyNot): string
    {
        if ($restricted === null) {
            return __('No merchant account is recorded for this store, so there is no subscription to check.');
        }

        if ($restricted) {
            return __('New selling is stopped. This store cannot take new orders and the merchant cannot create one from the dashboard, the admin app or the point of sale. Existing orders, tracking and support are untouched.');
        }

        return match ($whyNot) {
            SubscriptionLifecycle::REASON_IN_GRACE => __('Selling continues. The subscription has ended and the grace period is still running.'),
            SubscriptionLifecycle::REASON_GRACE_UNDEFINED => __('Selling continues. The subscription has ended, but no grace period is configured on this platform, so nothing stops selling.'),
            SubscriptionLifecycle::REASON_EXPIRY_UNREADABLE => __('Selling continues. The end date on this account cannot be read, and an unreadable date is never treated as an expiry.'),
            default => __('Selling continues normally.'),
        };
    }
}
