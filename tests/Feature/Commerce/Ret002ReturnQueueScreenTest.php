<?php

namespace Tests\Feature\Commerce;

use App\Services\RefundPolicy;
use App\Services\ReturnInspection;
use App\Support\Orders\ReturnInspectionQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `RET-002` — THE RETURNS WORKLIST, RENDERED IN ARABIC (RTL) AND ENGLISH (LTR), OVER THE REAL ROUTE.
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
 *                                directive. The FOURTH form produces no error at all — a directive
 *                                compiles wherever it appears, a JavaScript `//` comment inside
 *                                `<script>` included — and this screen HAS a script block, so it is
 *                                RENDERED here rather than read.
 *   A HARD-CODED DIRECTION       The layout forces `dir` from the principal's own `language`, so a
 *                                literal `dir="ltr"` or a directional margin in the view would
 *                                survive that silently. Asserted on the rendered document.
 *   A SCREEN THAT LIES WHEN THE  No production migration is authorised for `RET-002`, so on a real
 *   FEATURE IS ABSENT            installation `order_return_inspections` does not exist. An empty
 *                                worklist with no explanation would be a confident statement that
 *                                the merchant has nothing to inspect. That branch is unreachable
 *                                under `RefreshDatabase`, so one case DROPS the table.
 *
 * **AND IT IS THE ONE PLACE THE ROUTE'S OWN MIDDLEWARE IS EXERCISED.**
 * `Ret002ReturnInspectionQueueTest` calls the handler directly, deliberately — CLAUDE.md records
 * that a handler-level check behind an `abort()`ing middleware is invisible to an HTTP test — so the
 * complementary risk is that the handler is correct and the ROUTE is unreachable. These cases go
 * through `GET /order-return-queue`.
 *
 * WHAT IT DOES NOT CLAIM: that the Arabic reads like Arabic, or that the contrast passes. Those are
 * human review and a contrast harness respectively, and this project records that a quick colour
 * probe is NOT the instrument. That the Arabic strings EXIST is asserted below by naming an Arabic
 * sentence on the page — a missing `ar.json` entry is the quietest possible failure, because `__()`
 * falls back to the ENGLISH key and the page renders perfectly, in the right direction, in the
 * wrong language.
 */
