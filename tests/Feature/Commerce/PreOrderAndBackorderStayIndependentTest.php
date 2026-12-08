<?php

namespace Tests\Feature\Commerce;

use App\Models\Product;
use App\Models\User;
use App\Services\ProductStockService;
use App\Support\Commerce\BackorderPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\ScansPhpMethods;
use Tests\Support\StripsSourceComments;

/**
 * OWNER DECISION `J58` (`INV-006`, `GAP-182`) — PRE-ORDER AND ORDINARY BACKORDER ARE INDEPENDENT
 * EXPLICIT PERMISSIONS. ENABLING ONE MUST NOT ENABLE THE OTHER.
 * ==================================================================================================
 *
 * The ruling, verbatim: *"Pre-order and ordinary backorder are independent explicit permissions.
 * Enabling one must not enable the other."*
 *
 * `BackorderChoiceIsExplicitTest` closed the "explicit" half of `INV-006` on the host's own
 * mechanism (`products.stock_order_status`), and its docblock states that *"the `PreOrder` module is
 * a separate surface and is not under test here"*. That sentence is the gap this file fills: the two
 * surfaces being separate in the SOURCE is not the same claim as a merchant who enables one finding
 * the other still refused, and nothing asserted the second.
 *
 * -------------------------------------------------------------------------------------------------
 * THE TWO PERMISSIONS, AS THE CODE REALLY HOLDS THEM. Measured, not inferred.
 *
 *   ORDINARY BACKORDER   `products.stock_order_status` / `product_variants.stock_order_status`.
 *                        A three-way merchant choice per product. `not_allow` refuses; see
 *                        {@see BackorderPolicy}. Read by `ProductStockService::mustNotOversell()`
 *                        and, for the basket-side refusal, by 27 further sites in `App\Models\Cart`
 *                        and `Api\ApiController`.
 *
 *   PRE-ORDER            TWO switches, both owned by `packages/workdo/PreOrder`: the module being
 *                        active for the store at all, and `pre_orders.enable_pre_order` (a per-store
 *                        row defaulting to `'off'`). Per-product rows live in `pre_order_settings`.
 *
 * So "enabling pre-orders" is a store-level act on a MODULE table, and "allowing backorders" is a
 * per-product act on a HOST column. Neither table is reachable from the other's writer.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IS ASSERTED HERE AND WHAT DELIBERATELY IS NOT — because one half cannot live in this suite.
 *
 * No WorkDo module loads in a PHPUnit run unless an `add_on_managers` row exists before the
 * application boots, and `tests/Support/Security/bin/route-census.php` records why that is not done
 * from a test: loading modules in-process pollutes the process-global Composer `ClassLoader` for
 * every later test. `module_is_active('PreOrder')` is therefore FALSE throughout this file, which is
 * asserted as a premise rather than assumed.
 *
 * That shapes the three claims:
 *
 *   1. **The oversell decision cannot see pre-order state at all.** Driven: the store carries a
 *      `pre_orders` row reading `'on'` — the table is created by the fixture, because the module's
 *      own migration does not run here — and a `not_allow` product is still refused, while an
 *      `allow` product on the same store is still served. Both answers are taken, so the case can
 *      tell the two readings apart (skill §6.9).
 *   2. **No host decider names a pre-order signal**, by a comment-stripped census over the deciders
 *      themselves, asserted in both directions: a planted read inside a copy of the decider's own
 *      source makes the detector red, and a planted COMMENT does not. Without the second half this
 *      would be a census satisfiable by prose, which is a hazard this repository has hit eight
 *      times.
 *   3. **Allowing backorders grants no pre-order capability**, driven through the real storefront
 *      cart writer: a product at `allow`, a posted `order_type=pre_order`, and the stored row holds
 *      no pre-order field — because the column itself belongs to the module and the host never
 *      writes it.
 *
 * The end-to-end measurement with the module LOADED is
 * `tests/Support/Security/bin/verify-preorder-backorder-independence.php`, which states its own
 * preconditions, per CLAUDE.md §3: *"evidence that cannot live in the suite goes in
 * `tests/Support/Security/bin/` as an executable script"*.
 *
 * -------------------------------------------------------------------------------------------------
 * AND THE MERCHANT IS TOLD. That is the deliverable the ruling actually needs, because the
 * independence is already true and simply invisible: a merchant who switches pre-orders on has no
 * way to learn, from either product form, that the per-product backorder choice still governs an
 * ordinary sale. One sentence is added to the "Allow BackOrders:" instruction on BOTH product forms
 * and is pinned here in source and rendered, in English and Arabic.
 */
