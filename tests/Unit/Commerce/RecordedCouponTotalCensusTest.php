<?php

namespace Tests\Unit\Commerce;

use App\Support\Commerce\RecordedCouponTotal;
use App\Support\Commerce\RecordedRedemptionAmount;
use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * `PRICE-007` RESIDUAL — EVERY RECORDED "TOTAL LEFT TO PAY" COMES FROM THE SERVER, BY CONSTRUCTION.
 * =================================================================================================
 *
 * `tests/Feature/Commerce/RecordedCouponTotalProvenanceTest` drives the one writer a caller can
 * reach with no server checkout state and measures the column. This file closes the FAMILY, so an
 * eighteenth writer — or a revert of one of the seventeen — reds the blocking Unit suite rather
 * than waiting for somebody to drive it.
 *
 * **IT ENUMERATES THE SAFE SPELLING, NOT THE DANGEROUS ONE** (`CLAUDE.md` §3: a list of dangerous
 * spellings is always short by the one nobody thought of). A write of this column is safe only if
 * its right-hand side is `RecordedCouponTotal::fromServerFigure(...)` or, at
 * `CouponRedemptionRecorder`, the `$finalAmount` its caller derived; **anything else is a finding**,
 * including a spelling no one here imagined.
 *
 * THE COUNT IS PINNED IN BOTH DIRECTIONS for the reason the cachable-model census is: a writer that
 * disappears is as much a change as one that arrives, and a removal reads as a tidy-up
 * (`CLAUDE.md` §3: `e0133187d` removed six statements and reddened three censuses).
 */
final class RecordedCouponTotalCensusTest extends TestCase
{
    use StripsSourceComments;

    /**
     * The nine payment files that write `order_coupon_details`, plus the one service that writes it
     * from a figure its caller derived. Named rather than globbed, so a NEW file writing this
     * column fails the file-set assertion instead of silently joining the family.
     */
    private const WRITER_FILES = [
        'app/Services/PaymentService.php' => 2,
        'app/Http/Controllers/PaymentController.php' => 4,
        'app/Http/Controllers/AuthorizeNetPaymnetController.php' => 2,
        'app/Http/Controllers/PayUPaymentController.php' => 1,
        'app/Http/Controllers/NMIPayController.php' => 2,
        'app/Http/Controllers/KhaltiPaymnetController.php' => 2,
        'app/Http/Controllers/EasebuzzController.php' => 2,
        'app/Http/Controllers/PaiementProPaymentController.php' => 1,
        'app/Http/Controllers/CinetPayController.php' => 1,
        'app/Services/CouponRedemptionRecorder.php' => 1,
    ];

    /** The one writer whose figure arrives as a parameter, derived by its caller. */
    private const RECORDER = 'app/Services/CouponRedemptionRecorder.php';

    /** @return list<string> every `coupon_final_amount =` right-hand side in the file */
    private function assignmentsIn(string $relativePath): array
    {
        $code = $this->sourceWithoutComments($relativePath);

        preg_match_all('/coupon_final_amount\s*=\s*(.{0,120})/s', $code, $matches);

        return $matches[1];
    }

    public function test_every_recorded_total_left_to_pay_is_a_server_figure(): void
    {
        $offenders = [];

        foreach (array_keys(self::WRITER_FILES) as $file) {
            foreach ($this->assignmentsIn($file) as $rhs) {
                $safe = $file === self::RECORDER
                    ? str_starts_with(trim($rhs), '$finalAmount')
                    : str_contains($rhs, 'RecordedCouponTotal::fromServerFigure');

                if (! $safe) {
                    $offenders[] = $file . ': ' . trim(preg_replace('/\s+/', ' ', substr($rhs, 0, 90)));
                }
            }
        }

        $this->assertSame([], $offenders,
            "A recorded `order_coupon_details.coupon_final_amount` is sourced from something other "
            . "than the server's own figure. The fallback these writers used to carry read "
            . "`coupon_info.coupon_final_amount`, which `apply_coupon()` publishes as a hard-wired "
            . "0.00 and which the CALLER supplies on every no-stored-state branch — 99999.00 was "
            . "driven onto a recorded order through `POST {slug}/whatsapp` before the correction "
            . "(`RecordedCouponTotalProvenanceTest`). Route it through "
            . "`RecordedCouponTotal::fromServerFigure()` or derive it where the figure is "
            . "established.\nOffenders:\n  " . implode("\n  ", $offenders));
    }

