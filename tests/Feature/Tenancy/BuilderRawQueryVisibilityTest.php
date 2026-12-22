<?php

namespace Tests\Feature\Tenancy;

use Tests\TestCase;

/**
 * GAP-253 -- RAW SQL WRITTEN AS A QUERY-BUILDER METHOD IS IN NO INVENTORY, AND THAT WAS 113 SITES.
 * (115 now; every figure in this docblock is GAP-253's original measurement, and the assertions
 * below are the oracle for the live ones -- the same split the sibling census records about itself.)
 * =================================================================================================
 *
 * THE ROW NAMED TWO STATEMENTS. `SaasRevenueFigures` holds two `selectRaw` calls that
 * `RawQueryTenancyInventoryTest` does not count, and that file's own comment says so. The reason
 * generalises, and the generalisation is worth more than the two statements, so it is measured here.
 *
 * WHY THEY ARE INVISIBLE -- ESTABLISHED AT THE CENSUS, NOT TAKEN FROM THE COMMENT. Three candidate
 * causes were checked and two are innocent:
 *
 *   - NOT the file enumeration. `RawQueryTenancyInventoryTest::phpFiles()` is a fully recursive
 *     `RecursiveIteratorIterator` over `app` and `packages`, so `app/Services` is scanned.
 *   - NOT the comment stripping. Its `codeLines()` drops lines that BEGIN with a comment marker,
 *     which can only make it count more, never fewer.
 *   - IT IS THE PATTERN, and by construction:
 *
 *         RAW_ENTRY_POINT_PATTERN = '/\\?DB::(table|select|insert|update|delete|statement|unprepared)\s*\(/'
 *
 *     That matches the `DB` FACADE's entry points. Raw SQL written as a method ON A BUILDER --
 *     `->selectRaw()`, `->whereRaw()`, `->orderByRaw()`, `->havingRaw()`, `->groupByRaw()`,
 *     `->fromRaw()` -- is never preceded by `DB::`, so it cannot match. Note also that `raw` is
 *     ABSENT from that alternation, so `DB::raw()` is outside it too.
 *
 * THE INSTRUMENT IS VALIDATED AGAINST THE LIVE CENSUS IN BOTH DIRECTIONS, which is the only reason
 * the blind-spot figures below can be trusted: counting the same pattern over the same enumeration
 * reproduces that test's `['app' => N, 'packages' => 45]` EXACTLY -- the premise test derives
 * both sides rather than restating a figure, because the pair written here read `253` against a
 * live `285` and nothing checked it. (Its
 * 2026-11-26 NOTE: this pair was 229/45 until the integration checkpoint, and it moved because the
 * sibling census legitimately moved, not because this instrument drifted. FOUR raw sites arrived
 * across two branches and each is named in that file's own chain of notes: `RefundPolicy::allows()`
 * (GAP-140), `OrderCurrencyStamp::configuredSymbolFor()` (GAP-278) and `PackingSlip`'s two reads
 * (ORD-008). This file's own instrument measured 232 live BEFORE the figure here was touched,
 * which is the order this test demands -- it says "do NOT adjust this to match: find out which
 * census changed" -- and the answer is that the codebase did.)
 * (AND AGAIN, 247 -> 253, at the integration reconciliation of 2026-11-26: SIX more raw sites
 * arrived across three branches -- `ReturnInspection`'s three, `ModuleTrust`'s two and
 * `PriceExplanation`'s one -- and two of the three branches had never declared them anywhere, so
 * the sibling census was already short before the merge that was blamed for it. Same order of work:
 * the six were located and read first, and this figure followed.) (Its
 * method NAME says "one hundred and sixty eight" and a comment in it says 112; both are stale, and
 * its docblock already records that the name is an identity the CI gate matches on and that "the
 * assertions carry the real figures". So the assertion is the oracle, and this agrees with it.)
 *
 * COMMENTS ARE STRIPPED WITH `token_get_all()`, NOT BY LINE PREFIX. CLAUDE.md records eight
 * occasions when a census was satisfied -- or broken -- by prose about the thing it measures, and
 * this file would be a prime candidate: it is surrounded by comments containing the literal strings
 * it searches for. A token-based strip removes a trailing comment on a live code line too, which a
 * prefix test cannot.
 *
 * WHAT THIS TEST IS AND IS NOT. It is a VISIBILITY ratchet: it counts the sites the existing
 * inventory cannot see, so the number cannot grow unnoticed. It is NOT a tenancy classification --
 * it does not say which of the 113 need a `store_id` predicate, and it must not be read as saying
 * they are safe. Classifying them is the follow-up GAP-253 implies, and it is a real piece of work:
 * `RawQueryTenancyInventoryTest` carries per-table totals (198 and 86) that a classification pass
 * would have to rebuild. Adding only `SaasRevenueFigures`' two rows to that inventory would have
 * been worse than leaving them out, because a total of 2 out of 113 implies the other 111 are
 * accounted for.
 *
 * ON THE TWO STATEMENTS THEMSELVES, the row's own disposition stands and is re-checked here:
 * `plan_orders` and `users` are in neither `scoped_models`, so `StoreScope` short-circuits and adds
 * no predicate for ANY principal -- the reach is identical whether the statement is raw or
 * Eloquent. And the figure is the PLATFORM's own revenue across every tenant, so a tenant predicate
 * would make it wrong. What was missing was the entry, and this is the entry.
 */
class BuilderRawQueryVisibilityTest extends TestCase
{
    /** The live census's own pattern, copied so this test measures what that test measures. */
    private const RAW_ENTRY_POINT_PATTERN = '/\\\\?DB::(table|select|insert|update|delete|statement|unprepared)\s*\(/';

    /**
     * Raw SQL expressed as a method on a query builder.
     *
     * `GAP-844`: THIS IS NO LONGER WHAT THE CENSUS COUNTS WITH, and the reason is the finding. It
     * requires the `->` of a method call on an instance, so `PlanCoupon::whereRaw(...)` -- the
     * static spelling Eloquent's facade-style forwarding makes idiomatic -- matched nothing, and 54
     * raw sites in `app/` were outside a census whose subject is raw SQL no global scope can see.
     * It is kept because the arrow-spelled figure it reports is still measured beside the whole
     * one, and because `test_the_live_censuss_pattern_cannot_match_a_builder_raw_statement` drives
     * it on a fixture.
     */
    private const BUILDER_RAW_PATTERN = '/->\s*(selectRaw|whereRaw|orWhereRaw|havingRaw|orHavingRaw|orderByRaw|groupByRaw|fromRaw|joinRaw|whereIntegerInRaw)\s*\(/';

    /**
     * The same ten methods as NAMES, for the tokeniser. A closed set: these are Laravel's query
     * builder's raw entry points, and `raw` is deliberately absent -- `DB::raw()` is counted in its
     * own bucket.
     *
     * @var list<string>
     */
    private const BUILDER_RAW_METHODS = [
        'selectRaw', 'whereRaw', 'orWhereRaw', 'havingRaw', 'orHavingRaw', 'orderByRaw',
        'groupByRaw', 'fromRaw', 'joinRaw', 'whereIntegerInRaw',
    ];

    private const DB_RAW_PATTERN = '/\\\\?DB::raw\s*\(/';

    /**
     * @return array<string, array{visible: int, builder: int, dbRaw: int, files: array<string, list<int>>, arrowSpelled: int, rawLines: array<string, true>}>
     */
    private function census(): array
    {
        $out = [];

        foreach (['app', 'packages'] as $root) {
            $visible = $builder = $dbRaw = $arrowSpelled = 0;
            $files = [];
            $rawLines = [];

            foreach ($this->phpFiles($root) as $relative) {
                $code = $this->sourceWithoutComments(base_path($relative));
                $lines = explode("\n", $code);

                /*
                 * `GAP-844`. THE TOKENISER ANSWERS "does this line hold a raw builder CALL", not a
                 * pattern asking "is the method name preceded by `->`". See `builderRawLines()`.
                 */
                $builderLines = $this->builderRawLines($code);

                foreach ($lines as $index => $line) {
                    $isEntry = (bool) preg_match(self::RAW_ENTRY_POINT_PATTERN, $line);
                    $isBuilder = isset($builderLines[$index + 1]);

                    if ($isEntry) {
                        $visible++;
                    }

                    /*
                     * THE FIGURE THE ARROW-ONLY PATTERN USED TO REPORT, kept as a measurement so
                     * the size of the blind spot `GAP-844` names stays a standing number rather
                     * than a sentence in a comment. It is asserted beside `builder` below.
                     */
                    if (! $isEntry && preg_match(self::BUILDER_RAW_PATTERN, $line)) {
                        $arrowSpelled++;
                    }

                    if ($isBuilder && ! $isEntry) {
                        $builder++;
                        $files[$relative][] = $index + 1;
                        $rawLines[$relative . ':' . ($index + 1)] = true;
                    }

                    if (! $isEntry && ! $isBuilder && preg_match(self::DB_RAW_PATTERN, $line)) {
                        $dbRaw++;
                        $rawLines[$relative . ':' . ($index + 1)] = true;
                    }
                }
            }

            $out[$root] = [
                'visible' => $visible, 'builder' => $builder, 'dbRaw' => $dbRaw, 'files' => $files,
                'arrowSpelled' => $arrowSpelled,
                /* Every line this census counted as invisible-but-raw, keyed `file:line`, so the
                   reconciliation below can compare WHICH lines rather than how many. */
                'rawLines' => $rawLines,
            ];
        }

        return $out;
    }

    /**
     * `GAP-844` -- WHICH LINES HOLD A CALL TO A RAW BUILDER METHOD, BY ANY SPELLING AT ALL.
     *
     * THE SAFE SET IS ENUMERATED, NOT THE DANGEROUS ONE. This looks at the method NAME and at the
     * `(` that follows it, and deliberately does NOT look at what precedes the name -- so there is
     * no list of call syntaxes to be short by one. `$q->whereRaw(`, `PlanCoupon::whereRaw(`,
     * `self::whereRaw(`, `$q?->whereRaw(` and a name on its own line after the arrow are all the
     * same two tokens to the lexer, and all of them land here.
     *
     * The method name is the only thing a source census can key on: `BUILDER_RAW_METHODS` is a
     * closed set defined by Laravel's query builder, unlike the open set of ways to invoke them.
     *
     * @return array<int, true> line numbers, keyed so a caller can `isset()` them
     */
    private function builderRawLines(string $code): array
    {
        $tokens = token_get_all($code);
        $count = count($tokens);
        $lines = [];

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if (! is_array($token) || $token[0] !== T_STRING
                || ! in_array($token[1], self::BUILDER_RAW_METHODS, true)) {
                continue;
            }

            $j = $i + 1;

            while ($j < $count && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                $j++;
            }

            if (($tokens[$j] ?? null) !== '(') {
                continue;
            }

            $lines[$token[2]] = true;
        }

