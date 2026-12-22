<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\OrderController;
use App\Http\Controllers\OrderRefundController as Refunds;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Services\GatewayReference;
use App\Services\OrderExchange;
use App\Services\OrderReplacement;
use App\Services\ProductStockService;
use App\Services\StockHolds;
use App\Services\StockMovement;
use App\Services\WarehouseInventory;
use App\Support\Commerce\PendingGatewayClaim;
use App\Support\Loyalty\LoyaltyBalance;
use App\Support\Loyalty\LoyaltyProgramme;
use App\Support\Referrals\ReferralRewards;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use RuntimeException;
use Tests\Feature\Security\SecurityTestCase;
use Workdo\LynomiaChat\app\Models\LynomiaStoreLink;
use Workdo\LynomiaChat\app\Services\CheckoutConsentCapture;
use Workdo\LynomiaChat\app\Support\LinkState;

/**
 * MYSQL ENDS A TRANSACTION, AND NOTHING OF THE ORDER IS LOST.
 *
 * Two requests that need the same rows in a different order block each other. MySQL ends one of them with
 * "Deadlock found when trying to get lock": everything its transaction had written is gone, and what the code
 * does next is saved statement by statement. An order was cancelled that way without its goods coming back.
 *
 * HOW IT IS ASKED. Every door is used once undisturbed, and the writes inside its transactions are listed.
 * Then it is used again from the same start once per write, and the transaction ends at exactly that one. The
 * WHOLE database has to hold the same rows as after the undisturbed run, and the person the same answer. One
 * place that logs the error and carries on is enough to fail.
 *
 * AND ONCE MORE WITH A LOCK THAT IS WAITED FOR TOO LONG ("Lock wait timeout exceeded"). MySQL gives up that one
 * statement then and leaves the rest of the transaction standing, with what was already written in it.
 *
 * NO TRANSACTION MAY BE OPEN AROUND IT, or nothing would ever be run again. Other tests run inside one, so these
 * work on a copy of the test database in a file. It also puts every run back to the same start.
 */
