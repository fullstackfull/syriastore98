<?php

namespace Tests\Contract;

use App\Http\Controllers\Api\CustomerSegmentTierApiController;
use App\Models\CustomerSegment;
use App\Models\CustomerSegmentMember;
use App\Models\DeliveryBoy;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `MKT-005` / `GAP-191` — THE SHAPE REPO B WILL PARSE FOR A SEGMENT'S TIER, FIELD BY FIELD.
 * =================================================================================================
 *
 * `GET api/admin/customer-segments/{id}/tier` is new, so nothing is installed against it yet — and
 * that is exactly when the contract is worth writing down. The admin app reads keys through helpers
 * that do not throw on a missing one: a server-side rename yields a FALSE or a NULL rather than an
 * error, so a merchant is told their tier is private when it is live on their storefront and nobody
 * is told anything.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IS PINNED, AND WHY EACH ONE WOULD BE INVISIBLE WITHOUT THIS FILE
 * -------------------------------------------------------------------------------------------------
 *
 *   1. **`shown_to_shoppers` IS PART OF THE CONTRACT, NOT AN EXTRA.** A row can be `published` with
 *      a BLANK public name, and `ProgrammeTier` treats that as unpublished because falling back to
 *      the merchant's internal name is the one thing it may not do. An app that received `published`
 *      alone could not tell "live on my storefront" from "switched on but invisible" at all. Pinned
 *      on a row where the two DISAGREE, so the case cannot pass on a well-formed tier.
 *
 *   2. **THE TYPES.** `published` and `shown_to_shoppers` and `is_dynamic` are JSON BOOLEANS,
 *      `rank`, `id`, `store_id` and `customers_count` are JSON INTEGERS, and `public_name` and
 *      `benefit` are STRING-OR-NULL. `result.dart` records the measurement behind this: 132 of 353
 *      rows red across 25 of 32 response models from a server sending a type the model did not
 *      expect — and `"0"` is TRUTHY in both languages, which is why the model casts `tier_published`
 *      and this file asserts the cast survived.
 *
 *   3. **THE ENVELOPE IS `status: 1`, AND EVERY REFUSAL IS A 200 WITH `status: 0`.** CLAUDE.md: the
 *      shipped app **forces a logout on any 401**, so *"the refusal is not a 401"* is a contract
 *      property and not an implementation detail. Driven here with a driver's token, which passes
 *      `custom.auth` because the middleware matches the TOKENABLE CLASS.
 *
 *   4. **THE TWO NAMES ARE DIFFERENT FIELDS AND BOTH TRAVEL.** `segment.name` is the merchant's own
 *      label and `tier.public_name` is the only string a shopper reads. The web screen prints them
 *      side by side so a merchant can check which is which; an app given one key for both could not
 *      render that screen, and an app that showed the internal name to a shopper would break the
 *      owner's disclosure rule. Pinned as two keys carrying two different values.
 *
 * @see \App\Http\Controllers\Api\CustomerSegmentTierApiController
 * @see \App\Support\Segments\ProgrammeTier
 */
