<?php

namespace App\Services\AppStudio;

use App\Models\AppStudioAsset;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Phase 07 App Builder (Amendment 04, AB-03 slice 2b) — content-addressed asset intake for a project
 * (design §4.3/§4.4).
 *
 * TENANCY: every method authorises the project through {@see AppStudioProjectService::findForStore()}
 * (the explicit 403 ownership check, the scope is never the only guard) and reaches assets only through
 * the authorised project; an asset id is never bound from request input.
 *
 * CONTENT ADDRESSING (§4.3): a blob is stored once per project at
 * `app-studio/{project_id}/assets/{sha[0:2]}/{sha}` on the PRIVATE `app_studio` disk; the row is unique
 * on `(project_id, sha256, kind)`, so re-uploading the same bytes returns the existing asset. Addressing
 * is per project, never global — one merchant must not learn another holds an identical file.
 *
 * FIREBASE SAFETY (§4.4, D-019): a client file carrying server-side credentials (service account,
 * private key, client secret) is REFUSED before anything is stored (`firebase_admin_credentials_present`)
 * and its bytes are discarded. `meta` keeps only the parsed non-secret summary (project id/number,
 * application id, bucket) — never the API key inside the file. The same Firebase mobile app registered
 * by a different store is refused generically (`firebase_app_already_registered`) without naming the
 * other store.
 */
class AppStudioAssetService
{
    private const DISK = 'app_studio';

    /** A merchant image upload limit (§6.3): 2 MiB. */
    private const MAX_IMAGE_BYTES = 2 * 1024 * 1024;

    /** A Firebase client file upload limit (§6.3): 256 KiB. */
    private const MAX_FIREBASE_BYTES = 256 * 1024;

    public function __construct(private readonly AppStudioProjectService $projects)
    {
    }

    /**
     * Store an image asset (icon / onboarding image). The type is read from the BYTES, not an
     * extension; only PNG and WebP are accepted (§4.3). Returns the existing asset when the same bytes
     * were already stored for this project (content addressing).
     */
    public function recordImageAsset(int $projectId, int $callerStoreId, string $bytes, ?string $originalName = null, ?int $userId = null): AppStudioAsset
    {
        $project = $this->projects->findForStore($projectId, $callerStoreId);

        abort_if($bytes === '', 422, 'The uploaded image is empty.');
        abort_if(strlen($bytes) > self::MAX_IMAGE_BYTES, 422, 'The image is larger than 2 MiB.');

        $mediaType = $this->sniffImageType($bytes);
        abort_if($mediaType === null, 422, 'Only PNG or WebP images are accepted.');

        [$width, $height] = $this->imageDimensions($bytes);

        return $this->store((int) $project->id, AppStudioAsset::KIND_IMAGE, $bytes, [
            'media_type' => $mediaType,
            'width' => $width,
            'height' => $height,
            'original_name' => $this->sanitiseName($originalName),
            'client_app_id' => null,
            'meta' => null,
            'created_by' => $userId,
        ]);
    }

