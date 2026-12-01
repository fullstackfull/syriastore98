<?php

namespace Tests\Unit\Theme;

use App\Support\Theme\ThemeFieldCatalog;
use App\Support\Theme\ThemeSettingValidator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * PHASE 03 M3-C — TYPE-AWARE VALIDATION: WHAT IT REFUSES, AND WHAT IT MUST NOT TOUCH.
 *
 * TWO FAILURE MODES, AND THE SECOND IS THE EASY ONE TO SHIP. The obvious one is accepting a
 * `<script>` block. The other is CORRUPTING LEGITIMATE COPY, which is exactly what the existing
 * middleware does: `App\Http\Middleware\XSS` deletes `javascript` and `alert` as case-sensitive
 * substrings, so `Smart alerts for shoppers` is stored as `Smart s for shoppers` while
 * `Alert & Co <b>Bold</b>` passes untouched (measured; tracked as S-09 in
 * `docs/discovery/11-RELEASE-READINESS.md`). A validator that repeated that would be a regression
 * dressed as a security control, so the "does not corrupt" half is asserted as hard as the
 * "refuses" half.
 *
 * REQUIREMENT 8 IS LOAD-BEARING HERE. An unknown field has no declared type, so there is no rule
 * that could apply and no safe default — including "store it unchanged", which is the audited hole
 * (`docs/discovery/03-FEATURE-MATRIX.md:223`, HIGH/P0). The refusal must happen BEFORE any dispatch
 * on type.
 */
