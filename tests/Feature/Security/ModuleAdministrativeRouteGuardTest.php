<?php

namespace Tests\Feature\Security;

use App\Support\ModuleRouteManifest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;

/**
 * P1-SEC-04 -- the guard, driven against EVERY key of App\Support\ModuleRouteManifest::ADMINISTRATIVE.
 *
 * No module is loaded here (the full table is exercised by RouteCensusGateTest, in a separate process, because loading all 70 modules in-process
 * pollutes the Composer ClassLoader for every later test). Instead each manifest key is registered as a synthetic route with the same method and
 * uri in the `web` group, whose handler just answers REACHED. That is exactly what the guard sees in production: it keys on method + uri, never
 * on the controller. The behaviour of the real modules behind it is AnonymousAdministrativeModuleRoutesTest.
 */
class ModuleAdministrativeRouteGuardTest extends SecurityTestCase
{
    use RefreshDatabase;

    /**
     * Keys whose URI another host guard resolves a ROW for (OrderDocumentAccessGuard, ModuleOrderMutationGuard targets): on a synthetic route
     * with no order behind it those guards refuse everyone, the operator included, which says nothing about THIS guard.
     *
     * @return list<string>
     */
    private static function rowGuardedUris(): array
    {
        $uris = [];

        foreach ([\App\Http\Middleware\OrderDocumentAccessGuard::class, \App\Http\Middleware\ModuleOrderMutationGuard::class, \App\Http\Middleware\ModuleResourceOwnershipGuard::class] as $guard) {
            foreach (array_keys((new \ReflectionClassConstant($guard, 'TARGETS'))->getValue()) as $target) {
                $uris[] = str_contains($target, ' ') ? explode(' ', $target, 2)[1] : $target;   // ModuleResourceOwnershipGuard keys 'METHOD uri'
            }
        }

        return $uris;
    }

    private static function isRowGuarded(string $key): bool
    {
        return in_array(explode(' ', $key, 2)[1], self::rowGuardedUris(), true);
    }

    /** A `stores` id no fixture here creates. Within `usableId()`'s 18 digits, so the guard parses it and then finds no row. */
    private static function storeNobodyOwns(): int
    {
        return 987654321;
    }

    /**
     * A `stores` SLUG no fixture here creates, and a single path segment.
     *
     * BOTH PROPERTIES ARE LOAD-BEARING, AND ONE VALUE SERVES BOTH CASES -- which is better than the
     * `$wellFormedLink` precedent below and worth saying why. A `tenant-store-slug:` rule asks two
     * questions in two places: the SHAPE of the slug, before the operator is admitted, and then its
     * OWNER. A single path segment therefore gets the operator THROUGH the shape limb (what the
     * operator case asks), while naming no row makes the owner set empty and refuses a merchant at
     * the OWNERSHIP limb (what the ownership case asks) rather than at the shape limb. Without this,
     * the operator case fails on a value that is not a slug at all, and the merchant case would pass
     * for the shape reason while claiming to measure ownership.
     */
    private static function slugNobodyOwns(): string
    {
        return 'no-store-has-this-slug-p1sec97';
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach (ModuleRouteManifest::ADMINISTRATIVE as $key => $rule) {
            [$method, $uri] = explode(' ', $key, 2);
            Route::middleware('web')->match([$method], $uri, fn () => response('REACHED'));
        }
    }

    private function path(string $uri, string $segment = '1'): string
    {
        return '/' . preg_replace(['/\{[^}?]+\?\}/', '/\{[^}]+\}/'], ['', $segment], $uri);
    }

