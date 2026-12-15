<?php

namespace Tests\Feature\Commerce;

use App\Models\ProductBrand;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * P02-K8 — THE ONE REFUSAL A MERCHANT CAN ACT ON WAS DELIVERED AS THE WORD "fail".
 * =================================================================================================
 *
 * `Api\DashboardController::AddProductBrand()` and `UpdateProductBrand()` charge a brand logo
 * against the owner's plan storage quota. Over quota, `Utility::updateStorageLimit()` returns the
 * translated sentence *"Plan storage limit is over so please upgrade the plan."* — not a code — and
 * both handlers answered it under `result`. The upload-failure branch beside it did the same under
 * `msg`.
 *
 * WHY THAT IS NOT MERELY UNTIDY. `ApiResponser::error($data, $message = 'fail')` puts the handler's
 * array under `data` and its own second argument at the TOP level:
 *
 *     {"status":0,"message":"fail","data":{"result":"Plan storage limit is over ..."}}
 *
 * The shipped Flutter app's `apiMessage()` (`lib/network/result.dart`) reads `data.message` first
 * and a top-level `message` second, so it skipped the sentence that was present and returned the
 * framework's placeholder. A merchant who had filled their plan was shown **"fail"**. Its
 * `fallback` argument could never run, because a top-level `message` is always there.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THESE CASES PIN, AND IN WHICH DIRECTION
 * -------------------------------------------------------------------------------------------------
 *
 *   PRESENCE — `data.message` carries the real sentence on both writers. This is the half a client
 *   renders, so it is asserted on the SENTENCE and not on the status: `error()` answers HTTP 200
 *   with `status: 0`, so a status code cannot tell admission from refusal here, and the plan
 *   sentence is a signature `Utility::updateStorageLimit()` alone emits — which is how these cases
 *   prove they reached the quota branch rather than the validator or a gate above it.
 *
 *   ADDITIVITY — `result` still carries exactly what it carried. Adding a key cannot break a named
 *   key reader; removing or renaming one is a public API compatibility change and an owner
 *   escalation (CLAUDE.md section 2). A future "tidy-up" that replaces `result` with `message`
 *   instead of adding it would pass the presence half and fail here.
 *
 *   NOT A 401 — the shipped app force-clears its session on any 401, so a new 401 on a path it
 *   calls signs the merchant out mid-task. Asserted on both writers.
 *
 *   NOTHING IS WRITTEN — the control that the refusal is a refusal. A brand row created despite
 *   the quota refusal would make the message cosmetic.
 */
class BrandLogoRefusalNamesItsReasonTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const ADD = '/api/admin/addproductbrand';

    private const UPDATE = '/api/admin/updateproductbrand';

    /**
     * The sentence `Utility::updateStorageLimit()` returns, as it returns it. Quoted rather than
     * re-derived: this is the string the merchant reads, so a test that rebuilt it from the same
     * `__()` call would pass if both moved together and tell a reader nothing.
     */
    private const QUOTA_SENTENCE = 'Plan storage limit is over so please upgrade the plan.';

    /*
    |--------------------------------------------------------------------------
    | The sentence reaches the key a client reads
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function test_the_create_doors_quota_refusal_names_its_reason_where_a_client_reads_it(): void
    {
        [$merchant, $store] = $this->tenantOutOfStorage('Create Product Brand');

        $response = $this->asUser($merchant)->postJson(self::ADD, [
            'store_id' => $store->id,
            'name' => 'Over Quota Brand',
            'status' => 1,
            'logo' => UploadedFile::fake()->image('logo.png'),
        ]);

        $body = $response->json();

        $this->assertSame(0, $body['status'] ?? null,
            'premise: the quota branch is a refusal, so `status` is 0.');

        $this->assertSame(self::QUOTA_SENTENCE, $body['data']['message'] ?? null,
            'the storage-quota refusal does not name its reason under `data.message`, which is the '
            . 'key the shipped app reads FIRST. Without it `apiMessage()` falls through to the '
            . 'top-level `message`, which `ApiResponser::error()` always sets to "fail" -- so the '
            . 'merchant is shown the word "fail" for the one refusal they can act on.');
    }

    #[Test]
    public function test_the_update_doors_quota_refusal_names_its_reason_where_a_client_reads_it(): void
    {
        [$merchant, $store] = $this->tenantOutOfStorage('Edit Product Brand');
        $brand = $this->brandIn($store);

        $response = $this->asUser($merchant)->postJson(self::UPDATE, [
            'store_id' => $store->id,
            'productbrand_id' => $brand->id,
            'name' => 'Renamed Brand',
            'status' => 1,
            'logo' => UploadedFile::fake()->image('logo.png'),
        ]);

        $body = $response->json();

        $this->assertSame(0, $body['status'] ?? null,
            'premise: the quota branch is a refusal, so `status` is 0.');

        $this->assertSame(self::QUOTA_SENTENCE, $body['data']['message'] ?? null,
            'the update twin refuses without naming its reason under `data.message`. The two '
            . 'writers share this branch; fixing one and not the other is how a client learns to '
            . 'trust a key that is only sometimes there.');
    }

    /*
    |--------------------------------------------------------------------------
    | And the key that was already there still is
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function test_the_legacy_key_is_untouched_on_both_writers(): void
    {
        foreach ([
            [self::ADD, 'Create Product Brand', false],
            [self::UPDATE, 'Edit Product Brand', true],
        ] as [$uri, $permission, $needsBrand]) {
            [$merchant, $store] = $this->tenantOutOfStorage($permission);

            $payload = [
                'store_id' => $store->id,
                'name' => 'Over Quota Brand',
                'status' => 1,
                'logo' => UploadedFile::fake()->image('logo.png'),
            ];

            if ($needsBrand) {
                $payload['productbrand_id'] = $this->brandIn($store)->id;
            }

            $data = $this->asUser($merchant)->postJson($uri, $payload)->json('data');

            $this->assertSame(self::QUOTA_SENTENCE, $data['result'] ?? null, sprintf(
                '`%s` no longer answers `result`. The new `message` key was added BESIDE it, not '
                . 'in place of it: removing a key a consumer may read is a public API '
                . 'compatibility change and therefore an owner escalation, and the shipped client '
                . 'cannot be redeployed alongside the server.',
                $uri
            ));

            $this->assertSame($data['message'] ?? null, $data['result'] ?? null,
                'the two keys have drifted apart. They carry the same sentence by construction; if '
                . 'they ever differ, one of them is stale and a reader cannot tell which.');
        }
    }

    /*
    |--------------------------------------------------------------------------
    | The refusal is a refusal, and it is not a 401
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function test_the_quota_refusal_writes_no_brand_and_answers_no_401(): void
    {
        [$merchant, $store] = $this->tenantOutOfStorage('Create Product Brand');

        $before = DB::table('product_brands')->where('store_id', $store->id)->count();

        $response = $this->asUser($merchant)->postJson(self::ADD, [
            'store_id' => $store->id,
            'name' => 'Over Quota Brand',
            'status' => 1,
            'logo' => UploadedFile::fake()->image('logo.png'),
        ]);

        $this->assertNotSame(401, $response->getStatusCode(),
            'a 401 here force-clears the shipped app\'s session, signing the merchant out of the '
            . 'whole app because their plan is full.');

        /* The TABLE, not an Eloquent read: `ProductBrand` is `Cachable`, so an instance read could
           answer from the cache rather than from the row this case is about. */
        $this->assertSame($before, DB::table('product_brands')->where('store_id', $store->id)->count(),
            'the quota refusal still wrote the brand, which makes the message cosmetic.');
    }

    /*
    |--------------------------------------------------------------------------
    | CONTROL: the sentence is conditional on the quota, not on the door
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function test_a_merchant_inside_their_quota_is_not_told_their_plan_is_full(): void
    {
        [$merchant, $store] = $this->tenantOutOfStorage('Create Product Brand', planStorage: '10000');

        $data = (array) $this->asUser($merchant)->postJson(self::ADD, [
            'store_id' => $store->id,
            'name' => 'Within Quota Brand',
            'status' => 1,
            'logo' => UploadedFile::fake()->image('logo.png'),
        ])->json('data');

        $this->assertNotSame(self::QUOTA_SENTENCE, $data['message'] ?? null,
            'CONTROL: a merchant with room left is told their plan is full, so the cases above are '
            . 'measuring the door rather than the quota.');

        /*
         * AND WHAT THIS CONTROL DOES *NOT* CLAIM, said rather than left to a reader. Past the quota
         * check the handler runs `Utility::upload_file()` for real, whose outcome depends on the
         * configured storage disk rather than on anything this case sets up -- so the assertion
         * above is deliberately the ABSENCE of the quota sentence and not the presence of a
         * success. It is still the control the others need: it proves the sentence is conditional
         * on the quota and not on the door. Measured after a run of this file: no upload is left
         * under `storage/app` or `public/uploads`, so it writes nothing into the tree either way.
         */
        $this->assertNotSame(1, $this->asUser($merchant)->postJson(self::ADD, [
            'store_id' => $store->id,
            'name' => 'Within Quota Brand',
            'status' => 1,
        ])->json('status'),
            'premise: the door admitted a brand with NO logo at all, so `logo` is no longer '
            . 'required and the whole multipart half of this file is testing a rule that is gone.');
    }

    /*
    |--------------------------------------------------------------------------
    | Fixtures
    |--------------------------------------------------------------------------
    */

    /**
     * A merchant whose consumed storage already exceeds their plan's ceiling.
     *
     * `users.storage_limit` holds CONSUMED mebibytes (`App\Support\Storage\StorageUsage`), and
     * `Utility::updateStorageLimit()` refuses when `plan.storage_limit <= consumed + file`. A plan
     * of `-1` means unlimited and is explicitly excluded there, so the figures are both finite.
     *
     * @return array{0: User, 1: Store}
     */
    private function tenantOutOfStorage(string $permission, string $planStorage = '1'): array
    {
        [$merchant, $store] = $this->makeTenant();

        /* Laratrust, not spatie: `permissions_as_gates` is false, so a Gate grant is invisible to
           the `isAbleTo()` limb inside `callerMayActInStore()`. */
        $this->grantPermission(User::findOrFail($merchant->id), $permission);

        $merchant = User::findOrFail($merchant->id);
        $merchant->plan_id = DB::table('plans')->insertGetId([
            'name' => 'k-parity-plan-' . $this->uniqueFixtureRef(),
            'price' => 0,
            'themes' => '[]',
            'max_products' => 1000,
            'storage_limit' => $planStorage,
            'shipping_method' => 'off',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $merchant->storage_limit = $planStorage === '1' ? 5000 : 0;
        $merchant->save();

        return [User::findOrFail($merchant->id), $store];
    }

    private function brandIn(Store $store): ProductBrand
    {
        $brand = new ProductBrand();
        $brand->name = 'Existing Brand ' . $this->uniqueFixtureRef();
        $brand->slug = 'existing-brand-' . $this->uniqueFixtureRef();
        $brand->logo = 'uploads/' . $store->id . '/existing.png';
        $brand->status = 1;
        $brand->is_popular = 0;
        $brand->store_id = $store->id;
        $brand->created_by = $store->created_by;
        $brand->save();

        return $brand;
    }

    private function asUser(User $user)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $user->createToken('auth_token')->plainTextToken
        );
    }
}
