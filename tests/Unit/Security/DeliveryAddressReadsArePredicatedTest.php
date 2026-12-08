<?php

namespace Tests\Unit\Security;

use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * NO CHECKOUT PATH READS A `DeliveryAddress` BY A CALLER-SUPPLIED ID ALONE.
 * =================================================================================================
 *
 * `DeliveryAddress` carries **no** `StoreScope` and is **not** in `config/tenancy.php`'s
 * `scoped_models` — both halves measured, and both needed, because `getGlobalScopes()` answering
 * non-empty is not the same question as "is it scoped". So every row in the database answers a bare
 * `find()`: another shopper's address in the same store, or another tenant's customer's.
 *
 * THE SAME STATEMENT WAS LIVE IN THREE PLACES AND WAS FIXED IN THREE SEPARATE PACKAGES, which is
 * why this ratchet exists rather than a fourth fix:
 *
 *   `Api\ApiController::apply_coupon`        GAP-235 — the three merged values feed `cart_list()`,
 *                                            which selects tax methods BY JURISDICTION, so the
 *                                            quote reads the foreign row's country/state/city back
 *   `CartController::get_shipping_method`    GAP-243 — byte-for-byte the same statement on the web
 *                                            storefront, found by the review of the API fix going
 *                                            looking for it elsewhere
 *   `CartController::get_tax_data`           GAP-144 — the last copy, and the one that was INERT:
 *                                            its values are unconditionally reassigned before use.
 *                                            Scoped anyway, because an inert read becomes live the
 *                                            moment somebody deletes a reassignment below it
 *
 * A fourth site, also `CartController::get_shipping_method`, assigned a bare `find()` to a variable
 * nothing read — the leftover of the GAP-243 fix, where the scoped version was added and the old
 * line was not deleted. Removed, not scoped: the risk was never that read, it is that the next
 * person to need an address copies the line without a predicate.
 *
 * ---------------------------------------------------------------------------------------------
 * THIS ASSERTION MUST STRIP COMMENTS, AND THAT IS NOT A PRECAUTION — IT IS THE ONLY WAY IT WORKS.
 *
 * Both files **contain the vulnerable statement verbatim, in prose**: `CartController` quotes
 * `DeliveryAddress::find($request->billing_address_id)` inside the GAP-243 docblock explaining what
 * was removed, and `ApiController` does the same for GAP-235. A grep for the bad pattern is
 * therefore satisfied by the comment describing it — and this project has been bitten by that exact
 * shape at least five times, in three syntaxes. It also fails the other way: a census that reads
 * comments can be BROKEN by someone rewording a docblock.
 *
 * So the source goes through `StripsSourceComments::sourceWithoutComments()` first, and a premise
 * case proves the stripping is doing work by asserting the raw file DOES contain what the stripped
 * one does not. Without that premise this test would pass just as happily if the stripper silently
 * returned everything.
 *
 * ---------------------------------------------------------------------------------------------
 * WIDENED 2026-12-01 FROM TWO FILES TO ALL OF `app/`, BECAUSE THE TWO-FILE SCOPE IS WHAT HID THE
 * NEXT THREE SITES.
 *
 * `CHECKOUT_PATH` names `CartController` and `Api\ApiController` -- the two files the three fixes
 * above touched. A sweep for the same statement elsewhere then found three more in
 * `PosController` (`create()`, `store()`, `printView()`), and this file could not see any of them:
 * its censuses iterate a list of two. The defects there were not the same ones -- the address was
 * matched on `id` against a CUSTOMER's primary key, and the store came from `$request->store_id` --
 * but they are the same FAMILY, and a ratchet whose scope is the last fix's blast radius will
 * always be one sweep behind. See `tests/Feature/Security/PosCustomerAddressTenancyTest` for that
 * verdict, which refuted one of the three reported limbs and confirmed two.
 *
 * AND THE NEW CENSUS ENUMERATES THE SAFE SET RATHER THAN HUNTING FOR DANGEROUS SPELLINGS, which is
 * `CLAUDE.md` §3's rule and the reason the cases below are shaped the way they are. A list of bad
 * shapes is always short by the one nobody thought of: the `find(` ratchet above was walked
 * straight through by `where('id', $id)`, and a `where('id'` ratchet would be walked through by
 * `firstWhere`, `whereIn`, `query()->find`, `firstOrFail` or a builder held in a variable.
 * Measured instead: **all 35 `DeliveryAddress` statements in `app/` carry a `customer_id`
 * predicate** (or are a `create()`, which is a write). So the rule is that one safe shape, and
 * every other spelling -- including one nobody has written yet -- is unsafe BY DEFAULT.
 */