    /**
     * @param bool $wellFormedLink a link rule decodes its segment, and since P1-SEC-68 it refuses one that is not exactly an encrypted ticket number FOR EVERYBODY,
     *                             the operator included (the handlers `decrypt()` it with unserialize and APP_KEY is public). Only the OPERATOR case needs a
     *                             well-formed one -- it asks whether the operator is let THROUGH; every other case keeps `1`, which is refused cleanly by the
     *                             shape check. (A merchant given a well-formed segment would reach a query on a table this harness does not have, answer 500, and
     *                             "not REACHED" would pass for the wrong reason: the review's L-A.) The real ownership cases are HelpdeskTicketOwnershipTest's.
     */
    private function send(string $key, array $body = [], bool $wellFormedLink = false)
    {
        [$method, $uri] = explode(' ', $key, 2);

        $rule = ModuleRouteManifest::ADMINISTRATIVE[$key] ?? null;

        $segment = $wellFormedLink && $rule === 'owner:helpdesk-ticket-link'
            ? urlencode(\Illuminate\Support\Facades\Crypt::encrypt(1800000001))
            : '1';

        /*
         * A `store-row:stores:` RULE IS THE ONE WHOSE ROW THE SHARED FIXTURE ALREADY OWNS, so the
         * default segment makes the ownership case assert the opposite of what it says.
         *
         * MEASURED: `SecurityTestCase::makeTenant()` under RefreshDatabase creates the caller's
         * store as id 1 and sets `current_store` to 1, and every other `store-row:<table>:` rule
         * names a table this harness seeds no row in, so `1` is reliably "not a row of theirs"
         * there and reliably IS one here. The nine P1-SEC-95 keys therefore REACHED --
         * correctly, because a merchant may edit their own store's business card -- and
         * `test_a_signed_in_merchant_without_a_row_of_theirs_is_refused_an_ownership_route` read
         * that as the guard failing. The fixture's ids being one number is the trap the tenancy
         * skill records as §6.15; the fix is to name a store that is nobody's, not to exempt the
         * rule.
         *
         * `storeNobodyOwns()` is asserted to name no `stores` row, so this cannot quietly become a
         * real id and turn the case vacuous in the other direction.
         */
        if (is_string($rule) && str_starts_with($rule, 'store-row:stores:')) {
            $segment = (string) self::storeNobodyOwns();
        }

        // A `tenant-store-slug:<key>` rule reads its value from a REQUEST KEY and not from the uri -- there
        // is no slug in the route -- so the value goes in the body. See slugNobodyOwns() for why one value
        // is right for both the operator case and the ownership case.
        if (is_string($rule) && str_starts_with($rule, 'tenant-store-slug:')) {
            $body += [explode(':', $rule, 2)[1] => self::slugNobodyOwns()];
        }

        /*
         * A ROUTE THAT WRITES `stores.slug` CARRIES ONE, FOR THE SAME REASON THE RULE ABOVE DOES.
         *
         * `ModuleRouteManifest::STORE_SLUG_WRITERS` (P1-SEC-99, writer limb) judges the value the
         * handler will assign BEFORE the operator bypass, because the caller owns the store whose
         * slug they are writing and no ownership rule can close that. So a probe that sends no
         * `slug` is refused for everybody -- which is what six keys of this provider measured the
         * moment the limb landed, and the fix is to send a usable value, not to exempt the rule
         * (the same reasoning as the `store-row:stores:` segment above).
         *
         * `slugNobodyOwns()` is right here too: a single path segment and not reserved, so it
         * passes the write limb, while naming no row keeps every ownership question unchanged.
         */
        $slugWriterKey = ModuleRouteManifest::storeSlugWriterKey($method, $uri);

        if ($slugWriterKey !== null) {
            $body += [$slugWriterKey => self::slugNobodyOwns()];
        }

        return $this->call($method, rtrim($this->path($uri, $segment), '/') ?: '/', $body);
    }

    public static function keys(): array
    {
        $out = [];

        foreach (ModuleRouteManifest::ADMINISTRATIVE as $key => $rule) {
            $out[$key] = [$key, $rule];
        }

        return $out;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('keys')]
    public function test_an_anonymous_caller_never_reaches_an_administrative_route(string $key): void
    {
        $response = $this->send($key);

        $this->assertNotSame('REACHED', $response->getContent(), "{$key} answered an anonymous caller.");
        $this->assertTrue($response->isRedirect() || $response->status() === 403, "{$key}: expected a redirect or 403, got {$response->status()}");
        $this->assertNotSame(401, $response->status(), 'a 401 forces a logout in the Flutter app');
    }

