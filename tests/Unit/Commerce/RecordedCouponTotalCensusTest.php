<?php

namespace Tests\Unit\Commerce;

use App\Support\Commerce\RecordedCouponTotal;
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
}
