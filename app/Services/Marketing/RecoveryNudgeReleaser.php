<?php

namespace App\Services\Marketing;

use App\Models\Customer;
use App\Models\MarketingNudgeSend;
use App\Models\MarketingRecoveryCandidate;
use App\Models\Store;
use App\Support\Marketing\AutomationPolicy;
use App\Support\Marketing\Channel;
use App\Support\Marketing\RecoveryCandidates;
use App\Support\Marketing\RecoveryNudgeTransport;
use App\Support\Marketing\RecoveryRelease;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * `MKT-007` — THE SENDER. ONE STORE'S QUEUE, ONE PASS, AND EVERY GATE IN ORDER.
 * =================================================================================================
 *
 * «استرجاع السلات والمدفوعات غير المكتملة، بدون تكرار» -- recover abandoned baskets and incomplete
 * payments, without duplication. Detection, queueing and the eligibility rule were all built;
 * `RecoveryRelease`'s docblock stated the gap in words: *"no sender exists; this is a statement, not
 * an instruction"*. This is the sender, and it is a SEPARATE class from the decision on purpose --
 * `RecoveryReleaseEligibilityTest::test_nothing_in_this_pipeline_sends` enumerates the imports
 * `RecoveryRelease` may have, so the decision cannot acquire a transport, and that property is
 * worth keeping rather than relaxing.
 *
 * -------------------------------------------------------------------------------------------------
 * THE ORDER OF THE GATES, WHICH IS NOT ARBITRARY
 * -------------------------------------------------------------------------------------------------
 *
 * PER STORE, ONCE: is anything enabled; are we inside the merchant's quiet window; is the day's cap
 * already spent. All three are facts about the store, so asking them per candidate would be the
 * same answer computed hundreds of times -- and the cap would be wrong, because it must be read
 * once and then counted DOWN as this pass sends.
 *
 * PER CANDIDATE: the address, then the verdict, then the cadence, then the reservation, then the
 * send. `NudgeGate`'s docblock argues the cadence-before-reservation ordering and it holds here for
 * the same reason: a throttled nudge must not consume the idempotency key, or the basket becomes
 * permanently unrepeatable once the quiet period ends.
 *
 * AND THE RESERVATION IS BEFORE THE SEND, with a release on failure. The claim's job is to stop a
 * SECOND send, and a claim written after a successful send leaves the race open for as long as the
 * mail takes.
 *
 * -------------------------------------------------------------------------------------------------
 * THE TEMPLATE NAME IS THE MANUAL PATH'S, AND THAT IS THE WHOLE OF "WITHOUT DUPLICATION"
 * -------------------------------------------------------------------------------------------------
 *
 * `CartController`'s one-click nudge reserves `('email', 'Abandon Cart', $email, 'cart', $cart->id)`.
 * This sweep reserves the SAME five values for the same basket, so the idempotency key is the same
 * key -- which means a merchant who already clicked the button on a basket cannot have the
 * automation mail the shopper again, and the automation cannot be followed by a manual duplicate
 * either. Choosing a distinct template name here would have been the easier thing to write and
 * would have produced exactly the double message the requirement forbids.
 *
 * -------------------------------------------------------------------------------------------------
 * CONSENT IS NOT THIS CLASS'S DECISION AND IS NOT RE-ASKED HERE
 * -------------------------------------------------------------------------------------------------
 *
 * `RecoveryRelease::verdictFor()` reads `ConsentLedger::stateOf()` and demands an explicit, current
 * grant for that exact address in that store; a withdrawal, a suppression and silence all refuse.
 * This class calls that method and sends only on `VERDICT_ELIGIBLE`. A second consent check here
 * would be a second place the answer is computed and therefore the place the two disagree.
 *
 * -------------------------------------------------------------------------------------------------
 * EVERY QUERY STATES ITS STORE
 * -------------------------------------------------------------------------------------------------
 *
 * This runs from the console, where no tenant resolves and `null_tenant => 'open'` means a global
 * scope adds NO predicate -- so a missing predicate here would read every tenant's rows rather than
 * failing. `MarketingRecoveryCandidate` is not in `scoped_models` at all. The store comes from the
 * caller, which gets it from the candidate's or the setting's own row, never from request input.
 */
final class RecoveryNudgeReleaser
{
    /** Why a pass sent nothing for a store. Reported, not swallowed: see {@see self::release()}. */
    public const PASS_DISABLED = 'automation_off';

    public const PASS_QUIET_HOURS = 'quiet_hours';

    public const PASS_DAILY_CAP = 'daily_cap_reached';

    public const PASS_RAN = 'ran';

    /** A per-candidate hold this class adds to the verdicts `RecoveryRelease` already names. */
    public const HELD_THROTTLED = 'throttled';

    public const HELD_TRANSPORT_FAILED = 'transport_failed';

