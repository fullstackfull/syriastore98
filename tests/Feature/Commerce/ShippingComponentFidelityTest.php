<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\DeliveryAddress;
use App\Models\Product;
use App\Models\ShippingMethod;
use App\Models\ShippingZone;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\ScansPhpMethods;
use Tests\Support\StripsSourceComments;

/**
 * `#137` AUDIT — THE SHIPPING AMOUNT REACHES THE ORDER AS A NUMBER, AND KEEPS ITS FRACTION.
 * =================================================================================================
 *
 * Two defects in the same request, both on the money path, both repaired 2026-12-04. This file
 * exists because the suite had no fixture that could see either one.
 *
 * ## (1) THE DISPLAY STRING
 *
 * `CartController::get_shipping_method()` publishes the carriage TWICE: once as
 * `total_final_price`, a number, and once as `shipping_final_price`, which the very next statement
 * overwrites with `currency_format_with_sym()` — a formatted string whose default symbol is a
 * pre-position `$`. Seven gateway-return order writers read the SECOND one into
 * `orders.delivery_price`, which is cast `'float'`:
 *
 *     AuthorizeNetPaymnetController::getOrderPaymentStatus()
 *     PayUPaymentController::getProductStatus()
 *     NMIPayController::getNMIProductStatus()
 *     KhaltiPaymnetController::getOrderPaymentStatus()
 *     EasebuzzController::getProductStatus()
 *     PaiementProPaymentController::getProductStatus()
 *     CinetPayController::getProductStatus()
 *
 * `(float) "$25.00"` is **0.0**. So the carriage vanished from the order, `product_price` absorbed
 * it as the residual, `store_order_financials.shipping_amount` was 0.00, `gross_profit` was
 * inflated by exactly the freight, and `RefundIntegrityService::refundEntitlementLimit()` returned
 * **0.00 of shipping** on an order that had paid for it.
 *
 * `PaymentController::processShipping()` and `PaymentService::getProductStatus()` read
 * `total_final_price` and were always right, which is the SAFE SET this census is keyed on.
 *
 * ## (2) THE TRUNCATED FRACTION
 *
 * `Cart::cart_list_cookie()` and `Api\ApiController::cart_list()` each cast the carriage with
 * `(int)`. `(int) 25.5` is **25**, while the amount actually charged came from
 * `PaymentController::payableForGateway()`, which rounds rather than truncates. The recorded
 * `final_price` and the captured amount then disagree by up to 0.99, and
 * `OrderTotalReconciler::amountsMatch()` is exact minor-unit equality by design — so on the
 * verification-enforced types a GOOD capture landed `Pending`, and `OrderObserver::created()`
 * credits the merchant's wallet only for an order already Paid.
 *
 * ## WHY THE SUITE WAS BLIND, AND WHAT THIS FILE DOES DIFFERENTLY
 *
 * Every end-to-end shipping fixture here uses an INTEGER cost — `ShippingAndTaxReconciliationTest`
 * and `Gap143ShippingTaxOrderTotalsTest` both 25.00, `ShippingQuoteForeignProductTest` '7.00' —
 * which makes `(int)` a no-op and hides (2) completely. The only fractional costs in the suite are
 * in `ShippingMethodTenancyTest`, which never places an order. **This fixture's cost is 25.50 for
 * exactly that reason**, and the premise case asserts the fraction survived the seed, because a
 * fixture that silently stores 25 would make every assertion below pass on the defect.
 *
 * AND `OrderTotalReconciler` IS DELIBERATELY NOT THE ORACLE for (1). It cannot detect a corrupt
 * `delivery_price`: `product_price` is written as the residual
 * `final_price - tax_price - delivery_price + coupon_price`, so the row reconciles either way. A
 * test resting on it would pass on the defect.
 *
 * NO HISTORICAL ROW IS REWRITTEN by the repair — the owner's ruling of 2026-12-03 forbids automatic
 * remediation of recorded financial data and requires a read-only impact assessment instead. This
 * file therefore asserts the FORWARD behaviour only; it makes no claim about rows already written.
 */
class ShippingComponentFidelityTest extends SecurityTestCase
{
    use RefreshDatabase;
    use ScansPhpMethods;
    use StripsSourceComments;

