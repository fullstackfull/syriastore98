<?php

namespace Tests\Feature\Marketing;

use App\Http\Middleware\AffiliateRateRangeGuard;
use App\Support\Referrals\ReferralPrecisionSchema;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Validation\ValidationException;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `GAP-962` (F2) — THE CLAMP THAT MOVES FROM MIGRATION TIME TO WRITE TIME, AND THE GUARD FOR IT.
 * =================================================================================================
 *
 * `2026_12_04_000100_widen_referral_money_columns_to_decimal.php` makes
 * `affiliate_settings.percentage` a `decimal(5,2)`, i.e. **999.99 maximum**. Its only writer is the
 * vendored `ProductAffiliateController::store()`, whose rule for that field is `'required'` and
 * nothing else, and production's connection is `'strict' => false` — so a merchant posting `5000`
 * would be **clamped to 999.99 with a warning**: the same silent rewrite of a merchant's stored
 * configuration that the migration refuses to perform on historical rows, arriving at the other end
 * of the same change. Found by the independent authorization review of this slice, not by a failure.
 *
 * THE MIDDLEWARE IS DRIVEN DIRECTLY AND NOT THROUGH THE ROUTE, deliberately.
 * `Route::resource('productaffiliate', …)` lives in a vendored module whose provider only registers
 * routes when an `add_on_managers` row makes the addon active — CLAUDE.md §1: *"most WorkDo modules
 * load only if the test inserts an `add_on_managers` row, so the suite is structurally blind to
 * their code"*, and a request to an unregistered route answers **404**, which would satisfy a
 * "the write was refused" assertion for entirely the wrong reason. Calling `handle()` with a request
 * bound to a named route asks the one question this guard answers and cannot pass by 404.
 *
 * THE REGISTRATION IS ASSERTED SEPARATELY, because a middleware nothing runs is not a control, and
 * this one cannot be put on the route (the addon registers its routes from `$this->app->booted()`,
 * after `routes/web.php` is read).
 */
final class AffiliateRateRangeGuardTest extends TestCase
{
    use StripsSourceComments;

    /** Builds a request matched to a named route, the way the router would hand it to the stack. */
    private function requestFor(string $routeName, array $body): Request
    {
        $request = Request::create('/productaffiliate', 'POST', $body);

        $route = (new Route('POST', 'productaffiliate', []))->name($routeName);
        $route->bind($request);
        $request->setRouteResolver(static fn (): Route => $route);

        return $request;
    }

    /** Runs the guard and reports whether it passed the request on. */
    private function guard(Request $request): bool
    {
        $reached = false;

        (new AffiliateRateRangeGuard)->handle($request, function () use (&$reached) {
            $reached = true;

            return response('ok');
        });

        return $reached;
    }

    /**
     * THE PREMISE: the bound really is the column's, and it is 999.99.
     *
     * Asserted before anything else because every case below is about that number. If the targets
     * table were ever changed to `decimal(8,2)` the guard would widen with it and this test would
     * say so rather than silently measuring a stale bound.
     */
    public function test_the_premise_the_rate_column_stops_at_999_99(): void
    {
        $target = null;

        foreach (ReferralPrecisionSchema::TARGETS as $candidate) {
            if ($candidate['table'] === 'affiliate_settings' && $candidate['column'] === 'percentage') {
                $target = $candidate;
            }
        }

        $this->assertNotNull($target, 'the targets table no longer names the rate column');
        $this->assertSame(5, $target['precision']);
        $this->assertSame(2, $target['scale']);
        $this->assertSame(999.99, ReferralPrecisionSchema::limitFor(5, 2));
    }

    public function test_a_rate_above_the_column_is_refused_rather_than_clamped(): void
    {
        $this->expectException(ValidationException::class);

        $this->guard($this->requestFor('productaffiliate.store', [
            'percentage' => '5000',
            'minimum_threshold_amount' => '10.50',
        ]));
    }

    /**
     * AND THE REFUSAL NAMES THE FIELD, which is the whole difference from the clamp.
     *
     * A clamp stores a different number and says nothing. This must tell the merchant which value
     * was rejected, or it is just a less useful failure.
     */
    public function test_the_refusal_names_the_rate_field(): void
    {
        try {
            $this->guard($this->requestFor('productaffiliate.store', [
                'percentage' => '5000',
                'minimum_threshold_amount' => '10.50',
            ]));

            $this->fail('the guard admitted a 5000% rate');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('percentage', $e->errors());
            $this->assertStringContainsString('999.99', implode(' ', $e->errors()['percentage']),
                'the message must name the bound, so a merchant can act on it without reading the schema');
        }
    }

