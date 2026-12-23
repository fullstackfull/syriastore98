<?php

namespace Tests\Feature\AppStudio;

use App\Models\AppStudioDraft;
use App\Models\AppStudioExport;
use App\Models\AppStudioProject;
use App\Models\AppStudioTemplateVersion;
use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\User;
use App\Services\AppStudio\AppStudioBuildService;
use App\Services\AppStudio\AppStudioExportRunner;
use App\Services\AppStudio\AppStudioProjectService;
use App\Services\AppStudio\ExportVerifier;
use App\Services\AppStudio\Generator\GeneratorRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\AppStudio\ConfiguresAnApp;
use Tests\Support\AppStudio\FakeGeneratorInvoker;
use ZipArchive;

/**
 * Phase 07 App Builder (Amendment 04, AB-04 v6) — the merchant GENERATION WORKSPACE backend doors:
 * enqueue a build, read build history, read one build's state + events + checksums, and perform the
 * INTERNAL authorized download of a verified artifact.
 *
 * The doors resolve the store from the authenticated principal (`AdminApiStore::forPrincipal`), never
 * from request input, so this drives all three principal kinds: a merchant's `User` token is served,
 * and a customer's and a driver's token — which both pass `custom.auth` — are refused with HTTP 200
 * `status:0` (never 401, which would force-log-out the Flutter app). A second merchant sees none of the
 * first's builds. The download door is gated behind a feature flag that DEFAULTS OFF (source
 * redistribution / commercial activation stay disabled, Amendment 04 §5) and, even when on, re-verifies
 * the stored archive before streaming a byte (no success before verification).
 */
final class AppStudioExportDoorTest extends SecurityTestCase
{
    use ConfiguresAnApp;
    use RefreshDatabase;

    private const GENERATE = '/api/admin/app-studio/generate';
    private const EXPORTS = '/api/admin/app-studio/exports';
    private const DRAFT = '/api/admin/app-studio/draft';
    // The literal `{export}` placeholder keeps the route STEM in this file's source so the admin-API
    // route-coverage censuses recognise the declaration (both gates match on a stem boundary).
    private const EXPORT_SHOW = '/api/admin/app-studio/exports/{export}';
    private const DOWNLOAD = '/api/admin/app-studio/exports/{export}/download';

    private User $merchantA;
    private User $merchantB;
    private int $storeA;
    private int $storeB;

    private AppStudioProjectService $projects;
    private AppStudioBuildService $build;
    private string $treeSha;
    private string $generatorVersion = 'g1';
    private string $buildVersion = 'v1';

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

        $this->projects = new AppStudioProjectService();
        $this->build = new AppStudioBuildService($this->projects);
        $this->treeSha = str_repeat('1', 64);

