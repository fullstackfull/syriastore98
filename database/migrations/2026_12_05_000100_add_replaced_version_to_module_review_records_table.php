<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MARKET-002 — THE VERSION AN UPLOAD REPLACED, WHICH NOTHING KEPT.
 *
 * **DEVELOPMENT AND TEST ONLY**, exactly as `2026_11_26_000100_create_module_review_records_table.php`
 * is and for the reason that file's header gives: who may run a migration against production is the
 * owner's decision and is not a property of this file. Nothing here has been run against production.
 *
 * WHY A COLUMN AND NOT A COMPUTATION. "Security, compatibility, VERSIONING and permission reviews"
 * needs two versions to compare, and the second one is destroyed by the install itself:
 * `ModuleController::install()` deletes `packages/workdo/<name>` and writes the new bytes, and
 * `ModuleTrust::recordUpload()` runs afterwards — so at every point where anything could read it,
 * the version being replaced is already gone from disk. Measured, there was nowhere else to look:
 * `add_on_managers` has no version column (`module`, `name`, `monthly_price`, `yearly_price`,
 * `image`, `is_enable`, `package_name`, `is_display`), and `App\Classes\Module::$version` is read
 * out of the manifest on demand — i.e. out of the bytes that have just been overwritten.
 *
 * So `install()` captures it in the one window where it still exists: the block that already reads
 * the installed manifest in order to refuse an upload which would overwrite a DIFFERENT add-on.
 *
 * 40 CHARACTERS, THE SAME WIDTH AS `declared_version`, and the width is load-bearing rather than
 * cosmetic: `PackageDeclaration::declaredVersion()` truncates to 40 and
 * `App\Support\Modules\ModuleVersion::MAX_LABEL` refuses to compare anything longer, so all three
 * agree instead of one silently losing to another. `module_review_records.subject`'s own docblock
 * records what a width disagreement cost there.
 *
 * NULLABLE, AND A NULL IS A FACT: nothing was installed under this name before, which
 * `ModuleVersion::verdict()` reads as `FIRST_INSTALL`. It is not "unknown".
 *
 * `down()` IS A DELIBERATE NO-OP. Dropping this column would destroy the record of what a decision
 * was taken about, and this project has already had a rollback destroy 45 `cost_price` values
 * (`docs/GATE-F-VERIFIED-SCHEMA.md`) and a cascade delete destroy an audit trail. A nullable column
 * nobody reads costs nothing; the data cannot be recovered.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('module_review_records')) {
            return;
        }

        if (Schema::hasColumn('module_review_records', 'replaced_version')) {
            return;
        }

        Schema::table('module_review_records', function (Blueprint $table) {
            $table->string('replaced_version', 40)->nullable()->after('declared_version');
        });
    }

    public function down(): void
    {
        // Intentionally empty. See the header.
    }
};
