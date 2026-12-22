<?php

namespace Tests\Feature\AppStudio;

use App\Models\AppStudioAsset;
use App\Models\AppStudioProject;
use App\Models\AppStudioRevision;
use App\Models\Setting;
use App\Services\AppStudio\AppStudioArtworkBuilder;
use App\Services\AppStudio\AppStudioAssetService;
use App\Services\AppStudio\AppStudioConfigurationIncomplete;
use App\Services\AppStudio\AppStudioManifestCompiler;
use App\Services\AppStudio\AppStudioProjectService;
use App\Support\Money\OrderCurrencyStamp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\AppStudio\ConfiguresAnApp;

/**
 * R07: a revision is something the generator can build. Until 2026-12-22 the raw form was frozen as the
 * manifest and no file was ever bound to it, so every real generation would have been refused; the
 * faked generator in the other tests could not show that. `verify-app-studio-real-generation.php` runs
 * the real one.
 */
final class AppStudioBuildableRevisionTest extends SecurityTestCase
{
    use ConfiguresAnApp;
    use RefreshDatabase;

    private AppStudioProjectService $projects;
    private AppStudioProject $project;
    private int $storeId;
    /** @var array<string,AppStudioAsset> */
    private array $uploads;

    protected function setUp(): void
    {
        parent::setUp();
        $this->projects = new AppStudioProjectService();
        [$merchant, $store] = $this->makeTenant();
        $this->storeId = (int) $store->id;
        $this->project = $this->projects->createForStore($this->storeId, (int) $merchant->id);
        $this->uploads = $this->configureApp($this->project, $this->storeId);
    }

    private function freeze(): AppStudioRevision
    {
        return $this->projects->freezeRevisionForStore((int) $this->project->id, $this->storeId);
    }

    private function bindings(AppStudioRevision $revision)
    {
        return DB::table('app_studio_revision_assets')
            ->join('app_studio_assets', 'app_studio_assets.id', '=', 'app_studio_revision_assets.asset_id')
            ->where('revision_id', $revision->id)
            ->get(['slot', 'asset_id', 'bundle_path', 'storage_path', 'sha256', 'project_id', 'kind']);
    }

    /** @return array<int,string> */
    private function refusal(array $form): array
    {
        $current = (int) DB::table('app_studio_drafts')->where('project_id', $this->project->id)->value('row_version');
        $this->projects->saveDraft((int) $this->project->id, $this->storeId, $form, $current);
        try {
            $this->freeze();
        } catch (AppStudioConfigurationIncomplete $e) {
            return array_column(array_filter($e->issues, static fn (array $i) => $i['severity'] === 'error'), 'code');
        }

        return [];
    }

    public function test_the_manifest_is_the_generators_schema_and_every_file_it_names_is_bound(): void
    {
        $revision = $this->freeze();
        $manifest = json_decode((string) $revision->manifest_json, true);

        $this->assertSame(1, $manifest['schema_version']);
        $this->assertSame(1, (int) $revision->manifest_schema_version);

        $files = $this->bindings($revision)->whereNotNull('bundle_path');
        $named = [];
        array_walk_recursive($manifest, function ($value) use (&$named) {
            if (is_string($value) && preg_match('#^(branding|firebase)/.+\.[a-z]+$#', $value)) {
                $named[] = $value;
            }
        });
        $this->assertNotEmpty($named);
        $this->assertSame([], array_values(array_diff($named, $files->pluck('bundle_path')->all())));
        // More than the two uploads passed through: the sizes really were made.
        $this->assertGreaterThan(40, $files->count());

        foreach ($files as $file) {
            $this->assertSame($file->sha256, hash('sha256', (string) Storage::disk('app_studio')->get($file->storage_path)));
            $this->assertSame((int) $this->project->id, (int) $file->project_id);
        }
    }

