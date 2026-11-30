<?php

namespace Tests\Support\Analytics;

/**
 * P05-19 — THE HALF OF "EVERY ANALYTICS READ" THAT NEITHER EXISTING INVENTORY ANSWERS.
 * =================================================================================================
 *
 * Two instruments already exist and each one leaves the same hole.
 *
 *   `Tests\Feature\Tenancy\RawQueryTenancyInventoryTest` reads RAW statements across `app/` and
 *   `packages/`, and classifies a statement as tenant-aware "by whether the word `store_id`
 *   appears anywhere in it". It states that as its own LIMIT 1, and P05-19's row records what the
 *   limit cost: the operator dashboard's visit-log read said `whereNotNull('store_id')` and
 *   `pluck('store_id')`, was filed as aware, and filtered nothing.
 *
 *   `Tests\Support\Analytics\AnalyticsTenancyCensus` reads the predicate's VALUE EXPRESSION and
 *   asks where the value came from — which is exactly the rule P05-19 asks for — but only at
 *   ELOQUENT sites (`Model::call(`) on a named list of unscoped models. Its own LIMIT 2 says the
 *   window is a text window around such a site; a `DB::table()` statement is not one, so
 *   `ThemeAnalyticController` contributes **zero** sites to it although its whole screen is raw.
 *
 * SO THIS CENSUS IS THE INTERSECTION NOBODY HELD: the value-source rule applied to the RAW
 * statements of the analytics and report surfaces, plus the Eloquent reads in the report
 * `app/DataTables/` classes, which are in neither of the other censuses' populations at all.
 *
 * WHAT IT FOUND, so this file is not read as a clean bill of health that happened to come out
 * green. Both were fixed in the same change that added it, and both had a disclosure:
 *
 *   * `ThemeAnalyticController::index()` scoped four of its six `shetabit_visits` reads on the
 *     principal's own `current_store` COLUMN while its gate used `getCurrentStore()`. Those are
 *     different values — the helper falls back to the owned store when the column is empty — and
 *     an empty column compiles to `store_id IS NULL`, which selects the platform's unattributed
 *     visit rows rather than nothing.
 *   * `SalesDownloadableProductDataTable` scoped its row set on a bare `getCurrentStore()`, whose
 *     hard-coded literal 1 served store 1's report to a storeless platform operator, and resolved
 *     `product_json`'s ids with no store predicate at all.
 *
 * =================================================================================================
 *  THE SAFE SET IS ENUMERATED, NOT THE DANGEROUS ONE
 * =================================================================================================
 *
 * CLAUDE.md §3: *"WHEN A CENSUS HUNTS FOR SOMETHING DANGEROUS, ENUMERATE THE SAFE SET INSTEAD. A
 * list of dangerous spellings is always short by the one nobody thought of"* — a concatenation
 * census keyed on `'literal' . $var` reported ONE dynamic raw-SQL site where there were FIFTEEN.
 *
 * So `PRINCIPAL_EXPRESSIONS` below is a closed list of expressions that are provably derived from
 * the authenticated principal, and ANY OTHER expression — including one nobody anticipated — is
 * classified `unknown` and must be dispositioned by hand. A new spelling cannot slip through by
 * not being on a blacklist; it arrives as a failing test naming itself.
 *
 * `getCurrentStore()` IS DELIBERATELY NOT IN THE SAFE SET, and that is the sharpest edge here. It
 * IS derived from the principal, so the Eloquent census counts it as `principal` and is right to.
 * But it has two documented failure limbs that `OperatorStoreSelection::reportStoreId()` exists to
 * close — the literal 1 for a storeless operator (the owner's direction of 2026-11-21) and the
 * uncast null that becomes `IS NULL` — so on a REPORT surface it gets its own verdict,
 * `current_store_helper`, and every site carrying it has to be read. That is how the downloadable
 * report's defect was found after the GAP-223(b) sweep had passed over it.
 *
 * =================================================================================================
 *  THE LIMITS, STATED UP FRONT
 * =================================================================================================
 *
 * LIMIT 1. A `principal` verdict says where the VALUE came from, not that the predicate is the
 * right one. A read scoped to the caller's store that should have been scoped to an order's store
 * is still wrong and still counts as `principal`. Every non-principal column is a LOWER BOUND.
 *
 * LIMIT 2. THE STATEMENT IS A TEXT WINDOW, delimited by brace/bracket/paren depth rather than by
 * the first `;`, so a closure inside the statement does not end it early — which the Eloquent
 * census records as a real cause of a wrong verdict (`StoreInventoryValuation`'s join). The window
 * also absorbs following lines that call a method on the variable the statement assigns to, because
 * this codebase writes `$q = DB::table(...)` and adds the predicate later.
 *
 * LIMIT 3. VARIABLE TRACING IS LEXICAL, PER FILE, AND ONE LEVEL. A variable is `principal` when
 * every assignment to it in the file comes from the safe set; `request` when any assignment comes
 * from request input; otherwise `unknown`. A value threaded in through a method parameter is
 * `parameter` and its call sites are dispositioned by hand, exactly as the Eloquent census does.
 *
 * LIMIT 4. COMMENTS ARE STRIPPED THROUGH PHP'S OWN TOKENIZER, so prose about a defect can neither
 * satisfy nor break this census. Newlines are preserved, so every reported line number is the line
 * number in the real file. (This was not hypothetical: a docblock written for the
 * `ThemeAnalyticController` repair quotes the defective expression verbatim, and an unstripped
 * census would have counted it as a surviving site.)
 *
 * LIMIT 5. THE POPULATION IS NAMED, NOT GLOBBED. "The analytics and report surfaces" is a claim
 * about which files do that job, and a reader must be able to check it — so `FILES` and
 * `DIRECTORIES` are explicit and the test asserts each path exists.
 *
 * TWO LIMITS THE INDEPENDENT REVIEW OF THIS SLICE NAMED, RECORDED HERE BECAUSE A CENSUS THAT DOES
 * NOT STATE ITS BLIND SPOTS IS READ AS HAVING NONE.
 *
 * 1. IT CANNOT SEE A MISSING PREDICATE ON A *JOINED* TABLE WHEN THE BASE TABLE CARRIES ONE. The
 *    window around a statement finds whatever store expressions are in it, so deleting a join's
 *    own condition leaves the base predicate in place, the verdict stays `principal`, and no total
 *    moves. Measured: that is mutant D6 in `mutate-p05-19-report-predicates.py`, and it survives
 *    the INSTRUMENT as well as the first six cases -- the join half of the downloadable-report
 *    defect was found by READING, not by measuring, so nothing here stops the next one. The guard
 *    is `test_the_products_join_is_confined_to_the_report_store`, which asserts the EXECUTED
 *    statement rather than the source.
 * 2. THREE OF THE FIVE SAFE EXPRESSIONS ARE MATCHED BY TEXT, WITH NO RECEIVER CHECK --
 *    `$this->reportStoreId()`, `$scope->storeIds()` and `$this->scope->storeIds()`. A second class
 *    in the population defining a method of the same name that resolved a store differently would
 *    be acquitted as `principal`, and the body-reading premise test reads ONE file. Verified
 *    harmless today: `function reportStoreId` exists only in `SalesDownloadableProductDataTable`
 *    and `OperatorStoreSelection`, and `storeIds()` only on `MetricScope`, whose behaviour
 *    `MetricLayerTest` drives by execution. Theoretical, and stated so it stays that way.
 */
