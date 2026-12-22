<?php

namespace App\Services\AppStudio;

use App\Models\AppStudioAsset;
use App\Models\AppStudioDraft;
use App\Models\AppStudioExport;
use Illuminate\Support\Facades\DB;

/**
 * Phase 07 App Builder — which store a Firebase app belongs to (D-019: no Firebase app serves two
 * stores).
 *
 * The store whose app was built with it holds it: those apps are out there, whatever the store's form
 * says today. Before any build, the first store to upload an app's client file holds that app, unless
 * that store's own app turned out to be a different one. Without the exception a merchant with two stores
 * who once uploaded the wrong file could never use it in the right store: uploads are kept for good.
 * Without "first", anyone could take an app id out of a published app and lock its owner out.
 *
 * DELIBERATELY CROSS-TENANT, and it answers only yes or no: no caller learns which store, or that one
 * exists, beyond "already registered".
 */
final class FirebaseAppRegistry
{
    /** What a Firebase app id is written with. The generator checks its shape; here it must hold no LIKE wildcard. */
    public const APP_ID = '/^[A-Za-z0-9:.-]+$/D';

    /**
     * The Firebase app id a client file holds for ONE application id, or null when the file was not made
     * for it. An Android file lists every app of its Firebase project, so its first entry may be another.
     */
    public static function appId(AppStudioAsset $file, string $applicationId): ?string
    {
        return ((array) $file->meta)['app_ids'][$applicationId] ?? null;
    }

    public function heldByAnotherStore(string $clientAppId, int $storeId): bool
    {
        // By the file's whole list, not by `client_app_id`: the merchant may have chosen another of its
        // apps, or none yet, when it was uploaded.
        $files = DB::table('app_studio_assets')
            ->join('app_studio_projects', 'app_studio_assets.project_id', '=', 'app_studio_projects.id')
            ->whereIn('app_studio_assets.kind', [AppStudioAsset::KIND_FIREBASE_ANDROID, AppStudioAsset::KIND_FIREBASE_IOS])
            ->where('app_studio_assets.meta', 'like', '%"' . $clientAppId . '"%')
            ->orderBy('app_studio_assets.id')
            ->get(['app_studio_assets.id', 'app_studio_assets.kind', 'app_studio_assets.meta', 'app_studio_projects.id as project_id', 'app_studio_projects.store_id']);
        $apps = static fn (object $file): array => json_decode((string) $file->meta, true)['app_ids'] ?? [];

        // The names of the apps each of these files was built into.
        $built = DB::table('app_studio_revision_assets')
            ->join('app_studio_revisions', 'app_studio_revision_assets.revision_id', '=', 'app_studio_revisions.id')
            ->join('app_studio_exports', 'app_studio_revisions.id', '=', 'app_studio_exports.revision_id')
            ->whereIn('app_studio_revision_assets.asset_id', $files->pluck('id'))
            ->where('app_studio_exports.state', '!=', AppStudioExport::STATE_FAILED)
            ->distinct()
            ->get([
                'app_studio_revision_assets.asset_id',
                'app_studio_revisions.manifest_json->android->application_id as ' . AppStudioAsset::KIND_FIREBASE_ANDROID,
                'app_studio_revisions.manifest_json->ios->bundle_id as ' . AppStudioAsset::KIND_FIREBASE_IOS,
            ])
            ->groupBy('asset_id');
        foreach ($files as $file) {
            foreach ($built->get($file->id, []) as $app) {
                if (($apps($file)[$app->{$file->kind}] ?? null) === $clientAppId) {
                    return (int) $file->store_id !== $storeId;
                }
            }
        }

        foreach ($files as $file) {
            if ((int) $file->store_id === $storeId) {
                return false;
            }
            $own = $this->applicationId((int) $file->project_id, (string) $file->kind);
            // A form that names no app yet can only mean the one app of a file that holds one.
            if ($own === '' ? array_values($apps($file)) === [$clientAppId] : ($apps($file)[$own] ?? null) === $clientAppId) {
                return true;
            }
        }

        return false;
    }

    /** The application id a project's saved form names for a platform, or '' while it names none. */
    public function applicationId(int $projectId, string $kind): string
    {
        $form = json_decode((string) AppStudioDraft::where('project_id', $projectId)->value('form_json'), true);
        $form = is_array($form) ? $form : [];
        $android = AppStudioManifestCompiler::text($form, 'android_application_id');

        return $kind === AppStudioAsset::KIND_FIREBASE_IOS
            ? (AppStudioManifestCompiler::text($form, 'ios_bundle_id') ?: $android)
            : $android;
    }
}
