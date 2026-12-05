<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\Test;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * GAP-107 (P03-D-04) — THE EDITORIAL SCREEN'S TWO STRUCTURAL CLAIMS, PINNED.
 * =================================================================================================
 *
 * Both are claims this change makes in prose, and prose is not a control.
 *
 * ONE — THE SCREEN IS READ-ONLY, BY DESIGN. An article changes state when somebody edits the
 * `status` line in `resources/docs/<locale>/...` and that change is reviewed and deployed. A button
 * on this screen would have to rewrite a file in a container filesystem that the next deploy
 * replaces, so the approval would vanish with no trace — a worse workflow than none, which is why
 * there is no write action. That is easy to "improve" later by somebody who reads the screen as
 * unfinished rather than as finished, so the absence is asserted.
 *
 * TWO — IT IS BILINGUAL BY CONSTRUCTION. Every visible string goes through `__()` and the direction
 * comes from the layout's own `dir`, so there is no hard-coded `ltr`/`rtl` and no directional
 * margin. The exceptions are deliberate and named below.
 *
 * The `<x-*-layout>` trap needs no assertion here: `SlotLayoutViewsRenderTest` already walks every
 * view in the tree for it.
 */
class DocumentationEditorialScreenContractTest extends TestCase
{
    use StripsSourceComments;

    private const VIEW = 'resources/views/platform/docs/editorial.blade.php';

    private const CONTROLLER = 'app/Http/Controllers/DocumentationEditorialController.php';

    /**
     * The article template, which serves BOTH the public reader's page and the editorial preview.
     *
     * In scope for this contract since `I19` put the review form on it: a form target here reaches
     * the public documentation page as well as the operator's preview, so it is the more exposed of
     * the two views and the needle list this test used to carry never looked at it.
     */
    private const ARTICLE_VIEW = 'resources/views/platform/docs/article.blade.php';

    #[Test]
    public function test_the_screen_extends_the_workdo_layout_rather_than_yielding_nothing(): void
    {
        $source = $this->sourceWithoutComments(self::VIEW);

        $this->assertStringContainsString("@extends('layouts.app')", $source,
            'the editorial screen does not extend the admin layout, so it renders without the '
            . 'application chrome.');

        $this->assertStringContainsString("@section('content')", $source,
            'the screen yields no content section, so the layout renders empty.');
    }

    /**
     * NO WRITE AFFORDANCE. Asserted on the view AND on the controller, because either one alone
     * would leave the other free to grow one.
     *
     * -----------------------------------------------------------------------------------------------
     * **THE VIEW HALF WAS A PROXY AND THE PROXY BROKE ON 2026-12-02. THE CONTRACT DID NOT.**
     *
     * It banned the spellings `<form`, `@csrf`, `method="post"` and `<button` outright, with the
     * reasoning kept verbatim below: *"an article changes state through a reviewed commit to its
     * front matter, and a button here would write to a filesystem the next deploy replaces"*. That
     * reasoning is still exactly right and is still the contract.
     *
     * What the needle list could not express is that owner ruling `I10`/`I19` adds two forms that
     * write **rows about the process** and nothing about the prose: a review DECISION against a
     * content hash, and a DELEGATION of the right to read unreleased articles. Neither changes an
     * article's state, neither touches `resources/docs/`, and the filesystem half of this test —
     * which is the half that actually defends the corpus — passes unchanged.
     *
     * **SO THE SAFE SET IS NOW ENUMERATED RATHER THAN THE DANGEROUS SPELLINGS BANNED.** CLAUDE.md
     * states the rule and the reason: *"WHEN A CENSUS HUNTS FOR SOMETHING DANGEROUS, ENUMERATE THE
     * SAFE SET INSTEAD. A list of dangerous spellings is always short by the one nobody thought
     * of"* — a banned-spelling list is also long by the one that turns out to be legitimate, which
     * is this case. Every `action=` on the screen must be one of two named process routes, and the
     * assertion is two-sided: an unknown action fails, and so does a screen with no form at all,
     * because that would mean the review and delegation affordances had silently gone.
     */
    #[Test]
    public function test_the_screen_offers_no_way_to_change_an_article_state(): void
    {
        $view = $this->sourceWithoutComments(self::VIEW);

        /*
         * EVERY FORM TARGET ON **BOTH** VIEWS, enumerated per view, and the split is the point.
         *
         * My first draft asserted one combined set against the LIST and failed, correctly: the
         * review form is on the ARTICLE view, which is the page a reviewer reads before deciding.
         * Asserting them separately is strictly stronger than the needle list this replaced, and
         * stronger than one combined set would have been --
         *
         *   - the LIST may reach the delegation route and nothing else;
         *   - the ARTICLE view may reach the review route and nothing else, **and that view is also
         *     the PUBLIC reader's page** (`platform/docs/{category}/{article}`), so a third target
         *     there is a form on a public documentation page. The old needle list did not look at
         *     this file at all.
         */
        $byView = [
            self::VIEW => ['platform.documentation.delegate'],
            self::ARTICLE_VIEW => ['platform.documentation.review'],
        ];

        foreach ($byView as $file => $allowed) {
            preg_match_all(
                '#action="\{\{\s*route\(\s*.([a-z._]+).#',
                $this->sourceWithoutComments($file),
                $found
            );

            $targets = array_values(array_unique($found[1] ?? []));

            sort($targets);

            $this->assertSame($allowed, $targets,
                $file . ' posts to ' . json_encode($targets) . ' and may post only to '
                . json_encode($allowed) . '. Those write rows about the PROCESS -- a review '
                . 'decision against a content hash, a delegation of the right to read unreleased '
                . 'articles -- and nothing about the prose. A different target is either in-app '
                . 'authoring, which is a product decision and this test is the right place to find '
                . 'out it was made, or a route that belongs on another screen.');
        }

        /* AND NO `GET` FORM ON EITHER, because a state-changing GET is reachable from a
           third-party `<img>` and by link prefetching -- F12 and F14 on this phase's ledger. */
        foreach ([self::VIEW, self::ARTICLE_VIEW] as $file) {
            $this->assertStringNotContainsString('method="get"', strtolower($this->sourceWithoutComments($file)),
                $file . ' carries a GET form. A state-changing GET is reachable from a third-party '
                . 'image tag and by link prefetching.');
        }

        $controller = $this->sourceWithoutComments(self::CONTROLLER);

        foreach (['file_put_contents', 'File::put', 'Storage::', 'unlink', 'fwrite'] as $needle) {
            $this->assertStringNotContainsString($needle, $controller,
                "the editorial controller contains `{$needle}`, so it writes to the filesystem. "
                . 'The documentation corpus is version-controlled content and the application only '
                . 'reads it.');
        }

        /* AND THE CORPUS PATH ITSELF IS ABSENT FROM THE CONTROLLER, which the needle list above
           never asserted and which is the claim a reader of this test actually wants: the
           controller cannot name the directory it is forbidden to write. */
        $this->assertStringNotContainsString('resources/docs', $controller,
            'the editorial controller names the documentation corpus directory. Every path into '
            . 'it is resolved by DocumentationLibrary, which globs and compares slugs -- so the '
            . 'controller never holds a path at all.');
    }

