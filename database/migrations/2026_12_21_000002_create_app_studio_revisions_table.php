<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 07 (App Builder / منشئ تطبيقات المتجر) — AB-03 slice 2a, Amendment 04.
 *
 * `app_studio_revisions`: a FROZEN, immutable snapshot of a project's configuration
 * (`app-unlock/docs/architecture/STORE-SYRIA-PLATFORM-INTEGRATION-DESIGN.md` §4.1, immutability rules
 * §4.2). A revision is what an export is built from — never the live draft — so once written it is
 * append-only (I-1): the model refuses update/delete, the table has NO `updated_at`, and a correction
 * is a NEW revision whose `parent_revision_id` points at the old one.
 *
 * `manifest_json` is the canonical text (I-7) and `manifest_sha256` its digest, computed by the
 * platform; `asset_set_sha256` fixes the set of bound assets (the binding table arrives with the asset
 * slice). Nothing here is money or a GATE-F name; additive and reversible with a `Schema::hasTable`
 * guard (the WorkDo module style). Tenancy is the project's: a revision is reached only through its
 * owning project, which `BelongsToStore` + an explicit per-caller 403 guard (§4.6).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('app_studio_revisions')) {
            Schema::create('app_studio_revisions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('project_id');
                // 1-based, allocated per project; unique with project_id below
                $table->unsignedInteger('revision_no');
                // the revision this one corrects/supersedes, or null for the first
                $table->unsignedBigInteger('parent_revision_id')->nullable();
                $table->unsignedInteger('manifest_schema_version')->default(1);
                // canonical manifest text (I-7: keys sorted, 2-space indent, LF, one trailing newline)
                $table->longText('manifest_json');
                $table->char('manifest_sha256', 64);
                // digest over the bound asset set; the empty-set digest until assets are bound
                $table->char('asset_set_sha256', 64);
                $table->unsignedBigInteger('created_by')->nullable();
                $table->string('note', 191)->nullable();
                // I-1: append-only — NO updated_at; created_at only, set explicitly.
                $table->timestamp('created_at')->nullable();

                $table->unique(['project_id', 'revision_no']);
                $table->index(['project_id', 'id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('app_studio_revisions');
    }
};
