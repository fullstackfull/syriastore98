<?php

namespace Tests\Feature\AppStudio;

use App\Models\AppStudioTemplateVersion;
use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\User;
use App\Services\AppStudio\AppStudioProjectService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\AppStudio\ConfiguresAnApp;

/**
 * Phase 07 App Builder (Amendment 04, AB-04) — the App Studio admin-API doors isolate tenants and
 * refuse the token-boundary trap.
 *
 * The doors resolve the store from the authenticated principal (`AdminApiStore::forPrincipal`), never
 * from request input, so this drives all three principal kinds: a merchant's `User` token is served,
 * and a customer's and a driver's token — which both pass `custom.auth` — are refused with HTTP 200
 * `status:0` (never 401, which would force-log-out the Flutter app). A second merchant sees only its
 * own project.
 */
final class AppStudioApiDoorTest extends SecurityTestCase
{
    use ConfiguresAnApp;
    use RefreshDatabase;

    private const SHOW = '/api/admin/app-studio';
    private const CREATE = '/api/admin/app-studio/project';
    private const DRAFT = '/api/admin/app-studio/draft';
    private const ASSETS = '/api/admin/app-studio/assets';
    private const VALIDATE = '/api/admin/app-studio/validate';
    private const CAPABILITIES = '/api/admin/app-studio/capabilities';

    // A real 1x1 transparent PNG.
    private const PNG_1X1 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAAC0lEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private User $merchantA;
    private User $merchantB;
    private int $storeA;
    private int $storeB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        [$merchantA, $storeA] = $this->makeTenant();
        $this->merchantA = User::find($merchantA->id);
        $this->storeA = (int) $storeA->id;