final class ReportSurfaceRawPredicateCensus
{
    /**
     * THE FILES, AND WHY EACH ONE IS IN.
     *
     * The first six are `AnalyticsTenancyCensus::FILES` — the same population, so that the raw half
     * and the Eloquent half of one screen are judged by one standard. The seventh is the one that
     * census does not look at.
     *
     * @var list<string>
     */
    public const FILES = [
        'app/Http/Controllers/ReportController.php',
        'app/Http/Controllers/ThemeAnalyticController.php',
        'app/Http/Controllers/Api/DashboardController.php',
        'app/Http/Controllers/HomeController.php',
        'app/Http/Controllers/MerchantAnalyticsController.php',
        'app/Http/Controllers/PlatformAnalyticsController.php',
        /*
         * THE REPORT CENTRE'S ONE DataTable, AND THE REASON `app/DataTables/` IS NOT GLOBBED.
         *
         * `ReportController::OrderDownlodableReport()` queries nothing: it type-hints this class,
         * which holds both the row set (`query()`) and every cell (`dataTable()`). So the report's
         * whole tenancy lived in a file in none of the other censuses' populations — the tenancy
         * skill's §7 failure keyed on the CONTROLLER rather than on the handler.
         *
         * The rest of `app/DataTables/` is the merchant's LIST screens (products, orders, coupons,
         * customers), which are not the analytics and report subject this row names, and whose
         * reads are measured by `ResidualTenancyExposureTest` and the model-isolation suites. A
         * census that quietly widened its subject to 43 classes would be a different piece of work
         * wearing this row's name. Measured so the choice is not a guess: a repository-wide grep
         * for a bare `::find(`/`::where('id'` on an unscoped model inside `app/DataTables/` finds
         * FOUR sites and all four are in this file; `PlanOrderDataTable`'s `User::find()` is the
         * operator's billing list, not a tenant read. The test below re-measures that, so a new
         * report DataTable cannot appear without being noticed.
         */
        'app/DataTables/SalesDownloadableProductDataTable.php',
    ];