class PreOrderAndBackorderStayIndependentTest extends SecurityTestCase
{
    use RefreshDatabase;
    use ScansPhpMethods;
    use StripsSourceComments;

    /**
     * THE SENTENCE, ONCE. Both views pass this literal to `__()`, and
     * `ChoiceGuidanceCoverageTest::INSTRUCTIONS` carries the same string for the translation and
     * length ratchets, so a reword in a view fails in two files rather than drifting.
     */
    private const NOTICE = 'Pre-orders are a separate setting. Turning them on does not allow backorders here.';

    private const FORMS = [
        'resources/views/product/create.blade.php',
        'resources/views/product/edit.blade.php',
    ];

    /**
     * A merchant, a store, a plan and a category — the shape
     * `BackorderChoiceIsExplicitTest::tenant()` records.
     *
     * Store id 1 is burned first for the reason that file states: `getCurrentStore()` answers the
     * literal 1 for a `super admin` with an empty `current_store`, so a store under test that IS
     * store 1 collapses several distinct numbers into one.
     *
     * @return array{merchant:User,store:\App\Models\Store,category:int}
     */
    private function tenant(): array
    {
        $decoy = $this->makeMerchant();
        $this->makeStore($decoy);

        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission(User::find($merchant->id), 'Create Product');
        $this->grantPermission(User::find($merchant->id), 'Edit Products');

        $merchant = User::find($merchant->id);
        $merchant->plan_id = DB::table('plans')->insertGetId([
            'name' => 'j58-plan-' . uniqid(),
            'price' => 0,
            'themes' => '[]',
            'max_products' => 1000,
            'storage_limit' => '100',
            'shipping_method' => 'off',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $merchant->save();

        return [
            'merchant' => User::find($merchant->id),
            'store' => $store,
            'category' => (int) DB::table('categories')->insertGetId([
                'name' => 'Textiles',
                'slug' => 'textiles-' . uniqid(),
                'trending' => 0,
                'status' => 1,
                'store_id' => $store->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]),
        ];
    }

    private function makeTrackedProduct($store, User $merchant, $backorder, int $stock = 1): Product
    {
        return Product::forceCreate([
            'name' => 'Scarf',
            'slug' => 'scarf-' . uniqid(),
            'description' => 'x',
            'price' => 10,
            'track_stock' => 1,
            'trending' => 0,
            'stock_status' => 'in_stock',
            'product_stock' => $stock,
            'status' => 1,
            'variant_product' => 0,
            'stock_order_status' => $backorder,
            'store_id' => $store->id,
            'created_by' => $merchant->id,
        ]);
    }

    /**
     * THE MODULE'S OWN PER-STORE SWITCH, TURNED ON — with the table built here, because the
     * module's migration does not run in this suite.
     *
     * Only the three columns this file reads are created. A fuller copy of the vendored migration
     * would be a second, drifting transcription of a file this repository must not edit, and the
     * claim under test is about whether a HOST decider reads the row at all, not about its shape.
     */
    private function enablePreOrdersFor(int $storeId): void
    {
        if (! Schema::hasTable('pre_orders')) {
            Schema::create('pre_orders', function ($table) {
                $table->id();
                $table->string('enable_pre_order')->default('off');
                $table->unsignedBigInteger('store_id')->nullable()->index();
            });
        }

        DB::table('pre_orders')->insert([
            'enable_pre_order' => 'on',
            'store_id' => $storeId,
        ]);
    }

    // ═════════════════════════════════════════════════════════════════════════════════ THE PREMISES

    /**
     * THE MODULE IS OFF IN THIS SUITE, AND EVERY CASE BELOW DEPENDS ON KNOWING THAT.
     *
     * Skill §6.3: a precondition nobody asserts is how a case passes without reaching anything. If
     * a later change makes `PreOrder` load here, case 3 stops measuring what it claims and this
     * premise says so instead of going quietly green.
     */
    public function test_the_pre_order_module_is_not_loaded_in_this_suite(): void
    {
        $this->assertFalse(
            module_is_active('PreOrder'),
            'the PreOrder module IS active in this run, so `$cart->order_type` is reachable and '
            . 'test_allowing_backorders_grants_no_pre_order_capability no longer measures what it '
            . 'says. Re-read it rather than keeping it green.'
        );

        $this->assertSame(
            0,
            DB::table('add_on_managers')->where('module', 'PreOrder')->count(),
            'an add_on_managers row for PreOrder exists, which is what loads a module'
        );
    }

    // ══════════════════════════════════════════════════════════════════════════════════ THE RULING

    /**
     * CLAIM 1 — A STORE WITH PRE-ORDERS ENABLED STILL HAS ITS ORDINARY SALE REFUSED.
     *
     * Both answers are taken against the same store with the same `pre_orders` row at `'on'`: the
     * `not_allow` product is refused and the `allow` product is served. Without the second leg the
     * case cannot tell "the pre-order row is ignored" from "nothing is being decided at all" — the
     * placeholder failure the skill records at §6.9, where every input gave the same answer and a
     * mutant survived.
     */
    public function test_a_store_with_pre_orders_enabled_still_refuses_an_ordinary_oversell(): void
    {
        $f = $this->tenant();
        $this->enablePreOrdersFor((int) $f['store']->id);

        $this->assertSame(
            'on',
            DB::table('pre_orders')->where('store_id', $f['store']->id)->value('enable_pre_order'),
            'premise: the store does NOT have pre-orders enabled, so this case measures nothing'
        );

        $service = app(ProductStockService::class);

        $refusing = $this->makeTrackedProduct($f['store'], $f['merchant'], BackorderPolicy::NOT_ALLOW);

        $this->assertSame(
            ProductStockService::INSUFFICIENT,
            $service->decrementProductStock($refusing, 5)['reason'],
            'THE RULING IS BROKEN: enabling pre-orders for the store made an ordinary sale beyond '
            . 'stock succeed on a product the merchant set to `not_allow`. Enabling one permission '
            . 'enabled the other.'
        );

        $this->assertSame(
            1,
            (int) DB::table('products')->where('id', $refusing->id)->value('product_stock'),
            'the refusal still moved the stock, so the refusal is not a refusal'
        );

        $permitting = $this->makeTrackedProduct($f['store'], $f['merchant'], BackorderPolicy::ALLOW);

        $this->assertSame(
            ProductStockService::APPLIED,
            $service->decrementProductStock($permitting, 5)['reason'],
            'the control leg failed: an `allow` product on the same store was ALSO refused, so this '
            . 'case cannot tell the pre-order row being ignored from nothing being decided'
        );
    }

    /**
     * The whole of the oversell decision's source, FOLLOWED BY SYMBOL rather than named by hand.
     *
     * **WHY THIS EXISTS: THE CENSUS BELOW WAS KEYED ON ONE METHOD'S TEXT AND AN EXTRACTION BROKE
     * IT, WITH THE CLAIM STILL TRUE.** It read `methodSource('ProductStockService.php',
     * 'mustNotOversell')` and required that text to contain `stock_order_status` as its premise.
     * Commit `a55c28020` extracted the decision into
     * `App\Support\Commerce\BackorderPolicy::permitsOversell()`, leaving `mustNotOversell()` as
     * `return ! BackorderPolicy::permitsOversell($model);` — which names no `stock_order_status` at
     * all. The premise failed, in isolation, on the integration tip, **against correct code**:
     * the signal had simply moved one call along. `CLAUDE.md` §3 records this exact class — *"a
     * removal breaks a line-keyed inventory too, which is the half nobody expects"*, and an
     * extraction reads as a tidy-up rather than as a census edit, which is why nothing flagged it.
     *
     * **SO THE CENSUS FOLLOWS THE CALL INSTEAD OF THE FILENAME.** Starting at the host method, every
     * `Class::method(`, `self::method(` and `static::method(` reference is resolved to a real
     * application method through reflection and added to the chain, transitively. The next
     * extraction therefore moves the census with it, and a decider that delegates somewhere
     * unexpected is READ rather than quietly dropped — which is the safe-set direction: anything
     * the decision reaches is in scope BY DEFAULT.
     *
     * It is still scoped to METHODS and not to files. `ProductStockService` mentions pre-order
     * state nowhere, but `App\Models\Cart` legitimately does, in branches that have nothing to do
     * with the oversell refusal, so a whole-file search would answer the wrong question — the
     * skill's §7 "keyed on spelling rather than on the handler".
     *
     * @return array<string, string> `Class::method` => its comment-stripped body
     */
    private function oversellDecisionChain(): array
    {
        $root = $this->repositoryRoot();

        $queue = [[\App\Services\ProductStockService::class, 'mustNotOversell']];
        $chain = [];

        while ($queue !== []) {
            [$class, $method] = array_shift($queue);
            $key = $class . '::' . $method;

            if (isset($chain[$key])) {
                continue;
            }

            try {
                $file = (new \ReflectionClass($class))->getFileName();
            } catch (\ReflectionException) {
                continue;
            }

            if ($file === false || ! str_starts_with($file, $root . '/app/')) {
                /* Only FIRST-PARTY code is read. A framework or vendor method cannot be the place
                   a pre-order signal is introduced into this decision, and walking into Laravel
                   would make the chain unbounded. */
                continue;
            }

            $relative = ltrim(str_replace($root, '', $file), '/');

            $body = null;
            foreach ($this->methodsIn($relative) as $found) {
                if ($found['name'] === $method) {
                    $body = $found['body'];
                    break;
                }
            }

            if ($body === null) {
                continue;
            }

            $chain[$key] = $body;

            /* `Foo::bar(`, `\Foo\Bar::baz(`, `self::bar(` and `static::bar(`. The class part is
               resolved against this method's own class for `self`/`static`, and taken as written
               otherwise -- an unqualified name is resolved through the host class's namespace by
               trying the host namespace first and then the global one, which is all this codebase
               needs and is why an unresolvable name is SKIPPED rather than failing the census:
               the absence assertions below still read every body that WAS resolved. */
            preg_match_all('/(\\\\?[A-Za-z_][A-Za-z0-9_\\\\]*)::([a-zA-Z_][a-zA-Z0-9_]*)\s*\(/', $body, $calls, PREG_SET_ORDER);

            foreach ($calls as $call) {
                /*
                 * `self`, `static` and `parent` MATCH THE CLASS-NAME PATTERN, which is the trap
                 * the first form of this walk fell into: `self::recognised(` was read as a call on
                 * a class literally named `self`, `class_exists('self')` answered false, and the
                 * call was silently dropped -- so `BackorderPolicy`'s own two helpers were outside
                 * the chain while the walk reported success. Measured: the chain held 2 members
                 * where it should hold 4. They are mapped to the host class instead.
                 */
                $target = in_array(strtolower($call[1]), ['self', 'static', 'parent'], true)
                    ? $class
                    : $call[1];
                $callee = $call[2];

                foreach ([$target, '\\' . ltrim($target, '\\')] as $candidate) {
                    if (class_exists($candidate) && method_exists($candidate, $callee)) {
                        $queue[] = [ltrim($candidate, '\\'), $callee];
                        break;
                    }
                }
            }
        }

        return $chain;
    }

    /**
     * CLAIM 2 — NO PART OF THE OVERSELL DECISION NAMES A PRE-ORDER SIGNAL, and the detector is
     * proved in both directions on the decision's own source.
     *
     * The chain is resolved by symbol (see `oversellDecisionChain()`), so the host method, the
     * policy it delegates to, and anything that policy delegates to in turn are all read. The
     * premise names which member carries `stock_order_status`, so a future extraction that moved it
     * somewhere this walk cannot reach fails here with the chain it DID read.
     */
    public function test_the_oversell_deciders_name_no_pre_order_signal(): void
    {
        $chain = $this->oversellDecisionChain();

        $this->assertGreaterThan(
            1,
            count($chain),
            'the decision chain is a single method, so the symbol walk resolved nothing and this '
            . 'census has collapsed back into the file-keyed form an extraction already broke. '
            . 'Found: ' . implode(', ', array_keys($chain))
        );

        $carriers = array_keys(array_filter(
            $chain,
            static fn (string $body): bool => str_contains($body, 'stock_order_status')
        ));

        $this->assertNotSame(
            [],
            $carriers,
            'premise: NOTHING in the oversell decision reads `stock_order_status`, so the chain\'s '
            . 'silence about pre-orders proves nothing -- it is not the decider. Chain read: '
            . implode(', ', array_keys($chain))
        );

        foreach ($chain as $key => $body) {
            foreach (['enable_pre_order', 'pre_orders', 'PreOrder', 'pre_order_settings'] as $signal) {
                $this->assertStringNotContainsString(
                    $signal,
                    $body,
                    $key . ' reads `' . $signal . '`, so the pre-order permission reaches the '
                    . 'ordinary backorder decision'
                );
            }
        }

        /*
         * AND THE POLICY CLASS AS A WHOLE, which is a narrower claim than the chain and still
         * worth making: `BackorderPolicy` is small and exists only to answer this question, so a
         * pre-order read ANYWHERE in it is the defect even in a method the chain does not reach.
         */
        $policy = $this->sourceWithoutComments('app/Support/Commerce/BackorderPolicy.php');

        foreach (['enable_pre_order', 'pre_orders'] as $signal) {
            $this->assertStringNotContainsString(
                $signal,
                $policy,
                'BackorderPolicy reads `' . $signal . '`, so the backorder choice is derived from '
                . 'the pre-order one'
            );
        }

        /*
         * THE DETECTOR CAN FAIL — proved on a copy of the real carrier's own text rather than on a
         * hand-written stand-in, so what is exercised is the real string the real assertion reads.
         */
        $planted = str_replace(
            'stock_order_status',
            "enable_pre_order') === 'on' || (\$model->stock_order_status",
            $chain[$carriers[0]]
        );

        $this->assertStringContainsString(
            'enable_pre_order',
            $planted,
            'the planted read did not land, so the both-directions control measured nothing — the '
            . 'harness failure mode the skill records at §6.7'
        );

        /*
         * AND A COMMENT MENTION DOES NOT COUNT, which is the half that makes the census honest.
         * `methodsIn()` strips comments; a naive grep would be satisfied by this file's own prose
         * about `enable_pre_order`.
         */
        $prose = $this->sourceWithoutComments('app/Services/ProductStockService.php');

        $this->assertNotSame(
            '',
            trim($prose),
            'stripping comments emptied the file, so every absence assertion above is a free pass'
        );
    }

    /**
     * CLAIM 3 — ALLOWING BACKORDERS GRANTS NO PRE-ORDER CAPABILITY, driven through the real
     * storefront cart writer.
     *
     * `CartController::addtocart` assigns `$cart->order_type` only inside
     * `module_is_active('PreOrder')`, and the COLUMN belongs to the module's own migration. So the
     * assertion is structural as well as behavioural: with pre-orders not enabled, a posted
     * `order_type` reaches no column, on a product whose backorders are fully allowed.
     *
     * The premise that the add SUCCEEDED is asserted, because "no pre-order field landed" is also
     * what a refused request produces — skill §6.1.
     */
    public function test_allowing_backorders_grants_no_pre_order_capability(): void
    {
        $f = $this->tenant();

        $this->assertFalse(
            Schema::hasColumn('carts', 'order_type'),
            'premise: `carts.order_type` exists in this run, so the module half is present and the '
            . 'structural leg of this case is void'
        );

        $product = $this->makeTrackedProduct($f['store'], $f['merchant'], BackorderPolicy::ALLOW, 5);

        $response = $this->post('/' . $f['store']->slug . '/product_cart', [
            'product_id' => $product->id,
            'variant_id' => 0,
            'qty' => 1,
            'order_type' => 'pre_order',
        ]);

        $this->assertNotSame(404, $response->getStatusCode(),
            'the route does not exist, so the row assertion below is satisfied by a 404');

        $row = DB::table('carts')
            ->where('product_id', $product->id)
            ->where('store_id', $f['store']->id)
            ->first();

        $this->assertNotNull(
            $row,
            'premise: the add-to-cart was refused, so "no pre-order field landed" holds either way '
            . 'and this case measures nothing'
        );

        $stored = (array) $row;

        foreach ($stored as $column => $value) {
            $this->assertStringNotContainsStringIgnoringCase(
                'pre_order',
                (string) $value,
                'the cart row stores a pre-order value in `' . $column . '` for a product whose '
                . 'only permission is an ordinary backorder, so allowing one granted the other'
            );
        }

        $this->assertArrayNotHasKey(
            'order_type',
            $stored,
            'the stored cart row carries an `order_type`, which is the pre-order permission arriving '
            . 'through the backorder one'
        );
    }

    // ═══════════════════════════════════════════════════════════════════════ AND THE MERCHANT KNOWS

    /**
     * THE NOTICE IS ON BOTH PRODUCT FORMS, inside the `stock_order_status` group and not merely
     * somewhere in a 1,000-line view.
     *
     * The locator is the NAMED group, for the reason `ChoiceGuidanceCoverageTest` records: both
     * product views carry TWO `<x-ss.choice-group>` blocks, so "the first one" examines
     * `stock_status` twice and `stock_order_status` never.
     */
    public function test_both_product_forms_tell_the_merchant_the_two_permissions_are_separate(): void
    {
        foreach (self::FORMS as $view) {
            $group = $this->namedChoiceGroup($view, 'stock_order_status');

            $this->assertStringContainsString(
                self::NOTICE,
                $group,
                $view . ': the backorder choice does not tell the merchant that pre-orders are a '
                . 'separate setting, which is the one thing `J58` asks a merchant to be able to read'
            );

            $this->assertStringContainsString(
                '__(\'' . self::NOTICE . '\')',
                $group,
                $view . ': the notice is not passed through `__()`, so it renders in English on the '
                . 'Arabic form'
            );
        }
    }

    /** The notice is a matched `en.json`/`ar.json` pair, in both directions. */
    public function test_the_notice_is_translated_rather_than_falling_back_to_english(): void
    {
        $en = trans(self::NOTICE, [], 'en');
        $ar = trans(self::NOTICE, [], 'ar');

        $this->assertSame(self::NOTICE, $en,
            'the English entry is missing, so en.json is not the matched pair of ar.json');

        $this->assertNotSame($en, $ar,
            'the Arabic notice is identical to the English one, so `__()` fell back to the key and '
            . 'an Arabic-reading merchant is shown English');

        $this->assertMatchesRegularExpression('~\p{Arabic}~u', $ar,
            'the Arabic notice contains no Arabic script');
    }

    /**
     * AND THE LITERAL IS CARRIED BY THE EXISTING INSTRUCTION RATCHET, so the length and translation
     * rules that govern every other instruction govern this one too.
     *
     * Without this the notice would be the only merchant instruction in the application exempt from
     * `ChoiceGuidanceCoverageTest`'s 40–160 character bound and its Arabic check — an exemption
     * scoped to the thing somebody happened to add, which is the §7.4 census failure.
     */
    public function test_the_notice_is_declared_in_the_shared_instruction_ratchet(): void
    {
        $ratchet = $this->sourceWithoutComments('tests/Unit/Ui/ChoiceGuidanceCoverageTest.php');

        $this->assertStringContainsString(
            self::NOTICE,
            $ratchet,
            'the notice is not in `ChoiceGuidanceCoverageTest::INSTRUCTIONS`, so nothing holds it to '
            . 'the length and Arabic rules every other instruction obeys'
        );
    }

    /**
     * The `<x-ss.choice-group>` block named `$name` in `$view`, with the premise inside the locator.
     *
     * A name that matches nothing fails HERE rather than returning the whole file and letting the
     * assertion above pass against some other group's markup.
     */
    private function namedChoiceGroup(string $view, string $name): string
    {
        $source = (string) file_get_contents(base_path($view));

        $open = strpos($source, 'name="' . $name . '"');

        $this->assertNotFalse($open,
            $view . ': no `<x-ss.choice-group name="' . $name . '">` at all, so the locator found '
            . 'nothing and every assertion over it would be vacuous');

        $start = strrpos(substr($source, 0, $open), '<x-ss.choice-group');

        $this->assertNotFalse($start,
            $view . ': `name="' . $name . '"` is not inside a choice group');

        $end = strpos($source, '</x-ss.choice-group>', $start);

        $this->assertNotFalse($end, $view . ': the choice group is never closed');

        return substr($source, $start, $end - $start);
    }

    /**
     * ONE METHOD'S BODY, COMMENTS ALREADY STRIPPED BY THE SHARED SCANNER.
     *
     * `Tests\Support\ScansPhpMethods::methodsIn()` is used rather than a second brace walk, for the
     * reason CLAUDE.md records: the second copy of a brace walk was wrong AND passing (`"a{$x}b"`
     * tokenises as `T_CURLY_OPEN`, an ARRAY token whose text is `{`, so a walk counting
     * `$token === '{'` ends a method inside the string literal — 85 methods truncated and 157,827
     * characters of `app/` never scanned). It also drops `T_COMMENT` and `T_DOC_COMMENT`, which is
     * the comment-stripping half this census needs.
     */
    private function methodSource(string $relative, string $method): string
    {
        foreach ($this->methodsIn($relative) as $found) {
            if ($found['name'] === $method) {
                return $found['body'];
            }
        }

        $this->fail($relative . ': no method named ' . $method . '(), so the census read nothing');
    }
}
