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
     * Example: ['dart', 'run', 'tool/generate_merchant_source.dart']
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
     * `{template_root_base}/{version}`. Null = not configured (platform_error).
     */
    'template_root_base' => env('APP_STUDIO_TEMPLATE_ROOT_BASE'),

    /* Wall-clock limit for one generation (§5.6). */
    'generation_timeout_seconds' => (int) env('APP_STUDIO_GENERATION_TIMEOUT', 180),

    /* Private disk for assets and export archives (defined in config/filesystems.php). */
    'disk' => 'app_studio',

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