    public function test_generated_files_are_not_offered_back_as_uploads(): void
    {
        $this->freeze();

        $listed = (new AppStudioAssetService($this->projects))->assetsForStore((int) $this->project->id, $this->storeId);
        $this->assertCount(4, $listed);
        $this->assertNotContains(AppStudioAsset::KIND_DERIVED, collect($listed)->pluck('kind')->all());
        $this->assertGreaterThan(0, AppStudioAsset::where('kind', AppStudioAsset::KIND_DERIVED)->count());
    }

    public function test_an_unchanged_draft_reuses_its_revision_and_new_artwork_does_not(): void
    {
        $ensure = fn () => $this->projects->ensureRevisionForStore((int) $this->project->id, $this->storeId);
        $first = $ensure();
        $this->assertSame((int) $first->id, (int) $ensure()->id);

        // The form is the same; only the newest uploaded icon differs, and that is a different app.
        (new AppStudioAssetService($this->projects))->recordImageAsset((int) $this->project->id, $this->storeId, self::iconPng(99), 'icon2.png');
        $second = $ensure();
        $this->assertNotSame((int) $first->id, (int) $second->id);
        $this->assertNotSame($first->asset_set_sha256, $second->asset_set_sha256);
    }

    public function test_another_stores_upload_is_not_usable_by_its_id(): void
    {
        [$other, $otherStore] = $this->makeTenant();
        $theirs = $this->projects->createForStore((int) $otherStore->id, (int) $other->id);
        $foreign = (new AppStudioAssetService($this->projects))->recordImageAsset((int) $theirs->id, (int) $otherStore->id, self::iconPng(7), 'icon.png');

        $this->assertContains('asset_unavailable', $this->refusal($this->completeForm(['assets' => ['app_icon' => (int) $foreign->id]])));
        // CONTROL: the same form naming this store's own icon is accepted.
        $this->assertSame([], $this->refusal($this->completeForm(['assets' => [
            'app_icon' => (int) $this->uploads['app_icon']->id,
            'app_logo' => (int) $this->uploads['app_logo']->id,
        ]])));
    }

    public function test_a_file_of_another_kind_is_not_usable_by_its_id(): void
    {
        $this->freeze();
        $derived = AppStudioAsset::where('project_id', $this->project->id)->where('kind', AppStudioAsset::KIND_DERIVED)->first();

        // The compiler is asked directly, with the generated file among what it is given: it must not
        // depend on the caller having left such files out.
        foreach (['app_icon' => $derived, 'app_logo' => $this->uploads['firebase_ios'], 'firebase_ios' => $this->uploads['app_icon']] as $slot => $file) {
            $compiled = (new AppStudioManifestCompiler())->compile(
                $this->completeForm(['assets' => [$slot => (int) $file->id]]),
                $this->project,
                [...array_values($this->uploads), $derived],
                1
            );
            $this->assertContains(['code' => 'asset_unavailable', 'field' => $slot, 'severity' => 'error'], $compiled['issues'], $slot);
        }
    }

    public function test_each_thing_the_generator_refuses_is_named_before_a_build_is_queued(): void
    {
        $logo = ['app_logo' => (int) $this->uploads['app_logo']->id];
        foreach ([
            'app_name_required' => ['app_name' => ''],
            'primary_color_invalid' => ['primary_color' => 'blue'],
            'android_application_id_invalid' => ['android_application_id' => 'Not An Id'],
            'version_invalid' => ['version' => 'one'],
            'build_number_invalid' => ['build_number' => 0],
            'firebase_app_mismatch' => ['android_application_id' => 'test.other.shop'],
        ] as $code => $change) {
            $this->assertContains($code, $this->refusal($this->completeForm($change + ['assets' => $logo])), $code);
        }
        $this->assertSame(0, AppStudioRevision::where('project_id', $this->project->id)->count());

        // What the generator counts and refuses in text: an emoji is two characters, and a build tool
        // would replace $(...) and ${...}.
        foreach ([
            'app_name_long' => ['app_name' => str_repeat("\u{1F600}", 16)],
            'app_name_invalid' => ['app_name' => 'Shop // now'],
            'slogan_invalid' => ['slogan' => 'only ${today}'],
            'short_description_invalid' => ['short_description' => 'see $(HOME)'],
            'provisioning_profile_invalid' => ['provisioning_profile_name' => '$(PROFILE)'],
        ] as $code => $change) {
            $this->assertSame([$code], $this->refusal($this->completeForm($change + ['assets' => $logo])), $code);
        }
        // CONTROL: fifteen of them are thirty characters.
        $this->assertSame([], $this->refusal($this->completeForm(['app_name' => str_repeat("\u{1F600}", 15), 'assets' => $logo])));

        config(['app_studio.customer_api_url' => 'http://insecure.test']);
        $this->assertContains('platform_api_url_invalid', $this->refusal($this->completeForm(['assets' => $logo])));
    }

