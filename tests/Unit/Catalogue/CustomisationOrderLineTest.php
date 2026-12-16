<?php

namespace Tests\Unit\Catalogue;

use App\Support\Catalogue\CustomisationOrderLine;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `PRD-004` — READING ONE ORDER LINE'S PERSONALISATION BACK, WITH NO DATABASE AT ALL.
 * =================================================================================================
 *
 *     PRD-004  حفظ خيارات التخصيص والسعر في سجل الطلب.
 *              Store the customisation choice and its price in the order record
 *
 * **NO DATABASE, AND THAT IS MEASURED RATHER THAN DECLARED.** The three order and basket screens
 * read `orders.product_json`, which can name a product that has since been deleted and — S19 — a
 * product belonging to another tenant, so a catalogue lookup from a line is forbidden here;
 * `resources/views/order/view.blade.php` records exactly that as a measured cross-tenant read.
 * {@see test_the_reader_issues_no_query()} drives every public method with the QUERY LOG ON and
 * asserts the log is empty, which a source census cannot do — a lazily-resolved relation is
 * invisible to a grep. The source scan beside it is the second half: it catches a path this file
 * does not happen to drive.
 *
 * `Tests\TestCase` (so a container exists for `__()`) and NO `RefreshDatabase`: the point is that
 * nothing here needs a schema, and a migrated database would hide a query behind a result.
 *
 * -------------------------------------------------------------------------------------------------
 * THE FOUR SHAPES THE SAME LINE ARRIVES IN, WHICH IS WHY `read()` ASKS RATHER THAN ASSUMES
 * -------------------------------------------------------------------------------------------------
 *
 * `product_json` is decoded as an ARRAY by the merchant order screen (`json_decode(..., true)`),
 * as OBJECTS by the storefront's basket partials (`$response->data->product_list`, i.e.
 * `json_decode(json_encode(...))`), and a nested value can survive a round trip as a JSON STRING.
 * A reader that assumed one shape would work on one screen and silently render nothing on the
 * next — an absence that looks exactly like "this shopper asked for nothing special", which is the
 * failure this class exists to avoid. All four are driven below.
 *
 * -------------------------------------------------------------------------------------------------
 * AN ABSENCE IS NEVER A CLAIM
 * -------------------------------------------------------------------------------------------------
 *
 * Every order placed before this feature has no `customisation` key, and must be left UNMARKED
 * rather than described as having no options — the same rule `SaleAvailability::lineWasBackorder()`
 * and `BundleOrderLine` follow for their own keys.
 */
class CustomisationOrderLineTest extends TestCase
{
    /** @return array<string, mixed> one order line carrying these answers */
    private function line(array $answers): array
    {
        return [
            'product_id' => 7,
            'name' => 'Blue mug',
            'qty' => 1,
            CustomisationOrderLine::KEY => $answers,
        ];
    }

    private function answer(string $label, string $value, string $type = 'text', string $path = ''): array
    {
        return ['label' => $label, 'type' => $type, 'value' => $value, 'file_path' => $path];
    }

    // =============================================================================================
    // the four shapes
    // =============================================================================================

    #[Test]
    public function test_an_array_line_is_read(): void
    {
        $entries = CustomisationOrderLine::on($this->line([$this->answer('Engraving', 'For Dad')]));

        /* `PRICE-003`: the fifth key, defaulted for a line answered before the column existed --
           which is the shape `$this->answer()` builds, so this case also covers that arm. */
        $this->assertSame([[
            'label' => 'Engraving',
            'type' => 'text',
            'value' => 'For Dad',
            'file_path' => '',
            'surcharge' => '0.00',
        ]], $entries);
    }