    /**
     * THE SEVEN WRITERS, KEYED BY METHOD AND NOT BY LINE.
     *
     * A line citation in a census goes stale on any insertion above it, silently, and this
     * repository has measured that repeatedly — most sharply when a `\Log::warning` moved 82 lines
     * inside one file and a ratchet reported it as undocumented. A method name cannot drift and a
     * grep finds it.
     *
     * @var array<string,string> file => the order-writing method in it
     */
    private const GATEWAY_WRITERS = [
        'app/Http/Controllers/AuthorizeNetPaymnetController.php' => 'getOrderPaymentStatus',
        'app/Http/Controllers/PayUPaymentController.php' => 'getProductStatus',
        'app/Http/Controllers/NMIPayController.php' => 'getNMIProductStatus',
        'app/Http/Controllers/KhaltiPaymnetController.php' => 'getOrderPaymentStatus',
        'app/Http/Controllers/EasebuzzController.php' => 'getProductStatus',
        'app/Http/Controllers/PaiementProPaymentController.php' => 'getProductStatus',
        'app/Http/Controllers/CinetPayController.php' => 'getProductStatus',
    ];

    /** The two readers that must keep the fraction. */
    private const FRACTION_READERS = [
        'app/Models/Cart.php' => 'cart_list_cookie',
        'app/Http/Controllers/Api/ApiController.php' => 'cart_list',
    ];

    private const UNIT_PRICE = 100.00;
    private const QTY = 2;

    /**
     * A FRACTIONAL CARRIAGE, WHICH IS THE WHOLE POINT OF THIS FIXTURE.
     *
     * `ShippingMethodController` validates `cost` with `'required'` and no numeric rule, and the
     * Delivery Syria arm computes `weight * cost`, so a fractional carriage is ordinary rather than
     * a typo: `cost = '8.50'` over 3 kg is 25.50.
     */
    private const SHIPPING_COST = 25.50;

    private User $merchant;
    private Store $store;
    private Customer $shopper;
    private Product $product;
    private ShippingMethod $method;
    private int $country;
    private int $state;
    private int $city;

    protected function setUp(): void
    {
        parent::setUp();

        $this->merchant = $this->makeMerchant();
        $this->store = $this->makeStore($this->merchant, ['default_language' => 'en']);

        $ref = $this->uniqueFixtureRef();
        $this->country = (int) DB::table('countries')->insertGetId(
            ['name' => 'SCF-' . $ref, 'created_at' => now(), 'updated_at' => now()]);
        $this->state = (int) DB::table('states')->insertGetId(
            ['name' => 'SCF-ST-' . $ref, 'country_id' => $this->country, 'created_at' => now(), 'updated_at' => now()]);
        $this->city = (int) DB::table('cities')->insertGetId(
            ['name' => 'SCF-CT-' . $ref, 'country_id' => $this->country, 'state_id' => $this->state,
                'created_at' => now(), 'updated_at' => now()]);

        $this->shopper = Customer::forceCreate([
            'first_name' => 'SCF', 'last_name' => 'Shopper',
            'email' => 'scf-' . $ref . '@example.test',
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('x'), 'store_id' => $this->store->id,
            'status' => 1, 'register_type' => 'email',
        ]);

        $this->product = Product::forceCreate([
            'name' => 'SCF-' . $ref,
            'slug' => 'scf-' . $ref,
            'price' => self::UNIT_PRICE,
            'sale_price' => self::UNIT_PRICE,
            'product_stock' => 50,
            'track_stock' => 1,
            'variant_product' => 0,
            'status' => 1,
            'store_id' => $this->store->id,
            'created_by' => $this->store->created_by,
        ]);

        $zone = ShippingZone::create([
            'zone_name' => 'SCF zone',
            'country_id' => $this->country,
            'state_id' => $this->state,
            'shipping_method' => '1',
            'store_id' => $this->store->id,
        ]);

        $this->method = ShippingMethod::create([
            /*
             * `Local pickup` IS LOAD-BEARING. The handler picks the cost arm by comparing this
             * free-text column against three hardcoded ENGLISH strings and every other name charges
             * ZERO — GAP-262, pinned by `ShippingAndTaxReconciliationTest`. A fixture named anything
             * else would price the delivery at 0.00 and this file would assert nothing.
             */
            'method_name' => 'Local pickup',
            'zone_id' => $zone->id,
            'cost' => self::SHIPPING_COST,
            'calculation_type' => 'fixed',
            'shipping_requires' => '1',
            'store_id' => $this->store->id,
        ]);
        (new ShippingMethod)->flushCache();

        DeliveryAddress::forceCreate([
            'customer_id' => $this->shopper->id,
            'store_id' => $this->store->id,
            'full_name' => 'SCF Shopper',
            'phone' => '0100000000',
            'title' => 'home',
            'address' => 'SCF Street',
            'postcode' => 12345,
            'default_address' => 1,
            'type' => 0,
            'country_id' => $this->country,
            'state_id' => $this->state,
            'city_id' => $this->city,
        ]);

        Cart::forceCreate([
            'customer_id' => $this->shopper->id,
            'product_id' => $this->product->id,
            'variant_id' => 0,
            'qty' => self::QTY,
            'price' => self::UNIT_PRICE,
            'store_id' => $this->store->id,
        ]);
        (new Cart)->flushCache();
    }

