<?php

namespace Tests\Feature\Tenancy;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use ReflectionNamedType;
use Tests\TestCase;

/**
 * `P05-19` / `GAP-167` — THE TENANT READS NO CENSUS OVER SOURCE CAN SEE: IMPLICIT ROUTE BINDING.
 * =================================================================================================
 *
 * **WHY THIS POPULATION WAS INVISIBLE.** Every tenancy census in this repository reads statements
 * out of handler bodies — `RawQueryTenancyInventoryTest` on `DB::`, `AnalyticsEloquentTenancyCensusTest`
 * on a text window around a `Model::call(` site, `ChannelOutboundSyncTest` on `$this->db->`. An
 * implicitly bound route parameter writes NO statement at all: the query is
 * `Model::findOrFail($id)` inside the framework's `ImplicitRouteBinding`, so a handler that reads
 * `public function destroy(Coupon $coupon)` has already loaded a row by primary key before its first
 * line runs. CLAUDE.md names this in passing — *"a raw write leaves Eloquent reads, **route-model
 * binding included**, serving the pre-write row"* — and nothing had ever asked the tenant question
 * about it.
 *
 * It matters here for the reason `P05-19`'s own requirement gives: `config/tenancy.php`'s
 * `scoped_models` holds ELEVEN models, and `Product`, `Category`, `Order` and `Store` are not among
 * them, so **no global scope adds `store_id` for any principal, operator included**. CLAUDE.md
 * records two defects of exactly this shape already — a bare `find($id)` that deleted any store's
 * review (`GAP-242`) and one that priced a quote from any customer's address (`GAP-243`).
 *
 * ── THE SAFE SET IS ENUMERATED, ON BOTH AXES ─────────────────────────────────────────────────────
 *
 * CLAUDE.md §3: a census that hunts for something dangerous is always short by the spelling nobody
 * thought of, and a safe set keyed on one spelling of the thing is *"a dangerous-spellings list
 * wearing a safe-set costume"*. Both halves bit the first two drafts of this census and both are
 * recorded here, because the corrections ARE the instrument:
 *
 *   **AXIS 1, WHAT COUNTS AS SAFE.** The first draft recognised a guard by looking for `store_id`,
 *   `authorize`, `creatorId` or `Policy` in the handler body, and reported `CouponController::destroy`
 *   as unguarded. That handler is fully guarded — by `couponIsOutsideCurrentStore()`, a helper whose
 *   name contains none of those words. So the safe set is *"the handler REACHES a tenant decision"*,
 *   and reachability follows `$this->` calls to a declared depth.
 *
 *   **AXIS 2, HOW THE THING IS RECOGNISED.** The second draft resolved helpers correctly and then
 *   asked `Schema::hasColumn()` on a connection with no tables, so every table answered "no
 *   `store_id`" and all 49 bindings landed in *"not tenant data"* — a census that classified its
 *   whole population into one bucket and reported zero findings. It was caught by the cheap sanity
 *   check CLAUDE.md names rather than by anything in the census. That is why this lives in a Feature
 *   test with `RefreshDatabase`: the schema has to exist for the question to mean anything, and
 *   {@see test_premise_the_schema_really_is_migrated_so_the_census_is_not_vacuous()} asserts it.
 *
 * ── WHAT A VERDICT DOES AND DOES NOT SAY ────────────────────────────────────────────────────────
 *
 * `guarded` means a tenant decision is REACHABLE from the handler, not that the predicate is the
 * right one — the same limit `P05-19`'s row states for the producer census, repeated rather than
 * dropped. Every disposition below is a lower bound on correctness and an exact statement about
 * coverage.
 */
class ImplicitRouteBindingTenancyCensusTest extends TestCase
{
    use RefreshDatabase;

    /** How many `$this->` hops the safe set may cross. 2 covers a handler calling a guard helper. */
    private const DEPTH = 2;

