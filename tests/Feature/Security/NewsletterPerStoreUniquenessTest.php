<?php

namespace Tests\Feature\Security;

use App\Models\Customer;
use App\Models\Store;
use App\Models\User;
use App\Services\NewsletterSubscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\StripsSourceComments;

/**
 * D-27 — ONE E-MAIL ADDRESS MAY SUBSCRIBE TO TWO STORES, AND IS STILL REFUSED TWICE WITHIN ONE.
 * =================================================================================================
 *
 * All three newsletter writers validated `'email' => ['required', 'unique:newsletters']`, with no
 * tenant term. Two defects fall out of that single string:
 *
 *   THE PRODUCT ONE. A shopper who subscribed to one merchant's newsletter was refused by every
 *   other merchant on the platform, for ever. On a multi-tenant SaaS that is not a duplicate check,
 *   it is a platform-wide blocklist built out of other merchants' subscriber lists.
 *
 *   THE DISCLOSURE ONE. The message the second merchant's storefront printed is *"The email has
 *   already been taken"* — so the form answered *"is this address a subscriber somewhere else on
 *   this platform?"* to anyone who could type into a footer. The refusal is the oracle.
 *
 * `P01-LEDGER-MIG-04` named the rule and left it (*"it is in BOTH writers, and narrowing it in one
 * of them would make the two disagree about what a duplicate is"*). Ruled `D-27`: per `store_id`,
 * stated once in `App\Services\NewsletterSubscription` and used by all three.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS FILE ASSERTS, AND WHY BOTH DIRECTIONS ARE HERE
 * -------------------------------------------------------------------------------------------------
 *
 * A one-directional test of this change is worthless: deleting the rule entirely would pass
 * *"the same address subscribes to two stores"* while destroying the duplicate check the merchant's
 * own list depends on. So each endpoint is driven twice — the cross-store case must be ACCEPTED and
 * the same-store repeat must be REFUSED — and the refusal is keyed on the row count, not on a
 * status code, because `NewsletterController::store()` answers 302 either way (`->back()` with a
 * `success` or an `error` flash) and a status assertion photographs both outcomes identically.
 *
 * THE THIRD DIRECTION IS THE ONE THE RULING NAMED: the change must refuse nothing it accepted
 * before. `test_an_address_already_unique_platform_wide_still_subscribes` drives the old rule's
 * accepting case through the new one.
 *
 * AND THE STORE-LESS SUBSCRIBER IS A SEPARATE BUCKET, not a hole. `add-newsletter` records a guest
 * with `store_id` NULL, and SQL equality never matches NULL — so a predicate written
 * `where('store_id', $storeId)` with a null `$storeId` would have matched nothing and let one
 * address subscribe anonymously without limit. Asserted directly.
 */
final class NewsletterPerStoreUniquenessTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private function tenant(): Store
    {
        [, $store] = $this->makeTenant();

        return $store;
    }

    /** The storefront footer form: `POST /newsletter?<slug>` — the slug is the query-string KEY. */
    private function subscribeOnStorefront(Store $store, string $email)
    {
        return $this->post('/newsletter?' . $store->slug, ['email' => $email]);
    }

    /** The no-slug endpoint. A guest here is store-less by design. */
    private function subscribeWithNoSlug(string $email)
    {
        return $this->postJson('/add-newsletter', ['email' => $email]);
    }

    /** The Flutter/API endpoint. `custom.auth` refuses a missing bearer token before the handler. */
    private function subscribeThroughTheApi(Store $store, string $email, Customer $as)
    {
        return $this->withHeader('Authorization', 'Bearer ' . $as->createToken('app')->plainTextToken)
            ->postJson('/api/' . $store->slug . '/subscribe', ['email' => $email]);
    }

    private function shopperIn(Store $store): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'Shopper',
            'last_name' => 'One',
            'email' => 'shopper' . uniqid() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'store_id' => $store->id,
            'status' => 1,
            'billable_id' => $store->created_by,
            'billable_type' => User::class,
        ]);
    }

    private function rows(string $email): array
    {
        return DB::table('newsletters')->where('email', $email)->orderBy('id')->get()->all();
    }

    private function storeIdsFor(string $email): array
    {
        return array_map(static fn ($row) => $row->store_id === null ? null : (int) $row->store_id,
            $this->rows($email));
    }

    // =============================================================================================
    //  PREMISES
    // =============================================================================================

    /**
     * THE APPLICATION RULE IS THE ONLY CONTROL. If a unique INDEX on `email` ever appeared, the
     * widening would be silently undone at the database and every case below would pass while the
     * second store's subscriber got a 500 instead of a refusal.
     */
    #[Test]
    public function test_premise_the_table_carries_no_unique_index_on_the_address(): void
    {
        $this->assertTrue(Schema::hasTable('newsletters'));

        $uniques = collect(Schema::getIndexes('newsletters'))
            ->filter(fn ($index) => ($index['unique'] ?? false) && in_array('email', $index['columns'], true))
            ->values();

        $this->assertCount(0, $uniques,
            'a UNIQUE index now covers `newsletters.email`, so D-27 is undone at the database: the '
            . 'per-store rule would admit the second store\'s subscriber and the insert would then '
            . 'throw. Per-store uniqueness needs a composite (`store_id`, `email`) index or none.');
    }

    /** The old rule string must not come back at any of the three sites. */
    #[Test]
    public function test_premise_no_writer_validates_platform_wide_uniqueness_any_more(): void
    {
        foreach ([
            'app/Http/Controllers/NewsletterController.php',
            'app/Http/Controllers/AccountProfileController.php',
            'app/Http/Controllers/Api/ApiController.php',
        ] as $file) {
            $this->assertStringNotContainsString(
                'unique:newsletters',
                $this->sourceWithoutComments(base_path($file)),
                $file . ' validates `unique:newsletters` again — a PLATFORM-WIDE duplicate check, '
                . 'which D-27 replaced because it refused one merchant\'s subscriber on the strength '
                . 'of another merchant\'s list. Comments are stripped before this assertion: the '
                . 'prose in these files about the rule they used to carry must not satisfy or break '
                . 'it.'
            );
        }
    }

    // =============================================================================================
    //  THE RULING: ACCEPTED ACROSS STORES
    // =============================================================================================

    #[Test]
    public function test_one_address_subscribes_to_two_stores_on_the_storefront(): void
    {
        $a = $this->tenant();
        $b = $this->tenant();
        $email = 'shared-' . uniqid() . '@example.test';

        $this->subscribeOnStorefront($a, $email);
        $this->subscribeOnStorefront($b, $email);

        $this->assertSame([(int) $a->id, (int) $b->id], $this->storeIdsFor($email),
            'the same address could not subscribe to two stores. Before D-27 the second store\'s form '
            . 'answered "The email has already been taken" — a refusal built out of a DIFFERENT '
            . 'merchant\'s subscriber list, which is both a product defect and a cross-tenant '
            . 'disclosure.');
    }

    #[Test]
    public function test_one_address_subscribes_to_two_stores_through_the_api(): void
    {
        $a = $this->tenant();
        $b = $this->tenant();
        $shopper = $this->shopperIn($a);
        $email = 'api-shared-' . uniqid() . '@example.test';

        $first = $this->subscribeThroughTheApi($a, $email, $shopper);
        $second = $this->subscribeThroughTheApi($b, $email, $shopper);

        $this->assertSame(200, $first->getStatusCode());
        $this->assertSame(200, $second->getStatusCode(),
            'the API answered a non-200. `ApiResponser::error()` is itself a 200 by default, so this '
            . 'is a different failure — and a new 401 on an API path force-logs-out the shipped app.');
        $this->assertSame([(int) $a->id, (int) $b->id], $this->storeIdsFor($email),
            'the API refused the second store. Both legs were driven with the SAME customer token, so '
            . 'the only thing that differs is the route slug — which is where the store comes from.');
    }

    // =============================================================================================
    //  THE OTHER DIRECTION: STILL REFUSED WITHIN ONE STORE
    // =============================================================================================

    #[Test]
    public function test_the_same_address_is_still_refused_twice_in_one_store(): void
    {
        $store = $this->tenant();
        $email = 'repeat-' . uniqid() . '@example.test';

        $this->subscribeOnStorefront($store, $email);
        $response = $this->subscribeOnStorefront($store, $email);

        $this->assertCount(1, $this->rows($email),
            'the duplicate check is gone, not narrowed. One merchant\'s list now accumulates the same '
            . 'address without limit — which is what deleting the rule outright would look like, and '
            . 'is why this case exists beside the cross-store one.');
        $response->assertSessionHas('error');
    }

    #[Test]
    public function test_the_api_still_refuses_the_same_address_twice_in_one_store(): void
    {
        $store = $this->tenant();
        $shopper = $this->shopperIn($store);
        $email = 'api-repeat-' . uniqid() . '@example.test';

        $this->subscribeThroughTheApi($store, $email, $shopper);
        $this->subscribeThroughTheApi($store, $email, $shopper);

        $this->assertCount(1, $this->rows($email),
            'the API accepted the same address twice for one store.');
    }

    /**
     * THE NULL BUCKET. `add-newsletter` has no slug, so a guest is recorded against NO store; SQL
     * equality never matches NULL, so this is the case a `where('store_id', $storeId)` predicate
     * gets wrong while every other case above passes.
     */
    #[Test]
    public function test_the_store_less_endpoint_still_refuses_a_repeat(): void
    {
        $email = 'guest-' . uniqid() . '@example.test';

        $this->subscribeWithNoSlug($email);
        $second = $this->subscribeWithNoSlug($email);

        $this->assertSame([null], $this->storeIdsFor($email),
            'the anonymous repeat was recorded. `store_id` is NULL for a guest here and `= NULL` '
            . 'matches nothing, so a predicate built with `where()` rather than `whereNull()` lets '
            . 'one address subscribe anonymously without limit.');
        $this->assertSame('error', $second->json('status'));
    }

    // =============================================================================================
    //  THE RULING'S SECOND CONDITION: IT WIDENS AND REFUSES NOTHING IT ACCEPTED BEFORE
    // =============================================================================================

    #[Test]
    public function test_an_address_already_unique_platform_wide_still_subscribes(): void
    {
        $store = $this->tenant();
        $email = 'fresh-' . uniqid() . '@example.test';

        $this->subscribeOnStorefront($store, $email);

        $this->assertSame([(int) $store->id], $this->storeIdsFor($email),
            'an address that no row anywhere held — the case the OLD platform-wide rule accepted — '
            . 'is now refused. D-27 widens what is accepted; it must refuse nothing it accepted '
            . 'before.');
    }

    /**
     * A guest subscription and a store's subscription coexist. Under the old rule whichever came
     * first blocked the other; the guest row is also the one an existing production row looks like,
     * since `store_id` was never written by this endpoint until `P01-LEDGER-MIG-04`.
     */
    #[Test]
    public function test_a_store_less_row_does_not_block_a_store_and_the_reverse(): void
    {
        $store = $this->tenant();
        $first = 'both-ways-a-' . uniqid() . '@example.test';
        $second = 'both-ways-b-' . uniqid() . '@example.test';

        $this->subscribeWithNoSlug($first);
        $this->subscribeOnStorefront($store, $first);

        $this->subscribeOnStorefront($store, $second);
        $this->subscribeWithNoSlug($second);

        $this->assertSame([null, (int) $store->id], $this->storeIdsFor($first),
            'a store-less row blocked a store subscription for the same address.');
        $this->assertSame([(int) $store->id, null], $this->storeIdsFor($second),
            'a store row blocked a store-less subscription for the same address. This is the shape of '
            . 'every pre-existing production row, whose `store_id` is NULL because this endpoint never '
            . 'wrote one.');
    }

    // =============================================================================================
    //  THE RULE ITSELF
    // =============================================================================================

    #[Test]
    public function test_the_rule_takes_its_store_from_the_shopper_and_never_from_input(): void
    {
        $store = $this->tenant();
        $shopper = $this->shopperIn($store);

        $this->assertSame((int) $store->id, NewsletterSubscription::shopperStoreId($shopper));
        $this->assertNull(NewsletterSubscription::shopperStoreId(null),
            'a guest resolved a store.');
        $this->assertNull(NewsletterSubscription::shopperStoreId($this->makeMerchant()),
            'a MERCHANT holding a panel session resolved a store. `add-newsletter` carries no gate, '
            . 'so that principal does reach the handler, and they are not a customer of any store.');

        // A mis-resolved zero must not become a bucket of its own, and must not be read as a store.
        $this->assertSame(
            (string) NewsletterSubscription::uniqueEmailRule(null),
            (string) NewsletterSubscription::uniqueEmailRule(0),
            'store id 0 is treated as a store rather than as "no store".'
        );
        $this->assertStringContainsString('store_id,"NULL"',
            (string) NewsletterSubscription::uniqueEmailRule(null),
            'the store-less rule does not test `store_id IS NULL`.');
        $this->assertStringContainsString('store_id,"' . $store->id . '"',
            (string) NewsletterSubscription::uniqueEmailRule((int) $store->id),
            'the rule does not carry the store predicate at all — so it is platform-wide again.');
    }
}
