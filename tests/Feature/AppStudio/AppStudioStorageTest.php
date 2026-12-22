<?php

namespace Tests\Feature\AppStudio;

use App\Models\AppStudioAsset;
use App\Models\AppStudioExport;
use App\Models\AppStudioProject;
use App\Models\AppStudioRevision;
use App\Models\AppStudioTemplateVersion;
use App\Models\User;
use App\Services\AppStudio\AppStudioAssetService;
use App\Services\AppStudio\AppStudioProjectService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\AppStudio\ConfiguresAnApp;

/**
 * The App Builder and its disk: a row never names a file that is not there, a lost file can be sent
 * again, and one account cannot fill the host.
 */
final class AppStudioStorageTest extends SecurityTestCase
{
    use ConfiguresAnApp;
    use RefreshDatabase;

    private const ASSETS = '/api/admin/app-studio/assets';
    private const GENERATE = '/api/admin/app-studio/generate';

    private AppStudioAssetService $assets;
    private AppStudioProject $project;
    private User $merchant;
    private int $storeId;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('app_studio');
        [$merchant, $store] = $this->makeTenant();
        $this->merchant = User::find($merchant->id);
        $this->storeId = (int) $store->id;
        $projects = new AppStudioProjectService();
        $this->assets = new AppStudioAssetService($projects);
        $this->project = $projects->createForStore($this->storeId, (int) $merchant->id);
    }

    private function record(string $bytes): AppStudioAsset
    {
        return $this->assets->recordImageAsset((int) $this->project->id, $this->storeId, $bytes, 'icon.png');
    }

    /** @return array{outcome:string, code:string, message:string} the refusal of one upload through the door */
    private function refusedUpload(string $bytes): array
    {
        $r = $this->asMerchant()->post(self::ASSETS, ['kind' => 'image', 'file' => UploadedFile::fake()->createWithContent('icon.png', $bytes)]);
        $r->assertOk()->assertJsonPath('status', 0);

        return ['outcome' => $r->json('data.outcome'), 'code' => $r->json('data.code'), 'message' => $r->json('message')];
    }

    private function asMerchant()
    {
        return $this->withHeader('Authorization', 'Bearer ' . $this->merchant->createToken('auth_token')->plainTextToken);
    }

    /** The tests run as root, so a file standing where the project's folder should be is what cannot be written. */
    private function breakTheDisk(): void
    {
        $folder = "app-studio/{$this->project->id}";
        Storage::disk('app_studio')->deleteDirectory($folder);
        Storage::disk('app_studio')->put($folder, 'in the way');
    }

    private function publishTemplate(): void
    {
        AppStudioTemplateVersion::create([
            'template_id' => (string) config('app_studio.template_id'),
            'version' => 'v1',
            'status' => AppStudioTemplateVersion::STATUS_SUPPORTED,
            'tree_sha256' => str_repeat('1', 64),
            'generator_version' => 'g1',
            'released_at' => now(),
        ]);
    }

    public function test_a_lost_or_damaged_file_comes_back_when_it_is_sent_again(): void
    {
        $asset = $this->record(self::iconPng());
        foreach (['delete' => null, 'damage' => 'other bytes'] as $what => $left) {
            $disk = Storage::disk('app_studio');
            $left === null ? $disk->delete($asset->storage_path) : $disk->put($asset->storage_path, $left);

            $this->assertSame((int) $asset->id, (int) $this->record(self::iconPng())->id, $what);
            $this->assertSame($asset->sha256, hash('sha256', (string) $disk->get($asset->storage_path)), $what);
        }
        $this->assertSame(1, AppStudioAsset::where('project_id', $this->project->id)->count());
    }

    public function test_a_file_the_disk_did_not_take_leaves_no_row(): void
    {
        $this->breakTheDisk();

        $this->assertSame(
            ['outcome' => 'upload_rejected', 'code' => 'storage_unavailable', 'message' => 'The file could not be stored. Try again in a moment.'],
            $this->refusedUpload(self::iconPng())
        );
        $this->assertSame(0, AppStudioAsset::where('project_id', $this->project->id)->count());
    }

    public function test_a_build_whose_pictures_cannot_be_stored_is_refused_and_leaves_no_revision(): void
    {
        $this->publishTemplate();
        $this->configureApp($this->project, $this->storeId);
        $uploads = AppStudioAsset::where('project_id', $this->project->id)->count();
        // The uploads stay readable; the first new file meets an obstacle.
        foreach (range(0, 255) as $n) {
            $folder = "app-studio/{$this->project->id}/assets/" . sprintf('%02x', $n);
            if (! Storage::disk('app_studio')->directoryExists($folder)) {
                Storage::disk('app_studio')->put($folder, 'in the way');
            }
        }

        $this->asMerchant()->postJson(self::GENERATE)->assertOk()
            ->assertJsonPath('status', 0)
            ->assertJsonPath('data.outcome', 'generate_rejected')
            ->assertJsonPath('data.code', 'storage_unavailable');
        $this->assertSame(0, AppStudioRevision::where('project_id', $this->project->id)->count());
        $this->assertSame(0, AppStudioExport::where('project_id', $this->project->id)->count());
        $this->assertSame($uploads, AppStudioAsset::where('project_id', $this->project->id)->count());
    }

    public function test_one_project_cannot_fill_the_disk(): void
    {
        $first = self::iconPng(1);
        $second = self::iconPng(2);
        config(['app_studio.max_project_asset_bytes' => strlen($first) + strlen($second) - 1]);
        $this->record($first);
        $files = Storage::disk('app_studio')->allFiles();

        $this->assertSame(['upload_rejected', 'storage_full'], array_slice(array_values($this->refusedUpload($second)), 0, 2));
        $this->assertSame(1, AppStudioAsset::where('project_id', $this->project->id)->count());
        $this->assertSame($files, Storage::disk('app_studio')->allFiles());

        // CONTROLS: a file it already has is still accepted, and another store's room is its own.
        $this->record($first);
        [$other, $otherStore] = $this->makeTenant();
        $theirs = (new AppStudioProjectService())->createForStore((int) $otherStore->id, (int) $other->id);
        $this->assets->recordImageAsset((int) $theirs->id, (int) $otherStore->id, $second, 'icon.png');
    }

    /** Bytes are not all: thousands of tiny files are thousands of rows, each looked at by every build. */
    public function test_one_project_cannot_hold_files_without_number(): void
    {
        $this->record(self::iconPng(1));
        config(['app_studio.max_project_assets' => 1]);

        $this->assertSame('storage_full', $this->refusedUpload(self::iconPng(2))['code'] ?? null);
        $this->assertSame(1, AppStudioAsset::count());
        $this->record(self::iconPng(1)); // what is there already may be sent again
    }

    public function test_two_first_visits_at_once_make_one_project(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $theirs = null;
        AppStudioProject::creating(function (AppStudioProject $project) use (&$theirs): void {
            $theirs ??= DB::table('app_studio_projects')->insertGetId([
                'store_id' => $project->store_id, 'owner_user_id' => $project->owner_user_id, 'store_key' => 'the_other',
                'state' => $project->state, 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        $project = (new AppStudioProjectService())->createForStore((int) $store->id, (int) $merchant->id);

        $this->assertSame($theirs, (int) $project->id);
    }

    public function test_a_build_that_does_not_fit_is_refused_before_any_file_is_written(): void
    {
        $this->publishTemplate();
        $this->configureApp($this->project, $this->storeId);
        config(['app_studio.max_project_asset_bytes' => 1 + (int) AppStudioAsset::where('project_id', $this->project->id)->sum('size_bytes')]);
        $files = Storage::disk('app_studio')->allFiles();

        $this->asMerchant()->postJson(self::GENERATE)->assertOk()
            ->assertJsonPath('data.outcome', 'generate_rejected')
            ->assertJsonPath('data.code', 'storage_full');
        $this->assertSame($files, Storage::disk('app_studio')->allFiles());
        $this->assertSame(0, AppStudioRevision::where('project_id', $this->project->id)->count());
    }

    public function test_the_same_file_sent_twice_at_once_is_one_asset(): void
    {
        // The other request stores it between this one's look and its insert.
        AppStudioAsset::creating(function (AppStudioAsset $asset): void {
            if (AppStudioAsset::count() === 0) {
                DB::table('app_studio_assets')->insert(['original_name' => 'the other one'] + $asset->getAttributes());
            }
        });

        $asset = $this->record(self::iconPng());
        $this->assertSame('the other one', $asset->original_name);
        $this->assertSame(1, AppStudioAsset::count());
    }
}