    /**
     * EVERY IMPLICITLY BOUND ROUTE, BY DISPOSITION — ASSERTED AS AN EXACT SET IN BOTH DIRECTIONS.
     *
     * Keys are `METHOD uri -> Class::method`, so an inserted line cannot move one (CLAUDE.md's
     * rule: cite a symbol, never a line). A new binding with no entry fails, and an entry whose
     * route is gone fails too.
     *
     * @var array<string, string>
     */
    private const DISPOSITIONS = [
        // ── NOT TENANT DATA: the bound table carries no `store_id` at all, so there is no tenant
        // predicate to write. These are platform reference data and a merchant reaching one is an
        // AUTHORIZATION question, not an isolation one — out of this census's scope and recorded
        // as such rather than silently filed as safe.
        // `users` carries no `store_id` either; a user's tenant is `created_by`, and
        // `UserPolicy::sameTenant()` is what decides it (CLAUDE.md §1: created_by = 1 is NOT a
        // tenant, and reading it as one was an account takeover). That policy is out of this
        // census's reach and is held by its own tests.
        'DELETE users/{user} -> UserController::destroy' => 'not_tenant_data',
        'GET countries/{country}/edit -> CountryController::edit' => 'not_tenant_data',
        'PUT countries/{country} -> CountryController::update' => 'not_tenant_data',
        'PATCH countries/{country} -> CountryController::update' => 'not_tenant_data',
        'DELETE countries/{country} -> CountryController::destroy' => 'not_tenant_data',
        'GET state/{state}/edit -> StateController::edit' => 'not_tenant_data',
        'PUT state/{state} -> StateController::update' => 'not_tenant_data',
        'PATCH state/{state} -> StateController::update' => 'not_tenant_data',
        'DELETE state/{state} -> StateController::destroy' => 'not_tenant_data',
        'GET city/{city}/edit -> CityController::edit' => 'not_tenant_data',
        'PUT city/{city} -> CityController::update' => 'not_tenant_data',
        'PATCH city/{city} -> CityController::update' => 'not_tenant_data',
        'DELETE city/{city} -> CityController::destroy' => 'not_tenant_data',
        'GET plan/{plan} -> PlanController::show' => 'not_tenant_data',
        'GET plan/{plan}/edit -> PlanController::edit' => 'not_tenant_data',
        'PUT plan/{plan} -> PlanController::update' => 'not_tenant_data',
        'PATCH plan/{plan} -> PlanController::update' => 'not_tenant_data',
        // `stores` HAS NO `store_id` COLUMN BECAUSE IT IS THE TENANT: a store's identity IS its
        // id, so there is no predicate to write. The route is also operator-only
        // (`PlatformOperatorOnly`), which would have excused it anyway -- recorded here because
        // "not tenant data" is a true but easily misread reason for this one row.
        'GET platform/stores/{store} -> StoreThreeSixtyController::show' => 'not_tenant_data',
    ];

    /**
     * THE THIRD CATEGORY, WHICH NEITHER OF THIS CENSUS'S FIRST TWO DRAFTS HAD — AND IT IS WHAT THE
     * CENSUS ACTUALLY FOUND.
     *
     * A binding onto tenant data whose handler reaches no tenant decision because **it refuses
     * unconditionally and acts on the bound row not at all**. `BankTransferController::destroy()`
     * is a four-line hard refusal: *"Deleting a payment record is not permitted."* It deletes
     * nothing and reads nothing off `$order`. So there is no cross-tenant write, and adding a
     * tenant predicate would be noise over a handler that already does nothing.
     *
     * **THE RESIDUAL IS NAMED RATHER THAN HIDDEN, because by this codebase's own standard it is a
     * finding.** The binding still runs `findOrFail()` on a caller-supplied id before the handler,
     * so a missing `plan_orders` id answers 404 while an existing one — any store's — answers the
     * refusal flash. That is an EXISTENCE ORACLE over every store's payment-record ids. This
     * feature's own `MerchantChannelController::resolveSentenceFor()` gives a foreign product and a
     * missing one the same sentence for exactly this reason. It is left as a stated residual and not
     * repaired here: `plan_orders` ids are `time()`-derived rather than sequential, the oracle
     * yields existence and nothing else, and the route is one a merchant reaches only from their own
     * plan screen — so the fix belongs with whoever owns the SaaS plan surface (`P06`), not in a
     * tenancy census.
     *
     * {@see test_premise_the_unconditional_refusal_really_is_unconditional()} holds it: the day that
     * handler starts acting on the row, this disposition stops being true and says so.
     *
     * @var array<string, string>
     */
    private const REFUSES_UNCONDITIONALLY = [
        'DELETE bank_transfer/{order} -> BankTransferController::destroy' => 'deletes nothing and reads nothing off the bound row',
    ];