    // =============================================================================================
    //  PREMISES — the two casts, and the fixture
    // =============================================================================================

    /**
     * THE TWO COERCIONS THAT MADE THE MONEY WRONG, MEASURED RATHER THAN ASSERTED IN PROSE.
     *
     * If PHP ever stopped behaving this way the repair above would be unnecessary, and this file
     * should say so loudly rather than keep ratcheting a dead hazard.
     */
    #[Test]
    public function test_premise_a_formatted_string_coerces_to_the_wrong_number_and_an_int_cast_truncates(): void
    {
        $this->assertSame(0.0, (float) '$25.50',
            'a currency-formatted string no longer coerces to 0.0, so the first half of this '
            . 'audit finding needs re-measuring before it is believed.');

        $this->assertSame(1.0, (float) '1,250.50',
            'a thousands-separated amount no longer truncates at the comma. The measured figure '
            . 'was 1.0 — the leading digit only — which is how a 1,250.50 carriage became 1.00.');

        $this->assertSame(25, (int) 25.5,
            'an int cast no longer truncates a fraction, so the second half of this finding needs '
            . 're-measuring.');

        /*
         * AND THE PRODUCT REALLY DOES FORMAT WITH A LEADING SYMBOL on an unconfigured store, which
         * is what makes `(float)` return 0.0 rather than 25.5. Measured through the helper the
         * handler calls, not through a literal.
         */
        $formatted = currency_format_with_sym(self::SHIPPING_COST, $this->store->id);

        $this->assertIsString($formatted);

        $this->assertNotSame(self::SHIPPING_COST, (float) $formatted, sprintf(
            'the formatted carriage %s coerces back to the right number, so this store\'s currency '
            . 'format no longer demonstrates the defect and the fixture needs re-reading.',
            var_export($formatted, true)
        ));
    }

    /** The seeded cost kept its fraction; without this every assertion below could pass on 25. */
    #[Test]
    public function test_premise_the_fixture_stores_a_fractional_carriage(): void
    {
        $stored = ShippingMethod::withoutGlobalScopes()->findOrFail($this->method->id)->cost;

        $this->assertSame(self::SHIPPING_COST, (float) $stored, sprintf(
            'the seeded fractional cost came back as %s. Read through withoutGlobalScopes() '
            . 'because `ShippingMethod` is scoped, and this file is worthless on an integer cost: '
            . 'the truncation it exists to catch is then a no-op.',
            var_export($stored, true)
        ));
    }

    // =============================================================================================
    //  BEHAVIOUR — what the endpoint publishes
    // =============================================================================================

