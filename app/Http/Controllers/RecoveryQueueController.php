<?php

namespace App\Http\Controllers;

use App\Models\MarketingRecoveryCandidate;
use App\Models\Setting;
use App\Policies\UserPolicy;
use App\Services\Marketing\MarketingSendGate;
use App\Services\Marketing\NudgeThrottle;
use App\Support\Marketing\AutomationPolicy;
use App\Support\Marketing\RecoveryCandidates;
use App\Support\Marketing\RecoveryRelease;
use Illuminate\Http\Request;

/**
 * MKT-007 — THE RECOVERY QUEUE, AND THE AGES THE MERCHANT SETS.
 *
 * TWO THINGS ON ONE SCREEN, and they belong together: the queue is meaningless without the age that
 * produced it, and an age with no visible queue is a setting nobody can tell is working. A merchant
 * who sets "24 hours" and sees nothing needs to know whether that means "no abandoned baskets" or
 * "the sweep has never run".
 *
 * **THE SCREEN SAYS THAT NOTHING IS SENT, IN WORDS.** Automatic promotional sending is off by owner
 * decision until consent enforcement is approved and active, and every queued row carries the reason
 * it was held. A screen that listed recoverable baskets without saying so would read as "these have
 * been chased", which is the opposite of the truth.
 *
 * AUTHORIZATION IS `Abandon Cart`, REUSED AND SEEDED -- the same name the existing one-click
 * recovery requires (`CartController::abandon_carts_emailsend`), because this is the same activity
 * seen as a list. No new permission name is introduced: a name absent from `Utility::addNewData()`
 * cannot exist as a row and evaluates FALSE for everybody including the tenant owner, and that exact
 * lockout has happened in this repository. The ordering is operator, then the tenant owner, then the
 * permission -- `permissions_as_gates => false`, so `isAbleTo()` is the only working test.
 *
 * NO `store_id` IS A PARAMETER. `OperatorStoreSelection::reportStoreId()`, so an operator who has
 * selected no store is refused rather than reading store 1's queue (GAP-223(b)).
 *
 * THIS CONTROLLER DOES NOT SEND AND HAS NO ACTION THAT COULD. The recovery ACTION stays
 * `CartController`'s existing per-cart click, which already reserves through `NudgeLedger`; adding a
 * second sender here would be a second engine and would route around the gate.
 */
class RecoveryQueueController extends Controller
{
    private const PERMISSION = 'Abandon Cart';

    private function permits(): bool
    {
        $user = auth('web')->user();

        if ($user === null) {
            return false;
        }

        if (UserPolicy::isOperator($user)) {
            return true;
        }

        if ((int) $user->creatorId() === (int) $user->id) {
            return true;
        }

        return (bool) $user->isAbleTo(self::PERMISSION);
    }

    /** @return int|\Illuminate\Http\RedirectResponse */
    private function resolveStore()
    {
        if (! $this->permits()) {
            return redirect()->route('dashboard')->with('error', __('Permission denied.'));
        }

        $storeId = \App\Support\Tenancy\OperatorStoreSelection::reportStoreId();

        if ($storeId <= 0) {
            return redirect()->route('dashboard')->with('error', __('No store is selected.'));
        }

        return $storeId;
    }

