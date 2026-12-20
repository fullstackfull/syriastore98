<?php

namespace Tests\Feature\Storefront;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `CUST-005` «التقييمات الموثقة والأسئلة» — REVIEWS AND QUESTIONS A SHOPPER CAN REACH WITHOUT SCRIPT.
 * =================================================================================================
 *
 * The favourites third of this bullet shipped first and is pinned by
 * {@see ShopperFavouritesWithoutJavascriptTest}; this file is the other two. MEASURED before either
 * was built, because the shape was the same for all three: the LIST already rendered server-side,
 * and the WRITE was script-only.
 *
 *   * REVIEWS. `front_end/common/product/reviews.blade.php` already rendered the review list, but
 *     the only writer — `Api\ApiController::add_review()` — sits behind `custom.auth` at
 *     `POST {slug}/add-review`, which refuses a cookie-session browser form before the handler
 *     runs. So a shopper could read reviews and never add one. A web forwarding door
 *     (`ProductReviewController`) now posts to that same writer, and the review tab carries a real
 *     form for a signed-in shopper / a login link for a signed-out one.
 *   * QUESTIONS. The Q&A tab rendered the question list and a "Post Your Question" control that is
 *     `javascript:void(0)` with a `data-url` fetched into a modal — nothing with script off. A
 *     server-rendered form now posts to `product_question`, the existing session-based writer,
 *     which this slice ALSO hardened: it refused nothing before, so a question could be filed
 *     against another tenant's product (`Product` is unscoped — the S19 shape) and a bad store slug
 *     dereferenced `null` into an HTTP 500.
 *
 * -------------------------------------------------------------------------------------------------
 * HOW THESE CASES AVOID PASSING FOR THE WRONG REASON — the favourites file's disciplines, reused
 * -------------------------------------------------------------------------------------------------
 *
 * 1. EVERY PAGE READ CARRIES A PREMISE: the product's own name is asserted printed before anything
 *    is read off the page, because a followed redirect is also a 200 and the WorkDo layouts `@yield`.
 * 2. EVERY ROW ASSERTION IS RAW. `Testimonial` and `ProductQuestion` are absent from
 *    `config/tenancy.php`'s `scoped_models`, so an Eloquent read answers against whatever tenant
 *    resolves; counts and columns go through `DB::table()`.
 * 3. EVERY REFUSAL IS ASSERTED BY ITS SENTENCE, the writer's own, because a redirect with an
 *    `error` flash is what a missing store, a foreign product and a not-signed-in shopper all are.
 * 4. EVERY REFUSAL HAS A POSITIVE CONTROL — a valid write against the same fixture — so a door that
 *    refused everything would not satisfy the case.
 * 5. A SHOPPER SIGNED IN WITH `actingAs($c, 'customers')` IS NOT A PRODUCTION SHOPPER: it also
 *    makes the customer the DEFAULT guard's principal. {@see asAShopper()} puts the default guard
 *    back and asserts it is empty.
 * 6. THE STORE UNDER TEST IS NEITHER STORE 1 NOR ITS OWNER'S ID, through two throwaway tenants.
 */