    /**
     * The producer directories, read in full. Same four as the Eloquent census.
     *
     * @var list<string>
     */
    public const DIRECTORIES = [
        'app/Support/Metrics',
        'app/Support/Analytics',
        'app/Support/Reports',
        'app/Services/Reports',
    ];

    /**
     * EXPRESSIONS PROVABLY DERIVED FROM THE AUTHENTICATED PRINCIPAL. The whole safe set, closed.
     *
     * Matched against the predicate's value expression with whitespace collapsed and any leading
     * `(int)` / `(string)` cast and leading `\` removed.
     *
     * @var list<string>
     */
    public const PRINCIPAL_EXPRESSIONS = [
        /* The reports centre's own resolver: `getCurrentStore()` for everyone except a platform
           operator who has selected no store, who gets `NO_STORE = 0`. */
        'App\Support\Tenancy\OperatorStoreSelection::reportStoreId()',
        'OperatorStoreSelection::reportStoreId()',
        /* The metric layer's scope. `MetricScope` has a private constructor, no "every tenant"
           factory, and throws on an empty list, so `storeIds()` cannot widen to the platform by
           accident; `Metric` applies it in the same expression that names the table. */
        '$scope->storeIds()',
        '$this->scope->storeIds()',
        /*
         * A FILE-LOCAL HELPER, SAFE ONLY BECAUSE A TEST READS ITS BODY.
         *
         * `SalesDownloadableProductDataTable::reportStoreId()` is the single expression that both
         * halves of that report read, which is the whole point of its existing — but naming it here
         * is a claim about a method this census does not open.
         * `ReportSurfaceRawPredicateCensusTest::test_the_file_local_helper_really_returns_the_safe_expression()`
         * is what makes the claim true, in both directions: it asserts the body returns
         * `OperatorStoreSelection::reportStoreId()` and that nothing else in that file resolves a
         * store id any other way. Without that assertion this entry would be the "docblock as
         * evidence" failure CLAUDE.md names.
         */
        '$this->reportStoreId()',
    ];

    /** The one principal-derived expression that is NOT safe on a report surface. See the docblock. */
    public const CURRENT_STORE_HELPER = 'getCurrentStore()';

    /** Tokens that make an expression caller-supplied. */
    public const REQUEST_TOKENS = [
        '$request->', 'request(', '$requests_data[', '->input(', '$_GET', '$_POST', '$_REQUEST',
    ];

    /** A store id taken off the principal's own row rather than through a resolver. */
    public const PRINCIPAL_COLUMN_TOKENS = [
        '$user->current_store', '$actor->current_store', '$caller->current_store',
        'auth()->user()->current_store',
    ];