class ThemeSettingValidatorTest extends TestCase
{
    private ThemeSettingValidator $validator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->validator = new ThemeSettingValidator();
    }

    /* ================================================== requirement 8: unknown fields fail closed */

    #[Test]
    public function test_a_field_no_theme_declares_is_refused(): void
    {
        $out = $this->validator->validate('stylique', ['not_a_real_setting' => 'anything']);

        $this->assertSame([], $out, 'An undeclared field was accepted.');
        $this->assertArrayHasKey('not_a_real_setting', $this->validator->errors());
        $this->assertFalse($this->validator->passed());
    }

    #[Test]
    public function test_an_unknown_theme_accepts_nothing_at_all(): void
    {
        $out = $this->validator->validate('no-such-theme', ['site_title' => 'Shop']);

        $this->assertSame([], $out,
            'An unknown theme must accept NOTHING. ThemeFieldCatalog returns an empty allowlist for '
            . 'it, and a caller that read empty as "no opinion" would accept everything.');
        $this->assertStringContainsString('declares no editable fields',
            $this->validator->errors()['site_title'] ?? '');
    }

    #[Test]
    public function test_the_assert_helper_throws_rather_than_returning_false(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/BEFORE dispatching on its type/');

        ThemeSettingValidator::assertTypeIsKnown('stylique', 'not_a_real_setting');
    }

    #[Test]
    public function test_the_assert_helper_returns_the_type_for_a_real_field(): void
    {
        $this->assertSame('textarea',
            ThemeSettingValidator::assertTypeIsKnown('stylique', 'footer_description'));
    }

    /* ============================================ ordinary merchant copy is stored, not mangled */

    /**
     * Every one of these is legitimate shop copy. The existing middleware damages the first two.
     */
    #[Test]
    #[DataProvider('legitimateCopyProvider')]
    public function test_legitimate_merchant_copy_is_accepted_verbatim(string $value, string $why): void
    {
        $out = $this->validator->validate('stylique', ['footer_description' => $value]);

        $this->assertSame([], $this->validator->errors(),
            "Refused legitimate copy ({$why}): " . json_encode($this->validator->errors()));
        $this->assertSame($value, $out['footer_description'] ?? null,
            "The value was ALTERED ({$why}). This validator refuses or accepts; it never rewrites. "
            . 'Silent mutation is what S-09 is.');
    }

    public static function legitimateCopyProvider(): array
    {
        return [
            'the word alert'        => ['Smart alerts for shoppers', 'XSS.php deletes "alert" as a substring'],
            'the word javascript'   => ['We teach javascript to kids', 'XSS.php deletes "javascript" too'],
            'ampersand and quotes'  => ['Tom & Jerry\'s "Best" Shop', 'ordinary punctuation'],
            'arabic'                => ['متجر دمشق للمنتجات الطازجة', 'the storefront ships Arabic'],
            'arabic with latin'     => ['متجر Damascus — fresh produce', 'mixed script and an em dash'],
            'emoji'                 => ['Fresh produce 🥕 daily', 'merchants use emoji'],
            'a url'                 => ['Visit https://example.test/shop?a=1&b=2', 'a plain https link'],
            'a price'               => ['From $4.50 — 20% off', 'currency and percent'],
            'newlines'              => ["Line one\nLine two\n\nLine four", 'a textarea holds newlines'],
            'angle brackets as text'=> ['Sizes < 10 and > 2 available', 'comparison operators, not tags'],
            'the word script'       => ['Our script for great service', '"script" as a word, not a tag'],
            'an html entity'        => ['Caf&eacute; &amp; Bar', 'already-encoded entities'],
        ];
    }

    /* ======================================================== and genuine markup is REFUSED */

    #[Test]
    #[DataProvider('refusedMarkupProvider')]
    public function test_executable_markup_is_refused(string $value, string $why): void
    {
        $out = $this->validator->validate('stylique', ['footer_description' => $value]);

        $this->assertArrayHasKey('footer_description', $this->validator->errors(),
            "Accepted a value that {$why}: " . var_export($value, true)
            . '. These 43 settings reach the storefront through unescaped {!! !!} output.');
        $this->assertSame([], $out);
    }

    public static function refusedMarkupProvider(): array
    {
        return [
            'script tag'          => ['<script>fetch("/steal")</script>', 'opens a script tag'],
            'script uppercase'    => ['<SCRIPT>x()</SCRIPT>', 'opens a script tag in capitals'],
            'script spaced'       => ['< script >x()</ script >', 'opens a spaced script tag'],
            'closing script only' => ['</script><script>x()</script>', 'closes then opens a script tag'],
            'iframe'              => ['<iframe src="//evil.test"></iframe>', 'embeds a frame'],
            'object'              => ['<object data="x.swf"></object>', 'embeds an object'],
            'svg'                 => ['<svg onload="x()"></svg>', 'embeds svg with a handler'],
            'style'               => ['<style>body{display:none}</style>', 'injects a stylesheet'],
            'onerror attribute'   => ['<img src=x onerror="fetch(1)">', 'carries an inline handler'],
            'onclick attribute'   => ['<div onclick="x()">click</div>', 'carries an inline handler'],
            // GAP-392. The solidus separator. See the separator cases below for the whole set and
            // for why these two are also here: this provider is the table a reader scans.
            'onerror after /'     => ['<img/onerror="fetch(1)">', 'carries an inline handler after a solidus'],
            'onload after /'      => ['<body/onload="fetch(1)">', 'carries an inline handler after a solidus'],
            'javascript scheme'   => ['<a href="javascript:x()">go</a>', 'uses the javascript: scheme'],
            'scheme bare'         => ['javascript:alert(1)', 'is a javascript: URL'],
            'scheme spaced'       => ['javascript : x()', 'is a spaced javascript: URL'],
            'vbscript scheme'     => ['vbscript:msgbox(1)', 'uses the vbscript: scheme'],
            'data scheme'         => ['data:text/html;base64,PHNjcmlwdD4=', 'uses a data: URL'],
            'nul byte'            => ["safe\x00<script>", 'contains a NUL byte'],
            'form'                => ['<form action="//evil.test"><input name=p></form>', 'injects a form'],
            'meta refresh'        => ['<meta http-equiv="refresh" content="0;url=//evil.test">', 'injects a redirect'],
        ];
    }

    /* ======================================================================= per-type rules */

    #[Test]
    public function test_a_switch_accepts_only_its_declared_values(): void
    {
        $ok = $this->validator->validate('stylique', ['footer_status' => '1']);
        $this->assertSame(['footer_status' => '1'], $ok);

        $bad = $this->validator->validate('stylique', ['footer_status' => 'yes please']);
        $this->assertArrayHasKey('footer_status', $this->validator->errors());
        $this->assertSame([], $bad);
    }

    #[Test]
    #[DataProvider('imagePathProvider')]
    public function test_an_image_is_a_stored_path(string $value, bool $accepted): void
    {
        $out = $this->validator->validate('stylique', ['footer_logo' => $value]);

        $accepted
            ? $this->assertSame([], $this->validator->errors(), "Refused {$value}")
            : $this->assertArrayHasKey('footer_logo', $this->validator->errors(), "Accepted {$value}");
    }

    public static function imagePathProvider(): array
    {
        return [
            'a real stored path' => ['themes/stylique/assets/images/footer-logo.png', true],
            'an upload path'     => ['uploads/4/p3fixt/logo.png', true],
            'empty clears it'    => ['', true],
            'traversal'          => ['../../.env', false],
            'traversal deeper'   => ['uploads/4/../../../.env', false],
            'a javascript url'   => ['javascript:x()', false],
            'a remote url'       => ['https://evil.test/x.png', false],
            'a space'            => ['uploads/4/my logo.png', false],
        ];
    }

    #[Test]
    public function test_a_repeater_must_be_valid_json_and_is_stored_verbatim(): void
    {
        $valid = '[{"link":"https://x.com/shop","icon":"fab fa-x-twitter"}]';
        $out = $this->validator->validate('stylique', ['footer_repeater' => $valid]);

        $this->assertSame([], $this->validator->errors());
        $this->assertSame($valid, $out['footer_repeater'],
            'A repeater must be stored byte-exactly; the storefront json_decode()s it at render.');

        $this->validator->validate('stylique', ['footer_repeater' => '[{"link": broken']);
        $this->assertArrayHasKey('footer_repeater', $this->validator->errors());
    }

    #[Test]
    public function test_a_repeater_carrying_markup_in_a_leaf_is_refused(): void
    {
        $hostile = json_encode([['link' => 'javascript:fetch(1)', 'icon' => 'fa-x']]);

        $this->validator->validate('stylique', ['footer_repeater' => $hostile]);

        $this->assertArrayHasKey('footer_repeater', $this->validator->errors(),
            'A repeater is decoded and its leaf strings checked, because the storefront renders '
            . 'them. Checking only the outer string would let a hostile link through.');
    }

    /* ============================================================ partial acceptance is explicit */

    #[Test]
    public function test_a_mixed_write_accepts_the_good_and_names_the_bad(): void
    {
        /*
         * `blog_title` and `footer_status` are declared; `site_title` deliberately is NOT.
         * MEASURED: of the 12 setting names the development fixture stores, TEN are declared by
         * theme_json and two -- `site_title` and `logo` -- are not. They are read by views and have
         * defaults, but the editor does not offer them, so a write to one is refused. That is the
         * editable-versus-readable gap M3-A measured, and it is asserted here rather than papered
         * over: a field the form cannot render is a field the form cannot save.
         */
        $out = $this->validator->validate('stylique', [
            'blog_title'         => 'Damascus Fresh',
            'footer_description' => '<script>x()</script>',
            'not_a_field'        => 'whatever',
            'site_title'         => 'readable but not editable',
            'footer_status'      => '1',
        ]);

        $this->assertSame(['blog_title' => 'Damascus Fresh', 'footer_status' => '1'], $out,
            'The acceptable fields should be returned, canonically ordered.');
        $this->assertSame(['footer_description', 'not_a_field', 'site_title'],
            array_keys($this->validator->errors()));
    }

    /* ================================================== every declared type has a rule, measured */

    /**
     * If a theme ever declares a type this validator has no rule for, the `default` arm returns a
     * refusal naming it — but the real protection is noticing before that happens.
     */
    #[Test]
    public function test_every_type_the_shipped_themes_declare_has_a_rule(): void
    {
        $seen = [];

        foreach (ThemeFieldCatalog::themes() as $theme) {
            foreach (ThemeFieldCatalog::editableFields($theme) as $type) {
                $seen[$type] = true;
            }
        }

        $this->assertNotSame([], $seen, 'No types were discovered; this assertion is vacuous.');

        $this->assertSame([], array_diff(array_keys($seen), ThemeFieldCatalog::KNOWN_TYPES),
            'A shipped theme declares a type outside ThemeFieldCatalog::KNOWN_TYPES, so this '
            . 'validator has no rule for it and would refuse every value of that type. Add a rule '
            . 'and decide whether that type can reach an unescaped output before allowing it.');
    }

    /* ============================ the scheme rules refuse attacks and not ordinary copy */

    /**
     * REGRESSION PIN, from a review finding against this file's own first version.
     *
     * The scheme rule was `~(?:javascript|vbscript|data)\s*:~i` -- no left word boundary and no
     * context -- so it refused `metadata:` (the `data` inside a longer word) and `Big data: our
     * approach`. The class docblock promises it refuses MARKUP AND SCHEMES, not words, and S-09 is
     * the cautionary tale about word lists eating merchant copy.
     *
     * Both directions are asserted, because narrowing a security rule is only safe if the attack
     * cases still fail.
     */
    #[Test]
    public function test_ordinary_copy_mentioning_data_is_not_refused(): void
    {
        foreach ([
            'Big data: our approach to analytics',
            'Our metadata: see the table below',
            'Data: 2024 sales figures',
            'Shop our javascripts collection',
        ] as $copy) {
            $v = new ThemeSettingValidator();
            $accepted = $v->validate('stylique', ['footer_description' => $copy]);

            $this->assertSame(['footer_description' => $copy], $accepted,
                "Legitimate shop copy was refused as an executable scheme: {$copy}. That is the "
                . 'S-09 failure mode -- a word list damaging ordinary text while stopping no XSS.');
        }
    }

    #[Test]
    public function test_a_scheme_in_a_url_position_is_still_refused(): void
    {
        foreach ([
            '<a href="javascript:alert(1)">click</a>',
            '<a href = "javascript:alert(1)">spaced</a>',
            '<img src=data:text/html;base64,PHN2Zz4=>',
            'style="background:url(data:text/html,x)"',
            'data:text/html;base64,PHN2Zz4=',
            'vbscript:msgbox(1)',
        ] as $attack) {
            $v = new ThemeSettingValidator();
            $accepted = $v->validate('stylique', ['footer_description' => $attack]);

            $this->assertSame([], $accepted,
                "An executable scheme in a URL position was ACCEPTED: {$attack}");
            $this->assertArrayHasKey('footer_description', $v->errors());
        }
    }

    /* ============================================================ GAP-392: the separator position */

    /**
     * GAP-392 — THE EVENT-HANDLER RULE REQUIRED WHITESPACE, AND HTML5 DOES NOT.
     *
     * `ThemeSettingValidator::checkFreeText()` drives `REFUSED_IN_FREE_TEXT`, whose event-handler
     * entry asked for PCRE `\s` immediately before `on`. HTML5's **before-attribute-name** state
     * ends the tag name (or the previous attribute) on ASCII whitespace **or on a solidus**: after a
     * `/` the tokenizer enters the self-closing-start-tag state, and anything that is not `>` is
     * reconsumed as a new attribute name. So a solidus separates a tag name from an attribute
     * exactly as a space does, and `\s` never matched it.
     *
     * Measured through this validator on 2026-11-30, before the fix: the space spelling was
     * REFUSED and the solidus spellings were ADMITTED. **EVERY ROW BELOW IS A SPELLING A REAL
     * BROWSER EXECUTES**, not one this file reasoned about:
     * `tests/Support/Security/bin/verify-attribute-separators-in-chromium.php` loads each into
     * `about:blank` and asks the DOM whether the element ended up with a live `onerror` handler, and
     * it asserts its own controls both ways so a probe that can only say "yes" is refused. Of the 14
     * spellings it confirms live, the old rule admitted 8.
     *
     * **THAT PROBE REMOVED A ROW FROM THIS TABLE, WHICH IS WHY IT EXISTS.** An earlier version
     * listed `<img src=x/onerror=…>` as a live spelling. It is not: the
     * attribute-value-unquoted state ends on whitespace or `>` and NOT on a solidus, so the whole of
     * `x/onerror=f(1)` is the value of `src` and nothing fires. The widened rule refuses it anyway
     * — a harmless over-refusal — but listing it here as an attack would have been a claim about
     * the tokenizer that no measurement supported. The quoted, single-quoted and valueless-attribute
     * spellings below are the ones that really do carry the handler after a solidus.
     *
     * The tag names are chosen from OUTSIDE `REFUSED_IN_FREE_TEXT`'s tag list (`img`, `body`,
     * `div`, `a`) so that the tag rule cannot refuse the value instead and make this table pass for
     * the wrong reason. The REASON is asserted for the same purpose: three other entries in that
     * table also produce a refusal, and "refused" alone cannot tell them apart.
     *
     * WHAT THE CLASS IS, AND WHY IT IS NOT NARROWER. HTML5's whitespace there is TAB, LF, FF and
     * SPACE, with CR normalised to LF by the input-stream preprocessor. PCRE `\s` is all four plus
     * CR plus the vertical tab, which HTML5 does **not** treat as whitespace — U+000B in that
     * position becomes part of an attribute NAME, so `<img\x0Bonerror=…>` is inert. Keeping `\s`
     * therefore over-refuses by exactly one character that cannot carry the attack, which is the
     * safe direction for a rule that refuses rather than rewrites, and it keeps the diff to adding
     * `/` to one character class.
     *
     * THE ONE MEASURED FALSE POSITIVE, recorded rather than discovered later: a value containing
     * `<a href="/on<letters>=` — for instance a link whose PATH is literally `/one=1` — is now
     * refused, because the `/` of the path sits where a separator would. `/onboarding?step=1` is
     * not affected (`?` is not `=`), and the normal spelling of a query parameter puts `?` before
     * the name. The outcome is a refusal naming the field, never a silent rewrite, which is the
     * distinction this validator's docblock draws against S-09.
     *
     * @param  string  $value  markup whose event handler is separated the way the key describes
     */
    #[Test]
    #[DataProvider('separatorSpellingProvider')]
    public function test_every_separator_html5_accepts_before_an_attribute_name_is_refused(string $value, string $spelling): void
    {
        $v = new ThemeSettingValidator();

        $this->assertSame([], $v->validate('stylique', ['footer_description' => $value]),
            "An inline event handler separated by {$spelling} was ACCEPTED: " . var_export($value, true));

        $this->assertStringContainsString(
            'inline event handler',
            $v->errors()['footer_description'] ?? '',
            "The value was refused, but NOT by the event-handler rule (separator: {$spelling}). "
            . 'A refusal from the tag list, the scheme rule or the NUL rule would satisfy a '
            . '"was it refused" assertion while the separator class stayed short.'
        );
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function separatorSpellingProvider(): array
    {
        return [
            'a space'                 => ['<img src=x onerror=f(1)>', 'a space'],
            'a tab'                   => ["<img\tonerror=f(1)>", 'a tab'],
            'a line feed'             => ["<img\nonerror=f(1)>", 'a line feed'],
            'a carriage return'       => ["<img\ronerror=f(1)>", 'a carriage return (normalised to LF by HTML5)'],
            'a form feed'             => ["<img\fonerror=f(1)>", 'a form feed'],
            'a solidus'               => ['<img/onerror=f(1)>', 'a solidus'],
            'two solidi'              => ['<img//onerror=f(1)>', 'two solidi'],
            'a space then a solidus'  => ['<img /onerror=f(1)>', 'a space then a solidus'],
            'a solidus then a space'  => ['<img/ onerror=f(1)>', 'a solidus then a space'],
            'a solidus after "a value"' => ['<img src="x"/onerror=f(1)>', 'a solidus after a quoted attribute value'],
            "a solidus after 'a value'" => ["<img src='x'/onerror=f(1)>", 'a solidus after a single-quoted attribute value'],
            'a solidus after a bare attribute' => ['<img hidden/onerror=f(1)>', 'a solidus after a valueless attribute'],
            'a solidus in capitals'   => ['<IMG/ONERROR=f(1)>', 'a solidus, with the tag and handler in capitals'],
            'a solidus and a spaced =' => ['<img/onerror =f(1)>', 'a solidus, with whitespace before the equals sign'],
            'a solidus on body'       => ['<body/onload=f(1)>', 'a solidus on a tag that is not in the refused-tag list'],
            'a solidus on div'        => ['<div/onmouseover=f(1)>text</div>', 'a solidus on a container tag'],
            'a solidus on an anchor'  => ['<a/onfocus=f(1) tabindex=1>go</a>', 'a solidus on an anchor'],
        ];
    }

    /**
     * BOTH DIRECTIONS, AND THE DIRECTION THAT COSTS SOMETHING IF IT IS WRONG. Widening a character
     * class in a refusal rule can only ever refuse MORE, so the half worth asserting is that it
     * refuses no ordinary copy — the S-09 failure mode this validator exists to avoid. Each row
     * contains a solidus in a position a merchant really writes one.
     */
    #[Test]
    public function test_the_widened_separator_does_not_refuse_ordinary_copy_containing_a_solidus(): void
    {
        foreach ([
            '<a href="/catalog">Catalog</a>',
            '<a href="/onboarding?step=1">Start here</a>',
            '<p>Open 9/5 — one free gift per customer</p>',
            'Terms and conditions: see /terms and /privacy',
            '<img src="/uploads/logo.png" alt="Our shop">',
            '<br/>',
            '<p>Sizes 10/12/14 — ask online or in store</p>',
        ] as $copy) {
            $v = new ThemeSettingValidator();

            $this->assertSame(['footer_description' => $copy], $v->validate('stylique', ['footer_description' => $copy]),
                "Legitimate copy containing a solidus was refused: {$copy}. Refused reason: "
                . json_encode($v->errors()));
        }
    }

    /**
     * A NUL between the tag name and the handler is refused, but by the NUL rule — NOT by the
     * separator class, and this says so explicitly so that nobody adds `\x00` to that class on the
     * belief it is a separator. It is not one: HTML5's before-attribute-name state treats NUL as
     * "anything else" and starts an attribute NAME with U+FFFD, so `<img\0onerror=…>` carries an
     * attribute called `\u{FFFD}onerror` and nothing fires.
     */
    #[Test]
    public function test_a_nul_between_the_tag_and_the_handler_is_refused_by_the_nul_rule(): void
    {
        $v = new ThemeSettingValidator();

        $this->assertSame([], $v->validate('stylique', ['footer_description' => "<img\x00onerror=f(1)>"]));
        $this->assertStringContainsString('NUL byte', $v->errors()['footer_description'] ?? '');
    }

    /* ============================================ GAP-392 round 2: the tag-internals segment */

    /**
     * GAP-392 ROUND 2 — A `>` INSIDE A QUOTED ATTRIBUTE VALUE PUT THE HANDLER OUT OF REACH.
     *
     * The separator fix closed the character BEFORE `on`. It said nothing about the segment that
     * walks the rest of the tag, which was `[^>]*` — and `[^>]*` cannot cross a `>`, while HTML5
     * **can**: attribute-value-double-quoted and -single-quoted consume everything up to the
     * matching quote, `>` included. So a tag carrying `alt=">"` moved its event handler past the
     * point the rule stopped looking. Only a QUOTED value can do this; in
     * attribute-value-unquoted a `>` ends the tag, and that shape is a control below.
     *
     * MEASURED IN THE SAME BROWSER PROBE, extended rather than replaced
     * (`tests/Support/Security/bin/verify-attribute-separators-in-chromium.php`, which reads the
     * rule out of the live constant and refuses to report when its own expectations are wrong): of
     * the spellings Chromium gives a live `on…` handler, the post-separator rule admitted **eight**,
     * every one of them this shape. The probe refuted one of my expectations again — `<body …>` is
     * DROPPED by the parser inside a `div`, so it is not measurable there and `<div>` and `<a>` carry
     * that half of the table instead.
     *
     * THE FIX IS A UNION, NOT A REPLACEMENT, and that is the whole of the design. The segment is now
     * `(?:(?:[^>"']|"[^"]*"|'[^']*')*|[^>]*)`: the first branch models the tag as HTML5 does (plain
     * characters, or a properly PAIRED quoted run that may contain `>`), and the second is the OLD
     * segment, kept verbatim. Measured on a corpus of eleven live and twelve legitimate values, the
     * union refuses everything the old rule refused **plus** the eight new spellings, and admits
     * every legitimate value the old rule admitted — a strict superset of refusals, no behaviour
     * removed.
     *
     * WHY THE SECOND BRANCH IS NOT REDUNDANT, measured rather than argued. With only the first
     * branch, two values the old rule refused became admitted: an UNBALANCED quote
     * (`<img alt=" onerror=f(1)>`) and a handler written INSIDE a quoted value
     * (`<img alt=" onerror=f(1)">`). Both are inert on their own — and the unbalanced one is not
     * inert in company: measured in a browser, a stored value ending in an unbalanced quote swallows
     * the markup after it, so if a SECOND printed value supplies `" onerror=…>` the two compose into
     * a live handler, and that second value contains no `<` so no rule here would refuse it. Dropping
     * an accidental refusal is how a fix removes a control nobody wrote down, so the old branch stays.
     *
     * AND THE TOLERANT FORM WAS REJECTED ON A MEASUREMENT, not on taste. Allowing an unterminated
     * quoted run (`"[^"]*"?`) also keeps the unbalanced refusal, and it lets the scan leave the tag
     * through a lone quote and run on into prose: `<a href="/x">x one = 1</a>` is then REFUSED,
     * which is ordinary merchant copy. The union has no such case.
     */
    #[Test]
    #[DataProvider('quotedAngleBracketProvider')]
    public function test_a_handler_behind_a_quoted_angle_bracket_is_refused(string $value, string $shape): void
    {
        $v = new ThemeSettingValidator();

        $this->assertSame([], $v->validate('stylique', ['footer_description' => $value]),
            "An inline event handler behind {$shape} was ACCEPTED: " . var_export($value, true));

        $this->assertStringContainsString(
            'inline event handler',
            $v->errors()['footer_description'] ?? '',
            "The value was refused, but NOT by the event-handler rule ({$shape}). A refusal from the "
            . 'tag list or the scheme rule would satisfy a "was it refused" assertion while this '
            . 'segment stayed blind.'
        );
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function quotedAngleBracketProvider(): array
    {
        return [
            'gt in a "value"'            => ['<img alt=">" onerror=f(1)>', 'a > inside a double-quoted value'],
            "gt in a 'value'"           => ["<img alt='>' onerror=f(1)>", 'a > inside a single-quoted value'],
            'gt in a "value", solidus'  => ['<img alt=">"/onerror=f(1)>', 'a > inside a quoted value, then a solidus'],
            'gt in two "values"'        => ['<img alt=">" title=">" onerror=f(1)>', 'a > inside each of two quoted values'],
            'gt in a "value" w/ apost'  => ['<img alt="it\'s > here" onerror=f(1)>', 'a > inside a double-quoted value holding an apostrophe'],
            'gt in a "value" on div'    => ['<div alt=">" onmouseover=f(1)>text</div>', 'a > inside a quoted value on a container tag'],
            'gt in a "value" on anchor' => ['<a alt=">" onfocus=f(1) href=#>go</a>', 'a > inside a quoted value on an anchor'],
            'gt in a "value", capitals' => ['<IMG ALT=">" ONERROR=f(1)>', 'a > inside a quoted value, tag and handler in capitals'],

            /*
             * THE TWO THE OLD SEGMENT ALREADY REFUSED, pinned here so the union's "removes nothing"
             * property is asserted and not just claimed. Both are inert in isolation; the first
             * composes with a second printed value (see the docblock above), and the second is simply
             * not shop copy, so neither refusal is worth trading away.
             */
            'an unbalanced quote'       => ['<img alt=" onerror=f(1)>', 'an unbalanced quote before the handler'],
            'handler inside a "value"'  => ['<img alt=" onerror=f(1)">', 'a handler written inside a quoted value'],
        ];
    }

    /**
     * BOTH DIRECTIONS. The costly half of a widened refusal rule is the copy it starts eating, and
     * the two rows at the end are the ones the rejected tolerant form refused — so this table is
     * also the record of why the union was chosen.
     */
    #[Test]
    public function test_the_quoted_value_fix_does_not_refuse_ordinary_copy(): void
    {
        foreach ([
            '<a href="/x">x one = 1</a>',
            '<a title="a" href="b">x one = 1</a>',
            '<a href="/x">see "notes" online = yes</a>',
            '<b>He said "hi"</b> x one = 1',
            '<img src="/uploads/logo.png" alt="Our shop">',
            '<p>Legacy <b>HTML</b> already stored</p>',
            '<img alt=> one = 1',
            'Sizes < 10 and > 2 available',
        ] as $copy) {
            $v = new ThemeSettingValidator();

            $this->assertSame(['footer_description' => $copy], $v->validate('stylique', ['footer_description' => $copy]),
                "Legitimate copy was refused: {$copy}. Refused reason: " . json_encode($v->errors()));
        }
    }

    /**
     * THE FAIL-OPEN THE UNION INTRODUCED, AND THE LINE THAT CLOSES IT.
     *
     * `preg_match()` returns **`false`** — not 0 — when PCRE gives up, and `checkFreeText()` compared
     * `=== 1`, so a value the engine could not judge was ADMITTED. The union's nested alternation
     * reaches `PREG_JIT_STACKLIMIT_ERROR` at about **24.5 KiB** of quote-dense text inside one tag
     * (binary-searched: 8,185 `"q"` groups error, 8,184 do not), which is well under
     * `ThemePayload::MAX_VALUE_BYTES` of 256 KiB and so reachable by a posted value. The old segment
     * returned 1 for the same inputs, and I found no input that makes any of the eight pre-existing
     * patterns error — so this is a hole the fix opened, not one it inherited, and closing it is part
     * of the fix rather than an unrelated hardening.
     *
     * The reason is read from the class, not copied: a duplicated literal would keep reading
     * "refused" after the production string changed, which is why
     * `App\Http\Middleware\XSS::STRIPPED_SUBSTRINGS` is a constant too.
     */
    #[Test]
    public function test_a_value_the_engine_cannot_judge_is_refused_rather_than_admitted(): void
    {
        $value = '<a ' . str_repeat('"q"', 8185) . ' onx=';

        $this->assertLessThan(\App\Support\Theme\ThemePayload::MAX_VALUE_BYTES, strlen($value),
            'PREMISE: the value is over the byte ceiling, so it would be refused for its SIZE and '
            . 'this case would never reach the markup rules at all.');

        $this->assertFalse(@preg_match('~<[a-z](?:(?:[^>"\x27]|"[^"]*"|\x27[^\x27]*\x27)*|[^>]*)[\s/]on[a-z]+\s*=~i', $value),
            'PREMISE: the engine no longer gives up on this value, so this case is not exercising '
            . 'the fail-closed path. Re-measure the threshold.');

        $v = new ThemeSettingValidator();

        $this->assertSame([], $v->validate('stylique', ['footer_description' => $value]),
            'A value the expression engine could not judge was ACCEPTED. `preg_match()` returns '
            . 'false on a PCRE error, and a `=== 1` comparison reads that as "no markup found".');

        $this->assertStringContainsString(
            ThemeSettingValidator::ENGINE_GAVE_UP,
            $v->errors()['footer_description'] ?? '',
            'The value was refused, but not for the engine reason, so the fail-closed path is not '
            . 'what refused it.'
        );
    }

    /**
     * REGRESSION PIN for the image-filename defect: the stored path rule is what makes slugging the
     * upload filename necessary, so it must keep refusing a raw one.
     */
    #[Test]
    public function test_a_raw_client_filename_is_refused_as_a_stored_path(): void
    {
        foreach (['uploads/stylique/my logo_1731.png', 'uploads/stylique/\u0634\u0639\u0627\u0631_1731.png'] as $raw) {
            $v = new ThemeSettingValidator();

            $this->assertSame([], $v->validate('stylique', ['footer_logo' => $raw]),
                "A stored path containing a space or non-ASCII was accepted: {$raw}. The controller "
                . 'slugs the client filename precisely because this rule refuses it; if this rule '
                . 'stops refusing, the slugging looks optional and will be removed.');
        }
    }
}