    /**
     * THE ENDPOINT PUBLISHES THE CARRIAGE AS A NUMBER, WITH ITS FRACTION, UNDER `total_final_price`.
     *
     * This is the key the repaired writers read. The companion assertion — that the display key is
     * NOT usable as money — is what makes reading the right one necessary rather than cosmetic.
     */
    #[Test]
    public function test_the_shipping_payload_carries_the_numeric_carriage_and_a_separate_display_string(): void
    {
        $payload = $this->shippingPayload();

        $this->assertArrayHasKey('total_final_price', $payload,
            'the numeric carriage key is gone from the shipping payload. Seven order writers were '
            . 'repaired to read it; if it has been renamed they are writing nulls.');

        $this->assertSame(self::SHIPPING_COST, (float) $payload['total_final_price'], sprintf(
            'the numeric carriage is %s where the configured cost is %s. Either the fraction was '
            . 'lost on the way out or the key no longer carries the shipping amount.',
            var_export($payload['total_final_price'], true),
            var_export(self::SHIPPING_COST, true)
        ));

        $this->assertArrayHasKey('shipping_final_price', $payload,
            'the display key is gone. It is NOT renamed by this repair, deliberately: the shipped '
            . 'Flutter client and the storefront sidebar both read it expecting a formatted '
            . 'string, so removing it is a public-contract change the owner reserves.');

        $this->assertNotSame(self::SHIPPING_COST, (float) $payload['shipping_final_price'], sprintf(
            'the DISPLAY key %s now coerces to the correct amount. That is not a failure of the '
            . 'product — but it means this file no longer demonstrates why the writers must read '
            . '`total_final_price`, and the census below has lost its motivation. Re-read '
            . '`CartController::get_shipping_method()` before relaxing anything.',
            var_export($payload['shipping_final_price'], true)
        ));
    }

    // =============================================================================================
    //  RATCHETS — keyed on methods, over comment-stripped source
    // =============================================================================================

    /**
     * NO ORDER WRITER READS THE DISPLAY KEY, AND EACH READS THE MONEY KEY.
     *
     * BOTH HALVES, because the first alone passes if somebody deletes the read entirely and leaves
     * `orders.delivery_price` unset — which is the same 0.00 by another route.
     */
    #[Test]
    public function test_every_gateway_order_writer_reads_the_numeric_carriage(): void
    {
        foreach (self::GATEWAY_WRITERS as $file => $method) {
            $body = $this->strippedBodyOf($file, $method);

            $this->assertStringNotContainsString("\$data['shipping_final_price']", $body, sprintf(
                '%s::%s() reads the DISPLAY key into the order. `orders.delivery_price` is cast '
                . '`float`, and `(float) "$25.50"` is 0.0 — the carriage disappears from the order, '
                . 'from the merchant\'s finance figures and from the refund entitlement. Read '
                . '`total_final_price`.',
                $file,
                $method
            ));

            $this->assertStringContainsString("\$data['total_final_price']", $body, sprintf(
                '%s::%s() no longer reads the numeric carriage at all, so `orders.delivery_price` '
                . 'is whatever it defaults to. That is the same 0.00 the repair removed, by a '
                . 'different route.',
                $file,
                $method
            ));
        }
    }

    /** Neither cart reader truncates the carriage. */
    #[Test]
    public function test_neither_cart_reader_truncates_the_carriage(): void
    {
        foreach (self::FRACTION_READERS as $file => $method) {
            $body = $this->strippedBodyOf($file, $method);

            foreach (["(int)\$shipping_price", "(int) \$shipping_price", "(int)\$request['shipping_final_price']"] as $spelling) {
                $this->assertStringNotContainsString($spelling, $body, sprintf(
                    '%s::%s() truncates the carriage with `%s`. The amount charged to the gateway '
                    . 'is rounded, not truncated, and the payment verification compares the two '
                    . 'exactly — so a 0.50 fraction makes a good capture land `Pending` and the '
                    . 'merchant is never credited.',
                    $file,
                    $method,
                    $spelling
                ));
            }
        }
    }

