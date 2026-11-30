<?php

namespace Tests\Feature\Security;

use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Tests\Support\Security\MinimalRows;
use Tests\TestCase;

/**
 * `GAP-370` / `J43` -- THE FOUR SINKS THE CENSUS FOUND, CLOSED.
 * =================================================================================================
 *
 * `tests/Unit/Security/UnescapedOutputCensusTest` enumerated every unescaped output site in the
 * three rendered view trees and gave each a disposition. Eleven carried disposition `X`: first-party,
 * plain-text input, printed as markup, with no design reason. They are closed here, and this file is
 * the executed evidence for each.
 *
 *   1-2. A SHOPPER'S REVIEW TEXT ON THE STOREFRONT HOME PAGE, in two of the three shipped themes.
 *        `Testimonial::description` is written by a customer through `POST api/{slug}/add-review`
 *        (`ApiController::add_review`) and by the merchant through `Form::textarea` in the panel --
 *        a PLAIN field in both cases, not a rich-text one. `themes/stylique` and `themes/techzonix`
 *        printed it with `{!! !!}`; `themes/greentic` prints the identical column with `{{ }}`,
 *        which is both the evidence that the other two are an accident and the shape of the fix.
 *        `config('theme.active')` is **stylique**, so a store with an empty `theme_id` renders the
 *        affected copy (CLAUDE.md §6).
 *
 *     3. THE STOREFRONT FAQ ANSWER. `front_end/pages/faq.blade.php` printed `$detail->answer` raw
 *        while printing `$detail->question` with `{{ }}` nine lines above it, from the same loop
 *        over the same rows -- and the panel edits both with `Form::textarea`.
 *
 *     4. `ProductVariant::variantlist()` concatenated a `ProductAttribute::name` and a variant
 *        value into `<p><strong>...` with no escaping. Eight views print the result raw: the cart,
 *        the cart sidebar, the checkout list, the order detail, the order-list filter, the refund
 *        page and two vendored `SkipCart` views. The attribute name is merchant- or staff-written
 *        through the panel's attribute screen (which carries `xss`); the readers are shoppers.
 *
 * WHAT THIS IS NOT. None of these four is *caused* by the `xss` middleware and none of them is
 * *prevented* by it: `UnescapedOutputCensusTest::test_the_strip_blocks_none_of_the_payloads_those_
 * surfaces_would_render` executes six payloads that reach the page unchanged today, because the
 * strip deletes only the lowercase words `javascript` and `alert`. Closing them is a precondition
 * of J43, not its subject.
 *
 * HOW THE VIEWS ARE CHECKED. Through the real Blade compiler, not by looking for `{{` in the
 * source: `{{ $x }}` compiles to an echo through `e()` and `{!! $x !!}` to a bare echo, so the
 * compiled output is what the page actually does. `test_the_oracle_can_tell_the_two_apart` is the
 * premise, and both halves of it are asserted so the oracle cannot silently stop working.
 */
final class StorefrontFreeTextEscapingTest extends TestCase
{
    use MinimalRows;
    use RefreshDatabase;

    /**
     * The sites, as `view => the expression that must be escaped`.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function sinks(): array
    {
        return [
            'stylique home, a shopper\'s review' => [
                'themes/stylique/views/main_file.blade.php',
                '$review->description',
            ],
            'techzonix home, a shopper\'s review' => [
                'themes/techzonix/views/main_file.blade.php',
                '$testimonial->description',
            ],
            'the storefront FAQ answer' => [
                'resources/views/front_end/pages/faq.blade.php',
                '$detail->answer',
            ],
        ];
    }

    /**
     * @dataProvider sinks
     */
    public function test_a_storefront_free_text_sink_is_escaped_when_the_view_is_compiled(string $view, string $expression): void
    {
        /*
         * THE RAW FILE, COMMENTS AND ALL, because that is what Blade compiles -- and `compileString`
         * runs `compileComments()` before `compileEchos()`, so a `{!! !!}` written inside a
         * `{{-- --}}` never becomes an echo. Stripping first would measure a different document
         * from the one the page is built from. (The census next door strips, because it reads
         * source TEXT rather than compiler output, and there a comment really is a false positive:
         * it reported an empty expression in `components/ss/chip.blade.php` from a comment
         * explaining that the site was safe.)
         */
        $compiled = Blade::compileString($this->raw($view));

        $this->assertStringContainsString($expression, $compiled,
            "premise: the compiled view does not mention {$expression} at all, so this test is "
            . 'measuring the wrong file or the wrong column');

        $raw = $this->rawEchoesOf($compiled, $expression);

        $this->assertSame([], $raw,
            "{$view} prints {$expression} without escaping it. That column is free text somebody "
            . "typed, and this page is read by shoppers: use {{ }}. themes/greentic prints the same "
            . "value with {{ }} and is the reference.\n  " . implode("\n  ", $raw));
    }