    /**
     * Every implicitly bound route parameter whose type is an Eloquent model.
     *
     * @return array<string, array<string, mixed>>
     */
    private function bindings(): array
    {
        $scoped = array_map(
            static fn (string $class): string => class_basename($class),
            (array) config('tenancy.scoped_models', [])
        );

        $found = [];

        foreach (app('router')->getRoutes() as $route) {
            $uses = $route->getAction('uses');

            if (! is_string($uses) || ! str_contains($uses, '@')) {
                continue;
            }

            [$class, $method] = explode('@', $uses, 2);

            if (! class_exists($class)) {
                continue;
            }

            try {
                $reflection = new ReflectionMethod($class, $method);
            } catch (\Throwable) {
                continue;
            }

            foreach ($reflection->getParameters() as $parameter) {
                $type = $parameter->getType();

                if (! $type instanceof ReflectionNamedType || $type->isBuiltin()) {
                    continue;
                }

                $model = $type->getName();

                if (! is_subclass_of($model, Model::class)) {
                    continue;
                }

                /*
                 * THE PARAMETER NAME MUST BE A ROUTE PLACEHOLDER. A typed model parameter that is
                 * not one is resolved from the CONTAINER (a DataTable, an injected service) and is
                 * not a read of a caller-supplied id at all. Including those would inflate the
                 * population with sites that load nothing.
                 */
                if (! in_array($parameter->getName(), $route->parameterNames(), true)) {
                    continue;
                }

                if (in_array(class_basename($model), $scoped, true)) {
                    // One of the ELEVEN that really filter: the global scope supplies the predicate.
                    continue;
                }

                foreach (array_diff($route->methods(), ['HEAD']) as $verb) {
                    $found[$verb . ' ' . $route->uri() . ' -> ' . class_basename($class) . '::' . $method] = [
                        'class' => $class,
                        'method' => $method,
                        'model' => $model,
                        'table' => (new $model())->getTable(),
                        'middleware' => implode(',', $route->gatherMiddleware()),
                    ];
                }
            }
        }

        return $found;
    }

    /** The body of a method with its comments removed, or '' when it has none to read. */
    private function bodyOf(string $class, string $method): string
    {
        try {
            $reflection = new ReflectionMethod($class, $method);
        } catch (\Throwable) {
            return '';
        }

        $file = $reflection->getFileName();

        if ($file === false || $reflection->getStartLine() === false) {
            return '';
        }

        $lines = file($file);

        if ($lines === false) {
            return '';
        }

        /*
         * COMMENTS STRIPPED, because this census is otherwise satisfiable by PROSE about the thing
         * it measures -- CLAUDE.md records eight instances in three syntaxes, and a docblock reading
         * "no store_id predicate here" would credit the handler it was warning about.
         */
        return (string) preg_replace(
            ['#/\*.*?\*/#s', '#//[^\n]*#'],
            '',
            implode('', array_slice(
                $lines,
                $reflection->getStartLine() - 1,
                $reflection->getEndLine() - $reflection->getStartLine() + 1
            ))
        );
    }