        return $lines;
    }

    /**
     * Comments replaced by the newlines they spanned, so line numbers survive.
     *
     * `Tests\Support\StripsSourceComments` exists for PHP sources, and this is the same idea done
     * positionally because the line NUMBERS are part of what is reported.
     */
    private function sourceWithoutComments(string $path): string
    {
        return $this->codeWithoutComments((string) file_get_contents($path));
    }

    /**
     * The same strip over a string, so a FIXTURE can drive the same pipeline the census runs.
     *
     * Split out for `test_the_inverted_census_names_every_spelling_and_no_prose_about_one`: a
     * fixture proving the census sees a shape is worth nothing if it exercises a different
     * composition from the one the census uses.
     */
    private function codeWithoutComments(string $source): string
    {
        $tokens = token_get_all($source);
        $out = '';

        foreach ($tokens as $token) {
            if (is_array($token)) {
                if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                    $out .= str_repeat("\n", substr_count($token[1], "\n"));

                    continue;
                }

                $out .= $token[1];

                continue;
            }

            $out .= $token;
        }

        return $out;
    }

    /** @return list<string> relative paths, the same enumeration the live census uses */
    private function phpFiles(string $dir): array
    {
        $base = base_path($dir);

        if (! is_dir($base)) {
            return [];
        }

        $files = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = ltrim(str_replace(base_path(), '', $file->getPathname()), '/');
            }
        }

        sort($files);

        return $files;
    }

    /**
     * THE PREMISE, AND WITHOUT IT EVERY FIGURE BELOW IS UNANCHORED: this file's reading of the
     * census's own pattern reproduces the census's own asserted totals.
     */
    public function test_premise_this_instrument_reproduces_the_live_censuss_asserted_totals(): void
    {
        $census = $this->census();

        $this->assertSame(
            /*           404 -> 405 in app/ on 2026-12-06 [`CHAN-004` / `P04-CH-01` obligation 4]: ONE
           `DB::table('products')` statement in
           `App\Http\Controllers\MerchantChannelController::imports()`, which lists the store's own
           products for the dropdown a merchant answers an unmatched channel line with. It names
           `store_id` -- so `products` moves 17 -> 18 in the per-table map below and ITS UNSCOPED
           HALF STAYS AT 3, which is the assertion that matters. Written as a raw builder read
           rather than through `Product` deliberately: `Product` is NOT in `config/tenancy.php`'s
           `scoped_models`, so Eloquent would supply no predicate either and the raw form makes the
           hand-written one visible to this census. The importer's own reads are `$this->db->...`
           and are not `DB::` entry points, so they do not land here; they are covered by
           `ChannelOutboundSyncTest::test_every_statement_in_the_channels_namespace_names_the_tenant`,
           which requires the tenant column to be named in the statement's own SOURCE. */
            /* 429 -> 435 in app/ on 2026-12-06 [`J31`'s approver limb, lane I]: six `DB::table()`
               statements in the new {@see \App\Services\Kyc\KycReviewers}. The attribution, and
               why `kyc_reviewers` has no `store_id` column to name, are recorded against
               `RawQueryTenancyInventoryTest`'s own per-directory assertion rather than restated
               here -- this file's premise exists to agree with that census, and a second copy of
               the reasoning is a second thing to go stale.
               RELEVANT TO THIS FILE'S OWN SUBJECT: not one of the six is builder-raw. They are
               `where`/`whereNull`/`pluck`/`first`/`update`/`insertGetId` with bound parameters, and
               the file contains no `DB::raw`, `selectRaw`, `whereRaw`, `havingRaw` or `orderByRaw`
               anywhere -- deliberately: `all()` wants live rows first and takes `orderBy('revoked_at')`
               ascending (NULLs first on both engines this project runs) rather than the obvious
               `orderByRaw('revoked_at is null desc')`, which would have bought nothing and added a
               builder-raw site to two censuses for a sort order. So the invisible-site count below
               does not move and no new dynamic fragment needs declaring. */
            /* 427 -> 429 in app/ on 2026-12-06 [`SUPPORT-001`, lane I, same day as the entry
               below]: TWO `DB::table()` statements in
               {@see \App\Services\SupportTicketAssignments::handOver()} -- the confined ticket's
               existing assignment row read, then the one update that re-owns it without touching
               `response_due_at` (`assign()` restamps that and would clear a breach as a side
               effect of reassigning a departed colleague's late tickets). Both are declared in
               `ServiceLayerRawQueryInventoryTest::STORE_LESS_BY_DESIGN` and that file's caller
               ratchet now covers THREE callers; `$scoped` did not move.
               RELEVANT TO THIS FILE'S OWN SUBJECT: neither is builder-raw. They are
               `where`/`first`/`update` with bound parameters, and `app/Services/SupportQueue.php`
               and `app/Support/SupportAccess/SupportAccessTrail.php` -- the other two files of this
               slice -- contain no `DB::` entry point at all (both are Eloquent), nor any `DB::raw`,
               `selectRaw`, `whereRaw`, `havingRaw` or `orderByRaw`, so the invisible-site count
               below does not move and no new dynamic fragment needs declaring. */
            /* 404 -> 427 in app/ on 2026-12-06 [`SUPPORT-001` / `IAM-001`, lane I]: seventeen
               `DB::table()` statements in `app/Services/SupportTeams.php` and six in
               `app/Support/Iam/OperatorDelegations.php`. THE CENSUS THAT MOVED IS THE LIVE ONE AND
               THE REASON IS KNOWN, which is what this premise's own message asks for: the
               attribution is recorded against `RawQueryTenancyInventoryTest`'s own assertion, with
               the note that both censuses had been red for two commits before anybody ran this
               directory.
               RELEVANT TO THIS FILE'S OWN SUBJECT: not one of the twenty-three is builder-raw.
               They are `where`/`whereIn`/`insert`/`update`/`delete`/`insertGetId` with bound
               parameters, and neither file contains `DB::raw`, `selectRaw`, `whereRaw`,
               `havingRaw` or `orderByRaw` anywhere -- so the invisible-site count below does not
               move and neither file needs a dynamic-fragment declaration. The one new declaration
               in this file comes from `P05-14` instead, and is `PlatformAnalyticsFigures`'. */
            /* 408 -> 409 in app/ on 2026-12-06 [`P04-P6-04`, the double-payout fix]:
               `RefundIntegrityService::refundsInFlightAtTheProvider()`, the read that lets the
               entitlement cap subtract a refund already on its way to the customer. The live
               census moved first and this premise follows it.
               407 -> 408 in app/ on 2026-12-06 [`P04-P6-05`, the FOURTH gateway refund rail]:
               `XenditRefundDriver::storeOfCapture()`, the fourth copy of the identical one-line
               read, for the identical reason. RELEVANT TO THIS FILE'S OWN SUBJECT, as the bundle
               entry below puts it: the statement is NOT builder-raw -- `where`/`orderByDesc`/
               `value` with bound parameters, no `DB::raw`, `selectRaw`, `whereRaw` or `havingRaw`
               anywhere in the file -- so the invisible-site count below does not move and no new
               dynamic fragment needs declaring. THE LIVE CENSUS MOVED FIRST.
               407 -> 408 in app/ on 2026-12-06 [`P04-P6-05`, the THIRD gateway refund rail]:
               `MollieRefundDriver::storeOfCapture()`, which reads `order_gateway_references` to
               learn which store took the capture a refund names. Raw for the reason the live
               census records: the store is the ANSWER here, so a tenant-scoped read would be
               circular. THE LIVE CENSUS MOVED FIRST and this premise follows it -- the whole point
               of this assertion is that a disagreement between the two means one of them changed
               without the other, so it is resynced only after reading why.
               */
            /* INTEGRATION 2026-12-06 (lane p-d-money): this premise mirrors the live
               census, RE-MEASURED to app=541 on the merged tree. Both branches' own-tree
               premise history is kept above; the asserted value is below (conflict 2). */
            /* 326 -> 327 in app/ on 2026-12-02 [`PRD-005` / `GAP-184`]: ONE `DB::table()`
               statement in `App\View\Composers\BundleProductStorefrontScope::ownRowMembers()`,
               which re-resolves a `bundle_products` row with the `store_id` the vendored reader
               lacks. THE CENSUS THAT MOVED IS THE LIVE ONE AND THE REASON IS KNOWN, which is what
               this premise's own message asks for: the delta and the reason are recorded against
               `RawQueryTenancyInventoryTest`'s own assertion, which also carries why the table
               cannot go through a model.
               RELEVANT TO THIS FILE'S OWN SUBJECT: the statement is NOT builder-raw. It is
               `where`/`orderBy`/`first` with bound parameters and no `DB::raw`, `selectRaw`,
               `whereRaw` or `havingRaw` anywhere in the file, so the invisible-site count below
               does not move and no new dynamic fragment needs declaring. */
            /* 253 -> 272 in app/ on 2026-11-27 [`P04-P4-02` / `INV-001` / `INV-007`]: the
               nineteen `DB::table()` statements of `app/Services/WarehouseInventory.php`. THE
               CENSUS THAT MOVED IS THE LIVE ONE AND THE REASON IS KNOWN, which is what this
               premise's own message asks for: nineteen statements were added to
               `app/Services/`, every one naming `store_id`, and
               `ServiceLayerRawQueryInventoryTest` carries the scoped/store-less split.
               RELEVANT TO THIS FILE'S OWN SUBJECT TOO: none of the nineteen is builder-raw.
               They are plain `where`/`decrement`/`updateOrInsert`/`insertGetId` calls with
               bound parameters and no `DB::raw`, `selectRaw`, `whereRaw` or `havingRaw`
               anywhere in the file, so the invisible-site count below does not move and no
               new dynamic fragment needs declaring. */
            /* 232 -> 247 in app/ on 2026-11-26 [OPS-001]: the fifteen `DB::table()` statements of
               `app/Services/SaasOperationsProbe.php`. The figure here only has to follow the live
               census's, which is this test's whole job — and the probe is relevant to this file's
               own subject for a second reason: an earlier draft of it had THREE builder-raw
               statements (two `GROUP BY` aggregates over `settings` and one over `failed_jobs`),
               which would have landed in the blind spot this file measures. All three were
               rewritten in the builder's own vocabulary, so the invisible-site count below does
               not move. */
            /* 247 -> 253 on 2026-11-26 [the integration reconciliation], AND THIS FILE'S OWN RULE
               WAS FOLLOWED RATHER THAN QUOTED: the message below says "do NOT adjust this to
               match: find out which census changed", so the six statements were located and read
               BEFORE this figure moved. They are `ReturnInspection`'s three (RET-002),
               `ModuleTrust`'s two (MARKET-004) and `PriceExplanation`'s one (PRICE-006), named per
               file with their predicates and their tables beside
               `RawQueryTenancyInventoryTest`'s own per-directory assertion. The codebase changed;
               this instrument did not. */
/* 278 -> 281 on 2026-11-29 [`ORD-008`], AND THIS FILE'S OWN RULE WAS FOLLOWED
               RATHER THAN QUOTED, exactly as the note above it records: the message below says
               "do NOT adjust this to match: find out which census changed", so the three
               statements were located and read BEFORE this figure moved. They are the stage read,
               the `upsert()` and the `delete()` of `app/Services/OrderFulfilment.php` (the
               picked/packed fulfilment stage), every one naming `store_id` as a predicate or as a
               key column and conflict target, and `ServiceLayerRawQueryInventoryTest` carries the
               scoped/store-less split (+3 scoped, store-less unchanged at 51). The codebase
               changed; this instrument did not.

               RELEVANT TO THIS FILE'S OWN SUBJECT TOO: none of the three is builder-raw. They are
               plain `where`/`first`/`upsert`/`delete` calls with bound parameters, and that file
               contains no `DB::raw`, `selectRaw`, `whereRaw`, `havingRaw` or `orderByRaw` at all,
               so the invisible-site count below does not move and no new dynamic fragment needs
               declaring. */
/* 281 -> 282 on 2026-11-30 [`P04-P4-02` hardening]: the `store_id`-predicated
               `lockForUpdate()` added to `WarehouseInventory::updateWarehouse()`. It contains no
               `DB::raw`, `selectRaw`, `whereRaw`, `havingRaw` or `orderByRaw`, so the
               INVISIBLE-site count below does not move and no new dynamic fragment needs
               declaring -- same disposition as the ORD-008 note above. */
/* 278 -> 279 on 2026-11-29 [`J20` / `GAP-257`], AND THIS FILE'S OWN RULE FOLLOWED
               RATHER THAN QUOTED -- the message below says "do NOT adjust this to match: find out
               which census changed", so the statement was located and read BEFORE this figure
               moved. It is ONE statement, `OrderFinancialService::markFinancialAsPaid()`'s locked
               read of the order a financial row belongs to, which the owner's "terminal for credit"
               ruling needs before it may credit a wallet. It names `store_id`, it is written in the
               builder's own vocabulary with no raw SQL fragment of any kind, so the invisible-site
               count below does not move and nothing new needs declaring. The codebase changed; this
               instrument did not. */
                                /* 282 -> 283 on 2026-11-30 [`J39`/`J20`]: one more raw entry point, whose `store_id`
           comes from the ORDER'S FINANCIAL ROW and never from a caller. THREE successive merges
           moved this number and no two of them could see each other -- 278 at the candidate, 281
           after ORD-008, 282 after J48 (that one the integrator's own lockForUpdate), 283 now.
           Measured on the integrated tree every time; never added up from the branches. */
            /* 285 -> 280 on 2026-12-01, AND THIS FIGURE WAS ALREADY WRONG BEFORE THAT, WHICH IS
               THE MORE USEFUL HALF OF THE FINDING.
               THE REAL MOVE: six raw entry points removed from `app/Models/Utility.php` by
               `e0133187d`, which replaced the `SET FOREIGN_KEY_CHECKS` statements of
               `country_insert()`, `state_insert()` and `city_insert()` with
               `Schema::disable/enableForeignKeyConstraints()` so that `migrate:fresh --seed`
               could run on SQLite. Measured: that file read 7 at `e0133187d^` and reads 1 now. The
               live census's own figure and `ResidualTenancyExposureTest`'s six `path:line` rows are
               corrected in the same change, which is this premise working as designed -- it is the
               only thing that compares the two censuses.
               AND THE DRIFT IT ALSO EXPOSED: this premise declared 285 while the live census
               declared **286**, so the two disagreed by one even before the removal. `J39`-b's
               `RefundIntegrityService::amountActuallyPaid()` read moved the live census 285 -> 286
               and did not move this file, so the premise was red on arrival for a second,
               independent reason. Both halves are resolved by MEASURING, which is what this
               assertion's own message demands.
               280 -> 287 on 2026-12-01 [OPS-001 / `GAP-368`]: the live census moved by SEVEN and
               this premise is MEASURED against it rather than adjusted to match, which is what its
               own message demands. Six are the integration-failure record's (one writer, five
               readers); the seventh is `GatewayReference.php`'s fifth statement, which arrived with
               the money lane's merge `0fbb04754` and had left BOTH censuses red on the dev tip
               `ecc2e8498` -- located by diffing per-file counts between `c1f89f459` and that tip,
               not by reading a diff. The money lane reached 281 from the other side of the same
               merge -- 280 + that one statement, which it could name as `GatewayReference::recorded()` --
               so the two diagnoses of the drift agree and 287 is 281 plus this slice's six. The two
               CENSUSES agree again at 287, which is the only thing this premise asserts.
               288 -> 307 on 2026-12-02 [owner rulings `J45`/`J46`/`J47`/`J53`, `I10`/`I19`]:
               nineteen new entry points in four first-party services and one operator controller.
               The live census carries the whole argument, table by table; this file is the second
               statement of the same number and must move with it or neither measures anything.

               287 -> 288 on 2026-12-02 [`P04-P4-02` gap (c) / integrator]: THE TWO CENSUSES NEVER
               DISAGREED, AND THAT IS THE LESSON. The live census ALREADY asserted 288; this premise
               was the copy that was not updated. `9ffd20226` added
               `WarehouseController::variantBreakdowns()`'s `DB::table('product_variants')` read,
               `2c9cf7423` moved the live assertion to 288, and this file -- a SECOND statement of
               the same figure, plus a THIRD inside this premise's own failure message -- was left
               behind. A lane that hit the red read the message, went looking for a census that had
               moved against the other, and reported the two as genuinely disagreeing; what had
               happened is the duplicated-figure hazard with the repair applied to one copy of
               three. The message's instruction is still the right one and was followed -- the
               answer was "the live one moved and was already fixed; this is the stale copy".
               MEASURED BEFORE WRITING, not inferred from the red: the two methods' per-file counts
               were diffed site by site and agree exactly, 333 = app 288 + packages 45. They agree
               DESPITE stripping comments differently -- the live census's `codeLines()` is a
               line-PREFIX filter (it drops a line only if the line STARTS with `*`, `//`, `/*` or
               `#`) while this file's `sourceWithoutComments()` is a real `token_get_all()` strip,
               so a `DB::table(` after code on a line that opens with `/*`, or inside a trailing
               `//` comment, would be counted by exactly one of them. Nothing in the tree exercises
               that today; it is a latent disagreement, and if these two ever differ by a site that
               a per-file diff shows in only one of them, THAT is where to look first.
               The new site is `store_id`-predicated with the id from the controller's own
               `resolveStore()`, so the store-less set is unchanged.
               288 -> 293 on 2026-12-02 [`J37`]: the marketing lane's referral path added five
               entry points and moved neither census; both are measured here rather than adjusted,
               and the live census's own note names all five. This is the SECOND time in one day
               this premise has moved for a reason outside its own file, which is the argument for
               it existing.
               293 -> MEASURED on 2026-12-02 at integration [`J37` + the platform lane]: two lanes
               each moved this figure against a DIFFERENT base -- the referral path to 293 from 288,
               the platform lane to 307 from 288 -- so neither branch's number is the merged tree's
               and the integrator measured it rather than adding 5 and 19 together. The platform
               lane's own argument for its nineteen is kept verbatim in the live census's note: four
               query-builder services on the merits, one door per table, no relationship, no
               route-model binding and no model event, with the cached-model census recorded as the
               second reason.
               312 -> 323 on 2026-12-02 at integration: eleven more, from the returns and refund
               lanes merging the same day. Measured on the merged tree rather than summed from the
               two branches -- the lesson this premise has now learned three times in one day. And
               a fourth lesson, mine, in two parts. This is the THIRD time I have put a delta note
               AFTER this comment's closing delimiter instead of inside it, breaking the file; the
               anchor to use is that delimiter, not the array line below it. And writing the
               delimiter as prose inside the comment closed it early and broke the file a FOURTH
               time -- which is the same class as the censuses here that read their own explanatory
               text, arriving in the sentence that was describing it. */
            /* GAP-143 (a) / `GAP-1399`+: 328 -> 329 in `app/` on 2026-12-03. ONE
               `DB::table('orders')` statement in
               `App\Services\HistoricalTaxOverchargeReport::forStore()`, the READ-ONLY
               historical impact assessment the owner's ruling required (*"Prepare a
               read-only impact assessment"*). It carries `->where('store_id', $storeId)`
               at the call site, which is why the `orders` unscoped half below does NOT
               move, and `HistoricalTaxOverchargeReportTest` asserts the read-only
               property twice -- by comment-stripped source census over a closed list of
               forbidden names, and behaviourally with `DB::listen()` requiring every
               statement's verb be `select` or `pragma`. Raw rather than Eloquent
               DELIBERATELY: `Order` is `Cachable`, and an assessment of what is stored
               must not read a cache that a later Eloquent write would have flushed. */
            /* 329 -> 331 on 2026-12-03: the two `stores`-by-slug reads P1-SEC-97/99 added to
               `ModuleAdministrativeRouteGuard`, which are security controls rather than new
               exposure. The reasoning is in `OwnedPathRawQueryInventoryTest`'s 47 -> 49 note and
               the sibling total's own note; it is not restated here. */
            /* 331 -> 335 in `app/` on 2026-12-04 [`P04-CH-01` / `CHAN-001`..`CHAN-004`]: the four
               `DB::table()` statements the merchant sales-channel screen needs, THREE of them the
               tenant resolver itself. `MerchantChannelAccess`: `stores` by `created_by` (the
               principal's owned set), `users` by id (is the tenant root a type-`admin` row, which
               P1-SEC-67b requires), `stores` by id (does the operator's pointer name a row that
               exists). `MerchantChannelController`: `products` by `store_id`, the catalogue the
               per-channel rules screen walks.
               RELEVANT TO THIS FILE'S OWN SUBJECT: none of the four is builder-raw. All four are
               `where`/`value`/`exists`/`pluck`/`get` with bound parameters, and the files contain
               no `DB::raw`, `selectRaw`, `whereRaw`, `havingRaw` or any other builder-raw method —
               so the invisible-site count below does NOT move and no new dynamic fragment needs
               declaring. The one `havingRaw` this change introduced is in
               `database/migrations/`, which this census does not scan (`app` and `packages` only).
               WHY RAW AND NOT ELOQUENT, since that is the question a reader should ask of a
               resolver: the `stores`/`users` reads ARE the tenancy decision, so they are asked of
               the table rather than through a `Cachable` model that could answer from a cache a
               raw write had left stale; and `Product` is `Cachable` AND absent from
               `scoped_models`, so Eloquent would add no predicate and could serve a pre-write row.
               The classification per site is in `RawQueryTenancyInventoryTest` (`products`
               13 -> 14 with the unscoped half unmoved, `stores` 31 -> 33 with its unscoped half
               30 -> 32, `users` 8 -> 9 unscoped), which is where the reasoning for each lives.
               MEASURED BY THE LANE AND NOT AT INTEGRATION, which is the only reason this note
               reads differently from the one above it: `tests/Feature/Tenancy` is in no lane's
               per-slice set, so CLAUDE.md records the red landing on the integrator two merges
               later. It was run here deliberately because this diff adds raw statements to
               `app/`. */
            /* 331 -> 343 on 2026-12-05 [lane C-INV]: this is the PREMISE case, which exists to
               prove this instrument still reproduces the live census's totals -- so it moves with
               `RawQueryTenancyInventoryTest`, where the twelve are attributed file by file and
               where the measurement that ELEVEN of them had already landed is recorded.
               343 AND 336 WERE EACH TRUE OF ONE LANE AND 348 IS TRUE OF THE MERGED TREE, which
               is what this premise case is for: it compares this instrument with the live
               census, and a merge in which each lane reads its own tree is exactly when the
               two could silently disagree. MEASURED IN ONE RUN rather than added -- 336 + 12
               happens to give 348, and an arithmetic that agrees by luck teaches the wrong
               habit: the builder-raw figure below could not be reached by any sum of the two
               lanes' readings, because they BRACKET it rather than add to it. */
            /* 335 -> 336 in app/ on 2026-12-05 [`CUST-005`]: ONE `DB::table()` statement in
               `App\Support\Commerce\VerifiedPurchase::settledRefundOrderIds()` -- clause 3b, the
               refund exclusion that stops a refunded order going on verifying a purchase. THE
               CENSUS THAT MOVED IS THE LIVE ONE AND THE REASON IS KNOWN: the statement is
               deliberately raw rather than `OrderRefund::query()`, which is `Cachable`, and the
               argument is written out where the code is.
               RELEVANT TO THIS FILE'S OWN SUBJECT: the statement is NOT builder-raw. It is
               `whereIn`/`where`/`whereNull`/`orWhere`/`pluck` with bound parameters, and the file
               contains no `DB::raw`, `selectRaw`, `whereRaw` or `havingRaw` -- so the
               invisible-site counts below do not move and no new dynamic fragment needs declaring.
               MEASURED BY THE LANE, not at integration: `tests/Feature/Tenancy` is in no lane's
               per-slice set, which CLAUDE.md records as how such a red reaches the integrator two
               merges later. It was run here because this diff adds a raw statement to `app/`. */
            /* 348 -> 349 [2026-12-05, the `m-reviews` merge]: the premise follows the live
               census, where the one new `order_refunds` site is attributed. */
            /* 335 -> 337 in app/ on 2026-12-05 [`PRD-003`/`PRD-006`]: the two reference-table
               reads of the collections feature, both carrying `store_id`. THE CENSUS THAT MOVED IS
               THE LIVE ONE AND THE REASON IS KNOWN — it is recorded against
               `RawQueryTenancyInventoryTest`'s own assertion, which is what this premise's message
               asks for. RELEVANT TO THIS FILE'S OWN SUBJECT: neither of the two is builder-raw
               (plain `where`/`exists`/`pluck` with bound parameters), but the same slice DID add
               six builder-raw sites elsewhere in the feature, and those move the invisible-site
               figures below and add one DYNAMIC_RAW_FRAGMENTS declaration. */
            /* 349 -> 351 [2026-12-05, the `n-catalog` merge]: the premise follows the live
               census, where the two collections reference-table reads are attributed. */
            /* 351 -> 361 [2026-12-05, `PRD-005`]: the premise follows the live census, where the
               ten `ProductComplements` sites are attributed. RELEVANT TO THIS FILE'S OWN SUBJECT:
               NONE of the ten is builder-raw -- every one is plain `where`/`pluck`/`get`/`insert`/
               `update`/`delete`/`leftJoin` with bound parameters and no `selectRaw`, `whereRaw`,
               `havingRaw` or `orderByRaw` anywhere in the class -- so the invisible-site figures
               below do NOT move and no `DYNAMIC_RAW_FRAGMENTS` declaration is needed. That is the
               half worth stating: a premise that moves while the subject figures do not is the
               evidence that the new statements added no raw SQL at all. */
            /* AND LANE P-MKT2'S PARAGRAPH FOLLOWS VERBATIM WITH ITS FIGURE NOT TAKEN. Its
               reading of its own new statement is the evidence and is not recoverable from the
               number; the number is not, because the lane measured 351 -> 352 on a base that
               carried neither `PRD-005`'s ten sites nor the merges above it. 361 is NOT raised
               to 362 here either -- that is arithmetic, and this file's own history is a list of
               lanes doing it wrong. THE PREMISE IS EXPECTED RED ON THIS BRANCH, by instruction,
               with the delta handed to the integrator to re-measure in one pass. MEASURED ON
               THIS BRANCH for the hand-off: app 362, packages 45 -- the one new site and
               nothing else. */
            /* 351 -> 352 [2026-12-05, lane P-MKT2 / `MKT-001` (d)]: ONE new `DB::table()`
               statement, in `App\Support\Metrics\CouponRedemptionsByCoupon::forStore()` -- the
               per-coupon redemption count. THE CENSUS THAT MOVED IS THE LIVE ONE AND THE REASON IS
               KNOWN, which is what this premise's message asks for; it is recorded against
               `RawQueryTenancyInventoryTest`'s own assertion too.
               RELEVANT TO THIS FILE'S OWN SUBJECT: the statement IS builder-raw -- one
               `selectRaw()` holding a constant string -- so the `app builder-raw` and `projection`
               figures below move by one each. No dynamic fragment is declared because the string
               is constant: `$storeId` and the coverage boundary are bound parameters on the
               builder, not interpolated into SQL. */
            /* 398 -> 404 [2026-12-05, `SUPPORT-001`, lane B]: this premise MIRRORS the live
               census, and the point of mirroring it is that both had to move together -- the six
               new statements are `SupportTicketAssignments`', and the live census's own note
               attributes them. `packages` is unchanged. */
            /* 404 -> 412 in app/ on 2026-12-06 [`INV-002`, the stock-hold ledger]: EIGHT new
               `DB::table()` statements -- seven in `app/Services/StockHolds.php`, which is the
               single source for the reserved quantity, and one in
               `app/Support/Commerce/InventoryQuantities.php`. THE CENSUS THAT MOVED IS THE LIVE
               ONE AND THE REASON IS KNOWN, which is what this premise's own message asks for: the
               delta is recorded against `RawQueryTenancyInventoryTest`'s per-directory assertion
               and split scoped/store-less by `ServiceLayerRawQueryInventoryTest` (+5 scoped, +2
               store-less, each of the two declared by name with its own argument).
               RELEVANT TO THIS FILE'S OWN SUBJECT, AND THIS ONE DOES MOVE A FIGURE BELOW, unlike
               the six deltas noted above it: ONE of the eight is builder-raw --
               `StockHolds::heldAcross()`'s `->select('line_key', DB::raw('SUM(quantity) as
               units'))`, a constant-string aggregate with nothing interpolated, inside
               `activeFor($store)` which carries the `store_id` predicate. It is a PROJECTION: a
               `SUM()` in a select list cannot add a row to any result, so the `app DB::raw` count
               and the `projection` bucket each move by one and `can widen` does not. The other
               seven are plain `where`/`updateOrInsert`/`first`/`exists` calls with bound
               parameters. */
            /* 404 -> 417 on 2026-12-06 [`P05-09`, the campaign composer]: the thirteen raw entry
               points of `App\Support\Marketing\Campaigns` and `App\Services\Marketing\CampaignSender`.
               THE CENSUS THAT MOVED IS THE LIVE ONE AND THE REASON IS KNOWN, recorded in full
               against `RawQueryTenancyInventoryTest`'s own per-directory assertion, which also
               carries why the tables cannot go through a model and which one statement deliberately
               has no store predicate.

               RELEVANT TO THIS FILE'S OWN SUBJECT: NOT ONE OF THE THIRTEEN IS BUILDER-RAW. They are
               `where`/`first`/`count`/`update`/`insertGetId`/`insertOrIgnore`/`paginate` calls with
               bound parameters, and neither file contains `DB::raw`, `selectRaw`, `whereRaw`,
               `havingRaw` or `orderByRaw` at all -- an early draft of `countsFor()` DID use a raw
               projection with a `GROUP BY`, which would have landed in the blind spot this file
               measures, and it was rewritten as bounded indexed counts for exactly that reason (the
               method's own docblock records it). So the invisible-site count below does not move and
               no new dynamic fragment needs declaring -- same disposition as the `SaasOperationsProbe`
               note above, which is the precedent that prompted the rewrite. */
            /* 417 -> 422 [2026-12-06, `MKT-005`, lane G, the referral journey]: the five
               `App\Support\Referrals\ReferralProgramme` statements, attributed in full against
               `RawQueryTenancyInventoryTest`'s own per-directory assertion.

               RELEVANT TO THIS FILE'S SUBJECT: NOT ONE IS BUILDER-RAW, and an earlier draft of that
               class WAS -- it summed the commission with a `selectRaw` product of
               `final_price * commission`, because the ledger stores no amount column. That would
               have landed squarely in the blind spot this file measures, for a figure that is
               decoration on a merchant's dashboard. It is now a bounded read summed in PHP through
               `ReferralRewards::commissionOn()`, so the invisible-site count does not move and no
               new dynamic fragment needs declaring. */
            /* 422 -> 428 [2026-12-06, `MKT-005`, lane G, the loyalty programme]: the six
               `App\Support\Loyalty\LoyaltyProgramme` statements, attributed in full against
               `RawQueryTenancyInventoryTest`'s own per-directory assertion.

               RELEVANT TO THIS FILE'S SUBJECT: NOT ONE IS BUILDER-RAW, and the first draft of
               `summaryFor()` WAS -- one `groupBy('kind')` carrying `selectRaw('count(*)')` and
               `selectRaw('sum(points_delta)')`, i.e. two dynamic projections in the blind spot this
               file measures, bought for two saved round trips on a screen a merchant opens by hand.
               It is four builder `sum()`/`count()` aggregates instead, which reach no raw census and
               run on both engines. */
            /* 428 -> 437 ON 2026-12-06 AT INTEGRATION, AND THE FIGURE IS MEASURED ON THE MERGED
               TREE. Five deltas from two lanes land in one number: +8 `INV-002` stock holds, +1
               `PickList::forOrders()`, +13 `P05-09` campaign composer, +5 `MKT-005` referrals, +6
               `MKT-005` loyalty. 404 + 8 + 1 + 13 + 5 + 6 = 437 AGREES with what the census reports
               here, which is a cross-check and NOT the source -- each branch's own note above is
               honest about its own tree and short against the merge, which is why both lanes' prose
               is kept whole rather than reconciled into one paragraph. RELEVANT TO THIS FILE'S
               SUBJECT: only the `INV-002` delta moves a bucket below (one projection); all 24 of the
               marketing and pick-list statements are bound-parameter builder calls, as both notes
               state and as the unchanged invisible-site figures confirm. */
            /* 405 -> 458 [2026-12-06, the lane-E integration]. THIS FIGURE AND
               `RawQueryTenancyInventoryTest`'s now AGREE AGAIN, and the gap they closed is worth
               recording: at the merge they read 405 and 437, because two branches had each updated
               ONE of the two files and the conflict was resolved prose-first. Both were then
               re-measured in one pass on the merged tree and both answer 458 -- which is what this
               premise is for. The +21 is attributed per file, and the independent review of the
               unscoped-count rise it carries, in that file's own per-directory note; it is not
               restated here. */
            /* 458 -> 459 [2026-12-06, lane B's second merge]: the one `storeForProduct()`
               statement. Both censuses moved by the same 1, which is what this premise exists to
               say. */
            /* 431 -> 432 in `app/` on 2026-12-06 [`MKT-006`, lane G]: ONE `DB::table('orders')`
               read in `LoyaltyProgramme::reverseForOrderId()`. THE CENSUS THAT MOVED IS THE LIVE
               ONE and the reason is known; the sibling's own provenance note carries the reasoning,
               and this figure is here only to prove the two instruments still agree. */
            /* 428 -> 431 in `app/` on 2026-12-06 [`MKT-003`, lane G]: FOUR NEW AND ONE REMOVED,
               which is why the net is three and why the pair matters more than the total.
               `BogoRule::standsDownFor()` walks the ownership chain of one store id -- `stores` by
               `id`, `users` by `id` for the owner's `plan_id`, `plans` by `id` for the module list,
               and `product_pricing_rules` by `store_id` -- to answer whether the vendored pricing
               engine is the authority for that store, so that two engines never discount one
               basket. The removed one is `LoyaltyProgramme::issueCode()`'s raw `coupons` read,
               which now goes through `Coupon::findByExactCode()`; it was refused by
               `CouponDiscountAuthorizationTest` and the chokepoint is the right answer. */
            /* 459 -> 462 [2026-12-06, lane G's merge]: `BogoRule::standsDownFor()`'s four statements
               less `LoyaltyProgramme::issueCode()`'s removed raw `coupons` read. BOTH CENSUSES MOVED BY
               THE SAME 3, which is what this premise exists to say. RELEVANT TO THIS FILE'S OWN SUBJECT:
               none of the four is builder-raw -- they are plain `where(...)->value()`/`->exists()` calls
               -- so no blind-spot or bucket figure below moves, and the removed statement was not
               builder-raw either. */
            /* 412 -> 413 in app/ on 2026-12-06 [`INV-002`, the BINDING ruling, same lane same
               day]: ONE new `DB::table()` statement, `StockHolds::storeForProduct()`'s read of the
               parent product's `store_id`. The live census moved with it and the reason is recorded
               against `ServiceLayerRawQueryInventoryTest`'s own total, where it is classified as a
               PROJECTION of the column rather than a predicate on it -- the ask-about-the-row shape,
               deliberately unfiltered so that "another store's product" and "no such product" stay
               distinguishable to the caller that compares them.
               RELEVANT TO THIS FILE'S OWN SUBJECT: it is NOT builder-raw -- a plain
               `where(...)->value(...)` -- so it moves no blind-spot figure below. The two figures
               that DO move below belong to the binding predicate and to the policy-aware aggregate,
               and each says so at its own line. */
            /* 408 -> 424 on 2026-12-06 [`P01-LEDGER-SEC-32` (c)/(d), lane M] -- the sixteen
               `settings` statements of the DNS-control challenge and the operator release path.
               The per-table row in `RawQueryTenancyInventoryTest` carries the full reasoning. */
            /* 424 -> 426 on 2026-12-06 [`P01-LEDGER-ORD-09` residual, lane M] -- the two
               ownership-proof statements in `StampOrderDocumentCredentialOnMail::storeOwnsOrder()`,
               which the host-side rewrite of the vendored modules' emailed order links must pass
               before it mints a credential. The live census's own note carries the reasoning. */
            /* 413 -> 419 in app/ on 2026-12-06 [`INV-003`, the stock-history record]: SIX
               statements -- three in `App\Services\StockCorrections`, two new readers in
               `App\Services\StockMovement`, and one `product_variants` list in
               `InventoryController::history()`. THE CENSUS THAT MOVED IS THE LIVE ONE AND THE
               REASON IS KNOWN, which is what this premise's own message asks for: the delta is
               recorded statement by statement against `RawQueryTenancyInventoryTest`'s
               per-directory assertion, and split scoped/store-less by
               `ServiceLayerRawQueryInventoryTest`.

               **RELEVANT TO THIS FILE'S OWN SUBJECT: NONE OF THE SIX IS BUILDER-RAW, so no figure
               below this premise moves and that is the measurement rather than an omission.** All
               six are plain `insert`/`where`/`orderByDesc`/`get` calls with bound parameters; not
               one carries `DB::raw`, `selectRaw`, `whereRaw`, `havingRaw` or an `orderByRaw`. The
               one shape worth naming is `forProductLines()`'s nested `where(function ($line) ...)`
               with an `orWhereIn` inside it, which is a BOUND closure group and not raw SQL -- it
               exists because a variant movement row carries `product_id` NULL, so a history keyed
               on `product_id` alone returns none of a product's variant movements. */
            /* 419 -> 423 in app/ on 2026-12-06 [`INV-002`, the admin API read door for held stock]:
               FOUR `DB::table()` statements in `App\Http\Controllers\Api\StockHoldApiController`
               -- the ownership query the caller's `store_id` is checked against (`stores`), the
               product the caller named (`products`, read UNFILTERED on purpose so "not yours" and
               "no such product" stay different sentences), that product's variants
               (`product_variants`, with `store_id` AND `product_id`) and the one-query name lookup
               (`products`, with `store_id`). The per-table deltas and the argument for the
               unfiltered one are on `RawQueryTenancyInventoryTest`'s own per-table assertion.
               Raw rather than Eloquent because `Product` is `Cachable` AND absent from
               `scoped_models`, so an Eloquent read would add no tenant predicate of its own and
               could still answer from a cache.
               RELEVANT TO THIS FILE'S OWN SUBJECT: ONE of the four is builder-raw, and it is a
               `whereRaw('1 = 0')` -- the fail-closed limb for a principal with no merchant tenant
               root. A static REFUSAL, which is a tenancy control rather than a bypass of one, so
               the `refusal` bucket below moves by one and `can widen` does not. */
            /* 404 -> 405 in app/ on 2026-12-06 [`ANA-003`(b)]: ONE `DB::table('orders')`
               statement in `App\Support\Reports\CustomReportRun::compute()`, the query behind a
               merchant-defined report. It is raw-BUILDER rather than raw-SQL: `where`, a chunked
               `select` of seven named columns and `orderBy`, with bound parameters and no
               `DB::raw`, `selectRaw`, `whereRaw` or `havingRaw` anywhere in the file -- which is
               deliberate, because the date bucketing is done with Carbon in PHP so the whole
               feature runs on SQLite as well as MySQL. So this file's invisible-site and
               projection buckets do NOT move and no dynamic fragment needs declaring; what moves
               is only the entry-point total. The `store_id` predicate is on the same statement,
               and `RawQueryTenancyInventoryTest`'s per-table map records that `orders` gains a
               site with its no-`store_id` count unchanged. */
            /* HAND-OFF, 2026-12-06 [lane I, re-derivation asked for at the `D-29` hand-off]:
               the integrator reports this premise re-pointed to **437** for `app/` on the
               integration tree, after folding in five deltas from two lanes that are not on this
               branch. 427 is the MEASURED reading of THIS branch and is left standing, because the
               merge resolution is a re-measurement and not `437 + 23`: the paragraph four comments
               above records a lane doing exactly that arithmetic and being wrong, and the two
               readings BRACKET rather than add whenever any delta is shared. What the integrator
               needs from here is the attribution, which arithmetic cannot recover: this branch adds
               **23** `app/` entry points, all named above (17 in `app/Services/SupportTeams.php`,
               6 in `app/Support/Iam/OperatorDelegations.php`), and **one** builder-raw site, the
               `ApprovalEligibility` conjunctive `whereRaw` that moves the three figures below by one
               each. `D-29` adds none: `App\Services\Kyc\KycWithdrawalRestriction` holds no `DB::`
               entry point and no raw fragment at all -- measured, not assumed. */
            /* 404 -> 409 in app/ on 2026-12-06 [the money lane]: the five `DB::table()`
               statements itemised against `RawQueryTenancyInventoryTest`'s own per-directory
               assertion -- one in `CodReconciliationReport`, one in `StripeRefundDriver`, three in
               `GatewayReference`. THE CENSUS THAT MOVED IS THE LIVE ONE AND THE REASON IS KNOWN,
               which is what this premise's message asks for.
               RELEVANT TO THIS FILE'S OWN SUBJECT: four of the five are not builder-raw at all --
               `where`/`update`/`insertOrIgnore` with bound parameters -- so they move no figure
               below. The FIFTH is, and it is declared: `CodReconciliationReport` reaches
               `DB::raw()` once, with a `private const` as its whole argument, which moves the
               `app DB::raw` figure and adds one `DYNAMIC_RAW_FRAGMENTS` entry. */
            /* 409 -> 410 on 2026-12-06 [the money lane, the SECOND refund rail]: the one
               `DB::table()` statement in `BraintreeRefundDriver::storeOfCapture()`, itemised with
               its tenancy argument against `RawQueryTenancyInventoryTest`'s own per-directory
               assertion. RELEVANT TO THIS FILE'S OWN SUBJECT: it is not builder-raw -- `where`
               with bound parameters and a `value()` -- so it moves no blind-spot figure below. */
            /* 410 -> 407 in app/ on 2026-12-06 [the money lane's gateway-settings slice]: the
               three raw `insert ... ON DUPLICATE KEY UPDATE` statements in
               `Api\DashboardController`'s three payment handlers became
               `Setting::putForStore()`. THE CENSUS THAT MOVED IS THE LIVE ONE AND THE REASON IS
               RECORDED against `RawQueryTenancyInventoryTest`'s own assertion, including why the
               removal reduces reach rather than only the count.
               RELEVANT TO THIS FILE'S OWN SUBJECT: none of the three was builder-raw in this
               file's sense either -- they were `DB::insert()` with a full SQL string and bound
               parameters, not `DB::raw`/`selectRaw`/`whereRaw`/`havingRaw` -- so the
               invisible-site count below does not move and no declared dynamic fragment is
               withdrawn.
               409 -> 407 in app/ on 2026-12-06 [`P04-P5-02` residual]: the last two raw
               `insert into settings ... ON DUPLICATE KEY UPDATE` statements, in
               `Api\DashboardController::EmailSetting()` and `::LoyalitySetting()`. Same shape as
               the three the same lane removed earlier that day, so the paragraph above applies
               unchanged: `DB::insert()` with a full SQL string, never builder-raw in this file's
               sense, so no invisible-site figure and no dynamic fragment moves with them. THE LIVE
               CENSUS MOVED FIRST and this premise follows it.
               407 -> 408 in app/ on 2026-12-06 [`P04-P6-05`, the FOURTH refund rail]:
               `XenditRefundDriver::storeOfCapture()`. The reason, and the fact that it is not
               builder-raw, are recorded in the premise note at the head of this file.
               408 -> 409 in app/ on 2026-12-06 [`P04-P6-05`, the FIFTH refund rail]:
               `AuthorizeNetRefundDriver::storeOfCapture()`, the fifth copy of that one-line read.
               Not builder-raw either -- a `where()` on two bound values and a `value()` -- so no
               invisible-site figure and no declared dynamic fragment moves with it. THE LIVE CENSUS
               MOVED FIRST and this premise follows it. */
            /* INTEGRATION 2026-12-06 (lane p-d-money): RE-MEASURED to app=541 on the
               merged tree (HEAD-alone 536, its 496 stale; p-d-money adds its money reads).
               Matches the live census's perDir. */
            /* 432 -> 433 in `app/` on 2026-12-06 [`GAP-964`, lane G]: ONE
               `DB::table('loyalty_point_transactions')` read in
               `LoyaltyProgramme::alreadyReversedForExchange()`. THE CENSUS THAT MOVED IS THE LIVE
               ONE and the reason is known; the sibling's own provenance note carries the reasoning,
               and this figure is here only to prove the two instruments still agree. */
            /* INTEGRATION 2026-12-06 (lane p-g-marketing): RE-MEASURED to app=542 on the
               merged tree. p-d-money left it at 541; lane G's one GAP-964
               `loyalty_point_transactions` read (above) adds the entry point. Both
               branches' provenance is kept; the value is the measurement, not 541+1. */
            // INTEGRATION 2026-12-06 (lane p-b-inv003): 542 -> 543, agreeing with RawTenancy's
            // re-measured entry-point total. INV-003's StocktakeController::variantLines() is a
            // PLAIN builder read (no whereRaw/selectRaw/DB::raw), so no blind-spot or raw bucket moves.
            // 543 -> 545 [2026-12-06, `P03-MP-01` §8 bullet 8, lane I integration]: the two
            // `DB::table('settings')` reads in `StorefrontDirectoryListing` (attributed on
            // `RawQueryTenancyInventoryTest`'s per-directory assertion). Neither is builder-raw --
            // `where`/`get` with bound params and literal column lists, no `DB::raw`/`selectRaw`/
            // `whereRaw` -- so the invisible-site figures below do not move. RE-MEASURED, not summed.
            // 545 -> 550 [2026-12-06, lane p-f-storefront integration]: FIVE `DB::table()` reads,
            // all tenant-scoped (CUST-003's storefront product grid / brand+tag resolution through
            // `StorefrontProductQuery` and `HomeController`'s server-rendered grid). They land in
            // the per-table map below as `products` 23 -> 26 and `product_variants` 10 -> 12, and
            // BOTH UNSCOPED HALVES STAY PUT (products 3, product_variants 4) -- the assertion that
            // matters. Agrees with RawTenancy's re-measured entry-point total (the premise above).
            // RE-MEASURED on the merged tree, not summed.
            // 550 -> 563 [2026-12-07, lane p-h-saas integration]: THIRTEEN `DB::table()` reads from
            // the SaaS/operator surfaces (subscription, invoices, plan orders, operator queues).
            // Agrees with RawTenancy's re-measured entry-point total (the premise). The "can widen"
            // safety assertion holds, and the per-table unscoped halves are checked below. RE-MEASURED.
            // 563 -> 562 [2026-12-07, integrator consolidated Feature run; CORRECTION, not code]: this
            // premise independently MEASURES 562 (its own token_get_all strip), and so does the live
            // census (a line-prefix strip) -- two different enumerators, same answer. 563 was set by
            // static re-measurement before any full Feature run on this branch and was one high on the
            // SCOPED `settings` half; the live census carries the attribution. The unscoped half is
            // unchanged, so the "can widen" safety assertion is unaffected.
            // 562 -> 563 [2026-12-12, `P04-P6-05`, the SIXTH refund rail]: ONE `DB::table()` read in
            // MidtransRefundDriver::storeOfCapture(), the sixth rail's store resolution. It names
            // `order_gateway_references` by the `GatewayReference::TABLE` constant (not a quoted
            // literal), so it is a visible entry point but moves no per-table unscoped half.
            // 563 -> 569 [2026-12-12, `PRICE-002` / `GAP-186`, CONSOLIDATION]: SIX new `DB::table()`
            // entry points for the first-party price list -- `PriceListReader` (2: `price_lists`,
            // `customer_segment_members`) and `PriceListDirectory` (4: the merchant CRUD over
            // `price_lists`), all bound-parameter reads/writes with NO builder-raw fragment, so only
            // this `visible` total moves (the blind-spot `builder` figure below does not). The live
            // `RawQueryTenancyInventoryTest` carries the per-table attribution (`price_lists` =>
            // [5, 0], `customer_segment_members` => [1, 0]). RE-MEASURED on the consolidated L12 tree,
            // not summed: 562 base + 1 midtrans + 6 price-list = 569.
            // 569 -> 570 [2026-12-13, `P04-P6-05`, the SEVENTH refund rail]: ONE `DB::table()`
            // statement in `IyzipayRefundDriver::storeOfCapture()` -- the seventh instance of the
            // one shape the six rails hold, resolving WHICH store's iyzico credentials (api key,
            // secret key and mode) a refund of that capture is drawn from. Bound parameters, no
            // builder-raw fragment, so only this `visible` total moves and the blind-spot `builder`
            // figure below does not. The live `RawQueryTenancyInventoryTest` carries the
            // attribution and the reason the per-table map does not move (`GatewayReference::TABLE`
            // is a constant, which `LITERAL_TABLE_PATTERN` does not capture).
            // 569 -> 572 [2026-12-13, `SUPPORT-004`'s fourth clause / `GAP-197`, lane j-support]:
            // THREE new `DB::table()` entry points in `SupportAccessConsole`, the scoped support read
            // console. The attribution and the tenant reasoning live against
            // `RawQueryTenancyInventoryTest`'s own per-directory assertion rather than being restated
            // here -- this file's premise exists to AGREE with that census, and a second copy of the
            // reasoning is a second thing to go stale.
            // RELEVANT TO THIS FILE'S OWN SUBJECT: not one of the three is builder-raw. They are
            // `where`/`whereNull`/`orderByDesc`/`select`/`get` with bound parameters, and the file
            // holds no `DB::raw`, `selectRaw`, `whereRaw`, `havingRaw` or `orderByRaw` anywhere -- the
            // row ceiling is a `limit()` and the ordering a column name -- so the blind-spot `builder`
            // figure below does not move and no new dynamic fragment needs declaring.
            // 570 AND 572 -> 573 [2026-12-13, INTEGRATION, lane L]: BOTH halves above are real and
            // INDEPENDENT -- lane f-payments' one iyzico credential read and lane j-support's three
            // console reads each counted from the same 569 base, so each figure is right about its
            // own branch and wrong about this tree. 573 is MEASURED on the merged tree by this
            // file's own premise case, not 569 + 1 + 3: a sum of two branch deltas has been refused
            // here before. Neither addition is builder-raw, so the blind-spot `builder` figure
            // below still does not move.
            /* 573 -> 574 in app/ on 2026-12-13 [`MKT-005`/`ORD-008`, lane m-parity]: ONE literal-table statement, `App\Support\Api\AdminApiStore::forPrincipal()`'s `DB::table('stores')` -- the OWNERSHIP query the three new `api/admin` doors resolve their store through, which is what makes a caller-sent `store_id` able only to SELECT among the principal's own stores. MEASURED, NOT INCREMENTED, and the measurement mattered: lane m-parity's files hold SIX raw sites, but `App\Support\Orders\{PickList,PackingSlip}`'s four predate it -- the lane added the API door that REUSES the web pick-list, not the builder -- so `git diff df063b1d0..HEAD -- app/` (that commit set 573) names exactly two additions, both in `AdminApiStore`, and only this one is a literal table. The other is the `whereRaw('1 = 0')` counted in the builder-raw figure. */
            /* 574 -> 575 in app/ on 2026-12-14 [`P04-P2-03` / `P4-F120`, lane h-analytics]: ONE
               literal-table statement, `App\Support\Reports\AppliedCouponDiscountPerOrder::load()`'s
               `DB::table('order_coupon_details')` -- the report screens' per-order read of the
               authoritative applied coupon discount, after the owner ruled the server-calculated
               monetary discount authoritative across reports. The attribution, and why this table
               has no `store_id` column for the statement to name, are recorded against
               `RawQueryTenancyInventoryTest`'s own per-directory assertion rather than restated
               here -- this file's premise exists to AGREE with that census, and a second copy of
               the reasoning is a second thing to go stale.
               RELEVANT TO THIS FILE'S OWN SUBJECT: it is NOT builder-raw. It is
               `whereIn`/`get` with bound parameters over two named columns, and the class holds no
               `DB::raw`, `selectRaw`, `whereRaw`, `havingRaw` or `orderByRaw` anywhere --
               deliberately, and that is the one decision worth reading here: the SQL
               `COALESCE(applied_discount_amount, coupon_discount_amount)` the equivalent metric
               sums is taken in PHP instead, because a second raw copy of that expression would
               move the `projection` figure below AND be refused by `Metric::AMOUNT_EXPRESSIONS`'
               closed allowlist, which exists to stop exactly that copy. So the blind-spot
               `builder` figure does not move and no new dynamic fragment needs declaring. */
            /* 575 -> 576 in app/ on 2026-12-15 [`INV-001` / `INV-002`]: the one
               `DB::table('product_variants')` statement in
               `Api\WarehouseApiController::variantBreakdowns()`. The attribution and the
               scoped/unscoped reading are recorded against `RawQueryTenancyInventoryTest`'s own
               per-directory assertion rather than restated here -- this file's premise exists to
               AGREE with that census, and a second copy of the reasoning is a second thing to go
               stale.
               RELEVANT TO THIS FILE'S OWN SUBJECT: it is not builder-raw. It is
               `where`/`orderBy`/`get` with bound parameters, and the whole controller contains no
               `DB::raw`, `selectRaw`, `whereRaw`, `havingRaw` or `orderByRaw` -- so the
               invisible-site count below does not move and no new dynamic fragment needs
               declaring. */
            /* 576 -> 577 in app/ [2026-12-15, `INV-003`]: the ONE
               `DB::table('product_variants')` statement in
               `App\Http\Controllers\Api\StocktakeApiController::variantLines()`. Its sibling
               census carries the full disposition; the one-line version is that it is keyed on
               `product_id` alone BY DESIGN and confined by a parent product this store was
               already proved to own. MEASURED, not summed. */
            /* 577 -> 588 in app/ on 2026-12-15 [`PRICE-002`'s MARKETS axis]: eleven statements --
               `MarketDirectory` ten (nine on `store_markets`, one returning a withdrawn market's
               price rows to `market_id = NULL`) and `StoreMarketController::index()` one. All name
               `store_id`. Itemised against the tables they touch in the sibling census, which is
               where a disposition belongs; this file carries the figure only so a disagreement
               between the two instruments is loud. */
            /* 588 -> 589 on 2026-12-15 [`PRICE-002` review fix]: `MarketDirectory::belongsTo()`. */
            /* 589 -> 590 in app/ on 2026-12-16 [`P1-SEC-76`]: ONE `DB::table($table)` statement in
               `ModuleAdministrativeRouteGuard::tenantOwnsRow()`. The attribution is recorded against
               `RawQueryTenancyInventoryTest`'s own per-directory assertion rather than restated here --
               this file's premise exists to AGREE with that census, and a second copy of the reasoning is
               a second thing to go stale.
               RELEVANT TO THIS FILE'S OWN SUBJECT: it is not builder-raw. It is `where`/`first` with a bound
               parameter and a constant column list, and it adds no `DB::raw`, `selectRaw`, `whereRaw`,
               `havingRaw` or `orderByRaw`, so the invisible-site count below does not move and no new dynamic
               fragment needs declaring -- the TABLE is a variable, but a table name is not a fragment of SQL
               text this census reads, and it comes from the rule rather than from request input. */
            /*           590 -> 591 in app/ on 2026-12-17 [`GAP-322`]: the SAME one statement the sibling
           census records in full -- `ComparesRowOwnership::readRowColumn()`, a one-column read by
           primary key for `AuctionOrderStatusTransitionGuard`. The reasoning is NOT repeated here:
           this file's whole purpose is to agree with `RawQueryTenancyInventoryTest` about the
           population, and a second copy of the disposition is the duplicated-figure hazard arriving
           inside the pair that exists to cross-check a figure. The note is at that file's
           `test_the_raw_entry_point_totals_are_the_measured_one_hundred_and_sixty_eight`. */
            /* 591 -> 592 on 2026-12-17 [GAP-1143]: the payout guard's `transaction_orders` read.
               This premise mirrors RawQueryTenancyInventoryTest's app total by construction, so it
               moves with it; a disagreement between the two means the instruments have drifted. */
            ['app' => 620, 'packages' => 45], // 619 -> 620 [2026-12-22, P1-SEC-103]: `InstallerDoorGuard`. PRIOR: 602 -> 619 [2026-12-22, R07/R08]: mirrors RawQueryTenancyInventoryTest's total, where the new sites are named. PRIOR: 601 -> 602 [2026-12-21, PHASE 07 AB-04 v6]: mirrors RawQueryTenancyInventoryTest's reconciled total; the one new DB::table('app_studio_export_events') read (AppStudioBuildService::exportEventsForStore, the AB-04 job-progress door) was FOUND and verified parent-export-confined there. PRIOR: 598 -> 601 [2026-12-21, PHASE 07 APP BUILDER]: mirrors RawQueryTenancyInventoryTest's reconciled DB:: entry-point total; the three new DB::table('app_studio_*') sites were FOUND and verified parent-confined or store-named there. PRIOR: 592 -> 598 [2026-12-19, P05-19]: the six new sites were FOUND (not matched blindly) and verified store-safe there
            ['app' => $census['app']['visible'], 'packages' => $census['packages']['visible']],
            'This file counts `DB::` entry points with the same pattern and the same enumeration as '
            . 'RawQueryTenancyInventoryTest::test_the_raw_entry_point_totals_are_the_measured_one_hundred_and_sixty_eight. '
            . 'A disagreement means one of the two moved, and the blind-spot figures below are '
            . 'measured against nothing until it is resolved. Do NOT adjust this to match: find out '
            . 'which census changed. THIS MESSAGE USED TO QUOTE THE SIBLING\'S FIGURE and it had '
            . 'gone stale by three -- it said 326 against a live 329 -- in a file whose very next '
            . 'docblock says no count is restated in it because the three that were had all gone '
            . 'stale. A failure message is prose, so nothing checked it.'
        );
    }

    /**
     * THE BLIND SPOT, RATCHETED. The assertion below carries the live figure and its history; no
     * count is restated in this sentence, because the three that were restated in this file had
     * all gone stale (CLAUDE.md: a duplicated figure is only safe if something checks it).
     */
    public function test_the_builder_raw_blind_spot_is_exactly_this_many_sites(): void
    {
        $census = $this->census();

        $actual = [
            'app builder-raw' => $census['app']['builder'],
            'app DB::raw' => $census['app']['dbRaw'],
            'packages builder-raw' => $census['packages']['builder'],
            'packages DB::raw' => $census['packages']['dbRaw'],
            'app builder-raw, arrow-spelled only' => $census['app']['arrowSpelled'],
            'packages builder-raw, arrow-spelled only' => $census['packages']['arrowSpelled'],
        ];

        $this->assertSame(
            [
                /* 87 -> 88 on 2026-12-06 [lane I, `IAM-003`]: ONE builder-raw line,
                   `App\Support\Iam\ApprovalEligibility::approvers()`'s
                   `whereRaw('LOWER(type) LIKE ?', ['super admin%'])`, classified as a
                   `conjunctive filter` below. It is a PRE-FILTER and not the decision: the
                   authority is `UserPolicy::isOperator()` applied in PHP to each row, and the SQL
                   exists only to keep the candidate set small on a platform with many merchants.
                   RAW RATHER THAN `where('type', 'like', ...)` DELIBERATELY: that predicate
                   lowercases and right-trims SPACES ONLY, so `'Super Admin '` IS an operator, and
                   a non-raw LIKE would inherit the column's COLLATION — case-insensitive on this
                   project's MySQL and on SQLite, but case-SENSITIVE under a `_bin`/`_cs` column,
                   where the pre-filter would silently become NARROWER than the predicate and drop
                   an account the capability door admits. `LOWER()` makes the comparison the
                   engine-independent one. The bind is a parameter, so nothing is concatenated and
                   the site is STATIC by this file's whitelist. */
                /* 69 -> 71 on 2026-11-26 [the integration reconciliation]. TWO builder-raw lines,
                   from two branches, and each is classified below rather than counted here:

                     `app/Http/Controllers/ModuleReviewController.php` [MARKET-004] -- one
                     `orderByRaw` that sorts pending reviews first. A PROJECTION, so it cannot add a
                     row to any result, and DYNAMIC by this file's whitelist because a class
                     constant is concatenated into it; declared in DYNAMIC_RAW_FRAGMENTS with that
                     mechanism.

                     `app/Support/Segments/SegmentDefinition.php` [MKT-005] -- that file's count
                     goes 4 -> 5 with `SegmentDefinition::applyLoyaltyPoints()`'s
                     `whereRaw('1 = 0')`, taken when the loyalty column does not exist at all. A
                     static REFUSAL, which is a tenancy control rather than a bypass of one:
                     `1 = 0` can only narrow, and the alternative the method's own docblock rejects
                     -- skipping the rule -- would have widened a merchant's segment to every
                     customer the other rules allow. */
                /* 71 -> 72 on 2026-11-30 [`J30` / `P06-SUPPORT`]: ONE builder-raw line,
                   `app/Support/SupportAccess/SupportAccessConsent.php` --

                       if ($storeIds === []) {
                           return SupportAccessGrant::query()->whereRaw('1 = 0')->get();
                       }

                   A static REFUSAL, classified below, and the same site that moves the `refusal`
                   bucket by one: a principal who resolves NO store gets an empty grant set rather
                   than every grant on the platform. `1 = 0` can only narrow, and the alternative
                   -- omitting the predicate -- is the cross-tenant read this idiom exists to
                   prevent. It is also the direction this project has had to correct before:
                   `OperatorStoreSelection` records that a null sentinel "would not match nothing;
                   it would match the orphaned rows, which is a different leak rather than a
                   refusal", which is why a literal `1 = 0` is used here instead.

                   The two `audit_logs` reads of the same J30 slice are NOT here: they are `DB::`
                   facade entry points with bound parameters, so the live census sees them and
                   this file does not. */
                /* 72 -> 73 WAS PROPOSED ON 2026-12-01 AND IS WITHDRAWN AT INTEGRATION, WHICH IS
                   WHY THE FIGURE READS 72 AND NOT 73.

                   The support lane declared one new builder-raw line in
                   `app/Support/SupportAccess/SupportAccessOperatorDesk.php` -- a static
                   `whereRaw('1 = 0')` refusal, correctly classified and correctly reasoned, and
                   correct FOR ITS OWN BRANCH. That file is not on the integration branch: two
                   lanes independently built the operator support-access desk from the same two
                   requirement rows, and the implementation that survives is the one that was
                   merged first and then passed an independent authorization review. The
                   duplicate was dropped, so the site it declared does not exist here and the
                   figure moves back.

                   Recorded rather than quietly reverted, because a declaration that disappears
                   with no explanation is indistinguishable from a census losing a site -- and the
                   lane's classification was sound. `SupportAccessConsent`'s line, named just
                   above, is the surviving half of the same idiom.

                   The same withdrawal applies to the `blind` total and the `refusal` bucket
                   below. */
                /* 72 -> 77 on 2026-12-04 [`DATA-007`, lane G-IAM]. FIVE lines, and NOT five new
                   raw statements -- NOT ONE WAS ADDED, AND THE REASON IS A BLIND SPOT IN THIS
                   TEST'S OWN INSTRUMENT, so it is recorded rather than just counted.

                   `DATA-007` narrowed every order aggregation to exclude a reissued or imported
                   order. Five of those sites were STATIC builder-raw calls and are now arrow calls:

                       before:  $orders = Order::selectRaw('orders.*,DATE(order_date) ...');
                       after:   $orders = Order::newSales()->selectRaw('orders.*,DATE(...) ...');

                   ALL FIVE ARE IN `HomeController::best_selling_brand_chart()`, at :2041, :2103,
                   :2241, :2316 and :2337. This note first said three were in `ReportController`'s
                   two chart handlers and that was FALSE: measured on this tree, that file's only
                   arrow-form builder-raw line is a pre-existing `selectRaw('delivered_status,
                   COUNT(*) as aggregate')` which DATA-007 never touched -- consistent with
                   CLAUDE.md §1's record that its MySQL-only constructs were removed on 2026-12-01.
                   The totals were unaffected either way, which is exactly why the wrong
                   attribution survived a green run: a figure can be right while the sentence
                   explaining it sends the next reader to the wrong file.

                   Measured both ways on the commit's own diff: FIVE raw lines removed, FIVE added,
                   so the raw-SQL population is unchanged and every fragment is byte-identical.

                   WHY THE FIGURE MOVES ANYWAY: `BUILDER_RAW_PATTERN` requires `->`, so a static
                   `Model::selectRaw(` is matched by NEITHER this pattern nor
                   `RAW_ENTRY_POINT_PATTERN`. Those five sites were invisible to `census()` while
                   already being raw SQL; prefixing a scope made them visible. `rawCallSites()` --
                   the instrument the classification assertion below uses -- is a TOKEN WALK on the
                   method name and so counted them both before and after, which is why `projection`
                   stays at 78 and only this figure moves. THE TWO INSTRUMENTS IN THIS FILE DISAGREE
                   BY EXACTLY THAT POPULATION.

                   MEASURED, so the disagreement is a number rather than a worry: `/::\s*(selectRaw
                   |whereRaw|orWhereRaw|havingRaw|orHavingRaw|orderByRaw|groupByRaw|fromRaw|joinRaw|
                   whereIntegerInRaw)\s*\(/` over comment-stripped sources finds **62** static
                   builder-raw sites -- **59** in `app/` and **3** in `packages/` -- on 2026-12-04.
                   They include `Category::selectRaw("categories.*, (SELECT COUNT(*) FROM products
                   WHERE products.category_id = categories.id) as product_count")` in
                   `ApiController`, a correlated subquery this census's headline figure does not
                   count. So the blind spot this test measures is LARGER than the number it asserts,
                   by a population it cannot see.

                   WIDENING THE PATTERN IS DELIBERATELY NOT DONE HERE. It would move this figure and
                   the `blind` total below by that whole population at once, which is an integration
                   decision affecting every lane's branch, not a side effect of a `DATA-007` slice.
                   It is reported with its measurement so the decision is cheap. The safe-set lesson
                   CLAUDE.md records applies to this pattern exactly: a list of dangerous spellings
                   is always short by the one nobody thought of, and here that spelling was `::`.

                   77 -> 79 [2026-12-05, the `f-mkt` integration merge, `MKT-002` / `GAP-962`]: TWO
                   builder-raw lines, both in `App\Support\Referrals\ReferralPrecisionSchema`, and
                   both classified below rather than counted here -- one `selectRaw` taking
                   `MAX(ABS(column))` and one `whereRaw` comparing that column to a literal bound.
                   THE FILE HOLDS A THIRD `whereRaw` AND IT IS CORRECTLY UNCOUNTED: it sits inside a
                   docblock recording the form this code used to take, so the comment-stripped
                   census does not see it. That is the hazard CLAUDE.md names -- a census that reads
                   comments can be satisfied by prose about the thing it measures -- arriving as a
                   clean negative for once, and it is the reason the delta is 2 and not 3. A reader
                   who greps the file raw will find three and should trust this figure. */
                /* 72 -> 73 on 2026-12-05 [lane C-INV]: ONE, and measured rather than inferred
                   from the +12 next door -- stashing this lane's newest statement leaves this
                   figure at 73, so the one that lands here came with an earlier slice of the same
                   lane and the `ORD-003` batch reader adds nothing to this bucket. A bucket that
                   moves by less than the total is the normal case, not a miscount. */
                /* 73 AND 79 WERE EACH ONE LANE'S READING; 80 IS THE MERGED TREE'S
                   [2026-12-05, the `c-inv` merge]. Lane C-INV read 73 because this branch's f-mkt
                   and channel work had added sites its tree never held, and ours read 79 for the
                   mirror reason -- so here the two readings BRACKET the truth instead of summing
                   to it, which is the clearest case this file has for measuring rather than
                   reconciling. The one new site is lane C-INV's, classified as a projection. */
                /* 77 -> 83 on 2026-12-05 [`PRD-003`/`PRD-006`]: SIX builder-raw sites, all in
                   `app/Services/ProductCollectionResolver.php`, and every one of them classified
                   in the disposition map below:
                     - THREE `whereRaw('1 = 0')` DEFAULT DENIALS — `forStore()` and `find()` when
                       no store resolves, and `whereLike()` when the field is not in
                       `CollectionRule::fields()`. These are tenancy CONTROLS, not bypasses: the
                       table is `product_collections` and `products`, neither of which the global
                       scope filters (`Product` is registered with `StoreScope` and absent from
                       `config/tenancy.php`'s `scoped_models`), so a missing store id must answer
                       NOTHING rather than everything.
                     - TWO `LIKE ? ESCAPE '!'` fragments, which NARROW and are declared with their
                       mechanism in DYNAMIC_RAW_FRAGMENTS. Raw because Laravel's builder cannot
                       attach an `ESCAPE` clause, and without one SQLite has no escape character
                       at all, so a `%` in a merchant's rule value would be a wildcard.
                     - ONE `selectRaw('1')` inside a `whereExists`, a PROJECTION, which cannot add
                       a row to any result whatever it says. */
                /* 80 -> 86 [2026-12-05, the `n-catalog` merge]: the six
                   `ProductCollectionResolver` sites itemised in the note above. */
                /* 86 -> 87 [2026-12-05, lane P-MKT2 / `MKT-001` (d)]: the one
                   `selectRaw()` of `CouponRedemptionsByCoupon::forStore()`, a PROJECTION
                   (`coupon_id`, `COUNT(DISTINCT orders.id)`). It cannot add a row to any result:
                   the tenant predicate is a bound `where('orders.store_id', $storeId)` on the
                   builder beside it, and the raw string names no value at all. */
                /* 87 -> 93 [2026-12-06, `P04-P2-02`]: SIX sites, measured per file by re-running
                   this file's own `BUILDER_RAW_PATTERN` over each file at its pre-merge revision
                   and again after. FIVE in the operator report command -- `havingRaw('COUNT(*) >
                   1')` and `orderByRaw('COUNT(*) DESC')` twice each for the two duplicate
                   groupings, and `havingRaw('COUNT(*) > ?', [$capLimit])` for the per-user overrun
                   grouping -- and ONE in `CouponRedemptionGuard::userUses()`,
                   `whereRaw('LOWER(TRIM(order_billing_details.email)) = ?', [$normalised])`.
                   EVERY ONE IS A CONSTANT STRING; the only value any of them carries is a bound
                   parameter, so none is a dynamic fragment and the safe set below does not move.
                   `can widen` is unchanged at 2, which is the half of this file whose movement
                   would be a finding. */
                /* 93 -> 94 [2026-12-06, `INV-002`'s binding ruling]: ONE site, the binding gate's
                   `whereRaw()`. The branch's own note is the reason it adds no store-less statement
                   to the service-layer census: the predicate goes on a query the CALLER already
                   owns rather than on a new `DB::table()` of its own. */
                /* 87 -> 88 [2026-12-06, `INV-002`, the binding ruling]: ONE new builder-raw
                   site, `StockHolds::applyBindingTo()`'s `whereRaw(self::BINDING_SQL[$column], ...)`
                   -- the correlated subquery that makes a reservation refuse a sale, placed INSIDE
                   the conditional `UPDATE` the sale gate already ran. It is classified below as a
                   `conjunctive filter`, which is the whole safety argument: it is ANDed onto a query
                   already keyed on one product id and already requiring `product_stock >= ?`, so
                   whatever it says it can only make the write match FEWER rows. It is also the one
                   site in this census whose argument is not a string literal, so it carries a
                   `DYNAMIC_RAW_FRAGMENTS` declaration -- a two-entry class constant behind a
                   default-denial safe-set check, with every run-time value bound. */
                /* 87 -> 88 [2026-12-06, `INV-002`, the admin API read door]: the one
                   `whereRaw('1 = 0')` of `Api\StockHoldApiController::store()`, taken when
                   `UserPolicy::merchantTenantRoot()` answers null -- a principal rooted at the
                   platform rather than at a type-`admin` merchant. A static REFUSAL and therefore a
                   tenancy control rather than a bypass of one: `1 = 0` can only narrow, and the
                   alternative is an unfiltered `stores` query, which is exactly what the mutation
                   roster proved reads any tenant's figures (`mutate-inv002-stock-hold-api.py`,
                   "the fail-closed limb"). It is `whereRaw` rather than an early return so the
                   closure has one exit and every limb below it keeps handling an empty result. */
                /* 23 -> 24 [2026-12-06, `INV-002`]: `StockHolds::heldAcross()`'s
                   `DB::raw('SUM(quantity) as units')`, the one aggregate the reservation ledger
                   needs -- the held units per line, read in a single statement rather than one
                   query per line. The string is a CONSTANT with nothing interpolated, and the
                   `store_id` predicate is a bound `where` on `activeFor($store)`, the builder it
                   is chained onto. `app builder-raw` is UNCHANGED at 87 because `DB::raw()` inside
                   `->select()` is not one of the builder's own raw methods, which is the
                   distinction these two figures exist to keep apart. */
                /* 24 -> 28 [2026-12-06, `P04-P2-02`]: four `DB::raw()` aggregates in the operator
                   report command's select lists -- `COUNT(*) AS row_count` three times and
                   `SUM(user_coupons.amount) AS amount_total` once. Constants with nothing
                   interpolated. They are counted here and NOT in `app builder-raw`, because
                   `DB::raw()` inside `->get()`/`->select()` is not one of the builder's own raw
                   methods -- the distinction these two figures exist to keep apart. */
                /* 28 -> 29 [2026-12-06, `INV-002`'s binding ruling]: one `DB::raw()` aggregate.
                   Counted here and not in `app builder-raw` for the standing reason -- `DB::raw()`
                   inside a select list is not one of the builder's own raw methods. */
                /* 24 -> 25 [2026-12-06, `INV-002`, the binding ruling]: a SECOND
                   `DB::raw('SUM(quantity) as units')`, in `bindingHeldAcross()`. It is deliberately
                   a second copy of `heldAcross()`'s aggregate and not a shared one, because the two
                   answer DIFFERENT QUESTIONS: `heldAcross()` is *what is promised*, which the
                   merchant's «المحجوزة» column and `InventoryQuantities` compose, and this one is
                   *what will refuse a sale*, which is a subset filtered by the store's binding
                   policy. Collapsing them would make a store on `off` either promise nothing or
                   refuse everything. Same properties: constant string, nothing interpolated, and
                   the `store_id` predicate is a bound `where` on `activeFor($store)`. A PROJECTION,
                   so it cannot add a row. */
                /* 87 -> 89 on 2026-12-06 [`P01-LEDGER-SEC-32` (c)/(d)]: TWO of the sixteen new
                   `settings` statements use a raw fragment -- `HostClaimRelease::release()`'s
                   `whereRaw("REPLACE(LOWER(TRIM(value)), 'www.', '') = ?")` host lookup, which
                   is `HostClaims::heldByAnotherStore()`'s own comparison copied so the release
                   path and the claim rule agree on every spelling of a host, and
                   `HostClaims::claimWouldBeLive()`'s `whereRaw('LOWER(TRIM(name)) = ?')`, which
                   is the same file's existing name comparison. BOTH are parameter-bound, with
                   the only interpolation-free constants in the SQL; neither concatenates. */
                /* 87 -> 88 [2026-12-06, lane L / `P05-04`]: ONE site, and it is the one
                   `selectRaw()` of `App\Support\Customers\CustomerOrderValue::forOrders()` --
                   `currency_code`, `COUNT(*)`, `COALESCE(SUM(final_price), 0)` grouped by
                   `currency_code`. A PROJECTION: the string names no value at all and cannot add
                   a row to any result. The tenant containment is on the builder it is handed,
                   which is `Customer::ownStoreOrders()` -- a predicate built from the CUSTOMER's
                   own `store_id`, never from request input, and refusing with
                   `whereRaw('1 = 0')` for a customer with no store.
                   NET +1 AND NOT +1 GROSS: the same slice DELETED four inline order aggregations
                   from `Api\DashboardController`, but those were Eloquent `->count()`/`->sum()`
                   calls with no raw SQL in them, so they were never in this census. This figure
                   and `AnalyticsEloquentTenancyCensusTest`'s therefore move in OPPOSITE directions
                   for one change, which is correct and worth saying: one census counts raw SQL,
                   the other counts Eloquent reads of unscoped models. */

                /* 23 -> 24 ON 2026-12-06 [`P04-COD-01`]: ONE site, in
                   `CodReconciliationReport::forStore()` --
                   `->whereIn(DB::raw(self::PAYMENT_TYPE_SQL), PaymentVerificationService::COD_PAYMENT_TYPES)`.
                   The whole argument is a `private const` holding `LOWER(TRIM(payment_type))`:
                   no concatenation, no interpolation, and no caller input can reach the SQL
                   text. Raw because the builder cannot normalise a column inside `whereIn`, and
                   the normalisation is the point -- `payment_type` is stored with inconsistent
                   case and padding, so a plain `whereIn` silently omits COD orders from a cash
                   reconciliation, which is a WRONG FIGURE on a money screen rather than a style
                   question. It is a conjunctive filter under the `store_id` predicate of the
                   same statement, so it can only narrow. Declared in DYNAMIC_RAW_FRAGMENTS,
                   because a class constant is not a compile-time literal to this file's
                   whitelist -- conservative in the right direction. */
                /* INTEGRATION 2026-12-06 (lane p-d-money): RE-MEASURED app builder-raw=99,
                   app DB::raw=30. HEAD-alone was 99/29 (its 98 stale); p-d-money adds one
                   `DB::raw` projection (CodReconciliationReport), removes no builder-raw. */
                /* 87 -> 88 [2026-12-06, lane G / `GAP-966`]: the one `havingRaw()` of
                   `SegmentDefinition::applyLoyaltyPoints()`, which is how the VIP tier reads the
                   FIRST-PARTY loyalty balance -- a balance that is stored nowhere and is the sum of
                   its own log, so the threshold is an aggregate comparison and `having()` names a
                   column. It is a CONJUNCTIVE FILTER inside a `whereIn` subquery and cannot widen
                   any result: the string is the constant `SUM(points_delta) >= ?`, the threshold is
                   bound (and coerced by `nonNegativeInt` before it gets there), and the subquery's
                   own tenant and source predicates are bound `where()` calls beside it. */
                /* INTEGRATION 2026-12-06 (lane p-g-marketing): RE-MEASURED app builder-raw=100,
                   app DB::raw=30. p-d-money was 99/30; lane G's GAP-966
                   `SegmentDefinition::applyLoyaltyPoints()` `havingRaw()` adds one builder-raw,
                   and no DB::raw. */
                /* INTEGRATION 2026-12-06 (lane p-f-storefront): RE-MEASURED app builder-raw=104,
                   app DB::raw=30. +4 builder-raw, all from CUST-003's storefront product grid /
                   `StorefrontProductQuery` fragments, and NOT ONE can widen a row set: the
                   classification map below moves `projection` +3 (ordering / computed-column
                   `selectRaw`, which cannot add a row) and `conjunctive filter` +1 (ANDed under a
                   bound `store_id` predicate, which can only narrow). `can widen` stays 2 and
                   `app DB::raw` does not move. RE-MEASURED on the merged tree, not summed. */
                /* 104 -> 106 [2026-12-12, lane wave4-loyalty / `MKT-005`]: TWO builder-raw sites,
                   both in `app/Support/Segments/SegmentDefinition.php`'s new `applySpend()` -- the
                   spend-based VIP tier rule. One `whereRaw('1 = 0')` REFUSAL (the rule narrows to
                   nothing when its currency capability is absent or its stored pair malformed) and
                   one `selectRaw('COALESCE(SUM(orders.final_price), 0)')` PROJECTION inside a
                   correlated spend subquery. Both are CONSTANT strings -- `$amount` and `$currency`
                   are bound `where()` parameters, nothing is interpolated -- so neither is dynamic
                   and NEITHER CAN WIDEN. `app DB::raw` does not move (no `DB::raw()` added). */
                /* 106 -> 107 on 2026-12-13 [`MKT-005`/`ORD-008`, lane m-parity]: ONE builder-raw
                   line, `App\Support\Api\AdminApiStore::forPrincipal()`'s `whereRaw('1 = 0')`,
                   classified as a `refusal` below. It is the FAIL-CLOSED limb: when the principal
                   has no merchant tenant root the ownership query must match nothing, and
                   `where('created_by', null)` would not do it -- Laravel converts a null binding to
                   `whereNull`, which would match every store whose `created_by` is null. So the raw
                   expression is narrower than the idiomatic spelling, which is the opposite of the
                   direction this census exists to catch. It takes no binding and reads no column. */
                /* 107 -> 161 on 2026-12-16 [`GAP-844`]: NO RAW STATEMENT WAS ADDED. The census's
                   builder bucket is now answered by the TOKENISER instead of by a pattern that
                   required the `->` of an instance call, so the 54 STATIC-spelled raw sites in
                   `app/` that `Model::whereRaw(` and `Model::selectRaw(` had always been are
                   inside the figure for the first time. They are named individually by
                   `test_the_two_halves_of_this_file_see_the_same_raw_sql_lines`, which is the
                   instrument that made the gap visible; 52 of the 54 are the one
                   `PlanCoupon::whereRaw('BINARY \`code\` = ?')` plan-coupon lookup repeated across
                   the payment controllers, and the other two are `Order::whereRaw('1 = 0')` in
                   `app/Models/Customer.php`. **THE CLASSIFICATION BELOW DID NOT MOVE AND THAT IS
                   NOT AN OVERSIGHT**: `rawCallSites()` walks tokens and has always been
                   spelling-agnostic, so all 54 were already classified -- the blindness was in the
                   COUNT, in the same file as the classification that could see them. `app DB::raw`
                   is unmoved at 30, measured: no line holds both spellings. */
                'app builder-raw' => 136, // 141 -> 136 [2026-12-22, R08]: the coupon lookups of PayPal, Paynow (start and return) and CinetPay (start and return). PRIOR:  145 -> 141 [2026-12-22, R08]: four more of the same, in the gateway returns that now look a coupon up through the trait. PRIOR: 163 -> 145 [2026-12-22, R08]: the plan-coupon lookups of the free-plan doors and of the bank transfer, one `whereRaw('BINARY `code` = ?')` each, now go through `GuardsPlanActivation::findPlanCouponExact()`, which runs on SQLite too. PRIOR: 162 -> 163 [2026-12-21, PHASE 07 APP BUILDER]: `AppStudioProjectService::operatorOverview()` adds one builder-raw `selectRaw('state, count(*) as c')`, classified a projection below. PRIOR: 161 -> 162 [2026-12-19, P05-19]: `OrderStatusAnalytics::countsFor()` adds one builder-raw `selectRaw('delivered_status, COUNT(*) as aggregate')`, classified a projection below
                'app DB::raw' => 30,
                'packages builder-raw' => 17,
                'packages DB::raw' => 4,
                /* THE SIZE OF THE BLIND SPOT, kept as a measurement rather than as a sentence. This
                   is what the arrow-only `BUILDER_RAW_PATTERN` reports on the same enumeration, so
                   `builder` minus this is the recovery the inversion made: 54 in `app/`, 0 in
                   `packages/` (whose raw builder calls are all arrow-spelled). If these two ever
                   converge on `builder`, the static spelling has left the codebase -- which is good
                   news and means this pair can go. */
                'app builder-raw, arrow-spelled only' => 109, // 108 -> 109 [2026-12-21, PHASE 07 APP BUILDER]: the same AppStudioProjectService::operatorOverview selectRaw, arrow-spelled. PRIOR: 107 -> 108 [2026-12-19, P05-19]: the same OrderStatusAnalytics selectRaw, arrow-spelled
                'packages builder-raw, arrow-spelled only' => 17,
            ],
            $actual,
            'The count of raw-SQL sites INVISIBLE to RawQueryTenancyInventoryTest has moved. That '
            . 'test counts `DB::` facade entry points only, so raw SQL written as a builder method '
            . 'is outside it by construction. If this went UP, a new raw statement was added where '
            . 'no inventory will ever report it -- classify it and move this figure deliberately. '
            . 'If it went DOWN, say which site was removed or rewritten. Measured: '
            . json_encode($actual)
        );

        /* 113 -> 115 [2026-11-26], 115 -> 116 [2026-11-30, `J30`]: `SupportAccessConsent`'s
           `whereRaw('1 = 0')`, the one line named above.

           AND THE COVERAGE SENTENCE IS NOW DERIVED, NOT WRITTEN. It used to read "298 sites are
           visible, so the inventory reaches about 72%". The premise test above asserted 328 at
           that moment (283 + 45), so the pair was stale by 30 and by two points, and nothing
           checked it -- the figures sit inside an assertion MESSAGE, which only renders on
           failure. That is the third stale restated figure found in this one file, after the class
           docblock's `['app' => 253, ...]` and the blind-spot docblock's own count. Both sides now
           come from the census, so the sentence cannot disagree with the assertion above it. */
        $visible = $census['app']['visible'] + $census['packages']['visible'];
        /*
         * `GAP-844`, 2026-12-16: NOT `array_sum($actual)` ANY MORE, and the reason is a trap this
         * file has already fallen into once. The two `arrow-spelled only` rows above are a SUBSET of
         * the `builder` rows beside them -- they are the same lines counted by the old pattern -- so
         * summing the map would count 124 lines twice and report a blind spot of 336 where there
         * are 213. The four buckets that partition the blind spot are named explicitly instead.
         */
        $blind = $census['app']['builder'] + $census['app']['dbRaw']
            + $census['packages']['builder'] + $census['packages']['dbRaw'];

        /* 117 WAS PROPOSED AND IS WITHDRAWN: see the withdrawal note above. The duplicate
           operator desk is not on the integration branch, so the site it declared does not exist
           and this total returns to 116. */
        /* 116 -> 121 on 2026-12-04 [`DATA-007`, lane G-IAM]: the same five lines, and the same
           account applies -- no raw statement was added. Five STATIC builder-raw calls became arrow
           calls when an order-source scope was prefixed, and `BUILDER_RAW_PATTERN` only matches the
           arrow form. The full reasoning, and the measured 62-site static population this census
           still cannot see, is in the note on the figure above. */
        /* 121 -> 123 on 2026-12-05 [the `f-mkt` integration merge, `MKT-002` / `GAP-962`]: the
           two `ReferralPrecisionSchema` builder-raw lines named on the figure above, and this
           total only follows that map. The DERIVED half of the sentence moved with it and was
           not edited -- 381 visible, still about 76% -- which is exactly why it was derived.
           MEASURED ON THE MERGED TREE: both of this file's figures and both of the inventory's
           came from one run on the merged checkout, because the two lanes in this merge each
           moved these censuses and no sum of their readings is a number any run produced. */
        /* 116 -> 117 [lane C-INV's own reading] and 121 -> 123 [ours]; the merged tree measures
           124. AND THE WAY THIS ONE BROKE IS WORTH THE LINE: a union of the two sides left BOTH
           expected literals in place, so `$blind` slid into the MESSAGE argument and the
           assertion compared 123 with 117 -- two stale constants, neither of them a measurement,
           in a test that still ran and still failed. It failed for the wrong reason, which is the
           shape this project treats as worse than a red: the message printed `124`, the only true
           number on the screen, as prose. */
        /* 124 -> 130 [2026-12-05, the `n-catalog` merge]: the six sites above. DERIVED from the
           map, so it is its sum and must never be reconciled on its own. */
        /* 130 -> 131 [2026-12-05, lane P-MKT2 / `MKT-001` (d)]: the one `CouponRedemptionsByCoupon`
           projection. DERIVED from the map, so it is its sum and must never be reconciled on its own. */
        /* 131 -> 132 [2026-12-06, `INV-002`]: the one `StockHolds::heldAcross()` aggregate.
           DERIVED from the map, so it is its sum and must never be reconciled on its own. */
        /* 132 -> 142 [2026-12-06, `P04-P2-02`]: the six builder-raw sites and the four `DB::raw()`
           aggregates attributed in the map above. DERIVED from that map, so it is its sum and must
           never be reconciled on its own. */
            /* 142 -> 144 [2026-12-06, lane B's second merge]: the one builder-raw site and the one
               `DB::raw()` aggregate above. DERIVED from the map, so it is its sum and must never be
               reconciled on its own. */
        /* 132 -> 134 [2026-12-06, `INV-002`, the binding ruling]: TWO more -- the binding
           predicate and the policy-aware aggregate, each itemised on its own figure above. DERIVED
           from the map, so it is its sum and must never be reconciled on its own; it surfaced only
           on the RE-RUN after the two bucket figures were moved, which is this total's own stated
           hazard arriving once more. */
        /* 131 -> 133 [2026-12-06, `P01-LEDGER-SEC-32` (c)/(d), lane M]: the two bound raw
           fragments named beside the `app builder-raw` figure. DERIVED from the map, so it is its
           sum and must never be reconciled on its own. */
        /* 132 -> 133 [2026-12-06, `INV-002`, the admin API read door]: the one
           `whereRaw('1 = 0')` fail-closed limb. DERIVED from the map, so it is its sum and must
           never be reconciled on its own. */
        /* 131 -> 132 [2026-12-06, lane L / `P05-04`]: the one `CustomerOrderValue` projection.
           DERIVED from the map, so it is its sum and must never be reconciled on its own. */
        /* 131 -> 132 [2026-12-06, lane I / `IAM-003`]: the one `ApprovalEligibility` conjunctive
           filter. DERIVED from the map, so it is its sum and must never be reconciled on its own. */
        /* 131 -> 132 [2026-12-06, `P04-COD-01`]: the one `CodReconciliationReport` `DB::raw`
           projection. DERIVED from the map, so it is its sum and must never be reconciled on its
           own. */
        /* DERIVED, RE-MEASURED on each merge; the current value and its arithmetic are in
           the lane p-g-marketing note just below. (p-d-money read 150 = 99+30+17+4.) */
        $this->assertSame(
        /* 131 -> 132 [2026-12-06, lane G / `GAP-966`]: the one `SegmentDefinition::applyLoyaltyPoints()`
           `havingRaw()`, itemised at the per-directory figure above. */
            /* INTEGRATION 2026-12-06 (lane p-g-marketing): DERIVED, RE-MEASURED 151 =
               100 app builder-raw + 30 app DB::raw + 17 + 4 packages. */
            /* INTEGRATION 2026-12-06 (lane p-f-storefront): DERIVED, RE-MEASURED 155 =
               104 app builder-raw + 30 app DB::raw + 17 + 4 packages. The +4 is p-f's storefront
               product-grid builder-raw (all projection/conjunctive, none can widen). */
            /* 155 -> 157 [2026-12-12, lane wave4-loyalty / `MKT-005`]: DERIVED, = 106 app builder-raw
               + 30 app DB::raw + 17 + 4 packages. The +2 is `SegmentDefinition::applySpend()`'s one
               refusal and one projection, itemised on the per-directory figure above. */
            /* 157 -> 158 on 2026-12-13: the `AdminApiStore` refusal limb itemised above,
               carried into this total. app 107 + packages 51. */
            /* 158 -> 212 on 2026-12-16 [`GAP-844`]: DERIVED, = 161 app builder-raw + 30 app
               DB::raw + 17 + 4 packages. The +54 is the static spelling entering the census, not
               new raw SQL; see the `app builder-raw` figure above. DERIVED from the four buckets,
               so it is their sum and must never be reconciled on its own.
               212 -> 213 [2026-12-19, `P05-19`]: = 162 app builder-raw + 30 + 17 + 4, the one new
               `OrderStatusAnalytics` projection above; DERIVED, moved with its bucket. */
            /* 213 -> 214 [2026-12-21, PHASE 07 APP BUILDER]: = 163 app builder-raw + 30 + 17 + 4,
               the one new `AppStudioProjectService::operatorOverview()` projection above; DERIVED,
               moved with its bucket and must never be reconciled on its own. */
            /* 214 -> 187 [2026-12-22, R08]: = 136 app builder-raw + 30 + 17 + 4, the twenty-seven coupon lookups above. */
            187,
            $blind,
            'the blind spot total. ' . $visible . ' sites are visible, so the inventory reaches '
            . 'about ' . (int) round(100 * $visible / ($visible + $blind)) . '% of the raw SQL in '
            . 'this codebase. Both figures are DERIVED from the census, so they move with it.'
        );
    }

    /**
     * GAP-253's OWN TWO STATEMENTS are inside that total, named, so the row can be closed against
     * something specific rather than against a count.
     */
    public function test_the_two_saas_revenue_statements_are_among_the_invisible_sites(): void
    {
        $census = $this->census();
        $file = 'app/Services/SaasRevenueFigures.php';

        $this->assertArrayHasKey(
            $file,
            $census['app']['files'],
            'GAP-253 names two `selectRaw` statements in ' . $file . ' as uncounted. They are no '
            . 'longer found there at all, so either the file moved or the statements were rewritten '
            . '-- re-point this row rather than deleting it.'
        );

        $this->assertCount(
            2,
            $census['app']['files'][$file],
            'GAP-253 is about exactly two statements -- `planOrderGroups()` on PlanOrder::query() '
            . 'and the `User::query()` site in `subscriptions()`. Found: '
            . implode(', ', $census['app']['files'][$file])
        );
    }

    /**
     * AND THE CAUSE, DRIVEN RATHER THAN DESCRIBED: the census's pattern genuinely cannot match a
     * builder-raw line, and genuinely does match a `DB::table()` one.
     *
     * Without this the explanation in the docblock is an assertion about a regex that nobody ran.
     */
    public function test_the_live_censuss_pattern_cannot_match_a_builder_raw_statement(): void
    {
        $builderLine = "        return \$query->selectRaw('sum(price) as amount')->groupBy('x');";
        $facadeLine = "        \$row = DB::table('orders')->where('id', 1)->first();";
        $dbRawLine = "        \$q->select(DB::raw('count(*) as n'));";

        $this->assertSame(
            0,
            preg_match(self::RAW_ENTRY_POINT_PATTERN, $builderLine),
            'the census pattern now matches a builder-raw statement, so the blind spot this file '
            . 'measures has closed -- which is good news, and means these figures must be rebuilt'
        );

        $this->assertSame(
            0,
            preg_match(self::RAW_ENTRY_POINT_PATTERN, $dbRawLine),
            '`raw` is absent from the pattern\'s alternation, so `DB::raw()` is outside it too'
        );

        $this->assertSame(
            1,
            preg_match(self::RAW_ENTRY_POINT_PATTERN, $facadeLine),
            'the census pattern no longer matches a plain `DB::table()` call, so this test is '
            . 'measuring the wrong thing entirely'
        );
    }

    // =============================================================================================
    // THE CLASSIFICATION OF THE 113 -- the follow-up GAP-253 implied, and the control that would
    // actually have caught the injection.
    // =============================================================================================

    /**
     * Every raw-SQL call whose SQL TEXT is not a compile-time literal, declared per FILE with the
     * mechanism that makes it safe.
     *
     * WHY THIS IS THE CONTROL THAT MATTERS, measured rather than assumed. The injection closed in
     * `0aa24f838` was `whereRaw('ROUND(average_rating) =' . $request->rating)`. Classifying
     * fragments by whether they can WIDEN a row set does NOT catch it -- the source text contains no
     * OR, no subquery and no JOIN; the OR arrives at runtime, from the request. What catches it is
     * this: the first argument was not a literal. So the property worth ratcheting is "the SQL text
     * is fixed at compile time", and anything else is declared here with a reason.
     *
     * KEYED ON FILES AND COUNTS, NOT LINE NUMBERS, DELIBERATELY. CLAUDE.md records that an absolute
     * line citation goes stale on any insertion above it, and this branch spent two commits
     * repairing exactly that (`d62d78ced`, `501bfa21b`). A per-file count moves only when a file
     * gains or loses a dynamic fragment, which is the event worth failing on.
     *
     * THE MECHANISMS, one per entry, and they are five different things:
     *
     * @var array<string, array{count: int, mechanism: string}>
     */
    private const DYNAMIC_RAW_FRAGMENTS = [
        /* A COLUMN NAME FROM A CLOSED MAP, WITH A DEFAULT DENIAL IN FRONT OF IT, AND THE VALUE
           BOUND. Two fragments, both in `ProductCollectionResolver::whereLike()`:

               $query->whereRaw($column . " LIKE ? ESCAPE '!'", [$pattern])
               $query->whereRaw($column . " NOT LIKE ? ESCAPE '!'", [$pattern])

           THREE THINGS MAKE IT SAFE, and the first is the one that matters:

           1. `$column` cannot be request text. The method's FIRST statement is
                  if (! array_key_exists($field, CollectionRule::fields())) {
                      return $query->whereRaw('1 = 0');
                  }
              — a SAFE-SET check against a nine-entry private constant, not a scan for dangerous
              characters, so a spelling nobody thought of is refused by default rather than let
              through. `CollectionRuleTest` asserts the vocabulary is closed in both directions.
              The quoting is then applied by this method, per driver; the field never arrives
              pre-quoted.
           2. The merchant's VALUE never reaches the SQL text. It travels as a binding, and its
              wildcards are neutralised in `CollectionRule::likePattern()` before binding.
           3. The fragment NARROWS. It is a `where`, conjunctive with the `products.store_id`
              predicate its caller has already applied, so whatever it says it cannot reach another
              tenant's row.

           WHY RAW AT ALL, since this is otherwise `where($field, 'like', $pattern)`: Laravel's
           builder has no way to attach an `ESCAPE` clause, and SQLite has NO default escape
           character, so without one a `%` or `_` in a merchant's rule value is a live wildcard —
           a rule for "50% off" would match the whole catalogue. The escape character is `!` and
           not `\`, because `ESCAPE '\'` is an unterminated string literal on MySQL and
           `ESCAPE '\\'` is refused by SQLite as "must be a single character"; `!` is ordinary on
           all four engines, so one clause is correct everywhere. Both measured. */
        'app/Services/ProductCollectionResolver.php' => [
            'count' => 2,
            'mechanism' => 'column taken from a closed map with a default denial, value bound',
        ],

        /* A `private const` AS THE WHOLE ARGUMENT, AND NOTHING ELSE REACHES THE SQL TEXT.
           One fragment, in `CodReconciliationReport::forStore()`:

               ->whereIn(DB::raw(self::PAYMENT_TYPE_SQL), PaymentVerificationService::COD_PAYMENT_TYPES)

           `PAYMENT_TYPE_SQL` is `'LOWER(TRIM(payment_type))'` — a `private const` string with no
           concatenation, no interpolation and no parameter. The detector calls the line dynamic
           because a constant reference is not a compile-time literal to its whitelist, which is
           the whitelist being conservative in the right direction; there is no value here for a
           caller to supply.

           WHY RAW AT ALL. `orders.payment_type` is stored with inconsistent case and padding
           across the writers, so a plain `whereIn('payment_type', …)` silently OMITS COD orders
           from a cash reconciliation — a wrong total on a money screen, which is worse than a raw
           fragment. Laravel's builder cannot normalise the column inside `whereIn`.

           AND IT NARROWS. It is conjunctive with the `->where('store_id', $storeId)` predicate of
           the same statement — that read's only tenant predicate, taken from the caller's resolved
           store and never from request input — so whatever it matches it cannot reach another
           tenant's order. */
        'app/Services/CodReconciliationReport.php' => [
            'count' => 1,
            'mechanism' => 'a private const is the whole argument; conjunctive under the store_id predicate',
        ],

        /* A TERNARY OVER TWO LITERALS, behind `in_array($items, ['one','several'], true)` on the
           line above. Both branches are constant strings, so no request text can reach the SQL --
           the detector calls it dynamic because a variable appears in the argument, which is the
           whitelist being conservative in the right direction. */
        'app/DataTables/AbandonCartDataTable.php' => [
            'count' => 1,
            'mechanism' => 'ternary over two literal strings, value allowlisted on the line above',
        ],

        /* AN ALLOWLIST, AND THE PATTERN THE OTHERS SHOULD COPY. `groupedVisits()` refuses any
           column not in `GROUPABLE_VISIT_COLUMNS` with an InvalidArgumentException, and its
           docblock says why: "a name from a request would be an injection point". */
        'app/Support/Metrics/MerchantAnalyticsFigures.php' => [
            'count' => 1,
            'mechanism' => 'column checked against a closed list (in_array + throw) before use',
        ],

        /* THE SAME ALLOWLIST, ON THE OPERATOR SIDE [`P05-14`, 2026-12-06]. `PlatformAnalyticsFigures
           ::groupedVisits()` is the merchant reader's twin: four visit breakdowns on the cross-tenant
           screen go through it, every grouped column is checked against this class's own
           `GROUPABLE_VISIT_COLUMNS` with an `InvalidArgumentException` on anything else, and no
           caller passes anything but a literal. Its one difference from the merchant twin is that
           an optional `LIKE` pre-filter names the column it applies to explicitly, which must also
           be one of the grouped columns -- so the second argument cannot widen the allowlist either.

           The screen it serves takes NO request input at all (`PlatformAnalyticsController::index()`
           has no store, date or filter parameter, by the design its docblock states), so there is no
           request text in the process that could reach this fragment even if the allowlist were
           removed. The allowlist is still the control, because that property is a fact about today's
           one caller and the list is a fact about the method. */
        'app/Support/Metrics/PlatformAnalyticsFigures.php' => [
            'count' => 1,
            'mechanism' => 'column checked against a closed list (in_array + throw) before use',
        ],

        /* A CLASS CONSTANT. `implode(', ', array_map(fn => ..., self::SIBLING_COLUMNS))` -- the
           data is a constant in the same file, so the SQL is fixed at compile time in everything
           but form. */
        'app/Support/Metrics/WalletEntitlementFigure.php' => [
            'count' => 1,
            'mechanism' => 'built from a class constant, so the text is fixed at compile time',
        ],

        /* ALSO A CLASS CONSTANT, and it arrived undeclared [MARKET-004, 2026-11-26]. The fragment
           is `ModuleReviewController::index()`'s
               orderByRaw("CASE WHEN review_state = '" . ModuleReviewRecord::STATE_PENDING . "' ...")
           and `ModuleReviewRecord::STATE_PENDING` is `'pending'`, a plain string constant in
           first-party code -- read, not assumed. So the SQL text is fixed at compile time in
           everything but form, exactly as WalletEntitlementFigure's is, and the detector calls it
           dynamic because a non-literal token appears in the argument, which is the whitelist
           being conservative in the right direction.

           TWO FURTHER PROPERTIES, both checked rather than inferred, because this is an
           OPERATOR-ONLY screen over a PLATFORM-WIDE register and neither fact excuses the other:
           `orderByRaw` is a projection, so this fragment cannot add a row to any result whatever it
           says; and nothing from the request reaches it -- the method takes no `Request`, reads
           nothing from one, and is gated by `$this->authorize('manage-platform-addons')` on its
           first line. */
        'app/Http/Controllers/ModuleReviewController.php' => [
            'count' => 1,
            'mechanism' => 'built from a class constant, so the text is fixed at compile time',
        ],

        /* A LITERAL COLUMN NAME PASSED TO A HELPER, AND THE VALUE IS BOUND. All three read
           `whereRaw($this->digitsOnly('customers.mobile') . ' LIKE ?', ['%' . $digits])`:
           `digitsOnly()` wraps a column name it is GIVEN as a literal at every call site, and the
           user's text travels as a binding. This is the correct shape. */
        'packages/workdo/LynomiaChat/src/app/Services/CommerceReader.php' => [
            'count' => 3,
            'mechanism' => 'literal column name into a helper; the user value is a bound parameter',
        ],

        /* THE METRIC LAYER: a column or expression arrives as a `string` parameter and is
           concatenated. SAFE TODAY AND UNGUARDED BY CONSTRUCTION, which is the one systemic finding
           of this classification and is stated as such rather than as a defect. Every call site was
           read: all pass hard-coded literals (`'orders.currency_code'`,
           `'store_order_financials.customer_total'`, and so on). Nothing validates that, so a
           future caller passing request input would inject with nothing in the way. The remedy
           already exists in this codebase one file away -- see MerchantAnalyticsFigures above. */
        'app/Support/Metrics/Metric.php' => [
            'count' => 2,
            'mechanism' => 'column/expression parameter; every caller passes a literal; NO guard',
        ],
        'app/Support/Metrics/CancelledOrders.php' => [
            'count' => 2,
            'mechanism' => 'column/expression parameter; every caller passes a literal; NO guard',
        ],
        'app/Support/Metrics/CustomerLedgerMoney.php' => [
            'count' => 2,
            'mechanism' => 'column/expression parameter; every caller passes a literal; NO guard',
        ],
        'app/Support/Metrics/StoreInventoryValuation.php' => [
            'count' => 2,
            'mechanism' => 'column/expression parameter; every caller passes a literal; NO guard',
        ],
        'app/Support/Metrics/UnpaidOrders.php' => [
            'count' => 1,
            'mechanism' => 'column/expression parameter; every caller passes a literal; NO guard',
        ],
        /* VALIDATED AT THE CONCATENATION, WHICH IS THE REMEDY THE METRIC-LAYER ENTRIES ABOVE SAY
           ALREADY EXISTS ONE FILE AWAY, APPLIED. [`GAP-962`, 2026-12-04.]

           Two fragments in `assertNoRowWouldLoseItsValue()`, the migration guard that refuses to
           narrow a referral money column while a row still holds a value the narrower type cannot
           carry:

               ->selectRaw('MAX(ABS(' . $column . ')) AS referral_precision_magnitude')
               ->whereRaw('ABS(' . $column . ') > ' . self::numericLiteral($limit, $target['scale']))

           WHERE EACH PIECE COMES FROM, read rather than assumed:

             - `$column` is `$query->getGrammar()->wrap(self::plainColumnName($target['column']))`.
               `$target` is an element of `ReferralPrecisionSchema::TARGETS`, a class constant;
               `plainColumnName()` THROWS unless the name matches `/^[A-Za-z_][A-Za-z0-9_]*$/`; and
               the grammar then quotes it for the connection in hand. The validator is belt and
               braces over a constant, and it is there because the first draft of this guard quoted
               the column BY HAND as `'"' . $column . '"'`, which MySQL reads as a string literal
               unless `ANSI_QUOTES` is set -- `ABS('commission')` is 0, a predicate matching nothing
               inside a guard whose whole job is to refuse. Fixed before it ever ran.

             - the bound is `self::numericLiteral()`, which formats the float with
               `number_format(..., $scale, '.', '')` and THROWS unless the result matches
               `/^-?[0-9]+(\.[0-9]+)?$/`. A bare numeral, or an exception; there is no third
               outcome, so no caller can put text here.

           WHY A LITERAL RATHER THAN A BINDING, which is the one place this file's usual advice is
           deliberately not followed: Laravel binds a PHP float as `PDO::PARAM_STR`, and SQLite
           orders every number before every text value, so `5000 > '999.99'` is FALSE. The bound
           form therefore refused correctly on MySQL and admitted EVERY row on the engine the whole
           suite runs on -- measured in one run, bound 0 rows against literal 2 -- which is
           CLAUDE.md's SQLite-affinity hazard running the other way: SQLite hid a defect in the
           GUARD, not in the product. `ReferralPrecisionSchemaGuardTest` holds both directions.

           NEITHER FRAGMENT CAN WIDEN. `selectRaw` is a projection over the already-filtered query
           and cannot add a row; `whereRaw` is conjunctive (`->whereNotNull()` precedes it) and only
           narrows. And no request reaches either: the caller is a migration, which takes no
           `Request`, and both are counted in the classification below. */
        'app/Support/Referrals/ReferralPrecisionSchema.php' => [
            'count' => 2,
            'mechanism' => 'class-constant column through a throwing validator and the grammar\'s '
                . 'own quoting; the bound is a validated bare numeral',
        ],

        /* A WHOLE STATEMENT FROM A TWO-ENTRY CONSTANT MAP, EVERY VALUE BOUND, AND NOTHING
           CONCATENATED AT RUN TIME. [`INV-002`, the binding ruling of 2026-12-06.]

           `StockHolds::applyBindingTo()`'s one fragment is

               $query->whereRaw(self::BINDING_SQL[$column], array_merge([...], $slots, [...]))

           and `BINDING_SQL` is a `private const` holding exactly two entries, `product_stock` and
           `stock`, each the concatenation of a column name with `self::BINDING_TAIL` -- all of it
           constant expressions evaluated once at class load. The detector calls this dynamic
           because the argument is an array subscript rather than a string literal, which is the
           whitelist being conservative in the right direction: *enumerate the safe set* means a
           lookup looks the same as `$request->column`, and that is the correct default.

           FOUR THINGS MAKE IT SAFE, and they are in the order they run:

           1. `$column` CANNOT REACH THE SQL AT ALL. It is a key, not text: the method's own guard
              is `if (! isset(self::BINDING_SQL[$column]) || ! self::available()) { return false; }`
              -- a safe-set check with a DEFAULT DENIAL, so an unknown column adds no predicate
              rather than an interpolated one. Both call sites pass a literal (`'product_stock'`,
              `'stock'`) and `StockHoldLedgerTest::test_the_binding_predicate_has_one_slot_for_every_holder_type`
              reddens if the vocabulary and the statement stop agreeing.
           2. EVERY RUN-TIME VALUE IS A BOUND PARAMETER -- the store, the line key, the clock, one
              slot per holder type, the exempt holder and the quantity. There is no `.` anywhere in
              the call: the only concatenation in the whole feature is between two constants.
           3. THE FRAGMENT NARROWS, AND IT NARROWS A WRITE. It is conjunctive with the
              `->where('product_stock', '>=', $quantity)` applied immediately above it on a query
              already keyed `whereKey($product->id)`, so whatever it says it can only make the
              conditional `UPDATE` match FEWER rows. The failure direction of a mistake here is a
              sale refused, never a row of another tenant's reached.
           4. THE TENANT IT BINDS IS THE CALLER'S OWN RESOLVED STORE, never request input -- the
              `$store` argument comes from the product row being decremented or, for a variant,
              from `StockHolds::storeForProduct()`'s read of the PARENT product.

           WHY RAW AT ALL: the predicate is a correlated subquery inside the conditional `UPDATE`,
           and the builder cannot express `column - (SELECT SUM(...) ...) >= ?` in one statement.
           That placement is the whole design and the measurement behind it is in `BINDING_SQL`'s
           own docblock -- a read-then-compare guard with `lockForUpdate()` in front of it measured
           WORSE than no guard at all on this project's MariaDB, because a plain read inside the
           caller's transaction answers from a snapshot the caller pinned. A DML statement's reads
           are CURRENT reads, so there is nothing here for a stale snapshot to spoil.
           `verify-inv002-stock-holds-on-mysql.php` section H drives all three shapes on a real
           engine and keeps the broken one as a permanent control. */
        'app/Services/StockHolds.php' => [
            'count' => 1,
            'mechanism' => 'whole statement from a two-entry class constant behind a default-denial '
                . 'safe-set check; every run-time value bound; conjunctive, so it can only narrow',
        ],
    ];

    /**
     * The only two fragments whose TEXT can widen a row set, both read and both safe.
     *
     * @var array<string, array{count: int, reason: string}>
     */
    private const WIDENING_CAPABLE = [
        /* A CORRELATED `EXISTS` OVER THE ROW'S OWN COLUMN. `JSON_TABLE(product_json, ...)` expands
           a column of the row being tested, names no other table, and compares against a BOUND
           parameter. An EXISTS filter narrows; it cannot introduce a row. */
        'app/DataTables/SalesDownloadableProductDataTable.php' => [
            'count' => 1,
            'reason' => 'EXISTS over the row\'s own product_json, bound parameter, no second table',
        ],

        /* PARENTHESISED, AND THAT IS THE WHOLE DIFFERENCE FROM THE INJECTION. The fragment is
           `'( delivered_status = 3 OR return_price > 0 )'` -- a constant string whose OR is enclosed,
           so it cannot escape the AND it is joined with. The injection had no parentheses and no
           fixed text, which is why its OR reached the top level and defeated `store_id`. */
        'app/Http/Controllers/Api/ApiController.php' => [
            'count' => 1,
            'reason' => 'static text, OR enclosed in parentheses so it cannot reach the top level',
        ],
    ];

    /** @var list<string> */
    private const RAW_METHODS = [
        'selectRaw', 'whereRaw', 'orWhereRaw', 'havingRaw', 'orHavingRaw', 'orderByRaw',
        'groupByRaw', 'fromRaw', 'joinRaw', 'whereIntegerInRaw', 'raw',
    ];

    /**
     * Every raw call site invisible to the inventories, with its first argument's text and whether
     * that text is a compile-time literal.
     *
     * @return list<array{file: string, line: int, method: string, arg: string, static: bool}>
     */
    private function rawCallSites(): array
    {
        $sites = [];

        foreach (['app', 'packages'] as $root) {
            foreach ($this->phpFiles($root) as $relative) {
                $code = $this->sourceWithoutComments(base_path($relative));
                $lines = explode("\n", $code);
                $tokens = token_get_all($code);
                $count = count($tokens);

                for ($i = 0; $i < $count; $i++) {
                    $token = $tokens[$i];

                    if (! is_array($token) || $token[0] !== T_STRING
                        || ! in_array($token[1], self::RAW_METHODS, true)) {
                        continue;
                    }

                    $j = $i + 1;

                    while ($j < $count && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                        $j++;
                    }

                    if (($tokens[$j] ?? null) !== '(') {
                        continue;
                    }

                    if (preg_match(self::RAW_ENTRY_POINT_PATTERN, $lines[$token[2] - 1] ?? '')) {
                        continue;   // this line is already in an inventory
                    }

                    $depth = 0;
                    $text = '';
                    $isStatic = true;

                    for ($k = $j + 1; $k < $count; $k++) {
                        $piece = $tokens[$k];

                        if ($piece === '(' || $piece === '[') {
                            $depth++;
                        }

                        if ($piece === ')' || $piece === ']') {
                            if ($depth === 0) {
                                break;
                            }

                            $depth--;
                        }

                        if ($piece === ',' && $depth === 0) {
                            break;
                        }

                        if (is_array($piece)) {
                            $text .= $piece[1];

                            if (! in_array($piece[0], [
                                T_CONSTANT_ENCAPSED_STRING, T_WHITESPACE, T_LNUMBER, T_DNUMBER,
                            ], true)) {
                                $isStatic = false;
                            }

                            continue;
                        }

                        $text .= $piece;

                        if (! in_array($piece, ['.', '(', ')', '[', ']'], true)) {
                            $isStatic = false;
                        }
                    }

                    $sites[] = [
                        'file' => $relative, 'line' => $token[2], 'method' => $token[1],
                        'arg' => $text, 'static' => $isStatic,
                    ];
                }
            }
        }

        return $sites;
    }

    /**
     * THE CONTROL THAT WOULD HAVE CAUGHT THE INJECTION: a raw fragment whose SQL text is not fixed
     * at compile time must be declared with the mechanism that makes it safe.
     *
     * Asserted in BOTH directions -- an undeclared dynamic fragment and a declaration for a file
     * that no longer has one both fail, so a mechanism cannot outlive the statement it describes.
     */
    public function test_every_dynamic_raw_fragment_is_declared_with_its_safety_mechanism(): void
    {
        $measured = [];

        foreach ($this->rawCallSites() as $site) {
            if (! $site['static']) {
                $measured[$site['file']] = ($measured[$site['file']] ?? 0) + 1;
            }
        }

        $declared = [];

        foreach (self::DYNAMIC_RAW_FRAGMENTS as $file => $entry) {
            $declared[$file] = $entry['count'];
        }

        ksort($measured);
        ksort($declared);

        $this->assertSame(
            $declared,
            $measured,
            "A raw-SQL fragment whose TEXT is not a compile-time literal appeared, disappeared or "
            . "moved file.\n\nThis is the shape that produced the cross-tenant SQL injection closed "
            . "in 0aa24f838: `whereRaw('ROUND(average_rating) =' . \$request->rating)`. If a file "
            . "gained one, read it and either bind the value or declare the mechanism that makes it "
            . "safe in DYNAMIC_RAW_FRAGMENTS -- and do NOT declare it without reading every caller, "
            . "because the metric-layer entries are safe only because every caller passes a "
            . "literal.\n\nmeasured: " . json_encode($measured)
        );
    }

    /**
     * AND THE SECOND AXIS: a fragment whose text could widen a row set.
     *
     * A `selectRaw`, `orderByRaw`, `groupByRaw` or `DB::raw()` projection cannot add a row to a
     * result, so no tenant predicate applies to it -- that is a structural argument, not a sample.
     * A conjunctive filter narrows. What can widen is an OR that reaches the top level, a subquery,
     * a UNION or a JOIN, and exactly two fragments in the codebase contain any of those words.
     * Both are read and declared.
     */
    public function test_no_undeclared_raw_fragment_can_widen_a_row_set(): void
    {
        $projections = ['selectRaw', 'orderByRaw', 'groupByRaw', 'raw'];
        $measured = [];

        foreach ($this->rawCallSites() as $site) {
            if (in_array($site['method'], $projections, true)) {
                continue;       // cannot add a row, whatever it says
            }

            $upper = strtoupper($site['arg']);

            if (preg_match('/\bOR\b|\bSELECT\b|\bUNION\b|\bJOIN\b/', $upper)) {
                $measured[$site['file']] = ($measured[$site['file']] ?? 0) + 1;
            }
        }

        $declared = [];

        foreach (self::WIDENING_CAPABLE as $file => $entry) {
            $declared[$file] = $entry['count'];
        }

        ksort($measured);
        ksort($declared);

        $this->assertSame(
            $declared,
            $measured,
            'A raw FILTER fragment containing OR, a subquery, a UNION or a JOIN appeared or moved. '
            . 'Those are the only ways a raw fragment can widen a row set past a tenant predicate -- '
            . 'the injection in 0aa24f838 defeated `store_id` with exactly one unparenthesised OR. '
            . 'Read it, and if it is safe say WHY in WIDENING_CAPABLE. measured: '
            . json_encode($measured)
        );
    }

    /**
     * THE SHAPE OF ALL OF THEM, ratcheted so the classification cannot quietly stop being true.
     *
     * AND THE TWO FIGURES ARE DIFFERENT UNITS, which is worth stating because they look like a
     * contradiction: `test_the_builder_raw_blind_spot_is_exactly_this_many_sites` counts LINES
     * matching a pattern (115), because that is the unit the inventories it is compared against
     * use. This counts CALL SITES, so a line holding two raw calls counts twice and a `DB::raw()`
     * nested inside another call counts on its own. Both are measured; neither is wrong: 115 lines,
     * 216 call sites (113 and 214 when this was written -- the two integration deltas of 2026-11-26
     * moved both units, and the assertions below are the oracle for each).
     *
     * AND THE FIGURES CAME FROM THIS INSTRUMENT, not from the scratch script that explored the
     * question first. That script read `conjunctive filter` as 87 because it re-tokenised each file
     * behind a `'<?php '` prefix it had spliced on, which shifts what the tokeniser sees. The
     * methods here are the ones the premise test above validates against the live census's own
     * asserted 253/45, so they are the ones whose numbers are written down. A figure is only as
     * good as the instrument that is still in the repository.
     */
    public function test_the_classification_of_every_invisible_raw_site(): void
    {
        $projections = ['selectRaw', 'orderByRaw', 'groupByRaw', 'raw'];
        $counts = ['projection' => 0, 'refusal' => 0, 'conjunctive filter' => 0, 'can widen' => 0];

        foreach ($this->rawCallSites() as $site) {
            $upper = strtoupper($site['arg']);

            if (in_array($site['method'], $projections, true)) {
                $counts['projection']++;
            } elseif (preg_match("/^\s*'1\s*=\s*0'\s*$/", $site['arg'])) {
                $counts['refusal']++;
            } elseif (preg_match('/\bOR\b|\bSELECT\b|\bUNION\b|\bJOIN\b/', $upper)) {
                $counts['can widen']++;
            } else {
                $counts['conjunctive filter']++;
            }
        }

        /* 2026-11-26 [the integration reconciliation], and the two buckets that moved are the two
           that cannot widen a row set, which is the half that matters:
             projection 111 -> 112  `ModuleReviewController::index()`'s `orderByRaw` ordering.
             refusal     17 -> 18   `SegmentDefinition::applyLoyaltyPoints()`'s `whereRaw('1 = 0')`.
           `conjunctive filter` and `can widen` are UNCHANGED at 84 and 2. Had either moved, the
           sibling assertions above would have had something to say first: a new widening-capable
           fragment fails `test_no_undeclared_raw_fragment_can_widen_a_row_set` by name. */
        /* 2026-11-30 [`J30` / `P06-SUPPORT`]: refusal 18 -> 19, and it is again a bucket that
           CANNOT widen a row set -- `SupportAccessConsent`'s `whereRaw('1 = 0')` for a principal
           that resolves no store. `projection`, `conjunctive filter` and `can widen` are UNCHANGED
           at 112, 84 and 2. Had `can widen` moved,
           `test_no_undeclared_raw_fragment_can_widen_a_row_set` would have failed by name first,
           which is the control that makes this figure safe to move. */
        /* 2026-12-01 [integration of `38c994133`, GAP-221/P05-02/P05-05]: projection 112 -> **78**,
           and the 34 that left are ATTRIBUTED rather than accepted. `ReportController`'s MySQL-only
           constructs were replaced with portable Eloquent, and that file's `selectRaw(` count went
           **35 -> 1** -- measured both ways with `git show 38c994133^:app/Http/Controllers/ReportController.php`
           against the working copy, which is the whole delta and leaves nothing unexplained.
           `refusal`, `conjunctive filter` and `can widen` are UNCHANGED at 19, 84 and 2.

           THIS FIGURE MOVING DOWN IS THE ONE DIRECTION THAT NEEDS NO ARGUMENT -- 34 fewer raw
           projections is 34 fewer invisible sites -- but it was still nearly missed, and the near
           miss is the lesson. The commit's own subject says "four guards that predicted this
           inverted"; these two did not move with it, so the red landed on the INTEGRATOR rather
           than on the workstream. A census only the integrator runs is the one a workstream will
           miss, and `tests/Feature/Tenancy` is not in the per-slice set any lane runs. Found by a
           sibling lane running the suite for its own reasons, not by the change that caused it. */
        $this->assertSame(
            [
                /* conjunctive filter 85 -> 86 on 2026-12-06 [lane I, `IAM-003`]: the single
                   `ApprovalEligibility` site itemised in the blind-spot note above. `LIKE` with a
                   bound prefix, ANDed against nothing else on one column of the same table, so it
                   can only shrink the candidate set — and the set it shrinks is then filtered
                   AGAIN in PHP by the authorization predicate, so even a wrongly-widened SQL set
                   could not widen the ANSWER. `projection`, `refusal` and `can widen` are
                   UNCHANGED, and `can widen` is the figure that would have needed an argument. */
                /* projection 78 -> 79 and conjunctive filter 82 -> 83 [2026-12-05, the `f-mkt`
                   integration merge]: the two `ReferralPrecisionSchema` lines above, one each. The
                   `selectRaw` cannot add a row to any result, so it is a projection; the `whereRaw`
                   narrows with AND against a column of the same table, so it can only shrink the
                   set. NEITHER CAN WIDEN, which is the figure that would have needed an argument
                   and did not move. */
                /* 78 -> 79 on 2026-12-05 [lane C-INV]: the same single site as the
                   `app builder-raw` figure above, classified. Measured the same way. */
                /* 79 -> 80 [2026-12-05, the `c-inv` merge]: lane C-INV's one new builder-raw
                   line, a projection like the f-mkt one above it. `conjunctive filter`,
                   `refusal` and `can widen` did not move, and `can widen` is the figure that
                   would have needed an argument. */
                /* 78 -> 79, 19 -> 22 and 82 -> 84 on 2026-12-05 [`PRD-003`/`PRD-006`]: the six
                   sites of `ProductCollectionResolver`, itemised in the blind-spot note above —
                   one `selectRaw('1')` projection, three `whereRaw('1 = 0')` refusals and two
                   narrowing `LIKE ... ESCAPE` filters. `can widen` is UNCHANGED at 2, which is the
                   only one of these four figures whose movement would be a finding rather than
                   bookkeeping. */
                /* projection 80 -> 81 and refusal 19 -> 22 [2026-12-05, the `n-catalog`
                   merge]: the same six sites as the figure above -- one `selectRaw('1')`
                   projection and three `whereRaw('1 = 0')` refusals, the refusals being
                   tenancy CONTROLS rather than bypasses (a resolver with no store must answer
                   NOTHING, and neither `product_collections` nor `products` is filtered by any
                   global scope). `can widen` is UNCHANGED at 2, which is the only one of these
                   four whose movement would be a finding rather than bookkeeping. */
                /* 81 -> 82 [2026-12-05, lane P-MKT2 / `MKT-001` (d)]: the same single site as
                   the `app builder-raw` figure above, classified. `refusal`, `conjunctive filter`
                   and `can widen` did not move -- `can widen` being the only one of the four whose
                   movement would be a finding rather than bookkeeping. */
                /* 82 -> 83 [2026-12-06, `INV-002`]: the same single site as the `app DB::raw`
                   figure above, classified. A `SUM()` in a select list cannot add a row to any
                   result, so it is a projection by the bucket's own definition. `refusal`,
                   `conjunctive filter` and `can widen` did not move -- `can widen` being the only
                   one of the four whose movement would be a finding rather than bookkeeping. */
                /* 83 -> 89 [2026-12-06, `P04-P2-02`]: the four `DB::raw()` aggregates and the two
                   `orderByRaw('COUNT(*) DESC')` sites, all classified. A `COUNT`/`SUM` in a select
                   list and an ORDER BY cannot add a row to any result, which is this bucket's own
                   definition. */
                /* 89 -> 90 [2026-12-06]: the one `DB::raw()` aggregate, classified -- it cannot
                   add a row to any result. */
                /* 82 -> 83 [2026-12-06, lane L / `P05-04`]: the one `CustomerOrderValue`
                   `selectRaw` named on the figure above, classified. `refusal`,
                   `conjunctive filter` and `can widen` did NOT move -- measured on the same run,
                   not inferred -- and `can widen` is the only one of the four whose movement
                   would be a finding rather than bookkeeping. */
                /* 82 -> 83 ON 2026-12-06 [`P04-COD-01`]: the one
                   `CodReconciliationReport` `DB::raw()` site above. `conjunctive filter`,
                   `refusal` and `can widen` did NOT move, and `can widen` is the figure that
                   would have needed an argument. */
                'projection' => 83,
                /* INTEGRATION 2026-12-06 (lane p-d-money): RE-MEASURED 92. HEAD-alone was
                   91; p-d-money's one `DB::raw` projection (CodReconciliationReport) moves
                   it 91 -> 92. */
                /* INTEGRATION 2026-12-06 (lane p-f-storefront): RE-MEASURED 95. +3 projection
                   from CUST-003's storefront product grid `selectRaw` fragments (ordering /
                   computed columns), none of which can add a row to any result. `refusal` and
                   `can widen` did NOT move -- measured on the same run -- and `can widen` at 2 is
                   the only one of the four whose movement would be a finding. RE-MEASURED, not
                   summed. */
                /* 95 -> 96 [2026-12-12, lane wave4-loyalty / `MKT-005`]: the one
                   `SegmentDefinition::applySpend()` `selectRaw('COALESCE(SUM(orders.final_price),
                   0)')` named on the per-directory figure above. A `SUM()` in a select list cannot
                   add a row to any result, so it is a projection by this bucket's definition.
                   `can widen` is unmoved at 2 -- the only one of the four whose movement is a
                   finding. */
                /* 97 -> 98 [2026-12-21, PHASE 07 APP BUILDER]: `AppStudioProjectService::
                   operatorOverview()`'s `selectRaw('state, count(*) as c')->groupBy('state')` -- a
                   grouped count of exports by state for the OPERATOR ops dashboard (AB-06). A
                   `count(*)` in a select list cannot add a row to any result, so it is a projection
                   by this bucket's definition, not a filter. It names no `store_id` and is
                   DELIBERATELY platform-wide: the method is documented cross-tenant and the
                   controller gates it on `UserPolicy::isOperator()` (operator-first), refusing every
                   merchant/customer/driver token -- so the absence of a tenant predicate is the
                   operator's span, not an exposure. `refusal`, `conjunctive filter` and `can widen`
                   did NOT move -- measured on the same run -- and `can widen` at 2 is the only one
                   of the four whose movement would be a finding. */
                'projection' => 98, // PRIOR: 96 -> 97 [2026-12-19, P05-19]: `OrderStatusAnalytics::countsFor()`'s `selectRaw('delivered_status, COUNT(*) as aggregate')` -- a grouped count over a query already scoped `->where('store_id', ...)` on its first line (P05-19 one-pass review confirmed the scope), so a projection and not a filter, and no tenancy exposure
                /* 83 -> 84 [2026-12-06, `INV-002`, the binding ruling]: the same single site as
                   the `app DB::raw` figure above, classified. `can widen` is UNCHANGED at 2, which
                   is the only one of these four whose movement would be a finding rather than
                   bookkeeping. */
                /* 20 WAS PROPOSED AND IS WITHDRAWN with the duplicate desk: see the note
                   above. `projection`, `conjunctive filter` and `can widen` never moved, at 112,
                   84 and 2. */
                /* 22 -> 23 [2026-12-06, `INV-002`]: the same single site as the
                   `app builder-raw` figure above, classified. `whereRaw('1 = 0')` can only narrow,
                   which is this bucket's own definition. `projection`, `conjunctive filter` and
                   `can widen` did not move -- `can widen` being the only one of the four whose
                   movement would be a finding rather than bookkeeping. */
                /* 23 -> 24 [2026-12-12, lane wave4-loyalty / `MKT-005`]: the one
                   `SegmentDefinition::applySpend()` `whereRaw('1 = 0')` named on the per-directory
                   figure above -- the spend rule narrowing to nothing when its currency capability
                   is absent or its stored pair is malformed. `1 = 0` can only narrow, which is this
                   bucket's definition and a tenancy control rather than a bypass; `can widen` is
                   unmoved at 2. */
                /* refusal 24 -> 25 on 2026-12-13 [`MKT-005`/`ORD-008`, lane m-parity]: the single
                   `AdminApiStore` site itemised in the blind-spot note above. A constant false
                   predicate cannot widen anything -- it is the only shape in this bucket that
                   provably returns the empty set. `projection`, `conjunctive filter` and
                   `can widen` are UNCHANGED. */
                'refusal' => 25,
                /* 84 -> 82, AND IT IS PRE-EXISTING DRIFT RATHER THAN THIS MERGE'S: two separate
                   lanes measured 82 against this declared 84 at the branch point `2c9cf7423`, one
                   of them re-running this census's own pattern over a pristine extract. I did NOT
                   re-measure at the base myself, and say so rather than claim it.
                   WHAT MAKES THE DIRECTION SAFE IS NOT THE ARITHMETIC BUT THE OTHER THREE KEYS:
                   `projection` (78), `refusal` (19) and `can widen` (2) all still measure exactly
                   what they declare, so the two sites did not change CLASS -- they left the
                   population. A pair that had moved from `conjunctive filter` into `can widen`
                   would be the dangerous reading and would have shown here as 82 AND 4. It did not.
                   The cause is unidentified and that is worth stating: nothing in this file or its
                   siblings records a removal, which is the half of the line-keyed hazard
                   `CLAUDE.md` §3 names as the one nobody expects -- a removal reads as a tidy-up
                   rather than as a census edit. */
                /* 85 -> 89 [2026-12-06, `P04-P2-02`]: the three `havingRaw('COUNT(*) > …')` sites
                   and the guard's `whereRaw('LOWER(TRIM(order_billing_details.email)) = ?')`. All
                   four NARROW: a `HAVING` on a group count can only drop groups, and the e-mail
                   comparison can only drop rows. `can widen` stayed at 2, which is the key whose
                   movement would be a finding rather than bookkeeping. */
                /* 89 -> 90 [2026-12-06]: the binding gate's `whereRaw()`, which NARROWS. `can
                   widen` stayed at 2, which is the key whose movement would be a finding. */
                /* 85 -> 86 [2026-12-06, `INV-002`, the binding ruling]: the binding predicate,
                   classified. IT IS IN THIS BUCKET AND NOT IN `can widen`, and that is the claim
                   worth checking rather than the count: the fragment's own text is
                   `product_stock - COALESCE((SELECT SUM(...) ...), 0) >= ?`, a single comparison
                   ANDed onto the existing `where`s with no `OR` and no trailing boolean, so it
                   cannot admit a row the statement would otherwise have excluded. Its subquery
                   names `product_stock_holds` only, carries that table's own `store_id` as a bound
                   parameter, and appears in a SELECT position where it can contribute a NUMBER and
                   not a row. `can widen` is UNCHANGED at 2. */
                /* 85 -> 87 on 2026-12-06: the two raw fragments named beside the
                   `app builder-raw` figure above. Both are conjunctive filters -- a bound
                   comparison ANDed into a builder query, never a projection and never dynamic. */
                /* 85 -> 80 ON 2026-12-06 [`GAP-446`, the money lane]: FIVE REMOVED, all five the
                   same MySQL-only `whereRaw('BINARY `code` = ?')` coupon lookup -- two in
                   `SspayController`, two in `ToyyibpayController` and one in
                   `PaymentWallPaymentController` -- now `GuardsPlanActivation::planCouponForRecording()`,
                   a portable equality plus a strict PHP comparison that restores exactly what
                   `BINARY` gave. A removal is the only direction this bucket can move without an
                   argument, and these five removals REDUCE reach rather than only the count: the
                   PaymentWall one was looking a PLAN coupon code up in the shopper-facing `coupons`
                   table, which has neither `code` nor `is_active`. `projection`, `refusal` and
                   `can widen` did not move -- `can widen` being the only one of the four whose
                   movement would be a finding. Recorded here BY the change that caused it, which
                   is what the note above says nobody did last time. */
                /* INTEGRATION 2026-12-06 (lane p-d-money): RE-MEASURED 88. HEAD-alone was
                   93; p-d-money's GAP-446 removed FIVE MySQL-only `whereRaw('BINARY code =
                   ?')` coupon lookups (Sspay/Toyyibpay/PaymentWall -> GuardsPlanActivation),
                   so 93 -> 88. `can widen` stays at 2. */
                /* 85 -> 86 [2026-12-06, lane G / `GAP-966`]: the `havingRaw()` itemised at the
                   `app builder-raw` figure above. It NARROWS the customer set a VIP segment
                   resolves to and names no value of its own, so `can widen` is unmoved at 2 --
                   which is the key that matters here, by the paragraph above. */
                /* INTEGRATION 2026-12-06 (lane p-g-marketing): RE-MEASURED 89. p-d-money was
                   88; lane G's one GAP-966 `havingRaw` is a conjunctive filter, so 88 -> 89.
                   `can widen` holds at 2. */
                /* INTEGRATION 2026-12-06 (lane p-f-storefront): RE-MEASURED 90. p-f's storefront
                   product grid adds ONE conjunctive-filter builder-raw site (ANDed under a bound
                   `store_id` predicate, so it can only narrow). `can widen` HOLDS AT 2 -- the one
                   figure whose movement would be a finding -- and `refusal` is unmoved, both
                   measured on the same run. RE-MEASURED on the merged tree, not summed. */
                /* 90 -> 68 on 2026-12-22 [R08]: the same twenty-two coupon lookups as the `app builder-raw` figure. */
                /* 68 -> 63 the same day: five more of them, PayPal, Paynow and CinetPay. */
                'conjunctive filter' => 63,
                'can widen' => 2,
            ],
            $counts,
            'The classification of raw-SQL call sites invisible to both inventories has moved. '
            . '`projection` cannot add a row at all; `refusal` is `1 = 0`, which IS a tenancy '
            . 'control rather than a bypass of one; `conjunctive filter` narrows. Move these '
            . 'figures deliberately and say which bucket changed. measured: ' . json_encode($counts)
        );
    }

    /**
     * `GAP-844` -- THE TWO HALVES OF THIS FILE DO NOT SEE THE SAME LINES, AND THE HALF THAT COUNTS
     * IS THE BLIND ONE.
     * =================================================================================================
     *
     * This file holds two instruments over the same question, and until this test they were never
     * compared with each other:
     *
     *   * `census()` counts LINES with `BUILDER_RAW_PATTERN`, which requires the `->` of a method
     *     call on an instance. Every figure this file ratchets as "the blind spot" comes from it.
     *   * `rawCallSites()` walks TOKENS for a method NAME followed by `(`, so it is already
     *     spelling-agnostic: `PlanCoupon::whereRaw(...)` is a `T_STRING` named `whereRaw` followed
     *     by `(` exactly as `$q->whereRaw(...)` is. Every classification figure comes from it.
     *
     * So the classification already saw the static spelling and the VISIBILITY COUNT did not, in
     * one file, for as long as both have existed. A census whose stated subject is *raw SQL
     * invisible to every Eloquent global scope* was itself blind to the spelling Eloquent's
     * facade-style forwarding makes idiomatic -- `GAP-844`, raised by the payment lane after
     * replacing two `PlanCoupon::whereRaw('BINARY `code` = ?')` lookups moved NONE of this file's
     * figures.
     *
     * THE FIX IS NOT A WIDER PATTERN, AND THAT IS THE WHOLE POINT. `CLAUDE.md` §3: *"when a census
     * hunts for something dangerous, enumerate the SAFE set instead -- a list of dangerous spellings
     * is always short by the one nobody thought of."* Adding `::` to the alternation would have left
     * `?->`, `self::`, `static::`, `->{'whereRaw'}(` and a method name on its own line after the
     * arrow all invisible. The census now asks the TOKENISER which lines hold a call to one of the
     * raw methods, by any spelling at all, and this test is the standing proof that the two halves
     * agree about WHICH lines those are -- not how many.
     *
     * ASSERTED IN BOTH DIRECTIONS, and each direction means something different:
     *
     *   * a call site the LINE census misses is a blind spot of the kind `GAP-844` records;
     *   * a line the CALL-SITE walk misses means the line census is counting something that is not
     *     a call -- a declaration (`function whereRaw(`), or a pattern that matched prose.
     *
     * MEASURED BEFORE THE FIX, on `290dcca55`: 158 lines by the line census, 212 by the token walk,
     * **ZERO** only-in-the-line-census and **54** only-in-the-token-walk -- every one of them a
     * `Model::whereRaw(` or `Model::selectRaw(` in `app/`, 52 of them the `BINARY \`code\`` plan
     * coupon lookup repeated across the payment controllers plus `Order::whereRaw('1 = 0')` twice
     * in `app/Models/Customer.php`.
     */
    public function test_the_two_halves_of_this_file_see_the_same_raw_sql_lines(): void
    {
        $byLine = [];

        foreach ($this->census() as $reading) {
            foreach (array_keys($reading['rawLines']) as $key) {
                $byLine[$key] = true;
            }
        }

        $byCallSite = [];

        foreach ($this->rawCallSites() as $site) {
            $byCallSite[$site['file'] . ':' . $site['line']] = true;
        }

        ksort($byLine);
        ksort($byCallSite);

        /*
         * A RUN THAT COMPARES TWO EMPTY SETS WOULD PASS, so the premise is asserted first: this is
         * the reachability check `CLAUDE.md` asks of every census, because a census that finds
         * nothing is indistinguishable from one that cannot run.
         */
        $this->assertGreaterThan(
            100,
            count($byCallSite),
            'premise: the token walk found almost no raw call sites at all, so the comparison below '
            . 'is between two empty sets. RAW_METHODS or the enumeration, not the codebase, is the '
            . 'likely cause.'
        );

        $this->assertSame(
            [],
            array_keys(array_diff_key($byCallSite, $byLine)),
            'A raw-SQL CALL SITE sits on a line this file\'s line census does not count, so the '
            . 'blind-spot figures above understate the blind spot by exactly these lines. This is '
            . "`GAP-844`: the census asked for a SPELLING (`->` then the method name) where it "
            . 'should ask whether the line holds a CALL. Do not widen the pattern with another '
            . 'spelling -- the list is always short by the one nobody thought of. Fix '
            . '`builderRawLines()` so the tokeniser answers, then move the figures deliberately.'
        );

        $this->assertSame(
            [],
            array_keys(array_diff_key($byLine, $byCallSite)),
            'The line census counts a line the token walk finds no raw CALL on. That is the other '
            . 'direction and it is not a blind spot: either a raw method is being DECLARED rather '
            . 'than called (`function whereRaw(`), or a pattern matched something that is not a '
            . 'call. Read the line before moving anything.'
        );
    }

    /**
     * `GAP-844` -- THE INVERSION, DRIVEN ON A FIXTURE CARRYING EVERY SPELLING AND EVERY CONTROL.
     * =================================================================================================
     *
     * A census that returns zero on clean source is indistinguishable from one that cannot run, so
     * this drives the real composition -- `codeWithoutComments()` then `builderRawLines()`, which is
     * what `census()` does -- over source that is KNOWN to contain offenders, and asserts the exact
     * set of lines back.
     *
     * NINE SPELLINGS, and the point of the list is that the census was never given it: it is here to
     * be *representative of shapes nobody enumerated*, which is why the implementation must not
     * enumerate shapes either. SIX of these nine are invisible to `BUILDER_RAW_PATTERN`, and the
     * second assertion MEASURES that rather than asserting it in prose -- which is how the figure
     * came to be six: this test was written claiming eight, and the run answered that `?->havingRaw(`
     * matches an arrow pattern because `?->` CONTAINS `->`, and that a chain formatted `$q` newline
     * `->fromRaw(` keeps the arrow on the method's own line. The fixture's split-chain case is now
     * the genuinely split one (`$q->` and then the name on the next line); the nullsafe case stays,
     * as a shape that is NOT part of the blind spot and must not be claimed as one.
     *
     * ELEVEN CONTROLS, each a line that MUST NOT be reported, and most of them are the ways this
     * repository has actually broken a census before:
     *
     *   * three comments naming the spelling -- `CLAUDE.md` records eight occasions when a census
     *     was satisfied, or broken, by prose about the thing it measures, including a docblock
     *     naming the very method a census looked for. All three are in this fixture BECAUSE this
     *     file's own class docblock is full of the literal strings it searches for;
     *   * a string literal holding the method name, which a `grep` cannot tell from code;
     *   * a prefix collision (`whereRawish`) and a suffix collision (`notWhereRaw`) -- a name-based
     *     census that used `str_contains` rather than an exact token match would report both;
     *   * a variable of the same name, a property read with no call, and an array key;
     *   * `DB::raw()`, which belongs to the census's OTHER bucket and must not be double-counted.
     */
    public function test_the_inverted_census_names_every_spelling_and_no_prose_about_one(): void
    {
        $fixture = <<<'PHPFIXTURE'
<?php

class RawSpellingFixture
{
    public function offenders($q, $class)
    {
        $q->whereRaw('a = 1');
        PlanCoupon::whereRaw('BINARY `code` = ?', [$code]);
        self::selectRaw('1 as one');
        static::orderByRaw('position asc');
        parent::groupByRaw('store_id');
        $q?->havingRaw('total > 0');
        $q->
            fromRaw('(select 1) as t');
        $class::joinRaw('orders on 1 = 1');
        Thing::query()->whereIntegerInRaw('id', [1, 2]);
    }

    public function controls($q)
    {
        // PlanCoupon::whereRaw('this is a comment, not code');
        /* $q->selectRaw('this is a block comment, not code'); */
        /** @see \App\Models\Thing::whereRaw() a docblock naming the method */
        $sql = 'whereRaw(';
        $q->whereRawish('a prefix collision');
        $this->notWhereRaw('a suffix collision');
        $whereRaw = 'a variable of the same name';
        $property = $q->whereRaw;
        $map = ['selectRaw' => 'an array key'];
        $q->where('raw', 1);
        $n = DB::raw('count(*)');
    }
}
PHPFIXTURE;

        $found = array_keys($this->builderRawLines($this->codeWithoutComments($fixture)));
        sort($found);

        $this->assertSame(
            [7, 8, 9, 10, 11, 12, 14, 15, 16],
            $found,
            'The inverted census did not report exactly the nine offending lines of the fixture. '
            . 'Lines 7-12 are arrow, static, self::, static::, parent:: and nullsafe; 14 is the '
            . 'method name on the line AFTER the arrow, 15 is a variable class name and 16 is a '
            . 'call chained off a static one. Anything in lines 20-31 being reported means a '
            . 'control fired: a comment, a string literal, a prefix or suffix collision, a '
            . 'variable, a property read, an array key, or `DB::raw()` from the other bucket. '
            . 'measured: ' . json_encode($found)
        );

        /*
         * AND THE SAME FIXTURE THROUGH THE OLD PATTERN, so the size of the blind spot is measured
         * here rather than described. Eight of the nine spellings matched nothing.
         */
        $lines = explode("\n", $this->codeWithoutComments($fixture));
        $arrowSaw = [];

        foreach ($lines as $index => $line) {
            if (preg_match(self::BUILDER_RAW_PATTERN, $line)) {
                $arrowSaw[] = $index + 1;
            }
        }

        $this->assertSame(
            [7, 12, 16],
            $arrowSaw,
            'The arrow-only pattern `GAP-844` is about should see exactly three of these nine '
            . 'spellings -- the plain instance call, the NULLSAFE one (`?->` contains `->`, so that '
            . 'spelling was never part of the blind spot; this was measured here after the fixture '
            . 'was written expecting the opposite) and the one chained off `Thing::query()`. If it '
            . 'now sees more, the pattern was widened, which is the fix this test exists to argue '
            . 'against: widening it leaves the next unthought-of spelling out. measured: '
            . json_encode($arrowSaw)
        );
    }
}
