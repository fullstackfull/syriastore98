<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Services\StockHolds;
use App\Support\Api\StockHoldPayload;
use App\Support\Commerce\InventoryFigures;
use App\Support\Commerce\InventoryQuantities;
use App\Traits\ApiResponser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * `INV-002` — THE ADMIN API'S TWO DOORS ONTO HELD STOCK.
 * =================================================================================================
 *
 *     GET  api/admin/stock-holds                  {@see index()}    what is held, and the figures
 *     POST api/admin/stock-holds/{hold}/release   {@see release()}  end one hold
 *
 * **ONE CLASS, BECAUSE THE AUTHORIZATION FRAME MUST NOT EXIST TWICE.** {@see merchant()},
 * {@see store()}, {@see locale()} and {@see integer()} are the tenancy resolution both doors run,
 * and a second controller would have meant a second copy of a tenant predicate that can drift out
 * of agreement with this one -- the hazard this project has paid for repeatedly and the reason the
 * read door's own figures go through one engine. The web twin
 * ({@see \App\Http\Controllers\StockHoldController}) has the same shape for the same reason:
 * list, place and release in one class behind one gate helper. The permissions differ by door and
 * are two separate methods on purpose -- see {@see mayWrite()}.
 * =================================================================================================
 *
 * THE GAP THIS CLOSES, MEASURED. `held`, `available` and `over_committed` occur **zero** times in
 * `Api\DashboardController`: the admin API publishes `product_stock` and nothing else. So on a store
 * with holds the merchant's browser shows one number and their phone shows a larger one, with
 * nothing on the phone able to explain the difference — and the conclusion a merchant draws is that
 * the smaller figure is broken. The web half of `INV-002` shipped on 2026-12-06
 * ({@see \App\Http\Controllers\StockHoldController}, which lists, places and releases holds and
 * prints all three figures); this is the Flutter half of the READ.
 *
 * -------------------------------------------------------------------------------------------------
 * 1. `over_committed` SHIPS IN THE SAME PAYLOAD, AND THAT IS THE PROPERTY THE DESIGN TURNS ON
 * -------------------------------------------------------------------------------------------------
 *
 * `available` is `max(0, recorded - held)` — it CLAMPS, so it is silent: *"0 free"* and *"nothing is
 * promised"* are one reading. A door publishing `available` alone would be worse than no door at
 * all, because it would replace one unexplained number with another. Every line this handler emits
 * carries all nine figures, always — on a store with no holds, and on an installation where the
 * ledger table does not exist, where they are honestly zero and `ledger_installed` says which.
 * {@see StockHoldPayload} holds that argument at length.
 *
 * -------------------------------------------------------------------------------------------------
 * 2. ONE ENGINE, READ TWICE — NO SECOND AVAILABILITY BASIS ANYWHERE IN THIS FILE
 * -------------------------------------------------------------------------------------------------
 *
 * Every figure comes back from {@see InventoryFigures::forLine()}, which calls
 * {@see InventoryQuantities::forProduct()} — the single source `INV-002` asks for and the only place
 * the one subtraction in this codebase lives. The held units come from {@see StockHolds}, the only
 * reader of `product_stock_holds`.
 *
 * **NO QUANTITY IN THIS HANDLER IS DERIVED FROM ANOTHER** — stated that way rather than as "there is
 * no arithmetic here", which an earlier draft of this docblock claimed and which is not true of a
 * file that bounds a `limit` and counts lines. What matters is the narrower property: nothing here
 * subtracts, clamps or re-derives a stock figure. The only arithmetic over a quantity is the pair of
 * aggregates in the envelope, each a `count()` or an `array_sum()` of `over_committed` as the ENGINE
 * computed it, and each named as being over the lines in THIS response rather than as a store total.
 * `Inv002StockHoldApiDoorTest::test_neither_new_file_computes_an_availability_of_its_own` asserts
 * the absence by source census — `availableUnits`, `max(0,` and a hand-built `'available' =>` are
 * all refused in both new files — because a controller that subtracts is how a reservation ledger
 * starts disagreeing with itself, and it passes every runtime test until the day the two copies
 * diverge.
 *
 * `reserved_agrees` AND `held_agrees` ARE WHY THERE IS NO `reservedAcross` BATCHING PARAMETER, and
 * the cost is stated rather than hidden: the engine re-reads the store's open order book for each
 * line, so this handler bounds the response at {@see MAX_LINES} lines exactly as the web screen
 * bounds its page at 25. Handing the engine a pre-fetched reserved map — the obvious optimisation —
 * would make `reserved_agrees` compare a value with itself, i.e. turn a real check into a vacuous
 * one, and a vacuous check is worse than none because it reports success.
 *
 * -------------------------------------------------------------------------------------------------
 * 3. THE STORE COMES FROM THE AUTHENTICATED PRINCIPAL. `store_id` IS A SELECTOR, NOT A PREDICATE
 * -------------------------------------------------------------------------------------------------
 *
 * CLAUDE.md: *"a tenant predicate built from caller-supplied input is not a tenant check — it only
 * compares the caller's own two values"*, and it records four separate defects of that shape. So
 * {@see store()} derives the set of stores from the PRINCIPAL — `UserPolicy::merchantTenantRoot()`,
 * the same predicate `Api\DashboardController::resolveOwnedStore()` uses and the one that requires
 * the tenant root to be a type-`admin` row — and a `store_id` that arrives in the query string can
 * only SELECT among that set. Outside it, it resolves nothing.
 *
 * `product_id` IS ISOLATED TOO, and with the ROW rather than the value: `Product` registers
 * `StoreScope` and is NOT in `config/tenancy.php`'s `scoped_models`, so the scope adds no predicate
 * for any principal and `Product::find()` reaches every tenant's catalogue — the S19 stock drain.
 * The lookup here is a raw unfiltered read followed by an explicit comparison, which is what lets
 * *"no such product"* and *"that product is another store's"* be different sentences, as they are on
 * the web twin. Nothing else arrives from the request: `variant_id` is deliberately NOT a parameter,
 * because a named product publishes its own variants' lines and that is one fewer id to confine.
 *
 * RAW READS, NOT ELOQUENT, for the reason this slice's own census notes give for these two tables:
 * `Product` is `Cachable`, these reads can span a catalogue, and CLAUDE.md's measured hazard is a
 * raw *write* leaving Eloquent reads stale — nothing here writes at all.
 *
 * -------------------------------------------------------------------------------------------------
 * 4. NO 401, ON ANY PATH, AND THE ROUTE IS NEW
 * -------------------------------------------------------------------------------------------------
 *
 * The shipped Flutter app force-clears its session on any 401 (`lib/network/network.dart` maps it to
 * `_handleUnauthorized()`), so a 401 here would log a merchant out of the whole app because a
 * driver's token touched a stock endpoint. Every refusal below is `ApiResponser::error()`'s HTTP
 * **200** with `{status: 0, message: …}`, which the app's own `apiRefused()` already reads as a
 * refusal — the same choice `Api\MerchantHelpController` made for the same reason. And this is a
 * NEW route: no existing response shape, key or status changes, so no installed copy of the app can
 * regress on it.
 *
 * `custom.auth` IS NOT AN AUDIENCE CHECK. It resolves a Sanctum token and logs its owner into the
 * guard matching the TOKENABLE CLASS, so a shopper's and a driver's token both PASS it on an
 * `api/admin` route. The principal is therefore DERIVED — `auth('web')->user()` plus an
 * `instanceof User` test — and never read from the request. A customer-token probe cannot test that
 * trap (a `Customer` token takes the safe branch of the shape that produced thirty-one measured
 * defects), so `Inv002StockHoldApiDoorTest` drives a merchant, a customer AND a driver token.
 *
 * -------------------------------------------------------------------------------------------------
 * THE PERMISSION IS `Manage Products`, AN EXISTING SEEDED NAME
 * -------------------------------------------------------------------------------------------------
 *
 * The same ability the web read door asks for, so the two cannot drift. A NEW permission name would
 * be a row `Utility::addNewData()` never seeds, which no role could hold, and the feature would ship
 * refused for every merchant on the platform. Laratrust runs with `permissions_as_gates => false`,
 * so `@can()`/`$user->can()` are ALWAYS false here and the check is `isAbleTo()` — and because
 * `isAbleTo()` alone REFUSES the platform operator, the operator is tested first by the string
 * comparison on `users.type` that is this platform's only operator signal.
 *
 * @see \App\Http\Controllers\StockHoldController        the merchant WEB door: list, place, release
 * @see \App\Support\Api\StockHoldPayload                the one shape, shared by both doors
 * @see \Tests\Feature\Commerce\Inv002StockHoldApiDoorTest          the read door
 * @see \Tests\Feature\Commerce\Inv002StockHoldReleaseDoorTest      the write door
 * @see tests/Support/Security/bin/verify-stock-hold-release-idempotence-on-mysql.php
 */