    /**
     * THE GATE IS THE OPERATOR'S IDENTITY, AND THE THREE WRONG SPELLINGS ARE ABSENT.
     *
     * `@can()` / `$user->can()` are ALWAYS FALSE here (`permissions_as_gates => false`), and
     * `isAbleTo()` alone refuses the platform operator because there is no super-admin bypass. A
     * gate written either way would be wrong in opposite directions, and both look right.
     */
    #[Test]
    public function test_the_controller_gates_on_the_operator_and_not_on_a_gate_or_a_permission(): void
    {
        $controller = $this->sourceWithoutComments(self::CONTROLLER);

        $this->assertStringContainsString('UserPolicy::isOperator', $controller,
            'the controller does not use the canonical operator test. `UserPolicy::isOperator()` '
            . 'is `strtolower(rtrim($type, \' \'))`, matching MySQL PAD SPACE; a second spelling '
            . 'with `trim()` admits a row typed `\' super admin\'`.');

        foreach (['->can(', 'Gate::allows', '@can'] as $needle) {
            $this->assertStringNotContainsString($needle, $controller,
                "the controller uses `{$needle}`, which is ALWAYS FALSE in this application "
                . '(Laratrust with `permissions_as_gates => false`), so the gate would refuse '
                . 'everybody including the operator.');
        }

        /*
         * STILL ABSENT FROM THE CONTROLLER, AND THE REASON CHANGED SHAPE ON 2026-12-02 WITHOUT THE
         * ASSERTION CHANGING.
         *
         * The sentence below said the operator is *"the only principal allowed on this screen"*.
         * That was true and `I10`/`I19` ended it: a delegated reviewer is now admitted. The
         * assertion stands all the same, and for a sharper reason than before -- `isAbleTo()` ALONE
         * is still wrong here in BOTH directions, because it refuses the operator (no super-admin
         * bypass) AND admits any merchant who grants themselves the permission through their own
         * roles. What admits a delegate is the CONJUNCTION in
         * `App\Support\Docs\DocumentationEditorialAccess`, and this controller asks it rather
         * than asking Laratrust directly. So the permission is checked, exactly once, in one place
         * -- which is what this assertion now pins.
         */
        $this->assertStringNotContainsString('isAbleTo(', $controller,
            'the controller uses `isAbleTo()` directly. Alone it is wrong in both directions here: '
            . 'it refuses the platform operator (there is no super-admin bypass) and it admits any '
            . 'merchant who grants themselves the permission through their own roles. The '
            . 'conjunction that admits a delegated reviewer lives in DocumentationEditorialAccess, '
            . 'and this controller must ask that rather than Laratrust.');
    }

    /**
     * EVERY VISIBLE STRING IS TRANSLATED, and the directional attributes are only the two that
     * have a reason.
     */
    #[Test]
    public function test_the_screen_hard_codes_no_direction_except_where_a_language_demands_one(): void
    {
        $source = $this->sourceWithoutComments(self::VIEW);

        /* The per-language cells and the id/version tokens are the ONLY directional attributes,
           and each is directional because its CONTENT has a fixed direction regardless of the
           reader's: an Arabic title inside an English page is the thing this screen exists to
           show, and an article id is an ASCII path. Anything else is a layout decision that
           belongs to the stylesheet's logical properties. */
        preg_match_all('/dir="(?:ltr|rtl)"|dir="\{\{[^}]*\}\}"/', $source, $found);

        $this->assertLessThanOrEqual(3, count($found[0]),
            'the editorial screen hard-codes ' . count($found[0]) . ' directions: '
            . implode(', ', $found[0]) . '. Direction comes from the layout; a hard-coded one '
            . 'does not mirror when the page does.');

        foreach (['margin-left', 'margin-right', 'padding-left', 'padding-right', 'text-align: left', 'text-align: right'] as $physical) {
            $this->assertStringNotContainsString($physical, $source,
                "the screen uses the physical property `{$physical}`, which does not mirror in "
                . 'Arabic. The design system\'s logical properties do.');
        }
    }
}
