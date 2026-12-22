<?php

namespace Tests\Feature\AppStudio;

use App\Models\AppStudioAsset;
use App\Models\AppStudioProject;
use App\Services\AppStudio\AppStudioAssetService;
use App\Services\AppStudio\AppStudioBuildService;
use App\Services\AppStudio\AppStudioConfigurationIncomplete;
use App\Services\AppStudio\AppStudioProjectService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\AppStudio\ConfiguresAnApp;

/**
 * Which app a Firebase file is for, and which store that app belongs to (D-019). One Firebase project
 * may hold several apps and its Android file lists them all, so "the first entry" is a guess.
 */
final class FirebaseAppRegistryTest extends SecurityTestCase
{
    use ConfiguresAnApp;
    use RefreshDatabase;

    private const SHARED = '1:700:android:aa01';
    private const OTHER = '1:700:android:bb02';

    private AppStudioProjectService $projects;
    private AppStudioAssetService $assets;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('app_studio');
        $this->projects = new AppStudioProjectService();
        $this->assets = new AppStudioAssetService($this->projects);
    }

    private function project(): AppStudioProject
    {
        [$merchant, $store] = $this->makeTenant();

        return $this->projects->createForStore((int) $store->id, (int) $merchant->id);
    }

    /** @param array<string,string> $apps package name => Firebase app id */
    private static function androidFile(array $apps): string
    {
        $file = json_decode(self::firebaseAndroid('x'), true);
        $file['client'] = array_map(fn (string $package, string $appId) => [
            'client_info' => ['mobilesdk_app_id' => $appId, 'android_client_info' => ['package_name' => $package]],
        ] + $file['client'][0], array_keys($apps), $apps);

        return (string) json_encode($file);
    }

    private function upload(AppStudioProject $project, string $file, string $kind = AppStudioAsset::KIND_FIREBASE_ANDROID): AppStudioAsset
    {
        return $this->assets->recordFirebaseAsset((int) $project->id, (int) $project->store_id, $kind, $file);
    }

    private function nameApp(AppStudioProject $project, string $applicationId): void
    {
        $id = (int) $project->id;
        $store = (int) $project->store_id;
        $this->projects->saveDraft($id, $store, ['android_application_id' => $applicationId], $this->projects->draftForStore($id, $store)?->row_version);
    }

    /** @return array<int,string> the codes on the Android file that stop a build */
    private function refusals(AppStudioProject $project): array
    {
        try {
            $this->projects->freezeRevisionForStore((int) $project->id, (int) $project->store_id);
        } catch (AppStudioConfigurationIncomplete $e) {
            return array_column(array_filter($e->issues, static fn (array $i) => $i['field'] === 'firebase_android'), 'code');
        }

        return [];
    }

    private function refusedUpload(AppStudioProject $project, string $file, string $kind = AppStudioAsset::KIND_FIREBASE_ANDROID): string
    {
        try {
            $this->upload($project, $file, $kind);
        } catch (HttpException $e) {
            return $e->getStatusCode() . ' ' . $e->getMessage();
        }

        return 'accepted';
    }

    public function test_a_file_of_several_apps_is_read_for_this_one(): void
    {
        $project = $this->project();
        $this->configureApp($project, (int) $project->store_id);

        $file = $this->upload($project, self::androidFile(['test.first.app' => self::OTHER, 'test.acme.shop' => self::SHARED]));
        $this->assertSame(self::SHARED, $file->client_app_id);
        $this->assertSame('test.acme.shop', $file->meta['application_id']);
        $this->assertSame([], $this->refusals($project));

        // CONTROL: a file that lists only other apps is still not this app's.
        $this->upload($project, self::androidFile(['test.first.app' => self::OTHER]));
        $this->assertSame(['firebase_app_mismatch'], $this->refusals($project));
    }

    public function test_two_stores_that_named_their_app_only_later_cannot_both_build_with_it(): void
    {
        [$first, $second] = [$this->project(), $this->project()];
        $file = self::androidFile(['test.other.app' => self::OTHER, 'test.acme.shop' => self::SHARED]);
        foreach ([$first, $second] as $project) {
            $this->configureApp($project, (int) $project->store_id, ['android_application_id' => 'test.not.yet']);
            $this->assertNull($this->upload($project, $file)->client_app_id, 'which of its apps this is for is not known yet.');
            $this->nameApp($project, 'test.acme.shop');
        }

        $this->assertNotContains('firebase_app_already_registered', $this->refusals($first));
        $this->assertSame(['firebase_app_already_registered'], $this->refusals($second));

        // The first store's app turns out to be the file's other one: the second may have this one.
        $this->nameApp($first, 'test.other.app');
        $this->assertSame([], $this->refusals($second));
    }

    public function test_a_store_that_uploaded_the_wrong_file_does_not_hold_its_app_for_ever(): void
    {
        [$wrong, $right] = [$this->project(), $this->project()];
        $file = self::androidFile(['test.acme.shop' => self::SHARED]);
        $this->upload($wrong, $file);

        $this->assertSame('409 firebase_app_already_registered', $this->refusedUpload($right, $file));
        $this->nameApp($wrong, 'test.acme.shop');
        $this->assertSame('409 firebase_app_already_registered', $this->refusedUpload($right, $file));

        $this->nameApp($wrong, 'test.really.this');
        $this->assertSame('accepted', $this->refusedUpload($right, $file));
        // Never both at once: when each names it, the older upload has it.
        $this->nameApp($right, 'test.acme.shop');
        $this->nameApp($wrong, 'test.acme.shop');
        $this->assertSame('409 firebase_app_already_registered', $this->refusedUpload($right, $file));
        $this->assertSame('accepted', $this->refusedUpload($wrong, $file));
    }

    public function test_a_value_inside_a_comment_is_not_read(): void
    {
        $plist = self::firebaseIos('test.acme.shop');
        $decoy = "<!-- <key>BUNDLE_ID</key>\n<string>test.decoy.shop</string> <key>GOOGLE_APP_ID</key><string>1:9:ios:dead</string> -->";

        $asset = $this->upload($this->project(), str_replace('<dict>', "<dict>{$decoy}", $plist), AppStudioAsset::KIND_FIREBASE_IOS);
        $this->assertSame('test.acme.shop', $asset->meta['application_id']);
        $this->assertStringStartsWith('1:482915030001:ios:', (string) $asset->client_app_id);

        // A comment that never ends leaves no property list, for Apple's reader either.
        $this->assertSame('422 firebase_file_unreadable', $this->refusedUpload($this->project(), str_replace('<dict>', '<dict><!--', $plist), AppStudioAsset::KIND_FIREBASE_IOS));
    }

    /** The app is out there. Whoever renames theirs to it afterwards, or uploaded the file earlier, does not get it. */
    public function test_an_app_that_was_built_stays_with_the_store_that_built_it(): void
    {
        [$early, $builder] = [$this->project(), $this->project()];
        $file = self::androidFile(['test.acme.shop' => self::SHARED, 'test.other.app' => self::OTHER]);
        $this->configureApp($early, (int) $early->store_id, ['android_application_id' => 'test.other.app']);
        $this->upload($early, $file);
        $this->configureApp($builder, (int) $builder->store_id);
        $this->upload($builder, $file);

        $revision = $this->projects->freezeRevisionForStore((int) $builder->id, (int) $builder->store_id);
        $build = new AppStudioBuildService($this->projects);
        $export = $build->requestExport((int) $builder->id, (int) $builder->store_id, (int) $revision->id, 'v1', 'g1');

        $this->nameApp($early, 'test.acme.shop');
        $this->nameApp($builder, 'test.some.thing');
        $this->assertSame(['firebase_app_already_registered'], $this->refusals($early));
        $this->nameApp($builder, 'test.acme.shop');
        $this->assertSame([], $this->refusals($builder));

        // CONTROL: a build that failed gave nobody an app, so the older upload counts again.
        $build->failExport((int) $export->id, 'platform_error');
        $this->assertSame([], $this->refusals($early));
        $this->assertSame(['firebase_app_already_registered'], $this->refusals($builder));
    }

    public function test_a_file_the_generator_could_not_read_is_refused(): void
    {
        $android = self::androidFile(['test.acme.shop' => self::SHARED]);
        $ios = self::firebaseIos('test.acme.shop');
        $files = [
            [AppStudioAsset::KIND_FIREBASE_ANDROID, "\xFF\xFE" . mb_convert_encoding($android, 'UTF-16LE', 'UTF-8')],
            [AppStudioAsset::KIND_FIREBASE_ANDROID, '[]'],
            [AppStudioAsset::KIND_FIREBASE_ANDROID, 'not a file of Firebase'],
            [AppStudioAsset::KIND_FIREBASE_ANDROID, $android . "\0"],
            [AppStudioAsset::KIND_FIREBASE_IOS, $android],
            [AppStudioAsset::KIND_FIREBASE_IOS, 'bplist00' . $ios],
            [AppStudioAsset::KIND_FIREBASE_IOS, str_replace('</dict>', '', $ios)],
            [AppStudioAsset::KIND_FIREBASE_IOS, str_replace('.dtd">', '.dtd" [<!ENTITY a "b">]>', $ios)],
        ];

        foreach ($files as $i => [$kind, $file]) {
            $this->assertSame('422 firebase_file_unreadable', $this->refusedUpload($this->project(), $file, $kind), "file {$i}");
        }
        $this->assertSame('accepted', $this->refusedUpload($this->project(), $android));
        $this->assertSame('accepted', $this->refusedUpload($this->project(), $ios, AppStudioAsset::KIND_FIREBASE_IOS));
    }

    /** Two answers to one question are no answer: another reader would take the other one. */
    public function test_a_value_given_twice_is_not_read(): void
    {
        $two = json_decode(self::androidFile(['test.acme.shop' => self::SHARED]), true);
        $two['client'][1] = $two['client'][0];
        $two['client'][1]['client_info']['mobilesdk_app_id'] = self::OTHER;
        $this->assertNull($this->upload($this->project(), (string) json_encode($two))->client_app_id);

        $ios = str_replace('</dict>', "<key>GOOGLE_APP_ID</key><string>1:9:ios:dead</string></dict>", self::firebaseIos('test.acme.shop'));
        $this->assertNull($this->upload($this->project(), $ios, AppStudioAsset::KIND_FIREBASE_IOS)->client_app_id);
    }

    public function test_an_id_that_could_match_other_ids_is_not_an_id(): void
    {
        foreach (['%', '1:700:android:aa0_', '1:700:android:"aa01"'] as $id) {
            $this->assertNull($this->upload($this->project(), self::androidFile(['test.acme.shop' => $id]))->client_app_id, $id);
        }
    }
}