class StockHoldApiController extends Controller
{
    use ApiResponser;

    /**
     * How many live holds one response lists, and the ceiling on `limit`.
     *
     * Bounded because every LINE costs an order-book pass (see the class docblock, §2), not because
     * the ledger read is expensive.
     */
    private const MAX_HOLDS = 100;

    /** The default when the client asks for no particular number. */
    private const DEFAULT_HOLDS = 50;

    /**
     * How many LINES of figures one response carries.
     *
     * The web screen's own page is 25 for the same reason: each line re-reads the store's open order
     * book so that `reserved_agrees` stays a real check.
     */
    private const MAX_LINES = 25;

    /**
     * WHAT IS HELD IN THIS MERCHANT'S STORE, ON WHAT, FOR WHOM, UNTIL WHEN — AND THE NINE FIGURES.
     *
     *     store_id    optional. A SELECTOR among the stores the principal owns, never a predicate.
     *                 Required of the platform operator, who owns none.
     *     product_id  optional. One product's own line plus every variant's line. Absent, the lines
     *                 are the ones that actually have live holds, which is the question the screen
     *                 asks.
     *     limit       optional, 1..100 live holds.
     *     lang        optional, the device's language; the merchant's `users.language` otherwise.
     */
    public function index(Request $request): JsonResponse
    {
        $merchant = $this->merchant();

        if (! $merchant instanceof User) {
            return $this->refusal();
        }

        if (! $this->mayRead($merchant)) {
            return $this->refusal();
        }

        $storeId = $this->store($request, $merchant);

        if ($storeId === null) {
            /* ONE SENTENCE FOR "not yours" AND "there is no such store", deliberately, and unlike
               the product refusals below: `resolveOwnedStore()` conflates them across the whole
               admin API family, and answering differently here would tell a caller walking
               `store_id` 1..N which integers are stores on this platform — a disclosure the web
               door cannot make at all, because it takes no store id. */
            return $this->error([], __('No store is selected.'));
        }

        $locale = $this->locale($request, $merchant);
        $asked = $this->product($request);
        $name = '';

        if ($asked !== null) {
            $row = DB::table('products')->where('id', $asked)->first(['id', 'store_id', 'name']);

            /*
             * ASK ABOUT THE ROW, NOT THE VALUE — two refusals keyed on the REASON, which is the rule
             * `StockHolds::lockedTarget()` and the web door both follow: a lookup carrying the
             * caller's own store in its WHERE answers *"no such product"* for another store's row,
             * which is a different fact and sends a merchant looking for something that is sitting
             * in somebody else's shop. The comparison below is the whole tenancy control for this
             * id; the unfiltered read decides nothing.
             */
            if ($row === null) {
                return $this->error([], __('Product not found.'));
            }

            if ((int) $row->store_id !== $storeId) {
                return $this->error([], __('That product belongs to another store.'));
            }

            $name = (string) ($row->name ?? '');
        }

        $installed = StockHolds::available();
        $holds = StockHolds::live($storeId, $this->limit($request));
        $held = StockHolds::heldAcross($storeId);
        $reserved = InventoryQuantities::reservedAcross($storeId);

        /* THE NAMES ARE RESOLVED ONCE, for both lists. They were looked up inside each of the two
           list builders, which is the same query twice on every request: the ids are identical
           because both lists are built from the same `$holds` collection. */
        $names = $this->names($storeId, $holds->pluck('product_id')->all());

        $lines = $asked === null
            ? $this->heldLines($storeId, $holds, $names, $reserved, $held, $locale)
            : $this->productLines($storeId, $asked, $name, $reserved, $held, $locale);

        return $this->success([
            /*
             * SAID OUT LOUD RATHER THAN ASSUMED. The ledger's migration is development-and-test
             * only, so on an installation without it every held figure is zero — and *"nothing is
             * held"* and *"this installation cannot hold anything"* are different facts. The web
             * screen prints the same distinction for the same `D-15` reason; an app that could not
             * tell them apart would show a merchant an empty table and no explanation.
             */
            'ledger_installed' => $installed,
            'store_id' => $storeId,
            'locale' => $locale,
            'holds' => $this->holdList($holds, $names, $locale),
            'holds_count' => $holds->count(),
            'lines' => $lines,
            /*
             * TWO AGGREGATES OVER THE LINES IN *THIS* RESPONSE, and the naming is the honest part: a
             * client paging through products must not add them up across requests, and neither is a
             * store total. They exist so the app can badge a screen without re-deriving anything —
             * each is a count or a sum of `over_committed`, which the engine computed, and not a
             * second availability basis of this handler's own.
             */
            'over_committed_lines' => count(array_filter(
                $lines,
                static fn (array $line): bool => $line['over_committed'] > 0
            )),
            'over_committed_units' => array_sum(array_column($lines, 'over_committed')),
            'lines_truncated' => count($lines) >= self::MAX_LINES,
        ], 'stock holds');
    }