    /**
     * Does a tenant decision exist anywhere the handler can reach within {@see DEPTH} hops?
     *
     * @param  array<string, bool>  $seen
     */
    private function tenantDecisionReachableFrom(string $class, string $method, int $depth, array &$seen): ?string
    {
        if ($depth < 0) {
            return null;
        }

        $key = class_basename($class) . '::' . $method;

        if (isset($seen[$key])) {
            return null;
        }

        $seen[$key] = true;
        $body = $this->bodyOf($class, $method);

        if ($body === '') {
            return null;
        }

        if (preg_match('/(?<![A-Za-z0-9_])store_id\b/', $body) === 1) {
            return $key . ' names store_id';
        }

        if (preg_match(
            '/\$this->authorize\(|Gate::(allows|denies|authorize)|creatorId\(\)|(?<![A-Za-z0-9_])created_by\b'
            . '|getCurrentStore\(|current_store|Policy::|->sameTenant\(/',
            $body
        ) === 1) {
            return $key . ' names an ownership expression';
        }

        if (preg_match_all('/\$this->([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $body, $matches) === false) {
            return null;
        }

        foreach (array_unique($matches[1]) as $callee) {
            if (! method_exists($class, $callee)) {
                continue;
            }

            $why = $this->tenantDecisionReachableFrom($class, $callee, $depth - 1, $seen);

            if ($why !== null) {
                return $key . ' -> ' . $why;
            }
        }

        return null;
    }

    /**
     * THE PREMISE, AND IT IS THE ONE THE SECOND DRAFT FAILED SILENTLY.
     *
     * `Schema::hasColumn()` against a connection with no tables answers false for everything, which
     * made every binding read as "not tenant data" and the census report zero findings while
     * measuring nothing at all. Asserted rather than assumed.
     */
    public function test_premise_the_schema_really_is_migrated_so_the_census_is_not_vacuous(): void
    {
        $this->assertTrue(Schema::hasTable('coupons'), 'the schema is not migrated: every disposition below is meaningless');
        $this->assertTrue(Schema::hasColumn('coupons', 'store_id'), 'coupons.store_id is the control for a tenant-data table');
        $this->assertFalse(Schema::hasColumn('countries', 'store_id'), 'countries is the control for a table that is NOT tenant data');
    }

    /** THE POPULATION EXISTS AND IS NOT TRIVIALLY EMPTY. */
    public function test_premise_the_population_is_the_size_this_census_was_written_against(): void
    {
        $bindings = $this->bindings();

        $this->assertGreaterThanOrEqual(40, count($bindings),
            'the implicit-binding population has collapsed, so this census measures almost nothing');

        $this->assertArrayHasKey('DELETE coupon/{coupon} -> CouponController::destroy', $bindings,
            'the known-guarded control binding is missing: the enumeration is looking in the wrong place');
    }

    /**
     * NO IMPLICITLY BOUND ROUTE ONTO A TENANT-DATA TABLE IS WITHOUT A REACHABLE TENANT DECISION.
     *
     * The result at this head, stated so a change to it is visible rather than silent: **62
     * bindings — `Route::resource` registers PUT and PATCH separately and both are counted —
     * of which **18 are onto tables with no `store_id` at all** and 44 onto tenant data: **43
     * reach a tenant decision, 1 is excused for acting on the bound row not at all, and there are
     * 0 findings.** The 18 are listed in {@see DISPOSITIONS} as
     * `not_tenant_data` because a merchant reaching a `Country` or a `Plan` is an AUTHORIZATION
     * question and not this census's.
     */
    public function test_every_implicit_binding_onto_tenant_data_reaches_a_tenant_decision(): void
    {
        $notTenantData = [];
        $guarded = [];
        $refuses = [];
        $findings = [];

        foreach ($this->bindings() as $key => $binding) {
            if (! Schema::hasColumn($binding['table'], 'store_id')) {
                $notTenantData[$key] = 'not_tenant_data';

                continue;
            }

            if (str_contains($binding['middleware'], 'PlatformOperatorOnly')) {
                $guarded[$key] = 'operator-only route';

                continue;
            }

            $seen = [];
            $why = $this->tenantDecisionReachableFrom($binding['class'], $binding['method'], self::DEPTH, $seen);

            if ($why !== null) {
                $guarded[$key] = $why;

                continue;
            }

            if (array_key_exists($key, self::REFUSES_UNCONDITIONALLY)) {
                $refuses[$key] = self::REFUSES_UNCONDITIONALLY[$key];

                continue;
            }

            $findings[$key] = $binding['model'] . ' is in no scoped_models entry and ' . $key
                . ' reaches no tenant decision within ' . self::DEPTH . ' hops';
        }

        $this->assertSame([], $findings,
            "an implicitly bound route loads a tenant-data row by primary key with no tenant "
            . "decision reachable from the handler. The row is already loaded before the handler's "
            . "first line, and Product, Category, Order and Store are in no scoped_models entry, so "
            . "nothing adds store_id for any principal:\n" . var_export($findings, true));

        // BOTH DIRECTIONS on the not-tenant-data set: a new binding onto a table with no store_id
        // must be declared, and a declared one whose route is gone must be removed.
        $this->assertSame(
            self::DISPOSITIONS,
            $notTenantData,
            'the set of bindings onto tables with no store_id has changed. If a table has GAINED '
            . 'store_id its binding is now tenant data and needs a tenant decision; if a route is '
            . 'gone, delete its entry.'
        );

        $this->assertSame(self::REFUSES_UNCONDITIONALLY, $refuses,
            'the set of bindings excused for refusing unconditionally has changed. An entry here is '
            . 'a handler that acts on the bound row NOT AT ALL; if one has started acting on it, it '
            . 'needs a tenant decision like every other binding onto tenant data.');

        $this->assertCount(43, $guarded,
            'the guarded count moved. That is not a failure by itself -- it is a prompt to say which '
            . 'binding appeared or went, in this test\'s docblock, so the figure stays measured.');
    }

    /**
     * THE UNCONDITIONAL REFUSAL REALLY IS UNCONDITIONAL — the premise the third category rests on.
     *
     * `BankTransferController::destroy()` is excused from needing a tenant decision because it
     * deletes nothing and reads nothing off the bound row. If that ever stops being true the
     * exemption becomes a cross-tenant delete, so it is asserted rather than trusted: the handler
     * must have no write of any kind in it, and must not read the bound parameter at all.
     */
    public function test_premise_the_unconditional_refusal_really_is_unconditional(): void
    {
        $body = $this->bodyOf(\App\Http\Controllers\BankTransferController::class, 'destroy');

        $this->assertNotSame('', $body, 'the excused handler is not where this census thinks it is');

        $this->assertDoesNotMatchRegularExpression(
            '/->(delete|forceDelete|destroy|save|update|increment|decrement)\s*\(/',
            $body,
            'the handler excused for "deletes nothing" now writes. Its binding loads ANY store\'s '
            . 'plan_orders row by primary key with no tenant predicate, so that write is cross-tenant.'
        );

        $this->assertStringNotContainsString('$order->', $body,
            'the handler excused for "reads nothing off the bound row" now reads it, so a foreign '
            . 'row\'s contents can reach the response');

        $this->assertStringContainsString('not permitted', $body,
            'the refusal sentence is gone: this is no longer the handler the disposition describes');
    }

    /**
     * THE INSTRUMENT CAN FAIL, proved on a real handler rather than a fixture.
     *
     * `CouponController::destroy` is guarded only through a helper, so it is the case that broke the
     * first draft: at depth 0 the recogniser cannot see the helper and must report it unguarded, and
     * at the census's own depth it must find it. A recogniser that answered "guarded" at depth 0
     * would be matching something other than the guard.
     */
    public function test_premise_the_recogniser_needs_the_helper_hop_it_declares(): void
    {
        $shallow = [];
        $this->assertNull(
            $this->tenantDecisionReachableFrom(\App\Http\Controllers\CouponController::class, 'destroy', 0, $shallow),
            'the recogniser claims to see a tenant decision in destroy() itself; its guard is in '
            . 'couponIsOutsideCurrentStore(), so something else is being matched'
        );

        $deep = [];
        $why = $this->tenantDecisionReachableFrom(\App\Http\Controllers\CouponController::class, 'destroy', self::DEPTH, $deep);

        $this->assertNotNull($why, 'the recogniser cannot find a guard that is really there');
        $this->assertStringContainsString('CouponController::destroy ->', (string) $why,
            'the verdict must name the HOP, so a reader can check the claim rather than trust it');
    }
}