    public const HELD_NO_ADDRESS = 'no_contact_address';

    /**
     * HOW MANY ROWS ONE PASS WILL EVEN LOOK AT.
     *
     * The cap bounds what is SENT; this bounds the work. Without it a store with fifty thousand
     * held rows, all permanently ineligible, would be walked in full on every five-minute tick for
     * ever. Ten times the largest allowed cap is comfortably more than any pass can send.
     */
    private const SCAN_LIMIT = 500;

    public function __construct(
        private readonly RecoveryRelease $release,
        private readonly NudgeGate $gate,
        private readonly NudgeThrottle $throttle,
        private readonly NudgeLedger $ledger,
        private readonly RecoveryNudgeTransport $transport,
    ) {}

    /**
     * Run one pass for one store.
     *
     * @return array{outcome: string, sent: int, held: int, reasons: array<string, int>}
     */
    public function release(int $storeId, ?CarbonImmutable $now = null): array
    {
        $now = $now ?? CarbonImmutable::now();
        $result = ['outcome' => self::PASS_DISABLED, 'sent' => 0, 'held' => 0, 'reasons' => []];

        if ($storeId <= 0) {
            return $result;
        }

        $policy = AutomationPolicy::forStore($storeId);

        if (! $policy->releasesAnything()) {
            return $result;
        }

        if (! $policy->sendableAt($now)) {
            $result['outcome'] = self::PASS_QUIET_HOURS;

            return $result;
        }

        $budget = $policy->dailyCap - $this->sentToday($storeId, $now);

        if ($budget <= 0) {
            $result['outcome'] = self::PASS_DAILY_CAP;

            return $result;
        }

        $result['outcome'] = self::PASS_RAN;
        $storeName = (string) (Store::where('id', $storeId)->value('name') ?? '');
        $cadence = $this->release->effectiveCadenceSecondsFor($policy);

        $candidates = MarketingRecoveryCandidate::forStore($storeId)
            ->where('send_state', MarketingRecoveryCandidate::STATE_HELD)
            ->orderBy('detected_at')
            ->limit(self::SCAN_LIMIT)
            ->get();

        foreach ($candidates as $candidate) {
            if ($budget <= 0) {
                break;
            }

            $verdict = $this->handle($candidate, $policy, $storeId, $storeName, $cadence, $now);

            if ($verdict === RecoveryRelease::VERDICT_ELIGIBLE) {
                $result['sent']++;
                $budget--;

                continue;
            }

            $result['held']++;
            $result['reasons'][$verdict] = ($result['reasons'][$verdict] ?? 0) + 1;
        }

        return $result;
    }

    /**
     * ONE CANDIDATE. Returns `VERDICT_ELIGIBLE` when a message really went, otherwise the hold.
     *
     * THE HOLD REASON IS WRITTEN TO THE ROW on every refusing branch, because the merchant's screen
     * reads it and "held" with no reason is the thing that makes a merchant think the feature is
     * broken. `RecoveryRelease::isPermanent()` tells that screen which of them can never lift.
     */
    private function handle(
        MarketingRecoveryCandidate $candidate,
        AutomationPolicy $policy,
        int $storeId,
        string $storeName,
        int $cadenceSeconds,
        CarbonImmutable $now
    ): string {
        $address = $this->addressFor($storeId, $candidate->customer_id === null ? null : (int) $candidate->customer_id);

        if ($address === null) {
            $this->hold($candidate, self::HELD_NO_ADDRESS);

            return self::HELD_NO_ADDRESS;
        }

        $verdict = $this->release->verdictFor($candidate, $address, Channel::Email, $policy);

        if ($verdict !== RecoveryRelease::VERDICT_ELIGIBLE) {
            $this->hold($candidate, $verdict);

            return $verdict;
        }

        /*
         * THE CADENCE, BEFORE THE RESERVATION. One comparison, in `NudgeThrottle`, against the
         * interval `RecoveryRelease::effectiveCadenceSecondsFor()` resolved -- the LONGER of this
         * store's rule and any platform floor. See `NudgeThrottle::checkAgainst()` for why this is
         * not a second copy of the comparison.
         */
        $contactHash = $this->ledger->hashContact('email', $address);
        $cadence = $this->throttle->checkAgainst($cadenceSeconds, $storeId, 'email', $contactHash, $now);

        if (! $cadence->allowed()) {
            $this->hold($candidate, self::HELD_THROTTLED);

            return self::HELD_THROTTLED;
        }

        $template = self::templateFor((string) $candidate->kind);

        $reservation = $this->gate->reserve(
            $storeId,
            'email',
            $template,
            $address,
            (string) $candidate->subject_type,
            (int) $candidate->subject_id
        );

        if (! $reservation->allowed()) {
            /*
             * ALREADY DONE, BY THE MERCHANT'S OWN CLICK OR BY AN EARLIER PASS. Recorded as a hold
             * with the gate's own reason so the screen can say which, and NOT as a failure: the
             * shopper has had their message, which is the outcome the requirement wanted.
             */
            $this->hold($candidate, $reservation->reason());

            return $reservation->reason();
        }

        $sent = false;

        try {
            $sent = $this->transport->send(
                $storeId,
                $address,
                $candidate->customer_id === null ? null : (int) $candidate->customer_id,
                $storeName,
                (string) $candidate->kind,
                (string) $candidate->subject_type,
                (int) $candidate->subject_id
            );
        } catch (Throwable $e) {
            /*
             * A TRANSPORT THAT THROWS DESPITE ITS CONTRACT MUST NOT ABANDON THE CLAIM. The shipped
             * one returns false, but a future binding or a mail driver that raises would otherwise
             * leave the reservation standing for ever and make this basket permanently
             * unrepeatable -- strictly worse than the duplicate the claim prevents.
             */
            $sent = false;

            try {
                Log::warning('A recovery nudge transport raised instead of reporting failure', [
                    'store_id' => $storeId,
                    'exception' => get_class($e),
                ]);
            } catch (Throwable) {
                // best effort
            }
        }

        if (! $sent) {
            $this->gate->release($reservation);
            $this->hold($candidate, self::HELD_TRANSPORT_FAILED);

            return self::HELD_TRANSPORT_FAILED;
        }

        $candidate->send_state = MarketingRecoveryCandidate::STATE_RELEASED;
        $candidate->held_reason = null;
        $candidate->save();

        return RecoveryRelease::VERDICT_ELIGIBLE;
    }