    /**
     * END ONE HOLD: `POST api/admin/stock-holds/{hold}/release`.
     *
     *     hold   the ROUTE parameter, and the only identifier this handler takes from the path.
     *     store_id / lang   exactly as {@see index()} reads them.
     *
     * -------------------------------------------------------------------------------------------
     * THE IDEMPOTENCE KEY IS THE ROW'S OWN STATE, AND THERE IS NO CLIENT TOKEN
     * -------------------------------------------------------------------------------------------
     *
     * **DECIDED IN THIS LANE, 2026-12-06, and recorded here because the next reader will reach for
     * an `Idempotency-Key` header.** A caller-supplied idempotency token is a caller-supplied
     * IDENTIFIER, which is the single most productive defect shape in this codebase — thirty-one
     * measured handlers that took their target from request input — and it would buy nothing here,
     * because the server already owns a perfectly good key: the hold row, and whether its
     * `released_at` is stamped. `product_stock_holds` carries
     * `UNIQUE (store_id, holder_type, holder_id, line_key)`, so at most ONE row exists per
     * justification per line per store, which is what makes the row's own identity a sufficient key
     * rather than a convenient one. A client token would also have to be stored, aged out and
     * tenant-scoped — three new failure modes for a question the schema has already answered.
     *
     * **A SECOND RELEASE SUCCEEDS. IT IS NOT AN ERROR.** A double-tap on a phone is the ordinary
     * case, and a refusal there teaches merchants to distrust the button — so an already-released
     * hold answers `status: 1` with the SAME key set, `released: false` and `already_released:
     * true`. A refusal is reserved for a hold that is not theirs or does not exist, which the read
     * door already keeps as two different sentences.
     *
     * -------------------------------------------------------------------------------------------
     * THE DECISION RESTS ON A CONDITIONAL `UPDATE`, NOT ON THE READ ABOVE IT
     * -------------------------------------------------------------------------------------------
     *
     * **SO THERE IS NO TRANSACTION AND NO LOCK HERE, DELIBERATELY, AND THAT IS THE WHOLE
     * CONCURRENCY ARGUMENT.** {@see StockHolds::release()} compiles to
     * `UPDATE … SET released_at = ? WHERE store_id = ? AND holder_type = ? AND holder_id = ? AND
     * line_key = ? AND released_at IS NULL` — one statement whose own WHERE carries the predicate
     * the decision needs, so the row can be stamped exactly once however many requests race, and
     * the loser's affected-row count is 0 rather than a second write. `$ended > 0` is therefore the
     * answer to *"did THIS call end it"* and is read FROM the write.
     *
     * CLAUDE.md records the opposite shape as measured and expensive: a `lockForUpdate()` followed
     * by a plain count wrote 8 of a coupon capped at 1, MORE than the unguarded code, because every
     * waiter woke holding a pre-queue REPEATABLE READ snapshot. That hazard needs a decision resting
     * on a plain READ. This one does not have one, and *"put the lock first"* would not have been
     * the correction. `verify-stock-hold-release-idempotence-on-mysql.php` proves it on a real
     * MariaDB with eight concurrent releases and keeps both broken shapes as permanent controls —
     * because `lockForUpdate()` compiles to NOTHING on SQLite and no test in this suite can fail
     * for any of it.
     *
     * **NOTHING IS WRITTEN BEFORE THE DECISION**, which is the half people forget: a refusal inside
     * a transaction cannot undo an autocommit side effect that preceded it, so the ordering is
     * itself a property to test rather than a comment to write. Every refusal below returns before
     * any write, the only write in the handler is the conditional `UPDATE`, and
     * `test_a_refused_release_writes_nothing` drives all four refusals and reads the ledger back
     * raw. The one thing written on a refused request is `AdminApiLog`'s access-log LINE, which is
     * a file and is correct to write for a refusal.
     *
     * -------------------------------------------------------------------------------------------
     * WHICH KEY THE HOLD ID IS READ FROM — THE TRAP THE WEB TWIN RECORDS
     * -------------------------------------------------------------------------------------------
     *
     * `Request::__get` reads `all()` BEFORE route parameters, so `$request->hold` resolves to a
     * POSTED BODY KEY when both exist — and a handler that authorises one row while releasing
     * another is not authorised at all. The id is a METHOD ARGUMENT, which is the route parameter
     * and which no body key can change; `test_a_body_key_cannot_redirect_the_release` posts
     * `hold=<another store's hold>` to prove it.
     *
     * NO ROUTE-MODEL BINDING, for the reason the web door gives: no model is bound to this table,
     * and a bound model would be resolved before any gate ran.
     *
     * THE PERMISSION IS `Edit Products` — the WRITE half of the existing seeded pair the web door
     * asks for, so the two doors cannot drift, and narrower than the read door's `Manage Products`.
     */
    public function release(Request $request, $holdId): JsonResponse
    {
        $merchant = $this->merchant();

        if (! $merchant instanceof User) {
            return $this->refusal();
        }

        if (! $this->mayWrite($merchant)) {
            return $this->refusal();
        }

        $storeId = $this->store($request, $merchant);

        if ($storeId === null) {
            return $this->error([], __('No store is selected.'));
        }

        $locale = $this->locale($request, $merchant);

        if (! StockHolds::available()) {
            /* The ledger's migration is development-and-test only. A door that answered "no such
               reservation" on an installation without the table would send a merchant looking for
               a row that could never have existed. */
            return $this->error([], StockHoldPayload::phraseFor(
                StockHolds::refusalPhrase(StockHolds::LEDGER_UNAVAILABLE),
                $locale
            ));
        }

        /*
         * ASK ABOUT THE ROW, NOT THE VALUE, and through the service rather than a raw read: the
         * reserved quantity has exactly ONE source and one source means one file naming the table.
         * `rowById()` carries NO store filter on purpose, which is what lets the two refusals below
         * be different sentences — and it matters more here than on the web twin, because both of
         * them are HTTP 200 with `status: 0` and the status can say neither.
         */
        $row = StockHolds::rowById($holdId);

        if ($row === null) {
            return $this->error([], StockHoldPayload::phraseFor(
                StockHolds::refusalPhrase(StockHolds::NOTHING_TO_RELEASE),
                $locale
            ));
        }

        if ((int) $row->store_id !== $storeId) {
            return $this->error([], StockHoldPayload::phraseFor(
                StockHolds::refusalPhrase(StockHolds::FOREIGN_HOLD),
                $locale
            ));
        }

        /*
         * RELEASED BY ITS OWN HOLDER AND LINE, not by its row id, so this goes through the SAME
         * keyed path every automatic release uses (`releaseConsumed()` after a sale, and the
         * merchant's web button) rather than inventing a second one. The unique key means that pair
         * names at most one row, so this cannot end a hold the merchant did not press.
         */
        $ended = StockHolds::release($storeId, $row->holder_type, $row->holder_id, $row->line_key);

        $productId = (int) ($row->product_id ?? 0);
        $variantId = (int) ($row->variant_id ?? 0);

        /* RE-READ AFTER THE WRITE, so `released_at` is the stamp this request produced on the first
           call and the EARLIER one on a retry — the difference a merchant asking "when did that
           end?" needs. Raw, so no model cache can serve the pre-write row. */
        $settled = StockHolds::rowById($holdId);

        /*
         * THE FIGURES COME BACK IN THE SAME RESPONSE, from the same engine the read door uses, so
         * the app can repaint the line without a second call -- and so that `available` is never
         * published without `over_committed` beside it. The maps are the store-wide ones the engine
         * expects; this is ONE line, so the bound the read door needs does not arise.
         */
        $figures = InventoryFigures::forLine(
            $storeId,
            $productId,
            $variantId,
            InventoryQuantities::reservedAcross($storeId),
            StockHolds::heldAcross($storeId)
        );

        $names = $this->names($storeId, [$productId]);

        return $this->success([
            'ledger_installed' => true,
            'store_id' => $storeId,
            'locale' => $locale,
            /*
             * THE HOLD IN THE *SAME* SHAPE THE READ DOOR LISTS IT IN, built by the same method, so
             * a client has one parser for a hold and not two -- and so `holder_type` arrives here
             * as the STABLE machine value it must send back, with the translated label beside it
             * rather than in place of it. Built from the SETTLED row, which is the row as it now
             * stands rather than as it stood before the write.
             */
            'hold' => StockHoldPayload::hold(
                $settled ?? $row,
                (string) ($names[$productId] ?? ''),
                $locale
            ),
            /*
             * EXACTLY ONE OF THESE IS TRUE, by the unique key: `released` says this call ended it,
             * `already_released` says an earlier one did. Both travel because a client switching on
             * either reads the same fact, and an older build that ignores the second still behaves.
             */
            'released' => $ended > 0,
            'already_released' => $ended === 0,
            /* THE STAMP, from the re-read: this request's on the first call and the EARLIER one on
               a retry, which is what a merchant asking "when did that end?" needs. */
            'released_at' => isset($settled->released_at) && $settled->released_at !== null
                ? (string) $settled->released_at
                : null,
            'line' => StockHoldPayload::line(
                $productId,
                $variantId,
                (string) ($names[$productId] ?? ''),
                $figures,
                $locale
            ),
        ], StockHoldPayload::outcome($ended > 0, $locale));
    }

