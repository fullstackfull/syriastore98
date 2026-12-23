<?php

namespace Tests\Support\AppStudio;

use App\Models\AppStudioExport;
use App\Models\AppStudioTemplateVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Security\SecurityTestCase;
use ZipArchive;

/**
 * App Builder end to end with the REAL generator: two merchants, from the doors they press to the
 * archive they would download. In no suite, because the suites have no Dart toolchain and a skipped
 * case would hide that; without a generator this FAILS.
 *
 *   dart compile exe tool/generate_merchant_source.dart -o <file>     (in mobile/white-label)
 *   APP_STUDIO_GENERATOR_COMMAND=<file> php artisan test tests/Support/AppStudio/RealGenerationProof.php
 *
 * It exists because the faked generator accepted a manifest the real one always refused. Set
 * APP_STUDIO_PROOF_OUT to a directory to keep the archives.
 */
final class RealGenerationProof extends SecurityTestCase
{
    use ConfiguresAnApp;
    use RefreshDatabase;

    public function test_two_merchants_build_their_own_apps_with_the_real_generator(): void
    {
        $this->assertNotNull(config('app_studio.generator_command'), 'Set APP_STUDIO_GENERATOR_COMMAND.');
        $this->assertEmpty(config('app_studio.template_root_base'), 'This proves the template in this repository.');
        config(['app_studio.scratch_base' => sys_get_temp_dir() . '/appstudio_proof_' . getmypid()]);

        $this->artisan('app-studio:register-template')->assertSuccessful();
        // Publishing is the operator's step; the command never does it.
        AppStudioTemplateVersion::query()->sole()->update(['status' => AppStudioTemplateVersion::STATUS_SUPPORTED, 'released_at' => now()]);

        $archives = [];
        foreach (['Acme Shop' => 'test.acme.shop', 'متجر برافو' => 'test.bravo.shop'] as $name => $applicationId) {
            [$merchant, $store] = $this->makeTenant();
            $merchant = User::findOrFail($merchant->id);
            $this->withHeader('Authorization', 'Bearer ' . $merchant->createToken('auth_token')->plainTextToken);
            $this->app['auth']->forgetGuards();

            $this->postJson('/api/admin/app-studio/project')->assertOk()->assertJsonPath('status', 1);
            $project = \App\Models\AppStudioProject::withoutGlobalScopes()->where('store_id', $store->id)->sole();
            $this->configureApp($project, (int) $store->id, ['app_name' => $name, 'android_application_id' => $applicationId]);

            $queued = $this->postJson('/api/admin/app-studio/generate');
            $queued->assertOk()->assertJsonPath('data.outcome', 'queued');

            $started = microtime(true);
            $this->artisan('app-studio:run-exports', ['--max' => 1])->assertSuccessful();
            $export = AppStudioExport::findOrFail((int) $queued->json('data.id'));
            $this->assertSame(AppStudioExport::STATE_SUCCEEDED, $export->state, "{$export->failure_class}: {$export->last_error}");
            fwrite(STDERR, sprintf("%s: %d files, %.1f MB, %.1fs\n", $name, $export->file_count, $export->archive_size / 1e6, microtime(true) - $started));

            $archives[$name] = Storage::disk('app_studio')->path((string) $export->archive_path);
            if (is_string($keep = getenv('APP_STUDIO_PROOF_OUT')) && $keep !== '') {
                @mkdir($keep, 0700, true);
                copy($archives[$name], "{$keep}/{$applicationId}.zip");
            }

            $config = $this->read($archives[$name], 'assets/config/merchant.json');
            $this->assertSame($name, $config['store']['display_name'] ?? null);
            $this->assertSame($store->slug, $config['store']['slug'] ?? null);
            $this->assertSame('store_syria_v1', $config['api']['backend'] ?? null);
        }

        // Neither archive says anything about the other shop.
        $this->assertArchiveLacks($archives['Acme Shop'], ['test.bravo.shop', 'برافو']);
        $this->assertArchiveLacks($archives['متجر برافو'], ['test.acme.shop', 'Acme Shop']);
    }

    private function read(string $path, string $name): array
    {
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path, ZipArchive::RDONLY));
        $json = json_decode((string) $zip->getFromName($name), true);
        $zip->close();
        $this->assertIsArray($json, $name);

        return $json;
    }

    private function assertArchiveLacks(string $path, array $needles): void
    {
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path, ZipArchive::RDONLY));
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $bytes = (string) $zip->getFromIndex($i);
            foreach ($needles as $needle) {
                $this->assertFalse(str_contains($bytes, $needle), $needle . ' in ' . $zip->getNameIndex($i));
            }
        }
        $zip->close();
    }
}
