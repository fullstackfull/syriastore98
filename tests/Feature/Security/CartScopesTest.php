<?php

namespace Tests\Feature\Security;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/**
 * P1-SEC-24 -- the two scopes every basket delete goes through, and the census that keeps raw ones out.
 *
 * `Cart::forGuestCookie()` and `Cart::forCustomer()` exist to refuse an input that SELECTS TOO MUCH: a missing cookie
 * (`where(col, null)` is `IS NULL`, i.e. every logged-in customer's rows) and a customer id that is `''` (MySQL, non-strict:
 * `= 0`, i.e. every guest's rows) or merely typed. See NullCookieCartTest and GatewayReturnBasketClearTest for the routes.
 */
class CartScopesTest extends SecurityTestCase
{
    use RefreshDatabase;

    private function rows(): array
    {
        [$merchant, $store] = $this->makeTenant();
        $product = Product::forceCreate([
            'name' => 'cs-' . uniqid(), 'slug' => 'cs-' . uniqid(), 'product_stock' => 5, 'track_stock' => 1, 'variant_product' => 0,
            'price' => 1, 'sale_price' => 1, 'store_id' => $store->id, 'created_by' => $merchant->id,
        ]);
        $customer = Customer::forceCreate([
            'first_name' => 'Cs', 'last_name' => 'C', 'email' => 'cs-' . uniqid() . '@example.test', 'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('x'), 'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);

        Cart::forceCreate(['customer_id' => $customer->id, 'product_id' => $product->id, 'variant_id' => 0, 'qty' => 1, 'price' => 1, 'store_id' => $store->id]);
        Cart::forceCreate(['customer_id' => 0, 'product_id' => $product->id, 'variant_id' => 0, 'qty' => 1, 'price' => 1, 'store_id' => $store->id, 'cookie_session_id' => 'cs-guest']);

        return [$customer];
    }

    public function test_for_customer_matches_nothing_unless_given_a_positive_integer(): void
    {
        [$customer] = $this->rows();

        foreach ([null, '', 0, '0', -1, '-1', 'abc', '5abc', ' 5', '5 ', 1.5, '1.5', '1e3', [], true, false, new \stdClass()] as $bad) {
            $this->assertSame(0, Cart::withoutGlobalScopes()->forCustomer($bad)->count(), 'forCustomer selected rows for ' . var_export($bad, true));
        }

        $this->assertSame(1, Cart::withoutGlobalScopes()->forCustomer($customer->id)->count(), 'Control: an int id selects that customer\'s basket.');
        $this->assertSame(1, Cart::withoutGlobalScopes()->forCustomer((string) $customer->id)->count(), 'Control: a digit string selects it too.');
        $this->assertSame(0, Cart::withoutGlobalScopes()->forCustomer($customer->id + 1000)->count());
    }

    public function test_for_customer_never_selects_the_guest_rows_that_carry_customer_id_zero(): void
    {
        $this->rows();

        $this->assertSame(1, (int) DB::table('carts')->where('customer_id', 0)->count(), 'Premise: a guest row with customer_id 0 exists.');
        $this->assertSame(0, Cart::withoutGlobalScopes()->forCustomer('')->count());
        $this->assertSame(0, Cart::withoutGlobalScopes()->forCustomer(0)->count());
        $this->assertSame(0, Cart::withoutGlobalScopes()->forCustomer(null)->count());
    }

    /**
     * RATCHET. A basket delete or update keyed on `customer_id` must name the AUTHENTICATED principal's id, or go through
     * Cart::forCustomer(). The only raw ones allowed are listed below, each derived from the principal; a new
     * `Cart::where('customer_id', ...)->delete()` is the defect again. Comments are stripped with the tokenizer (a
     * docblock quoting the old statement is not a statement) and the argument is read with balanced parentheses.
     * `customer_id` may stand anywhere in the statement: it was once looked for right after `Cart::` only.
     */
    public function test_no_host_basket_delete_is_keyed_on_a_raw_customer_id(): void
    {
        $found = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('app'), \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $code = '';
            foreach (token_get_all(file_get_contents($file->getPathname())) as $token) {
                if (is_array($token)) {
                    if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                        continue;
                    }
                    $code .= $token[1];
                } else {
                    $code .= $token;
                }
            }

            $relative = str_replace(base_path() . '/', '', $file->getPathname());
            $offset = 0;

            while (preg_match("/\bCart::[^;]*?[wW]here\(\s*'customer_id'\s*,/", $code, $m, PREG_OFFSET_CAPTURE, $offset)) {
                $argStart = $m[0][1] + strlen($m[0][0]);
                $depth = 1;
                $i = $argStart;
                for ($n = strlen($code); $i < $n && $depth > 0; $i++) {
                    $depth += $code[$i] === '(' ? 1 : ($code[$i] === ')' ? -1 : 0);
                }
                $argument = preg_replace('/\s+/', ' ', trim(substr($code, $argStart, $i - 1 - $argStart)));

                $end = strpos($code, ';', $i);
                $statement = substr($code, $i, ($end === false ? strlen($code) : $end) - $i);

                if (preg_match('/->(delete|update|forceDelete)\(/', $statement)) {
                    $found[] = $relative . ' :: ' . $argument;
                }

                $offset = $i;
            }
        }

