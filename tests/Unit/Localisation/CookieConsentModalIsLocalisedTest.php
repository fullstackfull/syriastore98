<?php

namespace Tests\Unit\Localisation;

use PHPUnit\Framework\TestCase;

/**
 * P2.5-WAVE-4 — the cookie-consent modal is localised, not hard-coded English.
 * ================================================================================================
 *
 * `resources/views/layouts/cookie_consent.blade.php` is included by the merchant shell
 * (`layouts/app.blade.php`), the guest shell and the landing/marketplace layouts, so its modal is
 * the consent banner every visitor and every merchant sees. It shipped two defects:
 *
 *   1. A DEAD first `<script>` block built `languages[language_code] = { title: 'hello',
 *      description: 'description', primary_btn: { text: 'primary_btn text' }, ... }` — placeholder
 *      scaffolding that nothing ever read, because `cc.run({...})` defines its own `languages`
 *      inline. It is removed.
 *   2. `cc.run` hard-coded `current_lang: 'en'` with an English-ONLY `languages` map and every UI
 *      label a bare English string ('Accept all', 'Reject all', 'Cookie preferences', …). So an
 *      Arabic merchant — whose whole admin is RTL Arabic — got an English consent modal. `__()`
 *      returns its own key when a translation is absent, so nothing logged and the page stayed 200.
 *
 * The fix drives `current_lang` from the document's own locale and runs every label through `__()`,
 * with the seven new keys declared in BOTH language files (the `FirstPartyKeysAreDeclaredInBoth…`
 * census would otherwise fail). The operator's configured cookie title/description/URL stay as the
 * super-admin set them (a single stored value, not per-locale — out of scope here).
 *
 * This ratchet reads the Blade SOURCE. JS validity of the compiled output and the Arabic actually
 * painting are verified live against the render harness; a source census cannot establish either.
 */
class CookieConsentModalIsLocalisedTest extends TestCase
{
    private const VIEW = 'resources/views/layouts/cookie_consent.blade.php';
    private const MERCHANT_SHELL = 'resources/views/layouts/app.blade.php';

    /** The labels that must resolve through `__()` so they translate on an Arabic admin. */
    private const LOCALISED_LABELS = [
        'Accept all', 'Reject all', 'Cookie preferences', 'Save settings',
        'More information', 'Let me choose', 'contact us',
    ];

    /** PREMISE. The merchant shell still includes this partial, so the modal still reaches merchants. */
    public function test_the_merchant_shell_includes_the_consent_partial(): void
    {
        $this->assertMatchesRegularExpression(
            '/@include\([\'"]layouts\.cookie_consent[\'"]\)/',
            $this->read(self::MERCHANT_SHELL),
            'The merchant shell no longer includes layouts.cookie_consent, so this ratchet guards a dead view.'
        );
    }

    public function test_the_current_language_is_not_hard_coded_english(): void
    {
        $this->assertStringNotContainsString(
            "current_lang: 'en'",
            $this->read(self::VIEW),
            'The consent modal still pins current_lang to English, so an Arabic admin gets an English banner.'
        );
    }

    public function test_the_dead_placeholder_scaffolding_is_gone(): void
    {
        $css = $this->read(self::VIEW);

        foreach (['primary_btn text', 'secondary_btn text', "title: 'hello'", 'block description'] as $needle) {
            $this->assertStringNotContainsString(
                $needle,
                $css,
                "The dead placeholder scaffolding ({$needle}) is still in the consent view."
            );
        }
    }

    public function test_every_consent_label_is_localised(): void
    {
        $source = $this->read(self::VIEW);

        foreach (self::LOCALISED_LABELS as $label) {
            $this->assertMatchesRegularExpression(
                '/__\(\s*[\'"]' . preg_quote($label, '/') . '[\'"]\s*\)/',
                $source,
                "The consent label \"{$label}\" is not wrapped in __(), so it stays English on an Arabic admin."
            );
        }
    }

    public function test_every_new_label_is_declared_in_both_language_files(): void
    {
        $en = $this->lang('en');
        $ar = $this->lang('ar');

        foreach (self::LOCALISED_LABELS as $label) {
            $this->assertArrayHasKey($label, $en, "\"{$label}\" is missing from en.json.");
            $this->assertArrayHasKey($label, $ar, "\"{$label}\" is missing from ar.json.");
            // The Arabic value must be real Arabic, not the English key echoed back.
            $this->assertNotSame($label, $ar[$label], "\"{$label}\" in ar.json is still the English key.");
            $this->assertMatchesRegularExpression(
                '/\p{Arabic}/u',
                (string) $ar[$label],
                "\"{$label}\" in ar.json carries no Arabic script."
            );
        }
    }

    /** @return array<string,mixed> */
    private function lang(string $locale): array
    {
        $path = dirname(__DIR__, 3) . '/resources/lang/' . $locale . '.json';
        $this->assertFileExists($path);
        $decoded = json_decode((string) file_get_contents($path), true);
        $this->assertIsArray($decoded, "{$locale}.json did not decode.");

        return $decoded;
    }

    private function read(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
