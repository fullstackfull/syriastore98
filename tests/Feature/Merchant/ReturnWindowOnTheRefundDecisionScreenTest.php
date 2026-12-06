<?php

namespace Tests\Feature\Merchant;

use App\Models\Order;
use App\Models\Store;
use App\Models\User;
use App\Services\ReturnWindowPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * THE RETURN WINDOW ON THE SCREEN WHERE THE MERCHANT DECIDES.  OWNER DECISION 10.  `P04-RET-02`.
 * =================================================================================================
 *
 * The merchant half of `P4-F155`. *"Expose the policy consistently through the storefront, merchant
 * interface and Flutter where applicable."*
 *
 * MEASURED BEFORE THIS SLICE: `resources/views/order/refund_details.blade.php` — the screen the
 * merchant approves or declines a refund request on — printed the shopper's REASON and nothing
 * about the policy, while `OrderRefundController::show()` had already called
 * `Order::order_detail()` and so held the five window keys all along. So the merchant could not see
 * whether the request arrived inside the window **they themselves configured**, nor whether the
 * stated reason is one the setting cannot bound.
 *
 * **A DIFFERENT STATEMENT FROM THE SHOPPER'S, DELIBERATELY, AND THAT IS WHY IT IS NOT THE SAME
 * PARTIAL.** Two reasons, and the second is the real one. (a) The storefront partial is Tailwind
 * and this is the Bootstrap 5 WorkDo admin (CLAUDE.md: the merchant admin is not Tailwind).
 * (b) The merchant is reading *"was this request within the window, and does the window even apply
 * to the reason given"* — two facts for a decision — not *"when may I return this"*. So this is not
 * the five-way switch `order/view.blade.php` carries, and `not_delivered` and
 * `policy_not_recorded` print nothing here on purpose.
 *
 * THE STATUTORY FACT IS THE POINT OF THE MERCHANT LINE. `ReturnWindowPolicy::isStatutoryProtected()`
 * is the SAME exact-match predicate both shopper doors enforce, so the screen cannot tell the
 * merchant the window bars a request the server would have allowed. `Other` carries the free-text
 * field and is never statutory — and a free-text reason that merely CONTAINS a protected phrase is
 * not either, which `test_a_free_text_reason_containing_a_protected_phrase_is_not_called_statutory`
 * pins because that field is the one a shopper types into.
 *
 * EVERY CASE DRIVES THE REAL ROUTE AND KEYS ITS PREMISE ON A MARKER, NOT A LABEL. `show()` catches
 * every throwable and redirects with a flash, so a broken fixture would read as an absent sentence
 * in both directions; and every label on this screen is translated, so an English premise would
 * fail on an Arabic leg for a reason that has nothing to do with the subject. The marker is
 * `data-merchant-return-window`, which the block carries for exactly that purpose.
 */
