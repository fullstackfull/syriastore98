<?php

namespace Tests\Feature\Saas;

use App\Http\Controllers\PlanRequestController;
use App\Models\Plan;
use App\Models\PlanRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `SAAS-001` / DECISION `H1` — THE SECOND TABLE THAT CARRIES A BILLING PERIOD.
 * =================================================================================================
 *
 * WHAT WAS ALREADY TRUE, AND WHY THIS FILE IS NOT A SECOND COPY OF IT. Decision `H1`
 * (owner, 2026-11-25, option a) made `Unlimited`, `Month` and `Year` the contract on
 * `plans.duration`, enforced on all three request-side writers in `PlanController`, and
 * `PlanDurationValidationTest` drives those 23 cases over HTTP. `H1`'s own entry in
 * `OWNER-DECISION-PACKAGE.md` then records, in its last row, the half it did NOT close:
 *
 *   > **Still open and not touched:** `plan_requests.duration` is a different table with no
 *   > validation anywhere, `PlanRequestController` copies a plan's duration into it and then
 *   > builds a dynamic property name from it.
 *
 * So `plans.duration` has a server-side rule and `plan_requests.duration` has none. This file is
 * that second table.
 *
 * WHAT THE UNVALIDATED COPY ACTUALLY COSTS, measured rather than asserted. `H1` deliberately
 * preserves historical rows — a plan stored as `Yearly` before the rule keeps that word — so
 * `PlanRequest::create(['duration' => $plan->duration])` can still write an unapproved billing
 * period today. Three consequences were each read from the code rather than assumed:
 *
 *   1. `PlanRequestDataTable` prints the column, falling through its `Month`/`Year` arms to the
 *      raw stored word, so the operator's queue displays a period the platform cannot bill.
 *   2. `acceptRequest()` builds `$plan->{$plan_request->duration . '_price'}` — a dynamic property
 *      from the stored word. For `Yearly` that is `Yearly_price`, which is not an attribute, so
 *      Eloquent answers `null`. **The variable is then never used**, which is why this is a latent
 *      trap rather than a live money defect: the figure it would have produced reaches nothing.
 *   3. `assignPlan()` takes ONE argument and reads `$plan->duration` itself, so the second
 *      argument `acceptRequest()` passes it is DISCARDED. Measured, and it is the reason the
 *      unapproved word cannot currently move an expiry date. `test_premise_assign_plan_ignores_the
 *      _duration_argument` pins that, because it is the fact that keeps this requirement a
 *      data-integrity rule rather than a billing defect — and the day somebody gives
 *      `assignPlan()` a second parameter, that case reddens first.
 *
 * THE RULE THIS FILE REQUIRES MIRRORS `H1`'s CHOSEN READING, NOT THE LITERAL ONE. `H1` was
 * implemented so that a plan may carry its own stored legacy word back through an update — the
 * value is read from the stored column, never from the request, so no request can introduce a
 * billing period. The same shape applies here: a plan request records the period the plan itself
 * holds, and the rule's job is to make that invariant ENFORCED rather than conventional, so that a
 * future writer taking the duration from request input is refused instead of being noticed. A
 * merchant is NOT blocked from requesting a legacy plan, because blocking them would be a
 * commercial decision about a plan the operator still offers, and `H1` chose the permissive
 * reading of exactly that trade-off.
 *
 * AND A THIRD `GAP-354` SITE. `SAAS-001` records `GAP-354` closing two doors that dereferenced a
 * plan that may not exist — `StoreController::store()` answered HTTP 500 and
 * `ProductController::store()` showed the merchant a database column name. `userRequest()` is the
 * same shape and was missed: it tests `if (!empty($planID))` — the decrypted **id** — and then
 * reads `$plan->duration` off a `Plan::find()` that may have returned null. `APP_KEY` is in git
 * history and unrotated (CLAUDE.md §1), so an encrypted id in a URL is forgeable and the id need
 * not have come from a link.
 */
final class PlanRequestDurationRuleTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    /** A spelling that is not one of the three, and is the one `H1`'s own measurement used. */
    private const UNAPPROVED = 'Yearly';

    protected function setUp(): void
    {
        parent::setUp();

        // Several handlers memoise the platform admin for an hour; a fixture written after that
        // read is invisible to them. CLAUDE.md §1.
        Cache::forget('admin_details');
    }

    /** @return array<int, string> */
    private function approvedDurations(): array
    {
        return array_keys(Plan::$arrDuration);
    }

    private function makePlan(array $attributes = []): Plan
    {
        return Plan::create(array_merge([
            'name' => 'SAAS-001 plan ' . $this->uniqueFixtureRef(),
            'price' => 1200,
            'duration' => 'Month',
            'max_stores' => 1,
            'max_products' => 10,
            'max_users' => 2,
            'storage_limit' => 100,
            'themes' => 'stylique',
            'trial' => 0,
            'trial_days' => 0,
        ], $attributes));
    }

    /**
     * The column as the DATABASE holds it, for every request of this user.
     *
     * A raw read: `PlanRequest` is read back through Eloquent by the controller and most models
     * here are `Cachable`. `plan_requests` has no `store_id` column at all, so no global scope
     * narrows this — measured in `App\Support\Operator\StoreThreeSixty`'s docblock.
     *
     * @return array<int, string|null>
     */
    private function storedDurations(int $userId): array
    {
        return DB::table('plan_requests')->where('user_id', $userId)->pluck('duration')->all();
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Premises — each of these makes the cases below mean what they say
     * ---------------------------------------------------------------------------------------------
     */

    public function test_premise_the_approved_set_is_the_models_own_three_words(): void
    {
        $this->assertSame(
            ['Unlimited', 'Month', 'Year'],
            $this->approvedDurations(),
            'H1 approved exactly these three words. If this property changes, every case in this '
            . 'file and in PlanDurationValidationTest is measuring a different vocabulary.'
        );
    }

    /**
     * THE DURATION ARGUMENT IS STILL DISCARDED — RE-POINTED FROM AN ARITY COUNT TO A MEASUREMENT.
     *
     * WHAT THIS CASE USED TO ASSERT, KEPT VERBATIM. It read
     * `$this->assertSame(1, $method->getNumberOfParameters(), ...)` and carried this message:
     *
     *   > *"assignPlan() has grown a second parameter. PlanRequestController::acceptRequest()
     *   > passes `$plan_request->duration` as a second argument, which is DISCARDED today -- that
     *   > is why an unapproved duration in plan_requests cannot move an expiry date. If the method
     *   > now reads it, the unvalidated column has become a billing input and the rule below is
     *   > load-bearing for money rather than for data integrity."*
     *
     * Every word of that is still the hazard, and the case went RED exactly as designed when owner
     * ruling `J28` (2026-12-02) gave `assignPlan()` its optional renewal anchor. **The warning was
     * also the specification for how that parameter had to be built**: twelve live call sites
     * already pass a second argument — nine of them straight off the HTTP request — so the anchor
     * is honoured only for a real `Carbon\CarbonInterface` INSTANCE
     * (`App\Support\Saas\RenewalAnchor::explicitAnchor()`), which a string column and a query
     * parameter can never be.
     *
     * SO THE COUNT IS NO LONGER THE RIGHT KEY, AND THE PROPERTY IS ASSERTED BY DRIVING IT. The
     * question this file depends on is *"can the unvalidated `plan_requests.duration` column move
     * an expiry date?"*, and that is answered by passing the column's own value and reading the
     * column `assignPlan()` writes — not by counting parameters, which answers a question about
     * the signature's shape. This is the same correction this repository recorded when a text pin
     * on `$order->price = $getAmount;` stayed green across a change that repaired fifteen handlers:
     * measure the behaviour, not the spelling.
     *
     * `'Year'` is the value driven because it is the one that would be visible — a `Month` plan
     * whose duration argument was honoured as a period would write a year's expiry. Both the
     * approved-but-wrong word and an unapproved one are driven, because a reader of this file's
     * rule needs to know that neither can reach the billing arithmetic.
     */
    public function test_premise_assign_plan_ignores_the_duration_argument(): void
    {
        $plan = $this->makePlan(['duration' => 'Month']);

        foreach (['Year', 'Unlimited', 'Yearly', 'Lifetime', ''] as $duration) {
            $merchant = $this->makeMerchant(['plan_id' => null, 'plan_expire_date' => null])->fresh();

            $merchant->assignPlan($plan->id, $duration);

            $this->assertSame(
                \Carbon\Carbon::now()->addMonths(1)->isoFormat('YYYY-MM-DD'),
                \App\Models\User::withoutGlobalScopes()->find($merchant->id)->plan_expire_date,
                'assignPlan() READ the duration argument `' . $duration . '`. '
                . 'PlanRequestController::acceptRequest() passes `$plan_request->duration` there '
                . 'and that column is unvalidated, so if it reaches the billing arithmetic the '
                . 'rule below is load-bearing for money rather than for data integrity. The period '
                . 'must come from the PLAN, and the second parameter is the J28 renewal anchor, '
                . 'honoured only as a Carbon instance.'
            );
        }
    }

    /**
     * AND THE SECOND PARAMETER REALLY IS THERE, so the case above is not asserting against a
     * method that happens to take one argument.
     *
     * Both directions, which is what the arity count gave for free and a behavioural case does
     * not: if `assignPlan()` ever loses the anchor the case above would still pass — it would be
     * measuring a silently-dropped extra argument instead of a parameter that declines to read it.
     */
    public function test_premise_the_second_parameter_is_the_renewal_anchor(): void
    {
        $method = new \ReflectionMethod(\App\Models\User::class, 'assignPlan');

        $this->assertSame(
            2,
            $method->getNumberOfParameters(),
            'assignPlan() no longer takes the J28 renewal anchor as its second parameter, so the '
            . 'case above is measuring an ignored extra argument rather than a parameter that '
            . 'refuses a non-Carbon value. Re-point both.'
        );

        $this->assertSame(
            'measureFrom',
            $method->getParameters()[1]->getName(),
            'the second parameter is no longer the renewal anchor'
        );

        $this->assertTrue(
            $method->getParameters()[1]->isOptional(),
            'the anchor must stay optional: 99 call sites pass one argument'
        );
    }

    public function test_premise_the_plan_request_writer_takes_the_period_from_the_stored_column(): void
    {
        $source = $this->sourceWithoutComments('app/Http/Controllers/PlanRequestController.php');

        $this->assertStringContainsString(
            "'duration' => ",
            $source,
            'premise: PlanRequestController still writes the duration column'
        );

        $this->assertStringNotContainsString(
            "'duration' => \$request",
            $source,
            'THE PERIOD IS BEING TAKEN FROM REQUEST INPUT. H1 was implemented so that a legacy '
            . 'billing period can only come from the stored column -- "read from the stored column, '
            . 'never from the request, so no request can introduce a billing period". A request key '
            . 'here would defeat that for the second table.'
        );
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * POSITIVE CONTROL FIRST — the rule must not break the path it guards
     * ---------------------------------------------------------------------------------------------
     */

    public function test_every_approved_duration_is_still_recorded_on_a_request(): void
    {
        foreach ($this->approvedDurations() as $duration) {
            $plan = $this->makePlan(['duration' => $duration]);
            [$merchant] = $this->makeTenant();

            $response = $this->actingAs($merchant)
                ->get(route('send.request', Crypt::encrypt($plan->id)));

            $this->assertNotSame(404, $response->getStatusCode(), 'premise: the route exists');
            $this->assertNotSame(500, $response->getStatusCode(),
                "the plan-request door 500'd on the approved duration `{$duration}`");

            $this->assertSame(
                [$duration],
                $this->storedDurations($merchant->id),
                "an approved duration `{$duration}` was NOT recorded. The rule has broken the "
                . 'merchant path it is supposed to be invisible on.'
            );
        }
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The refusal, driven over HTTP and then by calling the handler directly
     * ---------------------------------------------------------------------------------------------
     */

    public function test_an_unapproved_stored_duration_is_not_written_into_plan_requests(): void
    {
        // `H1` preserves historical rows, so `forceFill` is how such a row legitimately exists:
        // the rule on `plans` refuses this word through a request and leaves rows that predate it.
        $plan = $this->makePlan();
        $plan->forceFill(['duration' => self::UNAPPROVED]);
        $plan->timestamps = false;
        $plan->save();

        [$merchant] = $this->makeTenant();

        $response = $this->actingAs($merchant)
            ->get(route('send.request', Crypt::encrypt($plan->id)));

        $this->assertNotSame(404, $response->getStatusCode(), 'premise: the route exists');
        $this->assertNotSame(500, $response->getStatusCode(),
            'the door 500\'d rather than refusing: a crash is not a rule.');

        $this->assertSame(
            [],
            $this->storedDurations($merchant->id),
            'AN UNAPPROVED BILLING PERIOD (`' . self::UNAPPROVED . '`) WAS WRITTEN INTO '
            . '`plan_requests`. H1 made the three words the contract on `plans`; this is the '
            . 'second table that carries a billing period and it had no rule at all. The '
            . 'operator\'s queue then displays a period the platform cannot bill, and '
            . '`acceptRequest()` builds `$plan->{"' . self::UNAPPROVED . '_price"}` from it.'
        );
    }

    /**
     * THE INPUTS ON WHICH THE THREE READINGS OF "IS THIS PERIOD BILLABLE" DISAGREE.
     *
     * CLAUDE.md and the tenancy skill both record the failure this case exists to avoid: a test
     * whose fixture cannot tell two behaviours apart, so a mutation that swaps one for the other
     * survives. Every approved spelling passes under all three readings, so the positive control
     * above proves nothing about WHICH reading ships.
     *
     * The three readings are the engine's (`utf8mb4_unicode_ci`: case-insensitive, PAD SPACE),
     * `SaasRevenueFigures`'s (`===` in PHP, read in this pass) and the one that ships. `'month'`
     * separates the first from the other two; `'Month '` separates the first and a trimmed variant
     * from the figure's. Both are periods the platform's own revenue producer files under
     * *Duration not recognised*, so admitting either would record a subscription request for a
     * period the platform cannot count.
     */
    public function test_a_spelling_the_revenue_figure_cannot_read_is_refused_however_the_engine_would_match_it(): void
    {
        foreach (['month', 'MONTH', 'Month ', ' Month', 'year'] as $spelling) {
            $plan = $this->makePlan();
            $plan->forceFill(['duration' => $spelling]);
            $plan->timestamps = false;
            $plan->save();

            [$merchant] = $this->makeTenant();

            $this->actingAs($merchant)
                ->get(route('send.request', Crypt::encrypt($plan->id)));

            $this->assertSame(
                [],
                $this->storedDurations($merchant->id),
                "`{$spelling}` was accepted as a billable period. SaasRevenueFigures asks "
                . '`$duration === \'Month\'` in PHP, so this spelling is `duration_unreadable` to '
                . 'the platform\'s own MRR producer: the product would have recorded a '
                . 'subscription request for a period it cannot count. Only the ENGINE would match '
                . 'it, and the engine is not what reads this column for money.'
            );
        }
    }

    /**
     * THE SAME REFUSAL WITH NO HTTP STACK IN FRONT OF IT.
     *
     * CLAUDE.md records the reason this leg is not redundant: a check behind an `abort()`ing
     * middleware is invisible to an HTTP test, and `GAP-307` shipped exactly that — a gate whose
     * HTTP cases were all green while the handler admitted a `Customer` row carrying
     * `type = 'super admin'`. The route this handler sits on is inside
     * `['auth','xss','setlocate','verified']`, so an HTTP case cannot tell a refusal made by the
     * rule from one made by the group. This case calls the method and keys the assertion on the
     * REASON the handler gives.
     */
    public function test_the_handler_refuses_an_unapproved_duration_when_called_directly(): void
    {
        $plan = $this->makePlan();
        $plan->forceFill(['duration' => self::UNAPPROVED]);
        $plan->timestamps = false;
        $plan->save();

        [$merchant] = $this->makeTenant();

        $this->actingAs($merchant);
        $this->app['auth']->shouldUse('web');

        $redirect = (new PlanRequestController())->userRequest(Crypt::encrypt($plan->id));

        $this->assertSame(
            [],
            $this->storedDurations($merchant->id),
            'called directly, the handler wrote an unapproved billing period.'
        );

        $this->assertNotNull(
            $redirect->getSession()?->get('error'),
            'THE HANDLER REFUSED WITHOUT A REASON. CLAUDE.md: a refusal asserted without its '
            . 'reason is also what a crash, an earlier rule or a null dereference produces. The '
            . 'merchant must be told why their request was not sent.'
        );

        $this->assertStringNotContainsString(
            'duration',
            strtolower((string) $redirect->getSession()?->get('error')),
            'the refusal names the database column to the merchant, which is the exact shape '
            . 'GAP-354 closed on ProductController::store().'
        );
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * GAP-354's third site — a plan that does not exist
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_plan_id_that_names_no_row_is_refused_rather_than_crashing(): void
    {
        [$merchant] = $this->makeTenant();

        $missing = ((int) DB::table('plans')->max('id')) + 4242;

        $response = $this->actingAs($merchant)
            ->get(route('send.request', Crypt::encrypt($missing)));

        $this->assertNotSame(404, $response->getStatusCode(), 'premise: the route exists');

        $this->assertNotSame(
            500,
            $response->getStatusCode(),
            'THE PLAN-REQUEST DOOR ANSWERS HTTP 500 FOR A PLAN THAT DOES NOT EXIST. It tests '
            . '`if (!empty($planID))` -- the decrypted id -- and then reads `$plan->duration` off a '
            . '`Plan::find()` that returned null. This is GAP-354\'s shape at a third site: that '
            . 'finding closed `StoreController::store()` and `ProductController::store()` and '
            . 'missed this one. APP_KEY is in git history, so the encrypted id need not have come '
            . 'from a link.'
        );

        $this->assertSame(
            0,
            PlanRequest::query()->where('user_id', $merchant->id)->count(),
            'a plan request was recorded against a plan that does not exist'
        );

        /*
         * THE PROPERTY, NOT THE COLUMN'S LITERAL. `userRequest()` refuses a second request while
         * `requested_plan != 0`, so a failed attempt that stamped the column would lock the
         * merchant out of requesting ANY plan. Asserting `'0'` would be asserting the fixture:
         * `users.requested_plan` holds `''` here, not `'0'`, and both read as "nothing pending" to
         * the handler's own `== 0`. So the assertion drives the thing that matters — that a real
         * request still goes through afterwards.
         */
        $good = $this->makePlan(['duration' => 'Month']);

        $this->actingAs($merchant->fresh())
            ->get(route('send.request', Crypt::encrypt($good->id)));

        $this->assertSame(
            ['Month'],
            $this->storedDurations($merchant->id),
            'THE FAILED ATTEMPT LOCKED THE MERCHANT OUT. After the refusal above, a request for a '
            . 'perfectly good plan was itself refused -- which means the refused attempt stamped '
            . '`users.requested_plan`, and the merchant can now request nothing at all.'
        );
    }

    /**
     * `GAP-354`'s SHAPE ONE STEP EARLIER: the id never decrypts at all.
     *
     * `userRequest()` opens with `Crypt::decrypt($plan_id)` over a PATH SEGMENT, outside any
     * try/catch. A segment that is not a valid payload makes that call throw
     * `DecryptException` — so the door answers HTTP 500 for a typed, truncated, pasted or
     * half-copied link, before the plan is looked up and before the three-word rule above can
     * refuse anything.
     *
     * CLAUDE.md records the reason this is not merely untidy: `APP_KEY` is in git history and
     * unrotated, so `Crypt::encrypt()` here is an ENCODING rather than a control and the
     * ciphertext in this url need not have come from a link. The container's encrypter is
     * `ObjectFreeEncrypter`, which is what keeps a tampered payload a refusal rather than a
     * deserialization door — so the exposure is the 500 and the stack trace behind it, not
     * object injection. This case pins the 500 closed and the two facts that bound it.
     *
     * THE REFUSAL IS THE SAME ONE A MISSING ROW GETS, deliberately. A separate message for
     * "that is not a real id" would tell an unauthenticated prober which of their guesses
     * decoded, which is a distinction the merchant has no use for and an attacker does.
     */
    #[\PHPUnit\Framework\Attributes\Test]
    public function test_a_plan_id_that_does_not_decrypt_is_refused_rather_than_crashing(): void
    {
        [$merchant] = $this->makeTenant();

        foreach (['not-a-ciphertext', '', 'eyJpdiI6IjAwMCJ9'] as $garbage) {
            $response = $this->actingAs($merchant->fresh())
                ->get('/request-send/' . $garbage);

            $this->assertNotSame(
                500,
                $response->getStatusCode(),
                sprintf(
                    'THE PLAN-REQUEST DOOR ANSWERS HTTP 500 FOR A PLAN ID THAT DOES NOT DECRYPT '
                    . '(%s). `Crypt::decrypt()` runs over a path segment with nothing catching '
                    . '`DecryptException`, so this is reached before the plan lookup and before '
                    . 'the duration rule. APP_KEY is in git history, so the ciphertext in this '
                    . 'url need not have come from a link.',
                    $garbage === '' ? '(empty)' : $garbage
                )
            );

            $this->assertSame(
                0,
                PlanRequest::query()->where('user_id', $merchant->id)->count(),
                'a plan request was recorded for an id that does not even decrypt'
            );
        }

        /* AND THE FAILED ATTEMPTS MUST NOT HAVE LOCKED THE MERCHANT OUT -- the same property the
         * missing-row case drives, for the same reason: `requested_plan != 0` refuses the next
         * request. */
        $good = $this->makePlan(['duration' => 'Month']);

        $this->actingAs($merchant->fresh())
            ->get(route('send.request', Crypt::encrypt($good->id)));

        $this->assertSame(
            ['Month'],
            $this->storedDurations($merchant->id),
            'THE UNDECRYPTABLE ATTEMPTS LOCKED THE MERCHANT OUT of requesting any plan at all.'
        );
    }
}
