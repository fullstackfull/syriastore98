<?php

namespace Tests\Feature\Commerce;

use App\Models\AddOnManager;
use App\Models\Customer;
use App\Models\Product;
use App\Services\GatewayReference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `B3` OF THE THIRD INDEPENDENT FINANCIAL REVIEW — A SUCCESSFUL PARTIAL PAYMENT LANDS PERMANENTLY
 * IN THE MERCHANT'S REVIEW QUEUE. **MEASURED AND NAMED, NOT DECIDED.**
 * =================================================================================================
 *
 * `claimGatewayReturn()` sits **above** the partial-payment settlement branch in every handler that
 * has one. That branch settles a balance on an EXISTING order and `return`s — it writes no `Order`
 * — so `OrderObserver::created()` never fires and the capture is never bound. The row therefore
 * stays in `GatewayReference::unreconciled()`, which is the *"captures that produced no order"*
 * queue owner decision **D-29.4** requires, and the merchant **cannot clear it**: `GatewayReference`
 * has no settle method, by that same decision.
 *
 * So every partial payment through a guarded return adds a permanent *"Needs follow-up"* row.
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 * THIS IS MY OWN CLAIM-3 STANDARD TURNED ON MY OWN CHANGE
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `P01-D2`'s slice argued that *a working replay control that breaks a different surface is not a
 * working slice*, and shipped the bind for exactly that reason. This is that defect on a branch the
 * bind cannot reach. The review was right to call it, and right that it is **not a fix**:
 *
 *   - leaving it unbound may be **correct**. A partial payment settled from an unverified gateway
 *     return, against a balance, with no order written, is arguably something a merchant SHOULD
 *     look at — which is what the queue is for.
 *   - binding it to the existing order would assert that this capture produced that order, which
 *     it did not.
 *   - giving `GatewayReference` a way to mark a capture settled is precisely the *"new exceptional
 *     financial authorisation"* D-29.4 reserves to the owner, and
 *     `UnreconciledCaptureReviewTest::test_the_service_still_offers_no_way_to_settle_a_capture`
 *     asserts that absence by name.
 *
 * **THIS FILE MEASURED AND PINNED, AND THE PIN IS NOW INVERTED — 2026-12-06, `J67` DECIDED.**
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * The pinned case above this line read
 * `test_pin_a_settled_partial_payment_leaves_an_unclearable_queue_row` and its own message said to
 * INVERT it on a ruling rather than resync it. That is what has happened, and the three options the
 * paragraph above lists are all still refused — **the decision is a fourth one they do not cover.**
 *
 *   - **not (a)**, leave it: a permanent chore per online part payment is a real cost and the
 *     queue it pollutes is the one instrument the merchant has for captures that took money and
 *     produced nothing. A queue with a standing false entry is worse than no queue.
 *   - **not (b)**, bind it to the original order: `order_id` on that table means *this capture
 *     produced that order*. It did not. A false statement in a financial record is the one outcome
 *     worth less than an untidy screen.
 *   - **not (c)**, a merchant "clear" button: that is the *"new exceptional financial
 *     authorisation"* D-29.4 reserves, because a merchant's statement alone is not payment proof.
 *     `UnreconciledCaptureReviewTest::test_the_service_still_offers_no_way_to_settle_a_capture`
 *     still asserts that absence by name, and still passes.
 *
 * **(d) THE SERVER RECORDS WHAT THE SERVER JUST DID.** The same code path that settled the balance,
 * in the same request, from the gateway's own return, moves the capture's `capture_state` to
 * `GatewayReference::SETTLED_BALANCE` and leaves `order_id` **NULL** — so the row still says,
 * truthfully, that no order came of this capture, and additionally says why there is nothing to
 * chase. Nobody attests to anything; no money moves; no payment status changes; no stock is
 * touched. Those three are what D-29.4 forbids, and none of them is here.
 *
 * MEASURED BOTH WAYS. Before: a successful easebuzz partial payment left `unreconciled($store)` at
 * **1** with no order written. After: **0**, with the capture row still present, still unbound, and
 * carrying the new state. **AND THE DISCRIMINATING HALF IS HERE TOO** — a settlement that is
 * REFUSED still leaves the row in the queue, because then money may have arrived with nothing
 * recorded against it, which is precisely what the queue exists for. Without that case the
 * reconciliation would be indistinguishable from deleting the queue.
 */
class PartialPaymentCaptureQueueTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const BASKET = 100.00;
    private const OUTSTANDING = 40.00;

    /**
     * THE RULING, ASSERTED.
     *
     * Keyed on the queue, the order count AND the capture row together. Each alone is satisfied by
     * something else: an empty queue alone is also what deleting the row would give, "no order was
     * written" alone is the ordinary behaviour of this branch, and a settled balance alone says
     * nothing about the capture record.
     */
    public function test_a_settled_partial_payment_no_longer_leaves_an_unclearable_queue_row(): void
    {
        [$store, $customer] = $this->storeWithPartialPayments();
        $rowId = $this->pendingRow($store, $customer->id);

        $ordersBefore = (int) DB::table('orders')->count();

        $this->assertCount(0, GatewayReference::unreconciled($store->id),
            'PREMISE: the review queue starts empty, or the row below could be the fixture.');

        $state = $this->checkoutState($store, $customer, [
            'partial_payment_type' => 'pending_payment',
            'partial_payment_id' => $rowId,
        ]);

        $this->actingAs($customer, 'customers')
            ->withSession(['request_data' => $state, 'easebuzz_request_data' => $state])
            ->post('/' . $store->slug . '/get-payment-easebuzz', [
                'responsecode' => 0,
                'status' => 'success',
            ]);

        /* (1) the branch really was taken: the balance settled and NO order was written. */
        $this->assertSame($ordersBefore, (int) DB::table('orders')->count(),
            'PREMISE: the partial-payment branch writes NO order — that is why the capture is '
            . 'never bound. If an order appeared, this case is driving the ordinary checkout and '
            . 'measures nothing.');

        $settled = DB::table('order_partial_payments')->where('id', $rowId)->first();

        $this->assertNotNull($settled, 'PREMISE: the balance row still exists.');
        $this->assertNotSame('Pending payment', (string) $settled->payment_status,
            'PREMISE: the balance was SETTLED by this return. An unsettled row means the branch '
            . 'refused and the queue row below would be a different fact. Measured status: '
            . (string) $settled->payment_status);

        /* (2) THE RULING: nothing in the queue. */
        $queue = GatewayReference::unreconciled($store->id);

        $this->assertCount(0, $queue,
            'J67 / GAP-407: a SETTLED partial payment leaves NOTHING in GatewayReference::'
            . 'unreconciled(). The capture is reconciled by the branch that settled the balance, '
            . 'in the same request, from the gateway own return. If this is 1 again, the wiring in '
            . 'the settle branch has been lost — and the merchant has an unclearable chore per '
            . 'online part payment again. Measured rows: ' . $queue->count());

        /* (3) AND THE RECORD IS STILL THERE AND STILL HONEST — the half that separates this ruling
               from simply deleting the row, which would have produced the same empty queue. */
        $capture = DB::table(GatewayReference::TABLE)->where('store_id', $store->id)->get();

        $this->assertGreaterThan(0, $capture->count(),
            'the capture RECORD must survive. An empty table would give the same empty queue and '
            . 'would have destroyed the evidence that a payment was taken at all.');

        foreach ($capture as $row) {
            $this->assertNull($row->order_id,
                'order_id must stay NULL. Writing it would assert that this capture produced that '
                . 'order, which is false — the order existed and was paid for earlier. That is '
                . 'GAP-407 option (b), refused.');

            $this->assertSame(GatewayReference::SETTLED_BALANCE, (string) $row->capture_state,
                'and the state must say WHY there is nothing to chase. Measured: '
                . (string) $row->capture_state);
        }

        /* (4) and the merchant still has no way to clear a capture themselves — asserted where it
               lives, as a capability, because that is the half D-29.4 actually reserves. */
        foreach (['markPaid', 'settle', 'release', 'confirm', 'approve'] as $forbidden) {
            $this->assertNotContains($forbidden, get_class_methods(GatewayReference::class),
                'GatewayReference::' . $forbidden . '() must not exist. The reconciliation this '
                . 'file now asserts is written by the SERVER from its own knowledge of what it just '
                . 'did; it is not a merchant attestation, and D-29.4 reserves that distinction.');
        }
    }

    /**
     * THE DISCRIMINATING NEGATIVE — A REFUSED SETTLEMENT STILL LEAVES THE ROW IN THE QUEUE.
     *
     * Without this case the reconciliation above is indistinguishable from "stop showing captures
     * that produced no order", which would silence the one instrument the merchant has for money
     * that arrived against nothing. The refusal is driven through the real guard: a balance row
     * belonging to a DIFFERENT customer of the same store, which
     * `pendingPartialPaymentRow()` refuses — above `ManagePartialPayment()`, and therefore above
     * the reconciliation.
     */
    public function test_a_refused_settlement_leaves_the_capture_in_the_queue(): void
    {
        [$store, $customer] = $this->storeWithPartialPayments();

        $stranger = Customer::forceCreate([
            'first_name' => 'Not', 'last_name' => 'Them',
            'email' => 'b3-other-' . uniqid() . '@example.test',
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('not-a-real-password'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);

        /* The balance is the STRANGER's; the request is signed in as $customer. */
        $rowId = $this->pendingRow($store, $stranger->id);

        $state = $this->checkoutState($store, $customer, [
            'partial_payment_type' => 'pending_payment',
            'partial_payment_id' => $rowId,
        ]);

        $this->actingAs($customer, 'customers')
            ->withSession(['request_data' => $state, 'easebuzz_request_data' => $state])
            ->post('/' . $store->slug . '/get-payment-easebuzz', [
                'responsecode' => 0,
                'status' => 'success',
            ]);

        $settled = DB::table('order_partial_payments')->where('id', $rowId)->first();

        $this->assertSame('Pending payment', (string) ($settled->payment_status ?? ''),
            'PREMISE: the settlement was REFUSED, so the balance is untouched. If it settled, this '
            . 'case is driving the happy path and proves nothing.');

        $this->assertCount(1, GatewayReference::unreconciled($store->id),
            'a REFUSED settlement must leave the capture in the review queue. Money may have '
            . 'arrived with nothing recorded against it, which is exactly what D-29.4 built this '
            . 'queue for. If this is 0, the reconciliation is firing on the refusal path and the '
            . 'queue has been silenced rather than cleared.');
    }

    /*
    |--------------------------------------------------------------------------
    | The writer's own refusals — asserted on the service, not through a route
    |--------------------------------------------------------------------------
    */

    public function test_the_new_state_fits_the_column_it_is_stored_in(): void
    {
        /*
         * `capture_state` is `varchar(16)`. A seventeenth character is silently truncated by MySQL
         * out of strict mode and kept whole by SQLite, so the two engines would disagree about
         * whether the queue is empty — the exact class of defect SQLite's type affinity has already
         * hidden once in this repository.
         */
        $this->assertLessThanOrEqual(16, strlen(GatewayReference::SETTLED_BALANCE),
            'GatewayReference::SETTLED_BALANCE no longer fits capture_state varchar(16). Measured '
            . 'length: ' . strlen(GatewayReference::SETTLED_BALANCE));
    }

    public function test_a_capture_already_bound_to_an_order_is_not_moved(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $order = $this->makeOrder($store);

        DB::table(GatewayReference::TABLE)->insert([
            'store_id' => $store->id, 'gateway' => 'easebuzz', 'reference' => 'bound-' . uniqid(),
            'order_id' => $order->id, 'capture_state' => GatewayReference::CONFIRMED,
            'bound_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $reference = (string) DB::table(GatewayReference::TABLE)->where('store_id', $store->id)->value('reference');

        $moved = GatewayReference::settledAgainstBalance($store->id, 'easebuzz', [$reference]);

        $this->assertSame(0, $moved, 'a bound capture must not be moved');

        $row = DB::table(GatewayReference::TABLE)->where('reference', $reference)->first();

        $this->assertSame(GatewayReference::CONFIRMED, (string) $row->capture_state,
            'a row that already names an order is a statement that this capture produced it. A '
            . 'settlement claim arriving afterwards would be a second, contradictory statement '
            . 'about the same money.');
        $this->assertSame((int) $order->id, (int) $row->order_id, 'and the binding is untouched');
    }

    public function test_a_rejected_capture_is_not_moved(): void
    {
        [, $store] = $this->makeTenant();
        $reference = 'rejected-' . uniqid();

        DB::table(GatewayReference::TABLE)->insert([
            'store_id' => $store->id, 'gateway' => 'easebuzz', 'reference' => $reference,
            'order_id' => null, 'capture_state' => GatewayReference::REJECTED,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertSame(0, GatewayReference::settledAgainstBalance($store->id, 'easebuzz', [$reference]));

        $this->assertSame(
            GatewayReference::REJECTED,
            (string) DB::table(GatewayReference::TABLE)->where('reference', $reference)->value('capture_state'),
            'the gateway was reachable and said no, so there was no money to settle a balance '
            . 'with. A settlement written over a refusal would hide the refusal.'
        );
    }

    public function test_a_capture_in_another_store_is_not_moved(): void
    {
        [, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();
        $reference = 'foreign-' . uniqid();

        DB::table(GatewayReference::TABLE)->insert([
            'store_id' => $storeA->id, 'gateway' => 'easebuzz', 'reference' => $reference,
            'order_id' => null, 'capture_state' => GatewayReference::UNKNOWN,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertSame(0, GatewayReference::settledAgainstBalance($storeB->id, 'easebuzz', [$reference]),
            'the predicate is the STORE the settlement happened in, so store B cannot reconcile '
            . 'store A\'s capture even naming its reference exactly.');

        $this->assertSame(
            GatewayReference::UNKNOWN,
            (string) DB::table(GatewayReference::TABLE)->where('reference', $reference)->value('capture_state'),
            'and store A\'s row is untouched'
        );
    }

    public function test_an_absent_capture_is_never_manufactured(): void
    {
        [, $store] = $this->makeTenant();

        $before = (int) DB::table(GatewayReference::TABLE)->count();

        $this->assertSame(0, GatewayReference::settledAgainstBalance($store->id, 'easebuzz', ['never-claimed']));

        $this->assertSame($before, (int) DB::table(GatewayReference::TABLE)->count(),
            'an absent row means the claim was one of the three UNPROTECTED_* outcomes and no row '
            . 'was ever written. Inserting one here would manufacture a capture record out of a '
            . 'settlement, which is the opposite direction of travel.');
    }

    /**
     * THE TRAIT'S OWN CROSS-TENANT GUARD, DRIVEN DIRECTLY.
     *
     * It cannot be reached through a route: every handler writes the balance for the store it
     * resolved the state for, so the claim's store and the balance row's store cannot diverge
     * today. *"Today they cannot"* is not a control, and what the method writes is a financial
     * record — so the guard is driven where it lives, which is also the discipline CLAUDE.md
     * prescribes for a check that an HTTP test can never reach.
     */
    public function test_the_trait_refuses_to_reconcile_across_stores(): void
    {
        [, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();
        $reference = 'cross-' . uniqid();

        DB::table(GatewayReference::TABLE)->insert([
            'store_id' => $storeA->id, 'gateway' => 'easebuzz', 'reference' => $reference,
            'order_id' => null, 'capture_state' => GatewayReference::UNKNOWN,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        /* The capture was claimed in store A; the balance row claims to be store B's. */
        app(\App\Support\Commerce\PendingGatewayClaim::class)
            ->remember((int) $storeA->id, 'easebuzz', [$reference]);

        $caller = $this->traitCaller();

        $this->assertSame(0, $caller->reconcile((object) ['store_id' => $storeB->id]),
            'a balance in another store must not reconcile this store\'s capture. Doing so would '
            . 'write a cross-tenant financial record, and the service predicates on the CLAIM\'s '
            . 'store so it could not refuse it.');

        $this->assertCount(1, GatewayReference::unreconciled($storeA->id),
            'and it fails CLOSED: the capture stays visible in the queue, which is wrong-way-safe. '
            . 'A wrong reconciliation would be silent and permanent.');
    }

    public function test_the_trait_reconciles_when_the_stores_agree(): void
    {
        /*
         * THE POSITIVE CONTROL FOR THE CASE ABOVE. Without it, a guard that refuses EVERYTHING
         * passes that case — and the whole feature would be inert while reading green.
         */
        [, $store] = $this->makeTenant();
        $reference = 'agree-' . uniqid();

        DB::table(GatewayReference::TABLE)->insert([
            'store_id' => $store->id, 'gateway' => 'easebuzz', 'reference' => $reference,
            'order_id' => null, 'capture_state' => GatewayReference::UNKNOWN,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        app(\App\Support\Commerce\PendingGatewayClaim::class)
            ->remember((int) $store->id, 'easebuzz', [$reference]);

        $this->assertSame(1, $this->traitCaller()->reconcile((object) ['store_id' => $store->id]));

        $this->assertCount(0, GatewayReference::unreconciled($store->id));
    }

    public function test_the_claim_is_single_use(): void
    {
        /*
         * `PendingGatewayClaim::take()` is single-use by construction, and this asserts that the
         * trait really TAKES rather than peeks. A peek would leave the claim for a later order
         * write in the same request to bind — and binding a capture already accounted for as a
         * balance settlement is two contradictory statements about one payment.
         */
        [, $store] = $this->makeTenant();
        $reference = 'once-' . uniqid();

        DB::table(GatewayReference::TABLE)->insert([
            'store_id' => $store->id, 'gateway' => 'easebuzz', 'reference' => $reference,
            'order_id' => null, 'capture_state' => GatewayReference::UNKNOWN,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        app(\App\Support\Commerce\PendingGatewayClaim::class)
            ->remember((int) $store->id, 'easebuzz', [$reference]);

        $caller = $this->traitCaller();
        $balance = (object) ['store_id' => $store->id];

        $this->assertSame(1, $caller->reconcile($balance), 'the first call reconciles');
        $this->assertSame(0, $caller->reconcile($balance),
            'and the second finds no claim, because the first took it');
        $this->assertFalse(app(\App\Support\Commerce\PendingGatewayClaim::class)->pending(),
            'nothing is left for OrderObserver::created() to bind');
    }

    /** A caller of the trait, so the protected method can be driven where an HTTP test cannot reach it. */
    private function traitCaller(): object
    {
        return new class
        {
            use \App\Http\Controllers\Concerns\ResolvesPendingPartialPayment;

            /** @param object|null $balanceRow */
            public function reconcile($balanceRow): int
            {
                return $this->reconcileCaptureAgainstSettledBalance($balanceRow);
            }
        };
    }

    public function test_every_settle_branch_reconciles_its_capture(): void
    {
        /*
         * THE SAFE SET, ENUMERATED — not a list of dangerous spellings. Any file in `app/` that
         * carries the pending-payment settle branch MUST also carry the reconciliation call. A
         * ninth stored-state order writer gaining a settle branch and not the call would otherwise
         * re-open GAP-407 silently, on one gateway only, which is the shape the replay census's own
         * history records (a writer reported as guarded because its SIBLING claimed).
         *
         * Comments are stripped first: this very file's prose, and each handler's own docblock
         * about the branch, name both strings.
         */
        /*
         * THE RECOGNISER IS THE SETTLE CALL ITSELF, and the first draft of this case got that
         * wrong in the instructive direction. It keyed on `=== 'pending_payment'`, which also
         * matches `ZidProcessEvents`, where `wallet_status === 'pending_payment'` is a Zid parcel
         * state and has nothing to do with a balance — a FALSE finding on a money census, reported
         * as a re-opened GAP-407. `ManagePartialPayment(` is the vendored call that actually
         * settles the balance, so it is the thing the reconciliation must follow, and a future
         * handler spelling the branch predicate differently still has to make it.
         */
        $branch = 'ManagePartialPayment(';
        $call = 'reconcileCaptureAgainstSettledBalance(';

        $withBranch = [];
        $withoutCall = [];

        foreach ($this->phpFilesIn(app_path()) as $path) {
            $source = $this->sourceWithoutComments($path);

            if (! str_contains($source, $branch)) {
                continue;
            }

            $relative = str_replace(base_path() . '/', '', $path);
            $withBranch[] = $relative;

            if (! str_contains($source, $call)) {
                $withoutCall[] = $relative;
            }
        }

        $this->assertGreaterThanOrEqual(8, count($withBranch),
            'PREMISE: the scan found ' . count($withBranch) . ' settle branches in app/. Eight were '
            . 'measured on 2026-12-06. Fewer means the scan has gone blind and every assertion '
            . 'below it is vacuous.');

        $this->assertSame([], $withoutCall,
            'these files carry the pending-payment settle branch and do NOT reconcile the capture '
            . 'it leaves behind, so GAP-407 is re-opened on each of them: '
            . implode(', ', $withoutCall));
    }

    /** @return list<string> */
    private function phpFilesIn(string $directory): array
    {
        $files = [];

        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory));

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    /*
    |--------------------------------------------------------------------------
    | Fixtures — the module, through the production loader
    |--------------------------------------------------------------------------
    */

    /** @return array{0: \App\Models\Store, 1: Customer} */
    private function storeWithPartialPayments(): array
    {
        [$merchant, $store] = $this->makeTenant();

        $planId = DB::table('plans')->insertGetId([
            'name' => 'b3-' . uniqid(), 'price' => 0, 'themes' => '[]', 'storage_limit' => '100',
            'shipping_method' => 'off',
            /* `module_is_active()` resolves through the STORE OWNER'S PLAN on a slug route. */
            'modules' => 'PartialPayments',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $merchant->plan_id = $planId;
        $merchant->save();
        Cache::forget('admin_details');

        foreach ([
            'stock_management' => 'on',
            'out_of_stock_threshold' => '0',
            'notification' => '[]',
            'enable_partial_payment' => 'on',
            'deposit_selection' => 'pay_deposit',
            'deposit_type' => 'percent',
            'deposit_amount' => '10',
        ] as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value, 'created_by' => $merchant->id,
                'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        (new \App\Models\Setting)->flushCache();

        $this->enablePartialPayments();
        $this->migrateModuleTables();

        $customer = Customer::forceCreate([
            'first_name' => 'B', 'last_name' => 'Three',
            'email' => 'b3-' . uniqid() . '@example.test',
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('not-a-real-password'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);

        return [$store, $customer];
    }

    /**
     * The module, enabled through the PRODUCTION loader — an `add_on_managers` row, not a harness
     * poke. Without it no WorkDo module loads in a test run at all, so the branch under test would
     * not exist and this case would pass by never reaching it.
     */
    private function enablePartialPayments(): void
    {
        AddOnManager::create([
            'module' => 'PartialPayments', 'name' => 'Partial Payments',
            'monthly_price' => 0, 'yearly_price' => 0, 'is_enable' => 1,
            'package_name' => 'partial-payments',
        ]);

        Cache::flush();

        $provider = new \App\Providers\PackageServiceProvider($this->app);
        $loadAddons = new \ReflectionMethod($provider, 'loadAddons');
        $loadAddons->setAccessible(true);
        $loadAddons->invoke($provider, ['PartialPayments']);

        $this->assertTrue(\App\Facades\ModuleFacade::has('PartialPayments'),
            'PREMISE: the module is registered with the loader.');
    }

    /** The module's own tables, which `RefreshDatabase` does not create. */
    private function migrateModuleTables(): void
    {
        foreach (glob(base_path('packages/workdo/PartialPayments/src/database/migrations/*.php')) ?: [] as $file) {
            $migration = require $file;

            if (is_object($migration) && method_exists($migration, 'up')) {
                $migration->up();
            }
        }
    }

    private function pendingRow($store, $customerId): int
    {
        return (int) DB::table('order_partial_payments')->insertGetId([
            'order_id' => 'ORD-' . uniqid(),
            'customer_id' => $customerId,
            'payment' => 'Second Payment',
            'payment_type' => '-',
            'order_status' => 'Pending',
            'payment_amount' => self::OUTSTANDING,
            'payment_status' => 'Pending payment',
            'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @param array<string, mixed> $overrides @return array<string, mixed> */
    private function checkoutState($store, Customer $customer, array $overrides = []): array
    {
        return array_merge([
            'slug' => $store->slug,
            'store_id' => $store->id,
            'customer_id' => $customer->id,
            'payment_type' => 'easebuzz',
            'checkout_nonce' => 'nonce-b3-' . uniqid(),
            'shipping_final_price' => 0,
            'tax_price' => 0,
            'cartlist_final_price' => self::OUTSTANDING,
            'coupon_info' => null,
            'billing_info' => [
                'firstname' => 'B', 'lastname' => 'Three', 'email' => 'b3@example.test',
                'billing_user_telephone' => '123', 'billing_address' => 'x',
                'billing_postecode' => '1', 'billing_country' => '101',
                'billing_state' => '1', 'billing_city' => '1', 'billing_company_name' => '',
                'delivery_address' => 'x', 'delivery_postcode' => '1',
                'delivery_country' => '101', 'delivery_state' => '1', 'delivery_city' => '1',
            ],
        ], $overrides);
    }
}