    /**
     * Store a Firebase CLIENT file. `$kind` must be `firebase_android` (google-services.json) or
     * `firebase_ios` (GoogleService-Info.plist). Server-side credential material is refused and
     * discarded; `meta` carries only the non-secret summary; a cross-store duplicate app id is refused.
     */
    public function recordFirebaseAsset(int $projectId, int $callerStoreId, string $kind, string $bytes, ?string $originalName = null, ?int $userId = null): AppStudioAsset
    {
        $project = $this->projects->findForStore($projectId, $callerStoreId);

        abort_unless(
            in_array($kind, [AppStudioAsset::KIND_FIREBASE_ANDROID, AppStudioAsset::KIND_FIREBASE_IOS], true),
            422,
            'Unknown Firebase file kind.'
        );
        abort_if($bytes === '', 422, 'The uploaded file is empty.');
        abort_if(strlen($bytes) > self::MAX_FIREBASE_BYTES, 422, 'The Firebase file is larger than 256 KiB.');

        // REFUSE server-side credentials BEFORE storing anything; the message never echoes the content.
        abort_if($this->looksLikeServerCredential($bytes), 422, 'firebase_admin_credentials_present');

        $summary = $this->firebaseSummary($kind, $bytes);
        $clientAppId = $summary['client_app_id'] ?? null;

        // D-019: the same Firebase mobile app must not be registered by two stores. Refuse generically,
        // without naming the other store, when another store's project already holds this app id.
        if ($clientAppId !== null) {
            $collision = DB::table('app_studio_assets')
                ->join('app_studio_projects', 'app_studio_assets.project_id', '=', 'app_studio_projects.id')
                ->where('app_studio_assets.client_app_id', $clientAppId)
                ->where('app_studio_projects.store_id', '!=', (int) $project->store_id)
                ->exists();
            abort_if($collision, 409, 'firebase_app_already_registered');
        }

        return $this->store((int) $project->id, $kind, $bytes, [
            'media_type' => $kind === AppStudioAsset::KIND_FIREBASE_IOS ? 'application/x-plist' : 'application/json',
            'width' => null,
            'height' => null,
            'original_name' => $this->sanitiseName($originalName),
            'client_app_id' => $clientAppId,
            'meta' => $summary['meta'] ?? null,
            'created_by' => $userId,
        ]);
    }

    /** Every asset of a caller-owned project — authorised through the project. */
    public function assetsForStore(int $projectId, int $callerStoreId)
    {
        $project = $this->projects->findForStore($projectId, $callerStoreId);

        return AppStudioAsset::where('project_id', $project->id)->orderBy('id')->get();
    }

    /**
     * Content-addressed upsert: store the blob once at its hashed path and insert the row, or return the
     * existing asset for the same `(project_id, sha256, kind)`.
     *
     * @param  array<string,mixed>  $attributes
     */
    private function store(int $projectId, string $kind, string $bytes, array $attributes): AppStudioAsset
    {
        $sha = hash('sha256', $bytes);
        $path = "app-studio/{$projectId}/assets/" . substr($sha, 0, 2) . "/{$sha}";

        return DB::transaction(function () use ($projectId, $kind, $bytes, $attributes, $sha, $path) {
            $existing = AppStudioAsset::where('project_id', $projectId)
                ->where('sha256', $sha)
                ->where('kind', $kind)
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            // Write the blob to the private disk only once; a re-upload hits the row above and never
            // rewrites (assets are immutable, §4.2 I-5).
            if (! Storage::disk(self::DISK)->exists($path)) {
                Storage::disk(self::DISK)->put($path, $bytes);
            }

            $asset = new AppStudioAsset();
            $asset->project_id = $projectId;
            $asset->sha256 = $sha;
            $asset->kind = $kind;
            $asset->media_type = $attributes['media_type'];
            $asset->size_bytes = strlen($bytes);
            $asset->width = $attributes['width'];
            $asset->height = $attributes['height'];
            $asset->original_name = $attributes['original_name'];
            $asset->storage_path = $path;
            $asset->client_app_id = $attributes['client_app_id'];
            $asset->meta = $attributes['meta'];
            $asset->created_by = $attributes['created_by'];
            $asset->created_at = now();
            $asset->save();

            return $asset;
        });
    }

    /** PNG or WebP by magic bytes, or null. The extension is never trusted (§4.3). */
    private function sniffImageType(string $bytes): ?string
    {
        if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            return 'image/png';
        }

        if (strlen($bytes) >= 12 && str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') {
            return 'image/webp';
        }

