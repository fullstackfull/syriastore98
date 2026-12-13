<?php

namespace Tests\Unit\ApiContract;

use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * THE PARITY DOCUMENT IS A CONTRACT DESCRIPTION, AND IT WENT STALE IN THE TWO WAYS THIS PROJECT
 * ALREADY KNOWS ABOUT.
 * =================================================================================================
 *
 * `docs/development/phase-2/PHASE-02-WEB-FLUTTER-PARITY.md` §2 is where a reader goes to learn what
 * the shipped admin app's API surface IS. Until 2026-12-13 it said:
 *
 *     **91 distinct endpoint paths** are declared in `lib/utils/base_api.dart`, all under the
 *     `Route::prefix('admin')` group at `routes/api.php:133-387`.
 *
 * **BOTH HALVES WERE WRONG, each in a class CLAUDE.md §3 names explicitly.**
 *
 *   1. **A DUPLICATED FIGURE NOTHING CHECKED.** The real count was 95 fields. Seven live constants
 *      had arrived and six commented ones had left, so the sentence had been wrong for three weeks
 *      while the generated manifest next to it was right. CLAUDE.md's own words: *"a duplicated
 *      figure is only safe if something checks it"* — the eleven stale model-caching docblocks and
 *      the per-phase table that was stale by 22 requirements are the precedents.
 *
 *   2. **AN ABSOLUTE LINE RANGE.** `routes/api.php:133-387` named neither end of the group.
 *      CLAUDE.md carried `182-436` for the SAME group against a real `206-506` and was corrected on
 *      2026-11-30 with the rule *"NO NUMBER belongs here — cite the declaration"*, which
 *      `ClaudeConfigurationTest::test_claude_md_cites_the_admin_route_group_rather_than_a_line_range`
 *      now enforces. Nothing enforced it for this document, so the same citation rotted twice in two
 *      files and only one of them said so.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS IS A TEST AND NOT A CORRECTION
 * -------------------------------------------------------------------------------------------------
 *
 * Correcting the number fixes today and guarantees nothing: the next seven constants arrive the same
 * way the last seven did, from a repository this one cannot read, and the document has no reason to
 * notice. So the figure is now READ OUT OF THE GENERATED MANIFEST and compared, which means the
 * document can only be wrong if the manifest is — and the manifest is regenerated from the app's own
 * `base_api.dart` by `generate-manifests.php`, with `FlutterEndpointManifestTest` pinning its count
 * and its whole field-to-path map by hash.
 *
 * THE COUNT IS PARSED OUT OF THE PROSE RATHER THAN RESTATED HERE, for the same reason: a number
 * written into this file would be a third copy, and a third copy is a third thing to go stale.
 *
 * AND THE SEARCH IS COMMENT-FREE BY CONSTRUCTION — this is Markdown, so there are no comments to
 * strip, but the regex is anchored on the document's own sentence shape rather than on a bare
 * number, because a bare-number search over 200 lines of prose about counts would match whichever
 * figure happened to come first.
 */
final class FlutterParityDocumentIsNotStaleTest extends TestCase
{
    use StripsSourceComments;

    private const DOCUMENT = 'docs/development/phase-2/PHASE-02-WEB-FLUTTER-PARITY.md';

    private const MANIFEST = 'tests/Support/ApiContract/manifests/flutter-endpoints.json';

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    private function document(): string
    {
        $path = $this->root() . '/' . self::DOCUMENT;

        $this->assertFileExists($path, self::DOCUMENT . ' is missing, so the parity claims this '
            . 'test guards have no home. It is the document Phase 02 workstream K is assessed '
            . 'against (`P02-K1`…`P02-K17`) and is referenced from CLAUDE.md §5.');

        return (string) file_get_contents($path);
    }

    /** @return array{endpoints: list<array{field: string, path: string, commented?: bool}>} */
    private function manifest(): array
    {
        $path = $this->root() . '/' . self::MANIFEST;

        $this->assertFileExists($path, self::MANIFEST . ' is missing; regenerate it with '
            . 'tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>');

        $decoded = json_decode((string) file_get_contents($path), true);

        $this->assertIsArray($decoded, 'the endpoint manifest did not decode');
        $this->assertIsArray($decoded['endpoints'] ?? null, 'the manifest carries no endpoints');

        return $decoded;
    }

