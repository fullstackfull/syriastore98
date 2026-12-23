<?php

/**
 * Phase 07 App Builder (Amendment 04) — App Studio / منشئ تطبيقات المتجر configuration.
 *
 * Infra-level settings for the generation pipeline (design §5). Everything here is non-secret and
 * environment-specific; the generator binary path and template checkout differ per host, and OQ-2
 * (web host vs a separate worker) is an open owner decision, so the defaults are deliberately inert:
 * with no `generator_command` the runner fails an export as `platform_error` rather than guessing.
 *
 * NO SECRET belongs in this file — not a signing key, not a Firebase Admin key (Amendment 04 boundary).
 */
return [

    /*
     * The base command to invoke the generator, as an ARGUMENT ARRAY (never a shell string). Either
     * `dart run` against the generator repo, or a compiled self-contained binary. Null = not configured
     * on this host (the runner then reports platform_error, never a guess).
     *
     * Prefer a compiled binary: `dart run` needs the SDK, a resolved package graph and a HOME on the host.
     *   cd mobile/white-label && flutter pub get --enforce-lockfile
     *   dart compile exe tool/generate_merchant_source.dart -o <somewhere outside the document root>
     * Then set APP_STUDIO_GENERATOR_COMMAND to that file's absolute path. Build it in a copy: `pub get`
     * leaves machine files behind, and the template a host generates from must stay as it was committed.
     */
    'generator_command' => env('APP_STUDIO_GENERATOR_COMMAND') ? explode(' ', (string) env('APP_STUDIO_GENERATOR_COMMAND')) : null,

    /* The working directory for the generator process (the generator repo root), or null. */
    'generator_cwd' => env('APP_STUDIO_GENERATOR_CWD'),

    /* Extra NON-SECRET environment the generator child may read; PATH is always allow-listed. */
    'generator_env' => [],

    /*
     * The single White-Label customer template id (Amendment 04: ONE versioned template, not
     * per-merchant codebases). Used to resolve the registry row for an export's template version.
     */
    'template_id' => env('APP_STUDIO_TEMPLATE_ID', 'store-syria-customer-app'),

    /*
     * The base directory holding read-only template checkouts, one subdirectory per version:
     * `{template_root_base}/{version}`. Null = the template this repository carries (`mobile/white-label`),
     * and only for the version it is; any other version is then `template_unavailable`.
     */
    'template_root_base' => env('APP_STUDIO_TEMPLATE_ROOT_BASE'),

    /*
     * The public https origin a generated customer app calls (`{origin}/api/v1/{store}/...`). Null = the
     * application's own APP_URL. An origin only: https, no path. Anything else blocks generation as
     * `platform_api_url_invalid`, because it is built into the app and cannot be corrected on the phone.
     */
    'customer_api_url' => env('APP_STUDIO_CUSTOMER_API_URL'),

    /* Wall-clock limit for one generation (§5.6). */
    'generation_timeout_seconds' => (int) env('APP_STUDIO_GENERATION_TIMEOUT', 180),

    /* Private disk for assets and export archives (defined in config/filesystems.php). */
    'disk' => 'app_studio',

    /*
     * The most one app project may keep on that disk: every upload and every generated picture stays for
     * the project's history, so without a limit one account could fill the host. A technical limit, not a
     * plan quota (what counts toward a plan is an open owner decision, OQ-4). One full set of artwork is
     * one to three megabytes.
     */
    'max_project_asset_bytes' => (int) env('APP_STUDIO_MAX_PROJECT_ASSET_MB', 256) * 1024 * 1024,

    /* The same limit in files, because a file takes room of its own however small it is. */
    'max_project_assets' => (int) env('APP_STUDIO_MAX_PROJECT_ASSETS', 3000),

    /*
     * The most finished archives one app project keeps, whatever their age. An archive is up to 25 MiB and
     * can be made again from its revision, so an older one is removed as soon as a newer one is ready.
     */
    'max_project_archives' => (int) env('APP_STUDIO_MAX_PROJECT_ARCHIVES', 10),

    /* Export archive retention, days (§6.2); enforced by a prune command (later slice). */
    'export_retention_days' => (int) env('APP_STUDIO_EXPORT_RETENTION_DAYS', 30),

    /*
     * AB-04 — INTERNAL authorized download of a verified export archive. DEFAULTS OFF (Amendment 04
     * boundary: source redistribution / commercial activation stay disabled until the owner establishes
     * rights). When off, the merchant download door refuses `download_disabled` (HTTP 200 `status:0`),
     * never streaming bytes. When explicitly enabled for an internal/pilot environment, the door still
     * streams ONLY a `succeeded` artifact of the caller's OWN project, after re-verifying the stored
     * archive with the ExportVerifier (no success before verification). This is NOT public
     * redistribution: every call is an authenticated, per-request stream through the admin API.
     */
    'internal_download_enabled' => filter_var(env('APP_STUDIO_INTERNAL_DOWNLOAD_ENABLED', false), FILTER_VALIDATE_BOOL),

];