    public function test_the_writer_family_has_not_grown_or_shrunk(): void
    {
        foreach (self::WRITER_FILES as $file => $expected) {
            $this->assertCount($expected, $this->assignmentsIn($file),
                $file . ' writes `coupon_final_amount` a different number of times than this '
                . 'census declares. A NEW writer must be added to WRITER_FILES and routed through '
                . '`RecordedCouponTotal::fromServerFigure()`; a REMOVED one is a change to what the '
                . 'order record states and must be stated here too.');
        }
    }

    /**
     * AND NO OTHER FILE IN `app/` WRITES THE COLUMN — the half a per-file count cannot see.
     */
    public function test_no_other_file_in_app_writes_the_column(): void
    {
        $found = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/app')
        );

        foreach ($iterator as $path) {
            if ($path->isDir() || $path->getExtension() !== 'php') {
                continue;
            }

            $relative = 'app' . explode('/app', $path->getPathname(), 2)[1];

            if ($relative === 'app/Support/Commerce/RecordedCouponTotal.php') {
                continue; // the helper's own docblock quotes the expression it replaced
            }

            if (preg_match('/coupon_final_amount\s*=\s*/', $this->sourceWithoutComments($relative))) {
                $found[] = $relative;
            }
        }

        sort($found);
        $declared = array_keys(self::WRITER_FILES);
        sort($declared);