class ShopperReviewsAndQuestionsWithoutJavascriptTest extends TestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private Store $storeA;

    private Store $storeB;

    private Product $lamp;

    private Product $foreign;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeTenant('rq-burn-one', 'en');
        $this->makeTenant('rq-burn-two', 'en');

        [, $this->storeA] = $this->makeTenant('rq-store-a', 'en');
        [, $this->storeB] = $this->makeTenant('rq-store-b', 'ar');

        $this->lamp = $this->product($this->storeA, 'Brass lamp');
        $this->foreign = $this->product($this->storeB, 'Olive soap');
    }

    // ---------------------------------------------------------------------------------------------
    // fixture — the same shape as the favourites file
    // ---------------------------------------------------------------------------------------------

    /** @return array{0: User, 1: Store} */
    private function makeTenant(string $slug, string $language): array
    {
        $merchant = User::forceCreate([
            'name' => 'Merchant ' . $slug,
            'email' => $slug . '@example.test',
            'password' => bcrypt('x'),
            'type' => 'admin',
            'created_by' => 1,
            'email_verified_at' => now(),
        ]);

        $store = Store::forceCreate([
            'name' => 'Store ' . $slug,
            'email' => 'store-' . $slug . '@example.test',
            'slug' => $slug,
            'theme_id' => 'stylique',
            'created_by' => $merchant->id,
            'is_active' => 1,
            'default_language' => $language,
        ]);

        $merchant->current_store = $store->id;
        $merchant->save();

        return [$merchant->fresh(), $store];
    }

    private function product(Store $store, string $name): Product
    {
        $category = Category::firstOrCreate(
            ['slug' => 'rq-cat-' . $store->slug, 'store_id' => $store->id],
            ['name' => 'Home', 'status' => 1]
        );

        return Product::forceCreate([
            'name' => $name,
            'slug' => \Illuminate\Support\Str::slug($name) . '-' . $store->id,
            'price' => 70.00,
            'product_stock' => 4,
            'track_stock' => 0,
            'variant_product' => 0,
            'status' => 1,
            'stock_status' => 'in_stock',
            'category_id' => $category->id,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);
    }

    private function shopper(Store $store, string $ref = 'one'): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'Shopper',
            'last_name' => $ref,
            'email' => 'shopper-' . $ref . '-' . $store->slug . '@example.test',
            'password' => bcrypt('x'),
            'store_id' => $store->id,
            'created_by' => $store->created_by,
            'status' => 1,
        ]);
    }

    /** Sign a shopper in the way a browser does — see trap 5 on the class. */
    private function asAShopper(Customer $customer): void
    {
        $this->actingAs($customer, 'customers');
        $this->app['auth']->shouldUse('web');

        $this->assertNull(auth()->user(), 'premise: the default guard still holds a principal');
        $this->assertSame((int) $customer->id, (int) auth('customers')->id());
    }

    // ---------------------------------------------------------------------------------------------
    // oracles
    // ---------------------------------------------------------------------------------------------

    private function document(string $html): \DOMXPath
    {
        $previous = libxml_use_internal_errors(true);
        $dom = new \DOMDocument();
        $dom->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new \DOMXPath($dom);
    }

    /** The product page, with the PREMISE that it really is this product's detail page. */
    private function detailHtml(Store $store, Product $product): string
    {
        $response = $this->get('/' . $store->slug . '/product/' . $product->slug);

        $this->assertSame(200, $response->getStatusCode(), sprintf(
            'premise: /%s/product/%s answered %d — a followed redirect is also a page',
            $store->slug, $product->slug, $response->getStatusCode()
        ));

        $html = (string) $response->getContent();

        $this->assertStringContainsString($product->name, $html,
            'premise: the detail page did not print the product name, so it rendered some other '
            . 'screen and nothing read off it means anything');

        return $html;
    }

    /** @return array{0: ?\DOMElement, 1: \DOMXPath} a `data-ss-section` control on a product page */
    private function section(string $html, string $name): array
    {
        $xpath = $this->document($html);
        $nodes = $xpath->query('//*[@data-ss-section="' . $name . '"]');

        return [$nodes->length === 0 ? null : $nodes->item(0), $xpath];
    }

    /** @return array<int, array<string, mixed>> every row of a table, read RAW — see trap 2. */
    private function rows(string $table): array
    {
        return array_map(fn ($row) => (array) $row, DB::table($table)->orderBy('id')->get()->all());
    }

    private function postReview(Store $store, array $body)
    {
        return $this->from('/' . $store->slug . '/product/' . $this->lamp->slug)
            ->post('/' . $store->slug . '/review/submit', $body);
    }

    private function validReviewBody(Product $product): array
    {
        return [
            'product_id' => $product->id,
            'category_id' => $product->category_id,
            'rating_no' => 5,
            'title' => 'A good lamp',
            'description' => 'Bright and well made.',
            'status' => 1,
        ];
    }

    private function postQuestion(Store $store, array $body)
    {
        return $this->from('/' . $store->slug . '/product/' . $this->lamp->slug)
            ->post('/' . $store->slug . '/product-question', $body);
    }

    // =============================================================================================
    // reviews — the control on the product page
    // =============================================================================================

    /** A SIGNED-IN SHOPPER IS OFFERED A REAL REVIEW FORM, posting to this store's review door. */
    #[Test]
    public function test_the_product_page_offers_a_signed_in_shopper_a_review_form(): void
    {
        $this->asAShopper($this->shopper($this->storeA));

        [$section, $xpath] = $this->section($this->detailHtml($this->storeA, $this->lamp), 'review-submit');

        $this->assertNotNull($section, 'the product page offers no review control at all');

        $forms = $xpath->query('.//form', $section);

        $this->assertSame(1, $forms->length, 'the review control is not a form, so it needs script');
        $this->assertSame('POST', strtoupper($forms->item(0)->getAttribute('method')),
            'the review control is not a POST, so submitting would be a state-changing GET');
        $this->assertStringContainsString('/' . $this->storeA->slug . '/review/submit',
            $forms->item(0)->getAttribute('action'),
            'the review form does not post to this store\'s own review door');

        $values = [];
        foreach ($xpath->query('.//input[@type="hidden"]', $section) as $input) {
            $values[$input->getAttribute('name')] = $input->getAttribute('value');
        }

        $this->assertSame((string) $this->lamp->id, $values['product_id'] ?? null);
        $this->assertSame((string) $this->lamp->category_id, $values['category_id'] ?? null,
            'the form does not carry the product\'s own category, which the writer validates');
        $this->assertArrayHasKey('rating_no', $this->namedControls($xpath, $section),
            'the form offers no rating control');
    }

    /** @return array<string, string> name => node kind for every form control in a section */
    private function namedControls(\DOMXPath $xpath, \DOMElement $section): array
    {
        $found = [];
        foreach ($xpath->query('.//input[@name] | .//select[@name] | .//textarea[@name]', $section) as $node) {
            $found[$node->getAttribute('name')] = $node->nodeName;
        }

        return $found;
    }

    /** A SIGNED-OUT SHOPPER GETS THE WAY IN, not a control `add_review()` will refuse with a 401. */
    #[Test]
    public function test_a_signed_out_shopper_is_offered_the_login_instead_of_a_dead_review_control(): void
    {
        [$section, $xpath] = $this->section($this->detailHtml($this->storeA, $this->lamp), 'review-submit');

        $this->assertNotNull($section, 'the product page offers a signed-out shopper nothing at all');
        $this->assertSame(0, $xpath->query('.//form', $section)->length,
            'a signed-out shopper is offered a review form the writer will refuse');

        $link = $xpath->query('.//a[@data-ss-review-signin]', $section)->item(0);

        $this->assertNotNull($link, 'there is no way in for a signed-out shopper');
        $this->assertStringContainsString('/' . $this->storeA->slug . '/login',
            $link->getAttribute('href'), 'the link does not go to THIS store\'s customer login');
        $this->assertStringContainsString($this->lamp->name, trim($link->textContent),
            'the link does not say what it is for');
    }

    // =============================================================================================
    // reviews — the write, and the refusals each by its own sentence
    // =============================================================================================

    /** A SIGNED-IN SHOPPER'S REVIEW IS PERSISTED, attributed to them and to this store. */
    #[Test]
    public function test_a_shopper_submits_a_review_with_no_script(): void
    {
        $shopper = $this->shopper($this->storeA);
        $this->asAShopper($shopper);

        $this->postReview($this->storeA, $this->validReviewBody($this->lamp))
            ->assertSessionHas('success', __('Review added successfully.'));

        $rows = $this->rows('testimonials');

        $this->assertCount(1, $rows, 'the review was not written');
        $this->assertSame((int) $shopper->id, (int) $rows[0]['user_id'],
            'the review was not attributed to the signed-in shopper');
        $this->assertSame((int) $this->lamp->id, (int) $rows[0]['product_id']);
        $this->assertSame((int) $this->storeA->id, (int) $rows[0]['store_id'],
            'the review was written against another tenant');
        $this->assertSame(5, (int) $rows[0]['rating_no']);
        $this->assertSame(1, (int) $rows[0]['status'], 'the writer did not force status itself');
    }

    /** A SIGNED-OUT POST IS REFUSED in the writer's own sentence, and writes nothing. */
    #[Test]
    public function test_a_signed_out_review_is_refused(): void
    {
        $this->postReview($this->storeA, $this->validReviewBody($this->lamp))
            ->assertSessionHas('error', __('Unauthenticated.'));

        $this->assertSame([], $this->rows('testimonials'), 'a refused review wrote a row');

        /* positive control */
        $this->asAShopper($this->shopper($this->storeA));
        $this->postReview($this->storeA, $this->validReviewBody($this->lamp))
            ->assertSessionHas('success', __('Review added successfully.'));
        $this->assertCount(1, $this->rows('testimonials'));
    }

    /** ANOTHER STORE'S PRODUCT CANNOT BE REVIEWED HERE — the predicate no scope supplies. */
    #[Test]
    public function test_a_review_against_another_stores_product_is_refused(): void
    {
        $shopper = $this->shopper($this->storeA);
        $this->asAShopper($shopper);

        $this->postReview($this->storeA, $this->validReviewBody($this->foreign))
            ->assertSessionHas('error', __('Product not found.'));

        $this->assertSame([], $this->rows('testimonials'), 'a cross-tenant review was written');

        /* positive control: the same shopper CAN review this store's own product */
        $this->postReview($this->storeA, $this->validReviewBody($this->lamp))
            ->assertSessionHas('success', __('Review added successfully.'));
        $this->assertCount(1, $this->rows('testimonials'));
    }

    /** A POST TO A SLUG THAT IS NOT A STORE is refused rather than 500ing. */
    #[Test]
    public function test_a_review_to_an_unknown_store_is_refused(): void
    {
        $this->asAShopper($this->shopper($this->storeA));

        $this->from('/' . $this->storeA->slug . '/product/' . $this->lamp->slug)
            ->post('/no-such-store/review/submit', $this->validReviewBody($this->lamp))
            ->assertSessionHas('error', __('Store not found.'));

        $this->assertSame([], $this->rows('testimonials'));
    }

    /** A REVIEW WITH NO RATING is refused by the validator, not written as a guess. */
    #[Test]
    public function test_a_review_with_no_rating_is_refused(): void
    {
        $shopper = $this->shopper($this->storeA);
        $this->asAShopper($shopper);

        $body = $this->validReviewBody($this->lamp);
        unset($body['rating_no']);

        $response = $this->postReview($this->storeA, $body);

        $response->assertSessionMissing('success');
        $response->assertSessionHas('error');
        $this->assertSame([], $this->rows('testimonials'), 'an incomplete review was written');

        /* positive control */
        $this->postReview($this->storeA, $this->validReviewBody($this->lamp))
            ->assertSessionHas('success', __('Review added successfully.'));
        $this->assertCount(1, $this->rows('testimonials'));
    }

    // =============================================================================================
    // questions — the control, the write, and the hardening
    // =============================================================================================

    /** THE Q&A TAB CARRIES A REAL QUESTION FORM, posting to this store's question door. */
    #[Test]
    public function test_the_product_page_offers_a_no_script_question_form(): void
    {
        [$section, $xpath] = $this->section($this->detailHtml($this->storeA, $this->lamp), 'ask-question');

        $this->assertNotNull($section, 'the Q&A tab offers no server-rendered question form');
        $this->assertSame('POST', strtoupper($section->getAttribute('method')),
            'the question control is not a POST');
        $this->assertStringContainsString('/' . $this->storeA->slug . '/product-question',
            $section->getAttribute('action'), 'the form does not post to this store\'s question door');

        $values = [];
        foreach ($xpath->query('.//input[@type="hidden"]', $section) as $input) {
            $values[$input->getAttribute('name')] = $input->getAttribute('value');
        }

        $this->assertSame((string) $this->lamp->id, $values['product_id'] ?? null);
        $this->assertSame(1, $xpath->query('.//textarea[@name="question"]', $section)->length,
            'the form has no question field');
    }

    /** A GUEST MAY ASK — the row is written with a null customer, as the writer allows. */
    #[Test]
    public function test_a_guest_can_ask_a_question_with_no_script(): void
    {
        $this->postQuestion($this->storeA, ['product_id' => $this->lamp->id, 'question' => 'Does it dim?'])
            ->assertSessionHas('success', __('Question successfully Created.'));

        $rows = $this->rows('product_questions');

        $this->assertCount(1, $rows, 'the question was not written');
        $this->assertNull($rows[0]['customer_id'], 'a guest question was attributed to a customer');
        $this->assertSame((int) $this->lamp->id, (int) $rows[0]['product_id']);
        $this->assertSame((int) $this->storeA->id, (int) $rows[0]['store_id']);
    }

    /** A SIGNED-IN SHOPPER'S QUESTION is attributed to them, never to a posted customer_id. */
    #[Test]
    public function test_a_signed_in_question_is_attributed_to_the_session_not_the_body(): void
    {
        $shopper = $this->shopper($this->storeA);
        $this->asAShopper($shopper);

        $this->postQuestion($this->storeA, [
            'product_id' => $this->lamp->id,
            'question' => 'Is it brass all through?',
            'customer_id' => 999999,
        ])->assertSessionHas('success', __('Question successfully Created.'));

        $rows = $this->rows('product_questions');

        $this->assertCount(1, $rows);
        $this->assertSame((int) $shopper->id, (int) $rows[0]['customer_id'],
            'a posted customer_id won over the session principal');
    }

    /** ANOTHER STORE'S PRODUCT CANNOT BE QUESTIONED HERE — the hardening this slice added. */
    #[Test]
    public function test_a_question_against_another_stores_product_is_refused(): void
    {
        $this->postQuestion($this->storeA, ['product_id' => $this->foreign->id, 'question' => 'x'])
            ->assertSessionHas('error', __('Product not found.'));

        $this->assertSame([], $this->rows('product_questions'), 'a cross-tenant question was written');

        /* positive control: this store's own product accepts the same question */
        $this->postQuestion($this->storeA, ['product_id' => $this->lamp->id, 'question' => 'x'])
            ->assertSessionHas('success', __('Question successfully Created.'));
        $this->assertCount(1, $this->rows('product_questions'));
    }

    /** A QUESTION TO A SLUG THAT IS NOT A STORE is refused rather than 500ing on `null->id`. */
    #[Test]
    public function test_a_question_to_an_unknown_store_is_refused(): void
    {
        $this->from('/' . $this->storeA->slug . '/product/' . $this->lamp->slug)
            ->post('/no-such-store/product-question', ['product_id' => $this->lamp->id, 'question' => 'x'])
            ->assertSessionHas('error', __('Store not found.'));

        $this->assertSame([], $this->rows('product_questions'));
    }

    /** A QUESTION WITH NO TEXT is refused by the validator. */
    #[Test]
    public function test_a_question_with_no_text_is_refused(): void
    {
        $response = $this->postQuestion($this->storeA, ['product_id' => $this->lamp->id]);

        $response->assertSessionMissing('success');
        $response->assertSessionHas('error');
        $this->assertSame([], $this->rows('product_questions'));
    }

    // =============================================================================================
    // bilingual, and the one-writer / one-copy claims
    // =============================================================================================

    /** THE ARABIC STORE RENDERS BOTH CONTROLS IN ARABIC, inside an RTL document. */
    #[Test]
    public function test_the_arabic_store_renders_the_controls_in_arabic_and_rtl(): void
    {
        $this->asAShopper($this->shopper($this->storeB, 'arabic'));

        $html = $this->detailHtml($this->storeB, $this->foreign);

        $this->assertMatchesRegularExpression('/<html[^>]+dir="rtl"/i', $html,
            'the Arabic store did not render a right-to-left document');

        $this->assertStringContainsString(__('Submit review', [], 'ar'), $html,
            'the review control is not the Arabic sentence — an untranslated key would ship English '
            . 'into an Arabic storefront');
        $this->assertStringContainsString(__('Submit question', [], 'ar'), $html,
            'the question control is not the Arabic sentence');
    }

    /**
     * THE REVIEW DOOR IS DECLARED AND DELEGATES RATHER THAN WRITING.
     *
     * Both the route name the view builds (`product.review.submit`) and the "one writer" claim: the
     * door names `add_review` and none of the vocabulary a second writer would need.
     */
    #[Test]
    public function test_the_review_door_is_declared_and_delegates(): void
    {
        $route = collect(app('router')->getRoutes()->getRoutes())
            ->first(fn ($r) => $r->getName() === 'product.review.submit');

        $this->assertNotNull($route, 'product.review.submit is not declared, so the view would throw');
        $this->assertContains('POST', $route->methods(),
            'the review door is not a POST, so submitting would be a state-changing GET');

        $code = $this->sourceWithoutComments('app/Http/Controllers/ProductReviewController.php');

        $this->assertStringContainsString('add_review', $code,
            'the door does not call the shop\'s one review writer');

        foreach (['Testimonial', 'DB::', 'new Testimonial', 'testimonials', "auth('customers')", 'getStore('] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $code, sprintf(
                'ProductReviewController names "%s", so it is deciding something add_review() '
                . 'already decides. Every predicate belongs to the writer exactly once.',
                $forbidden
            ));
        }
    }

    /** ONE COPY OF EACH VIEW THIS FEATURE LIVES IN, so one change serves all four themes. */
    #[Test]
    public function test_no_theme_overrides_the_views_this_feature_lives_in(): void
    {
        $themes = glob(base_path('themes/*'), GLOB_ONLYDIR) ?: [];

        $this->assertNotEmpty($themes, 'premise: no theme directories were found at all');

        foreach ([
            'front_end/pages/product-detail.blade.php',
            'front_end/theme_common_table.blade.php',
            'front_end/common/product/reviews.blade.php',
        ] as $view) {
            $this->assertFileExists(base_path('resources/views/' . $view),
                'premise: the fallback copy of ' . $view . ' is missing');

            foreach ($themes as $theme) {
                $this->assertFileDoesNotExist($theme . '/views/' . $view, sprintf(
                    '%s forks %s, so it renders instead of the shared copy and the controls must '
                    . 'be added there as well.', basename($theme), $view
                ));
            }
        }
    }
}
