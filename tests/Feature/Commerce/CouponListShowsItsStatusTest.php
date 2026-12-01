<?php

namespace Tests\Feature\Commerce;

use App\DataTables\CouponDataTable;
use App\Models\Coupon;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * P4-F061's REMAINING MERCHANT-FACING HALF — THE COUPON LIST DOES NOT SHOW WHETHER A COUPON IS ON.
 * =================================================================================================
 *
 * `GAP-132` records F061's gate as closed (a deactivated coupon no longer discounts, at
 * `Coupon::findByExactCode()` and `Cart::getCouponTotalAmount()`) and names two UI halves left
 * open. One is in `packages/workdo/CouponList`, which is vendored and may not be edited. **The
 * other is this one, and it is in host code:** *"the merchant's own coupon list renders no status
 * column, so the toggle's state is invisible outside the edit modal."*
 *
 * THAT IS A COMPLETED-JOURNEY DEFECT AND NOT A STYLING WISH. `CouponDataTable::applyFilters()`
 * already honours `ss_status`, so the screen offers the merchant a filter on a value the same
 * screen never shows them — they can narrow the list by a property they cannot read, and the only
 * way to find out whether a given coupon is live is to open its edit modal one row at a time. The
 * gate F061 installed is also invisible: a merchant whose shoppers report "the code does not work"
 * has no screen that says the coupon is switched off.
 *
 * WHAT IS ASSERTED, AND WHY NOT THROUGH THE RENDERED TABLE. The list is a yajra DataTable whose
 * body is fetched by JavaScript, so a page GET renders chrome and no rows — the same trap
 * `BilingualCartCheckoutHarnessTest` records for `cart.blade.php`. The column's own closure is
 * therefore driven directly, through the DataTable the controller type-hints, and the declared
 * column set is read from `getColumns()`.
 *
 * THE ESCAPING QUESTION IS ASKED, NOT ASSUMED. A yajra column is escaped unless it is named in
 * `rawColumns()`, and a raw column with no closure prints the attribute as stored — the shape
 * `DataTableRawColumnsTest` exists to refuse. The badge is markup, so the column must be raw AND
 * have a closure, and the label must be escaped inside it. A case asserts a hostile label cannot
 * reach the page as markup, by driving the real translator rather than by reading the helper.
 *
 * AND IT IS CHECKED IN BOTH LANGUAGES, through the TRANSLATOR and not against a literal: a key
 * present in `en.json` and missing from `ar.json` renders identically in both, which is the one
 * failure mode no source census can see. The case refuses equal renderings.
 */
class CouponListShowsItsStatusTest extends SecurityTestCase
{
    use RefreshDatabase;

    private Store $store;

    private Store $neighbour;

    protected function setUp(): void
    {
        parent::setUp();

        [, $decoy] = $this->makeTenant();
        $this->neighbour = $decoy;

        [$merchant, $store] = $this->makeTenant();
        $this->store = $store;
        $this->actingAs($merchant);
    }

    /** `Coupon::$fillable` has no `store_id`, so it is assigned rather than mass-assigned. */
    private function coupon(Store $store, int $status, string $name = ''): Coupon
    {
        $coupon = new Coupon();
        $coupon->coupon_name = $name !== '' ? $name : ('C-' . $this->uniqueFixtureRef());
        $coupon->coupon_code = strtoupper($this->uniqueFixtureRef());
        $coupon->coupon_type = 'percentage';
        $coupon->discount_amount = 10.0;
        $coupon->coupon_limit = 0;
        $coupon->coupon_expiry_date = '2099-01-01';
        $coupon->status = $status;
        $coupon->store_id = $store->id;
        $coupon->save();
        (new Coupon)->flushCache();

        return $coupon;
    }

    /** The cells the list would send to the browser, keyed by the column name. */
    private function rowFor(Coupon $coupon): array
    {
        $request = Request::create('/', 'GET', []);
        app()->instance('request', $request);

        $table = new CouponDataTable();
        $rows = $table->dataTable($table->query(new Coupon()))->toJson()->getData(true)['data'];

        $match = collect($rows)->firstWhere('id', $coupon->id);

        $this->assertNotNull($match,
            'premise: the coupon under test is not in the list this store is served, so nothing '
            . 'below measures a column');

        return $match;
    }

    #[Test]
    public function test_the_list_declares_a_status_column(): void
    {
        $declared = collect((new CouponDataTable())->getColumns())
            ->map(fn ($column) => $column->name)
            ->all();

        $this->assertContains('status', $declared,
            'the coupon list offers an `ss_status` FILTER and declares no status COLUMN, so a '
            . 'merchant can narrow the list by a property the same screen never shows them. The '
            . 'only way to read it today is to open each coupon\'s edit modal.');
    }