        $this->assertSame($declared, $found,
            'The set of files that write `order_coupon_details.coupon_final_amount` is not the set '
            . 'this census declares. A file that joined it has an unreviewed source for a recorded '
            . 'money column; a file that left it changed what an order records.');
    }

    // ───────────────────────────────────────────── the rule itself

    public function test_an_unestablished_figure_records_the_historical_zero(): void
    {
        $this->assertSame(0.0, RecordedCouponTotal::fromServerFigure(null),
            'NULL means the handler established nothing, and `0.00` is what the column has always '
            . 'held there — `apply_coupon()`\'s own `coupon_info` carries a hard-wired 0.00 for '
            . 'this key, so this is the historical value and not an invented one.');
    }

    public function test_a_server_figure_is_recorded_as_it_stands(): void
    {
        $this->assertSame(198.0, RecordedCouponTotal::fromServerFigure(198.0));
    }

    public function test_a_negative_is_floored_rather_than_recorded(): void
    {
        $this->assertSame(0.0, RecordedCouponTotal::fromServerFigure(-5.0),
            'a negative total left to pay is not a total; floored for the same reason '
            . '`AppliedCouponDiscount::capFor()` floors its own answer');
    }

    public function test_an_unusable_figure_is_not_recorded_as_one(): void
    {
        $this->assertSame(0.0, RecordedCouponTotal::fromServerFigure(NAN),
            'NAN and INF reach a float column as nonsense; `is_finite` keeps them out of a money '
            . 'record. `(float) "7abc"` is 7.0 — the `GAP-1105` shape — which is why the callers '
            . 'cast at the point the server figure is established and never from request bytes.');
        $this->assertSame(0.0, RecordedCouponTotal::fromServerFigure(INF));
    }

    // ═════════════════════════════════ `user_coupons.amount` — the second named field

    /**
     * The redemption-history writers, by file. Seventeen in the gateway family; the eighteenth is
     * {@see \App\Services\CouponRedemptionRecorder}, whose figure arrives as a parameter its
     * caller derived (`<= 0` records nothing at all there), exactly as for the column above.
     */
    private const REDEMPTION_WRITER_FILES = [
        'app/Services/PaymentService.php' => 2,
        'app/Http/Controllers/PaymentController.php' => 4,
        'app/Http/Controllers/AuthorizeNetPaymnetController.php' => 2,
        'app/Http/Controllers/PayUPaymentController.php' => 1,
        'app/Http/Controllers/NMIPayController.php' => 2,
        'app/Http/Controllers/KhaltiPaymnetController.php' => 2,
        'app/Http/Controllers/EasebuzzController.php' => 2,
        'app/Http/Controllers/PaiementProPaymentController.php' => 1,
        'app/Http/Controllers/CinetPayController.php' => 1,
    ];

    /**
     * THE SAFE SET IS ENUMERATED, NOT THE DANGEROUS ONE — ON BOTH AXES.
     *
     * The first version of this census keyed RECOGNITION on one spelling of a local variable,
     * `$UserCoupon->amount`, and the proof that it was not enough was already in the tree:
     * {@see \App\Services\CouponRedemptionRecorder} writes the same column as
     * `$redemption->amount = …` and was invisible to it, which made this file's own path-based
     * exemption for that class DEAD CODE. `$userCoupon->amount`, `UserCoupon::create([...])`,
     * `->fill()`, `->forceFill()` and `DB::table('user_coupons')->insert()` all joined the family
     * in silence. So recognition is now keyed on the MODEL and the TABLE:
     *
     *   - any `$x->amount = …` where `$x` is bound to `UserCoupon` ANYWHERE in the file — any
     *     variable name, so `$redemption` and `$uc` are found and `$skill->amount` (a Skrill
     *     payment object, live in two of these files) is not;
     *   - mass assignment and raw writes carrying an `amount` key beside the model or the table.
     *
     * `test_the_recogniser_finds_every_spelling_of_a_write` drives all six spellings against
     * fixtures, so the detector's own blindness is falsifiable rather than assumed.
     *
     * @return list<string> the variable names bound to `UserCoupon` in this source
     */
    private function userCouponVariablesIn(string $code): array
    {
        preg_match_all('/\$(\w+)\s*=\s*(?:new\s+UserCoupon\b|UserCoupon::)/', $code, $m);

        return array_unique($m[1]);
    }

    /** @return list<string> every write of `user_coupons.amount` in the file, however spelled */
    private function redemptionAssignmentsIn(string $relativePath): array
    {
        $code = $this->sourceWithoutComments($relativePath);
        $bound = $this->userCouponVariablesIn($code);
        $writes = [];

        if ($bound !== []) {
            preg_match_all('/\$(\w+)->amount\s*=\s*(.{0,120})/s', $code, $m, PREG_SET_ORDER);

            foreach ($m as $hit) {
                if (in_array($hit[1], $bound, true)) {
                    $writes[] = $hit[2];
                }
            }
        }

        /*
         * MASS ASSIGNMENT AND RAW WRITES. Reported as a write so that it must be classified: none
         * of these spellings exists today, and each is a way the column could be written without
         * any `->amount =` appearing at all.
         */
        if (preg_match('/UserCoupon::(?:create|updateOrCreate|insert|firstOrCreate)\s*\(/', $code)
            && str_contains($code, "'amount'")) {
            $writes[] = 'mass assignment through the model carrying an `amount` key';
        }

        /*
         * A RAW WRITE NEEDS A WRITE VERB, and this is where the first draft of this detector was
         * wrong in the direction a census must never be wrong -- it reported
         * `CouponDuplicateRedemptionReport`, which `DB::table('user_coupons')` only to COUNT
         * duplicates, as a writer. A false positive teaches the next reader to relax the census.
         */
        if (preg_match(
            '/\bDB::table\(\s*[\x27"]user_coupons[\x27"]\s*\)(?:(?!DB::table).){0,300}?'
                . '->(?:insert|insertGetId|insertOrIgnore|update|updateOrInsert|upsert)\s*\(/s',
            $code
        )) {
            $writes[] = 'a raw write on the `user_coupons` table';
        }

        foreach ($bound as $variable) {
            if (preg_match('/\$' . preg_quote($variable, '/') . '->(?:fill|forceFill)\s*\(/', $code)
                && str_contains($code, "'amount'")) {
                $writes[] = 'fill()/forceFill() on a UserCoupon carrying an `amount` key';
            }
        }

        return $writes;
    }

    public function test_every_recorded_redemption_amount_goes_through_a_named_seam(): void
    {
        $offenders = [];

        foreach (array_keys(self::REDEMPTION_WRITER_FILES) as $file) {
            foreach ($this->redemptionAssignmentsIn($file) as $rhs) {
                $head = trim(preg_replace('/\s+/', ' ', $rhs));

                if (str_starts_with($head, 'RecordedRedemptionAmount::forHistoryRow(')
                    || str_starts_with($head, '\App\Support\Commerce\RecordedRedemptionAmount::forHistoryRow(')
                    || str_starts_with($head, 'RecordedCouponTotal::fromServerFigure(')
                    || str_starts_with($head, '\App\Support\Commerce\RecordedCouponTotal::fromServerFigure(')) {
                    continue;
                }

                $offenders[] = $file . '  ' . substr($head, 0, 90);
            }
        }

        $this->assertSame([], $offenders,
            count($offenders) . " `user_coupons.amount` writer(s) do not go through a named seam.\n"
            . "This column is the redemption HISTORY: every coupon cap is a count on the table, the\n"
            . "merchant's coupon-usage screen prints the amount and `Api\\DashboardController` returns\n"
            . "the rows whole to the shipped admin app. A writer reading `coupon_info` directly can\n"
            . "record a figure no server ever granted -- a negative one was DRIVEN and stored before\n"
            . "this seam existed. Route it through `RecordedRedemptionAmount::forHistoryRow()`; do\n"
            . "not relax this test.\n" . implode("\n", $offenders));
    }

    public function test_the_redemption_writer_family_has_not_grown_or_shrunk(): void
    {
        foreach (self::REDEMPTION_WRITER_FILES as $file => $expected) {
            $this->assertCount($expected, $this->redemptionAssignmentsIn($file),
                $file . ' no longer holds ' . $expected . ' `$UserCoupon->amount` writer(s). A new '
                . 'one is a new place this money figure can come from; a vanished one means the '
                . 'count above is stale and the case before this one is measuring less than it says.');
        }
    }

    /**
     * THE POPULATION IS "EVERY FILE THAT TOUCHES THE MODEL OR THE TABLE", not "every file under
     * `app/`" — and the walk reaches `packages/workdo/` for a measured reason:
     * `Campaigns/.../CampaignsPaymentService.php` already imports `App\Models\UserCoupon` and
     * instantiates it nowhere, so a vendor upgrade turns it into a writer with no first-party diff.
     * Every touching file must be classified here: a writer with its count, or a non-writer with a
     * reason. An unclassified one fails, which is how a file that JOINS the family announces itself.
     */
    private const REDEMPTION_TOUCHING_NON_WRITERS = [
        /*
         * `PlanUserCoupon` IS NOT THIS MODEL, and ten files were nearly declared here on a raw
         * `grep UserCoupon` that matched inside that longer name. `\bUserCoupon\b` does not match
         * inside `PlanUserCoupon` (the preceding character is a word character), and the needle
         * must survive comment-stripping -- which is why this seam's own file is absent: it names
         * the table only in prose.
         */
        'app/Models/UserCoupon.php' => 'the model itself',
        'app/Models/PlanCoupon.php'
            => 'a PLATFORM coupon that relates `hasMany(UserCoupon::class)` -- a real '
             . 'reference to this model, unlike the `PlanUserCoupon` files above; it writes nothing',
        'app/Models/Coupon.php' => 'counts redemptions for the caps; writes nothing',
        'app/DataTables/UserCouponDataTable.php' => 'PRINTS the amount on the merchant screen; read-only',
        'app/Services/CouponRedemptionGuard.php' => 'counts under a lock before the recorder writes',
        'app/Http/Controllers/CouponController.php' => 'merchant coupon screens; shows the data table',
        'app/Http/Controllers/Api/ApiController.php' => 'storefront checkout; delegates the write to the recorder',
        'app/Http/Controllers/Api/DashboardController.php' => 'RETURNS the rows whole to the admin app; read-only',
        'app/Http/Middleware/BulkDeleteTenantGuard.php' => 'maps the slug to the model for DELETION',
        'app/Console/Commands/CouponDuplicateRedemptionReport.php' => 'reports duplicates; reads',
        /*
         * SIX PLAN GATEWAYS THAT IMPORT THIS MODEL AND USE THE OTHER ONE. Each has
         * `use App\Models\UserCoupon;` and writes `new PlanUserCoupon()` into a local called
         * `$userCoupon` -- the PLATFORM table, a different tenant dimension. They are listed for
         * the same reason as the vendored campaign service: the import is already there, so a
         * future edit can start writing this column with no new `use` line to notice.
         */
        'app/Http/Controllers/CashfreeController.php' => 'imports the model, writes PlanUserCoupon',
        'app/Http/Controllers/MidtransController.php' => 'imports the model, writes PlanUserCoupon',
        'app/Http/Controllers/PaypalPaymentController.php' => 'imports the model, writes PlanUserCoupon',
        'app/Http/Controllers/SkrillPaymentController.php'
            => 'imports the model, writes PlanUserCoupon. Its one `->amount =` is `$skill->amount`, '
             . 'a Skrill payment object -- the control case below.',
        'app/Http/Controllers/XenditPaymentController.php' => 'imports the model, writes PlanUserCoupon',
        'app/Http/Controllers/YookassaController.php' => 'imports the model, writes PlanUserCoupon',
        'packages/workdo/BulkDelete/src/app/Http/Controllers/BulkDeleteController.php' => 'vendored deletion map',
        'packages/workdo/Campaigns/src/app/Services/CampaignsPaymentService.php'
            => 'vendored: IMPORTS the model and instantiates it nowhere. Its one `->amount =` is '
             . '`$skill->amount`, a Skrill payment object. Declared so a vendor upgrade that starts '
             . 'writing the column fires this census instead of passing it.',
    ];

    /** Gateway files that touch the model only to write it are in REDEMPTION_WRITER_FILES. */
    private function redemptionTouchingFiles(): array
    {
        $root = dirname(__DIR__, 3);
        $found = [];

        foreach (['app', 'packages/workdo'] as $tree) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $tree));

            foreach ($it as $file) {
                /*
                 * `.blade.php` ALSO HAS THE EXTENSION `php`, and the PHP comment stripper eats a
                 * whole Blade file -- which `StripsSourceComments` refuses rather than returning
                 * empty, so this was a red run and not a silent free pass. Views are excluded
                 * because this census is about WRITERS; a view that printed the column would be a
                 * read.
                 */
                if ($file->isDir()
                    || $file->getExtension() !== 'php'
                    || str_ends_with($file->getFilename(), '.blade.php')) {
                    continue;
                }

                $relative = $tree . explode('/' . $tree, $file->getPathname(), 2)[1];

                /*
                 * RAW FIRST, AND NOT ONLY FOR SPEED: `BulkDelete/src/routes/api.php` is a ZERO-BYTE
                 * file, and `sourceWithoutComments()` refuses a source that strips to nothing --
                 * correctly, since a stripper that eats a file turns every absence assertion into a
                 * free pass. A file that cannot contain the needle is skipped before it is stripped.
                 */
                $raw = (string) file_get_contents($file->getPathname());

                if (! str_contains($raw, 'UserCoupon') && ! str_contains($raw, 'user_coupons')) {
                    continue;
                }

                $code = $this->sourceWithoutComments($relative);

                /* The needle must survive comment-stripping: prose ABOUT the column is not a use. */
                if (preg_match('/\bUserCoupon\b/', $code)
                    || preg_match('/[\x27"]user_coupons[\x27"]/', $code)) {
                    $found[] = $relative;
                }
            }
        }

        sort($found);

        return $found;
    }

    public function test_every_file_touching_the_redemption_table_is_classified(): void
    {
        $declared = array_merge(
            array_keys(self::REDEMPTION_WRITER_FILES),
            [self::RECORDER],
            array_keys(self::REDEMPTION_TOUCHING_NON_WRITERS),
        );
        sort($declared);

        $touching = $this->redemptionTouchingFiles();

        $this->assertSame([], array_values(array_diff($touching, $declared)),
            'a file touches `UserCoupon` or `user_coupons` and this census does not classify it: '
            . implode(', ', array_diff($touching, $declared)) . '. Classify it as a writer (with '
            . 'its count, routed through a named seam) or as a touching non-writer (with the '
            . 'reason). A census that does not know a file exists states nothing about it.');

        $this->assertSame([], array_values(array_diff($declared, $touching)),
            'this census declares a file that no longer touches the model or the table: '
            . implode(', ', array_diff($declared, $touching)) . '. A stale exemption is how an '
            . 'exemption becomes dead code -- which is exactly what the path-based exemption for '
            . 'the recorder was, under the variable-name recogniser this case replaced.');
    }

    public function test_no_touching_non_writer_has_become_a_writer(): void
    {
        foreach (self::REDEMPTION_TOUCHING_NON_WRITERS as $file => $reason) {
            $this->assertSame([], $this->redemptionAssignmentsIn($file),
                $file . ' now writes `user_coupons.amount`, and it was declared a non-writer '
                . 'because: ' . $reason . '. Route the write through '
                . '`RecordedRedemptionAmount::forHistoryRow()` and move the file into '
                . 'REDEMPTION_WRITER_FILES with its count.');
        }
    }

    /**
     * THE DETECTOR'S OWN BLINDNESS IS FALSIFIABLE. Each spelling is driven against a fixture, so a
     * future reader can see which ones this census can see rather than taking the list on trust.
     */
    public function test_the_recogniser_finds_every_spelling_of_a_write(): void
    {
        $fixtures = [
            'the shipped spelling' => '$UserCoupon = new UserCoupon(); $UserCoupon->amount = 1;',
            'a lower-cased local' => '$userCoupon = new UserCoupon(); $userCoupon->amount = 1;',
            'a differently named local' => '$redemption = new UserCoupon(); $redemption->amount = 1;',
            'a static create' => "UserCoupon::create(['amount' => 1]);",
            'forceFill' => "\$uc = new UserCoupon(); \$uc->forceFill(['amount' => 1]);",
            'a raw table insert' => "DB::table('user_coupons')->insert(['amount' => 1]);",
        ];

        foreach ($fixtures as $what => $code) {
            $bound = $this->userCouponVariablesIn($code);
            $seen = $bound !== [] && preg_match('/\$(\w+)->amount\s*=/', $code)
                || preg_match('/UserCoupon::(?:create|updateOrCreate|insert|firstOrCreate)\s*\(/', $code)
                || preg_match('/\bDB::table\(\s*[\x27"]user_coupons[\x27"]\s*\)/', $code)
                || ($bound !== [] && preg_match('/->(?:fill|forceFill)\s*\(/', $code));

            $this->assertTrue((bool) $seen,
                'the recogniser cannot see ' . $what . ': ' . $code . '. A spelling it cannot see '
                . 'is a writer it states nothing about, which is the trap this case exists to '
                . 'close -- a dangerous-spellings list wearing a safe-set costume.');
        }
    }

    public function test_a_variable_that_is_not_a_redemption_row_is_not_counted(): void
    {
        $this->assertSame([], $this->userCouponVariablesIn('$skill->amount = 1;'),
            'the control: `$skill->amount` is a Skrill payment object and is live in '
            . '`PaymentService`, `SkrillPaymentController` and the vendored '
            . '`CampaignsPaymentService`. A recogniser that counted it would report three writers '
            . 'that do not exist, and the next reader would "route" a payment amount through a '
            . 'coupon seam.');
    }

    public function test_an_unestablished_redemption_figure_keeps_the_recorded_discount(): void
    {
        $this->assertSame(12.5, RecordedRedemptionAmount::forHistoryRow(null, 12.5),
            'COMPATIBILITY. On the branches where no `coupon_code` is posted there is no server '
            . 'figure to carry, and the recorded discount is the client echoing what '
            . '`apply_coupon()` returned. Blanking it would erase a real give-away from the '
            . 'merchant screen and the admin app, which the ruling reserves.');
    }

    public function test_a_server_redemption_figure_beats_the_recorded_one(): void
    {
        $this->assertSame(9.0, RecordedRedemptionAmount::forHistoryRow(9.0, 999.0),
            'the server figure wins wherever the handler established one -- the same precedence as '
            . 'the column above, and the reason the payload cannot inflate a redemption on any '
            . 'path that calls `apply_coupon()`.');
    }

    public function test_a_negative_redemption_amount_is_floored_on_both_arms(): void
    {
        $this->assertSame(0.0, RecordedRedemptionAmount::forHistoryRow(null, -500.0),
            'THE CORRECTION. A posted `-500` was stored as the store giving away -500: the server '
            . 'arm floored and the payload arm did not. Driven by '
            . '`RecordedCouponTotalProvenanceTest::test_a_negative_posted_discount_is_not_recorded_as_a_negative_give_away`.');

        $this->assertSame(0.0, RecordedRedemptionAmount::forHistoryRow(-3.0, 10.0),
            'and the server arm keeps its own floor, so the two arms cannot drift apart again.');
    }

    // ═══════════════════════ `order_coupon_details.coupon_discount_amount` — the legacy sibling

    /**
     * THE SIBLING COLUMN: A DISPOSITION CENSUS, NOT A SINGLE-MECHANISM ONE.
     *
     * WHY THE COLUMN IS CENSUSED AT ALL. Flooring `user_coupons.amount` and not this one made two
     * stored columns of ONE order disagree, and `/analytics` read the unfloored one, because
     * `CouponRedemption::for()` sums `COALESCE(applied_discount_amount, coupon_discount_amount)` and
     * `applied_discount_amount` is NULL on exactly the branches the payload arm fires on.
     *
     * WHY IT STATES TWO ANSWERS RATHER THAN DEMANDING ONE. There really are two, by an integrator's
     * decision of 2026-12-13 after this census measured the ground: `RecordedCouponFigure::
     * discountAmount()` DERIVES the figure at the 2 `PaymentController::whatsapp()` sites (closing a
     * forged 99999, which a sign floor cannot catch), and the other 15 writers across nine files
     * still take the caller's figure and are FLOORED. An earlier instruction to floor all 17 rested
     * on the premise that the derivation covered the column; this census measured it at 2 of 17 and
     * the premise was withdrawn. A census asserting one mechanism everywhere would have had to be
     * wrong about one half or the other, so it asserts WHERE THE COLUMN STANDS -- and reds on an
     * eighteenth writer, on a floor wrapped around a derived figure, and on a floor removed from any
     * of the 15.
     *
     * RECOGNITION needs no variable binding here: `coupon_discount_amount` is a unique column name,
     * so matching the NAME already keys on the model. That is why `coupon_final_amount`'s census
     * above never had the blindness the redemption one did.
     *
     * **AND THE COMMENT-STRIPPING IS NOT HYGIENE, IT IS LOAD-BEARING TWICE OVER -- MEASURED, BOTH
     * TIMES, ON THIS VERY COLUMN AND ON THE SAME DAY.** `CLAUDE.md` §3 records that a census reading
     * comments can be satisfied or broken by prose ABOUT the thing it measures, and this column
     * produced two fresh instances within one hour: a raw grep over the integrated tree read
     * `coupon_discount_amount = 99999` as a seventeenth WRITER when it was the integrator's own
     * docblock recording the forged figure, and a verification count read this seam's name as a
     * seventeenth FLOORED site when it was the note explaining why lane A's two are not floored.
     * Both readings were off by one in opposite directions, and both would have reached a report. Use
     * {@see sourceWithoutComments()} for every count on this column, including a throwaway check --
     * each instance here was in a throwaway check.
     */
    private const LEGACY_DISCOUNT_DISPOSITION = [
        //                                                        floored  derived
        'app/Services/PaymentService.php'                      => [2, 0],
        'app/Http/Controllers/PaymentController.php'            => [2, 2],
        'app/Http/Controllers/AuthorizeNetPaymnetController.php' => [2, 0],
        'app/Http/Controllers/PayUPaymentController.php'        => [1, 0],
        'app/Http/Controllers/NMIPayController.php'             => [2, 0],
        'app/Http/Controllers/KhaltiPaymnetController.php'      => [2, 0],
        'app/Http/Controllers/EasebuzzController.php'           => [2, 0],
        'app/Http/Controllers/PaiementProPaymentController.php' => [1, 0],
        'app/Http/Controllers/CinetPayController.php'           => [1, 0],
    ];

    /** @return list<string> every `coupon_discount_amount =` right-hand side in the file */
    private function legacyDiscountAssignmentsIn(string $relativePath): array
    {
        $code = $this->sourceWithoutComments($relativePath);

        preg_match_all('/coupon_discount_amount\s*=\s*(.{0,140})/s', $code, $matches);

        return array_map(
            static fn (string $rhs): string => trim((string) preg_replace('/\s+/', ' ', $rhs)),
            $matches[1]
        );
    }

    private function isFloored(string $rhs): bool
    {
        return str_starts_with($rhs, '\App\Support\Commerce\RecordedRedemptionAmount::forLegacyDiscountColumn(')
            || str_starts_with($rhs, 'RecordedRedemptionAmount::forLegacyDiscountColumn(');
    }

    /**
     * A site lane A governs: either its derivation, or -- on a tree where that change has not landed
     * -- the underived form it replaces. Both are accepted deliberately; see the case below.
     */
    private function isLaneAsTerritory(string $rhs): bool
    {
        return str_contains($rhs, 'RecordedCouponFigure::discountAmount(')
            || (bool) preg_match('/^\$coupon_data\[.coupon_discount_amount.\] \?\? 0/', $rhs);
    }

    public function test_the_legacy_discount_column_disposition_holds_at_every_site(): void
    {
        $findings = [];
        $totals = ['floored' => 0, 'derived' => 0];

        foreach (self::LEGACY_DISCOUNT_DISPOSITION as $file => [$expectFloored, $expectDerived]) {
            $floored = 0;
            $derived = 0;

            foreach ($this->legacyDiscountAssignmentsIn($file) as $rhs) {
                if ($this->isFloored($rhs)) {
                    $floored++;
                } elseif ($this->isLaneAsTerritory($rhs)) {
                    $derived++;
                } else {
                    $findings[] = $file . '  UNGOVERNED  ' . substr($rhs, 0, 90);
                }
            }

            if ($floored !== $expectFloored || $derived !== $expectDerived) {
                $findings[] = sprintf('%s  declared %d floored / %d derived, measured %d / %d',
                    $file, $expectFloored, $expectDerived, $floored, $derived);
            }

            $totals['floored'] += $floored;
            $totals['derived'] += $derived;
        }

        $this->assertSame([], $findings,
            "the disposition of `order_coupon_details.coupon_discount_amount` has moved.\n"
            . "THIS CENSUS STATES WHERE THE COLUMN STANDS, IT DOES NOT ASSERT ONE MECHANISM\n"
            . "EVERYWHERE, and that is deliberate: there are two, by an integrator's decision of\n"
            . "2026-12-13. The 15 writers that still take the caller's figure are FLOORED through\n"
            . "`RecordedRedemptionAmount::forLegacyDiscountColumn()` (sign and finiteness only -- the\n"
            . "source is reserved by owner ruling and re-sourcing it is the implementation the owner\n"
            . "rejected). The 2 inside `PaymentController::whatsapp()` are DERIVED by\n"
            . "`RecordedCouponFigure::discountAmount()`, and must NOT be floored: wrapping a derived\n"
            . "figure in a sign floor is a second seam over a closed one.\n" . implode("\n", $findings));

        $this->assertSame(['floored' => 15, 'derived' => 2], $totals,
            'the 17 sites no longer split 15 / 2.');
    }

    public function test_no_site_outside_the_disposition_writes_the_column(): void
    {
        $root = dirname(__DIR__, 3);
        $found = [];

        foreach (['app', 'packages/workdo'] as $tree) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $tree));

            foreach ($it as $file) {
                if ($file->isDir()
                    || $file->getExtension() !== 'php'
                    || str_ends_with($file->getFilename(), '.blade.php')) {
                    continue;
                }

                $relative = $tree . explode('/' . $tree, $file->getPathname(), 2)[1];
                $raw = (string) file_get_contents($file->getPathname());

                if (! str_contains($raw, 'coupon_discount_amount')) {
                    continue;
                }

                if ($this->legacyDiscountAssignmentsIn($relative) !== []) {
                    $found[] = $relative;
                }
            }
        }

        sort($found);
        $declared = array_keys(self::LEGACY_DISCOUNT_DISPOSITION);
        $declared[] = self::RECORDER;    // writes its own caller-derived parameter, `<= 0` records nothing
        sort($declared);

        $this->assertSame($declared, $found,
            'the set of files writing `coupon_discount_amount` is not the set this census disposes '
            . 'of. An EIGHTEENTH writer is what this assertion exists to catch, and the walk reaches '
            . '`packages/workdo/` because the vendored campaign service already imports '
            . '`OrderCouponDetail`, so a vendor upgrade can join the family with no first-party diff.');
    }

    public function test_the_legacy_seam_corrects_the_sign_and_the_finiteness_and_nothing_else(): void
    {
        $this->assertSame(12.5, RecordedRedemptionAmount::forLegacyDiscountColumn(12.5),
            'an honest figure is returned unchanged: the column is not re-sourced, derived or '
            . 'zeroed, which the owner reserved in terms.');

        $this->assertSame(1.0E+308, RecordedRedemptionAmount::forLegacyDiscountColumn('1e308'),
            'a large FINITE figure too -- the limb below excludes non-finite values, not large ones.');

        $this->assertSame(0.0, RecordedRedemptionAmount::forLegacyDiscountColumn(-500.0),
            'the posted negative -- the only input an honest path cannot produce -- is floored. A '
            . 'negative is nonsense under BOTH readings of what this column means (a rate and money '
            . 'alike), which is why the floor can land while that question is still open on the '
            . 'financial review pack.');

        $this->assertSame(0.0, RecordedRedemptionAmount::forLegacyDiscountColumn('1e999'),
            'and INF, which `max(0.0, …)` alone passes through: this is the arm that casts request '
            . 'bytes, and `json_decode(\'{"coupon_discount_amount":1e999}\', true)` yields a real '
            . 'float(INF) with no string route at all.');

        $this->assertSame(0.0, RecordedRedemptionAmount::forLegacyDiscountColumn(NAN),
            'NAN as a control, not by `max()`\'s argument order: `max(NAN, 0.0)` is NAN.');

        $this->assertSame(0.0, RecordedRedemptionAmount::forLegacyDiscountColumn(null),
            'the `?? 0` each writer already applied is preserved for a missing key.');
    }
}
