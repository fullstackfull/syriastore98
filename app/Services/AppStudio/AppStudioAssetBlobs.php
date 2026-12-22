<?php

namespace App\Services\AppStudio;

use App\Models\AppStudioAsset;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Phase 07 App Builder — the content-addressed blob store under `app_studio_assets` (design §4.2 I-5).
 *
 * It makes NO tenant decision: every caller has already authorised the project it passes
 * ({@see AppStudioProjectService::findForStore()}). It exists so the merchant upload path and the
 * artwork derived from it when a revision is frozen are stored by one piece of code.
 */
final class AppStudioAssetBlobs
{
    private const DISK = 'app_studio';

    /**
     * Store the blob once at its hashed path and insert the row, or return the existing asset for the
     * same `(project_id, sha256, kind)`.
     *
     * @param  array<string,mixed>  $attributes
     */
    public function put(int $projectId, string $kind, string $bytes, array $attributes): AppStudioAsset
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
            $asset->width = $attributes['width'] ?? null;
            $asset->height = $attributes['height'] ?? null;
            $asset->original_name = $attributes['original_name'] ?? null;
            $asset->storage_path = $path;
            $asset->client_app_id = $attributes['client_app_id'] ?? null;
            $asset->meta = $attributes['meta'] ?? null;
            $asset->created_by = $attributes['created_by'] ?? null;
            $asset->created_at = now();
            $asset->save();

            return $asset;
        });
    }

    /** The stored bytes, or null when they are absent or are no longer the bytes the row names. */
    public function read(string $storagePath, string $sha256): ?string
    {
        $bytes = Storage::disk(self::DISK)->get($storagePath);

        return is_string($bytes) && hash_equals($sha256, hash('sha256', $bytes)) ? $bytes : null;
    }
}
