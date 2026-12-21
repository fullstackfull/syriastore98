<?php

namespace App\Services\AppStudio;

use App\Models\AppStudioAsset;

/**
 * Phase 07 App Builder (Amendment 04, AB-04) — a SIMULATED, platform-side validation of a merchant's
 * draft configuration, for the workspace "preview" (design §4.1: *"validation preview labelled
 * simulated"*).
 *
 * WHAT THIS IS NOT. It is NOT the authoritative generator `--check` (§5.3), which runs the real
 * generator in the isolated worker and whose verdict is persisted in `app_studio_checks`. This is a
 * convenience preview: a deterministic, generator-free sweep over the saved dashboard config and the
 * uploaded asset kinds, so a merchant sees obvious gaps before the real build. Every caller labels its
 * result SIMULATED; nothing here is persisted, and a `pass` here does NOT promise the generator will
 * accept the configuration.
 *
 * The rules are generic configuration-completeness checks (a required field is present, a colour is a
 * hex, a platform set is consistent) — NOT business rules and NOT a product decision. `error` blocks the
 * simulated pass; `warning`/`info` do not. Issues carry code/field/severity only (§4.5), never a value.
 */
final class AppStudioDraftValidator
{
    private const SEVERITY_ERROR = 'error';
    private const SEVERITY_WARNING = 'warning';
    private const SEVERITY_INFO = 'info';

    private const MAX_SHORT_DESCRIPTION = 120;

    /**
     * Validate the saved draft config against the uploaded asset kinds.
     *
     * @param  array<string,mixed>  $form        the secret-free dashboard model
     * @param  array<int,string>    $assetKinds  the kinds of asset the store has uploaded
     * @return array{ok:bool, issues:array<int,array{code:string,field:string,severity:string}>}
     */
    public function validate(array $form, array $assetKinds): array
    {
        $issues = [];

        $appName = trim((string) ($form['app_name'] ?? ''));
        if ($appName === '') {
            $issues[] = $this->issue('app_name_required', 'app_name', self::SEVERITY_ERROR);
        }

        $colour = trim((string) ($form['primary_color'] ?? ''));
        if ($colour !== '' && preg_match('/^#?[0-9A-Fa-f]{6}$/', $colour) !== 1) {
            $issues[] = $this->issue('primary_color_invalid', 'primary_color', self::SEVERITY_ERROR);
        }

        $shortDescription = (string) ($form['short_description'] ?? '');
        if (mb_strlen($shortDescription) > self::MAX_SHORT_DESCRIPTION) {
            $issues[] = $this->issue('short_description_long', 'short_description', self::SEVERITY_WARNING);
        }

        if (! in_array(AppStudioAsset::KIND_IMAGE, $assetKinds, true)) {
            $issues[] = $this->issue('no_app_icon', 'app_icon', self::SEVERITY_WARNING);
        }

        // A heads-up (not a block): only one mobile platform's Firebase file is present, so the other
        // platform's build would ship without it.
        $hasAndroid = in_array(AppStudioAsset::KIND_FIREBASE_ANDROID, $assetKinds, true);
        $hasIos = in_array(AppStudioAsset::KIND_FIREBASE_IOS, $assetKinds, true);
        if ($hasAndroid !== $hasIos) {
            $issues[] = $this->issue('firebase_one_platform', 'firebase', self::SEVERITY_INFO);
        }

        $hasError = false;
        foreach ($issues as $i) {
            if ($i['severity'] === self::SEVERITY_ERROR) {
                $hasError = true;
                break;
            }
        }

        return ['ok' => ! $hasError, 'issues' => $issues];
    }

    /** @return array{code:string,field:string,severity:string} */
    private function issue(string $code, string $field, string $severity): array
    {
        return ['code' => $code, 'field' => $field, 'severity' => $severity];
    }
}