final class DeliveryAddressReadsArePredicatedTest extends TestCase
{
    use StripsSourceComments;

    /** Every first-party file that resolves an address on the checkout or quote path. */
    private const CHECKOUT_PATH = [
        'app/Http/Controllers/CartController.php',
        'app/Http/Controllers/Api/ApiController.php',
    ];

    /**
     * THE PREMISE. If `sourceWithoutComments()` ever stops removing comments, the assertion below
     * becomes vacuous in the direction that matters — it would pass on a file whose only occurrence
     * is prose, and keep passing when a real one is added beside it.
     */
    public function test_the_premise_that_the_files_really_do_quote_the_bad_statement_in_prose(): void
    {
        $raw = file_get_contents(base_path('app/Http/Controllers/CartController.php'));

        $this->assertStringContainsString('DeliveryAddress::find($request->billing_address_id)', $raw,
            'premise: this file no longer quotes the vulnerable statement in a comment. If the '
            . 'docblocks were rewritten, pick another premise — but do NOT drop this case, because '
            . 'it is what proves the comment stripping below is load-bearing rather than decorative.');

        $this->assertStringNotContainsString(
            'DeliveryAddress::find($request->billing_address_id)',
            $this->sourceWithoutComments('app/Http/Controllers/CartController.php'),
            'the comment stripper is not removing that quotation, so the assertion below is '
            . 'measuring prose rather than code and would pass on a live defect.'
        );
    }

    /**
     * THE RATCHET: no bare `DeliveryAddress::find(...)` survives on these paths.
     *
     * `find()` by itself is a LIVENESS check on an id the caller chose, not an identity check. The
     * shape that is correct here is `where('id', $id)->where('customer_id', auth('customers')->id())`
     * — the authenticated principal, never a request value, because a predicate built from
     * caller-supplied input only compares the caller's own two numbers.
     */
    public function test_no_checkout_path_resolves_an_address_by_id_alone(): void
    {
        $offenders = [];

        foreach (self::CHECKOUT_PATH as $file) {
            $code = $this->sourceWithoutComments($file);

            if (preg_match_all('/DeliveryAddress::find\s*\(/', $code, $m, PREG_OFFSET_CAPTURE)) {
                foreach ($m[0] as [$match, $offset]) {
                    $offenders[] = sprintf('%s (line %d)', $file, substr_count(substr($code, 0, $offset), "\n") + 1);
                }
            }
        }

        $this->assertSame([], $offenders, sprintf(
            "A checkout path resolves a `DeliveryAddress` by id ALONE: %s.\n\n"
            . "`DeliveryAddress` has no global scope and is not allowlisted in "
            . "config/tenancy.php, so `find()` answers with EVERY row in the database — another "
            . "shopper's address in this store, or another tenant's customer's. The three values "
            . "it yields feed `cart_list()`, which selects the merchant's tax methods by "
            . "JURISDICTION, so a quote reads the foreign row's country, state and city straight "
            . "back out; on the order path `OrderBillingDetail` then renders them to the attacker "
            . "as place names on their own order.\n\n"
            . "Write `DeliveryAddress::where('id', \$id)->where('customer_id', "
            . "auth('customers')->id())->first()` instead, and merge into the existing "
            . "`billing_info` rather than replacing it. This was fixed three times already — "
            . "GAP-235, GAP-243, GAP-144 — each time because the previous fix's reviewer went "
            . "looking for the same statement elsewhere and found it.",
            implode(', ', $offenders)
        ));
    }

