<?php

namespace Tests\Unit\Routing;

use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * EVERY ROUTE'S CONTROLLER METHOD EXISTS. NOTHING CHECKED THIS, AND ONE ROUTE'S DID NOT.
 *
 * Found 2026-11-26 by the `P01-G2` customer-journey exercise, not by any test:
 * `routes/customer.php:193` declared
 *
 *     Route::post('{storeSlug?}/place-order', [OrderController::class, 'place_order'])->name('place.order')
 *
 * and `App\Http\Controllers\OrderController` has no `place_order` method — the only one under
 * `app/Http/Controllers` is `Api\ApiController::place_order`. Any POST reaching that URL was a 500
 * rather than a checkout.
 *
 * WHY NOTHING CAUGHT IT, which is the part worth keeping:
 *
 *   - **`route:cache` does not catch this.** Laravel resolves the controller METHOD lazily, at
 *     dispatch. Only a missing CLASS fails at cache time, so a deploy that caches routes
 *     successfully proves nothing about the methods.
 *   - It was orphaned rather than broken-in-use — the shipped storefront checkout posts to
 *     `payment.process` — so no page was visibly broken and no user ever reported it.
 *   - Nothing referenced the route name either: `grep -rn "place\.order"` over `app/`,
 *     `resources/`, `routes/`, `packages/workdo/` and `themes/` returned the declaration and
 *     nothing else, and the Flutter endpoint manifest has zero `place-order` entries.
 *
 * AND THAT LAST BULLET NAMES FIVE DIRECTORIES AND NOT `tests/`, WHICH IS THE ONE MISTAKE THE
 * WITHDRAWAL MADE. The product-code census was right -- no Blade, controller, module, theme,
 * listener or seeder referenced any withdrawn name, so no capability was lost -- but THREE
 * PRE-EXISTING TEST FILES asserted several of these names still existed, and five Feature
 * assertions failed against an empty declared-failure set as a result:
 * `CatalogueEndpointIntegrityTest`'s own both-ways dead-action list (65 entries, 64 of them
 * resolved by this triage), `UnauthenticatedRouteBoundaryTest`'s public-route allowlist and its
 * positive storefront list, and `CustomerAccountBoundaryTest`'s data provider. Each was corrected
 * the way its own failure message asked and none was declared in
 * `.github/known-test-outcomes.json`. The generalisable lesson is in the last bullet's own shape:
 * a both-ways baseline in THIS file does not make the older copies of the same baseline update
 * themselves, and "nothing references this" has to include the suite that asserts it.
 *
 * So the defect was invisible from every direction at once, which is exactly the shape that
 * deserves a ratchet rather than a one-line deletion.
 *
 * WHAT THIS DELIBERATELY DOES NOT COVER
 * =====================================
 *
 * **MODULE ROUTES.** CLAUDE.md records that no WorkDo module loads in any test run unless the test
 * inserts an `add_on_managers` row, and that loading one in-process pollutes every later test by
 * adding PSR-4 prefixes to the process-global Composer ClassLoader. So the routes visible here are
 * the HOST's. `tests/Support/Security/bin/route-census.php` measures the module half out of
 * process and reports 1,464 module routes against 1,594 host ones — if this count collapses toward
 * zero, the premise test below fails rather than the census silently passing on an empty set.
 *
 * AND SINCE 2026-12-14 THAT HALF IS RATCHETED TOO, which changes what "deliberately does not cover"
 * means here: it is a division of labour, not a blind spot. That same census now computes an
 * `action_exists` field per row, in its own process, with THIS file's predicate -- including its
 * `__call` correction -- and `Tests\Feature\Security\RouteCensusGateTest` asserts the resulting set in
 * both directions across all 70 modules. 60 vendored actions that were in no ratchet at all are now
 * declared there, one of them a payment route whose missing method is the only thing standing in front
 * of an anonymous POST. The eight below are NOT copied into it: that gate reads `KNOWN_BROKEN` from this
 * class by reflection and asserts the two sets are disjoint, so the figure lives in one place and a
 * drift in either file is a red test rather than a quiet disagreement.
 *
 * Closures, invokable controllers and framework-registered actions are skipped explicitly, each
 * for a stated reason, rather than being swept up by a `try`.
 */
class EveryRouteActionExistsTest extends TestCase
{

