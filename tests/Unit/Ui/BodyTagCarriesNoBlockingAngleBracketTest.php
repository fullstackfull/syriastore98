<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * A `>` INSIDE THE `<body>` TAG MAKES EVERY ATTRIBUTE AFTER IT INVISIBLE TO EVERY CENSUS.
 * =================================================================================================
 *
 * FOUND BY MEASUREMENT, 2026-12-01, when two tests went red on a layout that still carried all
 * fourteen of its attributes:
 *
 *     ToastContrastTest       "layouts/app.blade.php no longer carries `data-ss-admin` on <body>"
 *     DataTableEmptyStateTest "the labels are not on the <body> tag, so document.body
 *                              .getAttribute() returns null and all 19 tables silently fall back"
 *
 * BOTH MESSAGES WERE WRONG AND BOTH TESTS WERE RIGHT TO FAIL. The attributes were there. What had
 * arrived was one inline call in the opening tag:
 *
 *     data-ss-rail="{{ app(\App\Services\WorkspacePreferences::class)->get(…::RAIL) }}"
 *
 * `->get` contains a `>`. A census of the shape `/<body[^>]*\sdata-ss-…/` -- which is the obvious
 * and correct way to ask "does the body tag carry this attribute" -- cannot cross it, so every
 * attribute declared AFTER `data-ss-rail` became unreachable. Measured on both versions of the
 * file: the pre-merge one MATCHED, the post-merge one did NOT, with the attribute present in both.
 *
 * The repair hoisted the call into the layout's own `@php` block, which removes the hazard class
 * rather than patching the two regexes that happened to notice. THIS file is why it cannot come
 * back: the next inline `->`, `=>` or `-->` in an opening tag fails here with the reason, instead
 * of surfacing somewhere else as "the attribute is gone".
 *
 * WHY IT IS WORTH A TEST OF ITS OWN. The failure is silent in the direction that matters. A
 * census that cannot reach an attribute reports it ABSENT, which reads as a regression in the
 * layout and sends the next reader to the wrong file; and a census nobody has written yet simply
 * never sees the attribute at all. CLAUDE.md records the same shape for comments -- a census that
 * reads prose about the thing it measures -- and this is its sibling in markup.
 */
class BodyTagCarriesNoBlockingAngleBracketTest extends TestCase
{
    use StripsSourceComments;

    /** Both merchant layouts. `guest` carries the sign-in shell and is censused the same way. */
    private const LAYOUTS = [
        'resources/views/layouts/app.blade.php',
        'resources/views/layouts/guest.blade.php',
    ];

    /**
     * The opening tag, taken from the stripped source so a comment containing the literal
     * `<body>` cannot be mistaken for it -- `layouts/app.blade.php` has two such comments, and
     * they are legitimate prose about the attribute this file protects.
     */
    private function openingBodyTag(string $view): string
    {
        $source = $this->sourceWithoutComments($view);

        /* `[^>]*` is deliberately NOT used to FIND the tag: it is the very pattern under test,
           and using it to locate the tag would make this file agree with the defect.
           A SAME-LENGTH MASK, so an offset in the mask is the same offset in the source -- a
           first draft replaced each Blade expression with `""` and then mapped the span back by
           `strpos`, which is wrong the moment blanking changes a length, and it failed here. */
        $mask = preg_replace_callback(
            '/\{\{.*?\}\}|\{!!.*?!!\}|@php.*?@endphp/s',
            fn (array $m): string => str_repeat(' ', strlen($m[0])),
            $source
        );

        $this->assertSame(
            1,
            preg_match('/<body\b[^>]*>/s', $mask, $m, PREG_OFFSET_CAPTURE),
            $view . ' has no opening <body> tag once Blade expressions are masked, so this file '
            . 'is measuring nothing'
        );

        $tag = substr($source, $m[0][1], strlen($m[0][0]));

        /* AND IT MUST BE THE REAL TAG. Without this the census is vacuous whenever it measures a
           comment's `<body>` instead: a six-character string has no attributes, so "it contains
           no `>`" passes for the wrong reason. MEASURED -- disabling the comment stripper made
           exactly that happen, and the mutation SURVIVED until this assertion was added. */
        $this->assertMatchesRegularExpression(
            '/^<body\s+[a-z@{]/i',
            $tag,
            $view . ': the located <body> tag carries no attributes at all, so it is almost '
            . "certainly a literal `<body>` in prose rather than the real tag:\n  " . $tag
        );

        return $tag;
    }

