<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 07 (App Builder / منشئ تطبيقات المتجر) — AB-03, Amendment 04.
 *
 * The first two App Studio tables: one project per store, and the one mutable working draft of its
 * configuration. Data model is `app-unlock/docs/architecture/STORE-SYRIA-PLATFORM-INTEGRATION-DESIGN.md`
 * §4.1. Additive and reversible; idempotent with `Schema::hasTable` guards (the WorkDo module style).
 * No GATE-F table name is reused and NO money column lives here. `store_id` is the tenant discriminator;
 * tenancy is enforced by `BelongsToStore` + `scoped_models` AND an explicit per-caller 403 (§4.6) —
 * never by the scope alone (`null_tenant => 'open'`).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('app_studio_projects')) {
            Schema::create('app_studio_projects', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id');
                $table->unsignedBigInteger('owner_user_id');
                // `st_` + ULID (29 chars); opaque, stable, never updated.
                $table->char('store_key', 29);
                // active | suspended | archived
                $table->string('state', 16)->default('active');
                // pinned approved template revision for this project's generations; null = latest supported
                $table->string('template_pin', 32)->nullable();
                $table->timestamp('archived_at')->nullable();
                $table->timestamps();

                $table->unique('store_id');
                $table->unique('store_key');
                $table->index(['store_id', 'state']);
            });
        }

        if (! Schema::hasTable('app_studio_drafts')) {
            Schema::create('app_studio_drafts', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('project_id');
                // secret-free dashboard model; validated before it becomes a revision
                $table->longText('form_json')->nullable();
                $table->unsignedInteger('form_schema_version')->default(1);
                // optimistic-concurrency token, bumped on every save
                $table->unsignedInteger('row_version')->default(1);
                $table->unsignedBigInteger('base_revision_id')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();

                $table->unique('project_id');
            });
        }
    }

    public function down(): void
    {
        // Reversible, child first.
        Schema::dropIfExists('app_studio_drafts');
        Schema::dropIfExists('app_studio_projects');
    }
};
