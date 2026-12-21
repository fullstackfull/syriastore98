<?php

namespace App\Services\AppStudio;

/**
 * Phase 07 App Builder (Amendment 04, AB-04 v5) — compose the merchant-facing CAPABILITY MENU.
 *
 * A PURE function over two already-fetched, non-secret inputs:
 *
 *   - [$templateCapabilities]: the active template version's declared optional features, as the
 *     OPERATOR stored them on the registry (`app_studio_template_versions.capabilities`). Each entry
 *     is `{key, default, locked, label_en, label_ar}`. The platform (not this class, and never a
 *     merchant) decides which features exist and their defaults — so this class invents NOTHING; it
 *     only shapes what the operator declared.
 *   - [$draftCapabilities]: the merchant's own on/off CHOICES, read from their draft form
 *     (`form.capabilities`), a map of `key => bool`.
 *
 * It returns one entry per declared capability — `{key, label_en, label_ar, default, locked, selected}`
 * — where `selected` is the merchant's choice when they made one, otherwise the default; a LOCKED
 * capability is pinned to its default and the merchant's choice is ignored (the template requires it).
 * A malformed template entry (no string key) is skipped, so a bad registry row cannot crash the door.
 *
 * NO SECRET and NO FREE TEXT from the merchant travels here: labels come from the template, the choice
 * is a boolean. There is no generation, no persistence and no money.
 */
class AppStudioCapabilitySchema
{
    /**
     * @param  array<int,mixed>  $templateCapabilities  the operator-declared menu
     * @param  array<string,mixed>  $draftCapabilities   the merchant's saved key => bool choices
     * @return array<int,array<string,mixed>>
     */
    public function compose(array $templateCapabilities, array $draftCapabilities): array
    {
        $out = [];

        foreach ($templateCapabilities as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $key = $entry['key'] ?? null;
            if (! is_string($key) || $key === '') {
                continue;
            }

            $default = ($entry['default'] ?? false) === true;
            $locked = ($entry['locked'] ?? false) === true;

            // A locked capability is always its default; otherwise the merchant's saved choice wins,
            // falling back to the default when they have not chosen.
            $chosen = $draftCapabilities[$key] ?? null;
            $selected = $locked ? $default : (is_bool($chosen) ? $chosen : $default);

            $out[] = [
                'key' => $key,
                'label_en' => isset($entry['label_en']) ? (string) $entry['label_en'] : $key,
                'label_ar' => isset($entry['label_ar']) ? (string) $entry['label_ar'] : $key,
                'default' => $default,
                'locked' => $locked,
                'selected' => $selected,
            ];
        }

        return $out;
    }
}
