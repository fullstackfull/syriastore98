<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\OrderRefundController;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * GAP-140 / P04-P6-04 -- THE REMAINING HALVES: P4-F086 (the refund policy toggles are never read
 * server-side), P4-F087 (no mutator records an actor) and P4-F089 (the operator is locked out of
 * the refund list).
 * ==============================================================================================
 *
 * WHAT WAS MEASURED BEFORE ANY CODE WAS CHANGED, because the register's claim had to be confirmed
 * rather than taken on trust -- and RE-MEASURED, because the first write-up of this paragraph said
 * "FOUR files" and then listed three of them. `git grep -n 'OrderRefundSetting|order_refund_settings'`
 * at the parent commit is TEN lines in FIVE files under `app/`. Outside the model's own file, FOUR
 * files, and in not one of them does a value decide anything a WRITER does:
 *
 *   app/Http/Controllers/OrderRefundController.php:7,289        an import, then show() -> a VIEW
 *   app/Http/Controllers/OrderRefundController.php:311,319      the settings WRITER itself
 *   app/Http/Controllers/AccountProfileController.php:31,1646   an import, then order_refund() -> a VIEW
 *   app/Http/Middleware/OrderDocumentAccessGuard.php:283        a COMMENT, nothing else
 *   app/Services/UserDeletionSafety.php:71                      the table as a CASCADE foreign key
 *   resources/views/setting/refund_setting.blade.php:29         renders the three switches
 *
 * `UserDeletionSafety` is the row the first form missed. It reads the table as a foreign key to
 * `users` and never as a toggle, so the claim survived -- but it had to be re-run to know that,
 * which is why the census below is a command over `app/` rather than a remembered count.
 *
 * So all three toggles gated MARKUP and nothing else:
 *
 *   manage_stock    order/refund_details.blade.php:224  shows/hides the "Manage Stock" button
 *   shiping_deduct  order/refund_details.blade.php:141  shows/hides the "Refund Shipping" box
 *   attachment      front_end/pages/refund_order.blade.php:156  shows/hides the shopper's file input
 *
 * AND NOTHING SEEDS THE TABLE. `order_refund_settings` rows exist only once a merchant saves the
 * refund tab (`is_active` defaults to 0, no seeder writes it, `Utility::addNewData()` does not
 * know the table). The settings screen renders an ABSENT row as an OFF switch, so "never
 * configured" and "configured off" are the same claim to the merchant -- which is why the gates
 * below treat them the same way.
 *
 * TWO OF THE THREE ARE ENFORCED HERE AND THE THIRD DELIBERATELY IS NOT.
 *
 *   manage_stock  ENFORCED at `RefundStock()`. A stock movement, so the refusal moves no money.
 *   attachment    ENFORCED at the storefront refund request. An intake decision, no money.
 *   shiping_deduct NOT ENFORCED, and `test_the_shipping_deduction_toggle_is_still_read_by_no_php_writer`
 *                 pins that so a later change has to say why. It decides whether the delivery
 *                 charge is FOLDED INTO THE AMOUNT REFUNDED: the figure arrives at
 *                 `RefundAmonut` as one client-typed number with no breakdown, so the server
 *                 cannot tell a total that includes shipping from one that does not, and any
 *                 enforcement here would change a refund AMOUNT rather than a permission.
 *                 Reported instead of changed.
 *
 * ORACLES. `orders` and `products` are read RAW through `DB::table()`: both models are `Cachable`
 * and under `CACHE_STORE=array` a cached row outlives the write for the rest of the test, which
 * has produced three measured false readings in this repository. `order_refunds` is read raw for a
 * second reason -- `OrderRefund` IS in `config/tenancy.php`'s `scoped_models`, so a plain
 * `OrderRefund::find()` answers against whichever tenant happens to be resolved rather than
 * against the table. `audit_logs` is one of the sixteen models that is NOT `Cachable`, so it may
 * be read either way; it is read raw anyway, for uniformity.
 *
 * It extends `SecurityTestCase` for the same reason `RefundStockCrossDoorTest` does: that base
 * class records the on-disk migrations so `XSS`'s updater gate does not redirect the caller away
 * from the controller before it is reached. Without it every assertion here would pass without
 * exercising anything.
 */
class RefundPolicyEnforcementTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAFklEQVQImWM8ISfHwMDAxMDAwMDAAAANBAEIG3S2BgAAAABJRU5ErkJggg==';

    /** @var list<string> */
    private array $temporary = [];

    /** @var array<string, string>|null  app/'s comment-stripped source, scanned once per process */
    private static ?array $applicationCode = null;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('theme');
        Mail::fake();
    }

    protected function tearDown(): void
    {
        foreach ($this->temporary as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }

    // =============================================================================================
    //  Fixture
    // =============================================================================================

    /** A merchant, their store, and a plan, with `admin_details` forgotten so the fixture is seen. */
    private function tenant(): array
    {
        [$merchant, $store] = $this->makeTenant();

        $planId = DB::table('plans')->insertGetId([
            'name' => 'gap140-plan-' . $this->uniqueFixtureRef(),
            'price' => 0,
            'themes' => '[]',
            'storage_limit' => '100',
            'shipping_method' => 'on',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $merchant->plan_id = $planId;
        $merchant->save();
        Cache::forget('admin_details');

        return [$merchant->fresh(), $store];
    }

    /**
     * Write a refund-policy row exactly as the settings screen's own POST writes it.
     *
     * The READ side the views use is `where('store_id', ...)->pluck('is_active', 'name')` with NO
     * user predicate, while `updateStatus()` writes one row per (store, user, name). So two users
     * of one store produce two rows per name and `pluck` keeps whichever comes last -- recorded
     * rather than relied on; every fixture here writes one row per name.
     */
    private function refundSetting(Store $store, User $as, string $name, int $active): void
    {
        DB::table('order_refund_settings')->insert([
            'name' => $name,
            'user_id' => $as->id,
            'is_active' => $active,
            'store_id' => $store->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function shopper(Store $store): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'Shop',
            'last_name' => 'Per',
            'email' => 'shopper' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'store_id' => $store->id,
            'status' => 1,
            'billable_id' => $store->created_by,
            'billable_type' => User::class,
        ]);
    }

    private function productIn(Store $store, int $stock): int
    {
        return (int) DB::table('products')->insertGetId([
            'name' => 'Widget',
            'slug' => 'widget-' . $this->uniqueFixtureRef(),
            'product_stock' => $stock,
            'variant_product' => 0,
            'track_stock' => 1,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** A DELIVERED order carrying one line of this product. */
    private function order(Store $store, Customer $owner, int $productId, int $qty = 3): Order
    {
        return $this->makeOrder($store, [
            'product_order_id' => 'ORD-' . strtoupper($this->uniqueFixtureRef()),
            'customer_id' => $owner->id,
            'is_guest' => 0,
            'delivered_status' => 1,
            'product_price' => 300,
            'delivery_price' => 20,
            'tax_price' => 0,
            'coupon_price' => 0,
            'final_price' => 320,
            'payment_type' => 'cod',
            /* PAID: since the owner's `J39`-b of 2026-11-30 the refund ceiling is bounded by
               `store_order_financials.paid_amount`, and `makeOrder()` defaults to `Unpaid` -- an
               order nothing was collected on now has nothing refundable, so the pay-out cases
               below would be refused for a reason that is not what they measure. The unpaid shape
               is driven deliberately in `RefundSettlementCarriesTheTaxTest` §B. */
            'payment_status' => 'Paid',
            'product_json' => json_encode([[
                'product_id' => $productId,
                'name' => 'Widget',
                'variant_id' => 0,
                'qty' => $qty,
                'final_price' => 300,
            ]]),
        ]);
    }

    private function handRefund(Order $order, Store $store, string $status, int $productId, int $quantity = 1): int
    {
        return (int) DB::table('order_refunds')->insertGetId([
            'order_id' => $order->id,
            'refund_status' => $status,
            'refund_reason' => 'Other',
            'product_refund_id' => json_encode([[
                'product_refund_id' => $productId,
                'return_price' => 'P',
                'quantity' => $quantity,
            ]]),
            'refund_amount' => 0,
            'store_id' => $store->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function stockOf(int $productId): int
    {
        return (int) DB::table('products')->where('id', $productId)->value('product_stock');
    }

    /**
     * EVERY PHP FILE UNDER `app/`, COMMENT-STRIPPED, keyed by its repository-relative path.
     *
     * THE CENSUSES BELOW ARE SCOPED TO THE WHOLE APPLICATION AND NOT TO A LIST OF FILES I HAPPENED
     * TO LOOK AT. That is failure mode 4 of the skill's census section -- "an exemption scoped to
     * the methods somebody happened to look at" -- and the first form of
     * `test_the_shipping_deduction_toggle_is_still_read_by_no_php_writer` had it: it asked three
     * named files whether they mention `shiping_deduct`, so a fourth file enforcing it would have
     * left the pin green while the claim it exists to protect became false.
     *
     * `static`, because it is the same answer for every case in this class and tokenizing ~690
     * files is a few seconds each time.
     *
     * @return array<string, string>
     */
    private function applicationCode(): array
    {
        if (self::$applicationCode !== null) {
            return self::$applicationCode;
        }

        $root = dirname(__DIR__, 3);
        $code = [];

        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root . '/app', \FilesystemIterator::SKIP_DOTS)
        ) as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $relative = ltrim(str_replace($root, '', $file->getPathname()), '/');
            $code[$relative] = $this->sourceWithoutComments($relative);
        }

        ksort($code);

        return self::$applicationCode = $code;
    }

    /**
     * THE REACHABILITY ASSERTION, run by every census below before it concludes anything.
     *
     * A scan that stopped looking at part of its subject reads exactly like one that looked and
     * found nothing -- which is how a comment-stripper that ate seven code tokens out of
     * `app/Http/Middleware/XSS.php` turned an absence census into a free pass. So each census
     * first proves it is reading the file where the thing it asks about would have to live, and
     * reading code rather than a husk.
     */
    private function assertTheCensusCanSeeTheRefundDoors(array $code): void
    {
        $this->assertGreaterThanOrEqual(
            500,
            count($code),
            'The census read only ' . count($code) . ' files under app/; it cannot be complete.'
        );

        foreach ([
            'app/Http/Controllers/OrderRefundController.php' => 'isTrendingChecked',
            'app/Http/Controllers/AccountProfileController.php' => 'order_refund_request',
            'app/Services/RefundPolicy.php' => 'order_refund_settings',
        ] as $file => $token) {
            $this->assertArrayHasKey($file, $code, $file . ' was not read by the census at all.');
            $this->assertStringContainsString(
                $token,
                $code[$file],
                $file . ': the census read this file but comment-stripping removed ' . $token
                . ', so an absence answer from it would mean nothing.'
            );
        }
    }

    /** @return list<array<string, mixed>> the audit rows for a refund action, raw */
    private function auditRows(string $like = 'refund.'): array
    {
        return DB::table('audit_logs')
            ->where('action', 'like', $like . '%')
            ->orderBy('id')
            ->get()
            ->map(fn ($row) => (array) $row)
            ->all();
    }

    private function asMerchantWithTheRefundPermission(User $merchant): User
    {
        $this->grantPermission($merchant, 'Manage Order Refund Request');

        return $merchant->fresh();
    }

    private function restock(int $refundId)
    {
        return (new OrderRefundController())->RefundStock(
            Request::create('/refund-stock', 'POST', ['refundId' => $refundId])
        );
    }

    private function accept(int $refundId)
    {
        return (new OrderRefundController())->updateRefundStatus(
            Request::create('/update-refund-status', 'POST', ['refund_id' => $refundId])
        );
    }

    private function reject(int $refundId)
    {
        return (new OrderRefundController())->CancelRefundStatus(
            Request::create('/cancel-refund-status', 'POST', ['refund_id' => $refundId, 'subtotal' => 100])
        );
    }

    private function payOut(Order $order, int $refundId, string $amount = '50')
    {
        return (new OrderRefundController())->RefundAmonut(
            Request::create('/refund-amount/' . $order->id, 'POST', [
                'refundId' => $refundId,
                'refund_amount' => $amount,
            ]),
            $order->id
        );
    }

    private function upload(string $clientName, string $bytes): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'gap140');
        file_put_contents($path, $bytes);
        $this->temporary[] = $path;

        return new UploadedFile($path, $clientName, null, null, true);
    }

    private function png(): string
    {
        return (string) base64_decode(self::PNG);
    }

    /** @return list<string> what the faked `theme` disk holds */
    private function stored(): array
    {
        return Storage::disk('theme')->allFiles();
    }

    private function postRefundRequest(Store $store, Customer $customer, Order $order, int $productId, array $files)
    {
        $this->actingAs($customer, 'customers');
        // CLAUDE.md: actingAs on `customers` also makes it the DEFAULT guard, which
        // `getCurrentStore()` reads. Production's default guard is `web` with nobody in it.
        $this->app['auth']->shouldUse('web');

        return $this->post('/' . $store->slug . '/order-refund-request/' . $order->id, [
            'order_id' => $order->id,
            'product_refund_id' => [$productId],
            'quantity' => [1],
            'return_price' => ['P'],
            'product_sub_total' => 100,
            'refund_reason' => 'Other',
            'custom_refund_reason' => 'x',
            'attachments' => $files,
        ]);
    }

    // =============================================================================================
    //  P4-F086 -- THE CENSUS, so the claim "a view only" cannot quietly become false again
    // =============================================================================================

    /**
     * THE CENSUS, KEYED ON THE DECISION RATHER THAN ON A SPELLING.
     *
     * WHAT THE FIRST TWO FORMS GOT WRONG, both recorded because the second looked like a fix.
     * Form one grepped `OrderRefundController` for the literal `manage_stock`. That literal no
     * longer occurs there -- it lives once, in `RefundPolicy` -- so the census failed against the
     * finished fix. Worse, `manage_stock` is a VARIATION-OPTION string all over this application
     * and `attachment` is a form-field name. Measured at the parent commit over `app/*.php`:
     * `'manage_stock'` 53 occurrences in 15 files, `'attachment'` 73 in 14, and NOT ONE of either
     * is this toggle. A census keyed on either string is asking a question whose answer it cannot
     * interpret.
     *
     * Form two keyed on `RefundPolicy::MANAGE_STOCK` in one file and `RefundPolicy::ATTACHMENT` in
     * another. That is still a spelling, in two ways that matter: it is satisfied by any mention of
     * the token anywhere in the file, and it is blind to a THIRD door starting to consult the
     * policy without anybody reading the reasoning.
     *
     * SO THIS ONE ENUMERATES THE DECISION. It scans the comment-stripped source of every PHP file
     * under `app/`, finds each `RefundPolicy::allows(` call, resolves the constant it is asked
     * about, and asserts the resulting (door -> toggle) map is EXACTLY the two this change
     * reviewed. It therefore fails in both directions -- a door that stops consulting the policy,
     * and a door that starts -- which is what `.github/known-test-outcomes.json`'s own gate does
     * for test outcomes and what a completeness claim has to do to be one.
     *
     * TWO SCANS, NOT ONE, because a call site is only resolvable if it names the constant. A door
     * calling `RefundPolicy::allows('manage_stock', ...)` would be invisible to the resolving
     * scan, so the set of files that call the policy AT ALL is collected separately and the two
     * must agree. That is the hole form two would have had.
     *
     * AND THE DECISION ITSELF IS DRIVEN, not inferred from this census: `manage_stock` by
     * `test_the_restock_door_{refuses_when_the_store_turned_manage_stock_off,credits_the_stock_when_the_store_turned_manage_stock_on}`
     * and `attachment` by the two `test_a_refund_request_stores_*_attachment_*` cases, each with
     * its off leg, its on leg and the stored-row oracle. A census proves nothing was missed; those
     * prove the thing works.
     */
    public function test_the_refund_policy_is_consulted_at_exactly_the_doors_this_change_reviewed(): void
    {
        $code = $this->applicationCode();
        $this->assertTheCensusCanSeeTheRefundDoors($code);

        $resolved = [];
        $callers = [];

        foreach ($code as $relative => $source) {
            if (! str_contains($source, 'RefundPolicy::allows(')) {
                continue;
            }

            $callers[] = $relative;

            if (preg_match_all(
                '/RefundPolicy::allows\(\s*(?:\\\\?[A-Za-z0-9_\\\\]*\\\\)?RefundPolicy::([A-Z][A-Z0-9_]*)\b/',
                $source,
                $matches
            )) {
                $constants = array_values(array_unique($matches[1]));
                sort($constants);
                $resolved[$relative] = $constants;
            }
        }

        /*
         * THE THIRD TOGGLE ARRIVED WITH THE OWNER'S `J1` RULING OF 2026-12-02, which is exactly
         * what this census is for: it failed in the "a door has started consulting the policy"
         * direction, and the change could not be made without reading this file's header and
         * `GAP-140`'s row. *"Honour the merchant's disclosed deduct-shipping refund policy where
         * applicable. Never deduct shipping twice."*
         *
         * **`SHIPPING_DEDUCT` HAS MOVED, AND THE OLD SENTENCE IS KEPT BECAUSE IT RECORDS THE
         * SHAPE THAT WAS WRONG.** It read: *"`SHIPPING_DEDUCT` is consulted in
         * `OrderRefundController` alongside `MANAGE_STOCK` -- the settlement door and the restock
         * door are both in that file -- so its entry carries two constants and the sort order is
         * the one `sort()` gives."* True, and the settlement door was asking about a CLIENT FLAG
         * while the ceiling granted the money regardless (`GAP-1100`).
         *
         * `GAP-1100`: `SHIPPING_DEDUCT` MOVED TO THE CEILING, so its entry moved with it. The
         * controller keeps `MANAGE_STOCK` -- the restock door is still there -- and the settlement
         * door now reads the entitlement's own `shipping_offered` rather than asking the policy a
         * second time. THREE enforced toggles at THREE doors, which is the property; see the
         * one-door case below for the argument.
         */
        $this->assertSame(
            [
                'app/Http/Controllers/AccountProfileController.php' => ['ATTACHMENT'],
                'app/Http/Controllers/OrderRefundController.php' => ['MANAGE_STOCK'],
                'app/Services/RefundIntegrityService.php' => ['SHIPPING_DEDUCT'],
                /* RESTORED AT INTEGRATION, 2026-12-02. `J40`'s optional inspection policy is a
                   FOURTH enforced toggle at a fourth door: `ReturnInspection` decides whether
                   returned units may re-enter sellable stock. The returns lane declared it on its
                   own branch; I resolved this file's merge conflict by taking HEAD and re-deriving,
                   which dropped the declaration -- and this census caught it, which is the whole
                   reason that resolution was safe to make. A census asserting in both directions
                   cannot lose a declaration silently. */
                'app/Services/ReturnInspection.php' => ['REQUIRE_INSPECTION'],
                /* ADDED 2026-12-07 at integration. `ReturnInspectionQueue::forStore()` READS the
                   same `REQUIRE_INSPECTION` toggle to set the queue's `inspection_required` display
                   flag -- it surfaces WHETHER this store requires inspection, and does NOT enforce
                   (enforcement is `ReturnInspection::restockEligibility()`, the entry above). A
                   read-for-display is not the "second opinion" hazard the one-door SHIPPING_DEDUCT
                   case guards against: both consult the one per-store boolean through
                   `RefundPolicy::allows()`, so they cannot diverge. Declared here because this map
                   enumerates every door that CONSULTS the policy, enforcing or not; the `assertSame`
                   is order-sensitive and this sorts after `app/Services/` under ksort. */
                'app/Support/Orders/ReturnInspectionQueue.php' => ['REQUIRE_INSPECTION'],
            ],
            $resolved,
            'The set of doors that decide on the store refund policy has changed. GAP-140 enforces '
            . 'MANAGE_STOCK and ATTACHMENT, and J1 added SHIPPING_DEDUCT; nothing else is enforced '
            . 'deliberately -- read those rows, and this file\'s header, before adding to or '
            . 'removing from this set. Found: ' . json_encode($resolved)
        );

        $this->assertSame(
            array_keys($resolved),
            $callers,
            'A file calls RefundPolicy::allows() without naming one of the class\'s constants, so '
            . 'the census above cannot see which toggle it decides on. Pass the constant. Callers: '
            . json_encode($callers)
        );
    }

    /**
     * THE GATE MUST READ THE NAME THE FORM WRITES, and that is asserted against the form itself
     * rather than against a list I typed twice.
     *
     * A constant spelled `manage-stock`, or a settings form renamed to post `restock`, would leave
     * both gates permanently closed with every behavioural test above still green -- the gate would
     * ask about a row that never exists, and default-deny would answer false for ever. Nothing else
     * in this file can see that, because every fixture here writes the row through the constant.
     */
    public function test_each_enforced_constant_is_a_name_the_settings_form_actually_posts(): void
    {
        $form = $this->sourceWithoutComments('resources/views/setting/refund_setting.blade.php');

        foreach ([
            \App\Services\RefundPolicy::MANAGE_STOCK,
            \App\Services\RefundPolicy::ATTACHMENT,
            /* `J1`: measured at `refund_setting.blade.php:58-59` -- a hidden `0` and a switch `1`
               under the same name, which is why "absent is off" and "saved off" are one claim. */
            \App\Services\RefundPolicy::SHIPPING_DEDUCT,
        ] as $name) {
            $this->assertStringContainsString(
                'name="' . $name . '"',
                $form,
                'resources/views/setting/refund_setting.blade.php posts no field called ' . $name
                . ', so the gate reading it can never be satisfied.'
            );
        }
    }

    /**
     * **INVERTED ON 2026-12-02 BY THE OWNER'S `J1` RULING.** The toggle IS enforced now, at exactly
     * one place, and this case asserts that rather than its absence.
     * ============================================================================================
     *
     * WHAT THIS CASE USED TO SAY, kept verbatim because the reasoning is the record of why the
     * question needed an owner and not an engineer: *"THE DELIBERATE NON-ENFORCEMENT, PINNED OVER
     * THE WHOLE OF `app/`. ... WHY IT IS NOT ENFORCED is a money question and therefore not mine to
     * settle: `RefundAmonut()` zeroes `orders.delivery_price` on the client's `isTrendingChecked`
     * flag and then recomputes `orders.final_price` FROM that column in the same transaction, so
     * honouring a switched-off toggle would raise `final_price` by the delivery charge ... If this
     * assertion fails, somebody has enforced it: read GAP-140's row and get an owner decision
     * first."* Its first form asked three named files, and `shiping_deduct` occurred in NO php file
     * under `app/` at all -- 0 of 688 at that commit -- so the question was widened to the whole
     * application, which is the form it keeps.
     *
     * THE RULING, VERBATIM: *"Honour the merchant's disclosed deduct-shipping refund policy where
     * applicable. **Never deduct shipping twice.** Do not apply retrospective financial changes.
     * Preserve statutory and customer refund rights."* So the instruction above was followed: the
     * owner decision exists, and this is it.
     *
     * AND THE OLD REASONING'S PREMISE HAD ALREADY BEEN CORRECTED, which matters for reading it:
     * `RefundPolicy`'s own docblock records that `OrderEntitlementReversal::amountToReverse()` takes
     * the `order_paid` WALLET TRANSACTION amount and falls back to
     * `store_order_financials.paid_amount` -- `final_price` appears in that file only inside a
     * `Log::critical` payload. So the figure the toggle moves is a revenue and metrics one, not a
     * payout. The enforcement here additionally cannot move it at all, because it REFUSES the
     * request rather than ignoring the flag: a refused request writes nothing, which is also the
     * ruling's *"do not apply retrospective financial changes"*.
     *
     * STILL APPLICATION-WIDE, AND STILL FAILING IN BOTH DIRECTIONS: the toggle must be read, and
     * read in exactly one place. A second door consulting it is a second opinion about one
     * merchant's disclosed terms, which is how the two views that render the box came to disagree
     * with the handler in the first place.
     */
    public function test_the_shipping_deduction_toggle_is_read_at_exactly_one_door(): void
    {
        $code = $this->applicationCode();
        $this->assertTheCensusCanSeeTheRefundDoors($code);

        $readers = [];

        foreach ($code as $relative => $source) {
            if (str_contains($source, 'shiping_deduct')
                || str_contains($source, 'RefundPolicy::SHIPPING_DEDUCT')) {
                $readers[] = $relative;
            }
        }

        sort($readers);

        /*
         * `GAP-1100` -- THE SET MOVED, DELIBERATELY, AND IT IS STILL EXACTLY ONE ENFORCING DOOR.
         *
         * It was `{OrderRefundController, RefundPolicy}`: the controller asked the policy about the
         * `isTrendingChecked` flag. That gate guarded the FLAG and not the MONEY --
         * `refundEntitlementLimit()`'s shipping arm granted the recorded shipping unconditionally,
         * so an unticked request against a policy-OFF store was paid it (measured: 540.00 where
         * 520.00 was right). The read moved to the method that decides what may be refunded; the
         * controller's refusal and the screen's render condition now take the ANSWER that method
         * reports (`shipping_offered`) rather than asking again.
         *
         * So the property this case asserts is unchanged -- ONE opinion about one merchant's
         * disclosed terms -- and only the file holding it is different. Relaxing the set to "one or
         * two files" would have been the wrong edit: the direction that bites is an EXTRA reader.
         */
        $this->assertSame(
            [
                /* The ceiling that decides whether this refund may include the shipping. */
                'app/Services/RefundIntegrityService.php',
                /* And the constant's own declaration -- the one place the column name is spelled. */
                'app/Services/RefundPolicy.php',
            ],
            $readers,
            'J1 enforces shiping_deduct in the refund ENTITLEMENT and nowhere else, so this set '
            . 'fails in BOTH directions. A MISSING file means the enforcement has been removed -- '
            . 'read J1, GAP-140 and GAP-1100 before restoring the old non-enforcement pin. An '
            . 'EXTRA file is a second opinion about one merchant\'s disclosed terms, which is how '
            . 'the views that render the box came to disagree with the handler in the first place. '
            . 'Found in: ' . json_encode($readers)
        );
    }

    /**
     * THE CHAIN THAT MAKES `shiping_deduct` A MONEY TOGGLE, pinned so the reason above cannot go
     * stale in silence.
     *
     * NO LINE NUMBERS. The first write-up of this cited two, and an edit of mine to the same file
     * moved both before the change was even committed -- which CLAUDE.md records as the commonest
     * way a correct claim becomes a false one. The ORDER is what matters, so the order is what is
     * asserted: the flag zeroes `delivery_price`, and `final_price` is recomputed from
     * `delivery_price` AFTER it, inside the same method.
     */
    public function test_the_shipping_flag_still_reaches_the_order_total(): void
    {
        $code = $this->applicationCode()['app/Http/Controllers/OrderRefundController.php'];

        $zeroed = strpos($code, "\$order['delivery_price'] = 0.0;");
        $recomputed = strpos($code, '$order->final_price = max(0.0, $grandTotal);');

        $this->assertNotFalse($zeroed, 'The isTrendingChecked flag no longer zeroes delivery_price.');
        $this->assertNotFalse($recomputed, 'The settlement no longer recomputes final_price.');

        $this->assertLessThan(
            $recomputed,
            $zeroed,
            'delivery_price is now zeroed AFTER final_price is recomputed, so the two no longer '
            . 'form the chain GAP-140 declined to touch. Re-read that reasoning.'
        );

        $this->assertStringContainsString(
            '(float) $order->delivery_price',
            substr($code, (int) $zeroed, (int) $recomputed - (int) $zeroed),
            'final_price is no longer recomputed from delivery_price, so shiping_deduct may no '
            . 'longer be a money toggle. That would change GAP-140\'s disposition: re-measure it.'
        );
    }

    // =============================================================================================
    //  P4-F086 -- manage_stock, ENFORCED
    // =============================================================================================

    /**
     * The merchant switched Manage Stock OFF and the server restored the goods anyway.
     *
     * Both halves are asserted: the refusal AND the stock. A status assertion on its own passes if
     * the endpoint 500s for everybody.
     */
    public function test_the_restock_door_refuses_when_the_store_turned_manage_stock_off(): void
    {
        [$merchant, $store] = $this->tenant();
        $merchant = $this->asMerchantWithTheRefundPermission($merchant);
        $this->refundSetting($store, $merchant, 'manage_stock', 0);

        $customer = $this->shopper($store);
        $productId = $this->productIn($store, 10);
        $order = $this->order($store, $customer, $productId);
        $refundId = $this->handRefund($order, $store, OrderRefundController::STATE_ACCEPT, $productId);

        $this->actingAs($merchant, 'web');

        $response = $this->restock($refundId);

        $this->assertSame(
            403,
            $response->getStatusCode(),
            'A store with manage_stock off must be refused the restock door; got '
            . $response->getStatusCode() . ' ' . $response->getContent()
        );

        $this->assertSame(
            10,
            $this->stockOf($productId),
            'The refused restock still credited stock, which is the defect itself.'
        );

        $this->assertSame(
            0,
            DB::table('order_notes')
                ->where('note_type', OrderRefundController::stockRestoredNoteType($refundId))
                ->count(),
            'A refused restock must not stamp the idempotency marker: it would block a legitimate '
            . 'credit for ever once the setting is switched on.'
        );
    }

    /**
     * NEVER CONFIGURED IS THE SAME CLAIM AS CONFIGURED OFF, because the settings screen renders an
     * absent row as an OFF switch and nothing seeds the table. This is the case that changes
     * behaviour for the largest number of merchants, so it is a case of its own.
     */
    public function test_the_restock_door_refuses_a_store_that_never_configured_refund_settings(): void
    {
        [$merchant, $store] = $this->tenant();
        $merchant = $this->asMerchantWithTheRefundPermission($merchant);

        $this->assertSame(
            0,
            DB::table('order_refund_settings')->where('store_id', $store->id)->count(),
            'Premise: this store has no refund-policy rows at all.'
        );

        $customer = $this->shopper($store);
        $productId = $this->productIn($store, 10);
        $order = $this->order($store, $customer, $productId);
        $refundId = $this->handRefund($order, $store, OrderRefundController::STATE_ACCEPT, $productId);

        $this->actingAs($merchant, 'web');

        $response = $this->restock($refundId);

        $this->assertSame(403, $response->getStatusCode(), $response->getContent());
        $this->assertSame(10, $this->stockOf($productId));
    }

    /**
     * THE CONTROL. Without it every assertion above passes with the door bricked shut, which is
     * the commonest way a policy test passes for the wrong reason.
     */
    public function test_the_restock_door_credits_the_stock_when_the_store_turned_manage_stock_on(): void
    {
        [$merchant, $store] = $this->tenant();
        $merchant = $this->asMerchantWithTheRefundPermission($merchant);
        $this->refundSetting($store, $merchant, 'manage_stock', 1);

        $customer = $this->shopper($store);
        $productId = $this->productIn($store, 10);
        $order = $this->order($store, $customer, $productId);
        $refundId = $this->handRefund($order, $store, OrderRefundController::STATE_ACCEPT, $productId);

        $this->actingAs($merchant, 'web');

        $response = $this->restock($refundId);

        $this->assertSame(
            200,
            $response->getStatusCode(),
            'A store with manage_stock ON must still be able to restock: ' . $response->getContent()
        );

        $this->assertSame(
            11,
            $this->stockOf($productId),
            'Premise: with the policy on, the one refunded unit comes back.'
        );
    }

    /**
     * THE REFUSAL MUST NOT LEAK. Ownership and state are decided BEFORE the policy, so a merchant
     * naming another tenant's refund id still gets the uniform 404 and learns nothing about
     * whether that store has the toggle on.
     */
    public function test_a_foreign_refund_id_still_answers_404_whatever_the_policy_says(): void
    {
        [$owner, $theirStore] = $this->tenant();
        $this->refundSetting($theirStore, $owner, 'manage_stock', 1);
        $customer = $this->shopper($theirStore);
        $productId = $this->productIn($theirStore, 10);
        $order = $this->order($theirStore, $customer, $productId);
        $refundId = $this->handRefund($order, $theirStore, OrderRefundController::STATE_ACCEPT, $productId);

        [$attacker] = $this->tenant();
        $attacker = $this->asMerchantWithTheRefundPermission($attacker);
        $this->actingAs($attacker, 'web');

        $response = $this->restock($refundId);

        $this->assertSame(
            404,
            $response->getStatusCode(),
            'A refund outside the caller\'s tenant must answer 404, not a policy refusal: '
            . $response->getContent()
        );

        $this->assertSame(10, $this->stockOf($productId));
    }

    /**
     * THE LAST HOP OF THE ORDERING, AND NOTHING PINNED IT UNTIL AN INDEPENDENT REVIEW SAID SO.
     *
     * The gate sits behind FOUR things: the permission, the refund lookup, the state guard and the
     * ORDER lookup. Three of those had a case. The fourth did not, and the review proved it by
     * measurement rather than by reading: moving the gate back above `Order::where('store_id', ...)`
     * left the whole suite GREEN.
     *
     * The one case with the discriminating shape already existed --
     * `RefundStockCrossDoorTest::test_negative_ownership_another_stores_refund_cannot_credit_this_stores_stock`
     * drives a refund whose ROW is in the caller's tenant and whose ORDER is not -- but the same
     * commit that moved the gate gave that store `allowsRestock()`, so with the policy ON it answers
     * 404 under BOTH placements. Satisfying its own premise is what cost it the discrimination.
     *
     * SO THIS CASE TURNS THE POLICY OFF, which is what makes the two placements disagree:
     *
     *   gate AFTER  the order lookup (correct): the order is foreign      -> 404
     *   gate BEFORE the order lookup (defect):  the policy is off         -> 403
     *
     * 404 IS THE ASSERTION, not "not 403", because the uniform 404 is the actual claim: every
     * ownership failure on this door answers exactly what a refund that exists nowhere answers, so
     * a caller learns nothing about another tenant's rows from the status they get back.
     */
    public function test_a_foreign_order_answers_404_even_when_the_policy_would_also_refuse(): void
    {
        [$owner, $theirStore] = $this->tenant();
        $theirCustomer = $this->shopper($theirStore);
        $theirProduct = $this->productIn($theirStore, 10);
        $theirOrder = $this->order($theirStore, $theirCustomer, $theirProduct);

        [$merchant, $store] = $this->tenant();
        $merchant = $this->asMerchantWithTheRefundPermission($merchant);

        // The policy is OFF for the caller's own store: that is what makes this case able to tell
        // the two placements apart. With it on, the order predicate answers 404 either way.
        $this->refundSetting($store, $merchant, 'manage_stock', 0);

        // The refund ROW is the caller's; the ORDER it names is the other store's.
        $refundId = $this->handRefund($theirOrder, $store, OrderRefundController::STATE_ACCEPT, $theirProduct);

        $this->assertSame(
            $store->id,
            (int) DB::table('order_refunds')->where('id', $refundId)->value('store_id'),
            'Premise: the refund row is inside the caller\'s tenant, so findRefundInCurrentStore() resolves it.'
        );

        $this->actingAs($merchant, 'web');

        $response = $this->restock($refundId);

        $this->assertSame(
            404,
            $response->getStatusCode(),
            'A refund naming another store\'s ORDER must answer the uniform 404, not the policy\'s '
            . '403: the policy gate belongs BEHIND the order lookup, or an ownership failure becomes '
            . 'distinguishable from a refund that exists nowhere. Got '
            . $response->getStatusCode() . ' ' . $response->getContent()
        );

        $this->assertSame(10, $this->stockOf($theirProduct), 'and no stock moved in the other store.');
    }

    /**
     * A refund that is not yet accepted is refused for its STATE, not for the policy -- the order
     * of the two checks, asserted rather than assumed, because a policy refusal placed first would
     * hide the state machine.
     */
    public function test_an_unaccepted_refund_is_still_refused_for_its_state(): void
    {
        [$merchant, $store] = $this->tenant();
        $merchant = $this->asMerchantWithTheRefundPermission($merchant);
        $this->refundSetting($store, $merchant, 'manage_stock', 1);

        $customer = $this->shopper($store);
        $productId = $this->productIn($store, 10);
        $order = $this->order($store, $customer, $productId);
        $refundId = $this->handRefund($order, $store, OrderRefundController::STATE_PROCESSING, $productId);

        $this->actingAs($merchant, 'web');

        $response = $this->restock($refundId);

        $this->assertSame(422, $response->getStatusCode(), $response->getContent());
        $this->assertStringContainsString('accepted', (string) $response->getContent());
    }

    /**
     * THE GATE FAILS CLOSED INSTEAD OF THROWING, and this is the case that found it.
     *
     * `RefundPolicy::allows()` had no catch. Running GAP-140's blast radius turned up
     * `Feature\Commerce\RefundStockIdempotencyTest`, which builds a minimal schema by hand with no
     * `order_refund_settings` table, and the read raised `no such table: order_refund_settings`
     * out of a GATE: nine cases failed as ERRORS. At this door that is only a worse status -- 500
     * where 403 was meant, before any write. At the STOREFRONT door the refund is already
     * COMMITTED by then, so a throw hands the shopper HTTP 500 over a return that WAS recorded --
     * the half-written answer that invites them to send it twice;
     * `test_a_refund_request_answers_the_shopper_when_the_policy_cannot_be_read` drives that half.
     *
     * THE POLICY ROW IS PRESENT AND SET TO 1 HERE, deliberately, so that the only thing capable of
     * refusing is the unreadable table. Without that the case would pass with the catch deleted,
     * because "absent row" and "unreadable table" would both be denials and the test could not
     * tell the two readings apart.
     */
    public function test_the_restock_door_refuses_rather_than_crashing_when_the_policy_cannot_be_read(): void
    {
        [$merchant, $store] = $this->tenant();
        $merchant = $this->asMerchantWithTheRefundPermission($merchant);
        $this->refundSetting($store, $merchant, 'manage_stock', 1);

        $customer = $this->shopper($store);
        $productId = $this->productIn($store, 10);
        $order = $this->order($store, $customer, $productId);
        $refundId = $this->handRefund($order, $store, OrderRefundController::STATE_ACCEPT, $productId);

        $this->actingAs($merchant, 'web');

        // The premise, asserted: with the table readable and the row set to 1 this store restocks.
        $this->assertTrue(
            \App\Services\RefundPolicy::allows(\App\Services\RefundPolicy::MANAGE_STOCK, $store->id),
            'Premise: the policy says yes, so only the unreadable table can refuse below.'
        );

        \Illuminate\Support\Facades\Schema::drop('order_refund_settings');

        $response = $this->restock($refundId);

        $this->assertSame(
            403,
            $response->getStatusCode(),
            'An unreadable policy table must REFUSE the door, not crash it: '
            . $response->getStatusCode() . ' ' . $response->getContent()
        );

        $this->assertSame(10, $this->stockOf($productId), 'No stock may move on a refusal.');
        $this->assertSame([], $this->auditRows(), 'A crashed or refused door must sign no audit row.');
    }

    /**
     * A THROWABLE THAT IS NOT A `QueryException` IS STILL A REFUSAL, not a 500.
     *
     * The catch in `RefundPolicy::allows()` was `\Illuminate\Database\QueryException` while the
     * docblock beside it claimed the gate "cannot throw". An independent review named the gap: an
     * `\Error`/`\TypeError`, the `LogicException` `Connection::reconnect()` raises on a lost
     * connection, and a throw from the `Log::warning` inside the catch itself all escaped. The
     * catch is now `\Throwable`, and this is the case that can tell the two apart -- nothing else
     * in this file can, because every other leg reaches the gate through a real query and gets a
     * `QueryException`.
     *
     * DRIVEN AT THE SERVICE, not over HTTP, deliberately: the only way to raise a non-query
     * throwable from inside that one statement is to replace what `DB::table()` resolves to, and
     * doing that to a whole HTTP request would break the fixture, `RefreshDatabase` and the
     * refusal's own logger. The swap is undone in a `finally` and the facade's resolved instance
     * cleared on both sides, so nothing leaks into the next case.
     */
    public function test_the_policy_refuses_rather_than_escaping_a_throwable_that_is_not_a_query_exception(): void
    {
        [, $store] = $this->tenant();

        $realDb = $this->app['db'];

        $this->app->instance('db', new class {
            public function table($table)
            {
                throw new \TypeError('a throwable that is not a QueryException: ' . $table);
            }
        });
        DB::clearResolvedInstances();

        try {
            $this->assertFalse(
                \App\Services\RefundPolicy::allows(\App\Services\RefundPolicy::MANAGE_STOCK, $store->id),
                'A non-query throwable escaped the gate instead of being refused. At the storefront '
                . 'door that is a 500 over a refund that was already committed.'
            );
        } finally {
            $this->app->instance('db', $realDb);
            DB::clearResolvedInstances();
        }

        // The premise, so the case cannot pass because the swap never took: the real connection is
        // back and answering.
        $this->assertSame(
            0,
            DB::table('order_refund_settings')->where('store_id', $store->id)->count(),
            'Premise: the real database is restored, so the assertion above was about the swap.'
        );
    }

    /**
     * THE STOREFRONT HALF -- AND THE ASSERTION IS THE ANSWER THE SHOPPER GETS, not the row, which
     * is a correction this case earned by being vacuous.
     *
     * Its first form asserted that `order_refunds` still held a row, on the stated premise that a
     * throw from the gate would "lose the shopper's whole refund request". MUTATING THE CATCH AWAY
     * LEFT IT GREEN, which is the only reason the premise got checked: the refund is built and
     * `save()`d at `AccountProfileController` :1959 inside its own transaction, and the attachment
     * gate is at :2007 -- AFTER it. So the row survives a throw either way and that assertion
     * could not tell the two readings apart (failure mode 9).
     *
     * WHAT A THROW REALLY DOES IS WORSE-SHAPED THAN "LOSES IT": the return is COMMITTED and the
     * shopper is handed HTTP 500, so they cannot tell whether it was recorded and the natural move
     * is to send it again. That is the half-written state CLAUDE.md names -- a 500 after a commit
     * is not a refusal. So this asserts the shopper is told it succeeded, which is the only thing
     * the catch actually changes here, and the row and the file alongside it.
     */
    public function test_a_refund_request_answers_the_shopper_when_the_policy_cannot_be_read(): void
    {
        [$merchant, $store] = $this->tenant();
        $this->refundSetting($store, $merchant, 'attachment', 1);

        $customer = $this->shopper($store);
        $productId = $this->productIn($store, 10);
        $order = $this->order($store, $customer, $productId);

        \Illuminate\Support\Facades\Schema::drop('order_refund_settings');

        $response = $this->postRefundRequest($store, $customer, $order, $productId, [$this->upload('proof.png', $this->png())]);

        $response->assertStatus(302);
        $response->assertSessionHas('success');

        $this->assertNotNull(
            DB::table('order_refunds')->where('order_id', $order->id)->first(),
            'The refund request itself must still be recorded: ' . json_encode(session('error'))
        );

        $this->assertSame(
            [],
            $this->stored(),
            'and the file is still not stored, because the gate fails CLOSED: ' . json_encode($this->stored())
        );
    }

    // =============================================================================================
    //  P4-F086 -- attachment, ENFORCED
    // =============================================================================================

    /**
     * The merchant switched Attachments OFF, the storefront stopped rendering the file input, and
     * the server went on accepting and storing files posted to it.
     *
     * The refund itself must still be RECORDED: this is an intake policy, not a reason to lose a
     * shopper's return. Both are asserted.
     */
    public function test_a_refund_request_stores_no_attachment_when_the_store_turned_attachments_off(): void
    {
        [$merchant, $store] = $this->tenant();
        $this->refundSetting($store, $merchant, 'attachment', 0);

        $customer = $this->shopper($store);
        $productId = $this->productIn($store, 10);
        $order = $this->order($store, $customer, $productId);

        $this->postRefundRequest($store, $customer, $order, $productId, [$this->upload('proof.png', $this->png())]);

        $this->assertSame(
            [],
            $this->stored(),
            'A shopper stored a file through the refund door of a store whose merchant switched '
            . 'attachments off: ' . json_encode($this->stored())
        );

        $row = DB::table('order_refunds')->where('order_id', $order->id)->first();

        $this->assertNotNull($row, 'The refund request itself must still be recorded.');
        $this->assertEmpty(
            json_decode((string) ($row->attachments ?? ''), true) ?: [],
            'order_refunds.attachments must be empty when the store accepts no attachments, got '
            . var_export($row->attachments ?? null, true)
        );
    }

    /** THE CONTROL: with the policy on, the same request stores the file. */
    public function test_a_refund_request_stores_an_attachment_when_the_store_turned_attachments_on(): void
    {
        [$merchant, $store] = $this->tenant();
        $this->refundSetting($store, $merchant, 'attachment', 1);

        $customer = $this->shopper($store);
        $productId = $this->productIn($store, 10);
        $order = $this->order($store, $customer, $productId);

        $this->postRefundRequest($store, $customer, $order, $productId, [$this->upload('proof.png', $this->png())]);

        $this->assertCount(
            1,
            $this->stored(),
            'Premise: with the policy ON the refund door stores a PNG. Files: '
            . json_encode($this->stored()) . ' Error: ' . json_encode(session('error'))
        );

        $row = DB::table('order_refunds')->where('order_id', $order->id)->first();

        $this->assertCount(
            1,
            json_decode((string) $row->attachments, true) ?: [],
            'order_refunds.attachments must name the stored file.'
        );
    }

    /** Never configured reads as off here too, for the same reason it does at the restock door. */
    public function test_a_refund_request_stores_no_attachment_for_a_store_that_never_configured_refund_settings(): void
    {
        [, $store] = $this->tenant();

        $this->assertSame(
            0,
            DB::table('order_refund_settings')->where('store_id', $store->id)->count(),
            'Premise: this store has no refund-policy rows at all.'
        );

        $customer = $this->shopper($store);
        $productId = $this->productIn($store, 10);
        $order = $this->order($store, $customer, $productId);

        $this->postRefundRequest($store, $customer, $order, $productId, [$this->upload('proof.png', $this->png())]);

        $this->assertSame([], $this->stored(), json_encode($this->stored()));
        $this->assertNotNull(
            DB::table('order_refunds')->where('order_id', $order->id)->first(),
            'The refund request itself must still be recorded.'
        );
    }

    // =============================================================================================
    //  P4-F089 -- the operator is locked out of the refund list
    // =============================================================================================

    /**
     * `index()` gated on `isAbleTo('Manage Order Refund Request')` with NO operator limb, while
     * its five mutating siblings share a predicate that tests the operator FIRST. `isAbleTo()`
     * alone refuses the platform operator, so the operator could accept, reject, restock and pay
     * out a refund and could not open the list of them.
     */
    public function test_the_platform_operator_can_open_the_refund_list(): void
    {
        [, $store] = $this->tenant();
        $operator = $this->makePlatformAdmin(['current_store' => $store->id]);

        $this->assertFalse(
            $operator->isAbleTo('Manage Order Refund Request'),
            'Premise: isAbleTo() alone refuses the platform operator, which is why the limb is needed.'
        );

        $response = $this->actingAs($operator, 'web')->get('/refund-request');

        $this->assertNotSame(
            302,
            $response->getStatusCode(),
            'The platform operator was redirected away from the refund list: '
            . json_encode(session('error'))
        );
        $this->assertSame(200, $response->getStatusCode());
    }

    /** THE CONTROL on the other side: the gate still refuses somebody who holds nothing. */
    public function test_a_staff_member_without_the_permission_still_cannot_open_the_refund_list(): void
    {
        [$merchant] = $this->tenant();
        $staff = $this->makeStaff($merchant);

        $response = $this->actingAs($staff, 'web')->get('/refund-request');

        $this->assertSame(
            302,
            $response->getStatusCode(),
            'A staff member with no refund permission must still be refused the list.'
        );
    }

    /** And the merchant who holds the permission still gets in. */
    public function test_a_merchant_holding_the_permission_can_open_the_refund_list(): void
    {
        [$merchant] = $this->tenant();
        $merchant = $this->asMerchantWithTheRefundPermission($merchant);

        $response = $this->actingAs($merchant, 'web')->get('/refund-request');

        $this->assertSame(200, $response->getStatusCode());
    }

    // =============================================================================================
    //  P4-F087 -- actor attribution
    // =============================================================================================

    /**
     * Four state-changing mutators recorded nobody. `audit_logs` is the mechanism this application
     * already uses for exactly this (18 call sites before this change) and needs no migration.
     *
     * `updateFinalPrice` is deliberately absent from this set and that is a measurement, not an
     * omission: it reads `$request->finalPrice`, formats it and returns it. It persists NOTHING,
     * so there is no actor to attribute to a change that did not happen.
     */
    public function test_accepting_a_refund_records_who_accepted_it(): void
    {
        [$merchant, $store] = $this->tenant();
        $merchant = $this->asMerchantWithTheRefundPermission($merchant);
        $customer = $this->shopper($store);
        $productId = $this->productIn($store, 10);
        $order = $this->order($store, $customer, $productId);
        $refundId = $this->handRefund($order, $store, OrderRefundController::STATE_PROCESSING, $productId);

        $this->actingAs($merchant, 'web');
        $response = $this->accept($refundId);

        $this->assertSame(200, $response->getStatusCode(), $response->getContent());

        $rows = $this->auditRows('refund.accepted');

        $this->assertCount(1, $rows, 'Accepting a refund must record exactly one audit row.');
        $this->assertSame($merchant->id, (int) $rows[0]['user_id'], 'The row must name the acting user.');
        $this->assertSame($store->id, (int) $rows[0]['store_id']);
        $this->assertSame($refundId, (int) $rows[0]['subject_id']);
    }

    public function test_rejecting_a_refund_records_who_rejected_it(): void
    {
        [$merchant, $store] = $this->tenant();
        $merchant = $this->asMerchantWithTheRefundPermission($merchant);
        $customer = $this->shopper($store);
        $productId = $this->productIn($store, 10);
        $order = $this->order($store, $customer, $productId);
        $refundId = $this->handRefund($order, $store, OrderRefundController::STATE_PROCESSING, $productId);

        $this->actingAs($merchant, 'web');
        $response = $this->reject($refundId);

        $this->assertSame(200, $response->getStatusCode(), $response->getContent());

        $rows = $this->auditRows('refund.rejected');

        $this->assertCount(1, $rows, 'Rejecting a refund must record exactly one audit row.');
        $this->assertSame($merchant->id, (int) $rows[0]['user_id']);
        $this->assertSame($refundId, (int) $rows[0]['subject_id']);
    }

    public function test_restocking_a_refund_records_who_restocked_it(): void
    {
        [$merchant, $store] = $this->tenant();
        $merchant = $this->asMerchantWithTheRefundPermission($merchant);
        $this->refundSetting($store, $merchant, 'manage_stock', 1);
        $customer = $this->shopper($store);
        $productId = $this->productIn($store, 10);
        $order = $this->order($store, $customer, $productId);
        $refundId = $this->handRefund($order, $store, OrderRefundController::STATE_ACCEPT, $productId);

        $this->actingAs($merchant, 'web');
        $response = $this->restock($refundId);

        $this->assertSame(200, $response->getStatusCode(), $response->getContent());

        $rows = $this->auditRows('refund.stock_restored');

        $this->assertCount(1, $rows, 'Restocking a refund must record exactly one audit row.');
        $this->assertSame($merchant->id, (int) $rows[0]['user_id']);
        $this->assertSame($refundId, (int) $rows[0]['subject_id']);
    }

    public function test_paying_out_a_refund_records_who_paid_it(): void
    {
        [$merchant, $store] = $this->tenant();
        $merchant = $this->asMerchantWithTheRefundPermission($merchant);
        $customer = $this->shopper($store);
        $productId = $this->productIn($store, 10);
        $order = $this->order($store, $customer, $productId);
        $refundId = $this->handRefund($order, $store, OrderRefundController::STATE_ACCEPT, $productId);

        $this->actingAs($merchant, 'web');
        $response = $this->payOut($order, $refundId);

        $this->assertSame(200, $response->getStatusCode(), $response->getContent());

        $rows = $this->auditRows('refund.settled');

        $this->assertCount(1, $rows, 'Paying out a refund must record exactly one audit row.');
        $this->assertSame($merchant->id, (int) $rows[0]['user_id']);
        $this->assertSame($refundId, (int) $rows[0]['subject_id']);
    }

    /**
     * THE OPERATOR IS A REAL PRINCIPAL HERE AND IT IS THE ONE THE ATTRIBUTION MUST NOT LOSE.
     * `AuditAttribution` files an operator's row under the SUBJECT's store rather than under the
     * fabricated store 1 that `getCurrentStore()` hands them.
     */
    public function test_an_operator_accepting_a_refund_is_recorded_as_the_actor(): void
    {
        [, $store] = $this->tenant();
        $operator = $this->makePlatformAdmin(['current_store' => $store->id]);
        $customer = $this->shopper($store);
        $productId = $this->productIn($store, 10);
        $order = $this->order($store, $customer, $productId);
        $refundId = $this->handRefund($order, $store, OrderRefundController::STATE_PROCESSING, $productId);

        $this->actingAs($operator, 'web');
        $response = $this->accept($refundId);

        $this->assertSame(200, $response->getStatusCode(), $response->getContent());

        $rows = $this->auditRows('refund.accepted');

        $this->assertCount(1, $rows);
        $this->assertSame($operator->id, (int) $rows[0]['user_id']);
        $this->assertSame(
            $store->id,
            (int) $rows[0]['store_id'],
            'The operator\'s row must be filed under the refund\'s own store, not store 1.'
        );
    }

    /**
     * A REFUSAL MUST NOT SIGN AN AUDIT ROW. A row describing an action that did not happen is
     * worse than no row at all -- the same reasoning `markRefundedLinesRestored()` records for the
     * stock marker.
     */
    public function test_a_refused_mutation_records_no_actor_row(): void
    {
        [$merchant, $store] = $this->tenant();
        $merchant = $this->asMerchantWithTheRefundPermission($merchant);
        $this->refundSetting($store, $merchant, 'manage_stock', 0);
        $customer = $this->shopper($store);
        $productId = $this->productIn($store, 10);
        $order = $this->order($store, $customer, $productId);
        $refundId = $this->handRefund($order, $store, OrderRefundController::STATE_ACCEPT, $productId);

        $this->actingAs($merchant, 'web');

        $this->assertSame(403, $this->restock($refundId)->getStatusCode());
        $this->assertSame([], $this->auditRows(), 'A refused restock signed an audit row.');

        // And a refusal from the state machine, which is a different limb.
        $this->assertSame(422, $this->accept($refundId)->getStatusCode());
        $this->assertSame([], $this->auditRows(), 'A refused transition signed an audit row.');
    }

    /**
     * AN AUDIT ROW MUST NAME THE STATUS THE REFUND CAME FROM, and the first form of
     * `recordRefundAction()` could not: it read `$refund->getOriginal('refund_status')` AFTER the
     * write, and `Model::save()` calls `syncOriginal()` through `finishSave()`, so the "original"
     * is the NEW value by then. Every accepted refund was recorded as `Accept -> Accept` and every
     * rejected one as `Cancel -> Cancel`: a false old value in the one table whose purpose is to
     * say what changed. Nothing in the first version of this file could see it, because every
     * attribution case asserted the actor and the subject and never the values.
     *
     * BOTH CLAIMS ARE DRIVEN, because they are different claims. A transition door records the
     * status it left (`Processing`); the restock door does not move the status at all and records
     * `null` -- which is not the same statement as "it was already Accept", and a test that only
     * checked "the key is there" could not tell them apart (failure mode 9: the test cannot tell
     * the two readings apart).
     */
    public function test_an_audit_row_records_the_status_the_refund_came_from(): void
    {
        [$merchant, $store] = $this->tenant();
        $merchant = $this->asMerchantWithTheRefundPermission($merchant);
        $this->refundSetting($store, $merchant, 'manage_stock', 1);
        $customer = $this->shopper($store);
        $productId = $this->productIn($store, 10);
        $order = $this->order($store, $customer, $productId);
        $refundId = $this->handRefund($order, $store, OrderRefundController::STATE_PROCESSING, $productId);

        $this->actingAs($merchant, 'web');

        $this->assertSame(200, $this->accept($refundId)->getStatusCode());

        $accepted = $this->auditRows('refund.accepted');
        $this->assertCount(1, $accepted);

        $this->assertSame(
            ['refund_status' => OrderRefundController::STATE_PROCESSING],
            json_decode((string) $accepted[0]['old_values'], true),
            'The accept door must record the status the refund came FROM. Got: '
            . var_export($accepted[0]['old_values'], true)
        );

        $this->assertSame(
            OrderRefundController::STATE_ACCEPT,
            (json_decode((string) $accepted[0]['new_values'], true) ?: [])['refund_status'] ?? null,
            'and the status it went to.'
        );

        // THE OTHER READING. Restocking moves goods, never the status, so there is no transition
        // to claim -- and a repeated current status here would be exactly the false reading above.
        $this->assertSame(200, $this->restock($refundId)->getStatusCode());

        $restocked = $this->auditRows('refund.stock_restored');
        $this->assertCount(1, $restocked);

        $this->assertSame(
            ['refund_status' => null],
            json_decode((string) $restocked[0]['old_values'], true),
            'The restock door does not move the status, so it must claim no transition. Got: '
            . var_export($restocked[0]['old_values'], true)
        );

        /*
         * AND THE NEW VALUES MUST NOT CLAIM ONE EITHER -- the half an independent review found.
         * The row used to carry `refund_status => 'Accept'` in its NEW values beside that null old
         * one, which reads as a transition INTO Accept: the same false reading, one key along. A
         * non-transition names the key differently, so no reader can take it for a move.
         */
        $restockedNew = json_decode((string) $restocked[0]['new_values'], true) ?: [];

        $this->assertArrayNotHasKey(
            'refund_status',
            $restockedNew,
            'The restock row claims a `refund_status` in its new values, so with the null old value '
            . 'it reads as a transition into that status. Got: ' . json_encode($restockedNew)
        );

        $this->assertSame(
            OrderRefundController::STATE_ACCEPT,
            $restockedNew['refund_status_unchanged'] ?? null,
            'and it must still say what the status WAS, under a key that says it did not move.'
        );
    }
}