    public static function keysWithoutARowGuard(): array
    {
        return array_filter(self::keys(), fn ($case) => ! self::isRowGuarded($case[0]));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('keysWithoutARowGuard')]
    public function test_the_platform_operator_reaches_every_administrative_route(string $key): void
    {
        $operator = $this->makePlatformAdmin();

        $this->actingAs($operator);

        $this->assertSame('REACHED', $this->send($key, [], true)->getContent(), "{$key} refused the platform operator.");
    }

    public static function plainAuthKeys(): array
    {
        $out = [];

        foreach (ModuleRouteManifest::ADMINISTRATIVE as $key => $rule) {
            if ($rule === 'auth' && ! self::isRowGuarded($key)) {
                $out[$key] = [$key];
            }
        }

        return $out;
    }

    public static function ownershipKeys(): array
    {
        $out = [];

        foreach (ModuleRouteManifest::ADMINISTRATIVE as $key => $rule) {
            if (in_array($rule, ['operator', 'owner:campaign', 'owner:campaign-route', 'owner:helpdesk-ticket', 'owner:helpdesk-ticket-link', 'owner:email-template'], true)
                || str_starts_with($rule, 'store-row:')
                // BOTH PREFIXES, SPELLED OUT. `tenant-store-slug:` does not start with `tenant-store:`
                // (the thirteenth byte is `-`, not `:`), so a provider that named only the shorter one
                // would silently leave the newer rule type out of this case -- which is how a rule gets
                // added with no merchant-refusal coverage here at all.
                || str_starts_with($rule, 'tenant-store:')
                || str_starts_with($rule, 'tenant-store-slug:')) {
                $out[$key] = [$key, $rule];
            }
        }

        return $out;
    }

    /** A signed-in merchant reaches every route whose rule is plain `auth` (the keys another row guard also answers are covered by their own tests). */
    #[\PHPUnit\Framework\Attributes\DataProvider('plainAuthKeys')]
    public function test_a_signed_in_merchant_reaches_a_plain_auth_route(string $key): void
    {
        [$merchant] = $this->makeTenant();
        $this->actingAs($merchant->fresh());

        $this->assertSame('REACHED', $this->send($key)->getContent(), "{$key}: a signed-in merchant was refused a plain `auth` route.");
    }

    /** A signed-in merchant is NOT enough for an ownership rule or an operator-only rule: with no row of theirs named, the request is refused. */
    #[\PHPUnit\Framework\Attributes\DataProvider('ownershipKeys')]
    public function test_a_signed_in_merchant_without_a_row_of_theirs_is_refused_an_ownership_route(string $key, string $rule): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->actingAs($merchant->fresh());

        // PREMISE for the `store-row:stores:` keys: the segment send() uses must name NO store, or
        // "a merchant with no row of theirs" is false and this case asserts the opposite of its name.
        $this->assertFalse(\Illuminate\Support\Facades\DB::table('stores')->where('id', self::storeNobodyOwns())->exists(),
            'The fixture now creates the store this harness uses as "nobody\'s", so every store-row:stores: case below is vacuous.');
        $this->assertNotSame(self::storeNobodyOwns(), (int) $store->id, 'Same premise, from the other side.');

        // The same premise for the `tenant-store-slug:` keys, from both sides: the slug send() uses must
        // name NO store, or the owner set is not empty and the refusal below could be somebody's ownership.
        $this->assertFalse(\Illuminate\Support\Facades\DB::table('stores')->where('slug', self::slugNobodyOwns())->exists(),
            'The fixture now creates a store with the slug this harness uses as "nobody\'s", so every '
            . 'tenant-store-slug: case below is vacuous.');
        $this->assertNotSame(self::slugNobodyOwns(), (string) $store->slug, 'Same premise, from the other side.');