    /**
     * THE MEASURED BACKLOG. 73 at the first run of this test; 8 now, and the remaining 8 are not
     * "the ones nobody got to" -- each is here for a stated reason that a test asserts.
     *
     * 64 WERE WITHDRAWN, in four batches, every one measured before it was touched:
     *
     *   -4   the MyFatoorah payment package. Declared by a VENDORED provider's `register()`, not
     *        by `routes/`, so they are replaced rather than removed; they answer 404, which is the
     *        package's own answer while `webhook_secret_key` is empty, as it ships. No capture is
     *        recorded and no payment record changes -- `MyFatoorahPackageRoutesWithdrawnTest`.
     *   -55  `Route::resource()` actions the controller never implemented. Laravel declares all
     *        seven whatever the class defines. Route-table diff: 1504 -> 1448, 56 rows removed,
     *        0 added, and all 55 actions verified missing by `method_exists()`, so no working
     *        route was removed. One of the 55 needed a SECOND route deleted too
     *        (`support_ticket.view`, which routed `@show` a second time).
     *   -4   dead hand-written routes -- `DeadControllerRoutesWithdrawnTest`. `order/all` was not
     *        merely dead but UNREACHABLE: `order/{order}` is declared above it.
     *   -1   `GAP-267`'s web `place.order` -- `WebPlaceOrderRouteWithdrawnTest`.
     *   -1   `AppSettingController@image_delete` -- IMPLEMENTED rather than withdrawn, the only
     *        one of the 73 that was broken IN USE. See below.
     *
     * THE 8 THAT REMAIN, AND WHY EACH IS NOT A DELETION:
     *
     *   `AppSettingController@image_delete` IS GONE FROM THIS LIST BECAUSE IT WAS FIXED, not
     *   withdrawn, and it is the only one of the 73 that went that way. It was the only entry
     *   broken IN USE rather than orphaned -- `resources/views/AppSetting/mobile_content.blade.php`
     *   calls `route('product.image.delete')` inside a RENDERED view, so withdrawing the route
     *   throws `RouteNotFoundException` at render time and 500s the whole page. The method now
     *   exists, with the unlink going through `StoredUpload::delete($path, $user->creatorId())` --
     *   the predicate `Product`, `Category` and `Utility` already delete through -- behind an
     *   `instanceof User` check, operator-first permission, a fail-closed store and a
     *   principal-derived path prefix. `AppSettingImageDeleteDoorTest` drives all five layers and
     *   each is mutation-verified. The entry could only be retired by fixing it, which is what
     *   `DeadControllerRoutesWithdrawnTest::test_the_product_image_delete_route_is_deliberately_kept`
     *   was written to require, and that case now asserts the method EXISTS.
     *
     *   `Workdo\LandingPage\...` (8) -- declared in `packages/workdo/LandingPage/src/Routes/web.php`,
     *   which is VENDORED and must not be edited (CLAUDE.md; enforced by
     *   `guard-no-workdo-changes.sh` in CI). Five are `MarketPlaceController@pricing_plan_*`; the
     *   other three are `Route::resource()` `store` actions whose controllers define
     *   `dedicated_store` / `buildtech_store` / `packagedetails_store` and are separately routed at
     *   `POST dedicated/store` etc. -- so the module itself already serves the intent, and the
     *   resource's `store` slot is upstream's leftover.
     *
     *   I FIRST WROTE THAT A HOST DECLARATION *CANNOT* WITHDRAW THEM, ARGUING FROM REGISTRATION
     *   INDEX -- `routes/web.php`'s last declaration at #1129 against `dedicated.store` at #1274 --
     *   AND THAT ARGUMENT IS WRONG. An index in `RouteCollection::$allRoutes` is the FIRST
     *   insertion for a key; re-registering the same method+URI overwrites the value in place and
     *   does not move the key, so position says nothing about who wins. An independent review
     *   caught it and named the measurement. MEASURED: a throwaway
     *   `Route::post('dedicated', fn() => ...)` appended to `routes/web.php` registers at #1130 --
     *   BEFORE the module's #1274 -- and `POST /dedicated` then resolves to that closure, with
     *   `dedicated.store` gone from the table entirely. So withdrawal IS mechanically available
     *   for this module, and the index reasoning is refuted by its own numbers.
     *
     *   THEY ARE STILL LEFT ALONE, for a reason that does not depend on that mechanism: these are
     *   vendored routes on vendored controllers whose intent the module already serves -- it
     *   separately declares `POST dedicated/store` -> `dedicated_store`, which exists. Withdrawing
     *   them from `routes/web.php` would make the host a silent override layer over a vendored
     *   module's route table, which the next upstream update desynchronises with nothing to flag
     *   it. The fix belongs upstream or in a recorded patch.
     *
     *   ONE PROJECT-LEVEL CLAIM NEEDS THE SAME CARE. CLAUDE.md's module guidance says a module's
     *   declaration wins the slot because module route files load from `app->booted()`, AFTER
     *   `routes/web.php`. That holds for the ~69 modules `loadDynamicAddons()` brings in from the
     *   `booted()` callback. `LandingPage` is NOT one of them: `PackageServiceProvider::register()`
     *   loads it in `$staticAddons`, which is why the probe above wins. So the rule is sound for
     *   the modules it was written about and must not be applied to this one.
     *
     * Note that these 8 are measured against the HOST route table, which is what this file can
     * see. The LandingPage eight are visible because that module's provider is reachable without
     * an `add_on_managers` row; the other 69 WorkDo modules are not, and their route files are not
     * covered here -- see WHAT THIS DELIBERATELY DOES NOT COVER above.
     *
     * Every one of these is an HTTP 500 for any request that reaches it, and they are PRE-EXISTING:
     * the original list was what the first run found, not breakage it allows. It is asserted in
     * BOTH directions — a new entry fails, and an entry that stops being routed to a missing method
     * fails until it is deleted from here — so the set can shrink and cannot quietly grow.
     *
     * THE PAYMENT INTEGRATION IS OUT (−4, `MyFatoorahController@index|callback|checkout|webhook`),
     * and the reason the register gave for leaving it in turned out to be the wrong reason. Those
     * four routes are NOT declared in `routes/`: they come from
     * `vendor/myfatoorah/laravel-package/src/MyFatoorahServiceProvider::register()`, whose sample
     * controller WorkDo overwrote with their own two-method version. `register()` runs before
     * `routes/web.php`, so a host declaration of the same verb and URI replaces them; they now
     * answer 404, which is the vendored integration's OWN answer while
     * `config('myfatoorah.webhook_secret_key')` is empty — as it ships. **No capture is recorded
     * and no payment record is created or changed**; whether this product should consume MyFatoorah
     * webhooks at all is an open owner decision. Full derivation, and the three live call sites that
     * rule out `dont-discover`, in `MyFatoorahPackageRoutesWithdrawnTest`.
     *
     * HOW THIS WENT UNNOTICED. `route:cache` resolves the controller METHOD lazily at dispatch, so
     * only a missing CLASS fails at cache time — a deploy can cache these routes successfully. The
     * one route found by hand (`place.order`, via the `P01-G2` journey) was additionally orphaned:
     * nothing referenced its name, so no page was visibly broken.
     *
     * @var list<string>
     */
    private const KNOWN_BROKEN = [
        'Workdo\LandingPage\Http\Controllers\BuiltTechSectionController@store',
        'Workdo\LandingPage\Http\Controllers\DedicatedSectionController@store',
        'Workdo\LandingPage\Http\Controllers\MarketPlaceController@pricing_plan_create',
        'Workdo\LandingPage\Http\Controllers\MarketPlaceController@pricing_plan_delete',
        'Workdo\LandingPage\Http\Controllers\MarketPlaceController@pricing_plan_edit',
        'Workdo\LandingPage\Http\Controllers\MarketPlaceController@pricing_plan_store',
        'Workdo\LandingPage\Http\Controllers\MarketPlaceController@pricing_plan_update',
        'Workdo\LandingPage\Http\Controllers\PackageDetailsController@store',
    ];
    /**
     * @return list<array{name: string, uri: string, action: string}>
     */
    private function controllerRoutes(): array
    {
        $out = [];

        foreach (Route::getRoutes() as $route) {
            $action = $route->getActionName();

            // A closure route has no method to look up.
            if ($action === 'Closure' || ! str_contains($action, '@')) {
                continue;
            }

            [$class, $method] = explode('@', $action, 2);

            $out[] = [
                'name' => (string) ($route->getName() ?? '(unnamed)'),
                'uri' => $route->uri(),
                'class' => $class,
                'method' => $method,
                'verbs' => implode('|', $route->methods()),
            ];
        }

        return $out;
    }