class Mkt005SegmentTierApiContractTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** The envelope keys, exactly. A new one is additive; a RENAMED one empties a screen. */
    private const ENVELOPE = ['store_id', 'segment', 'tier'];

    /** The segment block's keys, exactly. */
    private const SEGMENT = ['id', 'name', 'kind', 'kind_label', 'is_dynamic', 'customers_count'];

    /** The tier block's keys, exactly. */
    private const TIER = ['published', 'public_name', 'benefit', 'rank', 'shown_to_shoppers'];

    /** @return array{0: User, 1: Store, 2: CustomerSegment} */
    private function scenario(array $overrides = []): array
    {
        $decoy = $this->makeMerchant();
        $this->makeStore($decoy);

        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission(
            User::find($merchant->id),
            CustomerSegmentTierApiController::PERMISSION
        );
        Cache::forget('admin_details');

        $segment = new CustomerSegment();
        $segment->name = $overrides['name'] ?? 'Whales';
        $segment->kind = $overrides['kind'] ?? CustomerSegment::KIND_STATIC;
        $segment->definition = $overrides['definition'] ?? null;
        $segment->tier_published = $overrides['tier_published'] ?? true;
        $segment->tier_public_name = array_key_exists('tier_public_name', $overrides)
            ? $overrides['tier_public_name']
            : 'Gold members';
        $segment->tier_benefit = array_key_exists('tier_benefit', $overrides)
            ? $overrides['tier_benefit']
            : 'Free delivery on every order.';
        $segment->tier_rank = $overrides['tier_rank'] ?? 30;
        $segment->store_id = $store->id;
        $segment->created_by = (int) $merchant->id;
        $segment->save();

        $customer = \App\Models\Customer::forceCreate([
            'first_name' => 'Tier',
            'last_name' => 'Contract',
            'email' => 'tiercontract' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'store_id' => $store->id,
        ]);

        $member = new CustomerSegmentMember();
        $member->segment_id = $segment->id;
        $member->store_id = (int) $store->id;
        $member->customer_id = (int) $customer->id;
        $member->added_by = (int) $merchant->id;
        $member->save();

        return [User::find($merchant->id), $store, $segment];
    }

    private function bearer(object $owner)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $owner->createToken('auth_token')->plainTextToken
        );
    }

    private function path(CustomerSegment $segment): string
    {
        return 'api/admin/customer-segments/' . (int) $segment->id . '/tier';
    }

    // =============================================================================================

    public function test_the_envelope_carries_exactly_these_keys(): void
    {
        [$merchant, $store, $segment] = $this->scenario();

        $response = $this->bearer($merchant)->getJson($this->path($segment));

        $response->assertStatus(200);
        $this->assertSame(1, $response->json('status'));

        /*
         * THE TOP LEVEL IS MEASURED TOO, because the contract document would otherwise describe a
         * response the app does not receive. `ApiResponser::success()` merges a meaningless
         * top-level `max_price` into EVERY envelope it builds — its `isset($max_price)` test is true
         * for the parameter's own default — so it is present here as it is on every other
         * `api/admin/*` success response. Asserted so the document can say it is not part of this
         * contract and be right about what is on the wire.
         */
        $this->assertEqualsCanonicalizing(
            ['max_price', 'status', 'message', 'data'],
            array_keys($response->json())
        );

        $payload = $response->json('data');

        $this->assertSame(self::ENVELOPE, array_keys($payload));
        $this->assertSame(self::SEGMENT, array_keys($payload['segment']));
        $this->assertSame(self::TIER, array_keys($payload['tier']));
    }

    public function test_every_field_carries_the_type_the_client_will_parse(): void
    {
        [$merchant, $store, $segment] = $this->scenario();

        $payload = $this->bearer($merchant)->getJson($this->path($segment))->json('data');

        $this->assertIsInt($payload['store_id']);
        $this->assertIsInt($payload['segment']['id']);
        $this->assertIsString($payload['segment']['name']);
        $this->assertIsString($payload['segment']['kind']);
        $this->assertIsString($payload['segment']['kind_label']);
        $this->assertIsBool($payload['segment']['is_dynamic']);
        $this->assertIsInt($payload['segment']['customers_count']);

        $this->assertIsBool($payload['tier']['published']);
        $this->assertIsString($payload['tier']['public_name']);
        $this->assertIsString($payload['tier']['benefit']);
        $this->assertIsInt($payload['tier']['rank']);
        $this->assertIsBool($payload['tier']['shown_to_shoppers']);
    }

    /**
     * **THE PROPERTY THIS ENDPOINT EXISTS FOR, PINNED WHERE THE TWO FIELDS DISAGREE.**
     *
     * `published: true` with a blank public name is NOT live on a storefront. An app given
     * `published` alone would tell a merchant their label is showing when no shopper can see it.
     */
    public function test_published_and_shown_to_shoppers_are_two_facts_and_can_disagree(): void
    {
        [$merchant, $store, $segment] = $this->scenario([
            'tier_published' => true,
            'tier_public_name' => '',
        ]);

        $tier = $this->bearer($merchant)->getJson($this->path($segment))->json('data.tier');

        $this->assertTrue($tier['published']);
        $this->assertFalse($tier['shown_to_shoppers']);
        $this->assertIsBool($tier['shown_to_shoppers']);
    }

    /** A TIER THAT WAS NEVER CONFIGURED STILL CARRIES EVERY KEY, with null rather than absence. */
    public function test_an_unconfigured_tier_carries_null_rather_than_a_missing_key(): void
    {
        [$merchant, $store, $segment] = $this->scenario([
            'tier_published' => false,
            'tier_public_name' => null,
            'tier_benefit' => null,
            'tier_rank' => 0,
        ]);

        $tier = $this->bearer($merchant)->getJson($this->path($segment))->json('data.tier');

        $this->assertSame(self::TIER, array_keys($tier));
        $this->assertFalse($tier['published']);
        $this->assertNull($tier['public_name']);
        $this->assertNull($tier['benefit']);
        $this->assertSame(0, $tier['rank']);
        $this->assertFalse($tier['shown_to_shoppers']);
    }

    /**
     * THE INTERNAL NAME AND THE SHOPPER-FACING ONE ARE TWO KEYS CARRYING TWO VALUES.
     *
     * The owner has ruled that a shopper-facing surface must not disclose segment definitions, so
     * the two strings are deliberately different things and the merchant's screen prints both. One
     * key for both would make that screen unbuildable AND would be one `{{ }}` away from publishing
     * the internal label.
     */
    public function test_the_internal_name_and_the_shopper_facing_name_are_separate_fields(): void
    {
        [$merchant, $store, $segment] = $this->scenario([
            'name' => 'High refund rate',
            'tier_public_name' => 'Gold members',
        ]);

        $payload = $this->bearer($merchant)->getJson($this->path($segment))->json('data');

        $this->assertSame('High refund rate', $payload['segment']['name']);
        $this->assertSame('Gold members', $payload['tier']['public_name']);
        $this->assertNotSame($payload['segment']['name'], $payload['tier']['public_name']);
    }

    /**
     * EVERY REFUSAL IS AN HTTP 200 WITH `status: 0`, AND NEVER A 401.
     *
     * Driven with a DRIVER's token, which passes `custom.auth` because the middleware matches the
     * TOKENABLE CLASS — the shipped app force-clears its session on any 401, so a 401 here would log
     * a merchant out of the whole app because a driver's token touched a segment endpoint.
     */
    public function test_a_refusal_is_a_200_carrying_status_zero_and_the_data_key(): void
    {
        [$merchant, $store, $segment] = $this->scenario();

        $driver = DeliveryBoy::forceCreate([
            'name' => 'Driver ' . $this->uniqueFixtureRef(),
            'email' => 'tiercontractdriver' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'contact' => '0100000000',
            'created_by' => $store->created_by,
            'store_id' => $store->id,
        ]);

        $response = $this->bearer($driver)
            ->getJson($this->path($segment) . '?store_id=' . $store->id);

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame([], $response->json('data'));
        $this->assertEqualsCanonicalizing(
            ['status', 'message', 'data'],
            array_keys($response->json()),
            'a refusal envelope grew or lost a key'
        );
    }

    /**
     * A MISSING TOKEN IS STILL `custom.auth`'s 401 — the family contract every sibling route has, and
     * what the app expects when its token is gone. Pinned so the handler's own "never a 401" rule
     * cannot be read as "this path never 401s", which would be a different and wrong claim.
     */
    public function test_a_missing_token_is_the_familys_own_401_and_nothing_else(): void
    {
        [$merchant, $store, $segment] = $this->scenario();

        $this->getJson($this->path($segment))->assertStatus(401);
    }

    // =============================================================================================
    //  `GET api/admin/customer-segments` — THE LIST THE TIER DOOR NEEDS IN ORDER TO BE REACHED
    // =============================================================================================
    //
    // Nothing in the shipped app carries a segment id, so this is the door that turns the tier
    // endpoint from a primary key a merchant would have to type into a screen they can open. Its
    // contract is pinned for the same reason the tier's is: the app reads keys through helpers that
    // do not throw, so a rename yields an empty list rather than an error.
    //
    // ITS `tier` BLOCK IS A STRICT SUBSET OF THE DETAIL DOOR'S AND THAT IS ASSERTED AS A SUBSET
    // RELATION, not as two independent key lists -- a field renamed on one door and not the other is
    // exactly the drift two separate literals would hide.

    /** The list envelope's keys, exactly. */
    private const LIST_ENVELOPE = ['store_id', 'segments', 'pagination'];

    /** One row's keys, exactly. */
    private const LIST_ROW = [
        'id',
        'name',
        'kind',
        'kind_label',
        'is_dynamic',
        'rule_missing',
        'customers_count',
        'tier',
    ];

    /** A row's tier summary. `benefit` is deliberately absent -- see the handler's note. */
    private const LIST_ROW_TIER = ['published', 'public_name', 'rank', 'shown_to_shoppers'];

    /**
     * The pagination block, key for key — the shape `Api\DashboardController::CustomerList()`
     * already publishes and the app already reads.
     */
    private const LIST_PAGINATION = ['total', 'per_page', 'current_page', 'last_page', 'has_more'];

    public function test_the_list_envelope_carries_exactly_these_keys(): void
    {
        [$merchant, $store, $segment] = $this->scenario();

        $response = $this->bearer($merchant)->getJson('api/admin/customer-segments');

        $response->assertStatus(200);
        $this->assertSame(1, $response->json('status'));

        /* `ApiResponser::success()`'s meaningless top-level `max_price` is on this envelope too, for
           the reason the detail door's case records. Asserted so the document is right about what is
           on the wire rather than about what the handler returned. */
        $this->assertEqualsCanonicalizing(
            ['max_price', 'status', 'message', 'data'],
            array_keys($response->json())
        );

        $payload = $response->json('data');

        $this->assertSame(self::LIST_ENVELOPE, array_keys($payload));
        $this->assertSame(self::LIST_PAGINATION, array_keys($payload['pagination']));

        $this->assertNotEmpty($payload['segments'], 'the fixture segment is not in its own list');
        $this->assertSame(self::LIST_ROW, array_keys($payload['segments'][0]));
        $this->assertSame(self::LIST_ROW_TIER, array_keys($payload['segments'][0]['tier']));
    }

    /**
     * THE LIST'S TIER SUMMARY IS A SUBSET OF THE DETAIL DOOR'S TIER BLOCK, ASSERTED AS A RELATION.
     *
     * Two independent key literals would drift the first time a field is renamed on one door only,
     * and the app would then hold two models for one concept. This says the relation instead, so
     * such a rename fails here and names which key left.
     */
    public function test_the_list_tier_summary_is_a_subset_of_the_detail_tier_block(): void
    {
        $this->assertSame(
            [],
            array_diff(self::LIST_ROW_TIER, self::TIER),
            'the list publishes a tier key the detail door does not, so the app would need two models'
        );

        $this->assertSame(
            ['benefit'],
            array_values(array_diff(self::TIER, self::LIST_ROW_TIER)),
            'the only field the list omits is the benefit paragraph, by decision'
        );
    }

    public function test_every_list_field_carries_the_type_the_client_will_parse(): void
    {
        [$merchant, $store, $segment] = $this->scenario();

        $payload = $this->bearer($merchant)->getJson('api/admin/customer-segments')->json('data');

        $this->assertIsInt($payload['store_id']);

        $row = $payload['segments'][0];

        $this->assertIsInt($row['id']);
        $this->assertIsString($row['name']);
        $this->assertIsString($row['kind']);
        $this->assertIsString($row['kind_label']);
        $this->assertIsBool($row['is_dynamic']);
        $this->assertIsBool($row['rule_missing']);
        $this->assertIsInt($row['customers_count']);

        $this->assertIsBool($row['tier']['published']);
        $this->assertIsString($row['tier']['public_name']);
        $this->assertIsInt($row['tier']['rank']);
        $this->assertIsBool($row['tier']['shown_to_shoppers']);

        foreach (self::LIST_PAGINATION as $key) {
            $this->assertTrue(
                is_int($payload['pagination'][$key]) || is_bool($payload['pagination'][$key]),
                $key . ' is neither an integer nor a boolean'
            );
        }

        $this->assertIsBool($payload['pagination']['has_more']);
    }

    /**
     * AN UNCONFIGURED TIER CARRIES `null` ON A LIST ROW TOO, RATHER THAN A MISSING KEY.
     *
     * The app's `_text()` reads a missing key and a null as the same thing, so this is about the
     * DOCUMENT as much as the parse: a key that is sometimes absent cannot be described.
     */
    public function test_a_list_row_with_no_tier_carries_null_rather_than_a_missing_key(): void
    {
        [$merchant, $store, $segment] = $this->scenario([
            'tier_published' => false,
            'tier_public_name' => null,
            'tier_benefit' => null,
            'tier_rank' => 0,
        ]);

        $row = $this->bearer($merchant)
            ->getJson('api/admin/customer-segments')
            ->json('data.segments.0');

        $this->assertSame(self::LIST_ROW_TIER, array_keys($row['tier']));
        $this->assertFalse($row['tier']['published']);
        $this->assertNull($row['tier']['public_name']);
        $this->assertSame(0, $row['tier']['rank']);
        $this->assertFalse($row['tier']['shown_to_shoppers']);
    }

    /**
     * A LIST REFUSAL IS A 200 CARRYING `status: 0` AND AN EMPTY `data`, AND CARRIES NO SEGMENT NAME.
     *
     * Driven with a DRIVER's token, which passes `custom.auth` because the middleware matches the
     * TOKENABLE CLASS. The name assertion is the one that matters on a LIST door: a refusal that
     * leaked the set would be worse than the detail door's, where an attacker must guess an id.
     */
    public function test_a_list_refusal_is_a_200_with_status_zero_and_leaks_no_name(): void
    {
        [$merchant, $store, $segment] = $this->scenario(['name' => 'Whales']);

        $driver = DeliveryBoy::forceCreate([
            'name' => 'Driver ' . $this->uniqueFixtureRef(),
            'email' => 'listcontractdriver' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'contact' => '0100000000',
            'created_by' => $store->created_by,
            'store_id' => $store->id,
        ]);

        $response = $this->bearer($driver)
            ->getJson('api/admin/customer-segments?store_id=' . $store->id);

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame([], $response->json('data'));
        $this->assertStringNotContainsString('Whales', (string) $response->getContent());
    }

    /** A MISSING TOKEN ON THE LIST IS THE FAMILY'S OWN 401, exactly as on the detail door. */
    public function test_a_missing_token_on_the_list_is_the_familys_own_401(): void
    {
        $this->scenario();

        $this->getJson('api/admin/customer-segments')->assertStatus(401);
    }
}
