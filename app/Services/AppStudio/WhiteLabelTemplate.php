<?php

namespace App\Services\AppStudio;

/**
 * Where a template version's read-only source is on this host (design §5.2).
 *
 * With `app_studio.template_root_base` set, `{base}/{version}`. Otherwise the template this repository
 * carries (`mobile/white-label`), and only for the version it actually is: an export recorded against
 * another version is refused, never built from whatever happens to be deployed.
 */
class WhiteLabelTemplate
{
    /** The checkout to generate this version from, or null when this host does not have it. */
    public function rootFor(string $templateId, string $version): ?string
    {
        $base = (string) config('app_studio.template_root_base');
        if ($base !== '') {
            return rtrim($base, '/') . '/' . $version;
        }

        $bundled = $this->bundled();

        return $bundled !== null && $bundled['template_id'] === $templateId && $bundled['template_version'] === $version
            ? $this->bundledRoot()
            : null;
    }

    /**
     * The identity the bundled template recorded for itself (`tool/template_identity.dart --write`).
     *
     * @return array{template_id:string,template_version:string,tree_sha256:string,generator_version:string,manifest_schemas:array<int,int>,toolchain:array<string,string>}|null
     */
    public function bundled(): ?array
    {
        $file = $this->bundledRoot() . '/template-identity.json';
        $identity = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (! is_array($identity) || preg_match('/^[0-9a-f]{64}$/', (string) ($identity['tree_sha256'] ?? '')) !== 1) {
            return null;
        }
        foreach (['template_id', 'template_version', 'generator_version'] as $key) {
            if (! is_string($identity[$key] ?? null) || $identity[$key] === '') {
                return null;
            }
        }

        return $identity;
    }

    public function bundledRoot(): string
    {
        return base_path('mobile/white-label');
    }
}