        sort($found);

        $this->assertSame([
            // takeOrderedLinesOutOfTheBasket(): the token's own customer, from resolveStoreCustomer() (S19), and only the
            // lines that were ordered.
            'app/Http/Controllers/Api/ApiController.php :: $customerId',
            // cartClear(): the logged-in arm.
            "app/Http/Controllers/CartController.php :: auth('customers')->id()",
        ], $found, 'A basket delete is keyed on a raw customer id. Use Cart::forCustomer(auth(\'customers\')->id()).');
    }

    /**
     * RATCHET, the other half. `forCustomer()` refuses a NON-id; it cannot refuse an id that is the wrong person's.
     * That is decided at the call site, so the call sites' arguments are pinned: the authenticated principal's id, the
     * order writers' pre-computed owner, or a queued line's id (which the queue sites set from the principal). A new
     * `forCustomer($request->customer_id)` would pass the scope and be the defect again, so it fails here.
     */
    public function test_every_for_customer_call_names_the_authenticated_principal(): void
    {
        $arguments = [];
        $matchedExplicit = [];
        $matchedScoped = [];

        /*
         * `GAP-380`-ADJACENT, FOUND BY THE CONSOLIDATED GATES ON 2026-11-29. The loyalty ledger
         * (`MKT-005` / `P05-11`) landed with `ws/loyalty`, one of four branches merged WITHOUT the
         * consolidated gates being re-run, and it brought a SECOND `forCustomer()` -- on
         * `LoyaltyBalance` and `LoyaltyReconciliation` -- which this census picked up as four
         * undeclared failures. Measured: not a defect. The census is short by receiver, exactly as
         * the `CustomerMoneyFigures` exclusion above anticipated.
         *
         * WHY THESE ARE A DIFFERENT QUESTION FROM `Cart`'s, and the contrast is the whole
         * justification. `Cart::scopeForCustomer($query, $customerId)` takes **one** id; the store
         * comes from `StoreScope`, and `Cart` IS one of the eleven models that really filters. So
         * the argument is the ONLY control over whose basket is read, which is why this census
         * pins it. `LoyaltyBalance::forCustomer(int $storeId, int $customerId)` and
         * `LoyaltyReconciliation::forCustomer(int $storeId, int $customerId)` take the store
         * **EXPLICITLY** -- there is no ambient scope to bypass, and a wrong customer id alone
         * cannot cross a tenant boundary.
         *
         * AND THEY ARE NOT EXCLUDED BY RECEIVER, WHICH WOULD HAVE BEEN THE LAZY FIX AND A REAL
         * LOSS. Excluding the class would let a future
         * `LoyaltyBalance::forCustomer($request->store_id, $request->customer_id)` through
         * unseen. Instead each call site is allowed BY FILE, RECEIVER AND ARGUMENTS, so a new
         * call anywhere -- or a change to an existing one -- lands in the census like any other.
         *
         * Each of the four was read before being allowed:
         *   - `CustomerController` derives BOTH from an already-resolved, already-store-checked
         *     `Customer` row (`$customer->store_id`, refusing 0 explicitly so an empty store
         *     matches nothing rather than everything via `whereNull`), deliberately NOT
         *     `getCurrentStore()`, which returns the literal `1` for a `super admin` with an empty
         *     `current_store`.
         *   - `LoyaltyReconciliation::forStore()` plucks its customer ids FROM rows already
         *     filtered by that same `store_id`, so the id is derived from within the store rather
         *     than supplied by anyone.
         */
        $explicitStoreReaders = [
            'app/Http/Controllers/CustomerController.php :: LoyaltyBalance($customerStoreId, (int) $customer->id)',
            'app/Http/Controllers/CustomerController.php :: LoyaltyReconciliation($customerStoreId, (int) $customer->id)',
            'app/Support/Loyalty/LoyaltyReconciliation.php :: LoyaltyBalance($storeId, $customerId)',
            'app/Support/Loyalty/LoyaltyReconciliation.php :: self($storeId, (int) $customerId)',
        ];

        /*
         * p-a-bundles (bundle basket), FOUND BY THE CONSOLIDATED GATES ON 2026-12-07. A THIRD
         * legitimate shape, allowed BY FILE, RECEIVER AND ARGUMENTS and NEVER added to `$allowed`
         * (which would bless `forCustomer($customerId)` in any file, the exact "one careless call
         * site away" the GuardsGatewayReturn note warns of).
         *
         * `BundleBasket::basketRows()` runs `Cart::query()->where('carts.store_id', $storeId)
         * ->forCustomer($customerId)` -- the store is named EXPLICITLY on the same query, so a wrong
         * customer id ALONE cannot cross a tenant boundary, which is the identical reasoning that
         * admits the explicit-store loyalty readers above. It was READ before being allowed:
         *   - the store id is `$store->id` from the route, filtered to a positive int;
         *   - `$customerId` is a `?int` parameter guarded `> 0` before the scope is applied;
         *   - the one EXECUTABLE caller, `BundleSelectionController::remove()`, fills it from
         *     `basketOwner()` = `(int) auth('customers')->user()->id`, and `basketOwner()` refuses a
         *     shopper signed in at another store (P4-F003). `groupsFor()` is the other entry point
         *     and is not wired to any route in `app/` yet.
         * The real control is the caller (P4-F003) and the raw-delete census above, not this entry;
         * a future caller passing `$request->customer_id` is caught there, not here.
         */
        $principalScopedServiceCalls = [
            'app/Services/Commerce/BundleBasket.php :: query($customerId)',
        ];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('app'), \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $code = '';
            foreach (token_get_all(file_get_contents($file->getPathname())) as $token) {
                if (is_array($token)) {
                    if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                        continue;
                    }
                    $code .= $token[1];
                } else {
                    $code .= $token;
                }
            }

            $offset = 0;
            while (preg_match('/(\w+)(?:->|::)forCustomer\(/', $code, $m, PREG_OFFSET_CAPTURE, $offset)) {
                $start = $m[0][1] + strlen($m[0][0]);

                /*
                 * GAP-156. A DIFFERENT `forCustomer()`, ON A DIFFERENT CLASS, and the exclusion is
                 * narrowed to the RECEIVER rather than loosening what an argument may be.
                 *
                 * This census is about `Cart`'s scope: it refuses a non-id and so cannot refuse
                 * the WRONG person's id, which makes the argument the control. `CustomerMoneyFigures`
                 * and `CustomerMoneyTiles` take a `Customer` MODEL and scope every query to that
                 * model's own `store_id` -- there is no id for a caller to substitute. Adding
                 * `$customer` to the `$allowed` list would have been the lazy fix and a real
                 * weakening: `Cart::forCustomer($customer)` would then pass this ratchet too.
                 *
                 * The assertion below pins the premise, so if either class is ever changed to
                 * take an id this exclusion stops being true and the test says so.
                 */
                if (in_array($m[1][0], ['CustomerMoneyFigures', 'CustomerMoneyTiles'], true)) {
                    $depth = 1;
                    for ($i = $start, $n = strlen($code); $i < $n && $depth > 0; $i++) {
                        $depth += $code[$i] === '(' ? 1 : ($code[$i] === ')' ? -1 : 0);
                    }
                    $offset = $i;

                    continue;
                }

                $depth = 1;
                for ($i = $start, $n = strlen($code); $i < $n && $depth > 0; $i++) {
                    $depth += $code[$i] === '(' ? 1 : ($code[$i] === ')' ? -1 : 0);
                }
                $args = preg_replace('/\s+/', ' ', trim(substr($code, $start, $i - 1 - $start)));
                $offset = $i;

                $key = str_replace(base_path() . '/', '', $file->getPathname())
                    . ' :: ' . $m[1][0] . '(' . $args . ')';

                if (in_array($key, $explicitStoreReaders, true)) {
                    $matchedExplicit[] = $key;

                    continue;
                }

                if (in_array($key, $principalScopedServiceCalls, true)) {
                    $matchedScoped[] = $key;

                    continue;
                }

                $arguments[] = $args;
            }
        }

        $allowed = [
            "auth('customers')->id()",      // the gateway returns, cart-remove, change-cart
            '$cartOwnerId',                  // getWhatsappUrl: (int) auth('customers')->id()
            "(int) \$line['customer_id']",   // clearCartLines: lines queued with auth('customers')->id()
        ];

        foreach ([
            \App\Support\Customers\CustomerMoneyFigures::class,
            \App\Support\Customers\CustomerMoneyTiles::class,
        ] as $class) {
            $parameter = (new \ReflectionMethod($class, 'forCustomer'))->getParameters()[0];

            $this->assertSame(\App\Models\Customer::class, (string) $parameter->getType(),
                "PREMISE for the receiver exclusion above: {$class}::forCustomer() takes a Customer "
                . 'model, so there is no id for a caller to substitute. If it ever takes an id it '
                . 'belongs in this census like any other.');
        }

        /*
         * THE ALLOWANCE'S OWN PREMISES, so it cannot quietly stop being true.
         *
         * (a) Every allowed key must have MATCHED. A stale entry -- a call that was moved,
         *     renamed or deleted -- would otherwise sit here forever looking like coverage.
         * (b) Both readers must still take the store EXPLICITLY as their first parameter. That is
         *     the entire reason they are a different question from `Cart`'s single-id scope, so if
         *     either signature ever drops to one argument the allowance is void and this says so.
         */
        sort($matchedExplicit);
        $expected = $explicitStoreReaders;
        sort($expected);
        $this->assertSame($expected, $matchedExplicit,
            'An explicit-store loyalty reader allowance is stale or a new call appeared. Allowed '
            . 'but not found: ' . implode(' | ', array_diff($explicitStoreReaders, $matchedExplicit))
            . ' -- found but not allowed is reported by the main assertion below.');

        sort($matchedScoped);
        $expectedScoped = $principalScopedServiceCalls;
        sort($expectedScoped);
        $this->assertSame($expectedScoped, $matchedScoped,
            'A principal-scoped service forCustomer() allowance is stale or a new one appeared. '
            . 'Allowed but not found: ' . implode(' | ', array_diff($principalScopedServiceCalls, $matchedScoped))
            . ' -- a new call not in the list is reported by the main assertion below.');

        foreach ([
            \App\Support\Loyalty\LoyaltyBalance::class,
            \App\Support\Loyalty\LoyaltyReconciliation::class,
        ] as $class) {
            $parameters = (new \ReflectionMethod($class, 'forCustomer'))->getParameters();

            $this->assertCount(2, $parameters,
                "PREMISE for the explicit-store allowance: {$class}::forCustomer() must take TWO "
                . 'parameters. The allowance exists because the store is named explicitly rather '
                . 'than implied by StoreScope; a one-argument signature would make it Cart\'s '
                . 'question again and the argument the only control.');
            $this->assertSame('storeId', $parameters[0]->getName(),
                "PREMISE: {$class}::forCustomer()'s FIRST parameter must be the store id.");
            $this->assertSame('int', (string) $parameters[0]->getType(),
                "PREMISE: {$class}::forCustomer()'s store id must be typed int, so no object or "
                . 'string can be substituted for it.');
            $this->assertSame('customerId', $parameters[1]->getName(),
                "PREMISE: {$class}::forCustomer()'s SECOND parameter must be the customer id.");
        }

        $this->assertCount(2, (new \ReflectionMethod(\App\Models\Cart::class, 'scopeForCustomer'))->getParameters(),
            'PREMISE for the CONTRAST this whole allowance rests on: Cart::scopeForCustomer() must '
            . 'still be ($query, $customerId) -- one id, with the store supplied by StoreScope. If '
            . 'Cart ever takes an explicit store too, the distinction drawn above dissolves and '
            . 'the allowance must be re-reasoned rather than kept.');

        $this->assertNotEmpty($arguments, 'Premise: the scan found the call sites.');
        $this->assertSame([], array_values(array_diff($arguments, $allowed)),
            'forCustomer() is called with something other than the authenticated principal: ' . implode(' | ', array_diff($arguments, $allowed)));
    }
}
