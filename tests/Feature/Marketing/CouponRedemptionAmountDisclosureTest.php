<?php

namespace Tests\Feature\Marketing;

use App\Models\Coupon;
use App\Models\Store;
use App\Models\User;
use App\Support\Metrics\MetricCaveat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P05-10` / `GAP-542` — THE COUPON-REDEMPTION `Amount` LIST SAYS ITS FIGURE IS NOT AUTHORITATIVE.
 * =================================================================================================
 *
 * `coupon.show` lists a coupon's redemptions with an `Amount` column summing `user_coupons.amount`,
 * which is written from the redemption records `P4-F134` (under-count) and `P4-F135` (over-count)
 * are defects in. Its two sibling coupon-money surfaces — `ReportController`'s tile and `/analytics`
 * — already disclose this; `P05-10`'s own trace names this screen as the one that disclosed nothing.
 *
 * The disclosure is unconditional here (unlike the coupon LIST's coverage note, which varies by
 * store completeness): `user_coupons.amount` is in the unreliable-records path on every branch. The
 * wording is `MetricCaveat`'s, so the three surfaces say one sentence about one subject.
 *
 * This disclosure does NOT answer the owner's `P4-F134`/`P4-F135` review (`P05-10` stays the
 * owner's): it stops shipping an un-caveated figure, it does not declare one authoritative.
 *
 * The list body is a yajra DataTable fetched by JavaScript, so a page GET renders chrome and no
 * rows — the disclosure sentence is the part that IS in the HTML, which is why it is asserted that
 * way (the sibling `CouponListShowsRedemptionsTest` records the same reason for its coverage line).
 */
final class CouponRedemptionAmountDisclosureTest extends SecurityTestCase
{
    use RefreshDatabase;

    private Store $store;

    private User $merchant;

    protected function setUp(): void
    {
        parent::setUp();

        [$merchant, $store] = $this->makeTenant();
        $this->store = $store;
        $this->merchant = User::find($merchant->id);
        // `coupon.show` gates on `Create Coupon` (CouponController::show), the same permission its
        // own redemption list is reachable behind.
        $this->grantPermission($this->merchant, 'Create Coupon');
        $this->actingAs($this->merchant);
    }

    /** `Coupon::$fillable` has no `store_id`, so it is assigned rather than mass-assigned. */
    private function coupon(Store $store): Coupon
    {
        $coupon = new Coupon();
        $coupon->coupon_name = 'C-' . $this->uniqueFixtureRef();
        $coupon->coupon_code = strtoupper($this->uniqueFixtureRef());
        $coupon->coupon_type = 'percentage';
        $coupon->discount_amount = 10.0;
        $coupon->coupon_limit = 50;
        $coupon->coupon_expiry_date = '2099-01-01';
        $coupon->status = 1;
        $coupon->store_id = $store->id;
        $coupon->save();
        (new Coupon)->flushCache();

        return $coupon;
    }

    private function screen(Coupon $coupon): string
    {
        $response = $this->actingAs($this->merchant)->get('/coupon/' . $coupon->id);

        $this->assertSame(200, $response->status(), 'premise: the coupon redemption list did not render');

        return (string) $response->getContent();
    }

    public function test_the_amount_list_discloses_that_the_redemption_records_are_not_authoritative(): void
    {
        $coupon = $this->coupon($this->store);

        $this->assertStringContainsString(
            MetricCaveat::message(MetricCaveat::COUPON_REDEMPTION_UNRELIABLE),
            $this->screen($coupon),
            'the Amount column sums user_coupons.amount (the F134/F135 redemption records) and the '
            . 'screen presents it with no reliability disclosure, while its two sibling surfaces '
            . 'already carry one'
        );
    }

    /**
     * THROUGH THE TRANSLATOR, NOT A LITERAL. A key present in `en.json` and missing from `ar.json`
     * renders identically in both — the one failure mode no source census sees — so the disclosure
     * is printed through `__()` and this pins that the sentence is a translatable string, matching
     * the sibling coverage line.
     */
    public function test_the_disclosure_is_printed_through_the_translator(): void
    {
        $coupon = $this->coupon($this->store);

        $this->merchant->language = 'ar';
        $this->merchant->save();
        (new User)->flushCache();

        $html = (string) $this->actingAs(User::find($this->merchant->id))->get('/coupon/' . $coupon->id)->getContent();

        $arabic = __(MetricCaveat::message(MetricCaveat::COUPON_REDEMPTION_UNRELIABLE), [], 'ar');

        // Whatever `ar.json` resolves the caveat to (English fallback included), the rendered page
        // carries exactly what the translator returns for the merchant's language — not a literal
        // that bypasses it.
        $this->assertStringContainsString(
            $arabic,
            $html,
            'the disclosure did not render through the translator for an Arabic merchant'
        );
    }
}
