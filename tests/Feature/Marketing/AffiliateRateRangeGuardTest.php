<?php

namespace Tests\Feature\Marketing;

use App\Http\Middleware\AffiliateRateRangeGuard;
use App\Support\Referrals\ReferralPrecisionSchema;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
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

    /** The guard's own answer on the last {@see self::guard()} call, refusal or pass-through. */
    private mixed $answer = null;

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * THE FLASH IS READ OUT OF THE CONTAINER'S SESSION STORE, so a message left there by an
         * earlier case would make the next one pass without the guard writing anything. Cleared
         * here rather than per case, because a forgotten `forget()` is invisible.
         */
        $this->app['session.store']->forget('error');
    }

    /** Runs the guard and reports whether it passed the request on. */
    private function guard(Request $request): bool
    {
        $reached = false;

        $this->answer = (new AffiliateRateRangeGuard)->handle($request, function () use (&$reached) {
            $reached = true;

            return response('ok');
        });

        return $reached;
    }

    /**
     * RUNS THE GUARD, ASSERTS IT REFUSED, AND RETURNS THE REASON THE MERCHANT IS GIVEN.
     *
     * `F-1`. The guard used to end in `Validator::make(...)->validate()`, which throws
     * `ValidationException` — and on this product's merchant surface that is **invisible**:
     * `resources/views/layouts/app.blade.php` renders exactly two flash sources, both toasts
     * (`Session::get('success')` and `Session::get('error')`), a `ValidationException` populates
     * neither (it populates `$errors`), the one partial that would render `session('errors')` is
     * deliberately orphaned and pinned orphaned as an XSS sink, and the destination view
     * `packages/workdo/ProductAffiliate/src/resources/views/index.blade.php` renders no `$errors`,
     * no `@error`, no `invalid-feedback` and no `old(`. So the merchant typed 5000, the page
     * reloaded showing the old value, and nothing told them why.
     *
     * A STATUS CODE IS NOT THE ASSERTION. The route group is `['auth', 'web', 'PlanModuleCheck:…']`
     * and every one of those also answers 302, so a bare redirect assertion would hold whether or
     * not this guard did anything. The REASON is the discriminator, which is why every refusal case
     * below goes through here.
     */
    private function refusalReason(Request $request): string
    {
        $this->app['session.store']->forget('error');

        $reached = $this->guard($request);

        $this->assertFalse($reached, 'the guard passed the request on instead of refusing it');
        $this->assertInstanceOf(RedirectResponse::class, $this->answer,
            'the refusal is not a redirect, so the merchant is not sent back to their form');

        $reason = $this->app['session.store']->get('error');

        $this->assertIsString($reason,
            'the refusal flashed nothing to the `error` key -- which is one of the only two '
            . 'sources layouts/app.blade.php renders, so the merchant is told nothing at all');
        $this->assertNotSame('', $reason, 'the refusal flashed an empty message');

        return $reason;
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
        $this->refusalReason($this->requestFor('productaffiliate.store', [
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
        $reason = $this->refusalReason($this->requestFor('productaffiliate.store', [
            'percentage' => '5000',
            'minimum_threshold_amount' => '10.50',
        ]));

        $this->assertStringContainsString(__('Commission Percentage'), $reason,
            'the message must name the field, so a merchant knows which of the two inputs was refused');
        $this->assertStringContainsString('999.99', $reason,
            'the message must name the bound, so a merchant can act on it without reading the schema');
    }

    /**
     * `F-1`. THE REFUSAL IS A FLASH THE LAYOUT RENDERS, NOT AN EXCEPTION NOBODY SHOWS.
     *
     * This is the case that separates "the write was stopped" from "the merchant was told". A
     * `ValidationException` stops the write just as well and is **invisible on this surface** — so
     * the assertion is the channel: the `error` key, which is one of the only two flash sources
     * `layouts/app.blade.php` renders, and the same channel the vendored handler one frame later
     * (`ProductAffiliateController::store()`) uses for its own refusal.
     *
     * The layout's half is measured here too rather than assumed, because the whole claim rests on
     * it: Blade comments are stripped first, since the project records eight censuses satisfied —
     * or broken — by prose about the thing they measure, and this layout carries a comment about
     * flashed messages a few lines above the toast.
     */
    public function test_the_refusal_travels_by_the_only_channel_the_merchant_layout_renders(): void
    {
        $reason = $this->refusalReason($this->requestFor('productaffiliate.store', [
            'percentage' => '5000',
        ]));

        $layout = (string) preg_replace(
            '/\{\{--.*?--\}\}/s',
            '',
            (string) file_get_contents(base_path('resources/views/layouts/app.blade.php'))
        );

        $this->assertStringContainsString("Session::get('error')", $layout,
            'the merchant layout no longer renders the `error` flash, so this guard refuses in '
            . 'silence and this whole file is measuring the wrong channel');
        $this->assertStringContainsString('show_toastr', $layout,
            'the merchant layout no longer raises a toast for a flashed message');
        $this->assertStringNotContainsString("session('errors')", $layout,
            'the layout now renders a validation error bag; if that is deliberate, this guard '
            . 'could use ->withErrors() and this test must be rewritten rather than deleted');

        /* AND THE MESSAGE SURVIVES THE ESCAPING THE LAYOUT PUTS IT THROUGH. Js::from() emits a
           JSON literal, so a message that is not valid UTF-8 would render as a broken script
           rather than as a sentence. */
        $this->assertIsString(json_encode($reason, JSON_THROW_ON_ERROR));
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
        $reason = $this->refusalReason($this->requestFor('productaffiliate.store', ['percentage' => '-1']));

        $this->assertStringContainsString(__('Commission Percentage'), $reason);
    }

    public function test_a_payout_minimum_above_its_own_column_is_refused(): void
    {
        $reason = $this->refusalReason($this->requestFor('productaffiliate.store', [
            'percentage' => '2.5',
            // decimal(15,2) stops at 9,999,999,999,999.99.
            'minimum_threshold_amount' => '99999999999999999',
        ]));

        $this->assertStringContainsString(__('Minimum Threshold Amount'), $reason,
            'the message names the wrong field: the rate was legitimate and the payout minimum was not');
    }

    // =============================================================================================
    //  `F-3` — THE WIDE COLUMN'S BOUND, WHICH A FLOAT CAST CANNOT RENDER
    // =============================================================================================

    /**
     * THE PREMISE: `decimal(15,2)` stops at 9,999,999,999,999.99 and the guard can SAY that number.
     *
     * `limitFor(15, 2)` is the double nearest `9999999999999.99`, which needs **16** significant
     * digits. PHP's default `precision=14` renders `(string) $that` as `10000000000000` (measured:
     * `php -r 'var_dump((string) (10 ** 13 - 0.01));'` prints `string(14) "10000000000000"`), so the
     * guard's first form built `max:10000000000000` — a bound **0.01 ABOVE** what the column holds,
     * which readmits exactly the value the guard exists to refuse. The 999.99 rate bound is five
     * digits and was never affected, which is why every case above passed over the defect.
     *
     * The repair reuses `ReferralPrecisionSchema`'s own answer to this question rather than a third
     * spelling of it: `numericLiteral()` already uses `number_format($value, $scale, '.', '')` for
     * the raw predicate, and `show()` documents the same reason.
     */
    public function test_the_premise_the_payout_column_stops_one_cent_below_ten_trillion(): void
    {
        $target = null;

        foreach (ReferralPrecisionSchema::TARGETS as $candidate) {
            if ($candidate['table'] === 'affiliate_settings' && $candidate['column'] === 'minimum_threshold_amount') {
                $target = $candidate;
            }
        }

        $this->assertNotNull($target, 'the targets table no longer names the payout minimum column');
        $this->assertSame(15, $target['precision']);
        $this->assertSame(2, $target['scale']);
        $this->assertSame('9999999999999.99', ReferralPrecisionSchema::limitLiteralFor(15, 2),
            'the schema can no longer render its own widest bound exactly, so any rule built from '
            . 'it is a rounded one');
    }

    /**
     * THE CASE THAT DISCRIMINATES, which the 17-nines case above does not.
     *
     * `99999999999999999` is far above both the correct bound and the wrong one, so it is refused
     * either way and proves nothing about which bound is in force. `10000000000000` is above the
     * column by exactly one cent and below the float-cast bound by nothing at all: with the cast it
     * is ADMITTED and then clamped by MySQL under `'strict' => false`, which is the defect this
     * guard exists to prevent, arriving through the guard.
     */
    public function test_a_payout_minimum_one_cent_above_the_column_is_refused(): void
    {
        $reason = $this->refusalReason($this->requestFor('productaffiliate.store', [
            'percentage' => '2.5',
            'minimum_threshold_amount' => '10000000000000',
        ]));

        $this->assertStringContainsString(__('Minimum Threshold Amount'), $reason);
        $this->assertStringContainsString('9999999999999.99', $reason,
            'the message must name the real column bound, not a rounded rendering of it');
    }

    /**
     * AND THE EXACT MAXIMUM IS STILL ADMITTED, which is the other half of a bound.
     *
     * Without this case a fix could refuse everything near the top and still read as correct.
     */
    public function test_the_largest_payout_minimum_the_column_holds_is_admitted(): void
    {
        $this->assertTrue($this->guard($this->requestFor('productaffiliate.store', [
            'percentage' => '2.5',
            'minimum_threshold_amount' => '9999999999999.99',
        ])), '9999999999999.99 is exactly decimal(15,2)\'s maximum and must pass');
    }

    // =============================================================================================
    //  `F-6` — WHAT ELSE `numeric|min:0` NEWLY REFUSES, WHICH THE DOCBLOCK DID NOT NAME
    // =============================================================================================

    /**
     * THE RANGE IS NOT THE ONLY THING THIS GUARD NARROWED, AND A MONEY RULE'S BLAST RADIUS HAS TO
     * BE STATED IN FULL.
     *
     * The migration's docblock said *"Every value a sane programme uses — 0 to 999.99 — is
     * unaffected"*, which is true of the RANGE and silent about two other classes the rule refuses.
     * Both are improvements and both are behaviour changes on a shipped surface, so they are named
     * in the migration docblock and asserted here rather than discovered by a merchant:
     *
     *   - a **negative** rate. `$table->integer('percentage')` is signed, so `-5` is storable today
     *     (`packages/workdo/ProductAffiliate/src/database/migrations/`
     *     `2024_09_18_033247_create_affiliate_settings_table.php:16`), and `min:0` refuses it.
     *   - a **non-numeric** value, which in a bilingual product is not an exotic case: a comma
     *     decimal `2,5` is how half of Europe types 2.5, and `٢٫٥` is how an Arabic keyboard does.
     *     `is_numeric()` is false for both (measured), so `numeric` refuses them where MySQL's
     *     string-to-number coercion would have taken a leading numeric prefix instead.
     */
    public function test_the_rule_also_newly_refuses_a_negative_and_a_non_numeric_rate(): void
    {
        foreach (['-5', '2,5', '٢٫٥'] as $value) {
            $reason = $this->refusalReason($this->requestFor('productaffiliate.store', [
                'percentage' => $value,
            ]));

            $this->assertStringContainsString(__('Commission Percentage'), $reason,
                "[{$value}] was refused without naming the field");
        }

        $migration = (string) file_get_contents(base_path(
            'database/migrations/2026_12_04_000100_widen_referral_money_columns_to_decimal.php'
        ));

        /* The docblock is where the financial review reads what this narrowing does. A range
           sentence that does not mention these two is an incomplete statement of a money rule.
           Read WITH comments, deliberately and unusually: the claim IS the prose here. */
        $guard = (string) file_get_contents(base_path('app/Http/Middleware/AffiliateRateRangeGuard.php'));

        foreach (['-5' => 'the negative rate', '2,5' => 'the non-numeric values'] as $token => $what) {
            $this->assertStringContainsString($token, $migration,
                "the migration docblock does not name {$what} this guard newly refuses");
            $this->assertStringContainsString($token, $guard,
                "the guard's own docblock does not name {$what} it newly refuses");
        }
    }

    /**
     * AND THE TWO SHAPES THAT ARE **NOT** NEWLY REFUSED, which bound the claim from the other side.
     *
     * An empty string reaches no rule at all — Laravel skips a non-implicit rule for `''`, so the
     * vendored controller's own `'required'` keeps that decision, which is where it belongs. And
     * `'0'` is a legitimate configuration (an affiliate programme switched to zero commission
     * rather than switched off), so `min:0` must admit it. Both were checked by the review and
     * are pinned here so that a later tightening has to argue with a test rather than slip past.
     */
    public function test_an_empty_value_and_a_zero_rate_are_not_newly_refused(): void
    {
        $this->assertTrue($this->guard($this->requestFor('productaffiliate.store', [
            'percentage' => '',
            'minimum_threshold_amount' => '',
        ])), 'an empty field is the vendored `required` rule\'s question, not this guard\'s');

        $this->assertTrue($this->guard($this->requestFor('productaffiliate.store', [
            'percentage' => '0',
            'minimum_threshold_amount' => '0',
        ])), 'a zero commission rate is a legitimate configuration and must still be storable');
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
            $reason = $this->refusalReason($this->requestFor($routeName, ['percentage' => '5000']));

            $this->assertStringContainsString('999.99', $reason, "[{$routeName}] did not name the bound");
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
        $this->assertStringContainsString('ReferralPrecisionSchema::limitLiteralFor', $source,
            'the guard no longer derives its bound from the schema');

        /*
         * AND IT TAKES THE EXACT RENDERING, NOT A CAST OF THE FLOAT (`F-3`). `(string)
         * limitFor(15, 2)` is `10000000000000`, a cent above the column, so this spelling is a
         * live regression rather than a style preference -- the behavioural case
         * `test_a_payout_minimum_one_cent_above_the_column_is_refused` is what measures the
         * consequence, and this names the cause for whoever reads the failure.
         */
        $this->assertStringNotContainsString('(string) ReferralPrecisionSchema::limitFor', $source,
            'the guard casts the float bound again: 9,999,999,999,999.99 needs 16 significant '
            . 'digits and PHP renders 14, so the rule would be one cent too wide');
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
