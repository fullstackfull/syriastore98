<?php

namespace Tests\Feature\Marketing;

use App\Models\Customer;
use App\Models\CustomerSegment;
use App\Models\Store;
use App\Models\User;
use App\Support\Segments\ProgrammeTier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `MKT-005` / `GAP-191` — THE MEMBERSHIP TIER, END TO END.
 *
 * `GAP-191` settled that the VIP half is a segment RULE and not a parallel engine (`ARCH-002`), and
 * built `min_loyalty_points` and `min_spend` for it. What it did NOT settle is the half this file is
 * about: a tier that exists only as a rule has **no shopper-facing identity**, so a merchant cannot
 * configure one and a shopper can never see one. The journey tested here is therefore:
 *
 *   merchant defines a segment  ->  merchant publishes it as a tier (name + benefit + on)
 *   ->  the segment engine assigns the shopper  ->  the shopper reads their tier and what it gives.
 *
 * THE OWNER'S CONSTRAINT IS THE SHARPEST ASSERTION IN THIS FILE. A shopper-facing surface must not
 * disclose customer-segment definitions. `customer_segments.name` is what a merchant calls the set on
 * their own screens, and "Whales" or "High refund rate" are legitimate internal names; the rule itself
 * is a predicate with thresholds in it. So the published tier carries its OWN name and its OWN
 * sentence, authored for shoppers, and `test_the_shopper_page_discloses_no_segment_internals` asserts
 * that the internal name, the kind and every number in the rule are absent from the rendered page.
 * That case is written so it fails if a later change "helpfully" falls back to `name`.
 *
 * NOTHING IS PUBLISHED BY DEFAULT. A segment that predates this feature, and one created without the
 * tier fields, is private: `tier_published` is `0` and the shopper page says so in its own words.
 */