    public function index(Request $request, MarketingSendGate $gate, NudgeThrottle $throttle, RecoveryRelease $release)
    {
        $resolved = $this->resolveStore();

        if (! is_int($resolved)) {
            return $resolved;
        }

        $automation = AutomationPolicy::forStore($resolved);

        return view('recovery_queue.index', [
            'candidates' => MarketingRecoveryCandidate::forStore($resolved)
                ->orderByDesc('detected_at')
                ->paginate(50),
            'ages' => self::rawAgesFor($resolved),
            'kinds' => RecoveryCandidates::KINDS,
            /*
             * THE TWO GATES, SHOWN AS THEY ARE. The screen states whether sending is possible at
             * all, rather than leaving a merchant to infer it from an empty queue -- and it reads the
             * same two objects the sweep reads, so the screen and the sweep cannot disagree.
             */
            'consentEnforced' => $gate->mode() === MarketingSendGate::MODE_ENFORCE,
            'cadenceConfigured' => $throttle->minIntervalSeconds() !== null,
            /*
             * `MKT-007` RELEASE — THE MERCHANT'S OWN AUTOMATION RULES, AND THE PLATFORM FLOOR THEY
             * SIT UNDER. Both, because either alone misleads: a merchant who set a 24-hour cadence
             * on a platform whose floor is 7 days is obeying 7 days, and a screen showing only
             * their own number would be telling them something untrue about their own shop.
             */
            'automation' => $automation,
            'effectiveCadenceHours' => (int) ceil($release->effectiveCadenceSecondsFor($automation) / 3600),
            'platformCadenceHours' => $throttle->minIntervalSeconds() === null
                ? null
                : (int) ceil($throttle->minIntervalSeconds() / 3600),
            'automationMaxHours' => AutomationPolicy::MAX_MIN_INTERVAL_HOURS,
            'automationMaxCap' => AutomationPolicy::MAX_DAILY_CAP,
            /*
             * `D1` / `GAP-226` -- THE APPROVED ACTIVATION POINT, AND WHAT IT PERMANENTLY EXCLUDES.
             *
             * The owner's ruling releases only candidates detected AFTER an approved activation
             * point and forbids retrospective bulk sending. Both facts belong on this screen,
             * because a merchant reading a queue of two hundred baskets has no other way to learn
             * that a hundred and eighty of them can never be followed up automatically whatever is
             * configured later -- and would reasonably assume the opposite.
             *
             * THE COUNT IS MEASURED, NOT INFERRED FROM THE PAGE. `$candidates` is paginated at 50,
             * so counting the pre-activation rows in the view would answer "of the fifty shown",
             * which is a different and smaller number. `permanentlyIneligibleCount()` asks the
             * table, with the store stated -- this model is absent from `config/tenancy.php`'s
             * `scoped_models`, so no global scope would supply the predicate.
             *
             * AND IT IS ZERO WHEN NOTHING IS APPROVED, which is the honest answer rather than a
             * degenerate one: with no activation point every row is held for want of an approval,
             * which is reversible, and calling that "permanent" would tell a merchant their queue
             * is dead when it is merely unapproved.
             */
            /*
             * `MKT-007` RELEASE — THE POINT THAT ACTUALLY BINDS THIS STORE, which is the LATER of
             * the platform's approved point and the moment this merchant switched automation on.
             * Showing the platform value alone would understate what is excluded for a store that
             * enabled the feature yesterday, and that understatement is the one a merchant would
             * act on.
             *
             * WITH AUTOMATION OFF THERE IS NO BINDING POINT, AND THE PLATFORM'S IS SHOWN INSTEAD
             * RATHER THAN NOTHING. Two different facts share one sentence here and both are worth
             * printing: "this store will never chase what is already waiting" (the stamp) and
             * "nothing on this platform is chased from before this date" (the config). A store that
             * has not opted in has no stamp, so with a platform date approved the honest line is
             * still that date -- and the count below has to be computed the same way or the screen
             * would name a date and then count against a different one.
             */
            'activationPoint' => $automation->activationFloorFor(RecoveryRelease::activationPoint())
                ?? RecoveryRelease::activationPoint(),
            'permanentlyIneligible' => RecoveryRelease::permanentlyIneligibleCount(
                $resolved,
                $automation->activationFloorFor(RecoveryRelease::activationPoint()) === null ? null : $automation
            ),
        ]);
    }

    /**
     * The stored ages exactly as the merchant typed them.
     *
     * RAW AND NOT `configuredFor()`, for the reason `MetricThreshold::rawFor()` records: the checker
     * refuses a value out of range, and a form showing the checker's filtered view would present an
     * empty field while the row still held the merchant's typo.
     *
     * @return array<string, string>
     */
    public static function rawAgesFor(int $storeId): array
    {
        $rows = Setting::where('store_id', $storeId)
            ->whereIn('name', array_column(RecoveryCandidates::KINDS, 'setting'))
            ->pluck('value', 'name')
            ->all();

        $ages = [];

        foreach (RecoveryCandidates::KINDS as $kind => $spec) {
            $ages[$kind] = (string) ($rows[$spec['setting']] ?? '');
        }

        return $ages;
    }

    /**
     * Set the ages. NOTHING ELSE IS WRITABLE from the web on this feature.
     *
     * A BLANK FIELD SWITCHES A KIND OFF and is stored as an empty string rather than as 0 -- the
     * same distinction `MetricThreshold` makes, and for the same reason: 0 and blank are different
     * instructions, and an `empty()` anywhere in the chain collapses them silently. Here 0 is not a
     * meaningful age either way (an age of zero hours means every basket ever), so the validator
     * requires at least 1 and blank is the only "off".
     */
    public function storeAges(Request $request)
    {
        $resolved = $this->resolveStore();

        if (! is_int($resolved)) {
            return $resolved;
        }

        $user = auth('web')->user();

        $rules = [];

        foreach (array_keys(RecoveryCandidates::KINDS) as $kind) {
            // 8760 hours is a year. Above that is a typo, and the sweep would scan it.
            $rules[$kind] = 'nullable|integer|min:1|max:8760';
        }

        $validator = \Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return redirect()->route('recovery-queue.index')
                ->with('error', $validator->getMessageBag()->first());
        }

