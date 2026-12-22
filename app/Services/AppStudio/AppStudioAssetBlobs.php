<?php

namespace App\Services\AppStudio;

use App\Models\AppStudioAsset;
use App\Models\AppStudioProject;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemException;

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
     * same `(project_id, sha256, kind)`. Aborts 507 when the project's storage is full and 503 when the
     * disk did not take the file; no row is written for a file that is not there.
     *
     * @param  array<string,mixed>  $attributes
     */
    public function put(int $projectId, string $kind, string $bytes, array $attributes): AppStudioAsset
    {
        return DB::transaction(function () use ($projectId, $kind, $bytes, $attributes): AppStudioAsset {
            // One file of a project at a time: several at once would each find room for itself alone.
            AppStudioProject::withoutGlobalScopes()->whereKey($projectId)->lockForUpdate()->value('id');

            return $this->store($projectId, $kind, $bytes, $attributes);
        });
    }

    /** @param array<string,mixed> $attributes */
    private function store(int $projectId, string $kind, string $bytes, array $attributes): AppStudioAsset
    {
        $sha = hash('sha256', $bytes);
        $path = "app-studio/{$projectId}/assets/" . substr($sha, 0, 2) . "/{$sha}";
        $same = fn () => AppStudioAsset::where('project_id', $projectId)->where('sha256', $sha)->where('kind', $kind);

        $existing = $same()->first();
        if ($existing !== null) {
            // Its file may have been lost, and sending it again is how it comes back.
            $this->write($path, $bytes, $sha);

            return $existing;
        }

        $this->assertRoomFor($projectId, [$bytes]);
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
        $this->write($path, $bytes, $sha); // once the row is complete: a value that cannot be stored leaves no file behind
        try {
            $asset->save();
        } catch (UniqueConstraintViolationException) {
            // The same file sent twice at once: the other request stored it first. A locking read, because
            // a plain one inside a transaction would still see the time before that.
            return $same()->sharedLock()->firstOrFail();
        }

        return $asset;
    }

    /**
     * Refuse (507) files that would take the project past `app_studio.max_project_asset_bytes` or
     * `app_studio.max_project_assets`. A caller storing several asks for all of them first: rows rolled
     * back halfway would leave files nobody counts.
     *
     * @param  array<int,string>  $files
     */
    public function assertRoomFor(int $projectId, array $files): void
    {
        $new = [];
        foreach ($files as $bytes) {
            $new[hash('sha256', $bytes)] = strlen($bytes);
        }
        $stored = AppStudioAsset::where('project_id', $projectId)->whereIn('sha256', array_keys($new))->pluck('sha256')->all();
        $added = array_diff_key($new, array_flip($stored));
        $kept = AppStudioAsset::where('project_id', $projectId);

        abort_if(
            $added !== [] && ((int) $kept->sum('size_bytes') + array_sum($added) > (int) config('app_studio.max_project_asset_bytes')
                || $kept->count() + count($added) > (int) config('app_studio.max_project_assets')),
            507,
            'storage_full'
        );
    }

    /** The path is the content's own hash, so this never replaces good bytes with other ones (I-5). */
    private function write(string $path, string $bytes, string $sha): void
    {
        if ($this->read($path, $sha) !== null) {
            return;
        }
        try {
            $stored = Storage::disk(self::DISK)->put($path, $bytes);
        } catch (FilesystemException) {
            $stored = false;
        }
        abort_unless($stored, 503, 'storage_unavailable');
    }

    /** The stored bytes, or null when they are absent or are no longer the bytes the row names. */
    public function read(string $storagePath, string $sha256): ?string
    {
        $bytes = Storage::disk(self::DISK)->get($storagePath);

        return is_string($bytes) && hash_equals($sha256, hash('sha256', $bytes)) ? $bytes : null;
    }
}