final class Ret002ReturnQueueScreenTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const SOURCE = 'resources/views/order/return-queue.blade.php';

    private const PATH = '/order-return-queue';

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
    public function test_the_worklist_renders_with_its_returned_lines_in_both_directions(string $locale): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Order');

        $order = $this->returnedOrder($store, [
            'product_order_id' => 'ORD-RETURN-1',
            'return_status' => ReturnInspectionQueue::RETURN_REQUESTED,
        ]);

        $response = $this->actingAs($this->merchantIn($locale, $store, $merchant))->get(self::PATH);

        $response->assertStatus(200);

        $html = (string) $response->getContent();

        $this->assertDirection($locale, $html);

        /* THE CONTENT AREA IS REALLY POPULATED — the slot-layout trap. */
        $this->assertStringContainsString('ORD-RETURN-1', $html, 'the order reference is absent');
        $this->assertStringContainsString('Returned Line', $html, 'the returned item is absent');
        $this->assertStringContainsString('name="ss_return_state"', $html, 'the state filter is absent');

        /*
         * THE CONTROL THAT MAKES IT A WORKLIST RATHER THAN A REPORT: it posts to the door that
         * already existed. Asserted as the route the page names and the ids it carries, so a screen
         * that grew a writer of its own would fail here rather than quietly work.
         */
        $this->assertStringContainsString('order-return-inspection', $html, 'the inspection door is not reachable from the page');
        $this->assertStringContainsString('data-order-id="' . $order->id . '"', $html);
        $this->assertStringContainsString('data-product-id="101"', $html);
        $this->assertStringContainsString('data-variant-id="0"', $html);

        /* AND THE VERDICT VOCABULARY IS THE DOOR'S OWN, so the page cannot offer one it refuses. */
        foreach (array_keys(ReturnInspection::VERDICTS) as $verdict) {
            $this->assertStringContainsString('value="' . $verdict . '"', $html, 'the page omits the verdict ' . $verdict);
        }
    }

    public function test_the_arabic_page_is_in_arabic_and_not_the_english_fallback(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Order');

        $this->returnedOrder($store, ['return_status' => ReturnInspectionQueue::RETURN_REQUESTED]);

        $html = (string) $this->actingAs($this->merchantIn('ar', $store, $merchant))
            ->get(self::PATH)->getContent();

        /*
         * A SENTENCE, NOT A WORD. `__()` falls back to the English key when an `ar.json` entry is
         * missing, so a page that renders perfectly in the right direction can be entirely in
         * English and a direction assertion would not see it.
         */
        $this->assertStringContainsString('مرتجعات بانتظار الفحص', $html, 'the Arabic page title is missing');
        $this->assertStringContainsString('حالة الإرجاع', $html, 'the Arabic filter label is missing');
        $this->assertStringContainsString('بانتظار الفحص', $html, 'the Arabic condition badge is missing');
    }

    #[DataProvider('locales')]
    public function test_the_page_says_whether_an_uninspected_line_is_held_out_of_stock(string $locale): void
    {
        /*
         * THE SAME TABLE MEANS TWO DIFFERENT THINGS DEPENDING ON ONE SETTING, and the screen must
         * say which — with `REQUIRE_INSPECTION` on, every awaiting row is stock the merchant cannot
         * sell. Asserted as a PAIR so a change collapsing the two notices into one cannot pass:
         * each page must carry its own sentence and NOT the other's.
         */
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Order');
        $this->returnedOrder($store, ['return_status' => ReturnInspectionQueue::RETURN_REQUESTED]);

        $signedIn = $this->merchantIn($locale, $store, $merchant);

        /*
         * `__($key, [], $locale)` AND NOT A BARE `__($key)`, AND THIS IS A MEASURED TRAP RATHER
         * THAN STYLE. The `themelanguage` middleware sets the application locale during the
         * request and LEAVES IT SET, so a bare `__()` resolves against whatever the last request
         * did: computed BEFORE the first `get()` it answers in English and fails against the Arabic
         * page (which is how this case first ran red), and computed AFTER it answers in Arabic and
         * passes — so the same assertion is true or false depending on the ORDER of two lines, with
         * nothing to say which. Naming the locale makes it order-independent.
         */
        $held = __('This store requires inspection before resale, so an item with no recorded condition is held out of stock until you record one.', [], $locale);
        $free = __('This store does not require inspection before resale, so these items are not being held out of stock. Recording a damaged condition is what keeps one off sale.', [], $locale);

        $off = (string) $this->actingAs($signedIn)->get(self::PATH)->getContent();

        $this->assertStringContainsString($free, $off);
        $this->assertStringNotContainsString($held, $off);

        DB::table('order_refund_settings')->insert([
            'store_id' => $store->id,
            'name' => RefundPolicy::REQUIRE_INSPECTION,
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $on = (string) $this->actingAs($signedIn)->get(self::PATH)->getContent();

        $this->assertStringContainsString($held, $on);
        $this->assertStringNotContainsString($free, $on);
    }

    #[DataProvider('locales')]
    public function test_the_empty_worklist_says_which_emptiness_it_is(string $locale): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Order');

        $signedIn = $this->merchantIn($locale, $store, $merchant);

        /*
         * TWO EMPTINESSES AND TWO SENTENCES. "Nothing to inspect" for a filtered worklist and for a
         * merchant who has never had a return are different facts, and one sentence for both is how
         * a merchant concludes the feature is broken.
         */
        $unfiltered = (string) $this->actingAs($signedIn)->get(self::PATH)->getContent();
        $filtered = (string) $this->actingAs($signedIn)
            ->get(self::PATH . '?ss_return_state=' . ReturnInspectionQueue::RETURN_APPROVED)->getContent();

        /* THE LOCALE IS NAMED HERE FOR THE SAME REASON, even though this pair happened to pass:
           these two lines sit AFTER the requests, so a bare `__()` resolved in the page's language
           by accident of ordering. Moving them above the requests would have reddened the Arabic
           case, which is not a property a census should have. */
        $never = __('You have nothing to inspect. When a shopper asks to send an item back, that order will appear here.', [], $locale);
        $none = __('No order of yours is in that return state. Clear the filter to see them all.', [], $locale);

        $this->assertStringContainsString($never, $unfiltered);
        $this->assertStringNotContainsString($none, $unfiltered);

        $this->assertStringContainsString($none, $filtered);
        $this->assertStringNotContainsString($never, $filtered);
    }

    public function test_the_screen_states_the_absence_when_the_table_is_not_installed(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Order');
        $this->returnedOrder($store, ['return_status' => ReturnInspectionQueue::RETURN_REQUESTED]);

        Schema::drop(ReturnInspection::TABLE);

        $response = $this->actingAs($this->merchantIn('en', $store, $merchant))->get(self::PATH);

        $response->assertStatus(200);

        $html = (string) $response->getContent();

        /* AND THE FILTER AND THE CARDS MUST NOT BE RENDERED: an empty list beside the notice would
           still invite the reading "and I have nothing to inspect". */
        $this->assertStringContainsString(
            __('Recording the condition of returned items is not available on this installation yet.'),
            $html
        );
        $this->assertStringNotContainsString('name="ss_return_state"', $html);

        /*
         * THE CONTROL, NOT THE SCRIPT'S SELECTOR. `ss-save-return-condition` is ALSO the class the
         * pushed script queries, so asserting its absence failed against a page that correctly
         * renders no button — the script is pushed unconditionally and binds nothing, which is
         * harmless. The id prefix below exists only on a rendered select, so this says what was
         * meant: no line is offered for inspection.
         */
        $this->assertStringNotContainsString('id="ss-return-condition-', $html);
        $this->assertStringNotContainsString('data-control="ss-return-condition-', $html);
    }

    /* ───────────────────────────────────────────────────────────────────── SOURCE PROPERTIES */

    public function test_the_view_names_no_physical_direction(): void
    {
        /*
         * The layout sets `dir` once for the whole page, so a view that names a PHYSICAL side is
         * correct in one direction and wrong in the other. MEASURED OVER THE COMMENT-STRIPPED
         * SOURCE: this view's own header discusses the very utilities the census forbids, and
         * CLAUDE.md records eight occasions on which such prose satisfied or broke a census.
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
                'the worklist names a physical direction, so it is correct in one language and wrong '
                . 'in the other: ' . $physical
            );
        }
    }

    public function test_the_comment_stripping_that_census_depends_on_is_load_bearing(): void
    {
        /*
         * THE PREMISE OF THE CENSUS ABOVE. The header really does contain the forbidden spellings in
         * prose — that is what makes the stripping load-bearing rather than ceremony — so the RAW
         * source must fail what the stripped source passes.
         */
        $raw = (string) file_get_contents(base_path(self::SOURCE));

        $this->assertMatchesRegularExpression('/\bml-|\btext-left|physical/', $raw);
        $this->assertDoesNotMatchRegularExpression('/physical/', $this->bladeWithoutComments());
    }

    public function test_the_view_echoes_no_bare_english_literal(): void
    {
        /*
         * A string echoed without `__()` renders in English on the Arabic page, in the right
         * direction, with no error — the quietest failure this screen can have.
         */
        preg_match_all('/\{\{\s*(.+?)\s*\}\}/s', $this->bladeWithoutComments(), $found);

        $this->assertNotEmpty($found[1], 'the view echoes nothing, so this census measures nothing');

        foreach ($found[1] as $expression) {
            if (! $this->looksLikeABareLiteral($expression)) {
                continue;
            }

            $this->assertMatchesRegularExpression(
                '/__\(|trans\(|route\(/',
                $expression,
                'a bare literal is echoed without `__()`, so the Arabic page shows English: '
                . $expression
            );
        }
    }

    public function test_the_script_block_echoes_no_bare_english_literal_either(): void
    {
        /*
         * THE HALF A `{{ }}` CENSUS MISSES ON THIS SCREEN, AND IT IS WHERE THE SENTENCES ARE. The
         * dispatch queue had no script block; this one does, because the inspection door answers
         * JSON. A `show_toastr('Error', 'Something went wrong')` written with bare literals would
         * render English inside an Arabic page with no error and no visual clue — and the strings
         * only appear once something has already gone wrong, which is exactly when nobody is
         * looking.
         *
         * The rule is the same and so is the direction: recognise prose, then require `__()`. Here
         * it is applied to every quoted argument of `show_toastr` rather than to `{{ }}`, because
         * in JavaScript the echo is nested INSIDE the quoted literal.
         */
        $script = $this->scriptBlock();

        preg_match_all('/show_toastr\(([^;]*?)\);/s', $script, $calls);

        $this->assertNotEmpty($calls[1], 'the script shows no message, so this census measures nothing');

        foreach ($calls[1] as $arguments) {
            /* The server's own `message` is the preferred source and carries no literal at all;
               only a hard-coded fallback needs translating. */
            foreach (preg_split('/,(?![^(]*\))/', $arguments) ?: [] as $argument) {
                /*
                 * THE SAME RECOGNISER AS THE `{{ }}` CENSUS, which is the whole point: a second
                 * copy drifted immediately. The first version here matched any quoted run of four
                 * letters and flagged `show_toastr`'s THIRD argument — `'error'`, the toastr TYPE,
                 * which is a vocabulary token and not text anybody reads. The repair was NOT an
                 * allowlist for that word (CLAUDE.md: a dangerous-spellings list is always short by
                 * the one nobody thought of, and an excuse spelled `'error'` excuses any literal
                 * beside one) but the shared rule: prose begins with a capital, identifiers do not.
                 */
                if (! $this->looksLikeABareLiteral($argument)) {
                    continue;
                }

                $this->assertMatchesRegularExpression(
                    '/__\(|result\.payload\.message|\bmessage\b/',
                    $argument,
                    'the script shows an untranslated sentence: ' . trim($argument)
                );
            }
        }
    }

    public function test_the_script_shows_the_doors_own_sentence_rather_than_one_of_its_own(): void
    {
        /*
         * ONE SENTENCE PER REFUSAL, FROM THE DOOR. The inspection door authors its own messages for
         * every refusal it has — an unrecognised verdict, an item that is not on the order, a failed
         * write — and `order/refund_details.blade.php` shows them verbatim. If this screen invented
         * its own, the two surfaces would start describing the same refusal differently and a
         * merchant comparing them would not know which to believe. The generic fallbacks are only
         * for a status that carries no authored body.
         */
        $script = $this->scriptBlock();

        $this->assertStringContainsString('result.payload.message', $script);

        foreach ([
            'That item is not on this order.',
            'Choose a condition for the returned item.',
            'The condition could not be recorded. Nothing was changed.',
            'Condition recorded. This item can go back on sale.',
        ] as $doorsOwn) {
            if ($doorsOwn === 'Choose a condition for the returned item.') {
                /* THE ONE EXCEPTION, AND IT IS NOT A REFUSAL FROM THE DOOR: nothing is sent when no
                   verdict is chosen, so there is no server sentence to show and the page must
                   author this one. It is the door's own wording, reused key for key. */
                $this->assertStringContainsString("__('" . $doorsOwn . "')", $script);

                continue;
            }

            $this->assertStringNotContainsString(
                $doorsOwn,
                $script,
                'the script re-states a sentence the door already authors, so the two can drift: '
                . $doorsOwn
            );
        }
    }

    public function test_the_bare_literal_detector_still_detects_one(): void
    {
        /*
         * THE PREMISE OF THE CENSUS ABOVE. The dispatch queue's detector first flagged an ARRAY KEY,
         * which is never rendered text, and the tempting repair was to add a spelling to an
         * allowlist of things that EXCUSE a literal. CLAUDE.md's rule is the opposite: *when a
         * census hunts for something dangerous, enumerate the SAFE set*, because a
         * dangerous-spellings list is always short by the one nobody thought of. So the RECOGNITION
         * was narrowed instead, and a narrowed detector can be neutered silently — which is what
         * this case is for.
         */
        $this->assertTrue(
            $this->looksLikeABareLiteral("'Awaiting inspection'"),
            'the detector no longer recognises a bare literal, so the census above measures nothing'
        );
        $this->assertTrue($this->looksLikeABareLiteral("\$line['name'] ?: 'Not recorded'"));

        $this->assertFalse($this->looksLikeABareLiteral("\$ssLine['product_id']"));
        $this->assertFalse($this->looksLikeABareLiteral('$ssControlId'));
        $this->assertFalse($this->looksLikeABareLiteral("\$ssOrders->links('layouts.global-pagination')"));

        /* AND THE TOASTR TYPE, which is what made the script census flag a correct line: lowercase,
           therefore a vocabulary token rather than prose. */
        $this->assertFalse($this->looksLikeABareLiteral("'error'"));
        $this->assertFalse($this->looksLikeABareLiteral("'success'"));
    }

    /**
     * Does this `{{ }}` expression contain text a reader would see?
     *
     * TWO NARROWINGS, BOTH OF THE RECOGNITION AND NEITHER OF THE RULE, which is the direction
     * CLAUDE.md prescribes: *when a census hunts for something dangerous, enumerate the SAFE set*,
     * because a list of things that EXCUSE a literal is always short by the one nobody thought of —
     * and an excuse such as `->links(` would excuse any literal sitting beside one.
     *
     *   1. **ARRAY SUBSCRIPTS ARE REMOVED FIRST.** `$ssLine['quantity']` renders a number; the
     *      quoted word is a key the author chose and no reader ever sees it.
     *   2. **PROSE BEGINS WITH A CAPITAL.** Every user-facing string in this catalogue is a label or
     *      a sentence and is capitalised, while the identifiers a template legitimately quotes — a
     *      view name such as `layouts.global-pagination` — are lowercase.
     *      {@see test_every_translated_string_in_this_view_is_capitalised} asserts that premise
     *      against this screen's own strings, so the rule is checkable rather than assumed.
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
         * `$ssQueue`, every verdict from `ReturnInspection::VERDICTS`, every condition from the
         * reader's own vocabulary. A view that recomputed a condition or asked the policy itself
         * would be `P4-F033` again: five hand-written status lists on the order screen, four of
         * whose controls could only ever answer with a refusal.
         */
        $stripped = $this->bladeWithoutComments();

        $this->assertStringContainsString("\$ssLine['condition']", $stripped);
        $this->assertStringContainsString("\$ssQueue['inspection_required']", $stripped);
        $this->assertStringContainsString('VERDICTS', $stripped);

        foreach (['DB::table', '->where(', 'forStore(', 'forOrders(', 'RefundPolicy::', 'restockEligibility'] as $forbidden) {
            $this->assertStringNotContainsString(
                $forbidden,
                $stripped,
                'the worklist view queries or re-derives instead of rendering what the handler gave '
                . 'it: ' . $forbidden
            );
        }
    }

    public function test_the_view_prints_no_money_figure(): void
    {
        /*
         * A WORKLIST IS NOT A REFUND SCREEN. `RefundIntegrityService` owns every amount on a return,
         * and a second answer to a money question is `ARCH-002`'s parallel engine — the two disagree
         * the first time a bound moves, and the merchant cannot tell which is right. The reader
         * hands this view no amount at all; this census is what keeps it that way, because adding
         * one would look like a helpful improvement.
         */
        $stripped = $this->bladeWithoutComments();

        foreach ([
            'final_price', 'product_price', 'return_price', 'refund_amount', 'credit',
            'currency', 'price',
        ] as $money) {
            $this->assertStringNotContainsString(
                $money,
                $stripped,
                'the worklist prints a money figure, which makes it a second answer to a question '
                . 'RefundIntegrityService already answers: ' . $money
            );
        }
    }

    /* ──────────────────────────────────────────────────────────────────────────── FIXTURES */

    private function bladeWithoutComments(): string
    {
        /* `{{-- --}}` IS NOT A PHP COMMENT, so the shared tokenizer strip cannot see it; this is the
           same idea done for Blade. */
        return (string) preg_replace(
            '/\{\{--.*?--\}\}/s',
            '',
            (string) file_get_contents(base_path(self::SOURCE))
        );
    }

    /**
     * The view's `<script>` contents, with its JavaScript comments removed.
     *
     * BOTH COMMENT SYNTAXES, because this block carries `/* *\/` prose about the very sentences the
     * censuses above look for — the census-reads-comments trap, in the one place where the comment
     * delimiter is not Blade's.
     */
    private function scriptBlock(): string
    {
        preg_match('/<script>(.*?)<\/script>/s', (string) file_get_contents(base_path(self::SOURCE)), $found);

        $this->assertNotEmpty($found, 'the view has no script block, so two censuses measure nothing');

        return (string) preg_replace(['#/\*.*?\*/#s', '#^\s*//.*$#m'], '', $found[1]);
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

    /** @param array<string, mixed> $attributes */
    private function returnedOrder($store, array $attributes = [])
    {
        return $this->makeOrder($store, $attributes + [
            'return_status' => ReturnInspectionQueue::RETURN_REQUESTED,
            'product_json' => json_encode([
                ['product_id' => 101, 'variant_id' => 0, 'qty' => 2, 'name' => 'Returned Line'],
            ]),
        ]);
    }
}