        $this->assertNotSame('REACHED', $this->send($key)->getContent(), "{$key} ({$rule}): a merchant reached it with no row of theirs.");
    }

    public function test_a_customer_session_is_not_a_merchant_session(): void
    {
        [, $store] = $this->makeTenant();
        $customer = \App\Models\Customer::forceCreate([
            'first_name' => 'Guard', 'last_name' => 'Shopper', 'email' => 'guard-' . uniqid() . '@example.test', 'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('not-a-real-password'), 'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);

        foreach (array_slice(array_keys(ModuleRouteManifest::ADMINISTRATIVE), 0, 25) as $key) {
            $this->actingAs($customer, 'customers');

            $this->assertNotSame('REACHED', $this->send($key)->getContent(), "{$key} answered a shopper's session.");
        }
    }

    public function test_a_rule_the_guard_does_not_know_fails_closed_for_everyone_but_the_operator(): void
    {
        // inject an unknown rule for a synthetic route into the manifest's lookup table, then restore it
        $table = new \ReflectionProperty(ModuleRouteManifest::class, 'byUri');
        $table->setAccessible(true);
        ModuleRouteManifest::administrativeRule('POST', 'x');          // builds the table
        $saved = $table->getValue();

        try {
            $table->setValue(null, $saved + ['p1-sec-04-unknown-rule' => ['POST' => 'no-such-rule']]);
            Route::middleware('web')->post('p1-sec-04-unknown-rule', fn () => response('REACHED'));

            $this->actingAs($this->makeTenant()[0]->fresh());
            $this->assertNotSame('REACHED', $this->call('POST', '/p1-sec-04-unknown-rule')->getContent(), 'A signed-in merchant passed a rule the guard does not know.');

            $this->actingAs($this->makePlatformAdmin());
            $this->assertSame('REACHED', $this->call('POST', '/p1-sec-04-unknown-rule')->getContent(), 'Premise: the operator is the one principal that passes (and the route works).');
        } finally {
            $table->setValue(null, $saved);
        }
    }

    public static function settingsKeys(): array
    {
        $out = [];

        foreach (ModuleRouteManifest::ADMINISTRATIVE as $key => $rule) {
            if (in_array($rule, ['settings:store', 'settings:global'], true)) {
                $out[$key] = [$key, $rule];
            }
        }

        return $out;
    }

    /** The matrix for EVERY settings-writer key (P1-SEC-31): no-permission staff, a Store Setting holder, a Settings holder, the owner. */
    #[\PHPUnit\Framework\Attributes\DataProvider('settingsKeys')]
    public function test_each_settings_writer_route_asks_the_permission_of_its_screen(string $key, string $rule): void
    {
        [$owner] = $this->makeTenant();
        $ordinary = ['some_ordinary_module_option' => 'on'];

        $nobody = $this->makeStaff($owner);
        $storeHolder = $this->makeStaff($owner);
        $this->grantPermission($storeHolder, 'Manage Store Setting');
        $settingsHolder = $this->makeStaff($owner);
        $this->grantPermission($settingsHolder, 'Manage Setting');

        $reaches = fn ($who, array $body = []) => $this->actingAs($who->fresh())->call(...[explode(' ', $key, 2)[0], rtrim($this->path(explode(' ', $key, 2)[1]), '/') ?: '/', $body])->getContent() === 'REACHED';

        $this->assertFalse($reaches($nobody, $ordinary), "{$key}: staff with no settings permission reached the writer.");
        $this->assertTrue($reaches($settingsHolder, $ordinary), "{$key}: a Manage Setting holder was refused.");
        $this->assertTrue($reaches($owner, $ordinary), "{$key}: the tenant owner was refused.");
        $this->assertSame($rule === 'settings:store', $reaches($storeHolder, $ordinary), "{$key} ({$rule}): a Store Setting holder " . ($rule === 'settings:store' ? 'was refused an ordinary post' : 'reached a Manage Setting writer') . '.');

        if ($rule === 'settings:store') {
            $this->assertFalse($reaches($storeHolder, ['MAIL_HOST' => 'attacker.example.test']), "{$key}: a Store Setting holder reached the writer with a restricted name.");
            $this->assertTrue($reaches($settingsHolder, ['MAIL_HOST' => 'smtp.example.test']), "{$key}: a Manage Setting holder was refused a restricted name.");
        }
    }
}