    /** Resolvers that ownership-check a requested id against the caller's own tenant root. */
    public const OWNERSHIP_TOKENS = [
        'resolveOwnedStore(', 'resolveChangeableOrder(', 'resolveManageableUser(', 'ownedStoreIds(',
        'merchantTenantRoot(',
    ];

    private string $root;

    /** @var array<string, string> */
    private array $code = [];

    public function __construct(string $root)
    {
        $this->root = rtrim($root, '/');
    }

    /** @return list<string> every file this census reads, files then directory members, sorted */
    public function files(): array
    {
        $files = self::FILES;

        foreach (self::DIRECTORIES as $directory) {
            $absolute = $this->root . '/' . $directory;

            if (! is_dir($absolute)) {
                continue;
            }

            foreach ((array) glob($absolute . '/*.php') as $path) {
                $files[] = ltrim(str_replace($this->root, '', (string) $path), '/');
            }
        }

        sort($files);

        return array_values(array_unique($files));
    }

    /**
     * The file's code with comments replaced by their own newlines, via PHP's own tokenizer.
     *
     * NOT A PATTERN, for the reason `Tests\Support\StripsSourceComments` records at length: a
     * lookbehind-guarded pattern read `glob("{$dir}/*.php")` as opening a comment and ate seven
     * real code tokens out of `XSS.php`. The tokenizer knows a slash-star inside a string is part
     * of the string. `ReportSurfaceRawPredicateCensusTest` asserts this agrees with that trait on a
     * real file, so the two cannot drift.
     */
    public function codeOnly(string $relative): string
    {
        if (isset($this->code[$relative])) {
            return $this->code[$relative];
        }

        $path = $this->root . '/' . $relative;
        $source = is_file($path) ? (string) file_get_contents($path) : '';
        $code = '';

        foreach (token_get_all($source) as $token) {
            if (! is_array($token)) {
                $code .= $token;

                continue;
            }

            if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                $code .= str_repeat("\n", substr_count($token[1], "\n"));

                continue;
            }

            $code .= $token[1];
        }

