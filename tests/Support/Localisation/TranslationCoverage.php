<?php

namespace Tests\Support\Localisation;

/**
 * IS THIS KEY TRANSLATED? — ASKED THE WAY THE TRANSLATOR ANSWERS IT, NOT THE WAY ONE FILE DOES.
 * =============================================================================================
 *
 * ONE COPY, used by `Tests\Unit\Localisation\RefusalReasonsAreTranslatedTest` and by
 * `bin/regenerate-untranslated-baseline.php`, so the gate and the baseline cannot disagree about
 * what "missing" means.
 *
 * WHY THIS IS NOT JUST `array_key_exists($key, $json)`. Laravel resolves a key with a dot through
 * the GROUP files -- `resources/lang/<locale>/<group>.php` -- and only falls back to the JSON file
 * for keys that name no group. The first version of the gate read `ar.json` alone and reported
 * `auth.failed`, `auth.throttle`, `validation.file` and `validation.mimes` as untranslated. They
 * are nothing of the kind: measured 2026-12-05 on the booted application,
 * `__('auth.failed')` under `ar` returns `بيانات الدخول هذه غير مطابقة لسجلاتنا.` from
 * `resources/lang/ar/auth.php`. Four of 83 reported gaps were fully translated already, through a
 * mechanism the instrument could not see.
 *
 * That is the same failure as reading one quote style: an instrument that knows one of the ways a
 * thing is spelled reports the others as absent. A FALSE POSITIVE here is worse than a merely
 * annoying one -- it would have had me add `auth.failed` to `en.json`, where nothing would ever
 * read it, and record four translations that did not happen.
 *
 * A dot is not enough to make a key a group key: `'No store is selected.'` ends in one.
 * The group must actually exist as a file, and the remainder must actually be in it.
 */
final class TranslationCoverage
{
    /** Keys whose group file was already read, per root+locale. */
    private static array $groups = [];

    /** Is `$key` resolvable for `$locale` — through a group file, or through `<locale>.json`? */
    public static function isTranslated(string $root, string $locale, string $key): bool
    {
        $group = self::groupEntry($root, $locale, $key);

        if ($group !== null) {
            return true;
        }

        return array_key_exists($key, self::json($root, $locale));
    }

    /**
     * The keys of `$keys` that `$locale` cannot resolve, in the order given.
     *
     * @param  iterable<string, mixed>|list<string>  $keys  keys, or a map whose keys are the keys
     * @return list<string>
     */
    public static function missing(string $root, string $locale, iterable $keys): array
    {
        $missing = [];

        foreach ($keys as $index => $value) {
            $key = is_string($index) ? $index : (string) $value;

            if (! self::isTranslated($root, $locale, $key)) {
                $missing[] = $key;
            }
        }

        return $missing;
    }

    /** @return array<string, string> the decoded `<locale>.json` */
    public static function json(string $root, string $locale): array
    {
        $path = rtrim($root, '/') . '/resources/lang/' . $locale . '.json';

        if (! is_file($path)) {
            return [];
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : [];
    }

    /** The resolved value from a group file, or null when the key names no group entry. */
    private static function groupEntry(string $root, string $locale, string $key): ?string
    {
        if (! str_contains($key, '.')) {
            return null;
        }

        [$group, $rest] = explode('.', $key, 2);

        if ($group === '' || $rest === '' || ! preg_match('/^[A-Za-z0-9_-]+$/', $group)) {
            return null;
        }

        $cacheKey = $root . '|' . $locale . '|' . $group;

        if (! array_key_exists($cacheKey, self::$groups)) {
            $path = rtrim($root, '/') . '/resources/lang/' . $locale . '/' . $group . '.php';
            self::$groups[$cacheKey] = is_file($path) ? (array) require $path : null;
        }

        $entries = self::$groups[$cacheKey];

        if ($entries === null) {
            return null;
        }

        /* Dotted remainder, e.g. `validation.custom.attribute.rule`. */
        $value = $entries;

        foreach (explode('.', $rest) as $segment) {
            if (! is_array($value) || ! array_key_exists($segment, $value)) {
                return null;
            }

            $value = $value[$segment];
        }

        return is_string($value) ? $value : null;
    }
}
