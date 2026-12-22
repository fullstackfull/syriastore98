<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 07 (App Builder / منشئ تطبيقات المتجر) — AB-04 v5, Amendment 04.
 *
 * Adds `capabilities` to the PLATFORM-level template-version registry: the list of optional features
 * the White-Label customer template can switch on or off, as the OPERATOR declares them for a version
 * (design §4.1 — the template describes itself; a merchant never writes this). Each entry is
 * `{key, default, locked, label_en, label_ar}` — a stable key, a default on/off, whether it is locked
 * (always its default), and non-secret bilingual labels. The merchant's CHOICES live in the draft form
 * (`form.capabilities`), never here; this column is the menu, not the selection.
 *
 * No capability is defined by this migration — the column is empty until an operator populates a
 * version. Additive and reversible, `Schema::hasColumn`-guarded; no money column, no GATE-F table.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('app_studio_template_versions')
            && ! Schema::hasColumn('app_studio_template_versions', 'capabilities')) {
            Schema::table('app_studio_template_versions', function (Blueprint $table) {
                // operator-declared optional features: [{key, default, locked, label_en, label_ar}]
                $table->json('capabilities')->nullable()->after('manifest_schemas');
            });
        }
    }

    public function down(): void
    {
        // A documented no-op: dropping a column a later version relies on would lose an operator's
        // declared capability menu, and the table is additive registry state (AB-03 pattern).
    }
};