    /**
     * PROMISE UNITS TO SOMETHING: `POST api/admin/stock-holds`.
     *
     *     body: product_id, quantity, holder_type, holder_id, expires_at, variant_id?, note?
     *     query: store_id?, lang?   — exactly as {@see index()} and {@see release()} read them
     *
     * -------------------------------------------------------------------------------------------
     * THE STORE AND THE OWNER COME FROM THE PRINCIPAL; EVERYTHING ELSE IS THE HOLD'S OWN CONTENT
     * -------------------------------------------------------------------------------------------
     *
     * `store_id` is resolved by {@see store()} from the authenticated principal and is passed to the
     * service as an INTEGER this handler owns — the body cannot reach it, and
     * `test_a_store_id_in_the_body_cannot_select_a_store` pins that rather than leaving it to be
     * inferred from which method name happens to be used. `held_by` is `$merchant->id`: a
     * caller-supplied owner would make the ledger a record of whoever the caller NAMED.
     *
     * `product_id` and `variant_id` travel to the service UNVALIDATED BY THIS HANDLER, deliberately,
     * and that is not a gap: {@see StockHolds::lockedTarget()} reads the product with NO store
     * filter and compares `store_id` itself, which is what lets *"that product is not in your
     * store"* and *"that product no longer exists"* be different sentences. A pre-check here would
     * duplicate the comparison, and worse — see the transaction note below — it would add a plain
     * read where there is currently none.
     *
     * -------------------------------------------------------------------------------------------
     * **DO NOT WRAP THIS IN A TRANSACTION. IT IS THE ONE CHANGE THAT WOULD REINTRODUCE OVERSELL.**
     * -------------------------------------------------------------------------------------------
     *
     * `StockHolds::place()` opens its own transaction whose FIRST statement is a LOCKING read
     * (`lockForUpdate()` on the product row) and whose availability `SUM` over the other holds is a
     * plain read taken AFTER it. Under InnoDB's REPEATABLE READ a locking read does not pin the
     * snapshot, so that `SUM` sees the latest committed version and the decision is sound —
     * measured on MariaDB 10.11 as sound on 15 of 15 attempts
     * (`verify-stock-hold-release-idempotence-on-mysql.php` shape D).
     *
     * An outer `DB::transaction()` here would destroy that. `place()`'s transaction would become a
     * savepoint inside this one, and ANY plain read taken in this handler first — a product lookup,
     * a settings read, a permission row — would pin the snapshot BEFORE the lock, which is exactly
     * the shape CLAUDE.md records writing **8** redemptions of a coupon capped at 1, more than the
     * unguarded code. The hazard is counter-intuitive in the direction that gets it added:
     * *"wrapping a stock write in a transaction"* reads as a safety improvement and is the
     * regression. `test_the_handler_opens_no_transaction_of_its_own` asserts the absence by source
     * census, because nothing at runtime on SQLite can fail for it.
     *
     * -------------------------------------------------------------------------------------------
     * TEN REFUSAL SENTENCES, ONE PER REASON, AND THE VOCABULARY IS THE SERVICE'S
     * -------------------------------------------------------------------------------------------
     *
     * Every refusal is `ApiResponser::error()`'s HTTP **200** with `status: 0`, so the status can
     * distinguish none of them and the words are the whole answer — the same argument as the web
     * twin's, one step sharper because a 302 at least differs from a 200.
     * {@see StockHolds::refusalPhrase()} is the single vocabulary both doors read.
     *
     * THE HOLDER TYPE IS NARROWED TO THE TWO A MERCHANT PLACES BY HAND, as on the web screen:
     * `cart_line` and `unpaid_order` belong to a shopper-side producer that does not exist yet, and
     * accepting them here would let a merchant mint a hold that a cart event would later release out
     * from under them.
     */
    public function place(Request $request): JsonResponse
    {
        $merchant = $this->merchant();

        if (! $merchant instanceof User) {
            return $this->refusal();
        }

        if (! $this->mayWrite($merchant)) {
            return $this->refusal();
        }

        $storeId = $this->store($request, $merchant);

        if ($storeId === null) {
            return $this->error([], __('No store is selected.'));
        }

        $locale = $this->locale($request, $merchant);

        $holderType = is_string($request->input('holder_type'))
            ? (string) $request->input('holder_type')
            : '';

        /*
         * REFUSED HERE RATHER THAN BY THE SERVICE, because the service's vocabulary is the WIDER
         * one: `place()` accepts all four declared holder types, since the automatic producers use
         * it. The narrowing to the merchant's two is a property of the DOOR, and it reuses the
         * service's sentence for the same reason the rest do.
         */
        if (! in_array($holderType, StockHolds::MERCHANT_HOLDER_TYPES, true)) {
            return $this->error([], StockHoldPayload::phraseFor(
                StockHolds::refusalPhrase(StockHolds::UNKNOWN_HOLDER_TYPE),
                $locale
            ));
        }

        /*
         * THE HOLDER ID IS TRIMMED HERE, ONCE, AND THE SAME VALUE IS USED TO READ THE ROW BACK.
         * `StockHolds::place()` trims before writing and {@see StockHolds::liveHold()} does NOT, so
         * a raw value passed to both would look up a key the service never wrote: a trailing space
         * on an otherwise perfect request would answer a refusal AFTER the hold had been placed,
         * the worst possible pairing of outcome and message.
         *
         * **AND OVER HTTP THAT PAIRING CANNOT ARISE, WHICH IS WHY THIS TRIM IS KEPT RATHER THAN
         * RELIED ON.** Measured 2026-12-06: `Illuminate\Foundation\Http\Middleware\TrimStrings`
         * is item 5 of the GLOBAL middleware stack, so no request can deliver an untrimmed string
         * to this handler at all, and a mutant that removed this trim SURVIVED the whole roster.
         * It stays because `liveHold()`'s asymmetry is real for any in-process caller and because
         * deleting it would make the handler depend on a framework default that a future
         * `$middleware->trimStrings(except: ...)` could switch off for this path -- but no test
         * here can fail for it, and
         * `Inv002StockHoldPlaceDoorTest::test_a_holder_id_with_surrounding_space_still_reads_its_own_row_back`
         * now says so in its own premise instead of implying otherwise.
         *
         * `is_scalar` first, because `holder_id[]=x` makes this an ARRAY and `(string)` on an array
         * is not a string. That guard IS load-bearing: `TrimStrings` leaves an array alone.
         */
        $holderId = is_scalar($request->input('holder_id'))
            ? trim((string) $request->input('holder_id'))
            : '';

        /*
         * THE DATE AND THE NOTE ARE ADMITTED ONLY AS SCALARS. `StockHolds::expiry()` ends in
         * `Carbon::parse((string) $raw)`, and `(string)` on an array raises rather than parsing, so
         * an array here would be an HTTP 500 where a refusal belongs. A non-scalar becomes null,
         * which the service answers with *"say when the reservation ends"* — a sentence that is true
         * of a request carrying no usable date.
         */
        $outcome = StockHolds::place([
            /* THE STORE IS THE RESOLVED INTEGER, never `$request->input('store_id')`. */
            'store_id' => $storeId,
            'product_id' => $request->input('product_id'),
            'variant_id' => $request->input('variant_id'),
            'quantity' => $request->input('quantity'),
            'holder_type' => $holderType,
            'holder_id' => $holderId,
            'expires_at' => is_scalar($request->input('expires_at'))
                ? $request->input('expires_at')
                : null,
            /* THE OWNER IS THE AUTHENTICATED PRINCIPAL, as on the web door. */
            'held_by' => $merchant->id,
            /* THE NOTE IS PASSED AS IT ARRIVED. {@see StockHolds::note()} is its one
               normaliser -- it answers a non-string with null, trims, and bounds the length -- and
               a second `is_string` here was an exact copy of its first line. Proved redundant by a
               mutant that SURVIVED removing it, which is the only way a duplicated guard announces
               itself: both copies have to be wrong before any test can fail. */
            'note' => $request->input('note'),
        ]);

        if ($outcome !== '') {
            return $this->error([], StockHoldPayload::phraseFor(
                StockHolds::refusalPhrase($outcome),
                $locale
            ));
        }

        /*
         * READ THE HOLD BACK THROUGH THE SERVICE rather than echoing the request, so the response
         * describes the ROW that exists — `place()` is an `updateOrInsert` on the unique key, so a
         * merchant re-confirming an existing promise gets the row's own id and its stored expiry,
         * which is not always the string they sent (a `Y-m-d` becomes the END of that day).
         */
        $row = StockHolds::liveHold($storeId, $holderType, $holderId);

        if ($row === null) {
            /* UNREACHABLE BY ANY KNOWN PATH and therefore not silently treated as success: the
               service answered '' so the row was written. Reported as a refusal rather than as a
               payload of nulls, which is what a client would have to guess its way through. */
            return $this->error([], StockHoldPayload::phraseFor(
                StockHolds::refusalPhrase(StockHolds::MALFORMED),
                $locale
            ));
        }

        $productId = (int) ($row->product_id ?? 0);
        $variantId = (int) ($row->variant_id ?? 0);

        $figures = InventoryFigures::forLine(
            $storeId,
            $productId,
            $variantId,
            InventoryQuantities::reservedAcross($storeId),
            StockHolds::heldAcross($storeId)
        );

        $names = $this->names($storeId, [$productId]);

        return $this->success([
            'ledger_installed' => true,
            'store_id' => $storeId,
            'locale' => $locale,
            /* THE SAME `hold` AND `line` SHAPES ALL THREE DOORS PUBLISH. */
            'hold' => StockHoldPayload::hold($row, (string) ($names[$productId] ?? ''), $locale),
            'line' => StockHoldPayload::line(
                $productId,
                $variantId,
                (string) ($names[$productId] ?? ''),
                $figures,
                $locale
            ),
        ], StockHoldPayload::phraseFor('Stock reserved.', $locale));
    }