    /** Guards the assertion below against a silently empty route table. */
    #[Test]
    public function test_the_premise_the_route_table_was_actually_read(): void
    {
        $routes = $this->controllerRoutes();

        $this->assertGreaterThan(
            500,
            count($routes),
            'PREMISE: fewer than 500 controller routes were read. The host route table did not '
            . 'load, and the assertion below would pass against nothing.'
        );
    }

    /**
     * THE DEFECT ITSELF.
     */
    #[Test]
    public function test_every_controller_route_points_at_a_method_that_exists(): void
    {
        $broken = [];
        $brokenActions = [];

        foreach ($this->controllerRoutes() as $route) {
            $class = $route['class'];
            $method = $route['method'];

            // A class that does not exist is a different (louder) defect and is reported as such
            // rather than silently skipped.
            if (! class_exists($class)) {
                $broken[] = sprintf(
                    '%s %s -> %s@%s  (THE CLASS does not exist)',
                    $route['verbs'],
                    $route['uri'],
                    $class,
                    $method
                );
                $brokenActions[] = $class . '@' . $method;

                continue;
            }

            /*
             * `__call` MAKES A METHOD REACHABLE WITHOUT BEING DECLARED -- BUT ONLY IF THE CLASS
             * MEANS IT, AND THE FIRST VERSION OF THIS TEST GOT THAT EXACTLY BACKWARDS.
             *
             * It skipped any class where `method_exists($class, '__call')`, which reads as a
             * careful exemption and is in fact a blanket one: `Illuminate\Routing\Controller`
             * declares `__call()`, EVERY controller in this application inherits it, and the
             * assertion below therefore ran against nothing. Measured: 1,500 routes in the table,
             * 0 examined, test green -- including green on the very route it was written for.
             * The premise test passed throughout, because the route table really was read; it was
             * the filter underneath that emptied it.
             *
             * The irony is the point: Laravel's base `__call()` exists SPECIFICALLY to throw
             * `BadMethodCallException` on a missing controller method. Treating its presence as
             * "this class answers anything" inverts its meaning.
             *
             * So the skip now asks who DECLARES `__call`, not who has one. A class with its own
             * handler is genuinely unanswerable from here and is skipped; one that merely inherits
             * the framework's thrower is checked.
             */
            if (method_exists($class, '__call')) {
                $declaredBy = (new \ReflectionMethod($class, '__call'))->getDeclaringClass()->getName();

                if ($declaredBy !== \Illuminate\Routing\Controller::class) {
                    continue;
                }
            }

            if (! method_exists($class, $method)) {
                $broken[] = sprintf(
                    '%s %s  (name: %s)  ->  %s::%s()  DOES NOT EXIST',
                    $route['verbs'],
                    $route['uri'],
                    $route['name'],
                    $class,
                    $method
                );
                $brokenActions[] = $class . '@' . $method;
            }
        }

        $observed = array_values(array_unique($brokenActions));
        sort($observed);

        $declared = self::KNOWN_BROKEN;
        sort($declared);

        $new = array_values(array_diff($observed, $declared));
        $fixed = array_values(array_diff($declared, $observed));

        $this->assertSame([], $new, sprintf(
            "%d route action(s) point at a method that does not exist and are NOT in the declared "
            . "set, so any request reaching them is an HTTP 500:\n  %s\n\n"
            . 'Route caching does NOT catch this — Laravel resolves the method lazily at dispatch, '
            . 'so only a missing CLASS fails at cache time, and a deploy that caches routes '
            . 'successfully proves nothing about the methods. Do not add it to KNOWN_BROKEN to get '
            . 'green: that list is the measured backlog, not a place to put new breakage.',
            count($new),
            implode("\n  ", $new)
        ));

        $this->assertSame([], $fixed, sprintf(
            "%d action(s) in KNOWN_BROKEN now EXIST. Delete them from the list:\n  %s\n\n"
            . 'The set is asserted in both directions on purpose. A baseline that only ever grows '
            . 'stops being a measurement, and a fixed entry left in it hides the next regression '
            . 'at that exact route.',
            count($fixed),
            implode("\n  ", $fixed)
        ));
    }
}