    #[Test]
    public function test_an_active_coupon_is_shown_as_active(): void
    {
        $cell = (string) ($this->rowFor($this->coupon($this->store, 1))['status'] ?? '');

        $this->assertStringContainsString(__('Active'), $cell,
            'an enabled coupon does not say so on the list');
        $this->assertStringContainsString('ss-badge', $cell,
            'the status is not rendered with the design system badge, so it is the vendored '
            . 'theme\'s own colours — the family P2-04-4 measured below AA in 44 of 56 readings');
    }

    #[Test]
    public function test_a_deactivated_coupon_is_shown_as_inactive(): void
    {
        $cell = (string) ($this->rowFor($this->coupon($this->store, 0))['status'] ?? '');

        $this->assertStringContainsString(__('In-Active'), $cell,
            'a coupon the merchant switched OFF is indistinguishable from a live one on the list, '
            . 'which is the half of P4-F061 that is still merchant-facing');
        /* THE DISCRIMINATOR IS THE TONE, NOT THE LABEL. A first draft asserted the string
           `Active<` was absent and failed against correct output, because `In-Active</span>`
           contains it -- the two labels are not separable by substring. The tone class is. */
        $this->assertStringContainsString('ss-badge--danger', $cell,
            'the inactive badge does not carry the danger tone');
        $this->assertStringNotContainsString('ss-badge--success', $cell,
            'the inactive badge renders in the tone of a live coupon');
    }

    /**
     * COLOUR IS NOT THE ONLY CHANNEL (WCAG 1.4.1). `DsBadge::render()` emits an `aria-hidden` dot
     * beside the label for exactly this reason, and its own docblock records that the first
     * hand-built version of this markup failed the live check in all four configurations on the
     * missing dot. Asserted rather than trusted, because the badge is built by a caller.
     */
    #[Test]
    public function test_the_badge_carries_a_second_channel_beside_its_colour(): void
    {
        $cell = (string) ($this->rowFor($this->coupon($this->store, 1))['status'] ?? '');

        $this->assertStringContainsString('ss-badge__dot', $cell,
            'the badge carries its meaning in colour alone');
        $this->assertStringContainsString('aria-hidden="true"', $cell,
            'the dot is announced to a screen reader, which reads it twice');
    }

    #[Test]
    public function test_the_two_labels_are_translated_and_differ_between_arabic_and_english(): void
    {
        foreach (['Active', 'In-Active'] as $key) {
            app()->setLocale('en');
            $english = __($key);

            app()->setLocale('ar');
            $arabic = __($key);

            app()->setLocale('en');

            $this->assertNotSame($english, $arabic,
                "`{$key}` renders identically in Arabic and English, which is what a key present "
                . 'in en.json and missing from ar.json looks like. Add it to BOTH files.');
            $this->assertNotSame($key, $arabic,
                "`{$key}` has no Arabic rendering at all");
        }
    }

    /**
     * THE COLUMN IS RAW, SO ITS CONTENT IS THE LAST ESCAPING LAYER. Driven through the real
     * translator with a hostile override, because reading `DsBadge::render()` and concluding it
     * escapes is a claim about a helper, not about this column.
     */
    #[Test]
    public function test_a_hostile_status_label_cannot_reach_the_list_as_markup(): void
    {
        app('translator')->addLines(['*.Active' => '<img src=x onerror=alert(1)>'], app()->getLocale());

        $cell = (string) ($this->rowFor($this->coupon($this->store, 1))['status'] ?? '');

        $this->assertStringNotContainsString('<img', $cell,
            'the status column printed markup from its own label. The column is in rawColumns(), '
            . 'so nothing downstream escapes it.');
        $this->assertStringContainsString('&lt;img', $cell,
            'premise: the hostile label did reach the column — if it did not, this case proves '
            . 'nothing about escaping');
    }

    /**
     * The column must not widen the list. `Coupon` carries `store_id` and the DataTable's own
     * `where('store_id', getCurrentStore())` is the whole tenant boundary; the neighbour is seeded
     * with the same status value, so a column that re-selected would show it.
     */
    #[Test]
    public function test_adding_the_column_did_not_widen_the_list_beyond_this_store(): void
    {
        $mine = $this->coupon($this->store, 1);
        $theirs = $this->coupon($this->neighbour, 1);

        $request = Request::create('/', 'GET', []);
        app()->instance('request', $request);

        $table = new CouponDataTable();
        $ids = collect($table->dataTable($table->query(new Coupon()))->toJson()->getData(true)['data'])
            ->pluck('id')->map(fn ($id) => (int) $id)->all();

        $this->assertContains((int) $mine->id, $ids, 'premise: this store\'s coupon is listed');
        $this->assertNotContains((int) $theirs->id, $ids,
            'the coupon list served another tenant\'s row');
    }
}
