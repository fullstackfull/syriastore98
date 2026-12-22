<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 07 (App Builder / منشئ تطبيقات المتجر) — AB-03 slice 2c-i, Amendment 04.
 *
 * Two tables (design §4.1):
 *
 * `app_studio_template_versions` — the registry of generator inputs an export is built from. A version
 * is PLATFORM-level (no `store_id`): it names a template tree (`tree_sha256`), the generator version and
 * worker image (`image_ref`) that produce it, the manifest schemas it accepts, and a `status` that only
 * moves FORWARD (`draft` → `supported` → `deprecated` → `withdrawn`, §4.2 I-6). `tree_sha256`/`image_ref`
 * are frozen once `supported`.
 *
 * `app_studio_checks` — the result of a generator `--check` of a project's draft (project-scoped data):
 * the draft digest it was run over, the template/generator versions, a state, and issues (code/field/
 * severity only — never manifest content). Transient: pruned after 7 days (§6.2).
 *
 * Additive and reversible with `Schema::hasTable` guards; no money column and no GATE-F table name.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('app_studio_template_versions')) {
            Schema::create('app_studio_template_versions', function (Blueprint $table) {
                $table->id();
                $table->string('template_id', 64);
                $table->string('version', 16);
                // draft | supported | deprecated | withdrawn (forward-only, I-6)
                $table->string('status', 16)->default('draft');
                $table->char('tree_sha256', 64)->nullable();
                $table->string('generator_version', 16)->nullable();
                // the manifest schema versions this template accepts
                $table->json('manifest_schemas')->nullable();
                $table->json('toolchain')->nullable();
                // worker image digest that builds this version
                $table->string('image_ref', 191)->nullable();
                $table->timestamp('released_at')->nullable();
                $table->string('notes', 191)->nullable();
                $table->timestamps();

                $table->unique(['template_id', 'version']);
                $table->index('status');
            });
        }

        if (! Schema::hasTable('app_studio_checks')) {
            Schema::create('app_studio_checks', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('project_id');
                $table->char('draft_sha256', 64);
                $table->string('template_version', 16)->nullable();
                $table->string('generator_version', 16)->nullable();
                // pending | passed | failed
                $table->string('state', 16)->default('pending');
                // code / field / severity only — never manifest content
                $table->json('issues_json')->nullable();
                $table->unsignedBigInteger('requested_by')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->timestamps();

                $table->index(['project_id', 'draft_sha256']);
                $table->index(['project_id', 'id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('app_studio_checks');
        Schema::dropIfExists('app_studio_template_versions');
    }
};