    // =============================================================================================
    // internals
    // =============================================================================================

    /**
     * THE PRINCIPAL, DERIVED — never read from the request. See the class docblock, §4.
     *
     * `auth('web')` AND NOT `auth()`: the default guard IS `web`, so the two are the same object
     * today, and naming the guard means a change to `auth.defaults` cannot quietly turn this into
     * *"whoever happens to be signed in"*. `Api\MerchantHelpController::merchant()` is the same
     * three lines with the same note.
     */
    private function merchant(): ?User
    {
        $user = auth('web')->user();

        return $user instanceof User ? $user : null;
    }

    /**
     * MAY THIS PRINCIPAL READ STOCK FIGURES? The operator first, then the seeded ability.
     *
     * THERE IS NO SUPER-ADMIN BYPASS ON THIS PLATFORM: `isAbleTo()` alone REFUSES the platform
     * operator, so an authorization check that asked it first and stopped would lock the operator
     * out of their own platform. Operator status is a string comparison on `users.type`, normalised
     * the way `PlatformOperatorOnly::handle()` and `resolveOwnedStore()` normalise it.
     */
    private function mayRead(User $merchant): bool
    {
        if (strtolower(trim((string) $merchant->type)) === 'super admin') {
            return true;
        }

        return (bool) $merchant->isAbleTo('Manage Products');
    }

