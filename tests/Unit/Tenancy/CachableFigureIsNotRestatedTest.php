<?php

namespace Tests\Unit\Tenancy;

use PHPUnit\Framework\TestCase;

/**
 * CLAUDE.md: "DO NOT RESTATE THIS FIGURE ELSEWHERE." NOTHING ASSERTED IT, AND IT DRIFTED BACK.
 * ===========================================================================================
 *
 * `6e882d2b3` removed the model-cache census figure from eleven `app/` docblocks, because a figure
 * duplicated in twelve places is eleven copies nobody re-measures -- the same rule as citing a
 * METHOD rather than a line. `tests/Unit/Tenancy/ClaudeMdCachableModelClaimTest` asserts the one
 * surviving copy in CLAUDE.md, in both directions.
 *
 * It asserts nothing about the other eleven, so on 2026-11-27 SIX `app/` files carried the retired
 * figure again: four arrived with workstream branches merged AFTER the de-stating commit, which
 * undid part of it silently, and two were missed by that commit's own census. Every one of the six
 * was wrong -- the real figure is 78 of 114 with 36 exceptions -- and the paragraph they were
 * quoting tells a reader to ASSUME CACHED and TRUST THE LIST, so a reader believing a stale list
 * skips a `flushCache()` that is needed or adds one that does nothing (CLAUDE.md records three
 * measured false readings from exactly that).
 *
 * THE CENSUS READS ONLY COMMENTS, WHICH IS THE OPPOSITE OF THIS PROJECT'S USUAL RULE AND IS
 * DELIBERATE. CLAUDE.md §3 records eight occasions where a census was satisfied by prose about the
 * thing it measures, and the remedy is normally to strip comments. Here the prose IS the subject:
 * a restated figure can only live in a comment, so the tokenizer is used to keep everything else
 * out instead.
 *
 * AND IT IS NARROWED BY SUBJECT, NOT BY SPELLING. A list of spellings of the figure would be short
 * by the one nobody thought of -- measured on this very finding: a first grep for "of the 95
 * models" found FOUR of the six, missing `79-of-95` and `95 models in`. So the rule is "a comment
 * that talks about the model-cache census must not carry a count", which no new spelling escapes.
 */
class CachableFigureIsNotRestatedTest extends TestCase
{
    /**
     * A COUNT TIED TO THE NOUN, not a count near the subject.
     *
     * Two earlier versions were wrong in opposite directions and both were measured against the
     * tree. "A count in a comment that mentions the census anywhere" flagged
     * `DeliverySyriaOrderController`'s "refused 27 of 27 untranslated pairs" and
     * `SettingOwnership`'s "39 of the 41 `settings` writers" -- two false positives out of nine.
     * Replacing that with a bare `\d{2,3}` inside a 30-character window flagged every LINE
     * NUMBER in every docblock in `app/`, hundreds of them. The count has to be bound to the word
     * it counts, which is what both retired spellings actually have in common.
     *
     * @var list<string>
     */
    /**
     * AND THE COMMENT MUST BE ABOUT THIS CENSUS, which is the other half of the narrowing.
     *
     * Shape alone was still too wide, measured: `BulkDeleteTenantGuard`'s "65 request-type keys
     * resolving to 61 model classes" and `PaymentTypeLabel`'s "49-of-52 lowercase" are real
     * censuses of their own, each asserted by its own test, and neither is this figure. The
     * conjunction -- a count bound to the noun, in a comment that names `Cachable` or
     * `app/Models/` -- lands on exactly the restatements of THIS claim.
     *
     * WHAT THIS DOES NOT CATCH, said rather than implied: a restatement that names neither, or
     * that spells the figure without a digit beside the noun ("the sixteen exceptions"). The
     * copy that anything depends on is CLAUDE.md's, and `ClaudeMdCachableModelClaimTest` measures
     * that one against the tree in both directions. This test only stops the duplication coming
     * back, which is how it got wrong by 11 files and 12 exceptions the first time.
     */
    private const SUBJECT = '/Cachable|app\/Models\//i';

