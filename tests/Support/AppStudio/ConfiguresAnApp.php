<?php

namespace Tests\Support\AppStudio;

use App\Models\AppStudioAsset;
use App\Models\AppStudioProject;
use App\Services\AppStudio\AppStudioAssetService;
use App\Services\AppStudio\AppStudioProjectService;
use Illuminate\Support\Facades\Storage;

/**
 * A form and uploads the REAL generator accepts, for tests that need a buildable app. A bare
 * `['app_name' => …]` used to be enough only because the generator was faked.
 */
trait ConfiguresAnApp
{
    /** Uploads the complete set and saves the form; returns the uploads by slot. */
    protected function configureApp(AppStudioProject $project, int $storeId, array $form = []): array
    {
        // Once per test: faking again would empty the disk under an earlier merchant's files.
        if (! str_contains(str_replace('\\', '/', Storage::disk('app_studio')->path('')), 'framework/testing/disks')) {
            Storage::fake('app_studio');
        }
        config(['app_studio.customer_api_url' => 'https://shop.example-platform.test']);
        $form = $this->completeForm($form);

        $projects = new AppStudioProjectService();
        $assets = new AppStudioAssetService($projects);
        $id = (int) $project->id;
        $uploads = [
            'app_logo' => $assets->recordImageAsset($id, $storeId, self::logoPng($id), 'logo.png'),
            'app_icon' => $assets->recordImageAsset($id, $storeId, self::iconPng($id), 'icon.png'),
            'firebase_android' => $assets->recordFirebaseAsset($id, $storeId, AppStudioAsset::KIND_FIREBASE_ANDROID, self::firebaseAndroid($form['android_application_id'], $id)),
            'firebase_ios' => $assets->recordFirebaseAsset($id, $storeId, AppStudioAsset::KIND_FIREBASE_IOS, self::firebaseIos($form['android_application_id'], $id)),
        ];
        $form['assets'] ??= ['app_logo' => (int) $uploads['app_logo']->id];
        $projects->saveDraft($id, $storeId, $form, $projects->draftForStore($id, $storeId)?->row_version);

        return $uploads;
    }

    protected function completeForm(array $overrides = []): array
    {
        return array_merge([
            'app_name' => 'Acme',
            'short_description' => 'A fine shop',
            'primary_color' => '#1455AC',
            'android_application_id' => 'test.acme.shop',
            'upload_key_alias' => 'upload',
            'ios_team_id' => 'K3M9P2Q7ZX',
            'provisioning_profile_name' => 'Acme App Store',
        ], $overrides);
    }

    /** An opaque square icon. */
    protected static function iconPng(int $seed = 1): string
    {
        $image = imagecreatetruecolor(512, 512);
        imagefill($image, 0, 0, imagecolorallocate($image, 20, 85, ($seed * 37) % 256));
        imagefilledellipse($image, 256, 256, 300, 300, imagecolorallocate($image, 255, 255, 255));

        return self::encodePng($image);
    }

    /** A ring on a transparent ground: one outline with a hole. */
    protected static function logoPng(int $seed = 1): string
    {
        $image = imagecreatetruecolor(600, 300);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        $clear = imagecolorallocatealpha($image, 0, 0, 0, 127);
        imagefill($image, 0, 0, $clear);
        imagefilledellipse($image, 300, 150, 280, 280, imagecolorallocate($image, 200, ($seed * 37) % 256, 40));
        imagefilledellipse($image, 300, 150, 140, 140, $clear);

        return self::encodePng($image);
    }

    private static function encodePng(\GdImage $image): string
    {
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    /** Synthetic client files: the shapes Firebase issues, with no real project or key in them. */
    protected static function firebaseAndroid(string $applicationId, int $seed = 1): string
    {
        $number = (string) (482915030000 + $seed);

        return json_encode([
            'project_info' => ['project_number' => $number, 'project_id' => "acme-{$seed}", 'storage_bucket' => "acme-{$seed}.appspot.com"],
            'client' => [[
                'client_info' => [
                    'mobilesdk_app_id' => "1:{$number}:android:" . substr(hash('sha256', $applicationId . $seed), 0, 22),
                    'android_client_info' => ['package_name' => $applicationId],
                ],
                'oauth_client' => [],
                'api_key' => [['current_key' => 'AIzaSyFAKEFAKEFAKEFAKEFAKEFAKEFAKEFAKE0']],
                'services' => ['appinvite_service' => ['other_platform_oauth_client' => []]],
            ]],
            'configuration_version' => '1',
        ], JSON_PRETTY_PRINT);
    }

    protected static function firebaseIos(string $bundleId, int $seed = 1): string
    {
        $number = (string) (482915030000 + $seed);
        $rows = '';
        foreach ([
            'API_KEY' => 'AIzaSyFAKEFAKEFAKEFAKEFAKEFAKEFAKEFAKE0',
            'GCM_SENDER_ID' => $number,
            'PLIST_VERSION' => '1',
            'BUNDLE_ID' => $bundleId,
            'PROJECT_ID' => "acme-{$seed}",
            'STORAGE_BUCKET' => "acme-{$seed}.appspot.com",
            'GOOGLE_APP_ID' => "1:{$number}:ios:" . substr(hash('sha256', $bundleId . $seed), 0, 22),
        ] as $key => $value) {
            $rows .= "\t<key>{$key}</key>\n\t<string>{$value}</string>\n";
        }

        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">' . "\n"
            . "<plist version=\"1.0\">\n<dict>\n{$rows}</dict>\n</plist>\n";
    }
}