    /**
     * MAY THIS PRINCIPAL END A HOLD? `Edit Products`, the write half of the seeded pair.
     *
     * A SEPARATE METHOD RATHER THAN A PARAMETER ON {@see mayRead()}, so that each door's permission
     * is a line a mutation can delete on its own: a single `permits($user, $name)` would have one
     * arm covering two doors, and an arm that reddens for the wrong door proves nothing about the
     * other. The operator limb is repeated for the same reason it exists there -- `isAbleTo()`
     * alone REFUSES the platform operator -- and the two limbs are asserted to agree by
     * `Inv002StockHoldReleaseDoorTest::test_the_two_permission_limbs_admit_the_operator_alike`.
     *
     * THE OPERATOR MAY WRITE ONLY INTO A STORE THEY NAMED. {@see store()} never calls
     * `getCurrentStore()`, which answers a literal `1` for an operator who has chosen nothing and
     * where store 1 is a real merchant's store -- the measured reason the WEB door has no operator
     * limb at all. Here the operator falls through every limb unless they send `store_id`, so the
     * write is always into a tenant they named.
     */
    private function mayWrite(User $merchant): bool
    {
        if (strtolower(trim((string) $merchant->type)) === 'super admin') {
            return true;
        }

        return (bool) $merchant->isAbleTo('Edit Products');
    }