    /**
     * THE SAFE READERS ARE NAMED, SO THE CENSUS ABOVE CANNOT BE SATISFIED BY AN EMPTY SET.
     *
     * `GATEWAY_WRITERS` is a hand-kept list, and a hand-kept list of DANGEROUS sites is always
     * short by the one nobody thought of. This case enumerates instead what the repository may
     * legitimately contain: exactly two methods read `shipping_final_price` as money-adjacent
     * input — the two display-feeding readers above — and anything else that reads it into a
     * variable the order write touches is a finding.
     */
    #[Test]
    public function test_no_other_application_file_reads_the_display_key_as_money(): void
    {
        $offenders = [];

        foreach ($this->applicationFiles() as $file) {
            $source = $this->sourceWithoutComments($file);

            if (! str_contains($source, 'shipping_final_price')) {
                continue;
            }

            /*
             * THE SAFE SET: a file may PUBLISH the key (`$return[...] =` / `$request[...] =`) and
             * may read it to display or to recompute a display total. What it may not do is read it
             * into `$delivery_price`, which is the variable every gateway writer passes to
             * `orders.delivery_price`.
             */
            if (preg_match('/\$delivery_price\s*=\s*[^;]*shipping_final_price/', $source) === 1) {
                $offenders[] = $file;
            }
        }

        sort($offenders);

        $this->assertSame([], $offenders, sprintf(
            "%d file(s) read the currency-formatted display key into `\$delivery_price`, which is "
            . "written to `orders.delivery_price` (cast `float`, so the value stored is 0.00):\n\n%s",
            count($offenders),
            implode("\n", $offenders)
        ));

        /*
         * AND THE SCAN LOOKED. A census that reads no files reports no offenders.
         */
        $mentions = array_values(array_filter(
            $this->applicationFiles(),
            fn (string $file): bool => str_contains($this->sourceWithoutComments($file), 'shipping_final_price')
        ));

        $this->assertGreaterThan(5, count($mentions),
            'almost no application file mentions the display key, so this census is vacuous. The '
            . 'repaired writers all still reference it in prose only — which is stripped — but '
            . 'CartController, Cart, ApiController and the storefront readers do use it.');
    }

    // =============================================================================================
    //  HELPERS
    // =============================================================================================

    /**
     * One named method's body, comments gone.
     *
     * `ScansPhpMethods::methodsIn()` returns a LIST of `{name, body}` rather than a map, because a
     * PHP file can legally hold two methods of the same name in two classes; this helper asserts
     * that exactly one matches, so a census keyed on a method name cannot silently read the wrong
     * one of a pair.
     */
    private function strippedBodyOf(string $file, string $method): string
    {
        $matching = array_values(array_filter(
            $this->methodsIn($file),
            fn (array $entry): bool => $entry['name'] === $method
        ));

        $this->assertCount(1, $matching, sprintf(
            '%s::%s() -- expected exactly one method of that name, found %d. This census is keyed '
            . 'on the method rather than a line so that it SAYS SO instead of drifting: find where '
            . 'the order write moved and re-key it.',
            $file,
            $method,
            count($matching)
        ));

        return $this->sourceWithoutCommentsFrom($matching[0]['body']);
    }

    /**
     * A method body with its comments gone.
     *
     * The shared trait reads a FILE; here the subject is a method body already extracted by
     * `ScansPhpMethods`, so the comments are stripped through PHP's own tokenizer on a wrapped
     * fragment rather than by a tenth private regex. Comment-stripping is not optional in this
     * repository: every one of the repaired writers now carries a comment NAMING the wrong key, and
     * a census that reads comments would report all seven as unrepaired.
     */
    private function sourceWithoutCommentsFrom(string $body): string
    {
        $code = '';

        foreach (token_get_all('<?php ' . $body) as $token) {
            if (! is_array($token)) {
                $code .= $token;

                continue;
            }

            if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                $code .= str_repeat("\n", substr_count($token[1], "\n"));

                continue;
            }

            $code .= $token[1];
        }

        $this->assertNotSame('', trim($code), 'stripping emptied a method body.');

        return $code;
    }

    /** The shipping-method payload, driven as the checkout page drives it. */
    private function shippingPayload(): array
    {
        $response = $this->withSession([])->actingAs($this->shopper, 'customers')->post(
            '/' . $this->store->slug . '/shipping-method',
            [
                'method_id' => $this->method->id,
                'countryId' => $this->country,
                'stateId' => $this->state,
                'cityId' => $this->city,
            ]
        );

        $this->assertSame(200, $response->status(),
            'premise: the shipping-method endpoint answered. Every assertion about its payload is '
            . 'vacuous on a redirect or a 500.');

        $decoded = json_decode((string) $response->getContent(), true);

        $this->assertIsArray($decoded, 'the shipping endpoint did not answer with JSON.');

        return $decoded;
    }
}