    public function test_a_change_that_is_not_valid_is_named_and_not_answered_with_the_last_build(): void
    {
        $logo = ['assets' => ['app_logo' => (int) $this->uploads['app_logo']->id]];
        $ensure = fn () => $this->projects->ensureRevisionForStore((int) $this->project->id, $this->storeId);
        $first = $ensure();

        $draft = $this->projects->draftForStore((int) $this->project->id, $this->storeId);
        $this->projects->saveDraft((int) $this->project->id, $this->storeId, $this->completeForm($logo + ['upload_certificate_sha256' => 'not one']), $draft->row_version);
        try {
            $ensure();
            $this->fail('the last build was offered for a form with a mistake in it.');
        } catch (AppStudioConfigurationIncomplete $e) {
            $this->assertContains('upload_certificate_invalid', array_column($e->issues, 'code'));
        }
        $this->assertSame(1, AppStudioRevision::where('project_id', $this->project->id)->count());

        $compiled = (new AppStudioManifestCompiler())->compile($this->completeForm(['upload_certificate_sha256' => 'not one']), $this->project, $this->uploads, 1);
        $this->assertArrayNotHasKey('upload_certificate_sha256', $compiled['manifest']['publishing']['android']);
        $this->assertSame((int) $first->id, (int) AppStudioRevision::where('project_id', $this->project->id)->value('id'));
    }

    public function test_the_app_takes_its_own_stores_settings_whoever_is_signed_in(): void
    {
        [$merchant, $current] = $this->makeTenant();
        foreach ([
            [(int) $current->id, ['CURRENCY_NAME' => 'SAR', 'defult_currancy' => 'SAR', 'CURRENCY' => 'SR', 'defult_currancy_symbol' => 'SR', 'defult_language' => 'en', 'currency_format' => '1', 'site_currency_symbol_position' => 'pre']],
            [$this->storeId, ['CURRENCY_NAME' => 'KWD', 'defult_currancy' => 'KWD', 'CURRENCY' => 'KD', 'defult_currancy_symbol' => 'KD', 'defult_language' => 'ar', 'currency_format' => '3', 'site_currency_symbol_position' => 'post']],
        ] as [$storeId, $settings]) {
            foreach ($settings as $name => $value) {
                Setting::updateOrCreate(['name' => $name, 'store_id' => $storeId, 'created_by' => $merchant->id], ['value' => $value]);
            }
        }
        $runtime = fn () => (new AppStudioManifestCompiler())->compile($this->completeForm(), $this->project, $this->uploads, 1)['manifest']['runtime'];

        $this->actingAs($merchant);
        $this->assertSame((int) $current->id, (int) getCurrentStore(), 'PREMISE: another store is the current one.');
        $this->assertSame(['code' => 'KWD', 'symbol' => 'KD', 'decimals' => 3, 'position' => 'after'], $runtime()['currencies']['supported'][0]);
        $this->assertSame('ar', $runtime()['locales']['default']);

        // A store that has set nothing gets the platform default, not the current store's choice.
        Setting::where('store_id', $this->storeId)->get()->each->delete();
        $this->assertSame(OrderCurrencyStamp::DEFAULT_CODE, $runtime()['currencies']['default']);
        $this->assertSame('ar', $runtime()['locales']['default']);
    }