        return $this->code[$relative] = $code;
    }

    /** @return list<array{file: string, line: int, kind: string, table: string, verdict: string, expression: string}> */
    public function sites(): array
    {
        $sites = [];

        foreach ($this->files() as $relative) {
            foreach ($this->sitesIn($relative) as $site) {
                $sites[] = $site;
            }
        }

        return $sites;
    }

    /**
     * THE TWO SITE KINDS THIS CENSUS COUNTS.
     *
     *   `raw`      — a `DB::` statement. Nothing in Laravel can scope one: `EnforcedModelIsolationTest`
     *                proves by execution that `DB::table()` never consults `StoreScope`, so an
     *                explicit predicate written at the site is the only possible control.
     *   `eloquent` — a read of `Product` / `ProductVariant` / `Order` in a report DataTable. Those
     *                models add no predicate for ANY principal (`Product` and `Category` register
     *                `StoreScope` but are absent from `config/tenancy.php`'s `scoped_models`, so
     *                `isActiveFor()` short-circuits; `ProductVariant` registers nothing), so such a
     *                read is exactly as open as a raw statement. Counted only in the DataTable
     *                files, because `AnalyticsTenancyCensus` already owns the controllers.
     *
     * @return list<array{file: string, line: int, kind: string, table: string, verdict: string, expression: string}>
     */
    public function sitesIn(string $relative): array
    {
        $code = $this->codeOnly($relative);
        $lines = explode("\n", $code);
        $regions = $this->assignmentsByMethod($code);
        $isDataTable = str_contains($relative, '/DataTables/');
        $sites = [];

        $raw = '/(?<![\w\\\\$>])(?:\\\\?(?:Illuminate\\\\Support\\\\Facades\\\\)?DB)::(table|select|selectOne|insert|update|delete|statement|unprepared)\s*\(/';
        $eloquent = '/(?<![\w\\\\$>])(Product|ProductVariant|Order|Category|ProductBrand|Store|User)::(\w+)\s*\(/';
        /*
         * AND THE SHAPE A DataTable'S ROW SET IS REALLY WRITTEN IN, WHICH THE STATIC PATTERN ABOVE
         * CANNOT SEE — found by running this census against the pre-repair source and noticing the
         * one defect it did NOT report.
         *
         * yajra injects the model, so `SalesDownloadableProductDataTable::query()` says
         * `$model->newQuery()`: an instance call, with no `Model::` anywhere in it. The four
         * formatter reads were reported and the row set's own predicate — the `getCurrentStore()`
         * that served store 1's report to a storeless operator — was invisible. A census that
         * cannot see its subject reads exactly like one that looked and found nothing, which is the
         * tenancy skill's §7, and here it was measured rather than reasoned about.
         */
        $builder = '/(?<![\w])(?:\$\w+|self|static|\$this)->newQuery\s*\(/';

        foreach ($lines as $index => $line) {
            $matches = [];

            if (preg_match($raw, $line, $matches)) {
                $window = $this->window($lines, $index);
                $sites[] = array_merge([
                    'file' => $relative,
                    'line' => $index + 1,
                    'kind' => 'raw',
                    'table' => $this->tableOf($window, $matches[1]),
                ], $this->verdict($window, $this->regionFor($regions, $index + 1)));

                continue;
            }

            if ($isDataTable && preg_match($eloquent, $line, $matches)) {
                $window = $this->window($lines, $index);
                $sites[] = array_merge([
                    'file' => $relative,
                    'line' => $index + 1,
                    'kind' => 'eloquent',
                    'table' => $matches[1] . '::' . $matches[2],
                ], $this->verdict($window, $this->regionFor($regions, $index + 1)));

                continue;
            }

            if ($isDataTable && preg_match($builder, $line)) {
                $window = $this->window($lines, $index);
                $sites[] = array_merge([
                    'file' => $relative,
                    'line' => $index + 1,
                    'kind' => 'eloquent',
                    'table' => 'newQuery',
                ], $this->verdict($window, $this->regionFor($regions, $index + 1)));
            }
        }

        return $sites;
    }

    /**
     * The statement, as text: this line plus the following ones until every bracket opened on the
     * way is closed AND a `;` has been seen, capped at 60 lines — then any following lines that
     * call a method on the variable this statement assigns to.
     *
     * DEPTH-AWARE RATHER THAN "UP TO THE FIRST `;`", because a closure inside the statement
     * contains its own semicolons. `AnalyticsTenancyCensus` records that exact shape producing a
     * wrong verdict on `StoreInventoryValuation`'s join, and it is the shape `ThemeAnalyticController`'s
     * 45-line url filter has.
     */
    private function window(array $lines, int $start): string
    {
        $depth = 0;
        $text = '';
        $end = $start;

        for ($i = $start; $i < min($start + 60, count($lines)); $i++) {
            $text .= ' ' . $lines[$i];
            $end = $i;
            $depth += substr_count($lines[$i], '(') - substr_count($lines[$i], ')');
            $depth += substr_count($lines[$i], '[') - substr_count($lines[$i], ']');

            if ($depth <= 0 && str_contains($lines[$i], ';')) {
                break;
            }
        }

        /* THE DEFERRED-PREDICATE SHAPE. `$q = DB::table('x');` followed by `$q->where(...);` is
           written throughout this codebase, and without this a site with a principal-derived
           predicate one line below reads as carrying none. Matched as a METHOD CALL on the variable
           at the start of a line, never as "a line mentioning it" — the Eloquent census records
           that looser rule CREDITING a site with another query's predicate, twice. */
        if (preg_match('/^\s*(\$\w+)\s*=/', $lines[$start], $assigned)) {
            $variable = preg_quote($assigned[1], '/');

            for ($i = $end + 1; $i < min($end + 40, count($lines)); $i++) {
                if (preg_match('/^\s*' . $variable . '\s*->/', $lines[$i])) {
                    $text .= ' ' . $lines[$i];

                    continue;
                }

                if (preg_match('/^\s*' . $variable . '\s*=/', $lines[$i])) {
                    /* Reassigned from something other than itself: the window ends. */
                    if (! preg_match('/^\s*' . $variable . '\s*=\s*' . $variable . '\b/', $lines[$i])) {
                        break;
                    }

                    $text .= ' ' . $lines[$i];
                }
            }
        }

        return (string) preg_replace('/\s+/', ' ', $text);
    }

    /** The literal table a `DB::table('x')` names, or the statement kind when it is not a literal. */
    private function tableOf(string $window, string $method): string
    {
        if ($method === 'table' && preg_match('/DB::table\(\s*[\'"]([a-zA-Z0-9_]+)[\'"]\s*\)/', $window, $m)) {
            return $m[1];
        }

        return 'DB::' . $method;
    }

    /**
     * Where this statement's store predicate gets its value.
     *
     * @param  array<string, list<string>>  $assignments
     * @return array{verdict: string, expression: string}
     */
    private function verdict(string $window, array $assignments): array
    {
        $expressions = $this->storePredicateExpressions($window);

        if ($expressions === []) {
            return ['verdict' => 'none', 'expression' => ''];
        }

        $verdicts = [];

        foreach ($expressions as $expression) {
            $verdicts[] = $this->classify($expression, $assignments);
        }

        /* THE WEAKEST LIMB DECIDES. A statement carrying one principal-derived predicate and one
           request-derived predicate is not safe because of the first; the §7 failure "an exemption
           scoped to the methods somebody happened to look at" is the same mistake one level down. */
        $order = ['unknown', 'request', 'principal_column', 'current_store_helper', 'parameter', 'stored_row', 'ownership_checked', 'principal'];

        foreach ($order as $candidate) {
            if (in_array($candidate, $verdicts, true)) {
                return ['verdict' => $candidate, 'expression' => implode(' | ', $expressions)];
            }
        }

        return ['verdict' => 'unknown', 'expression' => implode(' | ', $expressions)];
    }

    /**
     * Every value expression compared against a column whose name ends in `store_id`.
     *
     * KEYED ON THE COLUMN, NOT ON THE WORD. `whereNotNull('store_id')` and `pluck('store_id')` both
     * contain the word and neither is a predicate — that is the exact pair P05-19 records being
     * mis-filed as tenant-aware by the raw inventory. So the match requires a comparison form whose
     * FIRST argument is the column and which has a value argument: `where(`, `whereIn(`,
     * `orWhere(`, `orWhereIn(`, in either letter case. `whereNotNull(` does NOT match, by
     * construction — the optional group between `where` and the parenthesis is `In` and nothing
     * else — and that is the whole point of this method.
     *
     * TWO SPELLINGS IT DOES NOT MATCH, named so neither is mistaken for a clean verdict:
     *
     *   * `whereRaw('store_id = ?')` and a store column written into a `DB::insert` SQL STRING. The
     *     five settings writers in `Api/DashboardController` are the second shape and classify as
     *     `none` for that reason; their disposition in the test says so and records the gate that
     *     really holds them. A census that guessed at raw SQL would be guessing, and this one
     *     prefers a site that has to be read by hand.
     *   * a join's `on('a.store_id', '=', 'b.store_id')`, which is a `whereColumn` and relates two
     *     tables rather than naming a tenant. The join this slice repaired carries its predicate as
     *     a `where` INSIDE the join closure, which IS matched.
     *
     * @return list<string>
     */
    private function storePredicateExpressions(string $window): array
    {
        $found = [];
        $pattern = '/\b(?:or)?[wW]here(?:In)?\s*\(\s*[\'"]([a-zA-Z0-9_.]*store_id)[\'"]\s*,\s*/';
        $offset = 0;

        while (preg_match($pattern, $window, $m, PREG_OFFSET_CAPTURE, $offset)) {
            $valueStart = $m[0][1] + strlen($m[0][0]);
            $expression = $this->argumentAt($window, $valueStart);

            /* `where('store_id', '=', $x)` — the operator form. Skip the operator and read the
               real value, or a three-argument predicate would classify as the literal '='. */
            if (preg_match('/^[\'"](?:=|!=|<>|<|>|<=|>=|like)[\'"]$/i', trim($expression))) {
                $next = strpos($window, ',', $valueStart);
                if ($next !== false) {
                    $expression = $this->argumentAt($window, $next + 1);
                }
            }

            $found[] = trim($expression);
            $offset = $valueStart;
        }

        return $found;
    }

    /** The argument beginning at $start: up to the next top-level `,` or `)`. */
    private function argumentAt(string $window, int $start): string
    {
        $depth = 0;
        $length = strlen($window);

        for ($i = $start; $i < $length; $i++) {
            $character = $window[$i];

            if ($character === '(' || $character === '[') {
                $depth++;

                continue;
            }

            if ($character === ')' || $character === ']') {
                if ($depth === 0) {
                    return substr($window, $start, $i - $start);
                }

                $depth--;

                continue;
            }

            if ($character === ',' && $depth === 0) {
                return substr($window, $start, $i - $start);
            }
        }

        return substr($window, $start);
    }

    /**
     * Classify one value expression.
     *
     * @param  array<string, list<string>>  $assignments
     */
    private function classify(string $expression, array $assignments, int $depth = 0): string
    {
        $normalised = ltrim(trim((string) preg_replace('/^\s*\((?:int|string|float)\)\s*/', '', trim($expression))), '\\');

        foreach (self::PRINCIPAL_EXPRESSIONS as $safe) {
            if ($normalised === ltrim($safe, '\\')) {
                return 'principal';
            }
        }

        if ($normalised === self::CURRENT_STORE_HELPER) {
            return 'current_store_helper';
        }

        foreach (self::REQUEST_TOKENS as $token) {
            if (str_contains($normalised, $token)) {
                return 'request';
            }
        }

        foreach (self::PRINCIPAL_COLUMN_TOKENS as $token) {
            if (str_contains($normalised, $token)) {
                return 'principal_column';
            }
        }

        foreach (self::OWNERSHIP_TOKENS as $token) {
            if (str_contains($normalised, $token)) {
                return 'ownership_checked';
            }
        }

        /* A plain variable: traced through its assignments in this file, one level, so a value
           bound from the safe set counts and a value bound from request input does not. */
        if (preg_match('/^\$\w+$/', $normalised) && $depth < 1) {
            $sources = $assignments[$normalised] ?? [];

            /*
             * A SELF-ASSIGNMENT IS TRANSPARENT, NOT A SOURCE. `TopSellersByOrderCount::compute()`
             * validates its parameter and then writes `$storeId = (int) $storeId;`, which is the
             * same value in a narrower type. Counting that as an unknown source classified both of
             * its reads `unknown` — the right answer by accident (the parameter IS unknown to this
             * census) reached by the wrong route, so it would have become the WRONG answer the
             * moment a real assignment appeared beside it. Dropped here, and a variable whose only
             * sources are itself is a `parameter`, which is what it is.
             */
            $sources = array_values(array_filter(
                $sources,
                fn (string $source): bool => ltrim(trim((string) preg_replace('/^\s*\((?:int|string|float)\)\s*/', '', trim($source))), '\\') !== $normalised
            ));

            if ($sources === []) {
                /* Assigned nowhere in this file, or only from itself: a method parameter or a
                   closure capture. */
                return 'parameter';
            }

            $traced = [];

            foreach ($sources as $source) {
                $traced[] = $this->classify($source, $assignments, $depth + 1);
            }

            $traced = array_values(array_unique($traced));

            foreach (['unknown', 'request', 'principal_column', 'current_store_helper', 'parameter', 'stored_row', 'ownership_checked'] as $candidate) {
                if (in_array($candidate, $traced, true)) {
                    return $candidate;
                }
            }

            return $traced === ['principal'] ? 'principal' : 'unknown';
        }

        /*
         * A column read off a row the file already holds — `$schedule->store_id`, `$store->id`.
         *
         * THE ROW'S OWN PROVENANCE IS THE QUESTION, so the base variable is traced one level. That
         * is not a refinement for its own sake: nine of the `shetabit_visits` reads in the admin
         * API's dashboard say `$store->id`, and `$store` there is
         * `resolveOwnedStore($request->store_id)` — the resolver that ownership-checks a requested
         * id against the caller's own tenant root. Classifying those as "a row from somewhere" would
         * have pointed the next reader at nine sites of remediation work against a gate that is
         * there, which is the exact correction the Eloquent census records making (35 sites moved
         * from `request` to `principal` when it started testing the principal tokens first).
         *
         * Where the base cannot be traced the verdict stays `stored_row` and the site is
         * dispositioned by hand.
         */
        if (preg_match('/^(\$\w+)(->\w+)+$/', $normalised, $base) && $depth < 1) {
            $sources = $assignments[$base[1]] ?? null;

            if ($sources !== null) {
                foreach ($sources as $source) {
                    foreach (self::OWNERSHIP_TOKENS as $token) {
                        if (str_contains($source, $token)) {
                            return 'ownership_checked';
                        }
                    }
                }
            }

            return 'stored_row';
        }

        return 'unknown';
    }

    /**
     * Assignments, GROUPED BY THE METHOD THEY ARE IN — `[firstLine => ['$name' => [source, …]]]`.
     *
     * PER METHOD, AND THAT CORRECTION IS THE WHOLE REASON THIS IS NOT ONE FLAT MAP. The first
     * version collected every assignment in the file, and `ThemeAnalyticController` has a `$storeId`
     * in `index()` AND a parameter of the same name in `getStoreOrderChart()`. Tracing the
     * parameter to the other method's local assignment is a cross-scope confusion that reads as a
     * confident verdict — and in that file it would have CREDITED the chart's reads with a value
     * they never receive. A parameter is `parameter` and its call sites are dispositioned by hand;
     * a verdict invented for it would be the "ownership_checked is per-method, not per-arm" limit
     * the Eloquent census records, one scope smaller.
     *
     * The boundary is the next `function` keyword, nesting ignored: a closure's body is attributed
     * to the method that declares it, which is where its captured variables are bound anyway.
     *
     * AND THE MATCH IS ANCHORED TO THE START OF A LINE, which a DEFAULT PARAMETER VALUE never is.
     * Unanchored, `function f($storeId = null)` matched and `[^;]+;` then ran past the signature
     * into the body, so the traced "source" was a block of unrelated code and the verdict was
     * `unknown` — the right answer by accident, for the wrong reason, which is the shape that
     * silently becomes the wrong answer when the code moves.
     *
     * @return array<int, array<string, list<string>>>
     */
    private function assignmentsByMethod(string $code): array
    {
        $lines = explode("\n", $code);
        $regions = [];
        $current = 1;
        $regions[$current] = [];

        foreach ($lines as $index => $line) {
            /* A NAMED function only. An anonymous `function (…)` is a closure, and its body is
               attributed to the method that declares it -- which is where its captured variables
               are bound anyway. */
            if (preg_match('/\bfunction\s+\w+\s*\(/', $line)) {
                $current = $index + 1;
                $regions[$current] ??= [];
            }

            if (preg_match('/^[ \t]*(\$\w+)\s*=\s*([^;=][^;]*);/', $line, $match)) {
                $regions[$current][$match[1]][] = trim((string) preg_replace('/\s+/', ' ', $match[2]));
            }
        }

        return $regions;
    }

    /**
     * The assignment map of the method containing $line.
     *
     * @param  array<int, array<string, list<string>>>  $regions
     * @return array<string, list<string>>
     */
    private function regionFor(array $regions, int $line): array
    {
        $starts = array_keys($regions);
        sort($starts);
        $chosen = $starts[0] ?? 1;

        foreach ($starts as $start) {
            if ($start <= $line) {
                $chosen = $start;

                continue;
            }

            break;
        }

        return $regions[$chosen] ?? [];
    }
}