    /**
     * THE DOCUMENT'S ENDPOINT FIGURES ARE THE MANIFEST'S, all three of them.
     *
     * Three and not one, because the interesting failure is the one where the TOTAL does not move:
     * on 2026-12-13 seven live constants arrived and six commented ones left, so a total-only claim
     * would have read as "nothing happened" over a thirteen-field change. The live count and the
     * commented count are what carry that.
     */
    public function test_the_parity_document_quotes_the_generated_endpoint_count(): void
    {
        $endpoints = $this->manifest()['endpoints'];

        $total     = count($endpoints);
        $commented = count(array_filter($endpoints, static fn (array $e): bool => (bool) ($e['commented'] ?? false)));
        $live      = $total - $commented;

        $document = $this->document();

        $this->assertMatchesRegularExpression(
            '~\*\*' . $total . '\s+endpoint\s+fields\*\*\s+are\s+declared\s+in\s+`lib/utils/base_api\.dart`~',
            $document,
            sprintf(
                "%s no longer states the generated endpoint total.\n\n"
                . "The manifest says %d endpoint fields. Update the document's \u{00a7}2 sentence to read "
                . "\"**%d endpoint fields** are declared in `lib/utils/base_api.dart`\" IN THE SAME "
                . "COMMIT as the regeneration, and say in the message which fields arrived and which "
                . "left -- the total alone can stay still across a large change.\n\n"
                . "Do NOT fix this by editing the manifest: it is generated from repo B's own "
                . "`base_api.dart` and `FlutterEndpointManifestTest` pins it by hash.",
                self::DOCUMENT,
                $total,
                $total
            )
        );

        $this->assertMatchesRegularExpression(
            '~\*\*' . $live . '\s+the\s+app\s+calls\s+and\s+' . $commented . '\s+commented\s+out\*\*~',
            $document,
            sprintf(
                "%s no longer splits the endpoint total the way the manifest does (%d called, %d "
                . "commented out).\n\n"
                . "THE SPLIT IS THE LOAD-BEARING HALF. A commented-out constant is a path the app "
                . "does NOT call, and the two figures moving in opposite directions is exactly what "
                . "happened when ruling `D-31` removed six payment-gateway constants while seven "
                . "others arrived.",
                self::DOCUMENT,
                $live,
                $commented
            )
        );
    }


    /**
     * The document with QUOTED history removed, so a correction may name the citation it replaced.
     *
     * THIS IS THE COMMENT-CENSUS TRAP ARRIVING IN THE TEST THAT WARNS ABOUT IT. The first run of
     * {@see test_the_parity_document_cites_the_admin_group_declaration_rather_than_a_line_range()}
     * failed on the section 2 correction note, which quotes the stale sentence verbatim -- *"THIS
     * READ `91 distinct endpoint paths ... at routes/api.php:133-387`"* -- exactly as a PHP docblock
     * naming `MerchantPermissions::allowsAny` satisfied a census for that call, and a CSS comment
     * recording `position: relative` satisfied a census for that property. CLAUDE.md records eight
     * instances of the class; this is the ninth, and it landed inside the guard itself.
     *
     * Striking the note out is the wrong answer: a correction that cannot say what it corrected is
     * not a correction, and this project's documents deliberately keep the stale text so a reader
     * learns the SHAPE of the mistake. So the rule applied here is the one a reader already applies
     * -- **a citation inside quotation marks is a quotation, not a citation** -- rather than hoping
     * nobody quotes one.
     *
     * Straight and curly double quotes both, because these documents use both, and NON-GREEDILY per
     * span and within one line, so a single quotation cannot swallow the prose up to the next.
     *
     * {@see test_the_quoted_history_rule_does_not_hide_a_real_citation()} is the positive control:
     * an UNQUOTED citation must still be found, or this helper is a hole rather than a rule.
     */
    private static function withoutQuotedHistory(string $markdown): string
    {
        return (string) preg_replace(
            ['~"[^"\n]*"~u', '~\x{201C}[^\x{201D}\n]*\x{201D}~u'],
            '',
            $markdown
        );
    }