    /**
     * EVERY ADDRESS READ ON THESE PATHS CARRIES AN OWNER PREDICATE, not merely an id.
     *
     * THE FIRST DRAFT OF THIS FILE MISSED THIS AND A MUTANT PROVED IT. The ratchet above only
     * looks for `DeliveryAddress::find(`, so rewriting the fixed read as
     * `DeliveryAddress::where('id', $address_id)->first()` — the owner predicate deleted, the
     * method name changed — **passed every case in this file**. The method name was never the
     * defect; the missing `customer_id` was. A ratchet that names the symptom and not the cause is
     * one a later edit walks straight through, which is the same weakness an independent review
     * found in another of today's test files.
     *
     * So each `DeliveryAddress::where('id', ...)` is now required to carry a `customer_id`
     * predicate within the statement that opens it. Matched over comment-stripped source to the
     * statement's terminating `;`, so a predicate three statements away cannot satisfy it.
     */
    public function test_every_address_read_carries_an_owner_predicate(): void
    {
        $unowned = [];

        foreach (self::CHECKOUT_PATH as $file) {
            $code = $this->sourceWithoutComments($file);

            /* Each read, from `DeliveryAddress::where('id'` to the `;` that ends its statement. */
            if (! preg_match_all("/DeliveryAddress::where\(\s*'id'.*?;/s", $code, $m, PREG_OFFSET_CAPTURE)) {
                continue;
            }

            foreach ($m[0] as [$statement, $offset]) {
                if (! str_contains($statement, 'customer_id')) {
                    $unowned[] = sprintf(
                        '%s (line %d)',
                        $file,
                        substr_count(substr($code, 0, $offset), "\n") + 1
                    );
                }
            }
        }

        $this->assertSame([], $unowned, sprintf(
            "An address read on a checkout path names an id but no OWNER: %s.\n\n"
            . "`where('id', \$id)` alone is the same defect as `find(\$id)` wearing different "
            . "clothes — `DeliveryAddress` has no global scope and is not allowlisted, so the id "
            . "still reaches every customer of every store. The predicate must come from the "
            . "AUTHENTICATED principal (`auth('customers')->id()`), never from a request value: a "
            . "predicate built out of caller-supplied input only compares the caller's own two "
            . "numbers, which is how four separate defects got into this codebase.",
            implode(', ', $unowned)
        ));
    }

    /**
     * AND THE SCOPED READS STILL EXIST, so the ratchets above cannot be satisfied by deleting the
     * feature. Three sites resolve an address on these paths and all three must still do it.
     */
    public function test_the_scoped_reads_are_still_there(): void
    {
        $code = $this->sourceWithoutComments('app/Http/Controllers/CartController.php');

        /*
         * THREE, and the count was wrong at 2 in the first draft of this case -- I had missed the
         * one inside `get_shipping_method`'s shipping-zone branch, which resolves the same id a
         * second time for the zone lookup. The test caught my miscount rather than a code defect,
         * which is the right way round, but it is worth naming all three so the next person does
         * not have to rediscover them:
         *
         *   :668   `get_shipping_method`, the billing-info merge        (GAP-243)
         *   :876   `get_shipping_method`, the shipping-zone branch      (already scoped)
         *   :1119  `get_tax_data`                                       (GAP-144)
         */
        $this->assertSame(
            3,
            preg_match_all("/DeliveryAddress::where\(\s*'id'/", $code),
            'CartController no longer carries exactly the three id-plus-owner address reads this '
            . 'path needs: the billing-info merge and the shipping-zone branch in '
            . '`get_shipping_method`, and the one in `get_tax_data`. If one was legitimately '
            . 'removed, say which and why here — otherwise the ratchet above is passing because '
            . 'the feature is gone, which is the way a gate like this fails silently.'
        );

        $this->assertStringContainsString(
            "DeliveryAddress::where('id', \$request->billing_address_id)",
            $this->sourceWithoutComments('app/Http/Controllers/Api/ApiController.php'),
            'the API coupon leg no longer resolves an address at all; GAP-235 fixed it by adding '
            . 'the owner predicate, not by removing the read'
        );
    }

    // =============================================================================================
    //  THE WIDENED CENSUS -- ALL OF `app/`, SAFE SET ENUMERATED
    // =============================================================================================