    /**
     * `PRICE-003` — A RECORDED AMOUNT IS READ BACK, AND IT IS NOT RE-DERIVED.
     *
     * `surchargeOn()` multiplies the per-unit snapshot by the line's quantity and nothing else: the
     * two cart readers already added the amount into `final_price` before the order was written, so
     * a surface that re-derived it would double-count the DISPLAY on every personalised order while
     * the bill stayed right -- the harder half of that defect to notice.
     */
    #[Test]
    public function test_a_recorded_amount_is_read_back_and_multiplied_by_the_lines_quantity(): void
    {
        $answer = $this->answer('Engraving', 'For Dad');
        $answer['surcharge'] = '7.50';

        $line = $this->line([$answer]);

        $this->assertSame('7.50', CustomisationOrderLine::on($line)[0]['surcharge']);
        $this->assertSame('7.50', CustomisationOrderLine::surchargePerUnitOn($line));

        $line['qty'] = 3;

        $this->assertSame('22.50', CustomisationOrderLine::surchargeOn($line),
            'a line of three engravings must carry three charges: the snapshot is per UNIT.');

        /* A line that was never personalised carries nothing, which is every order before today. */
        $this->assertSame('0.00', CustomisationOrderLine::surchargeOn($this->line([])));
    }

    #[Test]
    public function test_an_object_line_with_object_entries_is_read(): void
    {
        // What the basket partials get: json_decode(json_encode($payload)) with no `true`.
        $line = json_decode(json_encode($this->line([$this->answer('Engraving', 'For Dad')])));

        $this->assertIsObject($line, 'premise: the fixture is not the object shape this case is about');

        $this->assertSame('For Dad', CustomisationOrderLine::on($line)[0]['value']);
    }

    #[Test]
    public function test_a_key_that_survived_a_round_trip_as_a_json_string_is_read(): void
    {
        $line = $this->line([]);
        $line[CustomisationOrderLine::KEY] = json_encode([$this->answer('Glaze', 'Red', 'colour')]);

        $entries = CustomisationOrderLine::on($line);

        $this->assertCount(1, $entries, 'a nested value re-encoded as a JSON string rendered as an '
            . 'absence, which reads to a merchant as "nothing special was asked for"');
        $this->assertSame('Red', $entries[0]['value']);
        $this->assertSame('colour', $entries[0]['type']);
    }

    #[Test]
    public function test_a_mixed_shape_line_is_read_entry_by_entry(): void
    {
        $line = $this->line([
            $this->answer('Engraving', 'For Dad'),
            (object) $this->answer('Glaze', 'Red', 'colour'),
        ]);

        $this->assertSame(['For Dad', 'Red'], array_column(CustomisationOrderLine::on($line), 'value'));
    }

    // =============================================================================================
    // absence is never a claim
    // =============================================================================================

    #[Test]
    public function test_a_line_from_before_this_feature_is_unmarked(): void
    {
        $line = ['product_id' => 7, 'name' => 'Blue mug', 'qty' => 1];

        $this->assertSame([], CustomisationOrderLine::on($line));
        $this->assertFalse(CustomisationOrderLine::has($line));
        $this->assertSame('', CustomisationOrderLine::sentence($line));
    }

    #[Test]
    public function test_an_ordinary_line_of_a_personalised_store_is_unmarked(): void
    {
        $this->assertSame([], CustomisationOrderLine::on($this->line([])));
        $this->assertFalse(CustomisationOrderLine::has($this->line([])));
    }

    #[Test]
    public function test_a_value_that_does_not_parse_is_an_absence_and_not_an_error(): void
    {
        foreach (['not json at all', '"a bare string"', '17', 'null'] as $broken) {
            $line = $this->line([]);
            $line[CustomisationOrderLine::KEY] = $broken;

            $this->assertSame([], CustomisationOrderLine::on($line), $broken);
        }
    }

    #[Test]
    public function test_an_entry_that_is_not_a_label_and_value_pair_is_dropped(): void
    {
        $line = $this->line([
            ['value' => 'For Dad'],                 // no label: nothing to call it
            ['label' => 'Engraving'],               // answered nothing at all
            $this->answer('Glaze', '   '),          // whitespace is not an answer
            $this->answer('   ', 'orphaned'),       // a blank label is no label
            'a bare string',
            $this->answer('Engraving', 'For Dad'),  // the control
        ]);

        $entries = CustomisationOrderLine::on($line);

        $this->assertCount(1, $entries, 'a field the shopper left blank was printed as an answer. '
            . 'Its label alone reads as "they chose nothing for this".');
        $this->assertSame('Engraving', $entries[0]['label']);
    }