final class ReturnWindowOnTheRefundDecisionScreenTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const PROTECTED_REASON = 'The Product Was Damaged Upon Arrival.';

    private const DISCRETIONARY_REASON = 'The Product is No Longer Needed.';

    private const STATUTORY_SENTENCE = 'statutory return rights regardless of the window';

    private const PRODUCT_ID = 777;

    private User $operator;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Cache::forget('admin_details');

        /* CLAUDE.md: XSS::handle()'s updater gate sends a super admin to LaravelUpdater::welcome
           under RefreshDatabase, which is a 302 that reads exactly like a permission refusal. */
        $this->satisfyUpdaterGate();

        [, $this->store] = $this->makeTenant();

        $this->operator = $this->makePlatformAdmin(['current_store' => $this->store->id]);

        /*
         * THE PRODUCT THE REFUND LINE NAMES MUST EXIST. `show()` walks
         * `order_refunds.product_refund_id` and reads each product, and it catches EVERY throwable
         * and redirects with *"Something Went wrong."* -- so a missing fixture row reads as an
         * absent sentence in both directions rather than as an error. Diagnosed, not guessed: the
         * first run answered 302 to `http://localhost` with that exact flash.
         */
        DB::table('products')->insert([
            'id' => self::PRODUCT_ID, 'name' => 'Widget',
            'slug' => 'widget-' . $this->uniqueFixtureRef(),
            'product_stock' => 10, 'variant_product' => 0, 'track_stock' => 1,
            'store_id' => $this->store->id, 'created_by' => $this->store->created_by,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function order(string $deliveredOn): Order
    {
        return $this->makeOrder($this->store, [
            'product_order_id' => 'ORD-' . strtoupper(uniqid()),
            'is_guest' => 0,
            'delivered_status' => 1,
            'delivery_date' => $deliveredOn,
            'product_price' => 400, 'delivery_price' => 20, 'tax_price' => 20,
            'coupon_price' => 0, 'final_price' => 440,
            'product_json' => json_encode([
                ['product_id' => self::PRODUCT_ID, 'name' => 'Widget', 'variant_id' => 0, 'qty' => 4, 'final_price' => 400],
            ]),
        ]);
    }

    /** The shopper's request, as `AccountProfileController::order_refund_request()` writes it. */
    private function refundRequest(Order $order, string $reason, string $custom = 'x'): void
    {
        DB::table('order_refunds')->insert([
            'order_id' => $order->id,
            'refund_reason' => $reason,
            'custom_refund_reason' => $custom,
            'product_refund_id' => json_encode([
                ['product_refund_id' => self::PRODUCT_ID, 'return_price' => 'P', 'quantity' => 2],
            ]),
            'product_refund_price' => 200,
            'refund_amount' => 0,
            'refund_status' => 'pending',
            'store_id' => $this->store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** The merchant's refund screen over its real route, which is the only way the layout renders. */
    private function screen(Order $order): string
    {
        $response = $this->actingAs($this->operator->fresh(), 'web')
            ->get('/refund-request/' . Crypt::encrypt($order->id));

        $this->assertSame(200, $response->status(),
            'premise: the refund screen must render. `show()` catches every throwable and '
            . 'redirects with a flash, so a broken fixture reads as an absent sentence in BOTH '
            . 'directions.');

        $html = (string) $response->getContent();

        $this->assertStringContainsString('data-merchant-return-window', $html,
            'premise: the window block did not render at all, so nothing below is evidence about '
            . 'its wording. The marker is asserted rather than a label because every label on this '
            . 'screen is translated.');

        return $html;
    }

    // =============================================================================================
    //  THE TWO FACTS THE DECISION RESTS ON
    // =============================================================================================

    #[Test]
    public function test_a_request_inside_the_window_says_so(): void
    {
        $order = $this->order(now()->subDays(2)->toDateString());
        $this->refundRequest($order, self::DISCRETIONARY_REASON);

        $this->assertSame(ReturnWindowPolicy::STATE_OPEN,
            ReturnWindowPolicy::forOrder($order->fresh())['state'], 'premise: open window.');

        $html = $this->screen($order);

        $this->assertStringContainsString('data-merchant-return-window="open"', $html);
        $this->assertStringContainsString(__('Returns are open until :date', [
            'date' => now()->subDays(2)->addDays(ReturnWindowPolicy::DEFAULT_WINDOW_DAYS)->translatedFormat('F j, Y'),
        ]), $html, 'the merchant is not told the window is open, or until when.');
    }

    /**
     * THE CASE THE SCREEN EXISTS FOR. A closed window and a DISCRETIONARY reason: the merchant may
     * still accept it — that is their prerogative and neither shopper door gates them — but they
     * are entitled to know the request is outside the policy they set.
     */
    #[Test]
    public function test_a_request_outside_the_window_says_so_and_claims_no_statutory_right(): void
    {
        $order = $this->order(now()->subDays(60)->toDateString());
        $this->refundRequest($order, self::DISCRETIONARY_REASON);

        $this->assertSame(ReturnWindowPolicy::STATE_CLOSED,
            ReturnWindowPolicy::forOrder($order->fresh())['state'], 'premise: closed window.');

        $html = $this->screen($order);

        $this->assertStringContainsString('data-merchant-return-window="closed"', $html);
        $this->assertStringNotContainsString(self::STATUTORY_SENTENCE, $html,
            'a DISCRETIONARY reason was presented to the merchant as statutorily protected, which '
            . 'would tell them they must accept a request they are free to decline.');
    }

    /**
     * THE OTHER DIRECTION, AND IT IS THE ONE THAT PROTECTS THE SHOPPER. A closed window and a
     * STATUTORY reason: the server would allow this return, so a screen that showed only "closed"
     * would invite the merchant to decline a request the platform itself does not refuse.
     */
    #[Test]
    public function test_a_statutory_reason_outside_the_window_is_named_as_such(): void
    {
        $order = $this->order(now()->subDays(60)->toDateString());
        $this->refundRequest($order, self::PROTECTED_REASON);

        $this->assertNull(ReturnWindowPolicy::refusalFor($order->fresh(), self::PROTECTED_REASON),
            'premise: the server really permits this reason outside the window.');

        $html = $this->screen($order);

        $this->assertStringContainsString('data-merchant-return-window="closed"', $html);
        $this->assertStringContainsString(self::STATUTORY_SENTENCE, $html,
            'the merchant was shown a closed window with no indication that THIS reason keeps its '
            . 'statutory rights, so the screen invites them to decline a request the two shopper '
            . 'doors both allow.');
    }

    /**
     * `Other` MEANS THE FREE-TEXT FIELD, AND A PHRASE TYPED INTO IT IS NOT A LEGAL CLAIM.
     * `isStatutoryProtected()` matches exactly for this reason; the screen must not be looser than
     * the doors, or a merchant would be told they are obliged where the server would refuse.
     */
    #[Test]
    public function test_a_free_text_reason_containing_a_protected_phrase_is_not_called_statutory(): void
    {
        $order = $this->order(now()->subDays(60)->toDateString());
        /* THE EXACT PHRASE in the free-text box, which is the sharpest form of this input: a
           looser screen would call it statutory, and the server does not. */
        $this->refundRequest($order, 'Other', self::PROTECTED_REASON);

        $this->assertNotNull(ReturnWindowPolicy::refusalFor($order->fresh(), 'Other'),
            'premise: the server really refuses an `Other` request outside the window -- both '
            . 'shopper doors judge the STORED SELECT VALUE, so the typed text is not a legal '
            . 'claim. The screen agreeing with the server is the property under test.');

        $html = $this->screen($order);

        $this->assertStringNotContainsString(self::STATUTORY_SENTENCE, $html,
            'a free-text reason CONTAINING a protected phrase was presented as statutory, so the '
            . 'screen is looser than the predicate both doors enforce.');
    }

    // =============================================================================================
    //  WHAT THE SCREEN MUST NOT SAY
    // =============================================================================================

    /**
     * *"No retrospective denial."* An order with no recorded policy is bound by no window, so the
     * screen must print no window line at all rather than a deadline that does not exist — and the
     * rest of the screen must still render, which is why the absence is asserted with the refund
     * reason present beside it.
     */
    #[Test]
    public function test_an_order_with_no_recorded_policy_gets_no_window_line(): void
    {
        $order = $this->order(now()->subDays(60)->toDateString());
        $this->refundRequest($order, self::DISCRETIONARY_REASON);

        DB::table(ReturnWindowPolicy::TABLE)->where('order_id', $order->id)->delete();

        $this->assertSame(ReturnWindowPolicy::STATE_NOT_RECORDED,
            ReturnWindowPolicy::forOrder($order->fresh())['state'], 'premise: the snapshot is gone.');

        $response = $this->actingAs($this->operator->fresh(), 'web')
            ->get('/refund-request/' . Crypt::encrypt($order->id));

        $this->assertSame(200, $response->status(), 'premise: the screen must render.');

        $html = (string) $response->getContent();

        $this->assertStringContainsString(self::DISCRETIONARY_REASON, $html,
            'premise: the refund information block must have rendered, or the absence below holds '
            . 'for the wrong reason.');
        $this->assertStringNotContainsString('data-merchant-return-window', $html,
            'an unbound order was given a window line on the merchant screen.');
    }

    // =============================================================================================
    //  THE WORDING IS CARRIED BY SENTENCES AND EXISTS IN BOTH CATALOGUES
    // =============================================================================================

    /**
     * The one string this slice adds must be in BOTH catalogues and must not be the English text in
     * the Arabic one — the project ships bilingual, and an untranslated value is a visible defect
     * rather than a missing nicety.
     */
    #[Test]
    public function test_the_new_sentence_is_translated_in_both_catalogues(): void
    {
        $key = 'This reason keeps its statutory return rights regardless of the window.';

        foreach (['en', 'ar'] as $locale) {
            $catalogue = json_decode(
                (string) file_get_contents(base_path('resources/lang/' . $locale . '.json')),
                true
            );

            $this->assertIsArray($catalogue, $locale . '.json did not parse.');
            $this->assertArrayHasKey($key, $catalogue, sprintf(
                'the merchant return-window sentence is missing from %s.json, so the screen would '
                . 'print the English key to every %s merchant.', $locale, $locale
            ));
        }

        $arabic = json_decode(
            (string) file_get_contents(base_path('resources/lang/ar.json')), true
        )[$key];

        $this->assertNotSame($key, $arabic,
            'the Arabic entry is the English sentence, which is an untranslated string wearing a '
            . 'translation\'s costume.');
        $this->assertMatchesRegularExpression('/\p{Arabic}/u', (string) $arabic,
            'the Arabic entry carries no Arabic script.');
    }

    /**
     * MEANING IN THE WORDS, NOT THE COLOUR, and direction-safe. Asserted over the block's own
     * source: the merchant admin is Bootstrap, so the banned set is its one-sided spacing and text
     * alignment utilities rather than Tailwind's.
     */
    #[Test]
    public function test_the_merchant_block_carries_no_direction_specific_styling(): void
    {
        $source = (string) file_get_contents(base_path('resources/views/order/refund_details.blade.php'));

        /* Blade comments first: the block's own prose discusses text direction. */
        $source = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $source);

        $start = strpos($source, 'data-merchant-return-window');

        $this->assertNotFalse($start,
            'premise: the window block is not in this view, so this case scans nothing.');

        /* Scoped to the block, not the whole 1,100-line view: an assertion over the file answers
           "does this string exist anywhere", which CLAUDE.md records as a mutation that survives. */
        $block = substr($source, max(0, $start - 600), 2600);

        foreach (['text-start', 'text-end', 'text-left', 'text-right', 'ms-auto', 'me-auto',
            'float-start', 'float-end', 'float-left', 'float-right'] as $banned) {
            $this->assertStringNotContainsString($banned, $block, sprintf(
                'the merchant return-window block uses `%s`, which pins it to one side and renders '
                . 'wrongly in the other text direction. The admin is bilingual Arabic (RTL) and '
                . 'English (LTR).', $banned
            ));
        }

        $this->assertStringContainsString('text-muted', $block,
            'premise: the block really carries the utility classes this case is scanning.');
    }
}
