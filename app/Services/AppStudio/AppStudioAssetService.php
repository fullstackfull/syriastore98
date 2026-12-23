<?php

namespace App\Services\AppStudio;

use App\Models\AppStudioAsset;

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
 * other store ({@see FirebaseAppRegistry}).
 *
 * A refusal's message is a stable CODE, not a sentence: the door says it in words.
 */
class AppStudioAssetService
{
    /** A merchant image upload limit (§6.3): 2 MiB. */
    private const MAX_IMAGE_BYTES = 2 * 1024 * 1024;

    /** A Firebase client file upload limit (§6.3): 256 KiB. */
    private const MAX_FIREBASE_BYTES = 256 * 1024;

    public function __construct(
        private readonly AppStudioProjectService $projects,
        private readonly AppStudioAssetBlobs $blobs = new AppStudioAssetBlobs(),
        private readonly FirebaseAppRegistry $registry = new FirebaseAppRegistry(),
    ) {
    }

    /**
     * Store an image asset (icon / onboarding image). The type is read from the BYTES, not an
     * extension; only PNG and WebP are accepted (§4.3). Returns the existing asset when the same bytes
     * were already stored for this project (content addressing).
     */
    public function recordImageAsset(int $projectId, int $callerStoreId, string $bytes, ?string $originalName = null, ?int $userId = null): AppStudioAsset
    {
        $project = $this->projects->findForStore($projectId, $callerStoreId);

        abort_if($bytes === '', 422, 'file_empty');
        abort_if(strlen($bytes) > self::MAX_IMAGE_BYTES, 422, 'image_file_too_big');

        $mediaType = $this->sniffImageType($bytes);
        abort_if($mediaType === null, 422, 'image_type_unsupported');

        [$width, $height] = $this->imageDimensions($bytes);

        return $this->blobs->put((int) $project->id, AppStudioAsset::KIND_IMAGE, $bytes, [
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
            'unknown_kind'
        );
        abort_if($bytes === '', 422, 'file_empty');
        abort_if(strlen($bytes) > self::MAX_FIREBASE_BYTES, 422, 'firebase_file_too_big');

        // REFUSE server-side credentials BEFORE storing anything; the message never echoes the content.
        abort_if($this->looksLikeServerCredential($bytes), 422, 'firebase_admin_credentials_present');

        $summary = $this->firebaseSummary($kind, $bytes, $this->registry->applicationId((int) $project->id, $kind));
        abort_if($summary === null, 422, 'firebase_file_unreadable');
        $clientAppId = $summary['client_app_id'];

        // D-019: the same Firebase mobile app must not be registered by two stores. Refuse generically,
        // without naming the other store. Asked again when a build is prepared, because the file may
        // hold several apps and the merchant may name this one only later.
        abort_if(
            $clientAppId !== null && $this->registry->heldByAnotherStore($clientAppId, (int) $project->store_id),
            409,
            'firebase_app_already_registered'
        );

        return $this->blobs->put((int) $project->id, $kind, $bytes, [
            'media_type' => $kind === AppStudioAsset::KIND_FIREBASE_IOS ? 'application/x-plist' : 'application/json',
            'width' => null,
            'height' => null,
            'original_name' => $this->sanitiseName($originalName),
            'client_app_id' => $clientAppId,
            'meta' => $summary['meta'],
            'created_by' => $userId,
        ]);
    }

    /** Every asset the merchant UPLOADED to a caller-owned project — authorised through the project. */
    public function assetsForStore(int $projectId, int $callerStoreId)
    {
        $project = $this->projects->findForStore($projectId, $callerStoreId);

        return AppStudioAsset::where('project_id', $project->id)
            ->where('kind', '!=', AppStudioAsset::KIND_DERIVED)
            ->orderBy('id')
            ->get();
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
     * The NON-SECRET summary of a Firebase client file (§4.4), or null when the file cannot be read as one.
     * Never copies the API key. A readable file that lacks something is summarised as far as it goes: the
     * generator's own `--check` makes the authoritative validation.
     *
     * It must read the same app out of a file as the generator does (`firebase_client_config.dart`), or a
     * store could build with an app that the check for another store's app never saw.
     *
     * `client_app_id` is the app this file is for: the entry for the project's own application id, or the
     * only entry. A file of several apps that names none of them as this one has no `client_app_id` yet.
     *
     * @return array{client_app_id:?string, meta:array<string,mixed>}|null
     */
    private function firebaseSummary(string $kind, string $bytes, string $applicationId): ?array
    {
        if (! mb_check_encoding($bytes, 'UTF-8') || str_contains($bytes, "\0")) {
            return null;
        }

        if ($kind === AppStudioAsset::KIND_FIREBASE_ANDROID) {
            $decoded = json_decode($bytes, true);
            if (! is_array($decoded) || ! str_starts_with(ltrim($bytes), '{')) {
                return null;
            }

            $info = is_array($decoded['project_info'] ?? null) ? $decoded['project_info'] : [];
            $appIds = $this->androidAppIds($decoded);
            $packageName = array_key_exists($applicationId, $appIds) ? $applicationId : array_key_first($appIds);

            return [
                'client_app_id' => isset($appIds[$applicationId]) || count($appIds) === 1 ? $appIds[$packageName] : null,
                'meta' => [
                    'project_id' => $this->stringOrNull($info['project_id'] ?? null),
                    'project_number' => $this->stringOrNull($info['project_number'] ?? null),
                    'storage_bucket' => $this->stringOrNull($info['storage_bucket'] ?? null),
                    'application_id' => $packageName,
                    'app_ids' => $appIds,
                ],
            ];
        }

        $values = $this->plistValues($bytes);
        if ($values === null) {
            return null;
        }
        $appId = $this->appId($this->stringOrNull($values['GOOGLE_APP_ID'] ?? null));
        $bundleId = $this->stringOrNull($values['BUNDLE_ID'] ?? null);

        return [
            'client_app_id' => $appId,
            'meta' => [
                'project_id' => $this->stringOrNull($values['PROJECT_ID'] ?? null),
                'project_number' => $this->stringOrNull($values['GCM_SENDER_ID'] ?? null),
                'storage_bucket' => $this->stringOrNull($values['STORAGE_BUCKET'] ?? null),
                'application_id' => $bundleId,
                'app_ids' => $appId === null || $bundleId === null ? [] : [$bundleId => $appId],
            ],
        ];
    }

    /**
     * Every Android app in the file: package name => Firebase app id. One Firebase project may hold
     * several apps (about 30 at most), and its file lists them all. A package listed with two different
     * ids has none here: which of the two ends up in the app is up to who reads the file.
     *
     * @return array<string,string>
     */
    private function androidAppIds(array $decoded): array
    {
        $ids = [];
        foreach (is_array($decoded['client'] ?? null) ? $decoded['client'] : [] as $client) {
            $name = $this->stringOrNull(data_get($client, 'client_info.android_client_info.package_name'));
            $appId = $this->appId($this->stringOrNull(data_get($client, 'client_info.mobilesdk_app_id')));
            if ($name !== null && $appId !== null) {
                $ids[$name][$appId] = $appId;
            }
        }
        $ids = array_filter($ids, static fn (array $of) => count($of) === 1);

        return array_map('current', array_slice($ids, 0, 50, true));
    }

    private function appId(?string $value): ?string
    {
        return $value !== null && preg_match(FirebaseAppRegistry::APP_ID, $value) === 1 ? $value : null;
    }

    /**
     * The texts of a property list's top dictionary, or null when the file is not a property list. A key
     * that stands there twice is left out: readers disagree about which of the two counts.
     *
     * @return array<string,string>|null
     */
    private function plistValues(string $bytes): ?array
    {
        // Read as UTF-8 whatever its first line says, as the generator reads it. No such file defines entities.
        $xml = (string) preg_replace('/^(?:\xEF\xBB\xBF)?\s*<\?xml.*?\?>/s', '', $bytes);
        $document = new \DOMDocument();
        $before = libxml_use_internal_errors(true);
        $readable = $xml !== '' && ! str_contains($xml, '<!ENTITY') && $document->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($before);
        $dict = $readable && $document->documentElement->nodeName === 'plist' ? $document->documentElement->firstElementChild : null;
        if ($dict?->nodeName !== 'dict') {
            return null;
        }

        $values = [];
        $key = null;
        for ($element = $dict->firstElementChild; $element !== null; $element = $element->nextElementSibling) {
            if ($element->nodeName === 'string' && $key !== null) {
                $values[$key][] = $element->textContent;
            }
            $key = $element->nodeName === 'key' ? AppStudioManifestCompiler::trimmed($element->textContent) : null;
        }

        return array_map('current', array_filter($values, static fn (array $of) => count($of) === 1));
    }

    private function stringOrNull(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }
        $value = AppStudioManifestCompiler::trimmed((string) $value);

        // No id or name in these files is longer than the column that holds it, or has a control character in it.
        return $value === '' || strlen($value) > 191 || preg_match('/[\x00-\x1F\x7F]/', $value) === 1 ? null : $value;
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