    public function test_a_logo_made_of_grain_gets_a_simpler_outline(): void
    {
        // Every other pixel: 73,000 separate shapes at full detail, seconds of work per build.
        $grain = imagecreatetruecolor(384, 384);
        imagealphablending($grain, false);
        imagesavealpha($grain, true);
        for ($y = 0; $y < 384; $y++) {
            for ($x = 0; $x < 384; $x++) {
                imagesetpixel($grain, $x, $y, ($x + $y) % 2 === 0 ? 0x00C81428 : 0x7F000000);
            }
        }
        $service = new AppStudioAssetService($this->projects);
        $outline = function (AppStudioAsset $logo): string {
            $files = (new AppStudioArtworkBuilder())->build(['app_logo' => $logo] + $this->uploads, '#1455AC');

            return array_column($files, 'bytes', 'slot')['launch_mark'];
        };

        $asset = $service->recordImageAsset((int) $this->project->id, $this->storeId, self::encodePng($grain), 'grain.png');
        $this->assertStringNotContainsString('viewBox="0 0 384 384"', $outline($asset));
        // CONTROL: an ordinary logo keeps full detail.
        $this->assertStringContainsString('viewBox="0 0 28', $outline($this->uploads['app_logo']));
    }

    public function test_a_thin_logo_is_accepted_and_one_that_leaves_no_shape_is_named(): void
    {
        $service = new AppStudioAssetService($this->projects);
        $blank = function (int $width, int $height): \GdImage {
            $image = imagecreatetruecolor($width, $height);
            imagealphablending($image, false);
            imagesavealpha($image, true);
            imagefill($image, 0, 0, 0x7F000000);

            return $image;
        };
        $refusal = fn (\GdImage $logo) => $this->refusal($this->completeForm(['assets' => [
            'app_icon' => (int) $this->uploads['app_icon']->id,
            'app_logo' => (int) $service->recordImageAsset((int) $this->project->id, $this->storeId, self::encodePng($logo), 'logo.png')->id,
        ]]));

        // A wordmark of six-pixel strokes, two thousand pixels wide: transparent ground and all.
        $wordmark = $blank(2000, 400);
        imagesetthickness($wordmark, 6);
        foreach (range(40, 1840, 120) as $x) {
            imagerectangle($wordmark, $x, 60, $x + 90, 340, 0x00102030);
        }
        $this->assertSame([], $refusal($wordmark));

        $specks = $blank(1024, 1024);
        foreach (range(8, 1016, 8) as $y) {
            foreach (range(8, 1016, 8) as $x) {
                imagefilledrectangle($specks, $x, $y, $x + 1, $y + 1, 0x00FF0000);
            }
        }
        $wash = $blank(1024, 1024);
        imagefilledellipse($wash, 512, 512, 700, 700, (110 << 24) | 0x112233);
        foreach (['specks' => $specks, 'a faint wash' => $wash] as $what => $logo) {
            $this->assertSame(['logo_no_shape'], $refusal($logo), $what);
        }
    }

    public function test_a_logo_without_transparency_is_refused(): void
    {
        $this->assertContains('logo_needs_transparency', $this->refusal($this->completeForm([
            'assets' => ['app_logo' => (int) $this->uploads['app_icon']->id],
        ])));
    }

    public function test_the_artwork_is_the_same_bytes_every_time(): void
    {
        $build = fn () => array_map(
            static fn (array $f) => hash('sha256', $f['bytes']),
            array_column((new AppStudioArtworkBuilder())->build($this->uploads, '#1455AC'), null, 'path')
        );

        $this->assertSame($build(), $build());
    }
}
