<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Store;
use App\Models\UserCoupon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Security\SecurityTestCase;

/**
 * Two shoppers send their basket at the same moment, and the coupon has one use left.
 *
 * Both checkouts found the coupon free and both orders were written with the discount: on MariaDB with eight shoppers
 * every single-use coupon was taken more than once. The checkout that comes second is now told, nothing of it is
 * written, and pressing again places the order at the full price, as for any coupon that is already spent.
 */
class CouponTakenMeanwhileTest extends SecurityTestCase
{
    use RefreshDatabase;

    private Store $store;
    private Customer $shopper;
    private Product $product;
    private int $coupon;
    private bool $landed = false;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        [$merchant, $this->store] = $this->makeTenant();
        $merchant->forceFill(['current_store' => $this->store->id])->save();
        DB::table('countries')->insertOrIgnore(['id' => 101, 'name' => 'S', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('states')->insertOrIgnore(['id' => 1, 'name' => 'D', 'country_id' => 101, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('cities')->insertOrIgnore(['id' => 1, 'name' => 'D', 'country_id' => 101, 'state_id' => 1, 'created_at' => now(), 'updated_at' => now()]);

        foreach (['stock_management' => 'on', 'out_of_stock_threshold' => '0', 'notification' => '[]', 'is_whatsapp_enabled' => 'on', 'is_telegram_enabled' => 'on'] as $name => $value) {
            DB::table('settings')->insert(['name' => $name, 'value' => $value, 'created_by' => $merchant->id, 'store_id' => $this->store->id, 'created_at' => now(), 'updated_at' => now()]);
        }

        $this->shopper = $this->customer();
        $this->product = Product::forceCreate([
            'name' => 'p', 'slug' => 'p-' . $this->uniqueFixtureRef(), 'product_stock' => 50, 'track_stock' => 1, 'variant_product' => 0,
            'price' => 100, 'sale_price' => 100, 'status' => 1, 'stock_status' => 'in_stock', 'stock_order_status' => 'not_allow',
            'store_id' => $this->store->id, 'created_by' => $merchant->id,
        ]);
        Cart::forceCreate(['customer_id' => $this->shopper->id, 'product_id' => $this->product->id, 'variant_id' => 0, 'qty' => 1, 'price' => 100, 'store_id' => $this->store->id]);
    }

    public static function doors(): array
    {
        return [
            'cash on delivery' => ['process-order', 'cod'],
            'bank transfer' => ['process-order', 'bank_transfer'],
            'WhatsApp' => ['whatsapp', 'whatsapp'],
            'Telegram' => ['telegram', 'telegram'],
        ];
    }

    #[DataProvider('doors')]
    public function test_the_last_use_of_a_coupon_discounts_one_order(string $door, string $payment): void
    {
        $this->coupon(['coupon_limit' => 1, 'coupon_limit_user' => 1]);
        $rival = $this->customer();
        $this->meanwhile(fn () => $this->redeemedBy($rival));

        $answer = $this->checkout($door, $payment);

        $this->assertRefused($answer, 'This coupon has been fully redeemed.');
        $this->orderedAtFullPrice($door, $payment);
    }

    #[DataProvider('doors')]
    public function test_a_shopper_uses_a_coupon_as_often_as_it_allows(string $door, string $payment): void
    {
        $this->coupon(['coupon_limit' => 50, 'coupon_limit_user' => 1]);
        $this->meanwhile(fn () => $this->redeemedBy($this->shopper));

        $this->assertRefused($this->checkout($door, $payment), "Sorry, you've exceeded the usage limit for this coupon. Please choose another coupon or proceed without applying one.");
    }

    #[DataProvider('doors')]
    public function test_a_coupon_with_a_use_left_is_given(string $door, string $payment): void
    {
        $this->coupon(['coupon_limit' => 2, 'coupon_limit_user' => 1]);
        $rival = $this->customer();
        $this->meanwhile(fn () => $this->redeemedBy($rival));

        $this->checkout($door, $payment);

        $order = DB::table('orders')->sole();
        $this->assertTrue($this->landed);
        $this->assertEqualsWithDelta(50.0, (float) $order->coupon_price, 0.005);
        $this->assertSame(2, DB::table('user_coupons')->where('coupon_id', $this->coupon)->count());
        $this->assertSame(49, $this->stock());
    }

    /** These two are priced from `coupon_info`, so a shopper who left the code itself out was not asked about its limit. */
    #[\PHPUnit\Framework\Attributes\TestWith(['whatsapp'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['telegram'])]
    public function test_the_coupon_that_gave_the_discount_is_the_one_that_is_counted(string $door): void
    {
        $this->coupon(['coupon_limit' => 1, 'coupon_limit_user' => 1]);
        $rival = $this->customer();
        $this->meanwhile(fn () => $this->redeemedBy($rival));

        $this->assertRefused($this->checkout($door, $door, null), 'This coupon has been fully redeemed.');
    }

    private function assertRefused($answer, string $why): void
    {
        $this->assertTrue($this->landed, 'premise: the other checkout never landed: ' . (session('error') ?? $answer->getContent()));
        $this->assertSame(0, DB::table('orders')->count(), 'an order was written with a discount that somebody else had taken');
        $this->assertSame(50, $this->stock(), 'the goods of the refused order were not put back');
        $this->assertSame(1, DB::table('user_coupons')->count());
        $this->assertSame(1, Cart::withoutGlobalScopes()->where('customer_id', $this->shopper->id)->count(), 'the basket is gone');
        $this->assertSame(__($why), session('error') ?? $answer->json('data.message') ?? $answer->json('message'));
    }

    private function orderedAtFullPrice(string $door, string $payment): void
    {
        $answer = $this->checkout($door, $payment);

        $order = DB::table('orders')->first();
        $this->assertNotNull($order, 'pressing again placed no order: ' . (session('error') ?? $answer->getContent()));
        $this->assertEqualsWithDelta(0.0, (float) $order->coupon_price, 0.005);
        $this->assertEqualsWithDelta(100.0, (float) $order->final_price, 0.005);
        $this->assertSame(1, DB::table('user_coupons')->count(), 'a coupon that was refused counted as used');
        $this->assertSame(0, DB::table('order_coupon_details')->count());
        $this->assertSame(49, $this->stock());
    }

    private function checkout(string $door, string $payment, ?string $code = 'LAST')
    {
        return $this->actingAs($this->shopper, 'customers')->post("/{$this->store->slug}/{$door}", [
            'slug' => $this->store->slug, 'store_id' => $this->store->id, 'customer_id' => $this->shopper->id,
            'payment_type' => $payment, 'coupon_code' => $code,
            'payment_receipt' => $payment === 'bank_transfer' ? UploadedFile::fake()->image('slip.png', 4, 4) : null,
            'coupon_info' => ['coupon_id' => $this->coupon, 'coupon_name' => 'LAST', 'coupon_code' => 'LAST', 'coupon_discount_type' => 'flat', 'coupon_discount_number' => 50, 'coupon_discount_amount' => 50, 'coupon_final_amount' => 50],
            'billing_info' => [
                'firstname' => 'A', 'lastname' => 'B', 'email' => $this->shopper->email, 'billing_user_telephone' => '123', 'billing_address' => 'x',
                'billing_postecode' => '1', 'billing_country' => '101', 'billing_state' => '1', 'billing_city' => '1', 'billing_company_name' => '',
                'delivery_address' => 'x', 'delivery_postcode' => '1', 'delivery_country' => '101', 'delivery_state' => '1', 'delivery_city' => '1',
            ],
        ]);
    }

    private function meanwhile(callable $theirs): void
    {
        DB::connection()->beforeStartingTransaction(function () use ($theirs) {
            if (! $this->landed) {
                $this->landed = true;
                $theirs();
            }
        });
    }

    private function redeemedBy(Customer $customer): void
    {
        // Through the model, as a checkout does it: a raw insert would leave the count that is kept in the cache as it was.
        (new UserCoupon)->forceFill(['user_id' => $customer->id, 'coupon_id' => $this->coupon, 'amount' => 50, 'order_id' => 0, 'date_used' => now()])->save();
    }

    private function coupon(array $limits): void
    {
        $this->coupon = (int) DB::table('coupons')->insertGetId($limits + [
            'coupon_name' => 'LAST', 'coupon_code' => 'LAST', 'coupon_type' => 'flat', 'discount_amount' => 50,
            'coupon_expiry_date' => now()->addYear()->toDateString(), 'free_shipping_coupon' => 0, 'status' => 1, 'store_id' => $this->store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function customer(): Customer
    {
        $ref = $this->uniqueFixtureRef();

        return Customer::forceCreate([
            'first_name' => 'A', 'last_name' => 'B', 'email' => "c{$ref}@example.test", 'mobile' => (string) random_int(1000000, 9999999), 'password' => 'x',
            'store_id' => $this->store->id, 'status' => 1, 'register_type' => 'email',
        ]);
    }

    private function stock(): int
    {
        return (int) DB::table('products')->where('id', $this->product->id)->value('product_stock');
    }
}
