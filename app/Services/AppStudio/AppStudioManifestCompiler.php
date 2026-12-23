<?php

namespace App\Services\AppStudio;

use App\Models\AppStudioAsset;
use App\Models\AppStudioProject;
use App\Models\Setting;
use App\Models\Store;
use App\Support\Money\CurrencyDecimals;
use App\Support\Money\CurrencySymbol;
use App\Support\Money\OrderCurrencyStamp;

/**
 * Phase 07 App Builder — turns the merchant's saved dashboard form into the schema-1 manifest the
 * White-Label generator reads (`mobile/white-label`, TEMPLATE-CONTRACT.md).
 *
 * WHY IT EXISTS (R-FINAL 2026-12-22): the raw form used to be frozen as the manifest. The generator
 * refuses that (`manifest_schema_unsupported`), so no app could ever be generated; tests drove a fake
 * generator and could not see it.
 *
 * TENANCY: it is given an already authorised project and THAT project's assets. An asset id in the
 * form selects only among those; an id of any other project is reported as unavailable, exactly like
 * one that never existed. Store facts are read by the project's own `store_id`.
 *
 * Issues carry code/field/severity only (§4.5). `error` means the generator would refuse the document.
 */
final class AppStudioManifestCompiler
{
    public const API_BACKEND = 'store_syria_v1';

    public const DEFAULT_COLOR = '#1A237E';

    private const APPLICATION_ID = '/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$/D';
    private const BUNDLE_ID = '/^[A-Za-z0-9][A-Za-z0-9-]*(\.[A-Za-z0-9][A-Za-z0-9-]*)+$/D';

    /** Schemes the operating system owns; the template refuses an app that registers one. */
    private const RESERVED_SCHEMES = [
        'http', 'https', 'file', 'content', 'tel', 'mailto', 'sms', 'smsto', 'mms', 'mmsto', 'geo', 'market',
        'intent', 'javascript', 'data', 'blob', 'ftp', 'ws', 'wss', 'about', 'sip', 'voicemail',
    ];

    /**
     * App features with no `api/v1` door behind them. Always off: left on, the app would call the
     * template's former backend. An operator's capability menu cannot switch these on.
     */
    private const WITHOUT_AN_API = [
        'multi_vendor', 'flash_deals', 'featured_deals', 'deal_of_the_day', 'clearance_sale',
        'product_compare', 'restock_requests', 'guest_checkout', 'digital_payment', 'wallet_payment',
        'offline_payment', 'delivery_man_review', 'phone_otp', 'firebase_auth', 'social_login_google',
        'social_login_facebook', 'social_login_apple', 'wallet', 'chat', 'support_tickets', 'blog',
    ];

    /** The merchant's own artwork slots, in the form's `assets` map. */
    private const IMAGE_SLOTS = ['app_icon', 'app_logo', 'app_logo_white', 'onboarding_1', 'onboarding_2', 'onboarding_3'];

    public function __construct(private readonly FirebaseAppRegistry $registry = new FirebaseAppRegistry())
    {
    }