    /**
     * THE BOUNDARY ITSELF IS ADMITTED. An off-by-one here would refuse a value the column holds,
     * which is a different defect from the one being fixed and just as real.
     */
    public function test_the_largest_value_the_column_holds_is_admitted(): void
    {
        $this->assertTrue($this->guard($this->requestFor('productaffiliate.store', [
            'percentage' => '999.99',
            'minimum_threshold_amount' => '10.50',
        ])), '999.99 is exactly decimal(5,2)\'s maximum and must pass');
    }

    /**
     * THE CASE THE OWNER'S CLAUSE IS ABOUT: *"do not round a 2.5% configured rate into 3%"*. The
     * guard must not be the thing that stops a fractional rate.
     */
    public function test_a_fractional_rate_passes_untouched(): void
    {
        $request = $this->requestFor('productaffiliate.store', [
            'percentage' => '2.5',
            'minimum_threshold_amount' => '10.50',
        ]);

        $this->assertTrue($this->guard($request));
        $this->assertSame('2.5', $request->input('percentage'),
            'the guard must not rewrite the value -- it refuses or it passes it on unchanged');
    }

    public function test_a_negative_rate_is_refused(): void
    {
        $this->expectException(ValidationException::class);

        $this->guard($this->requestFor('productaffiliate.store', ['percentage' => '-1']));
    }

    public function test_a_payout_minimum_above_its_own_column_is_refused(): void
    {
        $this->expectException(ValidationException::class);

        $this->guard($this->requestFor('productaffiliate.store', [
            'percentage' => '2.5',
            // decimal(15,2) stops at 9,999,999,999,999.99.
            'minimum_threshold_amount' => '99999999999999999',
        ]));
    }

    /**
     * ABSENT IS NOT INVALID. The vendored controller's own `'required'` rule decides whether a field
     * may be missing; this guard duplicating that decision would be a second place the question is
     * asked, and would turn a partial POST into the wrong error message.
     */
    public function test_a_missing_field_is_not_turned_into_a_range_error(): void
    {
        $this->assertTrue($this->guard($this->requestFor('productaffiliate.store', [])),
            'the guard must say nothing about a field that was not posted');
    }

    /**
     * INERT EVERYWHERE ELSE, and this is the case that makes the scoping a measurement rather than a
     * claim. A guard keyed on *"a request carrying a `percentage` field"* would reach every form in
     * the product — the dangerous-spellings shape CLAUDE.md §3 warns about, pointed at request keys.
     */
    public function test_it_is_inert_on_every_other_route(): void
    {
        foreach (['dashboard', 'coupon.store', 'product.store', 'marketing.overview'] as $elsewhere) {
            $this->assertTrue($this->guard($this->requestFor($elsewhere, ['percentage' => '5000'])),
                "[{$elsewhere}] the guard must not touch a route it is not for");
        }
    }

    /**
     * IT COVERS BOTH WRITE ROUTES THE RESOURCE DECLARES, not just the verb the vendored form happens
     * to post. A guard that covered one would be a single route declaration away from bypass.
     */
    public function test_both_resource_write_routes_are_guarded(): void
    {
        foreach (['productaffiliate.store', 'productaffiliate.update'] as $routeName) {
            try {
                $this->guard($this->requestFor($routeName, ['percentage' => '5000']));

                $this->fail("[{$routeName}] admitted a 5000% rate");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * THE BOUND IS READ FROM THE SCHEMA AND NOT RESTATED, asserted over the source because that is
     * the only way to see the difference. A guard carrying `max:999.99` as a literal would pass
     * every case above and disagree with the column the moment the targets table moved — the
     * duplicated-figure hazard CLAUDE.md records eleven times.
     */
    public function test_the_guard_does_not_restate_the_bound_as_a_literal(): void
    {
        $source = $this->sourceWithoutComments('app/Http/Middleware/AffiliateRateRangeGuard.php');

        $this->assertStringNotContainsString('999.99', $source,
            'the guard restates the column bound as a literal; read it from '
            . 'ReferralPrecisionSchema::TARGETS instead');
        $this->assertStringContainsString('ReferralPrecisionSchema::limitFor', $source,
            'the guard no longer derives its bound from the schema');
    }

    /**
     * AND IT IS ACTUALLY REGISTERED. A middleware nothing runs is not a control, and this one cannot
     * live on the route: the addon registers its routes from `$this->app->booted()`, i.e. after
     * `routes/web.php` is read, so a host re-declaration would lose route matching.
     *
     * Asserted over comment-stripped source, because `bootstrap/app.php` explains this guard in a
     * comment that names the class — a census that reads comments can be satisfied by prose about
     * the thing it measures (CLAUDE.md §3, hit eight times).
     */
    public function test_the_guard_is_appended_to_the_web_group(): void
    {
        $source = $this->sourceWithoutComments('bootstrap/app.php');

        $this->assertStringContainsString(
            "appendToGroup('web', \\App\\Http\\Middleware\\AffiliateRateRangeGuard::class)",
            $source,
            'the guard is not registered on the `web` group, so nothing runs it'
        );
    }
}