        [$merchantB, $storeB] = $this->makeTenant();
        $this->merchantB = User::find($merchantB->id);
        $this->storeB = (int) $storeB->id;
    }

    /** A Sanctum bearer for any tokenable (User / Customer / DeliveryBoy), as `custom.auth` resolves it. */
    private function bearer(object $owner)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $owner->createToken('auth_token')->plainTextToken
        );
    }

    public function test_a_merchant_creates_and_reads_its_own_project(): void
    {
        // Before creation the read door says so rather than inventing a project.
        $this->bearer($this->merchantA)->getJson(self::SHOW)
            ->assertOk()->assertJsonPath('status', 1)->assertJsonPath('data.state', 'not_created');

        $created = $this->bearer($this->merchantA)->postJson(self::CREATE);
        $created->assertOk()->assertJsonPath('status', 1)->assertJsonPath('data.state', 'active');
        $key = $created->json('data.store_key');
        $this->assertStringStartsWith('st_', (string) $key);
        $this->assertNull($created->json('data.draft'));

        // A second create is idempotent — same key.
        $this->bearer($this->merchantA)->postJson(self::CREATE)
            ->assertOk()->assertJsonPath('data.store_key', $key);

        $this->bearer($this->merchantA)->getJson(self::SHOW)
            ->assertOk()->assertJsonPath('data.state', 'active')->assertJsonPath('data.store_key', $key);
    }

    public function test_draft_saves_read_back_and_optimistic_lock_refuses_a_stale_version(): void
    {
        $first = $this->bearer($this->merchantA)->postJson(self::DRAFT, ['form' => ['app_name' => 'Acme', 'primary_color' => '#0a7']]);
        $first->assertOk()->assertJsonPath('status', 1)->assertJsonPath('data.outcome', 'saved')
            ->assertJsonPath('data.draft.row_version', 1)->assertJsonPath('data.draft.has_configuration', true)
            // The saved secret-free config is read back so the workspace editor can prefill.
            ->assertJsonPath('data.draft.form.app_name', 'Acme')
            ->assertJsonPath('data.draft.form.primary_color', '#0a7');

        // And a fresh GET returns the same saved form (prefill on reopen).
        $this->bearer($this->merchantA)->getJson(self::SHOW)
            ->assertOk()->assertJsonPath('data.draft.form.app_name', 'Acme');

        $second = $this->bearer($this->merchantA)->postJson(self::DRAFT, ['form' => ['app_name' => 'Acme 2'], 'row_version' => 1]);
        $second->assertOk()->assertJsonPath('data.draft.row_version', 2);

        // A save carrying the now-stale version 1 is refused with a conflict, not a silent overwrite.
        $stale = $this->bearer($this->merchantA)->postJson(self::DRAFT, ['form' => ['app_name' => 'Hijack'], 'row_version' => 1]);
        $stale->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.outcome', 'conflict');
        $this->assertNotSame(401, $stale->status());
    }

    public function test_a_form_that_cannot_be_saved_is_refused_and_the_saved_one_stays(): void
    {
        $this->bearer($this->merchantA)->postJson(self::DRAFT, ['form' => ['app_name' => 'Acme']])->assertJsonPath('data.outcome', 'saved');

        foreach (['too long' => str_repeat('a', 70000), 'not text' => "\xB1\x31"] as $what => $name) {
            $this->bearer($this->merchantA)->post(self::DRAFT, ['form' => ['app_name' => $name], 'row_version' => 1])
                ->assertOk()->assertJsonPath('status', 0)
                ->assertJsonPath('data.outcome', 'save_rejected')
                ->assertJsonPath('data.code', 'form_too_long');
            $this->bearer($this->merchantA)->getJson(self::SHOW)
                ->assertJsonPath('data.draft.form.app_name', 'Acme', $what);
        }
    }

    public function test_a_second_merchant_sees_only_its_own_project(): void
    {
        $a = $this->bearer($this->merchantA)->postJson(self::CREATE)->json('data.store_key');

        // Merchant B has created nothing, so B's read is not-created — never A's project.
        $this->bearer($this->merchantB)->getJson(self::SHOW)
            ->assertOk()->assertJsonPath('status', 1)->assertJsonPath('data.state', 'not_created');

        // When B does create, it gets its OWN distinct key.
        $b = $this->bearer($this->merchantB)->postJson(self::CREATE)->json('data.store_key');
        $this->assertNotSame($a, $b, "store B received store A's project key");
    }

    /**
     * The guard-class trap's direct refutation, nailing `AdminApiStore::forPrincipal` limb 1
     * ({@see \App\Support\Api\AdminApiStore} lines 107-111): merchant A sends `?store_id=<merchant B's
     * store>` — a caller-supplied id for a store A does not own. The ownership query returns no row, so
     * limb 1 resolves `null` and SHORT-CIRCUITS — it never falls through to A's own `current_store` —
     * so A is refused `no_store`. Either way B's project is never served: the refusal carries no
     * `store_key`, and A's own key (asserted distinct) does not appear.
     */
    public function test_a_caller_supplied_foreign_store_id_cannot_widen_the_resolved_store(): void
    {
        $aKey = $this->bearer($this->merchantA)->postJson(self::CREATE)->json('data.store_key');
        $bKey = $this->bearer($this->merchantB)->postJson(self::CREATE)->json('data.store_key');
        $this->assertNotSame($aKey, $bKey);

        // A drives the read door with B's store id in the query string.
        $r = $this->bearer($this->merchantA)->getJson(self::SHOW . '?store_id=' . $this->storeB);
        $r->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.outcome', 'no_store');
        $this->assertNotSame(401, $r->status());

        // B's project — and A's own — are entirely absent from the refusal body.
        $body = $r->getContent();
        $this->assertStringNotContainsString((string) $bKey, $body, "merchant A's refusal leaked merchant B's store_key");
        $this->assertStringNotContainsString((string) $aKey, $body);
    }

    public function test_a_shoppers_token_is_refused_200_not_401(): void
    {
        $customer = Customer::create([
            'first_name' => 'Shop', 'last_name' => 'Per', 'email' => 'shopper-as@example.test',
            'password' => bcrypt('secret'), 'store_id' => $this->storeA,
        ]);
        $r = $this->bearer($customer)->getJson(self::SHOW);
        $r->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $r->status());

        // And the write doors refuse the same token.
        $this->bearer($customer)->postJson(self::CREATE)->assertOk()->assertJsonPath('data.outcome', 'not_authorised');
        $this->bearer($customer)->postJson(self::DRAFT, ['form' => []])->assertOk()->assertJsonPath('data.outcome', 'not_authorised');
    }

    public function test_a_drivers_token_is_refused_200_not_401(): void
    {
        $driver = DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver-as@example.test',
            'password' => bcrypt('secret'), 'store_id' => $this->storeA,
            'created_by' => $this->merchantA->id,
        ]);
        $r = $this->bearer($driver)->getJson(self::SHOW);
        $r->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $r->status());
    }

    public function test_an_operator_with_no_store_selected_is_refused_no_store(): void
    {
        $operator = $this->makePlatformAdmin();
        $operator->current_store = null;
        $operator->save();

        $r = $this->bearer($operator->fresh())->getJson(self::SHOW);
        $r->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.outcome', 'no_store');
        $this->assertNotSame(401, $r->status());
    }

    private function png(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('logo.png', base64_decode(self::PNG_1X1));
    }

    private function googleServices(string $appId, string $apiKey): UploadedFile
    {
        $json = json_encode([
            'project_info' => ['project_number' => '123', 'project_id' => 'demo', 'storage_bucket' => 'demo.appspot.com'],
            'client' => [[
                'client_info' => ['mobilesdk_app_id' => $appId, 'android_client_info' => ['package_name' => 'com.demo.app']],
                'api_key' => [['current_key' => $apiKey]],
            ]],
        ]);

        return UploadedFile::fake()->createWithContent('google-services.json', (string) $json);
    }

    public function test_a_merchant_uploads_an_image_and_lists_it(): void
    {
        Storage::fake('app_studio');

        $up = $this->bearer($this->merchantA)->post(self::ASSETS, ['kind' => 'image', 'file' => $this->png()]);
        $up->assertOk()->assertJsonPath('status', 1)->assertJsonPath('data.outcome', 'saved')
            ->assertJsonPath('data.asset.kind', 'image')->assertJsonPath('data.asset.media_type', 'image/png');

        $list = $this->bearer($this->merchantA)->getJson(self::ASSETS);
        $list->assertOk()->assertJsonPath('status', 1);
        $this->assertCount(1, $list->json('data.assets'));
    }

    public function test_a_firebase_client_file_is_summarised_without_its_key(): void
    {
        Storage::fake('app_studio');
        $apiKey = 'AI' . 'zaSyZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZ';

        $up = $this->bearer($this->merchantA)->post(self::ASSETS, [
            'kind' => 'firebase_android',
            'file' => $this->googleServices('1:123:android:abc', $apiKey),
        ]);
        $up->assertOk()->assertJsonPath('status', 1)->assertJsonPath('data.asset.kind', 'firebase_android')
            ->assertJsonPath('data.asset.client_app_id', '1:123:android:abc')
            ->assertJsonPath('data.asset.meta.project_id', 'demo');
        // The API key appears nowhere in the response.
        $this->assertStringNotContainsString($apiKey, $up->getContent());
    }

    public function test_a_firebase_file_with_server_credentials_is_refused(): void
    {
        Storage::fake('app_studio');
        $serviceAccount = UploadedFile::fake()->createWithContent('google-services.json', (string) json_encode([
            'type' => 'service_account',
            'private_key' => "-----BEGIN PRIV" . "ATE KEY-----\nMIIabc\n-----END PRIVATE KEY-----\n",
        ]));

        $up = $this->bearer($this->merchantA)->post(self::ASSETS, ['kind' => 'firebase_android', 'file' => $serviceAccount]);
        $up->assertOk()->assertJsonPath('status', 0)
            ->assertJsonPath('data.outcome', 'upload_rejected')
            ->assertJsonPath('data.code', 'firebase_admin_credentials_present');
        $this->assertNotSame(401, $up->status());
        // Nothing was stored.
        $this->assertSame([], Storage::disk('app_studio')->allFiles());
    }

    public function test_a_refused_upload_says_why_in_a_code_and_a_sentence(): void
    {
        Storage::fake('app_studio');
        $file = fn (string $bytes) => UploadedFile::fake()->createWithContent('a.png', $bytes);

        foreach ([
            'unknown_kind' => ['kind' => 'apk', 'file' => $file('x')],
            'image_type_unsupported' => ['kind' => 'image', 'file' => $file('GIF89a')],
            'image_file_too_big' => ['kind' => 'image', 'file' => $file(str_repeat('x', 2 * 1024 * 1024 + 1))],
            'firebase_file_too_big' => ['kind' => 'firebase_android', 'file' => $file(str_repeat('x', 256 * 1024 + 1))],
            'file_empty' => ['kind' => 'image', 'file' => $file('')],
            'no_file' => ['kind' => 'image'],
        ] as $code => $body) {
            $r = $this->bearer($this->merchantA)->post(self::ASSETS, $body);
            $r->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.outcome', 'upload_rejected')->assertJsonPath('data.code', $code);
            $this->assertStringContainsString(' ', $r->json('message'), $code);
        }
    }

    public function test_input_of_the_wrong_shape_is_refused_not_an_error(): void
    {
        Storage::fake('app_studio');
        $post = fn (array $body) => $this->bearer($this->merchantA)->post(self::ASSETS, $body)->assertOk()->assertJsonPath('status', 0);

        $post(['kind' => ['image'], 'file' => $this->png()])->assertJsonPath('data.code', 'unknown_kind');
        $post(['kind' => 'image', 'file' => 'text'])->assertJsonPath('data.code', 'no_file');
        $post(['kind' => 'image', 'file' => [$this->png()]])->assertJsonPath('data.code', 'no_file');

        // A form whose fields are lists and objects: saved as it is, read as missing text.
        $this->bearer($this->merchantA)->postJson(self::DRAFT, ['form' => [
            'app_name' => ['Acme'], 'primary_color' => ['a' => 1], 'short_description' => [[]], 'assets' => 'x', 'capabilities' => 'x',
        ]])->assertJsonPath('data.outcome', 'saved');
        $r = $this->bearer($this->merchantA)->getJson(self::VALIDATE);
        $r->assertOk()->assertJsonPath('status', 1)->assertJsonPath('data.ok', false);
        $this->assertContains('app_name_required', array_column($r->json('data.issues'), 'code'));
    }

    public function test_a_non_merchant_cannot_upload_or_list_assets(): void
    {
        Storage::fake('app_studio');
        $customer = Customer::create([
            'first_name' => 'Shop', 'last_name' => 'Per', 'email' => 'shopper-asset@example.test',
            'password' => bcrypt('secret'), 'store_id' => $this->storeA,
        ]);

        $this->bearer($customer)->post(self::ASSETS, ['kind' => 'image', 'file' => $this->png()])
            ->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.outcome', 'not_authorised');
        $this->bearer($customer)->getJson(self::ASSETS)
            ->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertSame([], Storage::disk('app_studio')->allFiles());
    }

    public function test_a_second_merchant_does_not_see_the_first_stores_assets(): void
    {
        Storage::fake('app_studio');
        $this->bearer($this->merchantA)->post(self::ASSETS, ['kind' => 'image', 'file' => $this->png()])->assertOk();

        // Merchant B has its own (empty) asset list.
        $list = $this->bearer($this->merchantB)->getJson(self::ASSETS);
        $list->assertOk()->assertJsonPath('status', 1);
        $this->assertCount(0, $list->json('data.assets'));
    }

    public function test_validate_is_labelled_simulated_and_reports_a_blocking_error(): void
    {
        // A configured-but-no-name draft: a blocking error, and clearly a simulation.
        $this->bearer($this->merchantA)->postJson(self::DRAFT, ['form' => ['primary_color' => '#0a7']]);

        $r = $this->bearer($this->merchantA)->getJson(self::VALIDATE);
        $r->assertOk()->assertJsonPath('status', 1)
            ->assertJsonPath('data.simulated', true)
            ->assertJsonPath('data.ok', false);
        $codes = array_map(fn ($i) => $i['code'], $r->json('data.issues'));
        $this->assertContains('app_name_required', $codes);
        $this->assertContains('no_app_icon', $codes);
    }

    public function test_validate_passes_a_complete_configured_draft_with_an_icon(): void
    {
        $project = (new AppStudioProjectService())->createForStore($this->storeA, (int) $this->merchantA->id);
        $this->configureApp($project, $this->storeA);

        $r = $this->bearer($this->merchantA)->getJson(self::VALIDATE);
        $r->assertOk()->assertJsonPath('data.simulated', true)->assertJsonPath('data.ok', true);
    }

    public function test_validate_reports_what_the_generator_would_refuse_once_each(): void
    {
        $this->bearer($this->merchantA)->postJson(self::DRAFT, ['form' => ['app_name' => 'Acme', 'primary_color' => '#0a7cff']]);

        $r = $this->bearer($this->merchantA)->getJson(self::VALIDATE);
        $r->assertOk()->assertJsonPath('data.ok', false);
        $pairs = array_map(static fn (array $i) => $i['code'] . '|' . $i['field'], $r->json('data.issues'));
        $this->assertSame(array_values(array_unique($pairs)), $pairs);
        foreach (['no_app_icon', 'android_application_id_required', 'ios_team_id_required'] as $code) {
            $this->assertContains($code, array_column($r->json('data.issues'), 'code'));
        }
    }

    public function test_a_non_merchant_cannot_validate(): void
    {
        $customer = Customer::create([
            'first_name' => 'Shop', 'last_name' => 'Per', 'email' => 'shopper-validate@example.test',
            'password' => bcrypt('secret'), 'store_id' => $this->storeA,
        ]);
        $driver = DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver-validate@example.test', 'password' => bcrypt('secret'),
            'type' => 'delivery boy', 'store_id' => $this->storeA, 'created_by' => $this->merchantA->id,
        ]);
        foreach ([$customer, $driver] as $other) {
            $this->bearer($other)->getJson(self::VALIDATE)
                ->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.outcome', 'not_authorised');
        }
    }

    /** Publish one supported template version carrying a capability menu, as an operator would. */
    private function publishTemplateWithCapabilities(): void
    {
        AppStudioTemplateVersion::create([
            'template_id' => (string) config('app_studio.template_id'),
            'version' => '1.0.0',
            'status' => AppStudioTemplateVersion::STATUS_SUPPORTED,
            'capabilities' => [
                ['key' => 'push_notifications', 'default' => true, 'locked' => false, 'label_en' => 'Push notifications', 'label_ar' => 'الإشعارات'],
                ['key' => 'wishlist', 'default' => false, 'locked' => false, 'label_en' => 'Wishlist', 'label_ar' => 'قائمة الرغبات'],
                ['key' => 'catalogue', 'default' => true, 'locked' => true, 'label_en' => 'Catalogue', 'label_ar' => 'الكتالوج'],
            ],
            'released_at' => now(),
        ]);
    }

    public function test_the_capability_menu_defaults_until_the_merchant_chooses(): void
    {
        $this->publishTemplateWithCapabilities();
        $this->bearer($this->merchantA)->postJson(self::CREATE)->assertOk();

        $r = $this->bearer($this->merchantA)->getJson(self::CAPABILITIES);
        $r->assertOk()->assertJsonPath('status', 1)->assertJsonPath('data.template_version', '1.0.0');

        $byKey = collect($r->json('data.capabilities'))->keyBy('key');
        $this->assertTrue($byKey['push_notifications']['selected']);
        $this->assertFalse($byKey['wishlist']['selected']);
        $this->assertTrue($byKey['catalogue']['selected']);
        // Non-secret bilingual labels travel; no key or manifest bytes.
        $this->assertSame('Wishlist', $byKey['wishlist']['label_en']);
        $this->assertSame('قائمة الرغبات', $byKey['wishlist']['label_ar']);
    }

    public function test_a_saved_choice_shows_as_selected_and_a_locked_capability_ignores_it(): void
    {
        $this->publishTemplateWithCapabilities();
        $this->bearer($this->merchantA)->postJson(self::CREATE)->assertOk();
        // The merchant saves their choices through the ordinary draft-save door (no separate write door).
        $this->bearer($this->merchantA)->postJson(self::DRAFT, ['form' => [
            'app_name' => 'Acme',
            'capabilities' => ['wishlist' => true, 'catalogue' => false],
        ]])->assertOk();

        $byKey = collect($this->bearer($this->merchantA)->getJson(self::CAPABILITIES)->json('data.capabilities'))->keyBy('key');
        $this->assertTrue($byKey['wishlist']['selected'], 'the saved choice is reflected');
        $this->assertTrue($byKey['catalogue']['selected'], 'a locked capability ignores the saved choice');
    }

    public function test_with_no_published_template_the_menu_is_empty(): void
    {
        // No template version published: nothing to toggle yet, and the door says so without erroring.
        $this->bearer($this->merchantA)->postJson(self::CREATE)->assertOk();
        $r = $this->bearer($this->merchantA)->getJson(self::CAPABILITIES);
        $r->assertOk()->assertJsonPath('status', 1)->assertJsonPath('data.template_version', null);
        $this->assertSame([], $r->json('data.capabilities'));
    }

    public function test_a_second_merchant_does_not_see_the_first_stores_capability_choices(): void
    {
        $this->publishTemplateWithCapabilities();
        $this->bearer($this->merchantA)->postJson(self::CREATE)->assertOk();
        $this->bearer($this->merchantA)->postJson(self::DRAFT, ['form' => [
            'app_name' => 'Acme', 'capabilities' => ['wishlist' => true],
        ]])->assertOk();

        // Merchant B has made no project/choice: wishlist falls back to its default (false).
        $byKey = collect($this->bearer($this->merchantB)->getJson(self::CAPABILITIES)->json('data.capabilities'))->keyBy('key');
        $this->assertFalse($byKey['wishlist']['selected'], 'B does not inherit A\'s choice');
    }

    public function test_a_non_merchant_cannot_read_the_capability_menu(): void
    {
        // The refusal is in resolve(), before any template/project lookup, so no fixture is needed —
        // and this is the FIRST authenticated call in the test, so no prior web login lingers in the
        // shared feature-test app instance (production resolves each request on a fresh instance).
        $this->publishTemplateWithCapabilities();

        $driver = DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver-caps@example.test',
            'password' => bcrypt('secret'), 'store_id' => $this->storeA,
            'created_by' => $this->merchantA->id,
        ]);
        $r = $this->bearer($driver)->getJson(self::CAPABILITIES);
        $r->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $r->status());
    }
}