    /**
     * @param  array<string,mixed>  $form  the saved dashboard model
     * @param  iterable<AppStudioAsset>  $assets  the PROJECT'S OWN uploads, oldest first
     * @param  array<int,mixed>  $capabilityMenu  the template version's operator-declared menu
     * @return array{manifest:array<string,mixed>, sources:array<string,AppStudioAsset>, issues:array<int,array{code:string,field:string,severity:string}>}
     */
    public function compile(array $form, AppStudioProject $project, iterable $assets, int $revisionNo, array $capabilityMenu = []): array
    {
        $issues = [];
        $error = function (string $code, string $field) use (&$issues): void {
            $issues[] = ['code' => $code, 'field' => $field, 'severity' => 'error'];
        };
        $store = Store::find((int) $project->store_id);

        $name = self::text($form, 'app_name');
        if ($name === '') {
            $error('app_name_required', 'app_name');
        } elseif (self::length($name) > 30) {
            $error('app_name_long', 'app_name');
        } elseif (self::isBuildSyntax($name) || str_contains($name, '//')) {
            // `//` starts a comment in the iOS build settings the name is written into.
            $error('app_name_invalid', 'app_name');
        }
        $slogan = self::text($form, 'slogan');
        if (self::length($slogan) > 80) {
            $error('slogan_long', 'slogan');
        } elseif (self::isBuildSyntax($slogan)) {
            $error('slogan_invalid', 'slogan');
        }
        $description = self::text($form, 'short_description');
        if (self::length($description) > 400) {
            $error('short_description_too_long', 'short_description');
        } elseif (self::isBuildSyntax($description)) {
            $error('short_description_invalid', 'short_description');
        }

        $version = self::text($form, 'version') ?: '1.0.0';
        if (preg_match('/^\d{1,9}\.\d{1,9}\.\d{1,9}$/D', $version) !== 1) {
            $error('version_invalid', 'version');
        }
        $build = $form['build_number'] ?? null;
        if ($build === null || $build === '') {
            $build = $revisionNo;
        } elseif (! is_scalar($build) || preg_match('/^[1-9]\d{0,8}$/D', (string) $build) !== 1) {
            $error('build_number_invalid', 'build_number');
            $build = $revisionNo;
        }

        $androidId = self::text($form, 'android_application_id');
        if ($androidId === '') {
            $error('android_application_id_required', 'android_application_id');
        } elseif (preg_match(self::APPLICATION_ID, $androidId) !== 1 || $this->isPlaceholderId($androidId)) {
            $error('android_application_id_invalid', 'android_application_id');
        }
        $iosId = self::text($form, 'ios_bundle_id') ?: $androidId;
        if ($iosId !== '' && (preg_match(self::BUNDLE_ID, $iosId) !== 1 || $this->isPlaceholderId($iosId))) {
            $error('ios_bundle_id_invalid', 'ios_bundle_id');
        }
        $scheme = self::text($form, 'url_scheme') ?: strtolower(str_replace(['_', '.'], '', $androidId));
        if ($scheme !== '' && (preg_match('/^[a-z][a-z0-9+.-]{1,59}$/D', $scheme) !== 1
            || in_array($scheme, self::RESERVED_SCHEMES, true)
            || preg_match('/^fb\d+$/', $scheme) === 1
            || str_starts_with($scheme, 'com.googleusercontent.apps.'))) {
            $error('url_scheme_invalid', 'url_scheme');
        }

        $primary = $this->colour($form, 'primary_color', $error) ?? self::DEFAULT_COLOR;
        $secondary = $this->colour($form, 'secondary_color', $error);

        $publishing = $this->publishing($form, $androidId, $iosId, $error);
        $sources = $this->sources($form, $assets, (int) $project->store_id, $androidId, $iosId, $error);

        $baseUrl = self::apiOrigin();
        if ($baseUrl === null) {
            $error('platform_api_url_invalid', 'platform');
        }
        if ($store === null || trim((string) $store->slug) === '') {
            $error('store_unavailable', 'store');
        }

        $manifest = [
            'schema_version' => 1,
            'meta' => ['id' => "p{$project->id}-r{$revisionNo}", 'revision' => $revisionNo],
            'store' => ['key' => (string) $project->store_key],
            'app' => array_filter([
                'name' => $name,
                'slogan' => $slogan,
                'description' => $description,
                'version' => $version,
                'build_number' => (int) $build,
            ], static fn ($value) => $value !== ''),
            'android' => ['application_id' => $androidId],
            'ios' => ['bundle_id' => $iosId, 'push_environment' => 'production'],
            'api' => ['base_url' => (string) $baseUrl],
            'links' => ['url_scheme' => $scheme],
            'firebase' => [
                'android_client_file' => 'firebase/google-services.json',
                'ios_client_file' => 'firebase/GoogleService-Info.plist',
            ],
            'notifications' => [
                // Per store, so one store's broadcast can never reach another store's app.
                'broadcast_topic' => (string) $project->store_key,
                'default_channel' => ['id' => 'store_updates', 'name' => $name],
                'accent_color' => $primary,
            ],
            'branding' => [
                'launch_background' => $primary,
                'adaptive_icon_background' => $primary,
                'assets' => AppStudioArtworkBuilder::manifestPaths(array_keys($sources)),
            ],
            'runtime' => $this->runtime($store, $project, $name, $primary, $secondary, (string) $baseUrl, $form, $capabilityMenu),
            'publishing' => $publishing,
        ];

        return ['manifest' => $manifest, 'sources' => $sources, 'issues' => $issues];
    }