        foreach (RecoveryCandidates::KINDS as $kind => $spec) {
            $value = $request->input($kind);
            $value = ($value === null) ? '' : trim((string) $value);

            Setting::putForStore($spec['setting'], $value, $resolved, (int) $user->id);
        }

        $configured = RecoveryCandidates::configuredFor($resolved);

        return redirect()->route('recovery-queue.index')->with(
            'success',
            $configured === []
                ? __('Recovery detection is off: no age is set.')
                : __('Recovery ages updated.')
        );
    }

    /**
     * `MKT-007` RELEASE — SET WHETHER, HOW OFTEN AND WHEN THIS STORE FOLLOWS UP AUTOMATICALLY.
     *
     * THE SAME DOOR AS EVERY OTHER ACTION HERE: `resolveStore()` first, so the permission and the
     * store are settled before a single input is read, and the store is never taken from the
     * request. {@see AutomationPolicy::saveFor()} is the only write path and it is what stamps the
     * activation point on the first enable.
     *
     * A VALIDATION FAILURE SAVES NOTHING AT ALL, rather than saving the fields that passed. Half of
     * an automation policy is not a policy: a cadence accepted while a daily cap was rejected would
     * leave the store sending on the new cadence under the old cap, which is a rule nobody chose.
     *
     * QUIET HOURS ARE REQUIRED TOGETHER OR NOT AT ALL, and equal bounds are refused. One bound is
     * not a window; equal bounds read far more like a half-finished form than like "never send
     * again", and {@see AutomationPolicy::sendableAt()} treats them as no window for that reason --
     * so accepting them here would store a value the sweep deliberately ignores, which is the
     * shape of every silent-no-op complaint in this product.
     */
    public function storeAutomation(Request $request)
    {
        $resolved = $this->resolveStore();

        if (! is_int($resolved)) {
            return $resolved;
        }

        $user = auth('web')->user();

        $validator = \Validator::make($request->all(), [
            'min_interval_hours' => 'required|integer|min:1|max:' . AutomationPolicy::MAX_MIN_INTERVAL_HOURS,
            'daily_cap' => 'required|integer|min:1|max:' . AutomationPolicy::MAX_DAILY_CAP,
            'quiet_from' => 'nullable|integer|min:0|max:23',
            'quiet_until' => 'nullable|integer|min:0|max:23',
        ]);

        $validator->after(function ($validator) use ($request): void {
            $from = $request->input('quiet_from');
            $until = $request->input('quiet_until');
            $given = static fn ($v) => $v !== null && trim((string) $v) !== '';

            if ($given($from) !== $given($until)) {
                $validator->errors()->add('quiet_from',
                    __('Set both ends of the quiet hours, or leave both blank.'));

                return;
            }

            if ($given($from) && (int) $from === (int) $until) {
                $validator->errors()->add('quiet_from',
                    __('The quiet hours must start and end at different times.'));
            }
        });

        if ($validator->fails()) {
            return redirect()->route('recovery-queue.index')
                ->with('error', $validator->getMessageBag()->first());
        }

        $enabled = [];

        foreach (array_keys(RecoveryCandidates::KINDS) as $kind) {
            $enabled[$kind] = $request->boolean('release_' . $kind);
        }

        $quietFrom = $request->input('quiet_from');
        $quietUntil = $request->input('quiet_until');

        $policy = AutomationPolicy::saveFor(
            $resolved,
            (int) $user->id,
            $enabled,
            (int) $request->input('min_interval_hours'),
            ($quietFrom === null || trim((string) $quietFrom) === '') ? null : (int) $quietFrom,
            ($quietUntil === null || trim((string) $quietUntil) === '') ? null : (int) $quietUntil,
            (int) $request->input('daily_cap'),
        );

        return redirect()->route('recovery-queue.index')->with(
            'success',
            $policy->releasesAnything()
                ? __('Automatic follow-up is on. Only items first seen from now on will be followed up.')
                : __('Automatic follow-up is off. Nothing will be sent.')
        );
    }
}
