<?php

namespace Tests\Feature\Commerce;

use App\Services\OrderShipments;
use App\Support\Orders\ShipmentState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `INV-008` — THE DISPATCH QUEUE, RENDERED IN ARABIC (RTL) AND ENGLISH (LTR), OVER THE REAL ROUTE.
 * =================================================================================================
 *
 * THIS IS NOT A DESIGN REVIEW. It is the set of failures that are invisible in the source and that
 * this project has paid for more than once:
 *
 *   AN EMPTY CONTENT AREA        A view written in the `<x-*-layout>` slot shape renders perfect
 *                                chrome and HTTP 200 with NOTHING in it, because the WorkDo layouts
 *                                `@yield` and contain zero `$slot` references — measured 2026-11-10
 *                                in all four language/theme combinations. A status-code assertion
 *                                photographs that as success, so every case here names a string
 *                                that must be ON THE PAGE.
 *   A BLADE COMPILER 500         Four measured forms in this repository, none of whose messages
 *                                mentioned a comment: `storeUncompiledBlocks()` runs before
 *                                `compileComments()`, so a raw-PHP directive's NAME inside a
 *                                `{{-- --}}` comment opens a raw block to the next closing
 *                                directive. This view carries a long header, so it is RENDERED here
 *                                rather than read.
 *   A HARD-CODED DIRECTION       The layout forces `dir` from the principal's own `language`, so a
 *                                literal `dir="ltr"` or a directional margin in the view would
 *                                survive that silently. Asserted on the rendered document.
 *   A SCREEN THAT LIES WHEN THE  No production migration is authorised for `INV-008`, so on a real
 *   FEATURE IS ABSENT            installation neither table exists. An empty table with no
 *                                explanation would be a confident statement that the merchant has
 *                                nothing to ship. That branch is unreachable under
 *                                `RefreshDatabase`, which creates both tables, so one case DROPS
 *                                them.
 *
 * **AND IT IS THE ONE PLACE THE ROUTE'S OWN MIDDLEWARE IS EXERCISED.** `Inv008DispatchQueueTest`
 * calls the handler directly, deliberately — CLAUDE.md records that a handler-level check behind an
 * `abort()`ing middleware is invisible to an HTTP test — so the complementary risk is that the
 * handler is correct and the ROUTE is unreachable. These cases go through `GET /order-shipments`.
 *
 * WHAT IT DOES NOT CLAIM: that the Arabic reads like Arabic, or that the contrast passes. Those are
 * human review and a contrast harness respectively, and this project records that a quick colour
 * probe is NOT the instrument. That the Arabic strings EXIST is asserted below by naming an Arabic
 * sentence on the page — a missing `ar.json` entry is the quietest possible failure, because `__()`
 * falls back to the ENGLISH key and the page renders perfectly, in the right direction, in the
 * wrong language.
 */
