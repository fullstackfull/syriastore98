<?php

namespace Tests\Feature\Commerce;

use App\Models\User;
use App\Services\Commerce\HoldBindingPreference;
use App\Services\StockHolds;
use App\Support\Commerce\HoldBindingPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `D-05` — THE MERCHANT'S DOOR ONTO "DO RESERVATIONS STOP A SALE?"
 * =================================================================================================
 *
 * `docs/development/AUTONOMOUS-DECISIONS-2026-12-06.md` `D-05`: reservations bind, **as a per-store
 * policy**, with the default decided by holder type. The arithmetic and the agreement between the
 * page and the gate are measured in `StockHoldLedgerTest`; this file is about the DOOR — who may
 * change the setting, whose store it changes, what the screen says, and in which language.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE DEFAULT IS ASSERTED AS A PREMISE IN THIS FILE TOO
 * -------------------------------------------------------------------------------------------------
 *
 * A per-store setting whose fallback is the permissive answer would make `D-05` opt-in, which is
 * `INV-004`'s *«منع البيع فوق المتاح افتراضياً»* / *prevent selling above available by default*
 * inverted. **A STORE WITH NO `settings` ROW IS THE COMMON CASE, NOT AN EDGE ONE** — the ledger is
 * nine days old and nobody has seen this screen — so the row's absence is driven directly rather
 * than reasoned about.
 *
 * -------------------------------------------------------------------------------------------------
 * EVERY REFUSAL IS KEYED ON ITS REASON AND ON THE RAW `settings` TABLE
 * -------------------------------------------------------------------------------------------------
 *
 * Both doors answer 302 with a flash, so a status code cannot tell *"permission denied"* from
 * *"choose whether reserved units can be sold"* from *"no store is selected"*. And `Setting` is
 * outside `config/tenancy.php`'s `scoped_models`, so an Eloquent read in a test body answers
 * against whichever tenant happens to be resolved — the false reading `CLAUDE.md` records a cart
 * test getting, where a row was reported deleted while the table still held it. Every assertion
 * about what was stored goes through `DB::table('settings')`.
 */