    /**
     * THE STORE, FROM THE PRINCIPAL. A `store_id` in the request can only select among their own.
     *
     * Three limbs, and the order is the point:
     *
     *   1. A `store_id` was sent: it is accepted only if the OWNERSHIP query — built from the
     *      principal — returns that row. `UserPolicy::merchantTenantRoot()` and not `creatorId()`,
     *      because `creatorId()` answers the operator's id for a user rooted at the platform (a
     *      demoted merchant, or staff the operator created) and would then select the OPERATOR's
     *      stores; a null root resolves nothing, which fails closed.
     *   2. Nothing was sent: `users.current_store`, the merchant's own panel selection — but only
     *      after the same ownership query confirms it, because that column is caller-writable
     *      through the product and is a literal `1` for an operator who has chosen nothing, and
     *      store 1 is a real merchant's store. That is the measured reason
     *      `StockHoldController` has no operator limb at all.
     *   3. Still nothing, and the tenant owns exactly ONE store: that store. A single-store merchant
     *      is the common case and asking their app to name an id it never learned would make the
     *      endpoint unusable for them.
     *
     * The operator falls through every limb unless they name a store, which is correct: they own no
     * store and must say which tenant they are looking at.
     */
    private function store(Request $request, User $merchant): ?int
    {
        $operator = strtolower(trim((string) $merchant->type)) === 'super admin';

        /* RESOLVED ONCE, OUTSIDE THE CLOSURE, which runs up to three times below:
           `merchantTenantRoot()` performs a `User::find()`, so asking it per limb was three
           lookups for one answer that cannot change inside one request. */
        $root = $operator ? null : UserPolicy::merchantTenantRoot($merchant);

        $owned = function () use ($operator, $root) {
            $query = DB::table('stores');

            if ($operator) {
                return $query;
            }

            if ($root === null) {
                /*
                 * NO MERCHANT TENANT ROOT, NO STORES -- AND THE REFUSAL IS EXPLICIT BECAUSE THE
                 * OBVIOUS ALTERNATIVE IS NOT FAIL-CLOSED.
                 *
                 * Letting a null root fall through to `->where('created_by', $root)` looks safe and
                 * is not: `Builder::where()` turns a null value with `=` into `whereNull($column)`,
                 * so the predicate would select every store whose `created_by` IS NULL rather than
                 * none. `stores.created_by` is `unsignedBigInteger` with no `->nullable()` today, so
                 * that set happens to be empty -- which is accidental safety resting on a migration,
                 * exactly the kind this codebase has been bitten by. `1 = 0` can only narrow, and it
                 * says so whatever the schema does next.
                 */
                return $query->whereRaw('1 = 0');
            }

            return $query->where('created_by', $root);
        };

        $asked = $this->integer($request->query('store_id'));

        if ($asked !== null) {
            $row = $owned()->where('id', $asked)->first(['id']);

            return $row === null ? null : (int) $row->id;
        }

        if ($operator) {
            return null;
        }

        $current = $this->integer($merchant->current_store);

        if ($current !== null) {
            $row = $owned()->where('id', $current)->first(['id']);

            if ($row !== null) {
                return (int) $row->id;
            }
        }

        $only = $owned()->limit(2)->pluck('id');

        return $only->count() === 1 ? (int) $only->first() : null;
    }

    /**
     * The product the client named, or null.
     *
     * A METHOD-LOCAL READ OF `query()` AND NOT `$request->product_id`: CLAUDE.md records that
     * `Request::__get` reads `all()` BEFORE route parameters, and `query()` names the source
     * exactly. `FILTER_VALIDATE_INT` and not `is_numeric`, which accepts `'5.9'` and rejects
     * `'5abc'` while MySQL coerces `'5abc'` to 5.
     */
    private function product(Request $request): ?int
    {
        $asked = $this->integer($request->query('product_id'));

        return $asked !== null && $asked > 0 ? $asked : null;
    }

    /**
     * The lines that actually have live holds — the question the merchant's screen asks.
     *
     * THE PRODUCT AND VARIANT IDS COME FROM THE HOLD ROWS, which are this store's own records read
     * through `StockHolds::live()`'s store predicate, so no identifier in this method came from the
     * request. The names arrive pre-resolved from {@see index()} -- ONE query scoped to the store,
     * shared with the holds list; a hold whose product was deleted is absent from the map and falls
     * back to the line key, which is what lets the merchant see it at all.
     *
     * @param  \Illuminate\Support\Collection<int, object>  $holds
     * @param  array<int, string>  $names  {@see names()}, resolved once by the caller for both lists
     * @param  array<string, array{reserved: int, undetermined_orders: int}>  $reserved
     * @param  array<string, int>  $held
     * @return list<array<string, mixed>>
     */
    private function heldLines(
        int $storeId,
        $holds,
        array $names,
        array $reserved,
        array $held,
        string $locale
    ): array {
        $lines = [];

        foreach ($holds as $hold) {
            $productId = (int) ($hold->product_id ?? 0);
            $variantId = (int) ($hold->variant_id ?? 0);

            if ($productId <= 0) {
                continue;
            }

            $key = StockHolds::lineKey($productId, $variantId);

            /* ONE ENTRY PER LINE, NOT PER HOLD. Several holds share a line — the ledger is unique on
               the justification, not on the product — and a line repeated in the list would make the
               two aggregates above count the same over-commitment twice. */
            if (isset($lines[$key]) || count($lines) >= self::MAX_LINES) {
                continue;
            }

            $lines[$key] = StockHoldPayload::line(
                $productId,
                $variantId,
                (string) ($names[$productId] ?? $key),
                InventoryFigures::forLine($storeId, $productId, $variantId, $reserved, $held),
                $locale
            );
        }

        return array_values($lines);
    }