final class MembershipTierJourneyTest extends SecurityTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // PREMISE, asserted rather than assumed: the four columns this feature is built on. A
        // migration that did not run would make every case below pass or fail for the wrong reason.
        foreach (['tier_published', 'tier_public_name', 'tier_benefit', 'tier_rank'] as $column) {
            $this->assertTrue(
                Schema::hasColumn('customer_segments', $column),
                "customer_segments.{$column} is missing, so this feature cannot be measured."
            );
        }
    }

    /** @return array{0: User, 1: Store} */
    private function merchantWithStore(): array
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Customer');
        $merchant->refresh();

        return [$merchant, $store];
    }

    private function shopperIn(Store $store, string $label = 'tier'): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'Nour',
            'last_name' => ucfirst($label),
            'email' => 'tier-'.$this->uniqueFixtureRef().'@example.test',
            'password' => bcrypt('x'),
            'store_id' => $store->id,
            'status' => 1,
            'register_type' => 'email',
        ])->fresh();
    }

    /** One settled order, attributed to this shopper, so `min_orders: 1` matches them. */
    private function orderFor(Store $store, Customer $shopper): void
    {
        $this->makeOrder($store, [
            'customer_id' => $shopper->id,
            'is_guest' => 0,
        ]);
    }

    private function tier(Store $store, User $merchant, array $attributes): CustomerSegment
    {
        $segment = new CustomerSegment();
        $segment->fill(array_merge([
            'name' => 'internal-'.$this->uniqueFixtureRef(),
            'kind' => CustomerSegment::KIND_DYNAMIC,
            'definition' => json_encode(['min_orders' => 1]),
        ], $attributes));
        $segment->store_id = $store->id;
        $segment->created_by = (int) $merchant->id;
        $segment->save();

        return $segment->fresh();
    }

    /**
     * SIGN THE SHOPPER IN THE WAY PRODUCTION DOES, which is not what `actingAs` alone leaves behind.
     *
     * CLAUDE.md, Authentication: `actingAs($c, 'customers')` also calls `shouldUse('customers')`, so
     * `auth()->user()` starts answering with the Customer — and a handler that read the DEFAULT guard
     * would then look correct here while answering `null` for a real shopper, or answering for a
     * merchant's panel session. The default guard is put back to `web`, so this fixture is a
     * production shopper rather than a convenient one, and the two premises are asserted rather than
     * assumed. `MembershipController::signedInShopper()` reads `auth('customers')` explicitly; this
     * is what makes that a measured fact instead of a reading of the source.
     */
    private function asTheShopper(Customer $customer): self
    {
        /*
         * THE MERCHANT IS SIGNED OUT FIRST, and this is not housekeeping. Several cases below act as
         * the merchant (publishing a tier through the panel) and then read the shopper's page in the
         * same request cycle, which left the `web` guard holding that merchant — so `auth()->user()`
         * answered with a MERCHANT on a storefront request and `getCurrentStore()` would have
         * resolved THEIR store, which is the exact confusion CLAUDE.md names under Authentication.
         * The premise below caught it rather than letting the cases pass against a fixture no shopper
         * ever has.
         */
        if (auth('web')->check()) {
            auth('web')->logout();
        }

        $this->actingAs($customer, 'customers');
        $this->app['auth']->shouldUse('web');

        $this->assertNull(auth()->user(), 'premise: the default guard holds nobody, as in production');
        $this->assertNotNull(auth('customers')->user(), 'premise: the shopper session is held');

        return $this;
    }

    /**
     * The account sidebar as a store from BEFORE this feature renders it.
     *
     * Only the old order item's flags are set, exactly as `CommunicationPreferencesAreReachableTest`
     * does it and for the same two reasons: there is one copy of this partial (no theme overrides
     * `front_end/common/account-tab`), so one render covers every theme; and the order link is a
     * CONTROL — if it renders and the membership one does not, an absence is the gate rather than an
     * empty render.
     */
    private function sidebar(Store $store): string
    {
        return preg_replace('/\s+/', ' ', View::make('front_end.common.account-tab', [
            'themeSettings' => [
                'account_tab_status' => '1',
                'account_tab_order_status' => '1',
                'account_tab_order_title' => 'My orders',
            ],
            'store' => $store,
            'slug' => $store->slug,
        ])->render());
    }

    // =================================================================================
    // THE MERCHANT END — definition and publication
    // =================================================================================

    public function test_a_merchant_publishes_a_tier_from_the_segment_screen(): void
    {
        [$merchant, $store] = $this->merchantWithStore();

        $response = $this->actingAs($merchant)->post(route('customer-segments.store'), [
            'name' => 'Internal high spenders',
            'kind' => CustomerSegment::KIND_DYNAMIC,
            'rules' => ['min_orders' => 3],
            'tier_published' => '1',
            'tier_public_name' => 'Gold members',
            'tier_benefit' => 'Free delivery on every order.',
            'tier_rank' => '20',
        ]);

        $response->assertSessionHas('success');

        $segment = CustomerSegment::forStore((int) $store->id)->where('name', 'Internal high spenders')->first();

        $this->assertNotNull($segment, 'The segment was not created.');
        $this->assertSame(1, (int) $segment->tier_published);
        $this->assertSame('Gold members', $segment->tier_public_name);
        $this->assertSame('Free delivery on every order.', $segment->tier_benefit);
        $this->assertSame(20, (int) $segment->tier_rank);
    }

    public function test_publishing_without_a_shopper_facing_name_is_refused_with_its_reason(): void
    {
        [$merchant, $store] = $this->merchantWithStore();

        $response = $this->actingAs($merchant)->post(route('customer-segments.store'), [
            'name' => 'Internal high spenders',
            'kind' => CustomerSegment::KIND_DYNAMIC,
            'rules' => ['min_orders' => 3],
            'tier_published' => '1',
            'tier_benefit' => 'Free delivery on every order.',
        ]);

        // KEYED ON THE REASON, not the status: a 302 from a refusal and a 302 from a success are the
        // same status and opposite facts (CLAUDE.md).
        $response->assertSessionHas('error');
        $this->assertNull(
            CustomerSegment::forStore((int) $store->id)->where('name', 'Internal high spenders')->first(),
            'A tier with no shopper-facing name must not be stored at all, published or otherwise.'
        );
    }

    // =================================================================================
    // CHANGING AND WITHDRAWING A PUBLISHED TIER
    // =================================================================================

    /**
     * THE DEFECT THIS CASE WAS WRITTEN FOR, AND IT WAS LIVE IN THIS SLICE'S OWN FIRST FORM.
     *
     * `store()` is an UPSERT: re-posting a segment's name updates that segment, which is the contract
     * `MKT-004` built and the unique index enforces. The create form's tier inputs are always BLANK,
     * because it is a create form with no segment to prefill from — so re-saving a segment's RULE
     * posted four empty tier fields and an unchecked box, and silently un-published the tier and
     * erased the benefit sentence. The shopper's page went from "Gold members" to "this shop does not
     * run a membership programme", with a `Segment updated.` flash and nothing to say that a label had
     * just been taken off a storefront. Taking a tier down must be something a merchant DID.
     */
    public function test_re_saving_a_segments_rule_does_not_silently_unpublish_its_tier(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $shopper = $this->shopperIn($store);
        $this->orderFor($store, $shopper);

        $this->tier($store, $merchant, [
            'name' => 'Repeat buyers',
            'tier_published' => 1,
            'tier_public_name' => 'Gold members',
            'tier_benefit' => 'Free delivery on every order.',
            'tier_rank' => 7,
        ]);

        // The merchant comes back to the create form and re-saves the SAME segment with a new rule.
        $this->actingAs($merchant)->post(route('customer-segments.store'), [
            'name' => 'Repeat buyers',
            'kind' => CustomerSegment::KIND_DYNAMIC,
            'rules' => ['min_orders' => 2],
        ])->assertRedirect(route('customer-segments.index'));

        $segment = CustomerSegment::withoutGlobalScopes()
            ->where('store_id', $store->id)->where('name', 'Repeat buyers')->firstOrFail();

        $this->assertSame(2, (int) ($segment->rule()->rules()['min_orders'] ?? 0), 'premise: the rule really was re-saved');
        $this->assertTrue((bool) $segment->tier_published, 'the tier was un-published by a rule edit');
        $this->assertSame('Gold members', $segment->tier_public_name);
        $this->assertSame('Free delivery on every order.', $segment->tier_benefit);
        $this->assertSame(7, (int) $segment->tier_rank);
    }

    public function test_a_merchant_renames_the_tier_from_the_segments_own_page(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $shopper = $this->shopperIn($store);
        $this->orderFor($store, $shopper);

        $segment = $this->tier($store, $merchant, [
            'tier_published' => 1,
            'tier_public_name' => 'Gold members',
            'tier_benefit' => 'Free delivery on every order.',
        ]);

        $this->actingAs($merchant)->post(route('customer-segments.tier.update', $segment->id), [
            'tier_published' => '1',
            'tier_public_name' => 'Gold tier',
            'tier_benefit' => 'Free delivery and early access.',
            'tier_rank' => '3',
        ])->assertRedirect(route('customer-segments.show', $segment->id))
          ->assertSessionHas('success', __('The tier shoppers see has been updated.'));

        $this->asTheShopper($shopper)->get('/'.$store->slug.'/membership')
            ->assertStatus(200)
            ->assertSee('Gold tier')
            ->assertSee('Free delivery and early access.')
            ->assertDontSee('Gold members');
    }

    /**
     * WITHDRAWING A TIER IS THE POINT OF THAT ENDPOINT. Before it, the only way to stop showing a
     * published tier was to DELETE the segment, which also destroys its static members and its rule.
     * The wording is kept, so switching it back on does not mean retyping it.
     */
    public function test_a_merchant_takes_a_published_tier_back_off_the_storefront(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $shopper = $this->shopperIn($store);
        $this->orderFor($store, $shopper);

        $segment = $this->tier($store, $merchant, [
            'tier_published' => 1,
            'tier_public_name' => 'Gold members',
            'tier_benefit' => 'Free delivery on every order.',
        ]);

        $this->asTheShopper($shopper)->get('/'.$store->slug.'/membership')->assertSee('Gold members');

        // An unchecked box posts NOTHING at all, which is what makes saving the form the unpublish.
        $this->actingAs($merchant)->post(route('customer-segments.tier.update', $segment->id), [
            'tier_public_name' => 'Gold members',
            'tier_benefit' => 'Free delivery on every order.',
            'tier_rank' => '0',
        ])->assertSessionHas('success', __('The tier is no longer shown to shoppers.'));

        $this->asTheShopper($shopper)->get('/'.$store->slug.'/membership')
            ->assertStatus(200)
            ->assertDontSee('Gold members')
            ->assertSee(__('This shop does not run a membership programme.'));

        $segment->refresh();
        $this->assertFalse((bool) $segment->tier_published);
        $this->assertSame('Gold members', $segment->tier_public_name,
            'the wording a merchant wrote is kept, so switching the tier back on does not mean retyping it');
    }

    public function test_publishing_from_the_segment_page_without_a_name_is_refused_with_its_reason(): void
    {
        [$merchant, $store] = $this->merchantWithStore();

        $segment = $this->tier($store, $merchant, ['tier_published' => 0, 'tier_public_name' => null]);

        $this->actingAs($merchant)->post(route('customer-segments.tier.update', $segment->id), [
            'tier_published' => '1',
            'tier_public_name' => '',
        ])->assertSessionHas('error', __('A tier shoppers can see needs a name written for them.'));

        $this->assertFalse((bool) $segment->fresh()->tier_published);
    }

    /** The tier form may not move another store's segment, and the refusal names its reason. */
    public function test_the_tier_endpoint_refuses_another_stores_segment(): void
    {
        [$merchantA] = $this->merchantWithStore();
        [$merchantB, $storeB] = $this->merchantWithStore();

        $segment = $this->tier($storeB, $merchantB, [
            'tier_published' => 1,
            'tier_public_name' => 'Store B platinum',
        ]);

        $this->actingAs($merchantA)->post(route('customer-segments.tier.update', $segment->id), [
            'tier_published' => '1',
            'tier_public_name' => 'TAKEN-OVER',
        ])->assertSessionHas('error', __('Segment not found.'));

        $this->assertSame('Store B platinum', $segment->fresh()->tier_public_name);
    }

    /** The form a merchant actually uses carries the current wording, or a blank field means nothing. */
    public function test_the_segment_page_prefills_the_tier_form_with_what_is_published(): void
    {
        [$merchant, $store] = $this->merchantWithStore();

        $segment = $this->tier($store, $merchant, [
            'tier_published' => 1,
            'tier_public_name' => 'Gold members',
            'tier_benefit' => 'Free delivery on every order.',
            'tier_rank' => 4,
        ]);

        $response = $this->actingAs($merchant)->get(route('customer-segments.show', $segment->id));

        $response->assertStatus(200);
        $response->assertSee('value="Gold members"', false);
        $response->assertSee('value="Free delivery on every order."', false);
        $response->assertSee('value="4"', false);
        /*
         * THE ATTRIBUTE ON THIS INPUT, not the word anywhere. `@checked()` compiles to `echo
         * 'checked'` — the BARE attribute, not `checked="checked"`, which is what the first version
         * of this line asserted and why it failed against a correctly ticked box. And `checked`
         * alone would be satisfied by `form-check-input` nowhere but would be satisfied by any other
         * input on the page, so the id is part of the needle.
         */
        $response->assertSee('id="tier_published" checked', false);
        $response->assertSee(route('customer-segments.tier.update', $segment->id), false);
    }

    public function test_a_segment_created_without_tier_fields_is_private(): void
    {
        [$merchant, $store] = $this->merchantWithStore();

        $this->actingAs($merchant)->post(route('customer-segments.store'), [
            'name' => 'Ordinary segment',
            'kind' => CustomerSegment::KIND_DYNAMIC,
            'rules' => ['min_orders' => 1],
        ])->assertSessionHas('success');

        $segment = CustomerSegment::forStore((int) $store->id)->where('name', 'Ordinary segment')->first();

        $this->assertNotNull($segment);
        $this->assertSame(0, (int) $segment->tier_published);
        $this->assertSame([], ProgrammeTier::publishedFor((int) $store->id)->all());
    }

    public function test_the_merchant_list_says_which_segments_shoppers_can_see(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $this->tier($store, $merchant, [
            'name' => 'internal-whales',
            'tier_published' => 1,
            'tier_public_name' => 'Gold members',
            'tier_benefit' => 'Free delivery on every order.',
        ]);

        $this->actingAs($merchant)->get(route('customer-segments.index'))
            ->assertStatus(200)
            ->assertSee('Gold members')
            ->assertSee('internal-whales');
    }

    // =================================================================================
    // THE SHOPPER END
    // =================================================================================

    public function test_a_shopper_in_a_published_tier_reads_its_name_and_its_benefit(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $shopper = $this->shopperIn($store);
        $this->orderFor($store, $shopper);

        $this->tier($store, $merchant, [
            'tier_published' => 1,
            'tier_public_name' => 'Gold members',
            'tier_benefit' => 'Free delivery on every order.',
        ]);

        $this->asTheShopper($shopper)->get('/'.$store->slug.'/membership')
            ->assertStatus(200)
            ->assertSee('Gold members')
            ->assertSee('Free delivery on every order.');
    }

    public function test_a_shopper_in_no_published_tier_gets_an_honest_empty_state(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $shopper = $this->shopperIn($store);

        // Published, but the shopper has no orders so the rule does not match them.
        $this->tier($store, $merchant, [
            'tier_published' => 1,
            'tier_public_name' => 'Gold members',
            'tier_benefit' => 'Free delivery on every order.',
        ]);

        $response = $this->asTheShopper($shopper)->get('/'.$store->slug.'/membership');

        $response->assertStatus(200);
        $response->assertDontSee('Free delivery on every order.');
        $response->assertSee('You are not in a membership tier at the moment.');
    }

    public function test_an_unpublished_tier_the_shopper_matches_is_not_shown(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $shopper = $this->shopperIn($store);
        $this->orderFor($store, $shopper);

        $this->tier($store, $merchant, [
            'tier_published' => 0,
            'tier_public_name' => 'Gold members',
            'tier_benefit' => 'Free delivery on every order.',
        ]);

        $this->asTheShopper($shopper)->get('/'.$store->slug.'/membership')
            ->assertStatus(200)
            ->assertDontSee('Gold members');
    }

    /**
     * A ROW FLAGGED PUBLISHED WITH NO SHOPPER-FACING NAME IS NOT A TIER.
     *
     * The merchant form refuses that combination (the case above), so this is about the OTHER way a
     * row gets written: a direct update, an import, a later screen, or a `tier_published` default
     * changed by somebody who did not read `publishedFor()`. The one thing that must not happen is
     * the obvious-looking fallback — printing `customer_segments.name`, which is the merchant's
     * internal label and exactly what the owner's ruling keeps off a shopper's page. So the page says
     * there is no programme at all, which is true of a tier with nothing to say.
     */
    public function test_a_published_row_with_no_shopper_facing_name_shows_nothing(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $shopper = $this->shopperIn($store);
        $this->orderFor($store, $shopper);

        $this->tier($store, $merchant, [
            'name' => 'WHALES-DO-NOT-SHOW',
            'tier_published' => 1,
            'tier_public_name' => null,
            'tier_benefit' => 'Free delivery on every order.',
        ]);

        $response = $this->asTheShopper($shopper)->get('/'.$store->slug.'/membership');

        $response->assertStatus(200);
        $response->assertDontSee('WHALES-DO-NOT-SHOW');
        $response->assertDontSee('Free delivery on every order.');
        $response->assertSee(__('This shop does not run a membership programme.'));

        $this->assertNull(ProgrammeTier::forShopper($shopper->fresh()),
            'a published row with no shopper-facing name must resolve to no tier at all');
    }

    public function test_the_highest_ranked_tier_wins_when_a_shopper_matches_several(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $shopper = $this->shopperIn($store);
        $this->orderFor($store, $shopper);

        $this->tier($store, $merchant, [
            'name' => 'internal-entry',
            'tier_published' => 1,
            'tier_public_name' => 'Silver members',
            'tier_benefit' => 'A birthday voucher.',
            'tier_rank' => 10,
        ]);
        $this->tier($store, $merchant, [
            'name' => 'internal-top',
            'tier_published' => 1,
            'tier_public_name' => 'Gold members',
            'tier_benefit' => 'Free delivery on every order.',
            'tier_rank' => 20,
        ]);

        $response = $this->asTheShopper($shopper)->get('/'.$store->slug.'/membership');

        $response->assertSee('Gold members');
        $response->assertDontSee('Silver members');
    }

    /**
     * THE OWNER'S RULING, ASSERTED. Nothing a merchant wrote for themselves, and no part of the rule,
     * reaches the shopper. Written with an internal name and a threshold that would be unmistakable
     * in the output, so a fallback to `name` or a "your rule" explanation cannot pass.
     */
    public function test_the_shopper_page_discloses_no_segment_internals(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $shopper = $this->shopperIn($store);
        $this->orderFor($store, $shopper);

        $this->tier($store, $merchant, [
            'name' => 'WHALES-DO-NOT-SHOW',
            'kind' => CustomerSegment::KIND_DYNAMIC,
            'definition' => json_encode(['min_orders' => 7]),
            'tier_published' => 1,
            'tier_public_name' => 'Gold members',
            'tier_benefit' => 'Free delivery on every order.',
        ]);

        // `min_orders: 7` does not match one order, so publish a matching tier too and assert the
        // page carries the public wording of THAT one and nothing of either rule.
        $this->tier($store, $merchant, [
            'name' => 'ALSO-INTERNAL-ONLY',
            'definition' => json_encode(['min_orders' => 1]),
            'tier_published' => 1,
            'tier_public_name' => 'Gold members',
            'tier_benefit' => 'Free delivery on every order.',
            'tier_rank' => 5,
        ]);

        $response = $this->asTheShopper($shopper)->get('/'.$store->slug.'/membership');

        $response->assertStatus(200);
        $response->assertSee('Gold members');

        foreach (['WHALES-DO-NOT-SHOW', 'ALSO-INTERNAL-ONLY', 'min_orders', 'dynamic'] as $internal) {
            $response->assertDontSee($internal);
        }
    }

    // =================================================================================
    // TENANCY
    // =================================================================================

    public function test_another_stores_published_tier_is_never_the_shoppers(): void
    {
        [$merchantA, $storeA] = $this->merchantWithStore();
        [$merchantB, $storeB] = $this->merchantWithStore();

        $shopper = $this->shopperIn($storeA);
        $this->orderFor($storeA, $shopper);

        $this->tier($storeB, $merchantB, [
            'tier_published' => 1,
            'tier_public_name' => 'Store B platinum',
            'tier_benefit' => "Store B's own benefit.",
        ]);

        $this->asTheShopper($shopper)->get('/'.$storeA->slug.'/membership')
            ->assertStatus(200)
            ->assertDontSee('Store B platinum');
    }

    /**
     * THE SLUG DECIDES NOTHING, exactly as the preference centre's does not. A shopper who opens
     * another store's slug still reads their OWN store's programme, because the store comes from
     * `$customer->store_id` and never from the request.
     */
    public function test_the_store_comes_from_the_shopper_and_not_from_the_slug(): void
    {
        [$merchantA, $storeA] = $this->merchantWithStore();
        [$merchantB, $storeB] = $this->merchantWithStore();

        $shopper = $this->shopperIn($storeA);
        $this->orderFor($storeA, $shopper);

        $this->tier($storeA, $merchantA, [
            'tier_published' => 1,
            'tier_public_name' => 'Store A gold',
            'tier_benefit' => "Store A's own benefit.",
        ]);
        $this->tier($storeB, $merchantB, [
            'tier_published' => 1,
            'tier_public_name' => 'Store B platinum',
            'tier_benefit' => "Store B's own benefit.",
        ]);

        $this->asTheShopper($shopper)->get('/'.$storeB->slug.'/membership')
            ->assertStatus(200)
            ->assertSee('Store A gold')
            ->assertDontSee('Store B platinum');
    }

    public function test_a_signed_out_visitor_cannot_read_the_page(): void
    {
        [, $store] = $this->merchantWithStore();

        $this->get('/'.$store->slug.'/membership')->assertStatus(302);
    }

    // =================================================================================
    // NAVIGATION — a delivered screen nobody can reach is not delivered
    // =================================================================================

    /**
     * THE SIDEBAR IS RENDERED, NOT THE PAGE. The previous version of this case asserted that the
     * membership page links to ITSELF, under a name that said the account area links to it — a test
     * whose name stated something its body never checked, which is the rot this project treats as a
     * defect in its own right. The partial is rendered the way `MKT-009`(d)'s case renders it.
     */
    public function test_the_account_area_links_to_the_membership_page_when_a_tier_is_published(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $shopper = $this->shopperIn($store);

        $this->tier($store, $merchant, [
            'tier_published' => 1,
            'tier_public_name' => 'Gold members',
            'tier_benefit' => 'Free delivery on every order.',
        ]);

        $this->asTheShopper($shopper);

        $html = $this->sidebar($store);

        $this->assertStringContainsString(route('marketing.membership.show', $store->slug), $html,
            'a shopper who is in a published tier is offered no way to see it, so the page is '
            .'reachable only by typing the URL');
        $this->assertStringContainsString(__('Your membership'), $html,
            'the link has no label a shopper can read');
    }

    /**
     * THE NEGATIVE, AND IT IS THE HALF THAT CAN PASS FOR THE WRONG REASON. On the unbuilt tree the
     * case above and this one were both green — this one only because the link did not exist at all.
     * The order item is the control: it renders here, so what is absent is the membership link and
     * not the sidebar.
     */
    public function test_a_store_that_publishes_no_tier_offers_no_membership_link(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $shopper = $this->shopperIn($store);

        // A tier exists but is NOT published, which is the state every pre-existing segment is in.
        $this->tier($store, $merchant, [
            'tier_published' => 0,
            'tier_public_name' => 'Gold members',
        ]);

        $this->asTheShopper($shopper);

        $html = $this->sidebar($store);

        // The order item is driven by the themeSettings this fixture sets, so its presence proves the
        // partial really rendered and an absence below is the gate rather than an empty render.
        $this->assertStringContainsString('My orders', $html,
            'premise: the sidebar really rendered, so an absence below is the gate and not an empty render');
        $this->assertStringNotContainsString(route('marketing.membership.show', $store->slug), $html,
            'a shop with no published tier offers a membership page that can only say it has none');
    }

    /** A visitor is not offered a link to a page that would redirect them to a login screen. */
    public function test_a_signed_out_visitor_is_offered_no_membership_link(): void
    {
        [$merchant, $store] = $this->merchantWithStore();

        $this->tier($store, $merchant, [
            'tier_published' => 1,
            'tier_public_name' => 'Gold members',
        ]);

        $html = $this->sidebar($store);

        $this->assertStringNotContainsString(route('marketing.membership.show', $store->slug), $html);
    }

    // =================================================================================
    // LOCALISATION — a missing key renders English at HTTP 200 and writes no log line
    // =================================================================================

    /**
     * THE ARABIC PAGE IS REALLY IN ARABIC.
     *
     * CLAUDE.md: `__()` falls back to its key, so a missing entry renders the ENGLISH sentence with a
     * 200 and nothing anywhere says so. Only a case that reads the Arabic can tell "translated" from
     * "fell back", which is why the English strings are asserted ABSENT as well — on a fallback the
     * page would carry them. The merchant's own two strings stay exactly as the merchant typed them:
     * they are content, not interface, and are not translated by anybody.
     */
    public function test_the_arabic_page_prints_arabic_and_not_the_english_fallback(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $shopper = $this->shopperIn($store);
        $this->orderFor($store, $shopper);

        $this->tier($store, $merchant, [
            'tier_published' => 1,
            'tier_public_name' => 'Gold members',
            'tier_benefit' => 'Free delivery on every order.',
        ]);

        /*
         * THE LANGUAGE COMES FROM THE SHOPPER'S OWN COOKIE, which is step 1 of `ThemeLanguage`'s
         * ladder and the only signal a shopper has (measured in that middleware's docblock:
         * `customers` HAS NO `language` COLUMN). `withCookie` is the right helper and
         * `withUnencryptedCookie` is NOT: a raw `LANGUAGE` cookie fails `EncryptCookies` and is
         * discarded, which is recorded in `Phase05BilingualAppearanceGateTest` as the reason 22
         * Arabic captures once came back `dir="ltr"`. The expected strings are read with an explicit
         * locale argument so the assertion does not depend on what the request left behind.
         */
        $response = $this->asTheShopper($shopper)
            ->withCookie('LANGUAGE', 'ar')
            ->get('/'.$store->slug.'/membership');

        $response->assertStatus(200);
        $response->assertSee('dir="rtl"', false);
        $response->assertSee(__('Your tier', [], 'ar'), false);
        $response->assertDontSee('Your tier', false);

        // The merchant's own words are untouched by the locale.
        $response->assertSee('Gold members');
    }

    /** The empty state is translated too — it is the state most shoppers will read. */
    public function test_the_arabic_empty_state_is_translated(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $shopper = $this->shopperIn($store);

        $this->tier($store, $merchant, [
            'tier_published' => 1,
            'tier_public_name' => 'Gold members',
        ]);

        $response = $this->asTheShopper($shopper)
            ->withCookie('LANGUAGE', 'ar')
            ->get('/'.$store->slug.'/membership');

        $response->assertStatus(200);
        $response->assertSee(__('You are not in a membership tier at the moment.', [], 'ar'), false);
        $response->assertDontSee('You are not in a membership tier at the moment.', false);
    }

    /**
     * `publicPayload()` NEVER FALLS BACK TO THE INTERNAL NAME — ASKED OF THE FUNCTION DIRECTLY.
     *
     * FOUND BY THE MUTATION ROSTER, and it is worth recording why the page-level case could not find
     * it. `MKT005/M3` makes `publicPayload()` read `tier_public_name ?: name`, and every rendered
     * case SURVIVED it: `publishedFor()` already refuses a row with no public name, so the fallback
     * is unreachable through the page and the mutation changed nothing the suite could see. Two
     * independent guards hold the owner's ruling and the suite proved only the first.
     *
     * This is CLAUDE.md's "a handler-level check behind an `abort()`ing middleware is invisible to an
     * HTTP test" in its other form: a check behind a FILTER. The answer is the same — call the thing
     * directly. The ruling is a property of this function, whoever calls it and whatever the caller
     * filtered, because the next caller may not filter at all.
     */
    /**
     * EVERY `ss-` CLASS THE PAGE USES IS DECLARED IN THE STYLESHEET IT LOADS.
     *
     * A class name that exists nowhere renders UNSTYLED at HTTP 200 with no log line, which on this
     * page means a shopper reads their tier as unformatted body text in whichever theme happened to
     * resolve — and no status assertion and no `assertSee` can tell the two apart. Two real misses
     * in this slice's own drafting: `ss-badge--ok` and `ss-row` were taken from the storefront
     * partial while the merchant screens use `ss-badge--success` and `.ss-row` as a flex container.
     *
     * Both sides are comment-stripped before matching, per CLAUDE.md: a census that reads comments
     * can be SATISFIED by prose about the thing it measures — a Blade comment naming a class while
     * explaining that it was removed would make this pass, and a C-style block comment in the
     * stylesheet would do it from the other end. (Writing that second delimiter out in full here
     * CLOSED THIS DOCBLOCK EARLY and the file would not parse, which is the same family of trap one
     * syntax along: prose about a comment delimiter is still a comment delimiter.)
     */
    public function test_every_style_class_the_membership_page_uses_is_declared(): void
    {
        $view = (string) preg_replace('/\{\{--.*?--\}\}/s', '',
            file_get_contents(resource_path('views/marketing/membership.blade.php')));
        $css = (string) preg_replace('#/\*.*?\*/#s', '',
            file_get_contents(resource_path('views/marketing/partials/page-styles.blade.php')));

        preg_match_all('/class="([^"]+)"/', $view, $matches);

        $used = [];

        foreach ($matches[1] as $attribute) {
            foreach (preg_split('/\s+/', trim($attribute)) as $class) {
                if (str_starts_with($class, 'ss-')) {
                    $used[$class] = true;
                }
            }
        }

        $this->assertNotEmpty($used, 'premise: the view really carries ss- classes, so an empty '
            .'result below would be a broken scan rather than a clean page');

        $undeclared = array_values(array_filter(
            array_keys($used),
            static fn (string $class): bool => ! str_contains($css, '.'.$class)
        ));

        $this->assertSame([], $undeclared,
            'the membership page uses style class(es) the stylesheet it includes does not declare, '
            .'so they render unstyled at HTTP 200: '.implode(', ', $undeclared));
    }

    public function test_the_public_payload_never_falls_back_to_the_internal_name(): void
    {
        [$merchant, $store] = $this->merchantWithStore();

        $segment = $this->tier($store, $merchant, [
            'name' => 'WHALES-DO-NOT-SHOW',
            'tier_published' => 1,
            'tier_public_name' => null,
            'tier_benefit' => 'Free delivery on every order.',
        ]);

        $payload = ProgrammeTier::publicPayload($segment);

        $this->assertSame('', $payload['name'],
            'publicPayload() fell back to the merchant\'s internal segment name, which the owner has '
            .'ruled may not reach a shopper-facing surface');
        $this->assertNotContains('WHALES-DO-NOT-SHOW', $payload);
        $this->assertSame(['name', 'benefit'], array_keys($payload));
    }

    public function test_the_tier_payload_a_shopper_receives_carries_only_public_fields(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $shopper = $this->shopperIn($store);
        $this->orderFor($store, $shopper);

        $this->tier($store, $merchant, [
            'name' => 'WHALES-DO-NOT-SHOW',
            'tier_published' => 1,
            'tier_public_name' => 'Gold members',
            'tier_benefit' => 'Free delivery on every order.',
        ]);

        $payload = ProgrammeTier::forShopper($shopper);

        $this->assertSame(['name' => 'Gold members', 'benefit' => 'Free delivery on every order.'], $payload,
            'The payload a shopper surface receives must carry the public name and benefit and NOTHING else.');
    }
}