    /**
     * Every `DeliveryAddress::<anything>` statement in `app/`, as (file, line, statement), read
     * from comment-stripped source to the `;` that ends it.
     *
     * Keyed on the MODEL NAME and not on a method, so a spelling nobody has used yet -- `find`,
     * `firstWhere`, `whereIn`, `query()`, `firstOrFail`, a builder in a variable -- is in the
     * census the day it is written.
     *
     * @return list<array{file:string,line:int,statement:string}>
     */
    private function addressStatements(): array
    {
        $found = [];

        foreach ($this->filesMentioningTheModel() as $file) {
            $code = $this->sourceWithoutComments($file);

            if (! preg_match_all('/DeliveryAddress::(?!class\b)\w+/', $code, $m, PREG_OFFSET_CAPTURE)) {
                continue;
            }

            foreach ($m[0] as [, $offset]) {
                $rest = substr($code, $offset);
                $end = strpos($rest, ';');

                $found[] = [
                    'file' => $file,
                    'line' => substr_count(substr($code, 0, $offset), "\n") + 1,
                    'statement' => $end === false ? $rest : substr($rest, 0, $end),
                ];
            }
        }

        return $found;
    }

    /** @return list<string> */
    private function filesMentioningTheModel(): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(base_path('app'), \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $entry) {
            if ($entry->isFile()
                && str_ends_with($entry->getFilename(), '.php')
                && str_contains((string) file_get_contents($entry->getPathname()), 'DeliveryAddress::')
            ) {
                $files[] = ltrim(str_replace(base_path(), '', $entry->getPathname()), '/');
            }
        }

        sort($files);

