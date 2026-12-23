<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 07 (App Builder / منشئ تطبيقات المتجر) — AB-03 slice 2b, Amendment 04.
 *
 * Content-addressed asset blobs (design §4.1/§4.3) and the binding that fixes which asset fills which
 * manifest slot in a frozen revision (§4.2 I-2). Addressing is PER PROJECT, not global (§4.3): one
 * merchant must never learn that another holds an identical file, so the unique key is
 * `(project_id, sha256, kind)`. Blobs live on a private disk (§6.1), never served by URL; the row holds
 * only the storage path and a non-secret summary. Firebase client files keep `client_app_id` indexed so
 * the same mobile app registered by two stores can be refused (§4.4, D-019).
 *
 * Additive and reversible with `Schema::hasTable` guards (the WorkDo module style); no money column and
 * no GATE-F table name. Assets are never overwritten (§4.2 I-5) and deleted only by retention.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('app_studio_assets')) {
            Schema::create('app_studio_assets', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('project_id');
                $table->char('sha256', 64);
                // image | firebase_android | firebase_ios
                $table->string('kind', 24);
                $table->string('media_type', 64)->nullable();
                $table->unsignedBigInteger('size_bytes')->default(0);
                $table->unsignedInteger('width')->nullable();
                $table->unsignedInteger('height')->nullable();
                // sanitised display text only; NEVER part of a storage path
                $table->string('original_name', 191)->nullable();
                // app-studio/{project_id}/assets/{sha[0:2]}/{sha} on the private disk
                $table->string('storage_path', 191);
                // Firebase mobile app id (D-019 cross-store refusal); null for images
                $table->string('client_app_id', 191)->nullable();
                // parsed NON-SECRET summary only — never an API key, token or private key
                $table->json('meta')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                // §4.2 I-5: assets are immutable — created_at only.
                $table->timestamp('created_at')->nullable();

                $table->unique(['project_id', 'sha256', 'kind']);
                $table->index('client_app_id');
                $table->index(['project_id', 'kind']);
            });
        }

        if (! Schema::hasTable('app_studio_revision_assets')) {
            Schema::create('app_studio_revision_assets', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('revision_id');
                // a manifest slot (e.g. app_icon, firebase_android, firebase_ios)
                $table->string('slot', 64);
                $table->unsignedBigInteger('asset_id');
                // the safe relative path the generator bundle places the file at
                $table->string('bundle_path', 191)->nullable();

                $table->unique(['revision_id', 'slot']);
                $table->index('asset_id');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('app_studio_revision_assets');
        Schema::dropIfExists('app_studio_assets');
    }
};
