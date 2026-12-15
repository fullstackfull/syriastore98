<?php

namespace Tests\Feature\Commerce;

use App\Services\HistoricalTaxOverchargeReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `GAP-143` (a) — THE HISTORICAL IMPACT ASSESSMENT IS READ-ONLY, AND BOTH WORDS ARE ASSERTED.
 * =================================================================================================
 *
 * Owner ruling `docs/development/OWNER-RULINGS-2026-12-03.md` §1: *"Do not rewrite historical
 * financial records, captured amounts, VAT disclosures or refunds automatically. Prepare a read-only
 * impact assessment and a separately authorized remediation proposal. No retrospective refunds or
 * production data changes are authorized."*
 *
 * A DOCBLOCK SAYING "THIS CLASS WRITES NOTHING" IS NOT EVIDENCE, and in this project a sentence of
 * prose in a comment is actively dangerous: a census that reads comments can be satisfied by prose
 * about the thing it measures (`CLAUDE.md`, eight measured instances). So the no-write property is
 * asserted TWICE, in two different ways, because each misses what the other catches:
 *
 *   BY SOURCE, comment-stripped — catches a write that is never reached on the paths a test drives.
 *   BEHAVIOURALLY, by counting the connection's write statements — catches a write introduced
 *   through a name the source census did not think of, which is the safe-set lesson applied to
 *   itself.
 *
 * The rest of the file is about the DISPOSITIONS: that a row whose components cannot state an
 * excess is flagged rather than estimated, which is the difference between an assessment and a
 * guess.
 */
class HistoricalTaxOverchargeReportTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private $store;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        $merchant = $this->makeMerchant();
        $this->store = $this->makeStore($merchant, ['default_language' => 'en']);
    }

    /**
     * One raw `orders` row, written with `DB::table()` so no model event, no observer and no cache
     * stands between the fixture and what the report reads.
     *
     * @param  array<string,mixed>  $overrides
     */
    private function order(array $overrides = []): int
    {
        return (int) DB::table('orders')->insertGetId(array_merge([
            'product_order_id' => 'HIST-' . random_int(100000, 999999),
            'order_date' => '2026-06-01 10:00:00',
            'customer_id' => 0,
            'is_guest' => 0,
            'product_id' => '1',
            'product_json' => '{}',
            'product_price' => 220.00,
            'tax_price' => 22.00,
            'delivery_price' => 25.00,
            'coupon_price' => 0,
            'return_price' => 0,
            'final_price' => 267.00,
            'payment_type' => 'cod',
            'payment_status' => 'Paid',
            'store_id' => $this->store->id,
            'order_source' => 'storefront',
            'currency_code' => 'USD',
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    }

    /** @param array<string,string> $options */
    private function taxOptions(array $options): void
    {
        foreach ($options as $name => $value) {
            DB::table('tax_options')->insert([
                'name' => $name, 'value' => $value, 'store_id' => $this->store->id,
                'created_by' => $this->store->created_by, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function report(): array
    {
        return (new HistoricalTaxOverchargeReport())->forStore($this->store->id);
    }

    // =============================================================================================
    //  1. READ-ONLY, ASSERTED TWO WAYS
    // =============================================================================================

    /**
     * BY SOURCE. The forbidden names are a closed list and the list is the point of the test, so it
     * is stated here rather than inferred: a future write introduced under one of these names fails
     * this case even if no test drives the line.
     *
     * COMMENT-STRIPPED, because the class's own docblock contains the sentence
     * *"no `update`, `insert`, `delete`, `upsert`, `increment`, `decrement`, `save` or `delete()`"* —
     * i.e. every forbidden name, in prose, in the file. A naive census over the raw source reports
     * EIGHT violations against a class that performs none, which is the census-reads-comments trap
     * arriving in the test written to avoid it.
     */
    public function test_the_report_class_contains_no_write_in_its_source(): void
    {
        $relative = 'app/Services/HistoricalTaxOverchargeReport.php';
        $this->assertFileExists(base_path($relative), 'premise: the report class exists');

        /* `sourceWithoutComments()` takes a path RELATIVE TO THE ROOT and reads the file itself —
           it computes the root rather than resolving it through the container, so a plain
           `TestCase` can use it. Handing it the file's CONTENT makes it try to read that content
           as a path, which is how the first version of this case failed. */
        $source = $this->sourceWithoutComments($relative);
        $raw = (string) file_get_contents(base_path($relative));

        $forbidden = [
            '->update(', '->insert(', '->insertGetId(', '->updateOrInsert(', '->upsert(',
            '->delete(', '->truncate(', '->increment(', '->decrement(', '->save(',
            '->forceDelete(', 'DB::statement(', 'DB::unprepared(', 'DB::insert(', 'DB::update(',
            'DB::delete(', '::create(', 'dispatch(', 'Mail::', 'Http::',
        ];

        $found = [];

        foreach ($forbidden as $needle) {
            if (str_contains($source, $needle)) {
                $found[] = $needle;
            }
        }

        $this->assertSame([], $found,
            'THE READ-ONLY ASSESSMENT CONTAINS A WRITE, which owner ruling §1 forbids outright: '
            . implode(', ', $found));

        /*
         * AND THE PREMISE IN THE OTHER DIRECTION, so this case cannot pass because the stripper
         * returned an empty string or because the class stopped reading anything.
         */
        $this->assertStringContainsString("DB::table('orders')", $source,
            'premise: the comment-stripped source still contains the read, so the stripper did not '
            . 'eat the file and this assertion is about real code');

        $this->assertStringContainsString('no `update`, `insert`', $raw,
            'premise: the RAW source does contain the forbidden names in prose. If this fails the '
            . 'comment-stripping above is no longer load-bearing and the case has stopped testing '
            . 'what it claims to.');
    }

    /**
     * BEHAVIOURALLY. Every statement the connection executes during a full run is recorded, and the
     * run must issue only reads.
     *
     * This is the half a source census cannot give: a write reached through a helper, a relation or
     * a name nobody listed. `CLAUDE.md`: *"when a census hunts for something dangerous, enumerate
     * the safe set instead"* — here the safe set is the SQL verb, and anything that is not a
     * `select` or a `pragma` fails.
     */
    public function test_a_full_run_issues_no_write_statement(): void
    {
        $this->taxOptions(['price_type' => 'exclusive', 'shop_price' => 'exclusive']);
        $this->order();
        $this->order(['tax_price' => 0, 'final_price' => 245.00]);
        $this->order(['coupon_price' => 50.00, 'final_price' => 217.00]);
        $this->order(['is_guest' => 1]);
        $this->order(['return_price' => 10.00]);
        $this->order(['final_price' => 999.00]);

        $statements = [];
        DB::listen(static function ($query) use (&$statements): void {
            $statements[] = $query->sql;
        });

        $report = $this->report();

        $this->assertSame(6, $report['orders_read'], 'premise: the run really read the six rows');
        $this->assertNotSame([], $statements, 'premise: the run issued statements at all');

        $writes = array_values(array_filter($statements, static function (string $sql): bool {
            $verb = strtolower(strtok(ltrim($sql), " \n\t("));

            return ! in_array($verb, ['select', 'pragma'], true);
        }));

        $this->assertSame([], $writes,
            'THE READ-ONLY ASSESSMENT EXECUTED A NON-SELECT STATEMENT: ' . implode(' | ', $writes));
    }

    /** And the rows are untouched after a run — the same question asked of the data rather than the SQL. */
    public function test_the_orders_are_byte_identical_after_a_run(): void
    {
        $this->taxOptions(['price_type' => 'exclusive', 'shop_price' => 'exclusive']);
        $this->order();
        $this->order(['coupon_price' => 50.00, 'final_price' => 217.00]);

        $before = DB::table('orders')->orderBy('id')->get()->toJson();

        $this->report();

        $this->assertSame($before, DB::table('orders')->orderBy('id')->get()->toJson(),
            'a row changed during a read-only assessment');
    }

    // =============================================================================================
    //  2. THE IDENTITY, AND THE ROWS IT REFUSES TO STATE
    // =============================================================================================

    /**
     * THE CLEAN CASE: the excess is the figure the row already carries.
     *
     * The reference fixture as the shipped checkout wrote it — 220.00 + 22.00 + 25.00 = 267.00 —
     * against the owner's ruled 245.00.
     */
    public function test_a_clean_row_states_its_excess_as_the_recorded_tax(): void
    {
        $this->taxOptions(['price_type' => 'exclusive', 'shop_price' => 'exclusive']);
        $id = $this->order();

        $report = $this->report();
        $row = $report['orders'][0];

        $this->assertSame($id, $row['order_id'], 'premise: this is the row that was seeded');
        $this->assertTrue($row['reconciles'], 'premise: the shipped row DOES reconcile — that is '
            . 'the whole trap this finding records');

        $this->assertSame(HistoricalTaxOverchargeReport::EXCESS_IS_RECORDED_TAX, $row['disposition']);
        $this->assertSame(22.00, $row['excess']);
        $this->assertSame(245.00, $row['total_if_corrected'],
            'the corrected total is the owner\'s ruled figure for this fixture');

        $this->assertSame(22.00, $report['stated_excess_total']);
        $this->assertSame(1, $report['rows_with_a_stated_excess']);
    }

    /**
     * A ROW WITH NO RECORDED TAX HAS NO EXPOSURE, and it is the overwhelming majority: every store
     * that never configured a tax band.
     */
    public function test_a_row_with_no_recorded_tax_states_no_excess(): void
    {
        $this->taxOptions(['price_type' => 'exclusive', 'shop_price' => 'exclusive']);
        $this->order(['tax_price' => 0, 'final_price' => 245.00]);

        $report = $this->report();

        $this->assertSame(HistoricalTaxOverchargeReport::NO_TAX_RECORDED,
            $report['orders'][0]['disposition']);
        $this->assertNull($report['orders'][0]['excess'], 'and it contributes no figure');
        $this->assertSame(0.0, $report['stated_excess_total']);
    }

    /**
     * A GUEST ORDER ON AN INCLUSIVE STORE WAS ALREADY CHARGED CORRECTLY (`GAP-1392`), so quoting its
     * `tax_price` as an overcharge would be a FALSE CLAIM — the one error in this report that would
     * cost a merchant money rather than merely omit a figure.
     */
    public function test_a_guest_order_on_an_inclusive_store_is_not_called_an_overcharge(): void
    {
        $this->taxOptions([
            'price_type' => 'inclusive', 'shop_price' => 'including', 'checkout_price' => 'including',
        ]);
        $this->order([
            'is_guest' => 1, 'product_price' => 200.00, 'tax_price' => 18.18, 'final_price' => 225.00,
        ]);

        $report = $this->report();

        $this->assertTrue($report['prices_inclusively'], 'premise: the store prices inclusively');
        $this->assertSame(HistoricalTaxOverchargeReport::GUEST_INCLUSIVE_ALREADY_CORRECT,
            $report['orders'][0]['disposition']);
        $this->assertNull($report['orders'][0]['excess']);
    }

    /** AND THE SIGNED-IN TWIN OF THAT ROW IS AN OVERCHARGE, which is what makes the distinction real. */
    public function test_the_signed_in_twin_of_that_row_is_an_overcharge(): void
    {
        $this->taxOptions([
            'price_type' => 'inclusive', 'shop_price' => 'including', 'checkout_price' => 'including',
        ]);
        $this->order([
            'is_guest' => 0, 'product_price' => 200.00, 'tax_price' => 18.18, 'final_price' => 243.18,
        ]);

        $report = $this->report();

        $this->assertSame(HistoricalTaxOverchargeReport::EXCESS_IS_RECORDED_TAX,
            $report['orders'][0]['disposition']);
        $this->assertSame(18.18, $report['orders'][0]['excess']);
        $this->assertSame(225.00, $report['orders'][0]['total_if_corrected']);
    }

    /**
     * A DISCOUNTED, RETURNED OR UNRECONCILABLE ROW IS FLAGGED FOR A HUMAN AND STATES NOTHING.
     *
     * Driven as one case over four rows because the point is the ORDERING of the dispositions, which
     * is load-bearing: a row can both carry a discount and fail to reconcile, and "a discount
     * changes the base" is the more useful thing to tell a human than "the components do not add
     * up".
     */
    public function test_rows_whose_components_cannot_state_an_excess_are_flagged_not_estimated(): void
    {
        $this->taxOptions(['price_type' => 'exclusive', 'shop_price' => 'exclusive']);

        $coupon = $this->order(['coupon_price' => 50.00, 'final_price' => 217.00]);
        $return = $this->order(['return_price' => 10.00]);
        $broken = $this->order(['final_price' => 999.00]);
        $both = $this->order(['coupon_price' => 50.00, 'final_price' => 999.00]);

        $byId = [];

        foreach ($this->report()['orders'] as $row) {
            $byId[$row['order_id']] = $row;
        }

        $this->assertSame(HistoricalTaxOverchargeReport::DISCOUNT_PRESENT,
            $byId[$coupon]['disposition']);
        $this->assertSame(HistoricalTaxOverchargeReport::RETURN_PRESENT,
            $byId[$return]['disposition']);
        $this->assertSame(HistoricalTaxOverchargeReport::DOES_NOT_RECONCILE,
            $byId[$broken]['disposition']);
        $this->assertSame(HistoricalTaxOverchargeReport::DISCOUNT_PRESENT,
            $byId[$both]['disposition'],
            'a row that is both discounted AND unreconcilable is reported as discounted: the '
            . 'ordering of the dispositions is deliberate and this pins it');

        foreach ([$coupon, $return, $broken, $both] as $id) {
            $this->assertNull($byId[$id]['excess'], 'order ' . $id . ' must state no excess');
            $this->assertNull($byId[$id]['total_if_corrected'],
                'and no corrected total either: a money column a reader sees before the '
                . 'disposition column must not carry a figure with no basis');
        }

        $this->assertSame(0.0, $this->report()['stated_excess_total'],
            'not one flagged row contributed to the total');
    }

    /**
     * THE REPORT IS SCOPED TO THE STORE IT IS HANDED, which is the ONLY tenant check there is:
     * `Order` carries no global scope (`CLAUDE.md`'s scoped-models table), so a missing predicate
     * here would read every tenant's orders.
     */
    public function test_the_report_reads_only_the_store_it_is_handed(): void
    {
        $this->taxOptions(['price_type' => 'exclusive', 'shop_price' => 'exclusive']);
        $mine = $this->order();

        $otherStore = $this->makeStore($this->makeMerchant());
        $theirs = (int) DB::table('orders')->insertGetId([
            'product_order_id' => 'OTHER-1', 'order_date' => '2026-06-01 10:00:00',
            'customer_id' => 0, 'is_guest' => 0, 'product_id' => '1', 'product_json' => '{}',
            'product_price' => 500.00, 'tax_price' => 50.00, 'delivery_price' => 0,
            'coupon_price' => 0, 'return_price' => 0, 'final_price' => 550.00,
            'payment_type' => 'cod', 'payment_status' => 'Paid', 'store_id' => $otherStore->id,
            'order_source' => 'storefront', 'currency_code' => 'USD',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $report = $this->report();
        $ids = array_map(static fn (array $r): int => $r['order_id'], $report['orders']);

        $this->assertSame([$mine], $ids,
            'the assessment read another store\'s orders. `Order` is not in `scoped_models`, so '
            . 'the `where(store_id)` is the only thing standing between this report and every '
            . 'tenant\'s ledger. Other store\'s row was ' . $theirs);
        $this->assertSame(22.00, $report['stated_excess_total'],
            'and the 50.00 of another tenant\'s tax is not in the total');
    }

    /**
     * A TOTAL THAT SPANS CURRENCIES SAYS SO. A sum across currencies is not money, and a reader of a
     * spreadsheet will add the column anyway unless the report names the problem.
     */
    public function test_the_currencies_the_total_spans_are_reported(): void
    {
        $this->taxOptions(['price_type' => 'exclusive', 'shop_price' => 'exclusive']);
        $this->order();
        $this->order(['currency_code' => 'SYP']);

        $report = $this->report();

        $this->assertSame(44.00, $report['stated_excess_total']);
        $this->assertEqualsCanonicalizing(['USD', 'SYP'], $report['currencies'],
            'both currencies the stated total spans must be named');
    }
}