    /**
     * The https origin the generated app calls. A path, port-less http or a loopback host cannot work
     * on a shopper's phone, so those are a platform fault, not a guess.
     */
    public static function apiOrigin(): ?string
    {
        $url = rtrim(trim((string) (config('app_studio.customer_api_url') ?: config('app.url'))), '/');
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));

        if (($parts['scheme'] ?? '') !== 'https' || ! str_contains($host, '.')
            || filter_var($host, FILTER_VALIDATE_IP) !== false
            || array_diff(array_keys($parts), ['scheme', 'host', 'port']) !== []) {
            return null;
        }

        return $url;
    }

    /** @return array<string,mixed> the document the app reads at start (`merchant_runtime_config.dart`) */
    private function runtime(?Store $store, AppStudioProject $project, string $name, string $primary, ?string $secondary, string $baseUrl, array $form, array $capabilityMenu): array
    {
        // Every value is the PROJECT'S store's own row or the platform default. The shared readers fall
        // back to the store of whoever is signed in, which would build one store's settings into another's app.
        $storeId = (int) $project->store_id;
        $code = OrderCurrencyStamp::configuredCodeFor($storeId) ?: OrderCurrencyStamp::DEFAULT_CODE;
        $symbol = OrderCurrencyStamp::configuredSymbolFor($storeId) ?? OrderCurrencyStamp::DEFAULT_SYMBOL;
        $chosen = is_array($form['capabilities'] ?? null) ? $form['capabilities'] : [];

        $features = [];
        foreach ((new AppStudioCapabilitySchema())->compose($capabilityMenu, $chosen) as $capability) {
            $features[$capability['key']] = $capability['selected'];
        }
        foreach (self::WITHOUT_AN_API as $feature) {
            $features[$feature] = false;
        }

        return [
            'schema_version' => 1,
            'store' => [
                'key' => (string) $project->store_key,
                'slug' => (string) ($store?->slug ?? ''),
                'display_name' => $name,
            ],
            'api' => ['base_url' => $baseUrl, 'backend' => self::API_BACKEND],
            'branding' => array_filter(['primary_color' => $primary, 'secondary_color' => $secondary, 'theme_mode' => 'system']),
            'locales' => [
                'default' => $this->setting($storeId, 'defult_language') === 'en' ? 'en' : 'ar',
                'supported' => [
                    ['code' => 'ar', 'name' => 'العربية', 'country' => 'SY', 'rtl' => true],
                    ['code' => 'en', 'name' => 'English', 'country' => 'US', 'rtl' => false],
                ],
            ],
            // The currency an order is stamped with; the running app then follows api/v1/config.
            'currencies' => [
                'default' => $code,
                'supported' => [[
                    'code' => $code,
                    'symbol' => CurrencySymbol::clean($symbol) ?: $code,
                    'decimals' => CurrencyDecimals::of($this->setting($storeId, CurrencyDecimals::SETTING)),
                    'position' => $this->setting($storeId, 'site_currency_symbol_position') === 'post' ? 'after' : 'before',
                ]],
            ],
            'features' => $features,
        ];
    }

    /** @return array<string,mixed> the merchant's PUBLIC publishing identity; never a key or a password */
    private function publishing(array $form, string $androidId, string $iosId, callable $error): array
    {
        $alias = self::text($form, 'upload_key_alias');
        if ($alias === '') {
            $error('upload_key_alias_required', 'upload_key_alias');
        } elseif (preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $alias) !== 1) {
            $error('upload_key_alias_invalid', 'upload_key_alias');
        }

        $fingerprint = self::text($form, 'upload_certificate_sha256');
        $hex = strtoupper(preg_replace('/[\s:-]/', '', $fingerprint) ?? '');
        if ($fingerprint !== '' && (preg_match('/^[0-9A-F]{64}$/D', $hex) !== 1 || trim($hex, '0') === '')) {
            $error('upload_certificate_invalid', 'upload_certificate_sha256');
            $hex = '';
        }

        $team = strtoupper(self::text($form, 'ios_team_id'));
        if ($team === '') {
            $error('ios_team_id_required', 'ios_team_id');
        } elseif (preg_match('/^[A-Z0-9]{10}$/D', $team) !== 1 || preg_match('/^(.)\1+$/D', $team) === 1) {
            $error('ios_team_id_invalid', 'ios_team_id');
        }

        $profile = self::text($form, 'provisioning_profile_name');
        if ($profile === '') {
            $error('provisioning_profile_required', 'provisioning_profile_name');
        } elseif (preg_match('/^[^<>&"\x00-\x1F]{1,100}$/D', $profile) !== 1 || self::isBuildSyntax($profile) || str_contains($profile, '//')) {
            $error('provisioning_profile_invalid', 'provisioning_profile_name');
        }

        return [
            'schema' => 1,
            'android' => array_filter([
                'application_id' => $androidId,
                'upload_key_alias' => $alias,
                'upload_certificate_sha256' => $hex === '' ? '' : implode(':', str_split($hex, 2)),
            ], static fn ($value) => $value !== ''),
            'ios' => [
                'bundle_id' => $iosId,
                'team_id' => $team,
                'provisioning_profile_name' => $profile,
                'push_environment' => 'production',
            ],
        ];
    }

    /**
     * Which upload fills which slot: the merchant's explicit choice, else the newest upload of the
     * kind for the icon and the two Firebase files.
     *
     * @return array<string,AppStudioAsset>
     */
    private function sources(array $form, iterable $assets, int $storeId, string $androidId, string $iosId, callable $error): array
    {
        $byId = [];
        $newest = [];
        foreach ($assets as $asset) {
            $byId[(int) $asset->id] = $asset;
            $newest[(string) $asset->kind] = $asset;
        }
        $chosen = is_array($form['assets'] ?? null) ? $form['assets'] : [];
        $sources = [];

        $kinds = array_fill_keys(self::IMAGE_SLOTS, AppStudioAsset::KIND_IMAGE)
            + ['firebase_android' => AppStudioAsset::KIND_FIREBASE_ANDROID, 'firebase_ios' => AppStudioAsset::KIND_FIREBASE_IOS];
        foreach ($kinds as $slot => $kind) {
            $id = $chosen[$slot] ?? null;
            if ($id !== null && $id !== '') {
                $asset = is_scalar($id) ? ($byId[(int) $id] ?? null) : null;
                if ($asset === null || (string) $asset->kind !== $kind) {
                    $error('asset_unavailable', $slot);
                    continue;
                }
                $sources[$slot] = $asset;
            } elseif (in_array($slot, ['app_icon', 'firebase_android', 'firebase_ios'], true) && isset($newest[$kind])) {
                $sources[$slot] = $newest[$kind];
            }
        }
        if (! isset($sources['app_logo']) && isset($sources['app_icon'])) {
            $sources['app_logo'] = $sources['app_icon'];
        }

        if (! isset($sources['app_icon']) && ! isset($chosen['app_icon'])) {
            $error('no_app_icon', 'app_icon');
        }
        foreach (['firebase_android' => $androidId, 'firebase_ios' => $iosId] as $slot => $applicationId) {
            if (! isset($sources[$slot])) {
                if (! isset($chosen[$slot])) {
                    $error("{$slot}_required", $slot);
                }
                continue;
            }
            if ($applicationId === '') {
                continue;
            }
            // The file must have been issued for THIS app, or push would silently not arrive.
            $appId = FirebaseAppRegistry::appId($sources[$slot], $applicationId);
            if ($appId === null) {
                $error('firebase_app_mismatch', $slot);
            } elseif ($this->registry->heldByAnotherStore($appId, $storeId)) {
                $error('firebase_app_already_registered', $slot);
            }
        }

        return $sources;
    }

    private function isPlaceholderId(string $id): bool
    {
        return $id === 'com.example' || str_starts_with($id, 'com.example.');
    }

    /** `#RRGGBB`, null when not given. */
    private function colour(array $form, string $key, callable $error): ?string
    {
        $value = ltrim(self::text($form, $key), '#');
        if ($value === '') {
            return null;
        }
        if (preg_match('/^[0-9A-Fa-f]{6}$/D', $value) !== 1) {
            $error("{$key}_invalid", $key);

            return null;
        }

        return '#' . strtoupper($value);
    }

    /** The newest value of one setting of ONE store, or null. */
    private function setting(int $storeId, string $name): ?string
    {
        $value = Setting::where('store_id', $storeId)->where('name', $name)->orderByDesc('id')->value('value');

        return $value === null ? null : (string) $value;
    }

    /**
     * One field of the saved form as one line of text: trimmed, characters no app file can hold collapsed
     * to a space. Anything that is not text is no text; a form is whatever the request sent.
     */
    public static function text(array $form, string $key): string
    {
        $value = $form[$key] ?? '';

        return is_scalar($value) ? self::trimmed(preg_replace('/[\x00-\x1F\x7F\x{FFFE}\x{FFFF}]+/u', ' ', (string) $value) ?? '') : '';
    }

    /** Without white space at its ends as the generator sees it: also a non-breaking space pasted from a document. */
    public static function trimmed(string $text): string
    {
        return preg_replace('/^[\s\x{FEFF}]+|(?<![\s\x{FEFF}])[\s\x{FEFF}]+$/Du', '', $text) ?? '';
    }

    /** Length as the generator counts it: in UTF-16 units, so an emoji is two. */
    private static function length(string $text): int
    {
        return intdiv(strlen((string) mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }

    /** A build tool would replace `$(...)` or `${...}` with a setting of its own; the generator refuses both. */
    private static function isBuildSyntax(string $text): bool
    {
        return str_contains($text, '$(') || str_contains($text, '${');
    }
}