    /**
     * THE POSITIVE CONTROL FOR THAT RULE. Without it, {@see withoutQuotedHistory()} could delete the
     * whole document and every guard above would pass by not looking -- the failure CLAUDE.md calls
     * "a census that passes by not looking", and the one a safe-set inversion exists to prevent.
     */
    public function test_the_quoted_history_rule_does_not_hide_a_real_citation(): void
    {
        $quoted = 'It read "the group at `routes/api.php:133-387`" until it was corrected.';
        $bare   = 'The admin group is at `routes/api.php:206`, which is a live citation.';

        $this->assertDoesNotMatchRegularExpression(
            '~routes/api\.php:\d+~',
            self::withoutQuotedHistory($quoted),
            'premise: a citation inside quotation marks is removed, which is the only reason the '
            . 'guard above can be written at all'
        );

        $this->assertMatchesRegularExpression(
            '~routes/api\.php:\d+~',
            self::withoutQuotedHistory($bare),
            'THE RULE HAS BECOME A HOLE: an unquoted line citation survives the strip and must '
            . 'still be caught. If this fails, the guard above is passing by not looking.'
        );

        /* AND THE STRIP IS PER-SPAN, NOT GREEDY: a document with two quotations must keep the prose
           between them, or one quotation early in the file would blank everything after it. */
        $twoSpans = 'A said "one" and then `routes/api.php:400` and then B said "two".';

        $this->assertMatchesRegularExpression(
            '~routes/api\.php:\d+~',
            self::withoutQuotedHistory($twoSpans),
            'the strip is greedy across quotations, so prose between two quoted passages is being '
            . 'discarded along with them'
        );
    }

    /**
     * AND IT MAY NOT GO BACK TO CITING A LINE RANGE FOR `routes/api.php`.
     *
     * The guard, not the correction. `ClaudeConfigurationTest` holds the identical rule for
     * CLAUDE.md and its docblock records why: an absolute citation goes stale on any insertion above
     * it, and only the ones a TEST covers will say so. This document named neither end of the group
     * it was describing.
     *
     * A range is recognised as `routes/api.php` followed by `:<digits>-<digits>`, which is the shape
     * that rotted. A single `routes/api.php:<n>` is caught too: the convention is the DECLARATION.
     * Struck-through history is not exempt -- there is none here, and a reader who sees the shape
     * copies it.
     */
    public function test_the_parity_document_cites_the_admin_group_declaration_rather_than_a_line_range(): void
    {
        $document = $this->document();

        $this->assertDoesNotMatchRegularExpression(
            '~routes/api\.php:\d+~',
            self::withoutQuotedHistory($document),
            sprintf(
                "%s cites `routes/api.php` by LINE NUMBER again.\n\n"
                . "Cite the declaration instead -- `Route::prefix('admin')->as('admin.')->group(...)` "
                . "-- which cannot drift and which a grep finds. This document carried "
                . "`routes/api.php:133-387` for the admin group until 2026-12-13 and NEITHER end was "
                . "right; CLAUDE.md carried `182-436` for the same group against a real `206-506` and "
                . "was corrected on 2026-11-30 with the rule \"NO NUMBER belongs here\".",
                self::DOCUMENT
            )
        );

        $this->assertStringContainsString(
            "Route::prefix('admin')->as('admin.')->group(...)",
            $document,
            sprintf(
                '%s no longer names the admin route group by its declaration, so a reader has no way '
                . 'to find the boundary the whole contract rests on. Everything inside it is the '
                . "admin app's surface; everything outside is the storefront API no client calls.",
                self::DOCUMENT
            )
        );

        /*
         * THE PREMISE: that declaration really is in `routes/api.php`, exactly once. A document
         * citing a declaration that does not exist is worse than one citing a stale line, because a
         * grep for it comes back empty and the reader concludes the group is gone.
         *
         * COMMENTS ARE STRIPPED, AND THE FIRST VERSION OF THIS ASSERTION DID NOT STRIP THEM AND
         * FAILED. `routes/api.php` contains a COMMENT naming the declaration 39 lines above the
         * declaration itself, so the raw count is 2. That is the same trap as the quoted history
         * above, in the same test, from the other direction -- and `ClaudeConfigurationTest`'s own
         * docblock had already recorded it for this exact comment: *"a grep for
         * `Route::prefix('admin')` lands on a COMMENT about it 32 lines earlier"*. Reading that
         * warning was not enough; running the assertion was.
         */
        $routes = $this->sourceWithoutComments('routes/api.php');

        $this->assertSame(
            1,
            substr_count($routes, "Route::prefix('admin')->as('admin.')->group("),
            'routes/api.php no longer holds exactly one `admin` group declaration, so the parity '
            . 'document\'s "single group" claim is no longer true and the boundary has to be '
            . 're-described rather than re-cited.'
        );
    }
}