        config([
            'app_studio.template_root_base' => sys_get_temp_dir() . '/appstudio_tmpl',
            'app_studio.scratch_base' => sys_get_temp_dir() . '/appstudio_scratch_' . getmypid(),
        ]);
    }

    private function bearer(object $owner)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $owner->createToken('auth_token')->plainTextToken
        );
    }

    private function showUrl(int $id): string
    {
        return str_replace('{export}', (string) $id, self::EXPORT_SHOW);
    }

    private function downloadUrl(int $id): string
    {
        return str_replace('{export}', (string) $id, self::DOWNLOAD);
    }

    /** Publish one supported template version (operator registry), so a build can be requested. */
    private function publishTemplate(): AppStudioTemplateVersion
    {
        return AppStudioTemplateVersion::create([
            'template_id' => (string) config('app_studio.template_id'),
            'version' => $this->buildVersion,
            'status' => AppStudioTemplateVersion::STATUS_SUPPORTED,
            'tree_sha256' => $this->treeSha,
            'generator_version' => $this->generatorVersion,
            'released_at' => now(),
        ]);
    }

    /** Save a minimal configured draft for merchant A through the real draft door. */
    private function saveDraftA(): void
    {
        $project = AppStudioProject::where('store_id', $this->storeA)->first()
            ?? $this->projects->createForStore($this->storeA, (int) $this->merchantA->id);
        $uploads = $this->configureApp($project, $this->storeA);
        AppStudioDraft::where('project_id', $project->id)->delete();
        $form = $this->completeForm(['assets' => ['app_logo' => (int) $uploads['app_logo']->id]]);
        $this->bearer($this->merchantA)->postJson(self::DRAFT, ['form' => $form])->assertOk();
    }

    // ---- Generation request (enqueue) --------------------------------------------------------------

    public function test_a_merchant_enqueues_a_build_and_a_second_press_dedupes(): void
    {
        $this->publishTemplate();
        $this->saveDraftA();

        $first = $this->bearer($this->merchantA)->postJson(self::GENERATE);
        $first->assertOk()->assertJsonPath('status', 1)
            ->assertJsonPath('data.outcome', 'queued')
            ->assertJsonPath('data.state', AppStudioExport::STATE_QUEUED)
            ->assertJsonPath('data.verified', false);
        $id = (int) $first->json('data.id');
        $this->assertGreaterThan(0, $id);

        // A second press on an UNCHANGED draft folds into the same live export (reused revision + dedupe).
        $second = $this->bearer($this->merchantA)->postJson(self::GENERATE);
        $second->assertOk()->assertJsonPath('data.id', $id);

        // Exactly one export exists for the store's project.
        $this->bearer($this->merchantA)->getJson(self::EXPORTS)
            ->assertOk()->assertJsonPath('status', 1)
            ->assertJsonCount(1, 'data.exports');
    }

    public function test_generate_is_refused_when_no_template_is_published(): void
    {
        $this->saveDraftA(); // configured draft, but no supported template version exists yet

        $r = $this->bearer($this->merchantA)->postJson(self::GENERATE);
        $r->assertOk()->assertJsonPath('status', 0)
            ->assertJsonPath('data.outcome', 'generate_rejected')
            ->assertJsonPath('data.code', 'no_template');
        $this->assertNotSame(401, $r->status());
    }

    public function test_generate_is_refused_with_its_reasons_when_the_form_is_incomplete(): void
    {
        $this->publishTemplate();
        // What this door used to accept, freeze and hand to a generator that could only refuse it.
        $this->bearer($this->merchantA)->postJson(self::DRAFT, ['form' => ['app_name' => 'Acme']])->assertOk();

        $r = $this->bearer($this->merchantA)->postJson(self::GENERATE);
        $r->assertOk()->assertJsonPath('status', 0)
            ->assertJsonPath('data.outcome', 'generate_rejected')
            ->assertJsonPath('data.code', 'configuration_incomplete');
        $codes = array_column($r->json('data.issues'), 'code');
        foreach (['android_application_id_required', 'no_app_icon', 'firebase_android_required'] as $code) {
            $this->assertContains($code, $codes);
        }
        $this->assertSame(0, AppStudioExport::query()->count());
    }

    public function test_a_second_request_while_the_first_prepares_is_told_to_wait(): void
    {
        $this->publishTemplate();
        $this->saveDraftA();
        $project = AppStudioProject::where('store_id', $this->storeA)->value('id');
        $first = Cache::lock("app-studio:generate:{$project}", 120);
        $this->assertTrue($first->get());

        $this->bearer($this->merchantA)->postJson(self::GENERATE)->assertOk()
            ->assertJsonPath('status', 0)
            ->assertJsonPath('data.outcome', 'conflict')
            ->assertJsonPath('data.code', 'busy');
        $this->assertSame(0, AppStudioExport::query()->count());

        // Another store is not held up, and is free again after a refusal as after a build.
        $this->bearer($this->merchantB)->postJson(self::GENERATE)->assertJsonPath('data.code', 'empty_draft');
        $this->bearer($this->merchantB)->postJson(self::GENERATE)->assertJsonPath('data.code', 'empty_draft');

        $first->release();
        $this->bearer($this->merchantA)->postJson(self::GENERATE)->assertJsonPath('data.outcome', 'queued');
        $this->bearer($this->merchantA)->postJson(self::GENERATE)->assertJsonPath('data.outcome', 'queued');
    }

    public function test_generate_is_refused_when_the_draft_is_empty(): void
    {
        $this->publishTemplate(); // template present, but merchant configured nothing

        $r = $this->bearer($this->merchantA)->postJson(self::GENERATE);
        $r->assertOk()->assertJsonPath('status', 0)
            ->assertJsonPath('data.outcome', 'generate_rejected')
            ->assertJsonPath('data.code', 'empty_draft');
    }

    // ---- Job progress / history / detail -----------------------------------------------------------

    public function test_build_history_and_detail_report_state_events_and_checksums(): void
    {
        $this->publishTemplate();
        $this->saveDraftA();
        $id = (int) $this->bearer($this->merchantA)->postJson(self::GENERATE)->json('data.id');

        // History carries the queued build with a checksum block (null until success).
        $list = $this->bearer($this->merchantA)->getJson(self::EXPORTS);
        $list->assertOk()->assertJsonPath('data.exports.0.id', $id)
            ->assertJsonPath('data.exports.0.state', AppStudioExport::STATE_QUEUED)
            ->assertJsonPath('data.exports.0.verified', false)
            ->assertJsonPath('data.exports.0.checksums.manifest_sha256', null);

        // Detail carries the append-only progress timeline — the `requested`→queued event is present.
        $detail = $this->bearer($this->merchantA)->getJson($this->showUrl($id));
        $detail->assertOk()->assertJsonPath('data.state', AppStudioExport::STATE_QUEUED)
            ->assertJsonPath('data.verified', false);
        $events = $detail->json('data.events');
        $this->assertNotEmpty($events);
        $details = array_map(fn ($e) => $e['detail'], $events);
        $this->assertContains('requested', $details);
        // No server path or secret in the body.
        $this->assertStringNotContainsString('archive_path', $detail->getContent());
    }

    // ---- Verdict: a non-merchant token is refused 200, never 401 -----------------------------------

    public function test_a_shoppers_token_is_refused_200_not_401(): void
    {
        $customer = Customer::create([
            'first_name' => 'Shop', 'last_name' => 'Per', 'email' => 'shopper-export@example.test',
            'password' => bcrypt('secret'), 'store_id' => $this->storeA,
        ]);

        foreach ([
            fn () => $this->bearer($customer)->postJson(self::GENERATE),
            fn () => $this->bearer($customer)->getJson(self::EXPORTS),
            fn () => $this->bearer($customer)->getJson($this->showUrl(1)),
            fn () => $this->bearer($customer)->getJson($this->downloadUrl(1)),
        ] as $call) {
            $r = $call();
            $r->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.outcome', 'not_authorised');
            $this->assertNotSame(401, $r->status());
        }
    }

    public function test_a_drivers_token_is_refused_200_not_401(): void
    {
        $driver = DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver-export@example.test',
            'password' => bcrypt('secret'), 'store_id' => $this->storeA,
            'created_by' => $this->merchantA->id,
        ]);

        $r = $this->bearer($driver)->getJson(self::EXPORTS);
        $r->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $r->status());

        $g = $this->bearer($driver)->postJson(self::GENERATE);
        $g->assertOk()->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $g->status());
    }

    // ---- Tenancy: a second merchant sees none of the first's builds --------------------------------

    public function test_a_second_merchant_cannot_see_the_first_builds(): void
    {
        $this->publishTemplate();
        $this->saveDraftA();
        $aId = (int) $this->bearer($this->merchantA)->postJson(self::GENERATE)->json('data.id');

        // Merchant B has no project and therefore an empty history.
        $this->bearer($this->merchantB)->getJson(self::EXPORTS)
            ->assertOk()->assertJsonPath('status', 1)->assertJsonCount(0, 'data.exports');

        // B asking for A's export id receives a single `not_found` (no 403/404 existence oracle, never 401).
        $r = $this->bearer($this->merchantB)->getJson($this->showUrl($aId));
        $r->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.outcome', 'not_found');
        $this->assertNotSame(401, $r->status());
        $this->assertNotSame(403, $r->status());

        // And a caller-supplied foreign store_id cannot widen A's resolved store on the history door.
        $widen = $this->bearer($this->merchantA)->getJson(self::EXPORTS . '?store_id=' . $this->storeB);
        $widen->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.outcome', 'no_store');
    }

    // ---- Internal authorized download --------------------------------------------------------------

    /** Build a VERIFIED (succeeded) export with a real archive on the faked private disk, for a store. */
    private function buildSucceededExport(User $merchant, int $storeId): AppStudioExport
    {
        if (AppStudioTemplateVersion::where('template_id', (string) config('app_studio.template_id'))->where('version', $this->buildVersion)->doesntExist()) {
            $this->publishTemplate();
        }

        $project = $this->projects->createForStore($storeId, (int) $merchant->id);
        $this->configureApp($project, $storeId, ['app_name' => 'Acme']);
        $revision = $this->projects->freezeRevisionForStore((int) $project->id, $storeId, (int) $merchant->id);

        $export = $this->build->requestExport((int) $project->id, $storeId, (int) $revision->id, $this->buildVersion, $this->generatorVersion, (int) $merchant->id);
        $this->build->claimExport((int) $export->id, 7);

        $manifestSha = (string) $revision->manifest_sha256;
        $fake = new FakeGeneratorInvoker(0, false, '', function (GeneratorRequest $req) use ($manifestSha) {
            $this->writeValidArchive($req->zipPath, $manifestSha);
        });
        $done = (new AppStudioExportRunner($this->build, $fake, new ExportVerifier()))->run((int) $export->id);

        $this->assertSame(AppStudioExport::STATE_SUCCEEDED, $done->state, 'fixture precondition: the export must be verified+succeeded');

        return $done->fresh();
    }

    /** Write a valid generated archive whose identity matches the revision/template (runner-test shape). */
    private function writeValidArchive(string $zipPath, string $manifestSha): void
    {
        $files = [
            'BUILD-INSTRUCTIONS.md' => "# Build\n",
            'merchant.manifest.json' => '{"app_name":"Acme"}',
            'lib/main.dart' => "void main() {}\n",
        ];
        ksort($files, SORT_STRING);
        $lines = '';
        foreach ($files as $name => $content) {
            $lines .= $name . "\0-\0" . hash('sha256', $content) . "\n";
        }
        $treeHash = hash('sha256', $lines);

        $meta = [
            'template' => ['id' => (string) config('app_studio.template_id'), 'version' => $this->buildVersion, 'tree_sha256' => $this->treeSha],
            'generator' => ['version' => $this->generatorVersion],
            'manifest' => ['sha256' => $manifestSha],
            'source_tree_sha256' => $treeHash,
        ];

        @mkdir(dirname($zipPath), 0700, true);
        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::OVERWRITE | ZipArchive::CREATE);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
            $zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, (0100644 << 16));
        }
        $zip->addFromString('merchant-export.json', json_encode($meta));
        $zip->close();
    }

    public function test_download_is_disabled_by_default(): void
    {
        Storage::fake('app_studio');
        $export = $this->buildSucceededExport($this->merchantA, $this->storeA);
        // The flag is NOT set, so it defaults OFF.

        $r = $this->bearer($this->merchantA)->getJson($this->downloadUrl((int) $export->id));
        $r->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.outcome', 'download_disabled');
        $this->assertNotSame(401, $r->status());
        // No archive counter moved — nothing was streamed.
        $this->assertSame(0, (int) AppStudioExport::find($export->id)->download_count);
    }

    public function test_an_enabled_internal_download_streams_a_verified_artifact(): void
    {
        Storage::fake('app_studio');
        config(['app_studio.internal_download_enabled' => true]);
        $export = $this->buildSucceededExport($this->merchantA, $this->storeA);

        // The detail door reports it as a verified artifact with a computed source-tree digest.
        $detail = $this->bearer($this->merchantA)->getJson($this->showUrl((int) $export->id));
        $detail->assertOk()->assertJsonPath('data.verified', true);
        $this->assertSame(64, strlen((string) $detail->json('data.checksums.source_tree_sha256')));

        $r = $this->bearer($this->merchantA)->get($this->downloadUrl((int) $export->id));
        $r->assertOk();
        $this->assertSame('application/zip', $r->headers->get('content-type'));
        $this->assertStringContainsString('attachment', (string) $r->headers->get('content-disposition'));
        $bytes = $r->streamedContent();
        $this->assertGreaterThan(0, strlen($bytes));
        $this->assertStringStartsWith('PK', $bytes, 'the streamed body is a real ZIP archive');

        // The download was recorded (counter + audit event).
        $this->assertSame(1, (int) AppStudioExport::find($export->id)->download_count);
    }

    public function test_an_unfinished_build_cannot_be_downloaded_even_when_enabled(): void
    {
        config(['app_studio.internal_download_enabled' => true]);
        $this->publishTemplate();
        $this->saveDraftA();
        $id = (int) $this->bearer($this->merchantA)->postJson(self::GENERATE)->json('data.id'); // queued, not succeeded

        $r = $this->bearer($this->merchantA)->getJson($this->downloadUrl($id));
        $r->assertOk()->assertJsonPath('status', 0)
            ->assertJsonPath('data.outcome', 'download_unavailable')
            ->assertJsonPath('data.code', 'not_verified');
    }

    public function test_a_tampered_artifact_is_refused_even_when_downloads_are_enabled(): void
    {
        Storage::fake('app_studio');
        config(['app_studio.internal_download_enabled' => true]);
        $export = $this->buildSucceededExport($this->merchantA, $this->storeA);

        // Corrupt the stored archive bytes AFTER success — re-verification at download must catch it and
        // refuse (no success before verification), never streaming the tampered artifact.
        Storage::disk('app_studio')->put((string) $export->archive_path, 'not a zip at all');

        $r = $this->bearer($this->merchantA)->getJson($this->downloadUrl((int) $export->id));
        $r->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.outcome', 'download_unavailable');
        $this->assertNotSame(401, $r->status());
        // The tampering is refused, so no download was recorded.
        $this->assertSame(0, (int) AppStudioExport::find($export->id)->download_count);
    }

    public function test_a_second_merchant_cannot_download_the_first_stores_artifact(): void
    {
        Storage::fake('app_studio');
        config(['app_studio.internal_download_enabled' => true]);
        $export = $this->buildSucceededExport($this->merchantA, $this->storeA);

        // Merchant B drives the download door with A's export id — a single `not_found`, no bytes.
        $r = $this->bearer($this->merchantB)->getJson($this->downloadUrl((int) $export->id));
        $r->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.outcome', 'not_found');
        $this->assertNotSame(401, $r->status());
        $this->assertSame(0, (int) AppStudioExport::find($export->id)->download_count);
    }
}