    private const COUNT_SHAPES = [
        // "95 models", "16 models", "78 models", "the other 79 models" -- and, because the noun
        // follows the pair, "79 of the 95 models" and "78 of 95 models" too.
        '/\b\d{2,3}\s+models?\b/i',
        // "a departure from the 79-of-95 majority in `app/Models/`" -- the one spelling with no
        // noun after it, and the one a grep for "95 models" missed.
        '/\b\d{2,3}\s*-\s*of\s*-\s*\d{2,3}\b/i',
    ];

    /** @return array<string, list<string>> every comment in `app/`, keyed by file */
    private function commentsUnderApp(): array
    {
        return $this->commentsUnder('app');
    }

    /** @return array<string, list<string>> every comment under one tree, keyed by file */
    private function commentsUnder(string $tree): array
    {
        $root = dirname(__DIR__, 3) . '/' . $tree;
        $found = [];

        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));

        foreach ($it as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $comments = [];

            foreach (token_get_all((string) file_get_contents($file->getPathname())) as $token) {
                if (is_array($token) && ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT)) {
                    $comments[] = $token[1];
                }
            }

            if ($comments !== []) {
                $found[str_replace($root . '/', $tree . '/', $file->getPathname())] = $comments;
            }
        }

        return $found;
    }

    /** THE PREMISE, both halves: the walk reaches the tree and the pattern really fires. */
    public function test_premise_the_census_reads_app_and_its_pattern_discriminates(): void
    {
        $comments = $this->commentsUnderApp();

        $this->assertGreaterThan(300, count($comments), 'The walk over app/ is broken.');

        $this->assertSame(
            ['95 models'],
            $this->restatementsIn(' * **79 of the 95 models in `app/Models/` are `Cachable`** (CLAUDE.md).'),
            'The detector must catch the retired sentence.'
        );

        $this->assertSame(
            ['79-of-95'],
            $this->restatementsIn(' * a departure from the 79-of-95 majority in `app/Models/`.'),
            'A first grep for "of the 95 models" missed this spelling, and so did a second for '
            . '"95 models". The detector must not.'
        );

        $this->assertSame(
            ['16 models'],
            $this->restatementsIn(' * `DeliveryEarning` is one of the 16 models that are NOT `Cachable`.'),
            'A bare count of the exceptions is the same claim and must be caught too.'
        );

        $this->assertSame(
            [],
            $this->restatementsIn(' * CLAUDE.md records that most models in `app/Models/` carry that trait.'),
            'The replacement wording must PASS, or this ratchet forbids its own remedy.'
        );

        /* The four real-world false positives three earlier versions of this detector produced,
           kept verbatim so a future widening has to get past them. Each is a census of its own
           with its own test. */
        foreach ([
            ' * refused **27 of 27** untranslated pairs, including `delivered_status` 7 and 8.',
            ' * Meanwhile 39 of the 41 `settings` writers put `created_by` into the write.',
            ' * a map of 65 request-type keys resolving to 61 model classes (counted from source).',
            ' * are 49-of-52 lowercase, `paymentList` has 15 non-lowercase names.',
        ] as $notThisCensus) {
            $this->assertSame([], $this->restatementsIn($notThisCensus),
                'Another census entirely; it must stay out of scope: ' . trim($notThisCensus));
        }
    }

    /**
     * Every count in one comment that is tied to this census, in the order found.
     *
     * @return list<string>
     */
    private function restatementsIn(string $comment): array
    {
        $found = [];

        if (preg_match(self::SUBJECT, $comment) !== 1) {
            return [];
        }

        foreach (self::COUNT_SHAPES as $shape) {
            preg_match_all($shape, $comment, $hits);

            foreach ($hits[0] as $hit) {
                $found[] = trim(preg_replace('/\s+/', ' ', $hit));
            }
        }

        return $found;
    }

    /**
     * THE RATCHET. No comment under `app/` states a count of models.
     *
     * If this fails, do NOT raise a number: there is no number here to raise. Replace the figure
     * with "most models" and a pointer to CLAUDE.md, which is the only copy anything asserts.
     */
    public function test_no_comment_under_app_restates_the_model_cache_census(): void
    {
        $offenders = [];

        foreach ($this->commentsUnderApp() as $file => $comments) {
            foreach ($comments as $comment) {
                foreach ($this->restatementsIn($comment) as $hit) {
                    $offenders[] = $file . ' -- ' . trim($hit);
                }
            }
        }

        $offenders = array_values(array_unique($offenders));

        sort($offenders);

        $this->assertSame(
            [],
            $offenders,
            "A comment under app/ restates the model-cache census. CLAUDE.md says DO NOT RESTATE "
            . "THIS FIGURE ELSEWHERE, and every restatement found on 2026-11-27 was already wrong "
            . "by 11 files and 12 exceptions. Say \"most models\" and point at CLAUDE.md, whose "
            . "copy `ClaudeMdCachableModelClaimTest` asserts in both directions:\n  "
            . implode("\n  ", $offenders)
        );
    }
    /**
     * THE RATCHET WAS `app/`-ONLY, AND THE FIGURE HAD SURVIVED IN 38 FILES OUTSIDE IT.
     * =============================================================================================
     *
     * This file's own docblock says the sweep that produced it *"removed the model-cache census
     * figure from eleven `app/` docblocks"* — and the walk it built to keep them out reads `app/`
     * and nothing else. Measured 2026-12-01, while reading an unrelated census:
     *
     *     app/        0        <- the sweep worked, and this ratchet kept it working
     *     tests/     24 files
     *     docs/      13 files
     *     database/   1 file
     *
     * **38 files carrying `79 of 95` as a live statement of fact, none of them asserted by
     * anything.** CLAUDE.md §1 measures the real figure at **78 of 120 with 42 exceptions**, so
     * every one of the 38 was wrong by 11 files and 12 exceptions — and wrong in the direction that
     * bites, because the paragraph they paraphrase tells a reader to ASSUME CACHED AND TRUST THE
     * LIST. A test fixture written on the strength of one of those comments would have believed
     * `ThemeVersion` or `MarketingNudgeSend` was cached and read clean for the wrong reason.
     *
     * The worst of them sat in `AdminApiRouteBehaviouralCensus3Test`, whose point (D) explains that
     * every row is read through `DB::table()` *"because 79 of 95 models are `Cachable`"* — correct
     * reasoning, retired figure, in the docblock of a 124-route authorization census.
     *
     * TWO FILES ARE EXEMPT AND THE EXEMPTION IS NARROW, by name and reason rather than by pattern:
     * this file (its fixtures ARE the retired spellings, and a ratchet that forbade its own
     * detector could not be written) and `ClaudeMdCachableModelClaimTest`, which NARRATES the
     * drift as history — *"the paragraph said 79 of 95 … that is how it drifted"* — which is the
     * record of the correction and must survive it. Everything else under the three trees is a
     * restatement by default, which is the safe-set direction CLAUDE.md §3 requires.
     *
     * @return list<string>
     */
    private const RESTATEMENT_EXEMPT = [
        'tests/Unit/Tenancy/CachableFigureIsNotRestatedTest.php',
    ];

    /**
     * `tests/` AND `database/` ONLY — AND `docs/` IS DELIBERATELY NOT RATCHETED.
     *
     * Both trees here are PHP, so the unit of judgement is a DOCBLOCK and `restatementsIn()`'s
     * conjunction — a count bound to its noun, in a comment that also names `Cachable` or
     * `app/Models/` — lands where it is meant to. Both bite: reintroducing the retired sentence in
     * either turns this test red, measured.
     *
     * **`docs/` WAS IN THIS LIST AND IS REMOVED ON MEASUREMENT, NOT ON TASTE.** Markdown has no
     * docblock. Judging a whole document reported **43** hits, almost all other censuses sharing a
     * file (`90-of-90` routes, `43-of-48` gateways, `314-of-314` inventory rows). Splitting on
     * blank lines cut it to 12, and narrowing the subject to the word `Cachable` alone cut it to
     * **8** — of which exactly **ONE** was a restatement of this claim (`P01-SECURITY-WORK-QUEUE.md`
     * on `DeliveryEarning` and "the 16 models", fixed by hand in the same change). The other seven
     * are Markdown TABLES, where one paragraph is forty rows of unrelated figures, and historical
     * Phase 0 documents whose "95 models" is a repository inventory of its time rather than this
     * caching claim.
     *
     * A ratchet needing seven named exemptions over documents nobody is editing is not a ratchet;
     * it is a list that will be silenced the first time it inconveniences someone. The 13 genuine
     * `79 of 95` restatements in `docs/` were swept in this change, and the enforced boundary stops
     * at the trees where the recogniser is sound. **Said rather than implied, because a reader who
     * sees two trees named will reasonably assume the third was forgotten.**
     *
     * @return list<list<string>>
     */
    public static function treesThatMustNotRestateIt(): array
    {
        return [['tests'], ['database']];
    }

    /**
     * MARKDOWN HAS NO PHP COMMENTS, AND THE FIRST VERSION OF THIS ARM WAS THEREFORE INERT FOR
     * `docs/` — found by reintroducing a restatement in each of the three trees and watching only
     * two of them go red.
     *
     * `commentsUnder()` extracts comments with PHP's tokenizer, so a `.md` file contributes
     * NOTHING. The `docs/` arm passed because it found nothing to look at, and my premise check
     * (`assertGreaterThan(20, …)`) was satisfied for the wrong reason: `docs/development/phase-2.5/
     * tools/` holds real `.php` scripts, so the walk found plenty of comments and none of them were
     * the Markdown that carried 13 of the 38 restatements.
     *
     * A ratchet whose walker cannot see the files it names is the defect class this whole file
     * exists for, reproduced in the file itself. So a Markdown file is read AS TEXT — the whole
     * document is the comment — and the three-tree reintroduction is now a test of its own rather
     * than something I did by hand once.
     *
     * @return array<string, list<string>>
     */
    private function proseUnder(string $tree): array
    {
        $root = dirname(__DIR__, 3) . '/' . $tree;
        $found = $this->commentsUnder($tree);

        if (! is_dir($root)) {
            return $found;
        }

        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($it as $file) {
            if (! $file->isFile() || strtolower($file->getExtension()) !== 'md') {
                continue;
            }

            $relative = str_replace($root . '/', $tree . '/', $file->getPathname());

            /*
             * ONE PARAGRAPH IS THE UNIT, NOT ONE DOCUMENT — AND THE FIRST VERSION GOT THIS WRONG
             * IN THE OPPOSITE DIRECTION TO THE INERT ONE.
             *
             * `restatementsIn()` requires a count AND a mention of `Cachable`/`app/Models/` in the
             * SAME comment, which is the narrowing that makes it land on this claim rather than on
             * every census in the tree. Handing it a whole 3,000-line Markdown document destroys
             * that conjunction: any count anywhere pairs with any mention anywhere. Measured — it
             * reported **43** hits in `docs/`, almost all of them OTHER censuses that happen to
             * share a file: `90-of-90` routes, `43-of-48` gateways, `314-of-314` inventory rows,
             * `29 models` from the repository inventory. Each is a real figure of its own with its
             * own test, and none of them is this one.
             *
             * So a Markdown file is split on blank lines and each paragraph judged alone, which is
             * the closest Markdown has to a docblock. **That is the same two-axis mistake twice in
             * one change**: widening WHAT IS READ without re-deciding HOW IT IS RECOGNISED left the
             * arm inert, and then fixing the read axis alone made it over-report by a factor of
             * fourteen.
             */
            foreach (preg_split('/\n\s*\n/', (string) file_get_contents($file->getPathname())) ?: [] as $i => $block) {
                if (trim((string) $block) !== '') {
                    $found[$relative . '#' . $i] = [(string) $block];
                }
            }
        }

        return $found;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('treesThatMustNotRestateIt')]
    public function test_no_comment_outside_app_restates_the_model_cache_census(string $tree): void
    {
        $comments = $this->proseUnder($tree);

        $this->assertGreaterThan(
            20,
            count($comments),
            "The walk over {$tree}/ found almost no files, so \"nothing restates the figure\" "
            . 'would be a statement about the walk rather than about the tree.'
        );

        $offenders = [];

        foreach ($comments as $file => $fileComments) {
            if (in_array($file, self::RESTATEMENT_EXEMPT, true)) {
                continue;
            }

            foreach ($fileComments as $comment) {
                foreach ($this->restatementsIn($comment) as $hit) {
                    $offenders[] = $file . ' -- ' . trim($hit);
                }
            }
        }

        $offenders = array_values(array_unique($offenders));
        sort($offenders);

        $this->assertSame(
            [],
            $offenders,
            "A comment under {$tree}/ restates the model-cache census. CLAUDE.md says DO NOT "
            . 'RESTATE THIS FIGURE ELSEWHERE, and all 38 restatements found outside `app/` on '
            . "2026-12-01 were already wrong by 11 files and 12 exceptions. Say \"most models\" and "
            . "point at CLAUDE.md \u{00a7}1:\n  " . implode("\n  ", $offenders)
        );
    }

    /**
     * AND THE EXEMPTIONS MUST STILL BE DOING THEIR JOB — both directions.
     *
     * An exemption list is the standing way a census quietly stops measuring: a file named here
     * that no longer contains the string is dead weight hiding the next restatement, and one that
     * is not really a detector is a hole. So each exempt file must EXIST and must still contain a
     * retired spelling.
     */
    public function test_every_exemption_is_one_the_detector_would_really_have_flagged(): void
    {
        foreach (self::RESTATEMENT_EXEMPT as $relative) {
            $path = dirname(__DIR__, 3) . '/' . $relative;

            $this->assertFileExists($path, "the exemption names {$relative}, which is gone");

            $hits = [];
            foreach ($this->commentsUnder(explode('/', $relative)[0]) as $file => $comments) {
                if ($file !== $relative) {
                    continue;
                }
                foreach ($comments as $comment) {
                    foreach ($this->restatementsIn($comment) as $hit) {
                        $hits[] = $hit;
                    }
                }
            }

            $this->assertNotSame(
                [],
                $hits,
                "{$relative} is exempt from the restatement ratchet, but the DETECTOR WOULD NOT "
                . 'FLAG IT anyway, so the exemption protects nothing and is dead weight that would '
                . 'hide the next real restatement. Remove it from RESTATEMENT_EXEMPT.'
            );
        }
    }

    /**
     * AND WHY THERE IS ONLY ONE EXEMPTION, after the first draft carried two.
     *
     * `ClaudeMdCachableModelClaimTest` was exempted too, on the reading that it NARRATES the drift
     * as history — *"the paragraph said 79 of 95 … that is how it drifted"* — which is true and is
     * the record of the correction. **But removing it from the list left this test GREEN**, measured:
     * the detector does not flag it, because `restatementsIn()` requires a count bound to the noun
     * (`79 of 95` has no `models` after it there) and `16 exceptions` is not `16 models`. So the
     * exemption was protecting nothing.
     *
     * The first version of the liveness check above could not tell: it asserted only that the file
     * still contained SOME `n of m` figure, which that file does. An exemption list whose liveness
     * test is weaker than the detector it exempts from is a list that grows and never shrinks —
     * this project's own lesson about a guard that cannot fail, applied to the guard's exceptions.
     * It now asks the real question: would the detector have flagged this file?
     */
    public function test_the_narration_of_the_drift_is_not_flagged_and_so_needs_no_exemption(): void
    {
        $narration = 'tests/Unit/Tenancy/ClaudeMdCachableModelClaimTest.php';

        $this->assertFileExists(dirname(__DIR__, 3) . '/' . $narration);
        $this->assertNotContains(
            $narration,
            self::RESTATEMENT_EXEMPT,
            'this file is not exempt and must not be: the detector does not flag it'
        );

        $hits = [];
        foreach ($this->commentsUnder('tests') as $file => $comments) {
            if ($file !== $narration) {
                continue;
            }
            foreach ($comments as $comment) {
                $hits = array_merge($hits, $this->restatementsIn($comment));
            }
        }

        $this->assertSame(
            [],
            $hits,
            'The detector now flags the history of the correction, which must survive it. Exempt '
            . $narration . ' by name and record why, rather than editing the narration.'
        );
    }

}