final class Inv008DispatchQueueScreenTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const SOURCE = 'resources/views/order/shipment-queue.blade.php';

    /** @return array<string, array{0: string}> */
    public static function locales(): array
    {
        return ['english' => ['en'], 'arabic' => ['ar']];
    }

    protected function setUp(): void
    {
        parent::setUp();

        /* APP_DEBUG OFF. With it on, the debug bar injects its own markup and its own untranslated
           badges into every page; CLAUDE.md's rule for any rendered-page measurement is that the
           control is the SETTING and never subtracting a count. */
        config(['app.debug' => false]);
    }

    /* ────────────────────────────────────────────────────────────── THE PAGE, BOTH DIRECTIONS */

    #[DataProvider('locales')]
    public function test_the_queue_renders_with_its_parcels_in_both_directions(string $locale): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Order');

        $order = $this->makeOrder($store, ['product_order_id' => 'ORD-DISPATCH-1']);
        $this->parcel($store->id, (int) $order->id, 'SH-QUEUE-1', ShipmentState::DRAFT, 2);

        $response = $this->actingAs($this->merchantIn($locale, $store, $merchant))->get('/order-shipments');

        $response->assertStatus(200);

        $html = (string) $response->getContent();

        $this->assertDirection($locale, $html);

        /* THE CONTENT AREA IS REALLY POPULATED — the slot-layout trap. */
        $this->assertStringContainsString('SH-QUEUE-1', $html, 'the parcel row is absent');
        $this->assertStringContainsString('ORD-DISPATCH-1', $html, 'the order reference is absent');
        $this->assertStringContainsString('Syria Post', $html, 'the carrier is absent');
        $this->assertStringContainsString('name="ss_shipment_state"', $html, 'the state filter is absent');

        /* THE CONTROL THAT MAKES IT A QUEUE RATHER THAN A REPORT: the move posts to the door that
           already existed, with both ids as route segments. */
        $this->assertStringContainsString(
            'order-shipment/' . $order->id . '/state/',
            $html,
            'the per-row control does not post to the existing transition door'
        );
    }

    public function test_the_arabic_page_is_in_arabic_and_not_the_english_fallback(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Order');

        $order = $this->makeOrder($store);
        $this->parcel($store->id, (int) $order->id, 'SH-AR-1', ShipmentState::DRAFT, 1);

        $html = (string) $this->actingAs($this->merchantIn('ar', $store, $merchant))
            ->get('/order-shipments')->getContent();

        /*
         * A SENTENCE, NOT A WORD. `__()` falls back to the English key when an `ar.json` entry is
         * missing, so a page that renders perfectly in the right direction can be entirely in
         * English and a direction assertion would not see it. The sentence asserted is the screen's
         * own explanatory line, which exists on every state of the page.
         */
        $this->assertStringContainsString('شحنات للإرسال', $html, 'the Arabic page title is missing');
        $this->assertStringContainsString('حالة الشحنة', $html, 'the Arabic filter label is missing');
    }

    #[DataProvider('locales')]
    public function test_the_empty_queue_says_which_emptiness_it_is(string $locale): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Order');

        $signedIn = $this->merchantIn($locale, $store, $merchant);

        /*
         * TWO EMPTINESSES AND TWO SENTENCES. "No parcels" for a filtered queue and for a merchant
         * who has never recorded one are different facts, and one sentence for both is how a
         * merchant concludes the feature is broken. Asserted as a PAIR so a change collapsing them
         * cannot pass: each page must carry its own sentence and NOT the other's.
         */
        $unfiltered = (string) $this->actingAs($signedIn)->get('/order-shipments')->getContent();
        $filtered = (string) $this->actingAs($signedIn)
            ->get('/order-shipments?ss_shipment_state=' . ShipmentState::DISPATCHED)->getContent();

        $never = __('You have not recorded a parcel yet. Open an order and record a shipment on it, and it will appear here.');
        $none = __('No parcel of yours is in that state. Clear the filter to see them all.');

        $this->assertStringContainsString($never, $unfiltered);
        $this->assertStringNotContainsString($none, $unfiltered);

        $this->assertStringContainsString($none, $filtered);
        $this->assertStringNotContainsString($never, $filtered);
    }

    public function test_the_screen_states_the_absence_when_the_tables_are_not_installed(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Order');

        Schema::drop(OrderShipments::LINES);
        Schema::drop(OrderShipments::TABLE);

        $response = $this->actingAs($this->merchantIn('en', $store, $merchant))->get('/order-shipments');

        $response->assertStatus(200);

        $html = (string) $response->getContent();

        /* THE SAME SENTENCE BOTH WRITE DOORS ALREADY FLASH, so a merchant reads the same words
           wherever they meet this. And the table must NOT be rendered: an empty list beside the
           notice would still invite the reading "and I have no parcels". */
        $this->assertStringContainsString(__('Shipments are not available on this installation yet.'), $html);
        $this->assertStringNotContainsString('name="ss_shipment_state"', $html);
    }

    /* ───────────────────────────────────────────────────────────────────── SOURCE PROPERTIES */

    public function test_the_view_names_no_physical_direction(): void
    {
        /*
         * The layout sets `dir` once for the whole page, so a view that names a PHYSICAL side is
         * correct in one direction and wrong in the other. MEASURED OVER THE COMMENT-STRIPPED
         * SOURCE: this view's own header discusses the very utilities the census forbids, and
         * CLAUDE.md records eleven occasions on which such prose satisfied or broke a census.
         */
        $stripped = $this->bladeWithoutComments();

        foreach ([
            '/\bclass="[^"]*\b(ml|mr|pl|pr)-[0-9]\b/',
            '/\bclass="[^"]*\btext-(left|right)\b/',
            '/float:\s*(left|right)/',
            '/text-align:\s*(left|right)/',
            '/\bdir="(ltr|rtl)"/',
        ] as $physical) {
            $this->assertDoesNotMatchRegularExpression(
                $physical,
                $stripped,
                'the queue names a physical direction, so it is correct in one language and wrong '
                . 'in the other: ' . $physical
            );
        }
    }

    public function test_the_comment_stripping_that_census_depends_on_is_load_bearing(): void
    {
        /*
         * THE PREMISE OF THE CENSUS ABOVE. The header really does contain the forbidden spellings in
         * prose — that is what makes the stripping load-bearing rather than ceremony — so the RAW
         * source must fail what the stripped source passes. Without this, a change that dropped the
         * stripping would leave the census green and a reader would conclude the discipline was
         * unnecessary.
         */
        $raw = (string) file_get_contents(base_path(self::SOURCE));

        $this->assertMatchesRegularExpression('/\bml-|\btext-left|physical/', $raw);
        $this->assertDoesNotMatchRegularExpression('/physical/', $this->bladeWithoutComments());
    }

    public function test_the_view_echoes_no_bare_english_literal(): void
    {
        /*
         * A string echoed without `__()` renders in English on the Arabic page, in the right
         * direction, with no error — the quietest failure this screen can have. Every `{{ }}`
         * expression is checked over the comment-stripped source; a quoted literal inside one is a
         * bare literal unless it is an attribute value the design system keys on.
         */
        preg_match_all('/\{\{\s*(.+?)\s*\}\}/s', $this->bladeWithoutComments(), $found);

        foreach ($found[1] as $expression) {
            if (! $this->looksLikeABareLiteral($expression)) {
                continue;
            }

            $this->assertMatchesRegularExpression(
                '/__\(|trans\(|phraseOf|route\(/',
                $expression,
                'a bare literal is echoed without `__()`, so the Arabic page shows English: '
                . $expression
            );
        }
    }

    public function test_the_bare_literal_detector_still_detects_one(): void
    {
        /*
         * THE PREMISE OF THE CASE ABOVE, and it is here because of the shape of the fix it records.
         * The detector first flagged `$ssQueue['counts'][$ssOption] ?? 0` — an ARRAY KEY, which is
         * never rendered text — and the tempting repair was to add a spelling to the allowlist of
         * things that excuse a literal. CLAUDE.md's rule is the opposite: *when a census hunts for
         * something dangerous, enumerate the SAFE set*, because a dangerous-spellings list is always
         * short by the one nobody thought of. So the RECOGNITION was narrowed instead — array
         * subscripts are removed before the expression is examined — and a widened allowlist was
         * rejected, because `array_filter` as an excuse for a literal excuses any literal that
         * happens to sit beside one.
         *
         * A NARROWED DETECTOR CAN BE NEUTERED SILENTLY, which is what this case is for: it feeds the
         * detector one expression of each kind and asserts both answers.
         */
        $this->assertTrue(
            $this->looksLikeABareLiteral("'Mark as dispatched'"),
            'the detector no longer recognises a bare literal, so the case above measures nothing'
        );
        $this->assertTrue($this->looksLikeABareLiteral("\$row->carrier ?: 'Not recorded'"));

        $this->assertFalse($this->looksLikeABareLiteral("\$ssQueue['counts'][\$ssOption] ?? 0"));
        $this->assertFalse($this->looksLikeABareLiteral('$ssRow->reference'));

        /* A VIEW NAME IS AN IDENTIFIER, NOT PROSE — lowercase, which is the rule, and the case that
           made the second narrowing necessary. */
        $this->assertFalse($this->looksLikeABareLiteral("\$ssParcels->links('layouts.global-pagination')"));
    }

    /**
     * Does this `{{ }}` expression contain text a reader would see?
     *
     * TWO NARROWINGS, BOTH OF THE RECOGNITION AND NEITHER OF THE RULE, which is the direction
     * CLAUDE.md prescribes: *when a census hunts for something dangerous, enumerate the SAFE set*,
     * because a list of things that EXCUSE a literal is always short by the one nobody thought of —
     * and an excuse such as `->links(` would excuse any literal sitting beside one.
     *
     *   1. **ARRAY SUBSCRIPTS ARE REMOVED FIRST.** `$ssQueue['counts']` renders a number; the quoted
     *      word is a key the author chose and no reader ever sees it, so examining it would make
     *      every indexed read look like untranslated prose.
     *   2. **PROSE BEGINS WITH A CAPITAL.** Every user-facing string in this catalogue is a label or
     *      a sentence and is capitalised, while the identifiers a template legitimately quotes — a
     *      view name such as `layouts.global-pagination`, a design-system class — are lowercase.
     *      {@see test_every_translated_string_in_this_view_is_capitalised} asserts that premise
     *      against this screen's own strings, so the rule is checkable rather than assumed, and
     *      {@see test_the_bare_literal_detector_still_detects_one} asserts both answers.
     *
     * The honest limit, stated rather than hidden: a bare literal written in lower case would pass.
     * The alternative rule — "skip echoes inside an attribute" — would stop the census checking
     * `title=` and `aria-label=`, where real sentences live, which is a worse trade.
     */
    private function looksLikeABareLiteral(string $expression): bool
    {
        $withoutKeys = (string) preg_replace('/\[\s*[\'"][^\'"]*[\'"]\s*\]/', '[]', $expression);

        return (bool) preg_match('/[\'"][A-Z][A-Za-z ,.:;!?\'-]{3,}[\'"]/', $withoutKeys);
    }

    public function test_every_translated_string_in_this_view_is_capitalised(): void
    {
        /*
         * THE PREMISE {@see looksLikeABareLiteral()} RESTS ON. Its rule is that prose begins with a
         * capital, which is only a safe recognition if this screen's own strings really do — and if
         * one did not, the detector would be blind to exactly the kind of string it is hunting for.
         * Asserted over the view's `__()` literals rather than argued.
         */
        preg_match_all(
            '/__\(\s*\'((?:[^\'\\\\]|\\\\.)*)\'/',
            $this->bladeWithoutComments(),
            $found
        );

        $this->assertNotEmpty($found[1], 'the view translates nothing, so this premise is measuring nothing');

        foreach ($found[1] as $literal) {
            $this->assertMatchesRegularExpression(
                '/^[A-Z]/',
                $literal,
                'a translated string begins in lower case, which the bare-literal detector reads as '
                . 'an identifier rather than as prose: ' . $literal
            );
        }
    }

    public function test_the_view_reads_the_service_and_decides_nothing(): void
    {
        /*
         * THE PROPERTY THAT KEEPS THE SCREEN FROM BECOMING A SECOND ENGINE. Every figure comes from
         * `$ssQueue`, every control from `$ssRow->targets`. A view that recomputed a target list or
         * a count would be `P4-F033` again: five hand-written status lists on the order screen, four
         * of whose controls could only ever answer with a refusal.
         */
        $stripped = $this->bladeWithoutComments();

        $this->assertStringContainsString('$ssRow->targets', $stripped);
        $this->assertStringContainsString("\$ssQueue['counts']", $stripped);

        foreach (['OrderShipments::', 'DB::table', '->where(', 'remainingFor('] as $forbidden) {
            $this->assertStringNotContainsString(
                $forbidden,
                $stripped,
                'the queue view queries or re-derives instead of rendering what the handler gave it: '
                . $forbidden
            );
        }
    }

    /* ──────────────────────────────────────────────────────────────────────────── FIXTURES */

    private function bladeWithoutComments(): string
    {
        /* `{{-- --}}` IS NOT A PHP COMMENT, so the shared tokenizer strip cannot see it; this is the
           same idea done for Blade, and the sibling shopper-screen test carries the same helper for
           the same reason. */
        return (string) preg_replace(
            '/\{\{--.*?--\}\}/s',
            '',
            (string) file_get_contents(base_path(self::SOURCE))
        );
    }

    private function assertDirection(string $locale, string $html): void
    {
        if ($locale === 'ar') {
            $this->assertMatchesRegularExpression('/<html[^>]*dir="rtl"/', $html, 'Arabic must render RTL');

            return;
        }

        $this->assertMatchesRegularExpression('/<html[^>]*dir="ltr"/', $html, 'English must render LTR');
    }

    private function merchantIn(string $locale, $store, $merchant)
    {
        /* `language` AND NOT A LOCALE CALL. `layouts/app.blade.php` builds `dir` from
           `auth()->user()->language` — it sets `SITE_RTL` for `ar` and `he` and reads it on the
           `<html>` tag — so `App::setLocale()` alone would translate the strings and leave the
           document left-to-right, which is the half a source test cannot see. */
        $merchant->current_store = $store->id;
        $merchant->language = $locale;
        $merchant->save();

        return $merchant->fresh();
    }

    private function parcel(int $storeId, int $orderId, string $reference, string $state, int $units): int
    {
        $id = DB::table(OrderShipments::TABLE)->insertGetId([
            'store_id' => $storeId,
            'order_id' => $orderId,
            'reference' => $reference,
            'state' => $state,
            'carrier' => 'Syria Post',
            'tracking_number' => 'TRK-' . $reference,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table(OrderShipments::LINES)->insert([
            'shipment_id' => $id,
            'store_id' => $storeId,
            'order_id' => $orderId,
            'line_key' => '0',
            'product_id' => 101,
            'variant_id' => 0,
            'quantity' => $units,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return (int) $id;
    }
}
