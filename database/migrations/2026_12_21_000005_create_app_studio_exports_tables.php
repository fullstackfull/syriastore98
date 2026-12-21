<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 07 (App Builder / منشئ تطبيقات المتجر) — AB-03 slice 2c-ii, Amendment 04.
 *
 * The generation request/result machine (design §4.1, immutability §4.2):
 *
 * `app_studio_exports` — one generation request and its result. It references exactly ONE revision and
 * ONE template version (I-3), both written at insert and never changed. `dedupe_key` is
 * `sha256(revision_id | template_version | generator_version)` while the export is live
 * (`queued`/`claimed`/`running`/`succeeded`) and NULL once it has failed or expired, so a second request
 * returns the existing export and a failed/expired one does not block a retry (a portable stand-in for a
 * partial unique index — NULLs do not collide in a unique index). Result hashes are written once at
 * success (I-4). Indexes `(state, deliver_after, id)` (the worker's pending scan) and `(project_id, id)`.
 *
 * `app_studio_export_events` — append-only state transitions (an ordinary `audit_logs` row has no
 * append-only enforcement, §4.5, so export state changes are also written here, I-8). `detail` is 191
 * chars of code/reason text — never manifest content or a secret.
 *
 * Additive and reversible with `Schema::hasTable` guards; NO money column and no GATE-F table name. No
 * production signing secret or Firebase Admin key is ever stored here (Amendment 04 boundary).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('app_studio_exports')) {
            Schema::create('app_studio_exports', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('project_id');
                $table->unsignedBigInteger('revision_id');
                $table->string('template_version', 16);
                $table->string('generator_version', 16);
                // queued | claimed | running | succeeded | failed | expired
                $table->string('state', 16);
                // NULL once failed/expired/deleted so a retry is not blocked (I-3)
                $table->char('dedupe_key', 64)->nullable()->unique();
                $table->unsignedSmallInteger('attempts')->default(0);
                $table->timestamp('deliver_after')->nullable();
                $table->unsignedBigInteger('claimed_by')->nullable();
                $table->timestamp('lease_expires_at')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->string('failure_class', 48)->nullable();
                $table->json('issues_json')->nullable();
                // result identity — written once at success (I-4)
                $table->char('manifest_sha256', 64)->nullable();
                $table->char('template_tree_sha256', 64)->nullable();
                $table->char('source_tree_sha256', 64)->nullable();
                $table->char('archive_sha256', 64)->nullable();
                $table->unsignedBigInteger('archive_size')->nullable();
                $table->string('archive_path', 191)->nullable();
                $table->unsignedInteger('file_count')->nullable();
                $table->string('last_error', 191)->nullable();
                $table->unsignedBigInteger('requested_by')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->unsignedInteger('download_count')->default(0);
                $table->timestamps();

                $table->index(['state', 'deliver_after', 'id'], 'app_studio_exports_pending');
                $table->index(['project_id', 'id']);
            });
        }

        if (! Schema::hasTable('app_studio_export_events')) {
            Schema::create('app_studio_export_events', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('export_id');
                $table->string('from_state', 16)->nullable();
                $table->string('to_state', 16);
                // merchant | operator | worker | system
                $table->string('actor_type', 16)->nullable();
                $table->unsignedBigInteger('actor_id')->nullable();
                $table->string('detail', 191)->nullable();
                $table->timestamp('created_at')->nullable();

                $table->index(['export_id', 'id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('app_studio_export_events');
        Schema::dropIfExists('app_studio_exports');
    }
};