    /**
     * One named product's own line, then every variant's line.
     *
     * A VARIANT IS A DIFFERENT DIMENSION AND ITS FIGURES DO NOT COME TO THE PRODUCT'S. It sells from
     * `product_variants.stock` and its order lines carry its own `variant_id`, which
     * `InventoryController::variantFigures()` records in the same words for the same screen. Both
     * ids are named in the variant read: `store_id` is the tenancy control and `product_id` stops a
     * caller reading another product's variant figures under this product's heading.
     *
     * @param  array<string, array{reserved: int, undetermined_orders: int}>  $reserved
     * @param  array<string, int>  $held
     * @return list<array<string, mixed>>
     */
    private function productLines(
        int $storeId,
        int $productId,
        string $name,
        array $reserved,
        array $held,
        string $locale
    ): array {
        $lines = [
            StockHoldPayload::line(
                $productId,
                InventoryQuantities::NO_VARIANT,
                $name,
                InventoryFigures::forLine($storeId, $productId, InventoryQuantities::NO_VARIANT, $reserved, $held),
                $locale
            ),
        ];

        $variants = DB::table('product_variants')
            ->where('store_id', $storeId)
            ->where('product_id', $productId)
            ->orderBy('id')
            ->limit(self::MAX_LINES - 1)
            ->get(['id', 'variant', 'sku']);

        foreach ($variants as $variant) {
            $label = trim((string) ($variant->variant ?? '')) !== ''
                ? (string) $variant->variant
                : (string) ($variant->sku ?? '');

            $lines[] = StockHoldPayload::line(
                $productId,
                (int) $variant->id,
                $label !== '' ? $name . ' — ' . $label : $name,
                InventoryFigures::forLine($storeId, $productId, (int) $variant->id, $reserved, $held),
                $locale
            );
        }

        return $lines;
    }

    /**
     * The live holds, in the one shape.
     *
     * @param  \Illuminate\Support\Collection<int, object>  $holds
     * @param  array<int, string>  $names  {@see names()}, resolved once by the caller
     * @return list<array<string, mixed>>
     */
    private function holdList($holds, array $names, string $locale): array
    {
        return array_values(array_map(
            static fn ($hold): array => StockHoldPayload::hold(
                $hold,
                $names[(int) ($hold->product_id ?? 0)] ?? null,
                $locale
            ),
            $holds->all()
        ));
    }

    /**
     * Product names for a set of ids, in one query, scoped to the store.
     *
     * @param  array<int, mixed>  $ids
     * @return array<int, string>
     */
    private function names(int $storeId, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

        if ($ids === []) {
            return [];
        }

        return DB::table('products')
            ->where('store_id', $storeId)
            ->whereIn('id', $ids)
            ->pluck('name', 'id')
            ->all();
    }

    /** How many live holds the client asked for, bounded. */
    private function limit(Request $request): int
    {
        $asked = $this->integer($request->query('limit'));

        if ($asked === null || $asked < 1) {
            return self::DEFAULT_HOLDS;
        }

        return min($asked, self::MAX_HOLDS);
    }

    /**
     * THE READER'S LANGUAGE: what the device asked for if the application ships it, else the
     * merchant's own `users.language`, else the application default.
     *
     * THE APP'S LANGUAGE IS A DEVICE CHOICE THE SERVER CANNOT KNOW, which is why `lang` is accepted
     * at all — a merchant who set the app to Arabic must not be served English phrases because
     * `users.language` still says `en`. `Api\MerchantHelpController::locale()` carries the same
     * argument.
     *
     * IT IS NOT `ContextualHelp::normaliseLocale()`, WHICH THIS METHOD'S FIRST DRAFT USED. That
     * helper folds to the DOCUMENTATION centre's two locales, so it answers `en` for every one of
     * the ten other translation files `resources/lang/` ships (`da`, `de`, `es`, `fr`, `he`, `it`,
     * `ja`, `nl`, … — read from the directory) — a German merchant would have been handed English
     * phrases by a function whose name says it normalises. These are UI strings, so the set that
     * matters is the set of translation files, and `lang_path()` resolves to `resources/lang/` in
     * this installation rather than to Laravel 11's default `lang/`.
     *
     * THE VALUE REACHES `trans(..., $locale)` AND THEREFORE A FILE PATH, so it is not merely
     * trimmed: Laravel's JSON loader resolves `lang_path("{$locale}.json")`, which a `../` would
     * walk. The region is stripped (`ar-SY`, `ar_SA` → `ar`, because a device locale usually carries
     * one), then TWO LOWERCASE LETTERS AND NOTHING ELSE is the whole accepted alphabet, and the
     * file must exist. Anything else falls through to the merchant's own setting.
     */
    private function locale(Request $request, User $merchant): string
    {
        foreach ([$request->query('lang'), $merchant->language ?? ''] as $candidate) {
            $asked = is_string($candidate) ? $candidate : '';
            $asked = strtolower(trim($asked));
            $asked = explode('-', str_replace('_', '-', $asked))[0];

            if (preg_match('/^[a-z]{2}$/', $asked) !== 1) {
                continue;
            }

            if (is_file(lang_path($asked . '.json'))) {
                return $asked;
            }
        }

        /*
         * THE APPLICATION DEFAULT, AND NOT `OrderStatusContract::localeForRequest()`, which this
         * method's first draft ended with. That helper reads `users.language` itself, so it was a
         * SECOND reader of the very value the loop above already tried -- and the duplication was
         * not harmless: the mutation that removed the merchant's own language from the loop
         * SURVIVED, because the fallback silently did the same job. One source for the principal's
         * language, one fallback for when it has none.
         */
        return app()->getLocale();
    }

    /**
     * A strict integer, or null.
     *
     * `is_scalar` FIRST, because `?store_id[]=1` makes `query()` an ARRAY and `(string)` on an array
     * is a TypeError — an HTTP 500 where a refusal belongs.
     */
    private function integer(mixed $value): ?int
    {
        if (! is_scalar($value)) {
            return null;
        }

        $parsed = filter_var((string) $value, FILTER_VALIDATE_INT);

        return $parsed === false ? null : (int) $parsed;
    }

    /**
     * A 200 CARRYING `status: 0`, NEVER A 401. See the class docblock, §4.
     *
     * The message is one the application already ships and is the string repo B's
     * `lib/network/result.dart` names as what the backend sends when it refuses on permission, so
     * the app's own refusal handling and this endpoint say the same words.
     */
    private function refusal(): JsonResponse
    {
        return $this->error([], __('You do not have permission to perform this action.'));
    }
}