    public function test_no_merchant_layout_puts_an_angle_bracket_inside_its_body_tag(): void
    {
        foreach (self::LAYOUTS as $view) {
            $tag = $this->openingBodyTag($view);
            $inner = substr($tag, 5, -1);   /* between `<body` and the closing `>` */

            $this->assertStringNotContainsString(
                '>',
                $inner,
                $view . ": the opening <body> tag contains a `>` before its closing one.\n"
                . "Anything declared after it is INVISIBLE to a census of the shape\n"
                . "`/<body[^>]*\\sdata-ss-…/`, which is how `data-ss-rail=\"{{ …::class->get(…) }}\"`\n"
                . "made ToastContrastTest and DataTableEmptyStateTest report attributes as absent\n"
                . "that were present. Resolve the value in the layout's `@php` block and print the\n"
                . "variable."
            );
        }
    }

    /**
     * AND THE OBVIOUS CENSUS SHAPE REALLY WORKS, which is the other half: a test that only
     * forbids the `>` would pass just as happily if the attributes themselves disappeared.
     */
    public function test_the_obvious_body_attribute_census_reaches_the_last_attribute(): void
    {
        $source = $this->sourceWithoutComments(self::LAYOUTS[0]);

        /* The LAST data attribute on the tag, measured: if `[^>]*` can reach this one it can reach
           every one before it. */
        $this->assertMatchesRegularExpression(
            '/<body[^>]*\sdata-ss-choices-select\b/',
            $source,
            'the plain `[^>]*` census cannot reach the last attribute on the <body> tag. Either a '
            . '`>` has returned inside the tag, or that attribute is gone -- both matter, and the '
            . 'message of whichever census notices next will blame the wrong one.'
        );
        $this->assertMatchesRegularExpression(
            '/<body[^>]*\sdata-ss-admin\b/',
            $source,
            '`data-ss-admin` is not reachable on the <body> tag; it is the merchant-shell scope '
            . 'marker every `[data-ss-admin]`-confined rule in store-syria-ds.css depends on'
        );
    }

    /**
     * PREMISE: the stripper is doing its job here. `layouts/app.blade.php` carries TWO comments
     * holding the literal `<body>`, and a census that read them would measure a six-character
     * string instead of the tag -- which is exactly what a naive `preg_match('/<body[^>]*>/')`
     * over the raw file returns on this file today.
     */
    public function test_premise_a_comment_about_the_body_tag_is_not_mistaken_for_it(): void
    {
        $raw = file_get_contents(dirname(__DIR__, 3) . '/' . self::LAYOUTS[0]);

        $this->assertSame(
            1,
            preg_match('/<body[^>]*>/s', $raw, $m),
            'premise: the raw file has no <body…> match at all'
        );

        /* THE PROPERTY, NOT A PARTICULAR STRING. A first draft asserted `$m[0] === '<body>'` and a
           mutation rewording the comment at the `data-ss-admin` note SURVIVED it -- because THIS
           FILE'S OWN DOCBLOCK, quoted into the layout's `@php` note, also contains the literal
           `<body>`, and it sits earlier in the file. Prose about the thing being measured
           satisfying the measurement is CLAUDE.md's eight-times-recorded census failure, and it
           happened here in the file written to document it. What matters is only this: the raw
           census does NOT reach the real tag, and the stripped one does. */
        $this->assertStringNotContainsString(
            'data-ss-admin',
            $m[0],
            'the raw, un-stripped census now reaches the real <body> tag, which means no earlier '
            . 'line in the file holds a literal `<body…>` any more. That is not a defect -- but '
            . 'this premise no longer demonstrates why the stripper is needed, so check that the '
            . 'other assertions in this file still measure the real tag.'
        );

        $this->assertStringContainsString(
            'data-ss-admin',
            $this->openingBodyTag(self::LAYOUTS[0]),
            'the stripped reading did not find the real tag either'
        );
    }
}