    /**
     * The template name the ledger keys on, which is the MANUAL path's name for the same action.
     *
     * See the class docblock: sharing it is what makes "without duplication" true across the two
     * ways a nudge can be triggered.
     */
    public static function templateFor(string $kind): string
    {
        return $kind === RecoveryCandidates::KIND_PAYMENT ? 'Incomplete Payment' : 'Abandon Cart';
    }

    /**
     * HOW MANY AUTOMATED RECOVERY MESSAGES THIS STORE HAS SENT TODAY.
     *
     * Counted from the nudge ledger -- the record of what was actually sent -- rather than from a
     * counter of its own, so there is no second number to drift. Only `sent` outcomes count: a
     * refusal costs a shopper nothing, and counting refusals would let a store with many
     * unconsented contacts exhaust its own budget without a message arriving.
     *
     * THE TEMPLATE PREDICATE IS WHY THE MERCHANT'S OWN CLICKS DO NOT CONSUME THE AUTOMATED BUDGET
     * -- except that it cannot distinguish them, because the automation deliberately shares the
     * template name. That is the right trade: the cap then bounds TOTAL recovery mail per store per
     * day, manual clicks included, which is the number a shopper experiences. It is stated here
     * because a reader would otherwise expect the other behaviour.
     */
    private function sentToday(int $storeId, CarbonImmutable $now): int
    {
        $templates = [];

        foreach (array_keys(RecoveryCandidates::KINDS) as $kind) {
            $templates[] = self::templateFor($kind);
        }

        return (int) MarketingNudgeSend::query()
            ->where('store_id', $storeId)
            ->where('outcome', MarketingNudgeSend::OUTCOME_SENT)
            ->whereIn('template', array_values(array_unique($templates)))
            ->where('sent_at', '>=', $now->startOfDay()->toDateTimeString())
            ->count();
    }

    /**
     * THE SHOPPER'S E-MAIL, FROM THE CUSTOMER ROW, WITH THE STORE STATED.
     *
     * `disableCache()` for the reason `CustomerSegment::customers()` records: the caching package
     * keys on the query, and a sweep that runs every five minutes must not serve an address from a
     * cache entry warmed before the shopper changed it.
     *
     * A CANDIDATE WITH NO CUSTOMER IS NOT AN ERROR. A guest basket has no account and so no
     * recorded consent either; it is held for want of an address, which is the honest reason.
     */
    private function addressFor(int $storeId, ?int $customerId): ?string
    {
        if ($customerId === null || $customerId <= 0) {
            return null;
        }

        $email = Customer::disableCache()
            ->where('customers.store_id', $storeId)
            ->where('customers.id', $customerId)
            ->value('email');

        $email = trim((string) $email);

        return $email === '' ? null : $email;
    }

    private function hold(MarketingRecoveryCandidate $candidate, string $reason): void
    {
        if ($candidate->held_reason === $reason) {
            return;
        }

        $candidate->send_state = MarketingRecoveryCandidate::STATE_HELD;
        $candidate->held_reason = substr($reason, 0, 64);
        $candidate->save();
    }
}
