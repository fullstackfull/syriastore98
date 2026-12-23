<?php

namespace Tests\Feature\AppStudio;

use App\Models\AppStudioAsset;
use App\Services\AppStudio\AppStudioAssetService;
use App\Services\AppStudio\AppStudioProjectService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Security\SecurityTestCase;

/**
 * Phase 07 App Builder (Amendment 04, AB-03 slice 2b) — content-addressed assets isolate tenants, refuse
 * Firebase server credentials, and never leak a client API key.
 *
 * Proven here: an image is stored once per project and content-addressed; a non-image is refused; a
 * Firebase client file is summarised without its API key; a file carrying server-side credentials is
 * refused with its bytes discarded; the same Firebase app registered by a second store is refused
 * generically (D-019); and store B can neither record nor list assets in store A's project. The blob
 * store is faked so the test never writes to the real private disk.
 */
final class AppStudioAssetTenancyTest extends SecurityTestCase
{
    use RefreshDatabase;

    // A real 1x1 transparent PNG.
    private const PNG_1X1 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAAC0lEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private AppStudioAssetService $assets;
    private AppStudioProjectService $projects;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('app_studio');
        $this->projects = new AppStudioProjectService();
        $this->assets = new AppStudioAssetService($this->projects);
    }

    private function statusOf(callable $fn): int
    {
        try {
            $fn();
        } catch (HttpException $e) {
            return $e->getStatusCode();
        }

        return 0;
    }

    private function png(): string
    {
        return base64_decode(self::PNG_1X1);
    }

    private function googleServices(string $appId = '1:123456789:android:abc123', string $apiKey = 'AI' . 'zaSyAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'): string
    {
        return json_encode([
            'project_info' => [
                'project_number' => '123456789',
                'project_id' => 'demo-proj',
                'storage_bucket' => 'demo-proj.appspot.com',
            ],
            'client' => [[
                'client_info' => [
                    'mobilesdk_app_id' => $appId,
                    'android_client_info' => ['package_name' => 'com.example.app'],
                ],
                'api_key' => [['current_key' => $apiKey]],
            ]],
        ]);
    }

    public function test_an_image_is_stored_once_per_project_and_content_addressed(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $project = $this->projects->createForStore((int) $store->id, (int) $merchant->id);

        $asset = $this->assets->recordImageAsset((int) $project->id, (int) $store->id, $this->png(), 'logo.png', (int) $merchant->id);

        $this->assertSame(AppStudioAsset::KIND_IMAGE, $asset->kind);
        $this->assertSame('image/png', $asset->media_type);
        $this->assertSame(1, (int) $asset->width);
        $this->assertSame(1, (int) $asset->height);
        $this->assertSame('logo.png', $asset->original_name);
        $this->assertStringStartsWith("app-studio/{$project->id}/assets/", $asset->storage_path);
        Storage::disk('app_studio')->assertExists($asset->storage_path);

        // The same bytes a second time return the SAME asset (content addressing), not a duplicate.
        $again = $this->assets->recordImageAsset((int) $project->id, (int) $store->id, $this->png(), 'logo-copy.png', (int) $merchant->id);
        $this->assertSame($asset->id, $again->id);
        $this->assertSame(1, AppStudioAsset::where('project_id', $project->id)->count());
    }

    public function test_a_non_image_is_refused_by_byte_sniff(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $project = $this->projects->createForStore((int) $store->id, (int) $merchant->id);

        $this->assertSame(422, $this->statusOf(fn () => $this->assets->recordImageAsset((int) $project->id, (int) $store->id, 'GIF89a not really', 'evil.png')));
        $this->assertSame(0, AppStudioAsset::where('project_id', $project->id)->count());
    }

    public function test_a_firebase_client_file_is_summarised_without_its_api_key(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $project = $this->projects->createForStore((int) $store->id, (int) $merchant->id);

        $apiKey = 'AI' . 'zaSyZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZ';
        $asset = $this->assets->recordFirebaseAsset((int) $project->id, (int) $store->id, AppStudioAsset::KIND_FIREBASE_ANDROID, $this->googleServices('1:123456789:android:abc123', $apiKey), 'google-services.json', (int) $merchant->id);

        $this->assertSame('1:123456789:android:abc123', $asset->client_app_id);
        $this->assertSame('demo-proj', $asset->meta['project_id']);
        $this->assertSame('com.example.app', $asset->meta['application_id']);

        // The API key appears NOWHERE in the stored row.
        $this->assertStringNotContainsString($apiKey, json_encode($asset->getAttributes()), 'a Firebase API key was persisted on the asset row.');
    }

    public function test_a_file_carrying_server_credentials_is_refused_and_nothing_is_stored(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $project = $this->projects->createForStore((int) $store->id, (int) $merchant->id);

        $serviceAccount = json_encode([
            'type' => 'service_account',
            'project_id' => 'demo-proj',
            'private_key_id' => 'deadbeef',
            'private_key' => "-----BEGIN PRIV" . "ATE KEY-----\nMIIabc\n-----END PRIVATE KEY-----\n",
            'client_email' => 'x@demo-proj.iam.gserviceaccount.com',
        ]);

        $status = $this->statusOf(fn () => $this->assets->recordFirebaseAsset((int) $project->id, (int) $store->id, AppStudioAsset::KIND_FIREBASE_ANDROID, $serviceAccount, 'google-services.json'));
        $this->assertSame(422, $status);
        $this->assertSame(0, AppStudioAsset::where('project_id', $project->id)->count(), 'a server-credential file was stored.');
        // Nothing reached the disk either.
        $this->assertSame([], Storage::disk('app_studio')->allFiles());
    }

    public function test_the_same_firebase_app_registered_by_two_stores_is_refused_generically(): void
    {
        [$merchantA, $storeA] = $this->makeTenant();
        [$merchantB, $storeB] = $this->makeTenant();
        $projectA = $this->projects->createForStore((int) $storeA->id, (int) $merchantA->id);
        $projectB = $this->projects->createForStore((int) $storeB->id, (int) $merchantB->id);

        $appId = '1:999:android:shared';
        $this->assets->recordFirebaseAsset((int) $projectA->id, (int) $storeA->id, AppStudioAsset::KIND_FIREBASE_ANDROID, $this->googleServices($appId), 'google-services.json', (int) $merchantA->id);

        // Store B registering the SAME Firebase app id is refused (D-019) — a 409, not store A's name.
        $this->assertSame(409, $this->statusOf(fn () => $this->assets->recordFirebaseAsset((int) $projectB->id, (int) $storeB->id, AppStudioAsset::KIND_FIREBASE_ANDROID, $this->googleServices($appId), 'google-services.json', (int) $merchantB->id)));
    }

    public function test_a_store_cannot_record_or_list_assets_in_another_stores_project(): void
    {
        [$merchantA, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();
        $projectA = $this->projects->createForStore((int) $storeA->id, (int) $merchantA->id);

        $this->assets->recordImageAsset((int) $projectA->id, (int) $storeA->id, $this->png(), 'logo.png', (int) $merchantA->id);

        // Store B cannot write into store A's project, nor list its assets.
        $this->assertSame(403, $this->statusOf(fn () => $this->assets->recordImageAsset((int) $projectA->id, (int) $storeB->id, $this->png(), 'hijack.png')));
        $this->assertSame(403, $this->statusOf(fn () => $this->assets->assetsForStore((int) $projectA->id, (int) $storeB->id)));

        // The owner lists exactly its own one asset.
        $this->assertCount(1, $this->assets->assetsForStore((int) $projectA->id, (int) $storeA->id));
    }

    public function test_an_asset_refuses_mutation_and_deletion(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $project = $this->projects->createForStore((int) $store->id, (int) $merchant->id);
        $asset = $this->assets->recordImageAsset((int) $project->id, (int) $store->id, $this->png(), 'logo.png', (int) $merchant->id);

        $reloaded = AppStudioAsset::find($asset->id);
        $reloaded->original_name = 'tampered.png';
        $threw = false;
        try {
            $reloaded->save();
        } catch (RuntimeException $e) {
            $threw = true;
        }
        $this->assertTrue($threw, 'an asset accepted an update (I-5 violated).');

        $threwDelete = false;
        try {
            AppStudioAsset::find($asset->id)->delete();
        } catch (RuntimeException $e) {
            $threwDelete = true;
        }
        $this->assertTrue($threwDelete, 'an asset accepted a delete (I-5 violated).');
    }
}