class D05HoldBindingScreenTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** @return array{merchant:User,store:\App\Models\Store} */
    private function merchant(array $permissions = ['Manage Products', 'Edit Products']): array
    {
        $decoy = $this->makeMerchant();
        $this->makeStore($decoy);

        [$merchant, $store] = $this->makeTenant();

        foreach ($permissions as $permission) {
            $this->grantPermission(User::find($merchant->id), $permission);
        }

        $merchant = User::find($merchant->id);
        $merchant->current_store = $store->id;
        $merchant->save();

        Cache::forget('admin_details');

        return ['merchant' => User::find($merchant->id), 'store' => $store];
    }

    /** The RAW stored document, never Eloquent: see the class docblock. */
    private function stored(int $storeId): ?array
    {
        $value = DB::table('settings')
            ->where('store_id', $storeId)
            ->where('name', HoldBindingPreference::SETTING_NAME)
            ->value('value');

        if (! is_string($value)) {
            return null;
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : null;
    }

    private function body($response): string
    {
        return (string) preg_replace('/\s+/', ' ', $response->getContent());
    }

    // ───────────────────────────────────────────────────────────────────────────────── PREMISES

    /**
     * THE ROUTE EXISTS ONCE, AS A POST, AND DOES NOT COLLIDE WITH THE RELEASE ROUTE'S PARAMETER.
     *
     * `stock-hold/binding` and `stock-hold/{hold}/release` differ in segment COUNT, so neither can
     * swallow the other — but `RouteCollection` keys on method+domain+uri and a later declaration
     * of the same pair silently REPLACES the earlier one along with its middleware, so the
     * declaration is counted rather than assumed.
     */
    public function test_the_route_is_declared_once_as_a_post(): void
    {
        $seen = [];

        foreach (app('router')->getRoutes() as $route) {
            if ($route->uri() !== 'stock-hold/binding') {
                continue;
            }

            foreach ($route->methods() as $method) {
                if (in_array($method, ['HEAD', 'OPTIONS'], true)) {
                    continue;
                }

                $seen[] = $method;
            }
        }

        $this->assertSame(['POST'], $seen,
            'the reservation-binding setting is reachable by a verb other than POST, or not at all. '
            . 'A GET here would let an <img src> on any page a signed-in merchant visits change '
            . 'whether their shop sells reserved stock, with no token and no click');
    }

    /** `D-05`'s defaults are the ones the product actually runs, read from the vocabulary. */
    public function test_the_premise_that_both_placeable_holder_types_default_to_binding(): void
    {
        foreach (StockHolds::MERCHANT_HOLDER_TYPES as $type) {
            $this->assertSame(
                HoldBindingPolicy::BINDS,
                HoldBindingPolicy::defaultFor($type),
                $type . ' does not default to binding. `D-05` binds a real customer commitment, and '
                . 'both types this product can place are exactly that -- so a default of '
                . '"does not bind" would leave the ruling unimplemented for every live store'
            );
        }

        $this->assertSame(
            HoldBindingPolicy::DOES_NOT_BIND,
            HoldBindingPolicy::defaultFor(StockHolds::HOLDER_CART_LINE),
            'a basket became a binding commitment. `D-05` calls this the speculative hold, and no '
            . 'code path places one -- so this is a statement about a future feature and the one '
            . 'place the decision and the coordinator\'s blanket default differ'
        );
    }

    /**
     * A STORE WITH NO `settings` ROW RUNS THE DEFAULTS, AND THE ROW'S ABSENCE IS ASSERTED FIRST.
     *
     * If a fixture had quietly created the row, this case would pass while proving the opposite of
     * what it claims.
     */
    public function test_a_store_that_has_never_chosen_runs_the_binding_defaults(): void
    {
        ['store' => $store] = $this->merchant();

        $this->assertNull($this->stored((int) $store->id), 'PREMISE: a row already exists');

        $this->assertSame(
            [
                StockHolds::HOLDER_MERCHANT_COMMITMENT => HoldBindingPolicy::BINDS,
                StockHolds::HOLDER_ORDER_FULFILMENT => HoldBindingPolicy::BINDS,
                StockHolds::HOLDER_CART_LINE => HoldBindingPolicy::DOES_NOT_BIND,
                StockHolds::HOLDER_UNPAID_ORDER => HoldBindingPolicy::BINDS,
            ],
            HoldBindingPreference::forStore($store->id)
        );

        $this->assertSame(
            [StockHolds::HOLDER_MERCHANT_COMMITMENT, StockHolds::HOLDER_ORDER_FULFILMENT, StockHolds::HOLDER_UNPAID_ORDER],
            HoldBindingPreference::bindingTypesFor($store->id)
        );
    }

    // ──────────────────────────────────────────────────────────────────────────────────── THE DOOR

    public function test_a_permitted_merchant_saves_the_choice_and_only_in_their_own_store(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();

        $stranger = $this->makeMerchant();
        $strangerStore = $this->makeStore($stranger);

        $this->actingAs($merchant)->post(route('stock-hold.binding'), [
            'binding' => [
                StockHolds::HOLDER_MERCHANT_COMMITMENT => HoldBindingPolicy::DOES_NOT_BIND,
            ],
        ]);

        $this->assertSame(
            __('Your reservation setting has been saved.'),
            session('success')
        );

        $this->assertSame(
            [StockHolds::HOLDER_MERCHANT_COMMITMENT => HoldBindingPolicy::DOES_NOT_BIND],
            $this->stored((int) $store->id)
        );
        $this->assertNull(
            $this->stored((int) $strangerStore->id),
            "another store's setting was written. `Setting` is outside `scoped_models`, so the "
            . 'explicit store_id in HoldBindingPreference is the whole of the isolation'
        );

        /* THE UNTOUCHED TYPES KEEP THEIR DEFAULTS rather than becoming "does not bind" because the
           form did not mention them -- a partial post must not be read as a decision about
           everything. */
        $live = HoldBindingPreference::forStore($store->id);
        $this->assertSame(HoldBindingPolicy::DOES_NOT_BIND, $live[StockHolds::HOLDER_MERCHANT_COMMITMENT]);
        $this->assertSame(HoldBindingPolicy::BINDS, $live[StockHolds::HOLDER_ORDER_FULFILMENT]);
    }

    public function test_a_merchant_with_the_read_permission_alone_cannot_change_it(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant(['Manage Products']);

        $this->actingAs($merchant)->post(route('stock-hold.binding'), [
            'binding' => [StockHolds::HOLDER_MERCHANT_COMMITMENT => HoldBindingPolicy::DOES_NOT_BIND],
        ]);

        $this->assertSame(__('Permission denied.'), session('error'));
        $this->assertNull(
            $this->stored((int) $store->id),
            'THE ASSERTION THAT MATTERS: the refusal wrote nothing. A 302 is also what a successful '
            . 'save returns'
        );
    }

    /**
     * A CHOICE OUTSIDE THE VOCABULARY IS ANSWERED, NOT DROPPED.
     *
     * A screen that silently ignores a field is a screen a merchant believes they have configured —
     * and here what they would believe is that reserved units cannot be sold.
     */
    public function test_a_choice_outside_the_vocabulary_is_refused_and_writes_nothing(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();

        foreach ([
            ['binding' => [StockHolds::HOLDER_MERCHANT_COMMITMENT => 'maybe']],
            ['binding' => ['because_i_said_so' => HoldBindingPolicy::BINDS]],
            ['binding' => []],
            ['binding' => 'binds'],
            ['binding' => [StockHolds::HOLDER_MERCHANT_COMMITMENT => ['binds']]],
            [],
        ] as $hostile) {
            $this->actingAs($merchant)->post(route('stock-hold.binding'), $hostile);

            $this->assertSame(
                __('Choose whether reserved units can be sold.'),
                session('error'),
                'a hostile shape was accepted or crashed: ' . json_encode($hostile)
            );
            $this->assertNull($this->stored((int) $store->id), 'a refused post wrote a row');
        }
    }

    /**
     * A VALID CHOICE FOR ONE TYPE AND AN INVALID ONE FOR ANOTHER WRITES NEITHER.
     *
     * All-or-nothing on purpose: a partially applied post leaves the merchant looking at a screen
     * where one row took and one did not, with one flash that says neither.
     */
    public function test_a_mixed_post_is_refused_whole(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();

        $this->actingAs($merchant)->post(route('stock-hold.binding'), [
            'binding' => [
                StockHolds::HOLDER_MERCHANT_COMMITMENT => HoldBindingPolicy::DOES_NOT_BIND,
                StockHolds::HOLDER_ORDER_FULFILMENT => 'whatever',
            ],
        ]);

        $this->assertSame(__('Choose whether reserved units can be sold.'), session('error'));
        $this->assertNull($this->stored((int) $store->id));
    }

    // ───────────────────────────────────────────────────────────────────────────────── THE SCREEN

    public function test_the_screen_offers_the_setting_and_names_the_default(): void
    {
        ['merchant' => $merchant] = $this->merchant();

        $response = $this->actingAs($merchant)->get(route('stock-hold.index'));
        $response->assertOk();

        $body = $this->body($response);

        $this->assertStringContainsString(__('Do reservations stop a sale?'), $body);
        $this->assertStringContainsString('name="binding[' . StockHolds::HOLDER_MERCHANT_COMMITMENT . ']"', $body);
        $this->assertStringContainsString(__('Save reservation setting'), $body);
        $this->assertStringContainsString(
            __('Default: :choice', ['choice' => __(HoldBindingPolicy::phrase(HoldBindingPolicy::BINDS))]),
            $body,
            'the screen does not say which answer is the default, so a merchant cannot tell their '
            . 'own decision from the policy they inherited'
        );
    }

    /**
     * THE CARD'S NOTE FOLLOWS THE SETTING, IN BOTH DIRECTIONS.
     *
     * It read *"It does not change what a shopper may buy"* unconditionally, which was true before
     * `D-05` and is false for a binding store. **A NOTE THAT IS WRONG ABOUT WHETHER A RESERVATION
     * STOPS A SALE IS WORSE THAN NO NOTE**, because the merchant acts on it: they reserve units
     * believing they are safe, or believing they are not.
     */
    public function test_the_reserve_card_tells_the_truth_about_this_stores_setting(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();

        $binding = $this->body($this->actingAs($merchant)->get(route('stock-hold.index')));

        $this->assertStringContainsString(
            __('Reserving units sets them aside. Shoppers cannot buy units you have reserved.'),
            $binding
        );

        /* ONE CALL WITH EVERY TYPE, and the first draft of this case got it wrong in a way worth
           recording: it looped, deleting the row and remembering ONE type each time, so only the
           LAST type ended up stored and the other three fell back to their binding defaults -- the
           note then correctly said the store's reservations DO stop a sale and the case read as a
           defect in the view. The note's condition is "does ANY holder type bind", so turning the
           feature off means turning off all of them. */
        $this->assertSame(
            '',
            HoldBindingPreference::remember(
                $store->id,
                array_fill_keys(StockHolds::HOLDER_TYPES, HoldBindingPolicy::DOES_NOT_BIND),
                1
            )
        );

        $loose = $this->body($this->actingAs($merchant)->get(route('stock-hold.index')));

        $this->assertStringContainsString(
            __('Reserving units tells you they are promised. It does not change what a shopper may buy.'),
            $loose,
            'a store that has turned every holder type off is still told its reservations stop a sale'
        );
    }

    public function test_a_read_only_merchant_is_told_the_setting_and_shown_no_form(): void
    {
        ['merchant' => $merchant] = $this->merchant(['Manage Products']);

        $body = $this->body($this->actingAs($merchant)->get(route('stock-hold.index')));

        $this->assertStringContainsString(__('You can see this setting but not change it.'), $body);
        $this->assertStringNotContainsString(
            'name="binding[' . StockHolds::HOLDER_MERCHANT_COMMITMENT . ']"',
            $body,
            'a merchant who cannot save was shown the control anyway, so the screen and the handler '
            . 'disagree and the merchant concludes the feature is broken'
        );
        $this->assertStringContainsString(
            __(HoldBindingPolicy::phrase(HoldBindingPolicy::BINDS)),
            $body,
            'and they were not told what their store actually does'
        );
    }

    // ──────────────────────────────────────────────────────────────────── ARABIC, AND RIGHT TO LEFT

    /**
     * `app()->setLocale('ar')` IS UNDONE BY THE `setlocate` MIDDLEWARE, so the cookie is the
     * instrument — measured on this surface's sibling screens.
     */
    public function test_the_setting_is_served_in_arabic(): void
    {
        ['merchant' => $merchant] = $this->merchant();

        $body = $this->body(
            $this->actingAs($merchant)
                ->withCookie('LANGUAGE', 'ar')
                ->get(route('stock-hold.index'))
        );

        foreach ([
            'Do reservations stop a sale?',
            'Save reservation setting',
            'Reserved units cannot be sold to anyone else',
            'Reserved units can still be sold',
        ] as $key) {
            $arabic = __($key, [], 'ar');

            $this->assertNotSame($key, $arabic, $key . ' has no Arabic entry');
            $this->assertStringContainsString($arabic, $body, $key . ' rendered in English');
        }
    }

    public function test_every_new_string_is_in_both_language_files(): void
    {
        $en = json_decode((string) file_get_contents(base_path('resources/lang/en.json')), true);
        $ar = json_decode((string) file_get_contents(base_path('resources/lang/ar.json')), true);

        foreach ([
            'Reserving units sets them aside. Shoppers cannot buy units you have reserved.',
            'Do reservations stop a sale?',
            'Choose whether a shopper can still buy units you have reserved. This applies to every product in your store.',
            'Reserved units cannot be sold to anyone else',
            'Reserved units can still be sold',
            'Default: :choice',
            'Save reservation setting',
            'You can see this setting but not change it.',
            'Your reservation setting has been saved.',
            'Choose whether reserved units can be sold.',
        ] as $key) {
            $this->assertArrayHasKey($key, $en, 'missing from en.json: ' . $key);
            $this->assertArrayHasKey($key, $ar, 'missing from ar.json: ' . $key);
            $this->assertNotSame(
                $en[$key],
                $ar[$key],
                'the Arabic entry is the English copied, which renders as English on an Arabic '
                . 'screen while every key-presence check reads green: ' . $key
            );
        }
    }
}
