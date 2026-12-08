<?php

namespace Tests\Feature\Operations;

use App\Services\PaymentFailure;
use App\Services\PlatformIntegrationFailureLog;
use App\Services\SaasOperationsProbe;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * OPS-001 / `GAP-368` — AN INTEGRATION THAT FAILS NOW LEAVES A ROW.
 * =================================================================================================
 *
 * `GAP-368` measured the hole and handed over the design: *"no payment gateway, mail transport or
 * SMS provider records a failure anywhere, so which integrations recently failed is unanswerable"*,
 * because `PaymentVerificationService::recordVerification()` writes to the SESSION and every other
 * integration path logs and continues. Only work inside a QUEUED job left a durable trace, and
 * `/platform/operations` said so in its own words rather than implying its list was complete.
 *
 * **THE DEFERRAL'S STATED REASON NO LONGER HOLDS, AND THAT IS WHY THIS IS A SMALL CHANGE.** The gap
 * says the work *"means editing the five `app/Http/Controllers/*PaymentController` return points —
 * the highest-risk area in this codebase"*. It does not: `PaymentFailure::redirectBack()` was
 * already extracted under P1-SEC-22 (b) and is the single answer to a payment that could not be
 * started, called from **ten** sites across five classes (eight until owner decision `J63` routed
 * both Paymera arms in on 2026-12-02; the figure is asserted below, not counted by hand). Recording the failure inside that one
 * funnel touches no payment controller, changes no response, and cannot alter a price, a status or
 * a redirect target. The census below pins the funnel so a tenth site cannot appear unrecorded.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * THE EXCEPTION MESSAGE IS NOT STORED, AND THAT IS A SECURITY DECISION RATHER THAN A SHORTCUT
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `GAP-368` asks for *"a **redacted** reason, never the provider payload"*. A provider's exception
 * message IS provider payload: `PaymentFailure`'s own docblock records that the SEC-17 reviewer
 * printed fifteen characters of a gateway key out of one, and `GatewaySecretRedactor` can only
 * redact a value whose NAME marks it as a secret — it has nothing to key on in free text. So the
 * reason stored here is the exception CLASS, which is code identity and carries no payload at all,
 * and the message continues to go only to the log, which no screen renders. These rows ARE rendered
 * on a cross-tenant operator screen, so storing a message would have been a new disclosure surface
 * on a page that discloses which merchants' checkouts are broken. `test_the_exception_message_never
 * _reaches_the_record` drives a message carrying a live-looking key and reads every column.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * WHY THE RAIL AND THE USER ARE DRIVEN THROUGH REAL ROUTES
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * The ten call sites are two different rails: the merchant paying the PLATFORM for a plan (panel
 * routes, `Route::middleware(['auth', …])` in `routes/web.php`) and a shopper paying a MERCHANT
 * (`PaymentService::process*`, storefront). `CLAUDE.md` records that a `web` login is not a role —
 * registration is open and the `web` and `customers` guards are separate sessions, so a visitor
 * holds both — so the rail is decided by the ROUTE through `PlatformUploadPolicy::panelSession()`,
 * which is this repository's own measured predicate for that question (P1-SEC-73). A test that
 * called the funnel with no router at all would never exercise it, so the two rail cases are driven
 * through routes registered in the test with the real middleware.
 */
final class IntegrationFailureRecordTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const TABLE = 'platform_integration_failures';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
    }

    /** @return list<array<string, mixed>> every recorded row, oldest first */
    private function rows(): array
    {
        return array_map(
            static fn ($row): array => (array) $row,
            DB::table(self::TABLE)->orderBy('id')->get()->all()
        );
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The record exists at all
     * ---------------------------------------------------------------------------------------------
     */

    public function test_the_migration_creates_the_table(): void
    {
        $this->assertTrue(
            Schema::hasTable(self::TABLE),
            'the integration-failure record is not migrated, so GAP-368 is still open'
        );
    }

    public function test_a_failed_payment_start_leaves_a_row_naming_the_integration(): void
    {
        PaymentFailure::redirectBack(new RuntimeException('provider refused'), 'aamarpay');

        $rows = $this->rows();

        $this->assertCount(1, $rows, 'the failure funnel recorded nothing');
        $this->assertSame('aamarpay', $rows[0]['integration']);
        $this->assertSame(PlatformIntegrationFailureLog::KIND_PAYMENT_GATEWAY, $rows[0]['kind']);
        $this->assertSame(RuntimeException::class, $rows[0]['failure_class']);
        $this->assertNotNull($rows[0]['occurred_at'], 'a failure with no time cannot answer "recently"');

        /*
         * AND THE RAIL IS `unknown`, WHICH THIS CASE DID NOT READ UNTIL FINDING E SAID SO. There is
         * no router in a direct call, so `rail()`'s own guard answers before `panelSession()` does.
         * On its own this assertion does NOT kill the mutant that deletes that guard — nobody is
         * signed in here, so without it `panelSession()` returns false and the row would read
         * `storefront`, which is a different value but one this case would still have to be told to
         * reject. The case below is the one that kills it.
         */
        $this->assertSame(PlatformIntegrationFailureLog::RAIL_UNKNOWN, $rows[0]['rail'],
            'a call with no router was filed under a rail it cannot have');
        $this->assertNull($rows[0]['user_id']);
    }

    /**
     * THE RESPONSE IS UNCHANGED, which is the half that makes this safe to put on a payment path.
     *
     * **REWRITTEN 2026-12-02 FOR OWNER DECISION `J63`, AND THE REWRITE IS THE POINT RATHER THAN A
     * CONCESSION.** This case used to pin the flash as an EXACT STRING EQUAL to the generic
     * sentence, and `J63` — *"use generic safe shopper-facing payment refusals with a correlation
     * reference"* — appends a reference to it, so the old form turned red. CLAUDE.md's rule for
     * exactly this situation is to rewrite the pin to the PROPERTY it was written for rather than
     * to the literal it happened to hold, and the property here is *"recording the failure did not
     * change what the payer is told"*: still a 302, still the generic sentence, still nothing out
     * of the provider's message.
     *
     * The reference's own behaviour is NOT asserted here — `PaymentRefusalCorrelationTest` owns
     * that, including the half this case could never see (that the reference in the flash is the
     * same string as the one in the log). Two files asserting one rule is how one of them goes
     * stale; this one keeps the question it was written to answer.
     */
    public function test_recording_the_failure_changes_nothing_about_the_answer(): void
    {
        $response = PaymentFailure::redirectBack(new RuntimeException('provider refused'), 'aamarpay');
        $flash = (string) $response->getSession()?->get('error');

        $this->assertSame(302, $response->getStatusCode());
        $this->assertStringContainsString(
            __('The payment could not be started. Please try again or choose another payment method.'),
            $flash,
            'the shopper sentence changed, so the record is not free'
        );
        $this->assertStringNotContainsString(
            'provider refused',
            $flash,
            'the provider\'s own message reached the payer, which is what `J63` forbids'
        );
    }

    public function test_the_exception_message_never_reaches_the_record(): void
    {
        PaymentFailure::redirectBack(
            new RuntimeException('Stripe said: invalid api key sk_live_NOT_A_REAL_KEY for acct_1'),
            'stripe'
        );

        foreach ($this->rows()[0] as $column => $value) {
            if (! is_string($value)) {
                continue;
            }

            $this->assertStringNotContainsString('sk_live_', $value, "the gateway key reached the {$column} column");
            $this->assertStringNotContainsString('invalid api key', $value, "the provider message reached the {$column} column");
        }
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The rail, decided by the route and never by the guard alone
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_plan_payment_failure_is_recorded_on_the_plan_rail_against_the_merchant(): void
    {
        Route::middleware(['web', 'auth'])->get('/_probe/plan-pay', static fn () => PaymentFailure::redirectBack(
            new RuntimeException('provider refused'),
            'aamarpay'
        ));

        $merchant = $this->makeMerchant();

        $this->actingAs($merchant->fresh())->get('/_probe/plan-pay')->assertStatus(302);

        $rows = $this->rows();

        $this->assertCount(1, $rows);
        $this->assertSame(PlatformIntegrationFailureLog::RAIL_PLAN, $rows[0]['rail']);
        $this->assertSame((int) $merchant->id, (int) $rows[0]['user_id'], 'the merchant paying the platform is not attributed');
    }

    /**
     * A SHOPPER'S CHECKOUT FAILURE IS ATTRIBUTED TO NOBODY, and the case that makes it worth
     * driving is a visitor who ALSO holds a panel login: `CLAUDE.md` records that the two guards are
     * separate sessions and that registration is open, so `auth('web')->check()` is true for them
     * on a storefront route. A funnel that read the guard would file this merchant's id against a
     * shopper's failed checkout.
     */
    public function test_a_storefront_checkout_failure_is_recorded_on_the_storefront_rail_with_no_user(): void
    {
        Route::middleware(['web'])->get('/_probe/store-pay', static fn () => PaymentFailure::redirectBack(
            new RuntimeException('provider refused'),
            'processAamarPay'
        ));

        $merchant = $this->makeMerchant();

        $this->actingAs($merchant->fresh())->get('/_probe/store-pay')->assertStatus(302);

        $rows = $this->rows();

        $this->assertCount(1, $rows);
        $this->assertSame(PlatformIntegrationFailureLog::RAIL_STOREFRONT, $rows[0]['rail']);
        $this->assertNull($rows[0]['user_id'], 'a shopper checkout was attributed to whoever happened to hold a panel session');
    }

    /**
     * THE MUTANT FINDING E NAMED: a call with NO ROUTER but a resolvable `web` principal.
     *
     * This is the one place the writer deliberately diverges from `PlatformUploadPolicy::
     * panelSession()`, whose own docblock answers `true` with no router at all ("a call with no
     * router is somebody's own code") — correct for an upload policy, wrong here, because it would
     * file a console command or a queue job as a merchant's plan purchase and attribute it to
     * whoever the container happened to resolve. The writer's docblock makes that divergence its
     * headline decision, and **all fourteen of the original cases stayed green with the guard
     * deleted**: the three direct-call cases never read the `rail` column and had nobody signed in,
     * so the row read `storefront` and nothing objected.
     *
     * So this case signs a merchant in and calls the funnel with no router — the exact shape — and
     * asserts both halves the guard protects: the rail, and the absence of an attribution.
     */
    public function test_a_call_with_no_router_is_unknown_even_when_a_web_principal_resolves(): void
    {
        $merchant = $this->makeMerchant();

        $this->actingAs($merchant->fresh());

        $this->assertTrue(auth('web')->check(), 'premise: a web principal really does resolve here');
        $this->assertNull(request()->route(), 'premise: there is no router, which is what makes this the case it is');

        PaymentFailure::redirectBack(new RuntimeException('provider refused'), 'aamarpay');

        $rows = $this->rows();

        $this->assertCount(1, $rows);
        $this->assertSame(PlatformIntegrationFailureLog::RAIL_UNKNOWN, $rows[0]['rail'],
            'a routerless call with a resolvable web principal was filed as a PLAN purchase');
        $this->assertNull($rows[0]['user_id'],
            "a routerless call attributed the failure to a principal who did not make a plan payment");
    }

    /**
     * AND THE CARVE-OUT IS A CENSUS OF ONE, ASSERTED — because the writer's docblock SAYS it is.
     *
     * Finding D of the independent review fired on exactly this shape: the change that quotes
     * CLAUDE.md's *"a duplicated figure is only safe if something checks it"* had re-introduced a
     * stale figure in the one place no ratchet read. `refusesInsideATransaction()`'s docblock makes
     * a claim of the same kind — *"this is the only `runningUnitTests()` call in all of `app/`"* —
     * and that claim earns an assertion rather than a reader's trust. Both directions: a second
     * carve-out anywhere in `app/` reddens this, and so does removing this one, because a
     * production path that branches on the test harness in a place nobody can see is the defect
     * the explicitness is for.
     */
    public function test_the_test_harness_carve_out_exists_in_exactly_one_file(): void
    {
        $readers = [];

        foreach ($this->phpFilesUnder(base_path('app')) as $file) {
            $relative = str_replace(base_path() . '/', '', $file);

            if (str_contains($this->sourceWithoutComments($relative), 'runningUnitTests(')) {
                $readers[] = $relative;
            }
        }

        sort($readers);

        $this->assertSame(
            ['app/Services/PlatformIntegrationFailureLog.php'],
            $readers,
            'the set of files in app/ whose behaviour branches on the test harness changed. Each one '
            . 'is a production path the suite cannot exercise, so each needs reading -- and the one '
            . 'declared here is accompanied by a case that drives its PRODUCTION branch directly.'
        );
    }

    /**
     * AND THE SHIPPED CONFIGURATION CANNOT SATISFY THE CARVE-OUT — the coordinator's one condition
     * on accepting it, and the right one.
     *
     * `runningUnitTests()` is `$app->environment('testing')`, which is environment-DERIVED: the
     * carve-out is true of a configuration, not of the code, so "it only applies in the suite" was
     * a convention until something measured it. If a real deployment ever ran with
     * `APP_ENV=testing`, the production transaction guard would silently stop applying there and
     * nothing in this file would have noticed — the same standard finding D was held to, applied to
     * the thing finding B relies on.
     *
     * Three readings, each an independent way the claim could fail:
     *
     *   1. the value the suite itself runs under IS `testing`, so the carve-out is reachable at all
     *      and the case below is not vacuous (`phpunit.xml` sets it);
     *   2. the committed `.env.example` — the only environment file in the repository, since `.env`
     *      is gitignored and differs per deployment — does NOT say `testing`, so a deployment
     *      copied from it starts outside the carve-out;
     *   3. `config('app.env')` and `runningUnitTests()` agree, so the predicate reads the same
     *      value this case inspects rather than some other source.
     */
    public function test_the_shipped_configuration_cannot_satisfy_the_test_harness_carve_out(): void
    {
        $this->assertTrue(
            app()->runningUnitTests(),
            'premise: the suite runs as the testing environment, without which the carve-out is '
            . 'unreachable and every assertion about it is vacuous'
        );

        $this->assertSame(
            'testing',
            (string) config('app.env'),
            'the predicate and this case must be reading the same value'
        );

        $example = base_path('.env.example');

        $this->assertFileExists($example, 'premise: the repository ships an environment template to check');

        $declared = [];

        foreach (preg_split('/\R/', (string) file_get_contents($example)) ?: [] as $line) {
            if (preg_match('/^\s*APP_ENV\s*=\s*(.*?)\s*$/', $line, $m) === 1) {
                $declared[] = trim($m[1], "\"'");
            }
        }

        $this->assertNotSame([], $declared, 'premise: .env.example declares APP_ENV at all, else this case reads nothing');

        foreach ($declared as $value) {
            $this->assertNotSame(
                'testing',
                strtolower($value),
                'the committed .env.example sets APP_ENV=testing, so a deployment copied from it '
                . 'would run inside PlatformIntegrationFailureLog::refusesInsideATransaction()\'s '
                . 'harness carve-out -- and the production transaction guard would silently not '
                . 'apply to it'
            );
        }
    }

    /**
     * FINDING B: THE WRITER REFUSES TO WRITE INSIDE A TRANSACTION SOMEBODY ELSE OPENED.
     *
     * Driven against the PREDICATE and not against the environment, because the environment is the
     * one thing a test cannot vary here: `RefreshDatabase` holds a transaction in every case, so
     * `refusesInsideATransaction()` with no arguments must answer `false` throughout the suite or
     * nothing would ever be recorded. Both arguments are therefore injectable, and this case drives
     * the branch that runs in PRODUCTION — which is the whole of what finding E is about, applied
     * to the fix for finding B rather than only to the original code.
     *
     * The three rows are the three readings that matter: a caller's transaction refuses the write,
     * no transaction permits it, and the harness's own wrapper is the declared exception.
     */
    public function test_the_writer_refuses_to_write_inside_a_callers_transaction(): void
    {
        $this->assertTrue(
            PlatformIntegrationFailureLog::refusesInsideATransaction(1, false),
            'PRODUCTION: an open transaction must refuse the write -- a swallowed insert failure '
            . 'inside somebody else\'s transaction hides a poisoned transaction from them'
        );

        $this->assertFalse(
            PlatformIntegrationFailureLog::refusesInsideATransaction(0, false),
            'PRODUCTION: with no transaction open there is nothing to protect and the row must be written'
        );

        $this->assertFalse(
            PlatformIntegrationFailureLog::refusesInsideATransaction(1, true),
            'THE HARNESS: RefreshDatabase wraps every test in a transaction, and excepting it is '
            . 'what lets the other sixteen cases exercise the writer at all'
        );

        /*
         * AND THE CARVE-OUT IS LOAD-BEARING RATHER THAN DECORATIVE: the live call really does
         * answer `false` here, with a transaction really open. If the production rule were applied
         * to the suite as well, every writing case in this file would stop writing.
         */
        $this->assertSame(1, DB::transactionLevel(), 'premise: the harness really is holding a transaction');
        $this->assertFalse(PlatformIntegrationFailureLog::refusesInsideATransaction());
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The reading, with its window
     * ---------------------------------------------------------------------------------------------
     */

    public function test_the_reading_counts_only_failures_inside_the_window(): void
    {
        $this->seedFailure('aamarpay', CarbonImmutable::now()->subHours(2));
        $this->seedFailure('stripe', CarbonImmutable::now()->subHours(50));

        $reading = (new SaasOperationsProbe())->integrationFailures(24);

        $this->assertNotNull($reading);
        $this->assertSame(2, $reading['total'], 'the all-time total is wrong');
        $this->assertSame(1, $reading['since'], 'the windowed count admitted a failure older than the window');
        $this->assertSame(['aamarpay' => 1], $reading['per_integration'], 'the breakdown is not the window\'s own');
    }

    public function test_no_failure_at_all_reads_as_none_rather_than_as_unmeasured(): void
    {
        $reading = (new SaasOperationsProbe())->integrationFailures(24);

        $this->assertNotNull($reading, 'an empty record was reported as an absent one');
        $this->assertSame(0, $reading['total']);
        $this->assertSame([], $reading['per_integration']);
        $this->assertNull($reading['newest_at']);
    }

    /**
     * A DEPLOYMENT WITHOUT THE MIGRATION WITHHOLDS THE FIGURE — it does not print a zero. The
     * migration is approved for development only, so every production deployment today is this
     * case, and a zero would read as "no integration has failed".
     */
    public function test_a_deployment_without_the_table_withholds_the_figure_and_says_why(): void
    {
        Schema::drop(self::TABLE);

        $probe = new SaasOperationsProbe();

        $this->assertSame(SaasOperationsProbe::STORE_TABLE_ABSENT, $probe->integrationFailuresState());
        $this->assertNull($probe->integrationFailures(24), 'an unmigrated deployment was given a figure');
    }

    /**
     * AND THE WRITER IS SILENT ABOUT IT. A payment path that threw because an observability table
     * is missing would be this change causing the outage it exists to describe.
     */
    public function test_a_missing_table_cannot_break_the_payment_answer(): void
    {
        Schema::drop(self::TABLE);

        $response = PaymentFailure::redirectBack(new RuntimeException('provider refused'), 'aamarpay');

        $this->assertSame(302, $response->getStatusCode());
    }

    /**
     * AND A TABLE THAT EXISTS BUT WILL NOT ACCEPT THE ROW CANNOT BREAK IT EITHER — WHICH IS A
     * DIFFERENT CASE, AND THE CASE ABOVE DOES NOT COVER IT. A mutant said so: narrowing the
     * writer's `catch (\Throwable)` to `catch (\RuntimeException)` left all twelve other cases
     * green, because dropping the table makes `Schema::hasTable()` answer false and the insert is
     * never reached — so the test above proves the GUARD and says nothing about the catch.
     *
     * The real shape this covers is a half-applied migration, which is the likely state of the
     * first deployment that applies this one: the table is there and a column is not.
     *
     * AND WHAT THIS CASE DOES *NOT* PROVE, recorded because measuring it corrected a guess: it does
     * not prove the catch has to be `\Throwable`. `QueryException` extends `PDOException` extends
     * `RuntimeException`, so a `catch (\RuntimeException)` mutant passes this case — measured, not
     * reasoned. `catch (\LogicException)` fails it, so the case is not vacuous; the width of the
     * real catch is earned on the paths a query error is not, such as a schema builder on a broken
     * connection raising an `Error`, and that is an argument rather than a measurement here.
     */
    public function test_a_table_that_refuses_the_row_cannot_break_the_payment_answer_either(): void
    {
        /*
         * `rail` AND NOT `integration`, for a measured reason: SQLite refuses to drop a column an
         * index names ("error in index pifail_integration after drop column"), and both indexed
         * columns are named by one. `rail` is in neither index and is in the insert, so the write
         * fails and the schema change itself does not.
         */
        Schema::table(self::TABLE, static function ($table): void {
            $table->dropColumn('rail');
        });

        $this->assertTrue(Schema::hasTable(self::TABLE), 'premise: the table is present, so the hasTable guard does not answer this');
        $this->assertFalse(Schema::hasColumn(self::TABLE, 'rail'), 'premise: the insert cannot succeed');

        $response = PaymentFailure::redirectBack(new RuntimeException('provider refused'), 'aamarpay');

        $this->assertSame(302, $response->getStatusCode());
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The operator screen — because OPS-001 is about an operator SEEING it
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * THE FIGURE REACHES THE PAGE, WITH ITS WINDOW AND ITS SOURCE.
     *
     * The probe cases above prove the reading; none of them proves that `/platform/operations`
     * renders it. The screen builds its rows from a generic loop over the producer's groups, so a
     * row that the producer returns and the view silently drops is exactly the kind of failure a
     * producer test cannot see.
     */
    public function test_the_operator_screen_prints_the_failure_count_with_its_source(): void
    {
        $this->seedFailure('aamarpay', CarbonImmutable::now()->subHour());
        $this->seedFailure('aamarpay', CarbonImmutable::now()->subHours(2));
        $this->seedFailure('yookassa', CarbonImmutable::now()->subHours(3));

        $operator = $this->makePlatformAdmin();

        $html = $this->actingAs($operator->fresh())->get('/platform/operations')->assertStatus(200)->getContent();

        $this->assertStringContainsString('Payment starts that failed', $html);
        $this->assertStringContainsString('aamarpay (2)', $html, 'the per-provider breakdown is not on the page');
        $this->assertStringContainsString('yookassa (1)', $html);
        /*
         * THE `>=` IS NOT IN THE HTML AND THAT IS CORRECT: Blade escapes it to `&gt;=`, so the
         * assertion stops at the column name rather than quoting the escaped form, which would be
         * asserting the escaping rather than the disclosure. Measured, not assumed — the first
         * version of this case failed on exactly that and the diff named the reason.
         */
        $this->assertStringContainsString(
            'Measured with ' . PlatformIntegrationFailureLog::TABLE . ' where occurred_at',
            $html,
            'the figure is shown without naming the query behind it, which this screen states for every other row'
        );
    }

    /**
     * AND THE PARAGRAPH THAT USED TO SAY A GATEWAY RECORDS NOTHING IS GONE, while the part that is
     * STILL TRUE is kept.
     *
     * `SaasPlatformOperations`' own header states the rule: a stated gap that has been filled and
     * still says it is a gap is worse than no sentence, because an operator reads it and stops
     * looking. Both directions are asserted, because deleting the whole caveat would be the
     * opposite error — the figure really is a floor.
     */
    public function test_the_screen_no_longer_says_a_gateway_records_nothing_but_still_says_the_list_is_incomplete(): void
    {
        $operator = $this->makePlatformAdmin();

        $html = $this->actingAs($operator->fresh())->get('/platform/operations')->assertStatus(200)->getContent();

        $this->assertStringNotContainsString(
            'leaves nothing durable behind in this product',
            $html,
            'the screen still claims a payment gateway records no failure, which stopped being true'
        );

        $this->assertStringContainsString(
            'not a complete list of integration failures',
            $html,
            'the screen stopped saying the failure figures are a floor, which they are'
        );
    }

    /** The same two rows in Arabic, driven the way the application sets the locale. */
    public function test_the_new_rows_render_in_arabic_for_an_arabic_operator(): void
    {
        $this->seedFailure('aamarpay', CarbonImmutable::now()->subHour());

        $operator = $this->makePlatformAdmin();
        $operator->language = 'ar';
        $operator->save();

        $html = $this->actingAs($operator->fresh())->get('/platform/operations')->assertStatus(200)->getContent();

        $this->assertStringContainsString('dir="rtl"', $html, 'premise: the document is not right-to-left');
        $this->assertStringContainsString('محاولات بدء دفع فاشلة', $html,
            'the failure-count label rendered in English for an Arabic operator');
        $this->assertStringContainsString('بحسب المزوّد', $html,
            'the per-provider label rendered in English for an Arabic operator');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * One writer, and the funnel it sits in — the SAFE set, enumerated
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * `CLAUDE.md`: when a census hunts for something dangerous, enumerate the SAFE set instead. A
     * second writer is how two screens come to disagree about what a failure is; it is also how a
     * row gets written with a message in it.
     *
     * **THE SAFE SET HELD ONE MEMBER UNTIL 2026-12-05 AND THIS CASE'S QUESTION NARROWED WHEN THE
     * OTHER THREE RAILS LANDED.** It greps for `PlatformIntegrationFailureLog::record(` — the
     * EXCEPTION door, whose reason is `get_class($e)` and therefore code identity by construction —
     * so it now answers *"which files record a failure they are holding an exception for"*: the
     * payment funnel and `Utility`'s two mail catches plus its Twilio catch.
     *
     * IT IS NO LONGER THE WHOLE SET, AND THAT IS THE SPELLING TRAP THIS FILE'S HEADER WARNS ABOUT
     * ONE LEVEL UP. A second door exists — `recordReason()`, for the two rails that have no
     * exception to name — and a census keyed on one spelling is blind to it, which is exactly
     * `CLAUDE.md`'s *"the spelling nobody thought of"*. The COMPLETE writer set, across both doors,
     * is asserted by `IntegrationFailureRailsTest::test_every_file_that_writes_an_integration_
     * failure_is_declared`, whose pattern is `record(Reason)?`. The two cases ask different
     * questions and each catches something the other does not: this one reddens on a new `record()`
     * caller even inside an already-declared file, that one reddens on a new FILE by either door.
     */
    public function test_only_declared_files_write_an_integration_failure_through_the_exception_door(): void
    {
        $writers = [];

        foreach ($this->phpFilesUnder(base_path('app')) as $file) {
            $relative = str_replace(base_path() . '/', '', $file);

            if (str_contains($this->sourceWithoutComments($relative), 'PlatformIntegrationFailureLog::record(')) {
                $writers[] = $relative;
            }
        }

        sort($writers);

        $this->assertSame(
            ['app/Models/Utility.php', 'app/Services/PaymentFailure.php'],
            $writers,
            'the set of files writing an integration failure through `record()` changed; a new one must be read '
            . 'before it ships'
        );
    }

    /**
     * EVERY ANSWER TO A FAILED PAYMENT START GOES THROUGH THE FUNNEL — counted, not spot-checked.
     *
     * Keyed on COUNTS per file and not on lines, so an insertion anywhere above cannot make it
     * stale (`CLAUDE.md` records 1,364 stale citations in docs and 147 in test files). Both figures
     * per file: how many `catch` blocks the class has, and how many of them answer through
     * `PaymentFailure`. The gap between the two is the honest coverage figure the screen quotes, and
     * it is declared rather than computed so that a new catch — funnelled or not — reddens this and
     * is read.
     *
     * THE TWO UNFUNNELLED CATCHES ARE REAL AND ARE NOT FIXED HERE. `CashfreeController`'s inner
     * catch answers "Currency Not Supported" and `YookassaController`'s answers "Incorrect currency
     * of payment"; both are a failed payment start that records nothing. Routing them through the
     * funnel would change the sentence a merchant is shown on a payment path, which is a
     * user-visible change to payment behaviour rather than observability, so it is reported as a
     * finding instead of taken unilaterally.
     */
    public function test_the_payment_start_failure_funnel_is_complete_as_declared(): void
    {
        $declared = [
            'app/Http/Controllers/AamarpayController.php' => ['catches' => 2, 'funnelled' => 1],
            'app/Http/Controllers/BenefitPaymentController.php' => ['catches' => 4, 'funnelled' => 2],
            'app/Http/Controllers/CashfreeController.php' => ['catches' => 4, 'funnelled' => 1],
            'app/Http/Controllers/YookassaController.php' => ['catches' => 5, 'funnelled' => 1],
            'app/Services/PaymentService.php' => ['catches' => 46, 'funnelled' => 5],
        ];

        $this->assertSame(
            10,
            array_sum(array_column($declared, 'funnelled')),
            'the funnel\'s call-site total moved. It was EIGHT until owner decision `J63` routed '
            . 'both Paymera arms in on 2026-12-02 (this assertion is what said so, and the five '
            . 'docblocks quoting the figure were re-pointed with it). THIS FIGURE WAS ALSO WRONG IN '
            . 'THE FIRST DRAFT OF THIS SLICE — every docblock said NINE against a real EIGHT, the '
            . 'figure having been counted by eye from a grep whose output included three prose '
            . 'mentions. It is '
            . 'asserted here so that the number quoted in `PaymentFailure`, '
            . '`PlatformIntegrationFailureLog`, `SaasOperationsProbe`, `SaasPlatformOperations` and '
            . 'this file\'s own header cannot be the stale one: CLAUDE.md\'s rule is that a '
            . 'duplicated figure is only safe if something checks it.'
        );

        foreach ($declared as $path => $expected) {
            $source = $this->sourceWithoutComments($path);

            $this->assertSame(
                $expected['catches'],
                preg_match_all('/\bcatch\s*\(/', $source),
                "the number of catch blocks in {$path} changed; read whether the new one records its failure"
            );

            $this->assertSame(
                $expected['funnelled'],
                substr_count($source, 'PaymentFailure::redirectBack('),
                "the number of failure answers funnelled through PaymentFailure in {$path} changed"
            );
        }
    }

    /**
     * THE TABLE NAME IS ONE NAME, SPELLED IN TWO PLACES ON PURPOSE.
     *
     * The writer owns the constant; the probe's reader spells the literal, because
     * `RawQueryTenancyInventoryTest` keys every raw query to its table on a quoted literal and
     * `DB::table($variable)` is a site it cannot classify at all. Writing the literal is the right
     * answer there and it creates exactly one hazard — the two spellings drifting — so that is what
     * this pins, rather than weakening the census that asked for it.
     */
    public function test_the_integration_failure_table_is_spelled_the_same_in_both_places(): void
    {
        $this->assertSame(
            self::TABLE,
            PlatformIntegrationFailureLog::TABLE,
            'the writer and this test disagree about the table name'
        );

        $probe = $this->sourceWithoutComments('app/Services/SaasOperationsProbe.php');

        $this->assertSame(
            6,
            substr_count($probe, "DB::table('" . PlatformIntegrationFailureLog::TABLE . "')"),
            'the reader no longer spells the writer\'s table name as a literal in all six of its '
            . 'queries, so the two spellings can drift or a query is reading another table. It was '
            . 'FIVE until 2026-12-05, when `integrationFailureReasons()` added the sixth for the '
            . 'reason breakdown the other three rails needed'
        );
    }

    private function seedFailure(string $integration, CarbonImmutable $at): void
    {
        DB::table(self::TABLE)->insert([
            'integration' => $integration,
            'kind' => PlatformIntegrationFailureLog::KIND_PAYMENT_GATEWAY,
            'failure_class' => RuntimeException::class,
            'rail' => PlatformIntegrationFailureLog::RAIL_STOREFRONT,
            'user_id' => null,
            'occurred_at' => $at,
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }

    /** @return list<string> */
    private function phpFilesUnder(string $directory): array
    {
        $files = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }
}