        return $files;
    }

    /**
     * THE PREMISE OF THE WIDENED CENSUS. A directory walk that matches nothing passes every
     * assertion built on it, and that is this project's most common way for a census to be green
     * for the wrong reason -- so the population is asserted before it is judged.
     */
    public function test_the_premise_the_widened_census_reads_the_whole_application(): void
    {
        $statements = $this->addressStatements();

        $this->assertGreaterThanOrEqual(30, count($statements),
            'PREMISE: the census found fewer than 30 `DeliveryAddress` statements in `app/`. It '
            . 'measured 35 on 2026-12-01, so either the directory walk is broken or the model has '
            . 'been renamed -- do not relax this number to match a broken walk.');

        $files = array_unique(array_column($statements, 'file'));

        foreach (self::CHECKOUT_PATH as $known) {
            $this->assertContains($known, $files,
                "PREMISE: the widened census does not even include {$known}, which the narrow "
                . 'cases above read directly.');
        }

        $this->assertContains('app/Http/Controllers/PosController.php', $files,
            'PREMISE: the census does not include `PosController`, which is the file whose three '
            . 'sites the two-file scope hid. If the till genuinely stopped resolving an address, '
            . 'say so here -- otherwise this census is passing because the thing it was widened '
            . 'for is invisible to it again.');
    }

    /**
     * THE SAFE SET: a `DeliveryAddress` statement carries a `customer_id` predicate, or it is a
     * write. Anything else is unpredicated BY DEFAULT.
     */
    public function test_every_address_statement_in_the_application_names_an_owner(): void
    {
        $unowned = [];

        foreach ($this->addressStatements() as $site) {
            $statement = $site['statement'];

            if (str_contains($statement, 'customer_id')) {
                continue;
            }

            /*
             * A WRITE IS NOT A READ, and that distinction is the one exemption here. `create()`
             * SETS `customer_id` rather than filtering on it, so it cannot return another
             * customer's row -- it can only store a wrong owner, which is a different question from
             * the one this file asks. Two of the three writes carry `customer_id` inline and are
             * already past the check above; the third builds its array across several statements
             * (`DashboardController`'s `$addressUpdateData`, whose `customer_id` is assigned from
             * `$customer->id` on the line before the `create()`) and a statement-scoped census
             * cannot see that. Exempted as a class rather than by naming that variable, and the
             * write SET is pinned separately below so a NEW write still has to be looked at.
             */
            if (preg_match('/DeliveryAddress::(create|insert|firstOrCreate|updateOrCreate)\s*\(/', $statement)) {
                continue;
            }

            $unowned[] = sprintf('%s:%d  %s', $site['file'], $site['line'],
                preg_replace('/\s+/', ' ', mb_substr($statement, 0, 160)));
        }

        $this->assertSame([], $unowned, sprintf(
            "A `DeliveryAddress` statement in `app/` names no owner:\n  %s\n\n"
            . "`DeliveryAddress` has NO global scope and is NOT in `config/tenancy.php`'s "
            . "`scoped_models`, so any query without a `customer_id` predicate reaches every "
            . "customer of every store on the platform. All 35 statements measured on 2026-12-01 "
            . "carried one; this list is what a new spelling looks like.\n\n"
            . "The predicate must come from a resolved principal -- `auth('customers')->user()->id` "
            . "or a `Customer` already established to belong here -- never from a request value. "
            . "A `store_id` predicate is NOT a substitute: `PosController` carried one and still "
            . "returned the wrong row, because it was matching the ADDRESS's primary key against a "
            . "CUSTOMER's and taking the store from `\$request->store_id`.",
            implode("\n  ", $unowned)
        ));
    }

    /**
     * THE WRITE SET, PINNED SO THE EXEMPTION ABOVE CANNOT BE WIDENED SILENTLY.
     *
     * The read census exempts writes. That exemption is only safe while the writes are the three
     * that were read by hand on 2026-12-01, so the COUNT is asserted here: a fourth write fails
     * this case and has to be read before it is exempted. Counted, not listed by line, because a
     * line citation goes stale on any insertion above it (`CLAUDE.md` §3, `GAP-304`).
     *
     *   `AccountProfileController::saveAddress()`             `create($data)`
     *   `Api\DashboardController` (customer sync)             `create([... 'customer_id' => $customer->id ...])`
     *   `Api\DashboardController` (profile address update)    `create($addressUpdateData)`
     *
     * All three take their owner from a `Customer` the handler has already resolved, never from a
     * request value -- which the case after this one asserts mechanically for every statement.
     */
    public function test_the_address_write_set_is_the_one_that_was_read_by_hand(): void
    {
        $writes = array_values(array_filter(
            $this->addressStatements(),
            fn (array $site): bool => (bool) preg_match(
                '/DeliveryAddress::(create|insert|firstOrCreate|updateOrCreate)\s*\(/',
                $site['statement']
            )
        ));

        $this->assertCount(3, $writes, sprintf(
            "The set of `DeliveryAddress` WRITES in `app/` is no longer the three that were read by "
            . "hand:\n  %s\n\nThe read census above exempts writes, so a new one is exempt the day "
            . 'it is written. Read it: its `customer_id` must come from a `Customer` the handler has '
            . 'already resolved, never from a request value. Then update this count and the list in '
            . "this docblock.",
            implode("\n  ", array_map(
                fn (array $site): string => $site['file'] . ':' . $site['line'] . '  '
                    . preg_replace('/\s+/', ' ', mb_substr($site['statement'], 0, 90)),
                $writes
            ))
        ));
    }

    /**
     * AND THE OWNER MAY NOT COME FROM THE REQUEST, which is the half a `customer_id`-only rule
     * would miss: `where('customer_id', $request->customer_id)` satisfies the case above and
     * compares the caller's own two numbers, which `CLAUDE.md` records as the cause of four
     * separate defects in this codebase. Measured 2026-12-01: no live `DeliveryAddress` statement
     * does this (the only such line in `app/` is a commented-out block in `ApiController`, which
     * the comment stripping removes).
     */
    public function test_no_address_statement_takes_its_owner_from_request_input(): void
    {
        $fromRequest = [];

        foreach ($this->addressStatements() as $site) {
            /*
             * BOTH SPELLINGS, because the first version of this pattern matched only `$request` and
             * mutation `POSADDR/M9` walked straight through it with `request()->customer_id` -- the
             * helper-function form, which is live elsewhere in this codebase. That is `CLAUDE.md`
             * section 3's rule firing on my own census: a list of dangerous spellings is always
             * short by the one nobody thought of.
             */
            if (preg_match('/customer_id[\'"]?\s*(?:,|=>)\s*(?:\$request\b|request\s*\()/', $site['statement'])) {
                $fromRequest[] = sprintf('%s:%d', $site['file'], $site['line']);
            }
        }

        $this->assertSame([], $fromRequest, sprintf(
            "A `DeliveryAddress` statement takes its owner straight from request input: %s.\n\n"
            . 'A predicate built from caller-supplied input is not an ownership check -- it only '
            . "compares the caller's own two values. Derive the customer from the authenticated "
            . "principal (`auth('customers')->user()`), or from a `Customer` row already "
            . 'established to belong to this store.',
            implode(', ', $fromRequest)
        ));
    }
}