final class LostTransactionTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const COURIER_SECRET = 'courier-secret-for-this-test';

    private string $usual;

    private string $folder;

    private int $runs = 0;

    /** @var list<int> the writes at which MySQL ends the transaction */
    private array $endsAt = [];

    /** At these writes MySQL only gives up waiting, and the transaction still stands. */
    private bool $onlyGivesUp = false;

    /** What somebody else saves right after the transaction was ended. */
    private ?\Closure $meanwhile = null;

    /** @var array<string, list<string>> the database before the door was used */
    private array $start = [];

    /** @var list<string> the writes inside a transaction since the door was used */
    private array $writes = [];

    /** @var list<list<string>> the statements of every transaction since then */
    private array $transactions = [];

    private ?string $breaksAt = null;

    private User $merchant;

    private Store $store;

    private Customer $buyer;

    private int $product;

    private int $withSizes;

    private int $variant;

    private int $shipping;

    private int $order;

    private int $refund = 0;

    private int $driver = 0;

    private string $merchantToken;

    private string $buyerToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-22 10:00:00');
        config(['app.debug' => false]);
        $this->workOnACopyOfTheDatabase();
        $this->satisfyUpdaterGate();

        $merchant = $this->makeMerchant(['deliverysyria_secret' => self::COURIER_SECRET]);
        $this->store = $this->makeStore($merchant, ['default_language' => 'en']);
        $merchant->current_store = $this->store->id;
        $merchant->language = 'en';
        $merchant->save();
        $this->grantPermission(User::find($merchant->id), 'Manage Order');
        $this->grantPermission(User::find($merchant->id), 'Manage Order Refund Request');
        $this->merchant = User::find($merchant->id);
        $this->merchantToken = $this->merchant->createToken('auth_token')->plainTextToken;

        LoyaltyProgramme::saveFor((int) $this->store->id, 1, true, 1.0, 0.01, 100, 50, 90);
        DB::table('affiliate_settings')->insert([
            'percentage' => 10, 'minimum_threshold_amount' => 0, 'is_enable' => 1,
            'store_id' => $this->store->id, 'created_by' => $merchant->id,
        ]);
        DB::table('order_refund_settings')->insert([
            'name' => 'manage_stock', 'is_active' => 1, 'user_id' => $this->store->created_by, 'store_id' => $this->store->id,
        ]);
        $this->shopper(['affiliate_code' => 111111]);
        $this->buyer = $this->shopper(['affiliate_code' => 222222, 'used_affiliate_code' => 111111]);
        $this->buyerToken = $this->buyer->createToken('auth_token')->plainTextToken;
        DB::table('personal_access_tokens')->update(['last_used_at' => now()]); // a use of a door writes no more than its own work

        $this->product = $this->product('Scarf', 7);
        $this->withSizes = $this->product('Coat', 5, ['variant_product' => 1]);
        $this->variant = (int) DB::table('product_variants')->insertGetId([
            'product_id' => $this->withSizes, 'variant' => 'M', 'sku' => 'coat-m', 'price' => 50, 'stock' => 5,
            'stock_order_status' => 'not_allow', 'variation_option' => 'manage_stock', 'store_id' => $this->store->id,
        ]);

        $this->anOrder();
    }

    protected function tearDown(): void
    {
        DB::purge('copy');
        DB::setDefaultConnection($this->usual);
        File::deleteDirectory($this->folder);

        parent::tearDown();
    }

    /** @return iterable<string, array{0: string, 1: string, 2: int, 3: bool}> */
    public static function doorsAndTroubles(): iterable
    {
        foreach (self::doors() as $name => $door) {
            yield "{$name}, the transaction is ended" => [...$door, false];
            yield "{$name}, a lock is waited for too long" => [...$door, true];
        }
    }

    /** @return array<string, array{0: string, 1: string, 2: int}> how the order starts, what is done, how many writes at least */
    public static function doors(): array
    {
        return [
            'cancelled in the merchant panel' => ['paid', 'cancelInThePanel', 8],
            'cancelled in the merchant app' => ['paid', 'cancelInTheApp', 8],
            'cancelled by the older app request' => ['paid', 'cancelByStatusChange', 8],
            'cancelled by the driver request' => ['paid', 'cancelByTheDriverRequest', 8],
            'cancelled by the courier' => ['paid', 'cancelByTheCourier', 8],
            'cancelled by the shopper on the web' => ['paid', 'cancelOnTheWeb', 8],
            'cancelled by the shopper over the api' => ['paid', 'cancelOverTheApi', 8],
            'cancelled in the shop app' => ['paid', 'cancelInTheShopApp', 8],
            'cancelled and sent again' => ['notPaidYet', 'cancelAndReplace', 5],
            'return approved' => ['withAReturnAsked', 'approveTheReturn', 5],
            'one line returned' => ['delivered', 'returnOneLine', 5],
            'refund request accepted' => ['withARefundAsked', 'acceptTheRefund', 1],
            'refund request rejected' => ['withARefundAsked', 'rejectTheRefund', 2],
            'refunded goods put back' => ['withARefundAccepted', 'putRefundedGoodsBack', 3],
            'refund paid out' => ['withARefundAccepted', 'payTheRefund', 5],
            'exchanged' => ['withAReturnedLine', 'exchange', 3],
            'marked as paid' => ['notPaidYet', 'markAsPaid', 2],
            'marked as paid in the merchant app' => ['notPaidYet', 'markAsPaidInTheApp', 5],
            'marked as not paid' => ['paid', 'markAsNotPaid', 2],
            'a new order outside a transaction' => ['notPaidYet', 'writeAnOrderByItself', 2],
            'cancelled in a shop with club points' => ['paidWithClubPoints', 'cancelInThePanel', 8],
            'refund paid out in a shop with club points' => ['withARefundAcceptedAndClubPoints', 'payTheRefund', 5],
            'given to another driver' => ['withADriver', 'assignInThePanel', 3],
            'given to another driver in the merchant app' => ['withADriver', 'assignInTheApp', 3],
            'the shop changes its currency' => ['inDollars', 'changeTheCurrency', 9],
            'the shop changes its currency in the merchant app' => ['inDollars', 'changeTheCurrencyInTheApp', 10],
            'a store is opened in the merchant panel' => ['withRoomInThePlan', 'openAStoreInThePanel', 1],
            'a store is opened in the merchant app' => ['withRoomInThePlan', 'openAStoreInTheApp', 1],
            'a staff member is added' => ['withRoomInThePlan', 'addAStaffMember', 1],
            'a product is added in the merchant panel' => ['withRoomInThePlan', 'addAProductInThePanel', 2],
            'a product is added in the merchant app' => ['withRoomInThePlan', 'addAProductInTheApp', 1],
        ];
    }

    #[DataProvider('doorsAndTroubles')]
    public function test_the_order_ends_up_the_same_whichever_write_mysql_refuses(string $start, string $door, int $atLeast, bool $onlyGivesUp): void
    {
        $this->onlyGivesUp = $onlyGivesUp;
        $this->{$start}();
        $this->keepAsTheStart();

        $answer = $this->play($door);
        $undisturbed = $this->everything();
        $writes = $this->writes;

        $this->assertGreaterThanOrEqual($atLeast, count($writes), 'premise: the door did its work. Answer: ' . json_encode($answer));
        $this->assertSame([$answer, $undisturbed], [$this->play($door), $this->everything()], 'premise: two undisturbed runs end the same');

        if (str_starts_with($door, 'cancel')) {
            $this->assertSame(2, (int) DB::table('orders')->where('id', $this->order)->value('delivered_status'), 'premise: a cancel cancels');
        }

        $wrong = [];

        foreach ($writes as $i => $sql) {
            $told = $this->play($door, [$i + 1]);
            $different = $this->differences($undisturbed, $this->everything());

            if ($told !== $answer || $different !== []) {
                $wrong[] = [($i + 1) . ' of ' . count($writes) . ': ' . substr($sql, 0, 60), $told === $answer ? 'same answer' : $told, $different];
            }
        }

        $this->assertSame([], $wrong, 'these writes were lost when MySQL refused them');
    }

    /**
     * WHAT EVERY DOOR LOCKS BEFORE IT DECIDES. SQLite has no row locks and Laravel leaves them out of the statement
     * there, so a lock that somebody takes away would break nothing in this suite; the races themselves are run on a
     * real MySQL by `verify-order-move-concurrency-on-mysql.php` and `verify-reward-concurrency-on-mysql.php`. Here
     * the lock is written into the statement as a comment, and SQLite reads over it.
     *
     * The order comes first, before anything is read: all plain reads of a MySQL transaction show the tables as they
     * were at the first of them. Whoever reads and then waits for the lock goes on with what was true before the wait.
     */
    #[DataProvider('locks')]
    public function test_a_door_locks_what_it_decides_on(string $start, string $door, array $locks): void
    {
        $this->{$start}();
        $this->play($door);
        $this->assertSame($locks, array_values(array_filter(array_map($this->locksOf(...), $this->transactions))));
    }

    /** @param list<string> $statements of one transaction */
    private function locksOf(array $statements): string
    {
        $locked = $changed = [];
        $read = false;

        foreach ($statements as $sql) {
            if (preg_match('~ from "(\w+)".*/\* locked \*/$~s', $sql, $row)) {
                $tooLate = in_array($row[1], $changed, true) || ($row[1] === 'orders' && $read && $locked === []);
                $again = in_array($row[1], $locked, true);
                $again && $row[1] === 'orders' // every step locks its order once more
                    || $locked[] = $row[1] . ($tooLate && ! $again ? ' too late' : '');
            } elseif (preg_match('~^update "(\w+)"~', $sql, $row)) {
                $changed[] = $row[1];
            } else {
                $read = $read || str_starts_with($sql, 'select');
            }
        }

        return implode(', ', $locked);
    }

    /** @return iterable<string, array{0: string, 1: string, 2: list<string>}> how the order starts, what is done, what each transaction locks */
    public static function locks(): iterable
    {
        $undone = 'orders, customers, loyalty_point_transactions'; // the order, the referrer's commission, the shopper's points
        $money = 'store_order_financials, store_wallets';
        $shop = 'stores, settings, products, product_variants, store_wallets, orders'; // one change at a time, then all its amounts
        $locks = [
            'cancelled in the merchant panel' => [$undone, $money],
            'cancelled in the merchant app' => ["{$undone}, {$money}"],
            'cancelled by the older app request' => [$undone, $money],
            'cancelled by the driver request' => [$undone, $money],
            'cancelled by the courier' => ["{$undone}, {$money}"],
            'cancelled by the shopper on the web' => [$undone, $money],
            'cancelled by the shopper over the api' => [$undone, $money],
            'cancelled in the shop app' => [$undone, $money],
            'cancelled and sent again' => ["orders, {$money}"],
            'return approved' => ['orders, customers'],
            'one line returned' => ['orders, customers'],
            'refund request accepted' => ['orders, order_refunds'],
            'refund request rejected' => ['orders, order_refunds'],
            'refunded goods put back' => ['orders, order_refunds'],
            'refund paid out' => ["orders, order_refunds, customers, loyalty_point_transactions, {$money}"],
            'exchanged' => ['orders, order_exchanges'],
            'marked as paid' => [$money, 'orders, customers', 'orders'],
            'marked as paid in the merchant app' => ["orders, {$money}", 'orders, customers'],
            'marked as not paid' => [$money, 'orders, customers', 'orders', 'orders, loyalty_point_transactions'],
            'a new order outside a transaction' => ['store_wallets'],
            'cancelled in a shop with club points' => ['orders, customers, customers', $money],
            'refund paid out in a shop with club points' => ["orders, order_refunds, customers, customers, {$money}"],
            'given to another driver' => ['orders'],
            'given to another driver in the merchant app' => ['orders'],
            'the shop changes its currency' => [$shop],
            'the shop changes its currency in the merchant app' => [$shop],
            'a store is opened in the merchant panel' => ['users'], // the account whose plan has the room
            'a store is opened in the merchant app' => ['users'],
            'a staff member is added' => ['users'],
            'a product is added in the merchant panel' => ['users', 'users'], // its pictures are paid for, then it takes its place
            'a product is added in the merchant app' => ['users'],
        ];

        foreach (self::doors() as $name => [$start, $door]) {
            yield $name => [$start, $door, $locks[$name]];
        }

        yield 'points are spent' => ['paid', 'spendPoints', ['loyalty_point_transactions']];
        yield 'checkout in the shop app' => ['aFullBasket', 'checkOut', [
            'coupons, user_coupons, user_coupons, user_coupons, store_wallets, coupons, order_coupon_details', // may it be used, and: it was used
        ]];
    }

    /** @return array<string, array{0: string, 1: string, 2: int}> the doors whose whole work is one transaction */
    public static function oneTransaction(): array
    {
        return array_diff_key(self::doors(), ['marked as paid' => 1, 'marked as not paid' => 1, 'a new order outside a transaction' => 1]);
    }

    #[DataProvider('oneTransaction')]
    public function test_a_door_that_keeps_losing_its_transaction_says_so_and_changes_nothing(string $start, string $door): void
    {
        $this->{$start}();
        $this->keepAsTheStart();
        $before = $this->everything();
        $answer = $this->play($door);

        $told = $this->play($door, [1, 2, 3]);

        $this->assertNotSame($answer, $told, 'nothing was done, and the answer says it was');
        $this->assertSame([], $this->differences($before, $this->everything()));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function cancels(): array
    {
        return array_filter(self::doors(), static fn (array $door): bool => str_starts_with($door[1], 'cancel') && $door[1] !== 'cancelAndReplace');
    }

    #[DataProvider('cancels')]
    public function test_a_cancel_whose_goods_cannot_go_back_cancels_nothing(string $start, string $door): void
    {
        $this->{$start}();
        $this->keepAsTheStart();
        $before = $this->everything();
        $answer = $this->play($door);

        $this->breaksAt = 'update "product_variants"';
        $told = $this->play($door);

        $this->assertStringContainsString($this->breaksAt, (string) end($this->writes), 'premise: it broke while the goods went back');
        $this->assertNotSame($answer, $told, 'nothing was done, and the answer says it was');
        $this->assertSame([], $this->differences($before, $this->everything()));
    }

    /** @return array<string, array{0: string, 1: int}> */
    public static function doorsThatMakeAnOrder(): array
    {
        return [
            'checkout in the shop app' => ['checkOut', 8],
            'typed in the merchant panel' => ['typeAnOrderInThePanel', 4],
            'typed in the merchant app' => ['typeAnOrderInTheApp', 4],
            'after a card payment' => ['returnFromTheCardPayment', 4],
        ];
    }

    /** The first attempt wrote the new order and lost it, and in the second one somebody else has cancelled the old order. */
    public function test_a_replacement_that_was_lost_is_not_handed_out(): void
    {
        $this->notPaidYet();
        $this->keepAsTheStart();
        [, $replacement] = $this->play('cancelAndReplace');
        $this->assertNotNull($replacement, 'premise: undisturbed there is a replacement');

        $this->meanwhile = fn ($pdo) => $pdo->exec("UPDATE orders SET delivered_status = 2 WHERE id = {$this->order}");
        [$state, $replacement] = $this->play('cancelAndReplace', [count($this->writes)]);

        $this->assertNull($replacement, "answered: {$state}");
        $this->assertCount(1, DB::table('orders')->get());
    }

    /** No door above reaches these inside somebody else's transaction, and they pass the loss on all the same. */
    #[DataProvider('stepsInsideATransaction')]
    public function test_a_step_tells_its_caller_that_the_transaction_is_gone(string $step, int $atLeast): void
    {
        $this->paid();
        WarehouseInventory::allocate((int) $this->store->id, $this->warehouse(), $this->product, 0, 5);
        StockHolds::place([
            'store_id' => $this->store->id, 'product_id' => $this->product, 'quantity' => 1, 'holder_type' => StockHolds::HOLDER_ORDER_FULFILMENT,
            'holder_id' => (string) $this->order, 'expires_at' => now()->addDay(),
        ]);
        $this->keepAsTheStart();

        $this->play($step);
        $writes = $this->writes;
        $this->assertGreaterThanOrEqual($atLeast, count($writes), 'premise: the step did its work');

        foreach ($writes as $i => $sql) {
            $this->assertStringContainsString('Deadlock found', (string) ($this->play($step, [$i + 1])[1] ?? ''), $sql);
        }
    }

    /** @return array<string, array{0: string, 1: int}> what is done, how many writes at least */
    public static function stepsInsideATransaction(): array
    {
        return [
            'points are spent' => ['spendPoints', 2],
            'an exchange takes points back' => ['takeBackPointsForAnExchange', 1],
            'goods that were held leave a warehouse' => ['sellHeldGoods', 4],
            'a card payment is noted on its order' => ['noteTheCapture', 1],
            'the friend who sent the buyer is paid' => ['payTheFriend', 3],
        ];
    }

    #[DataProvider('doorsThatMakeAnOrder')]
    public function test_a_new_order_is_written_whole_or_not_at_all(string $door, int $atLeast): void
    {
        foreach ($this->anOrderIsMade($door, $atLeast) as $i => $sql) {
            $this->assertFalse($this->saysItTookTheOrder($this->play($door, [$i + 1])), "the answer to a transaction that ended at `{$sql}`");
            $this->assertNothingWasOrdered($sql);
        }
    }

    /**
     * WHEN A LOCK WAS ONLY WAITED FOR TOO LONG, THE ORDER IS KEPT, as the catch blocks around its bookkeeping
     * promise: the same writers serve shoppers who have already paid.
     */
    #[DataProvider('doorsThatMakeAnOrder')]
    public function test_a_new_order_is_not_thrown_away_over_its_bookkeeping(string $door, int $atLeast): void
    {
        $writes = $this->anOrderIsMade($door, $atLeast);
        $this->onlyGivesUp = true;
        $kept = [];

        foreach ($writes as $i => $sql) {
            if (! $this->saysItTookTheOrder($this->play($door, [$i + 1]))) {
                $this->assertNothingWasOrdered($sql);

                continue;
            }

            $this->assertCount(count($this->start['orders']) + 1, $this->everything()['orders'], "the order is not there after `{$sql}`");
            $kept[] = $sql;
        }

        $bookkeeping = '/"(lynomia_consent_decisions|order_gateway_references|order_return_policies|store_order_financials|stock_movements)"/';

        $this->assertNotSame([], preg_grep($bookkeeping, $writes), 'premise: the order has bookkeeping');
        $this->assertSame([], array_values(array_diff(preg_grep($bookkeeping, $writes), $kept)), 'an order was thrown away because its bookkeeping had to wait');
    }

    /** @return list<string> the writes of an undisturbed order */
    private function anOrderIsMade(string $door, int $atLeast): array
    {
        $this->aFullBasket();
        $this->keepAsTheStart();
        $this->start = $this->everything();
        $answer = $this->play($door);

        $this->assertTrue($this->saysItTookTheOrder($answer), 'premise: the door took the order. Answer: ' . json_encode($answer));
        $this->assertGreaterThanOrEqual($atLeast, count($this->writes), 'premise: the door did its work');
        $this->assertCount(count($this->start['orders']) + 1, $this->everything()['orders'], 'premise: an order was made');

        return $this->writes;
    }

    private function saysItTookTheOrder(array $answer): bool
    {
        [, $json, $success] = $answer + [null, null, null];

        return in_array($json['status'] ?? null, [1, 'success'], true) || $success !== null;
    }

    private function assertNothingWasOrdered(string $sql): void
    {
        $left = $this->withoutGoodsThatCameBack($this->differences($this->start, $this->everything()));

        $this->assertSame([], $left, "something was left behind by an order that was refused at `{$sql}`");
    }

    /**
     * A checkout takes the goods from the shelf before its order is written, and brings them back when that fails.
     * Both movements stay on record without an order, and they have to cancel each other out.
     */
    private function withoutGoodsThatCameBack(array $different): array
    {
        $left = [];

        foreach ($different['stock_movements']['instead'] ?? [] as $row) {
            $row = json_decode($row);
            $this->assertNull($row->order_id, 'goods were moved for an order that is not there');
            $left["{$row->product_id}/{$row->variant_id}"] = ($left["{$row->product_id}/{$row->variant_id}"] ?? 0)
                + ($row->direction === StockMovement::OUT ? -1 : 1) * (int) $row->quantity;
        }

        if (($different['stock_movements']['missing'] ?? []) === [] && array_filter($left) === []) {
            unset($different['stock_movements']);
        }

        return $different;
    }

    // =============================================================================================
    //  HOW THE ORDER STARTS
    // =============================================================================================

    private function notPaidYet(): void
    {
    }

    /** With everything a paid order brings: the merchant's money, points, a commission. */
    private function paid(): void
    {
        Order::withoutGlobalScopes()->find($this->order)->update(['payment_status' => 'Paid']);
    }

    /** Two kinds of points exclude each other: a shop has the vendored module's tables or the points above. */
    private function clubPoints(): void
    {
        foreach (glob(base_path('packages/workdo/RewardClubPoint/src/database/migrations/2024_04_17_10*.php')) as $migration) {
            (require $migration)->up();
        }

        DB::table('reward_club_points')->insert([
            'customer_id' => $this->buyer->id, 'order_id' => $this->order, 'points' => 40, 'store_id' => $this->store->id,
        ]);
        DB::table('customers')->where('id', $this->buyer->id)->update([LoyaltyBalance::COLUMN => 60]);
    }

    private function paidWithClubPoints(): void
    {
        $this->paid();
        $this->clubPoints();
    }

    private function withARefundAcceptedAndClubPoints(): void
    {
        $this->withARefundAccepted();
        $this->clubPoints();
    }

    private function delivered(): void
    {
        $this->paid();
        DB::table('orders')->where('id', $this->order)->update(['delivered_status' => 1, 'delivery_date' => now()]);
    }

    private function withAReturnAsked(): void
    {
        $this->delivered();
        DB::table('orders')->where('id', $this->order)->update(['return_status' => 1]);
    }

    private function withAReturnedLine(): void
    {
        $this->delivered();
        $this->rewriteTheFirstLine(['return' => 1]);
    }

    private function withARefundAsked(string $state = 'Processing'): void
    {
        $this->delivered();
        $this->rewriteTheFirstLine(['qty' => 2, 'final_price' => 200, 'refunded_qty' => 1, 'refunded_value' => 100]);
        $this->refund = (int) DB::table('order_refunds')->insertGetId([
            'order_id' => $this->order, 'store_id' => $this->store->id,
            'refund_status' => $state, 'refund_reason' => 'Other',
            'product_refund_id' => json_encode([['product_refund_id' => $this->product, 'return_price' => '100', 'quantity' => 1]]),
            'product_refund_price' => 100, 'refund_amount' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function withARefundAccepted(): void
    {
        $this->withARefundAsked('Accept');
    }

    /** The order is with one driver, who earns a commission on it, and another one is free. */
    private function withADriver(): void
    {
        $zone = DB::table('shipping_zones')->insertGetId(['zone_name' => 'Town', 'shipping_method' => 'local pickup', 'store_id' => $this->store->id]);
        $method = DB::table('shipping_methods')->insertGetId(['method_name' => 'Local Pickup', 'zone_id' => $zone, 'store_id' => $this->store->id]);
        [$first, $this->driver] = array_map(fn (string $name): int => (int) DB::table('delivery_boys')->insertGetId([
            'name' => $name, 'email' => "{$name}@example.test", 'password' => 'x', 'contact' => '1', 'created_by' => $this->merchant->id,
            'store_id' => $this->store->id, 'is_commission_enabled' => 1, 'commission_percentage' => 10,
        ]), ['first', 'second']);
        DB::table('orders')->where('id', $this->order)->update(['delivery_id' => $method, 'delivery_price' => 20, 'deliveryboy_id' => $first]);
        DB::table('delivery_earnings')->insert([
            'delivery_boy_id' => $first, 'order_id' => $this->order, 'shipping_method_id' => $method, 'shipping_cost' => 20,
            'commission_percentage' => 10, 'commission_amount' => 2, 'status' => 'pending',
        ]);
    }

    /** Goods, money in the wallet and an order to be paid in cash: every amount that a new currency changes. */
    private function inDollars(): void
    {
        $this->paid();
        $this->makeOrder($this->store, [
            'product_order_id' => 'LOST-2', 'product_price' => 100, 'final_price' => 100, 'currency_code' => 'USD',
            'product_json' => json_encode([['product_id' => $this->product, 'qty' => 1, 'orignal_price' => 100, 'final_price' => 100]]),
        ]);
        $this->grantPermission($this->merchant, 'Manage Setting');
        DB::table('settings')->insert(['name' => 'defult_currancy', 'value' => 'USD', 'store_id' => $this->store->id, 'created_by' => $this->merchant->id]);
        DB::table('currency_rates')->insert([
            'store_id' => $this->store->id, 'currency_code' => 'SYP', 'currency_name' => 'SYP', 'symbol' => 'ل.س', 'rate_per_usd' => 13000,
            'is_active' => 1, 'created_by' => 1,
        ]);
    }

    private function withRoomInThePlan(): void
    {
        $this->merchant->forceFill(['plan_id' => DB::table('plans')->insertGetId([
            'name' => 'plan', 'price' => 0, 'themes' => '[]', 'storage_limit' => '100', 'shipping_method' => 'off',
            'max_stores' => 9, 'max_products' => 9, 'max_users' => 9,
        ])])->save();
        $this->grantPermission($this->merchant, 'Create Product');
        $this->grantPermission($this->merchant, 'Create User');
        DB::table('categories')->insert(['id' => 1, 'name' => 'Textiles', 'slug' => 'textiles', 'store_id' => $this->store->id]);
    }

    // =============================================================================================
    //  THE DOORS
    // =============================================================================================

    private function cancelInThePanel()
    {
        return $this->actingAs($this->merchant)->postJson(route('order.status.change', $this->order), ['delivered' => 'cancel']);
    }

    private function cancelInTheApp()
    {
        return $this->withToken($this->merchantToken)->postJson('/api/admin/orders/update-status', [
            'product_order_id' => 'LOST-1', 'delivered_status' => 2,
        ]);
    }

    private function cancelByStatusChange()
    {
        return $this->withToken($this->merchantToken)
            ->postJson('/api/admin/status-change', ['id' => $this->order, 'delivered' => 'cancel']);
    }

    private function cancelByTheDriverRequest()
    {
        return $this->withToken($this->merchantToken)->postJson('/api/admin/order-cancel', ['order_id' => $this->order]);
    }

    private function cancelByTheCourier()
    {
        return $this->withToken(self::COURIER_SECRET)->withHeader('X-Platform', 'deliverysyria')
            ->postJson('/api/delivery-syria/orders/update-status', ['product_order_id' => 'LOST-1', 'status' => 2]);
    }

    private function cancelOnTheWeb()
    {
        Auth::guard('customers')->login($this->buyer);

        return (new OrderController())->status_cancel(
            $this->request(['order_id' => $this->order, 'order_status' => 'cancel']),
            $this->store->slug
        );
    }

    private function cancelOverTheApi()
    {
        return $this->withToken($this->buyerToken)->postJson("/api/{$this->store->slug}/order-status-change", [
            'order_id' => $this->order, 'order_status' => 'cancel',
        ]);
    }

    private function cancelInTheShopApp()
    {
        return $this->withToken($this->buyerToken)
            ->postJson("/api/v1/{$this->store->slug}/orders/cancel", ['order_id' => $this->order]);
    }

    private function cancelAndReplace(): array
    {
        $this->actingAs($this->merchant);
        [$state, $replacement, $reason] = OrderReplacement::cancelAndReplace(
            Order::withoutGlobalScopes()->find($this->order),
            $this->merchant
        ) + [null, null, null];

        return [$state, $replacement?->id, $reason];
    }

    private function approveTheReturn()
    {
        return $this->actingAs($this->merchant)->postJson(route('order.return.request'), ['id' => $this->order, 'status' => 2]);
    }

    private function returnOneLine(): array
    {
        $this->actingAs($this->merchant);

        return (array) Order::product_return(['product_id' => $this->product, 'variant_id' => 0, 'order_id' => $this->order]);
    }

    private function acceptTheRefund()
    {
        $this->actingAs($this->merchant);

        return (new Refunds())->updateRefundStatus($this->request(['refund_id' => $this->refund]));
    }

    private function rejectTheRefund()
    {
        $this->actingAs($this->merchant);

        return (new Refunds())->CancelRefundStatus($this->request(['refund_id' => $this->refund, 'subtotal' => 300]));
    }

    private function putRefundedGoodsBack()
    {
        $this->actingAs($this->merchant);

        return (new Refunds())->RefundStock($this->request(['refundId' => $this->refund]));
    }

    private function payTheRefund()
    {
        $this->actingAs($this->merchant);

        return (new Refunds())->RefundAmonut($this->request([
            'refundId' => $this->refund, 'refund_amount' => '100', 'isTrendingChecked' => 'false',
        ]), $this->order);
    }

    private function exchange(): array
    {
        $this->actingAs($this->merchant);
        [$state, $exchange, $reason] = OrderExchange::record(Order::withoutGlobalScopes()->find($this->order), [
            'product_id' => $this->product, 'variant_id' => 0,
            'replacement_product_id' => $this->product, 'replacement_variant_id' => 0,
            'replacement_price' => '90.00', 'units' => 1,
        ], $this->merchant) + [null, null, null];

        return [$state, is_object($exchange) ? $exchange->id : $exchange, $reason];
    }

    private function markAsPaid()
    {
        return $this->actingAs($this->merchant)
            ->postJson(route('order.payment.status'), ['order_id' => $this->order, 'payment_status' => 'Paid']);
    }

    private function markAsPaidInTheApp()
    {
        return $this->withToken($this->merchantToken)->postJson('/api/admin/orders/update-status', [
            'product_order_id' => 'LOST-1', 'payment_status' => 'Paid',
        ]);
    }

    private function markAsNotPaid()
    {
        return $this->actingAs($this->merchant)
            ->postJson(route('order.payment.status'), ['order_id' => $this->order, 'payment_status' => 'Unpaid']);
    }

    private function assignInThePanel()
    {
        return $this->actingAs($this->merchant)->postJson('/order-assign', ['order_id' => $this->order, 'delivery_boy' => $this->driver]);
    }

    private function assignInTheApp()
    {
        return $this->withToken($this->merchantToken)
            ->postJson("/api/admin/assignOrders?store_id={$this->store->id}", ['order_id' => $this->order, 'delivery_boy' => $this->driver]);
    }

    private function changeTheCurrency()
    {
        return $this->actingAs($this->merchant)->postJson('/currency-settings', ['defult_currancy' => 'ل.س-SYP']);
    }

    private function changeTheCurrencyInTheApp()
    {
        return $this->withToken($this->merchantToken)->postJson('/api/admin/updateCurrencyApi', [
            'store_id' => $this->store->id, 'defult_currancy' => 'SYP', 'defult_currancy_symbol' => 'ل.س',
        ]);
    }

    private function openAStoreInThePanel()
    {
        return $this->actingAs($this->merchant)
            ->post(route('stores.store'), ['storename' => 'Second store', 'theme_id' => 'stylique', 'theme_dir' => 'stylique']);
    }

    private function openAStoreInTheApp()
    {
        return $this->withToken($this->merchantToken)->postJson('/api/admin/createStoreApi', ['storename' => 'Second store']);
    }

    private function addAStaffMember()
    {
        return $this->actingAs($this->merchant)->post(route('users.store'), [
            'name' => 'Rana', 'email' => 'rana@example.test', 'password' => 'Str0ng-passw0rd!', 'password_confirmation' => 'Str0ng-passw0rd!',
            'role' => DB::table('roles')->where('name', "granted-role-{$this->merchant->id}")->value('id'),
        ]);
    }

    private function addAProductInThePanel()
    {
        return $this->actingAs($this->merchant)->post(route('product.store'), $this->newProduct());
    }

    private function addAProductInTheApp()
    {
        return $this->withToken($this->merchantToken)
            ->post('/api/admin/addproduct', ['store_id' => $this->store->id, 'description' => 'x'] + $this->newProduct());
    }

    private function newProduct(): array
    {
        return [
            'name' => 'Hat', 'category_id' => 1, 'status' => 1, 'variant_product' => 0, 'price' => 10, 'sale_price' => 0, 'cost_price' => 5,
            'trending' => 0, 'track_stock' => 1, 'product_stock' => 7, 'stock_status' => 'in_stock', 'low_stock_threshold' => 0,
            'cover_image' => UploadedFile::fake()->image('cover.jpg'), 'product_image' => [UploadedFile::fake()->image('one.jpg')],
        ];
    }

    private function spendPoints(): array
    {
        return [DB::transaction(fn () => LoyaltyProgramme::forStore((int) $this->store->id)->redeemFor((int) $this->buyer->id))];
    }

    private function takeBackPointsForAnExchange(): array
    {
        return [DB::transaction(fn () => LoyaltyProgramme::reverseForExchangeDifference($this->order, 1, 100.0, (int) $this->store->id))];
    }

    private function writeAnOrderByItself(): array
    {
        return [$this->makeOrder($this->store, [
            'product_order_id' => 'LOST-2', 'customer_id' => $this->buyer->id, 'is_guest' => 0, 'payment_type' => 'bank_transfer',
            'payment_status' => 'Paid',
        ])->id];
    }

    private function noteTheCapture(): array
    {
        return [DB::transaction(fn () => GatewayReference::recordBoundCapture($this->store->id, 'stripe', 'capture-2', $this->order))];
    }

    private function payTheFriend(): array
    {
        // paid() has paid them already, and an order pays once.
        DB::table('affiliate_transactions')->where('order_id', $this->order)->delete();

        return [DB::transaction(fn () => ReferralRewards::grantFor(Order::withoutGlobalScopes()->find($this->order), $this->buyer))];
    }

    private function sellHeldGoods(): array
    {
        return DB::transaction(fn () => (new ProductStockService())->decrementProductStock(Product::find($this->product), 1, evidence: [
            'store_id' => $this->store->id, 'order_id' => $this->order, 'reason' => StockMovement::REASON_ORDER_PLACE,
            'hold_holder_type' => StockHolds::HOLDER_ORDER_FULFILMENT, 'hold_holder_id' => (string) $this->order,
        ]));
    }

    private function checkOut()
    {
        return $this->withToken($this->buyerToken)->postJson("/api/v1/{$this->store->slug}/checkout", [
            'customer_id' => $this->buyer->id, 'payment_type' => 'cod', CheckoutConsentCapture::FIELD => 1,
            'delivery_id' => $this->shipping, 'method_id' => $this->shipping, 'coupon_info' => ['coupon_code' => 'SAVE10'],
            'billing_info' => [
                'firstname' => 'Sami', 'lastname' => 'A', 'email' => $this->buyer->email, 'billing_user_telephone' => '0999000111',
                'billing_address' => 'Street 1', 'billing_postecode' => '11111', 'billing_country' => '101', 'billing_state' => '1',
                'billing_city' => '1', 'billing_company_name' => '', 'delivery_address' => 'Street 1', 'delivery_postcode' => '11111',
                'delivery_country' => '101', 'delivery_state' => '1', 'delivery_city' => '1',
            ],
        ]);
    }

    /** A card payment came back: the capture is on record already, and now its order is written. */
    private function returnFromTheCardPayment(): array
    {
        app(PendingGatewayClaim::class)->remember($this->store->id, 'stripe', ['capture-1']);
        DB::transaction(fn () => $this->makeOrder($this->store, ['customer_id' => $this->buyer->id, 'is_guest' => 0, 'payment_status' => 'Paid']));

        return [200, ['status' => 1]];
    }

    private function typeAnOrderInThePanel()
    {
        return $this->actingAs($this->merchant)->post(route('order.store'), $this->typedOrder());
    }

    private function typeAnOrderInTheApp()
    {
        return $this->withToken($this->merchantToken)->postJson("/api/admin/createOrderViaApi?store_id={$this->store->id}", $this->typedOrder());
    }

    private function typedOrder(): array
    {
        return [
            'customer_id' => $this->buyer->id, 'payment_type' => 'bank_transfer', 'payment_status' => 'Paid',
            'products' => [
                ['product_id' => $this->product, 'quantity' => 2, 'price' => 100],
                ['product_id' => $this->withSizes, 'variant_id' => $this->variant, 'quantity' => 1, 'price' => 50],
            ],
            'final_price' => 250, 'delivery_price' => 0, 'tax_price' => 0,
            'first_name' => 'Sami', 'last_name' => 'A', 'email' => $this->buyer->email, 'telephone' => '0999000111',
            'address' => 'Street 1', 'city' => 'Damascus', 'state' => 'Damascus', 'country' => 'Syria', 'postcode' => '11111',
        ];
    }

    // =============================================================================================
    //  THE COPY, AND THE DATABASE THAT ENDS A TRANSACTION
    // =============================================================================================

    private function workOnACopyOfTheDatabase(): void
    {
        $this->folder = storage_path('framework/testing/lost-transaction-' . getmypid());
        File::deleteDirectory($this->folder);
        File::ensureDirectoryExists($this->folder);

        $this->usual = DB::getDefaultConnection();
        DB::rollBack();
        DB::unprepared("VACUUM INTO '{$this->folder}/start.sqlite'");
        DB::beginTransaction();

        config(['database.connections.copy' => [
            'database' => "{$this->folder}/start.sqlite", 'synchronous' => 'OFF',
        ] + config("database.connections.{$this->usual}")]);
        $this->app->instance('db.transactions', new DatabaseTransactionsManager());
        DB::setDefaultConnection('copy');
    }

    private function keepAsTheStart(): void
    {
        DB::purge('copy');
    }

    /** The door, used from the same start every time: the same rows, the same ids, nothing remembered. */
    private function play(string $door, array $endsAt = []): array
    {
        DB::purge('copy');
        File::delete("{$this->folder}/run-{$this->runs}.sqlite");
        $file = "{$this->folder}/run-" . ++$this->runs . '.sqlite';
        File::copy("{$this->folder}/start.sqlite", $file);
        config(['database.connections.copy.database' => $file]);

        Cache::flush();
        Auth::forgetGuards();
        $this->flushHeaders();
        $this->flushSession();
        date_default_timezone_set(config('app.timezone')); // reading a product's price changes it for the whole process
        $this->writes = $this->transactions = [];
        $this->endsAt = $endsAt;
        DB::connection()->beforeExecuting($this->watch(...));
        DB::connection()->beforeStartingTransaction(function ($connection): void {
            $connection->transactionLevel() > 0 || $this->transactions[] = [];
        });
        DB::connection()->setQueryGrammar(new class(DB::connection()) extends SQLiteGrammar {
            protected function compileLock(Builder $query, $value): string
            {
                return $value ? '/* locked */' : '';
            }
        });

        try {
            $answer = $this->{$door}();
        } catch (RuntimeException $e) {
            return ['broke down', $e->getMessage()]; // a door called without the framework around it, which would answer 500
        }

        return is_array($answer) ? $answer : [
            $answer->getStatusCode(), json_decode((string) $answer->getContent(), true), session('success'), session('error'),
        ];
    }

    private function watch(string $sql, array $bindings, $connection): void
    {
        if ($connection->transactionLevel() === 0) {
            return;
        }

        $this->transactions[array_key_last($this->transactions)][] = $sql;

        if (! preg_match('/^\s*(insert|update|delete|replace)\b/i', $sql)) {
            return;
        }

        $this->writes[] = $sql;

        if (in_array(count($this->writes), $this->endsAt, true)) {
            if ($this->onlyGivesUp) {
                throw $this->refusal($connection, $sql, $bindings, 'HY000', 'General error: 1205 Lock wait timeout exceeded');
            }

            // As on MySQL: the whole transaction is gone before the code hears of it, and PDO knows.
            $connection->getPdo()->rollBack();
            $this->meanwhile?->__invoke($connection->getPdo());

            throw $this->refusal($connection, $sql, $bindings, '40001', 'Serialization failure: 1213 Deadlock found when trying to get lock');
        }

        if ($this->breaksAt !== null && str_contains($sql, $this->breaksAt)) {
            throw new RuntimeException('as planned');
        }
    }

    /** What Laravel hands to the code when MySQL refuses a statement. */
    private function refusal($connection, string $sql, array $bindings, string $state, string $says): QueryException
    {
        $refused = new PDOException("SQLSTATE[{$state}]: {$says}; try restarting transaction");
        (new ReflectionProperty($refused, 'code'))->setValue($refused, $state);

        return new QueryException($connection->getName(), $sql, $connection->prepareBindings($bindings), $refused);
    }

    /** @return array<string, list<string>> every row of every table */
    private function everything(): array
    {
        $rows = [];

        foreach (DB::table('sqlite_master')->where('type', 'table')->where('name', '<>', 'sqlite_sequence')->orderBy('name')->pluck('name') as $table) {
            $rows[$table] = DB::table($table)->get()->map(function ($row) use ($table) {
                if (in_array($table, ['products', 'product_variants'], true)) {
                    unset($row->updated_at); // goods that left the shelf and came back are the same goods
                }

                // Different every time: the name of an uploaded file, the salt of a password, a clock that is read past the frozen one.
                unset($row->email_verified_at, $row->cover_image_path, $row->cover_image_url, $row->image_path, $row->image_url, $row->password);

                return json_encode($row);
            })->all();
        }

        return array_filter($rows);
    }

    /** @return array<string, array{missing: list<string>, instead: list<string>}> */
    private function differences(array $expected, array $actual): array
    {
        $different = [];

        foreach (array_unique([...array_keys($expected), ...array_keys($actual)]) as $table) {
            $missing = array_values(array_diff($expected[$table] ?? [], $actual[$table] ?? []));
            $instead = array_values(array_diff($actual[$table] ?? [], $expected[$table] ?? []));

            if ($missing !== [] || $instead !== []) {
                $different[$table] = ['missing' => $missing, 'instead' => $instead];
            }
        }

        return $different;
    }

    // =============================================================================================
    //  FIXTURES
    // =============================================================================================

    /** Two lines whose goods have left the shelf, and a review by its buyer. Not paid yet. */
    private function anOrder(): void
    {
        $line = ['variant_id' => 0, 'price' => 100, 'orignal_price' => 100, 'return' => 0];
        $this->order = (int) $this->makeOrder($this->store, [
            'product_order_id' => 'LOST-1', 'customer_id' => $this->buyer->id, 'is_guest' => 0,
            'payment_type' => 'bank_transfer', 'payment_status' => 'Unpaid', 'delivered_status' => 0,
            'product_price' => 400, 'delivery_price' => 0, 'tax_price' => 0, 'coupon_price' => 0, 'final_price' => 400,
            'product_json' => json_encode([
                ['product_id' => $this->product, 'name' => 'Scarf', 'qty' => 3, 'final_price' => 300] + $line,
                ['product_id' => $this->withSizes, 'name' => 'Coat', 'qty' => 2, 'final_price' => 100, 'variant_id' => $this->variant, 'price' => 50, 'orignal_price' => 50] + $line,
            ]),
        ])->id;

        foreach ([[$this->product, null, 3], [$this->withSizes, $this->variant, 2]] as [$product, $variant, $units]) {
            StockMovement::record([
                'store_id' => $this->store->id, 'order_id' => $this->order, 'product_id' => $product, 'variant_id' => $variant,
                'direction' => StockMovement::OUT, 'quantity' => $units, 'applied' => true, 'reason' => StockMovement::REASON_ORDER_PLACE,
            ]);
        }

        DB::table('order_billing_details')->insert([
            'order_id' => $this->order, 'product_order_id' => 'LOST-1', 'first_name' => 'Sami', 'last_name' => 'A',
            'email' => $this->buyer->email, 'telephone' => '0999000111', 'address' => 'Street 1',
        ]);
        DB::table('testimonials')->insert([
            'product_id' => $this->product, 'category_id' => null, 'store_id' => $this->store->id, 'user_id' => $this->buyer->id,
            'rating_no' => 5, 'verified_purchase' => 1, 'verified_order_id' => $this->order,
        ]);
    }

    /** A shop that delivers and asks who wants its news, two kinds of goods in the buyer's basket, a coupon, a card payment on record. */
    private function aFullBasket(): void
    {
        GatewayReference::claim($this->store->id, 'stripe', 'capture-1', '100');
        config(['lynomia.enabled' => true]);
        LynomiaStoreLink::create([
            'store_id' => $this->store->id, 'owner_user_id' => $this->merchant->id, 'state' => LinkState::ACTIVE, 'link_mode' => LynomiaStoreLink::MODE_PROVISION,
            'checkout_optin_enabled' => true, 'consent_policy_version' => 'v1',
        ]);
        $this->merchant->forceFill(['plan_id' => DB::table('plans')->insertGetId([
            'name' => 'plan', 'price' => 0, 'themes' => '[]', 'storage_limit' => '100', 'shipping_method' => 'off',
        ])])->save();

        foreach (['stock_management' => 'on', 'out_of_stock_threshold' => '0', 'notification' => '[]'] as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value, 'created_by' => $this->merchant->id, 'store_id' => $this->store->id,
            ]);
        }

        DB::table('countries')->insertOrIgnore(['id' => 101, 'name' => 'Syria']);
        DB::table('states')->insertOrIgnore(['id' => 1, 'name' => 'Damascus', 'country_id' => 101]);
        DB::table('cities')->insertOrIgnore(['id' => 1, 'name' => 'Damascus', 'country_id' => 101, 'state_id' => 1]);
        $this->shipping = (int) DB::table('shippings')->insertGetId([
            'name' => 'standard', 'slug' => 'standard', 'store_id' => $this->store->id,
        ]);
        DB::table('coupons')->insert([
            'coupon_name' => 'SAVE10', 'coupon_code' => 'SAVE10', 'coupon_type' => 'percentage', 'discount_amount' => 10,
            'coupon_limit' => 100, 'coupon_limit_user' => 100, 'coupon_expiry_date' => '2027-12-22', 'free_shipping_coupon' => 0,
            'status' => 1, 'store_id' => $this->store->id,
        ]);

        foreach ([[$this->product, 0, 2, 100], [$this->withSizes, $this->variant, 1, 50]] as [$product, $variant, $units, $price]) {
            DB::table('carts')->insert([
                'customer_id' => $this->buyer->id, 'product_id' => $product, 'variant_id' => $variant, 'qty' => $units,
                'price' => $units * $price, 'store_id' => $this->store->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function rewriteTheFirstLine(array $values): void
    {
        $lines = json_decode((string) DB::table('orders')->where('id', $this->order)->value('product_json'), true);
        $lines[0] = array_merge($lines[0], $values);
        DB::table('orders')->where('id', $this->order)->update(['product_json' => json_encode($lines)]);
    }

    private function product(string $name, int $stock, array $columns = []): int
    {
        return (int) DB::table('products')->insertGetId(array_merge([
            'name' => $name, 'slug' => strtolower($name), 'price' => 100, 'sale_price' => 100, 'product_stock' => $stock,
            'track_stock' => 1, 'variant_product' => 0, 'status' => 1, 'stock_status' => 'in_stock',
            'store_id' => $this->store->id, 'created_by' => $this->store->created_by, 'created_at' => now(), 'updated_at' => now(),
        ], $columns));
    }

    private function warehouse(): int
    {
        return (int) DB::table(WarehouseInventory::WAREHOUSES)->insertGetId([
            'store_id' => $this->store->id, 'name' => 'Depot', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function shopper(array $columns): Customer
    {
        return Customer::withoutGlobalScopes()->forceCreate(array_merge([
            'first_name' => 'Sami', 'last_name' => 'A', 'email' => 'shopper-' . $columns['affiliate_code'] . '@example.test',
            'mobile' => '0999000111', 'password' => 'x', 'store_id' => $this->store->id, 'status' => 1,
            'register_type' => 'email', 'commission_amount' => 0,
        ], $columns));
    }

    private function request(array $input): Request
    {
        $request = Request::create('/', 'POST', $input);
        $request->setLaravelSession(app('session.store'));

        return $request;
    }
}