        return null;
    }

    /** @return array{0:?int,1:?int} width, height — best effort (null when unavailable). */
    private function imageDimensions(string $bytes): array
    {
        if (function_exists('getimagesizefromstring')) {
            $info = @getimagesizefromstring($bytes);
            if (is_array($info) && isset($info[0], $info[1])) {
                return [(int) $info[0], (int) $info[1]];
            }
        }

        // PNG IHDR fallback: width/height are big-endian uint32 at offsets 16 and 20.
        if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n") && strlen($bytes) >= 24) {
            $dims = unpack('Nwidth/Nheight', substr($bytes, 16, 8));
            if ($dims !== false) {
                return [(int) $dims['width'], (int) $dims['height']];
            }
        }

        return [null, null];
    }

    /**
     * Does the file text carry server-side credential material? Mirrors the generator's
     * `_serverSideSecret` markers (`firebase_client_config.dart`). Matching is on text; nothing of the
     * matched content is echoed anywhere.
     */
    private function looksLikeServerCredential(string $text): bool
    {
        $pattern = '/"type"\s*:\s*"service_account"'
            . '|"private_key(_id)?"\s*:'
            . '|"client_secret"\s*:'
            . '|-----BEGIN [A-Z ]*PRIVATE KEY-----'
            . '|<key>\s*(private_key|client_secret)\s*<\/key>/i';

        return preg_match($pattern, $text) === 1;
    }

    /**
     * The NON-SECRET summary of a Firebase client file (§4.4). Never copies the API key. Tolerant of a
     * malformed file: returns an empty summary rather than throwing (the generator's own `--check`
     * makes the authoritative validation; this is for the dashboard).
     *
     * @return array{client_app_id:?string, meta:?array<string,mixed>}
     */
    private function firebaseSummary(string $kind, string $bytes): array
    {
        if ($kind === AppStudioAsset::KIND_FIREBASE_ANDROID) {
            $decoded = json_decode($bytes, true);
            if (! is_array($decoded)) {
                return ['client_app_id' => null, 'meta' => null];
            }

            $info = is_array($decoded['project_info'] ?? null) ? $decoded['project_info'] : [];
            $firstClient = is_array($decoded['client'][0] ?? null) ? $decoded['client'][0] : [];
            $clientInfo = is_array($firstClient['client_info'] ?? null) ? $firstClient['client_info'] : [];
            $appId = $this->stringOrNull($clientInfo['mobilesdk_app_id'] ?? null);
            $packageName = null;
            if (isset($clientInfo['android_client_info']['package_name'])) {
                $packageName = $this->stringOrNull($clientInfo['android_client_info']['package_name']);
            }

            return [
                'client_app_id' => $appId,
                'meta' => [
                    'project_id' => $this->stringOrNull($info['project_id'] ?? null),
                    'project_number' => $this->stringOrNull($info['project_number'] ?? null),
                    'storage_bucket' => $this->stringOrNull($info['storage_bucket'] ?? null),
                    'application_id' => $packageName,
                ],
            ];
        }

        // iOS plist — a light scan for the public keys only; never the API key value.
        $appId = $this->plistString($bytes, 'GOOGLE_APP_ID');

        return [
            'client_app_id' => $appId,
            'meta' => [
                'project_id' => $this->plistString($bytes, 'PROJECT_ID'),
                'project_number' => $this->plistString($bytes, 'GCM_SENDER_ID'),
                'storage_bucket' => $this->plistString($bytes, 'STORAGE_BUCKET'),
                'application_id' => $this->plistString($bytes, 'BUNDLE_ID'),
            ],
        ];
    }

    /** Read one `<key>NAME</key><string>VALUE</string>` pair from a plist, or null. */
    private function plistString(string $plist, string $key): ?string
    {
        $pattern = '/<key>\s*' . preg_quote($key, '/') . '\s*<\/key>\s*<string>(.*?)<\/string>/s';
        if (preg_match($pattern, $plist, $m) === 1) {
            return $this->stringOrNull(trim($m[1]));
        }

        return null;
    }

    private function stringOrNull(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /** Display text only; stripped of any path characters so it can never become part of a path. */
    private function sanitiseName(?string $name): ?string
    {
        if ($name === null) {
            return null;
        }
        $name = basename($name);
        $name = preg_replace('/[^A-Za-z0-9._ -]/', '', $name) ?? '';
        $name = trim($name);

        return $name === '' ? null : mb_substr($name, 0, 191);
    }
}