    #[Test]
    public function test_a_line_that_is_not_a_carrier_at_all_is_an_absence(): void
    {
        foreach ([null, 'a string', 17, 1.5, true, []] as $notALine) {
            $this->assertSame([], CustomisationOrderLine::on($notALine), var_export($notALine, true));
        }
    }

    // =============================================================================================
    // the one-line presentation
    // =============================================================================================

    #[Test]
    public function test_the_sentence_names_each_field_and_its_answer(): void
    {
        $line = $this->line([
            $this->answer('Engraving', 'For Dad'),
            $this->answer('Glaze', 'Red', 'colour'),
        ]);

        $this->assertSame('Engraving: For Dad · Glaze: Red', CustomisationOrderLine::sentence($line));
    }

    #[Test]
    public function test_the_sentence_names_an_upload_and_never_prints_its_path(): void
    {
        $line = $this->line([
            $this->answer('Artwork', '', 'file', 'upload/customisation/9/secret-brief.pdf'),
        ]);

        $sentence = CustomisationOrderLine::sentence($line);

        $this->assertStringContainsString('Artwork', $sentence);
        $this->assertStringNotContainsString('upload/', $sentence,
            'a shopper-facing surface printed an internal storage path. It teaches them nothing '
            . 'and nothing shopper-facing in this codebase has ever printed one.');
        $this->assertStringNotContainsString('secret-brief', $sentence);
    }

    #[Test]
    public function test_the_separator_is_the_callers_to_choose(): void
    {
        $line = $this->line([
            $this->answer('Engraving', 'For Dad'),
            $this->answer('Glaze', 'Red'),
        ]);

        $this->assertSame('Engraving: For Dad | Glaze: Red',
            CustomisationOrderLine::sentence($line, ' | '));
    }

    #[Test]
    public function test_the_merchants_own_wording_is_printed_verbatim(): void
    {
        // An Arabic store's field, which `__()` would hand to an English lookup and print as a key.
        $line = $this->line([$this->answer('نقش الاسم', 'إلى أبي')]);

        $this->assertSame('نقش الاسم: إلى أبي', CustomisationOrderLine::sentence($line));
    }

    // =============================================================================================
    // the property the whole class rests on
    // =============================================================================================

    #[Test]
    public function test_the_reader_issues_no_query(): void
    {
        $line = $this->line([
            $this->answer('Engraving', 'For Dad'),
            $this->answer('Artwork', '', 'file', 'upload/customisation/9/brief.pdf'),
        ]);

        DB::connection()->flushQueryLog();
        DB::connection()->enableQueryLog();

        CustomisationOrderLine::on($line);
        CustomisationOrderLine::has($line);
        CustomisationOrderLine::sentence($line);
        CustomisationOrderLine::on(json_decode(json_encode($line)));

        $queries = DB::connection()->getQueryLog();

        DB::connection()->disableQueryLog();

        $this->assertSame([], array_column($queries, 'query'),
            'the order-line reader reached for the database. `product_json` can name a product of '
            . 'another tenant (S19) and `order/view.blade.php` records a catalogue lookup from an '
            . 'order line as a measured cross-tenant read.');
    }

    #[Test]
    public function test_the_readers_source_names_no_query_builder_either(): void
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/app/Support/Catalogue/CustomisationOrderLine.php');

        $this->assertIsString($source);

        $stripped = implode('', array_map(
            static fn ($token) => is_array($token)
                ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token[1])
                : $token,
            token_get_all($source)
        ));

        foreach (['DB::', '::query(', '::find(', '::where(', 'Model', 'Eloquent'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $stripped,
                'the order-line reader\'s source names ' . $forbidden . '. The query-log case '
                . 'beside this only sees the paths it drives; this one covers the rest.');
        }
    }
}