    /** The file as Blade receives it. */
    private function raw(string $view): string
    {
        $path = base_path($view);

        $this->assertFileExists($path, $view . ' is missing');

        return (string) file_get_contents($path);
    }

    /**
     * Every compiled echo of `$expression` that does NOT go through `e()`.
     *
     * Blade compiles `{{ $x }}` to `e($x)` inside an echo and `{!! $x !!}` to the expression alone,
     * so the question is whether each echo mentioning the expression also mentions `e(`. Scoped to
     * the individual echo and not to the whole file, because a file with one escaped echo and one
     * raw echo of the same value would otherwise read as clean -- CLAUDE.md §3's "scope the search
     * to the block too".
     *
     * @return list<string>
     */
    private function rawEchoesOf(string $compiled, string $expression): array
    {
        preg_match_all('/<\?php echo (.*?); \?>/s', $compiled, $echoes);

        $raw = [];

        foreach ($echoes[1] as $echo) {
            if (str_contains($echo, $expression) && ! str_contains($echo, 'e(')) {
                $raw[] = trim(preg_replace('/\s+/', ' ', $echo));
            }
        }

        return $raw;
    }

    /** The premise of the oracle, in both directions. */
    public function test_the_oracle_can_tell_the_two_apart(): void
    {
        $escaped = Blade::compileString('<p>{{ $review->description }}</p>');
        $raw = Blade::compileString('<p>{!! $review->description !!}</p>');

        $this->assertSame([], $this->rawEchoesOf($escaped, '$review->description'),
            'the oracle calls an escaped echo raw');
        $this->assertNotSame([], $this->rawEchoesOf($raw, '$review->description'),
            'the oracle cannot see a raw echo, so every case above passes for the wrong reason');
    }

    /** And that `{{ }}` really does neutralise a payload, executed rather than assumed. */
    public function test_an_escaped_echo_neutralises_a_payload(): void
    {
        $rendered = Blade::render('{{ $x }}', ['x' => '<img src=x onerror=confirm(1)>']);

        $this->assertStringNotContainsString('<img', $rendered);
        $this->assertStringContainsString('&lt;img', $rendered);
    }

    // =============================================================================================
    //  variantlist() -- the value, not the view, because eight views print it and two are vendored
    // =============================================================================================

    /**
     * THE FIX IS IN THE HELPER AND NOT IN THE VIEWS, for the reason `CategoryTreeEscapingTest`
     * gives for `buildCategoryTree()`: the returned string is PART markup by design -- it builds
     * `<div class="cart-variable"><p><strong>` around the two values -- so a view cannot escape it
     * without losing the markup. It is also the only fix that reaches the two vendored `SkipCart`
     * views, which must not be edited.
     */
    public function test_variantlist_escapes_the_attribute_name_and_the_variant_value(): void
    {
        $payload = '<img src=x onerror=confirm(1)>';

        $attribute = $this->minimalRow(ProductAttribute::class, ['name' => $payload]);

        $product = $this->minimalRow(Product::class, [
            'name' => 'A product',
            'product_attribute' => json_encode([['attribute_id' => $attribute->id]]),
        ]);

        $variant = $this->minimalRow(ProductVariant::class, [
            'product_id' => $product->id,
            'variant' => $payload,
        ]);

        $html = ProductVariant::variantlist($variant->id);

        $this->assertStringContainsString('cart-variable', $html,
            'premise: the helper returned its wrapper, so it found the rows and the loop ran');
        $this->assertStringContainsString('&lt;img', $html,
            'premise: the payload reached the output in some form');

        $this->assertStringNotContainsString('<img', $html,
            'variantlist() concatenates a merchant-written attribute name and variant value into '
            . 'HTML that eight views print with {!! !!} -- the cart, the checkout, the order '
            . 'detail and the refund page among them. A shopper reads all four.');
    }

    /** The legitimate content still survives, so the fix is an escape and not a strip. */
    public function test_variantlist_still_prints_an_ordinary_attribute_name(): void
    {
        $attribute = $this->minimalRow(ProductAttribute::class, ['name' => 'Size & Fit']);

        $product = $this->minimalRow(Product::class, [
            'name' => 'A product',
            'product_attribute' => json_encode([['attribute_id' => $attribute->id]]),
        ]);

        $variant = $this->minimalRow(ProductVariant::class, [
            'product_id' => $product->id,
            'variant' => 'Large',
        ]);

        $html = ProductVariant::variantlist($variant->id);

        $this->assertStringContainsString('Size &amp; Fit', $html,
            'the ampersand in an ordinary attribute name was lost or left unencoded');
        $this->assertStringContainsString('Large', $html, 'the variant value was lost');
        $this->assertStringContainsString('<strong>', $html,
            'the helper\'s own markup was escaped along with the values, which would print tags as '
            . 'text in every cart');
    }
}
