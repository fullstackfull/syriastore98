<?php

namespace App\Support\Theme;

/**
 * GAP-259 -- A TEXT THE MERCHANT NEVER CHANGED IS SHOWN IN THE SHOPPER'S LANGUAGE.
 *
 * Each theme ships about 370 texts in English ("First Name", "Order Summary") as settings that a merchant can rename. The
 * views print the setting, so an Arabic shopper read English buttons beside Arabic labels, although the Arabic of most of
 * them was already there. Dropping the settings would take away the merchant's right to rename a button.
 *
 * So a text that is still, letter for letter, the one the theme shipped goes through the translator, and a text that the
 * merchant wrote is shown as written. Only the storefront's views get the result: the editor and the stored settings keep
 * the original, or a merchant who saved the form in Arabic would store the translation as their own words.
 */
final class ShippedThemeText
{
    /**
     * @param array<string, mixed> $settings what `getThemeSetting()` answered
     * @return array<string, mixed>
     */
    public static function forShopper(array $settings, ?string $theme): array
    {
        $shipped = self::shippedBy((string) $theme);

        foreach ($settings as $name => $value) {
            if (array_key_exists($name, $shipped)) {
                $settings[$name] = self::translated($value, $shipped[$name]);
            }
        }

        return $settings;
    }

    private static function translated(mixed $value, mixed $shipped): mixed
    {
        if (is_array($value) && is_array($shipped)) {
            foreach ($value as $key => $part) {
                if (array_key_exists($key, $shipped)) {
                    $value[$key] = self::translated($part, $shipped[$key]);
                }
            }

            return $value;
        }

        if (! is_string($value) || ! is_string($shipped)) {
            return $value;
        }

        // A repeated block (the footer's menus, the service strip) is stored as one JSON text.
        $list = self::listIn($value);
        $shippedList = $list === null ? null : self::listIn($shipped);
        if ($shippedList !== null) {
            $shown = self::translated($list, $shippedList);

            return $shown === $list ? $value : (string) json_encode($shown, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        if ($value !== $shipped || trim($value) === '' || ! trans()->hasForLocale($value)) {
            return $value;
        }

        // A key such as "auth" or "validation" names a whole file of messages, and answers an array.
        $text = __($value);

        return is_string($text) ? $text : $value;
    }

    /** @return array<array-key, mixed>|null */
    private static function listIn(string $value): ?array
    {
        $list = in_array($value[0] ?? '', ['[', '{'], true) ? json_decode($value, true) : null;

        return is_array($list) ? $list : null;
    }

    /** The same file `getThemeSetting()` reads, with the same answer for a store that chose no theme. */
    private static function shippedBy(string $theme): array
    {
        foreach ([$theme, (string) config('theme.active')] as $name) {
            $path = base_path('themes/' . $name . '/default_data/settings.php');

            if (in_array($name, ThemeFieldCatalog::themes(), true) && is_file($path)) {
                return (array) include $path;
            }
        }

        return [];
    }
}
