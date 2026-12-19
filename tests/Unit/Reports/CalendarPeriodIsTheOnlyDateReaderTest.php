<?php

namespace Tests\Unit\Reports;

use PHPUnit\Framework\TestCase;
use Tests\Support\ScansPhpMethods;

/**
 * GAP-1431. EVERY READ OF A `Date`-KEYED REQUEST VALUE IN `app/` GOES THROUGH `CalendarPeriod`.
 *
 * WHY THIS CENSUS ENUMERATES THE SAFE SET RATHER THAN THE DANGEROUS ONE, in three measured steps,
 * each of which escaped the instrument built for the one before it:
 *
 *  1. The report chart arms parsed `$request->Date` inline with `strtotime()`, which is 1 January
 *     1970 for an absent or unparseable value and a `TypeError` for `Date[]=x`.
 *  2. `chartPeriodWindow()` spelled the same read `(string) $request->Date`. A sweep keyed on the
 *     literal `strtotime($request->Date)` matched it NOWHERE, so it kept both defects while the
 *     five arms around it were repaired.
 *  3. `order_product_reports()` had already been rewritten by an earlier review to
 *     `$request->input('Date')` with an `is_string()` guard -- which closes the 500 and leaves the
 *     1970 window. It therefore escaped the GAP-1431 sweep too, because that sweep's SAFE set was
 *     "the five routes I had listed", which is a dangerous-spellings list in a safe-set costume.
 *     Measured 2026-12-17: `monthList` was `["1-jan"]` with no query and `["17-dec"]` with today
 *     spelled out, while the route answered 200 and rendered ONE table either way.
 *
 * So recognition here is deliberately WIDE and knows no reader-method names: any method call on a
 * `$request`-ish variable with a constant `date` anywhere in its argument list, any `->Date`
 * property fetch, any `$request['Date']`, and the `request('Date')` helper. A spelling nobody
 * thought of is recognised by default and must then prove itself safe, rather than being missed.
 *
 * SAFE means one thing only: the enclosing statement hands the value to
 * `CalendarPeriod::pickedDays()`. Everything else must carry a named disposition below, and each
 * disposition carries its own staleness assertion -- a comment saying "unreachable" is not
 * evidence, so `test_the_unrouted_disposition_is_still_true` re-measures it.
 *
 * The residual this cannot see is a COMPUTED key (`'Da'.'te'`, `ucfirst('date')`). `app/` has 90
 * non-constant-key request reads, all of them ordinary loops over field lists and class constants,
 * so asserting their absence would be noise that had to be relaxed. The window-reading class is
 * covered instead, and the fixture control below pins what the recogniser does and does not see.
 */
class CalendarPeriodIsTheOnlyDateReaderTest extends TestCase
{
    use ScansPhpMethods;

    private const SAFE_CALL = 'CalendarPeriod::pickedDays';

    /**
     * `Class::method` => why this read does not go through `CalendarPeriod`.
     *
     * Every entry needs a case below that re-measures its reason.
     */
    private const DISPOSITIONED = [
        'HomeController::best_selling_brand_chart' =>
            'UNROUTED. Four `$request->Date` reads carrying the same arithmetic the report arms '
            .'carried, in a handler NO route declares -- so it is unreachable and repairing it '
            .'would be a change no request can exercise. If it is ever routed, '
            .'test_the_unrouted_disposition_is_still_true fails and this entry must go.',
    ];

    public function test_every_date_keyed_request_read_goes_through_calendar_period(): void
    {
        $offenders = [];

        foreach ($this->dateKeyedRequestReads() as $site => $read) {
            if (str_contains($read['statement'], self::SAFE_CALL)) {
                continue;
            }

            $method = $read['method'];

            if ($method !== null && array_key_exists($method, self::DISPOSITIONED)) {
                continue;
            }

            $offenders[$site] = ($method ?? '(no enclosing method)').' -- '.$read['text'];
        }

        $this->assertSame([], $offenders, sprintf(
            "A `Date`-keyed request value is read without going through `%s()`.\n\n%s\n\n"
            ."Each of these computes a report window from request bytes on its own. `strtotime('')` "
            ."is `false` and `date('Y-m-d', false)` is 1 January 1970, while the card above it is "
            ."labelled with today's date -- so the screen names a day its figures do not cover. Hand "
            ."the raw value to `%s()` (it degrades to today, keeps a one-day window for a single "
            ."date and refuses a malformed range) or add a disposition to self::DISPOSITIONED with "
            ."a case that re-measures its reason.",
            self::SAFE_CALL,
            implode("\n", array_map(
                static fn (string $s, string $w): string => '  '.$s.'  '.$w,
                array_keys($offenders),
                $offenders
            )),
            self::SAFE_CALL
        ));
    }

    /**
     * THE DISPOSITION'S REASON, RE-MEASURED. `best_selling_brand_chart` is excused for being
     * unreachable, and nothing but this case stops that from quietly stopping being true: a route
     * added to `routes/web.php` would make four 1970-window reads live again with the census still
     * green, which is exactly the shape of a comment that outlived its fact.
     */
    public function test_the_unrouted_disposition_is_still_true(): void
    {
        $routes = '';
        foreach (['routes/web.php', 'routes/api.php'] as $file) {
            $routes .= (string) file_get_contents($this->repositoryRoot().'/'.$file);
        }

        $this->assertStringNotContainsString('best_selling_brand_chart', $routes,
            'HomeController::best_selling_brand_chart is now declared by a route, so its '
            .'disposition in self::DISPOSITIONED ("UNROUTED") is false. Its four `$request->Date` '
            .'reads compute a 1 January 1970 window under a card labelled with today. Rewire them '
            .'through CalendarPeriod::pickedDays() and delete the disposition.');

        /* PREMISE: the handler really does hold the reads the disposition excuses -- otherwise this
           case would pass against a handler that had already been fixed or deleted, and the
           disposition would be excusing nothing. */
        $reads = $this->dateKeyedRequestReads();
        $inThatMethod = array_filter(
            $reads,
            static fn (array $r): bool =>
                $r['method'] === 'HomeController::best_selling_brand_chart'
        );

        $this->assertCount(4, $inThatMethod,
            'PREMISE: the disposition excuses four `Date` reads in best_selling_brand_chart and the '
            .'scanner found '.count($inThatMethod).'. If the handler was fixed or removed, delete '
            .'the disposition; if reads were added, re-read the handler before widening it.');
    }

    /**
     * THE FIXTURE CONTROL. A census is only as good as what it RECOGNISES, and the three escapes in
     * this class's docblock were all recognition failures rather than classification ones. So every
     * spelling that has actually escaped an instrument here is driven against the recogniser, plus
     * four controls that must NOT be reported.
     *
     * The fixture is written outside the repository on purpose: a file under `app/` would be
     * scanned by this census and by every other one that walks `app/`.
     */
    public function test_the_recogniser_sees_every_spelling_that_has_escaped_an_instrument(): void
    {
        $fixture = sys_get_temp_dir().'/gap1431-recogniser-'.getmypid().'.php';

        file_put_contents($fixture, <<<'FIXTURE'
<?php
class Fixture
{
    public function escapedTheCensus($request)
    {
        $a = strtotime($request->Date);               // step 1: the bare property
        $b = (string) $request->Date;                 // step 2: the cast that matched no grep
        $c = $request->input('Date');                 // step 3: already-hardened, still 1970
        $d = $request->query('date');                 // a different case
        $e = $request->only(['Date', 'other']);       // not the first argument
        $f = request('Date');                         // the helper
        $g = $request->newReaderNobodyThoughtOf('Date');
        return [$a, $b, $c, $d, $e, $f, $g];
    }

    public function isAlreadySafe($request)
    {
        $w = \App\Support\Reports\CalendarPeriod::pickedDays($request->input('Date'));
        return $w;
    }

    public function isNotADateReadAtAll($request)
    {
        $v = $request->validate(['order_date' => 'date']);   // a VALIDATION RULE, not a key
        $t = $request->input('start_date');                  // a different key
        $u = new \DateTime('now');                           // a class whose name contains Date
        return [$v, $t, $u];
    }
}
FIXTURE);

        try {
            $reads = $this->readsIn($fixture);
            $unsafe = array_filter(
                $reads,
                fn (array $r): bool => ! str_contains($r['statement'], self::SAFE_CALL)
            );

            $this->assertCount(7, $unsafe, sprintf(
                "the recogniser saw %d of the 7 escaped spellings, not 7:\n%s",
                count($unsafe),
                implode("\n", array_map(
                    static fn (string $s, array $r): string => '  '.$s.'  '.$r['text'],
                    array_keys($unsafe),
                    $unsafe
                ))
            ));

            $safe = array_filter(
                $reads,
                fn (array $r): bool => str_contains($r['statement'], self::SAFE_CALL)
            );
            $this->assertCount(1, $safe,
                'the recogniser must see the SAFE shape too and classify it safe, not miss it -- a '
                .'recogniser that cannot see a read cannot report it either way.');

            /* The three controls: a validation RULE spelled `date`, a different key, and a class
               whose name merely contains `Date`. A census that flags these is noise, and noise is
               what gets a census relaxed. */
            foreach ($reads as $site => $read) {
                $this->assertStringNotContainsString('order_date', $read['text'],
                    'a validation rule `=> \'date\'` was recognised as a request key: '.$site);
                $this->assertStringNotContainsString('start_date', $read['text'],
                    'a different key was recognised as `date`: '.$site);
                $this->assertStringNotContainsString('DateTime', $read['text'],
                    'a class name containing Date was recognised as a request key: '.$site);
            }
        } finally {
            @unlink($fixture);
        }
    }

    // ------------------------------------------------------------------ the recogniser

    /** @return array<string, array{method: ?string, text: string, statement: string}> */
    private function dateKeyedRequestReads(): array
    {
        $all = [];

        foreach ($this->applicationFiles() as $relative) {
            foreach ($this->readsIn($this->repositoryRoot().'/'.$relative) as $site => $read) {
                $line = (int) substr($site, strrpos($site, ':') + 1);
                /* `enclosingMethodAt()` answers the BARE method name -- measured, not assumed;
                   the class comes from the path, so a disposition key is `Class::method` and two
                   classes that share a method name stay two different keys. */
                $bare = $this->enclosingMethodAt($relative, $line);
                $read['method'] = $bare === null
                    ? null
                    : basename($relative, '.php').'::'.$bare;
                $all[$relative.':'.$line] = $read;
            }
        }

        return $all;
    }

    /**
     * Every `date`-keyed request read in one file, with the statement that encloses it.
     *
     * @return array<string, array{method: ?string, text: string, statement: string}>
     */
    private function readsIn(string $absolutePath): array
    {
        $tokens = array_values(array_filter(
            token_get_all((string) file_get_contents($absolutePath)),
            static fn ($t): bool => ! (is_array($t)
                && in_array($t[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true))
        ));

        $text = static fn ($t): string => is_array($t) ? $t[1] : $t;
        /*
         * A CONSTANT `date` AFTER `=>` IS A VALIDATION RULE, NOT A KEY -- and the fixture control
         * below is what found it. `$request->validate(['order_date' => 'date'])` put FOUR files on
         * this census's offender list on its first run, which is this repository's census-reads-
         * its-own-subject hazard arriving inside the instrument: Laravel spells a date RULE with
         * the same four characters as the request key. A request key is never written to the right
         * of `=>` in a reader call, while `merge(['Date' => $x])` writes it to the LEFT, so the
         * POSITION is the discriminator and no rule name has to be enumerated -- which is the same
         * inversion as the census itself, one level down.
         */
        $isDate = static fn ($t, $before): bool => is_array($t)
            && $t[0] === T_CONSTANT_ENCAPSED_STRING
            && strtolower(trim($t[1], "'\"")) === 'date'
            && ! (is_array($before) && $before[0] === T_DOUBLE_ARROW);

        $found = [];
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            $line = null;

            /* `request('Date')` -- the helper, which has no `$request` variable to key on. */
            if (is_array($token) && $token[0] === T_STRING && strtolower($token[1]) === 'request'
                && $text($tokens[$i + 1] ?? '') === '('
                && $isDate($tokens[$i + 2] ?? null, $tokens[$i + 1] ?? null)) {
                $line = $token[2];
            }

            /* Anything reached off a `$request`-ish variable. */
            if ($line === null
                && is_array($token) && $token[0] === T_OBJECT_OPERATOR
                && is_array($tokens[$i - 1] ?? null) && $tokens[$i - 1][0] === T_VARIABLE
                && stripos($tokens[$i - 1][1], 'request') !== false) {
                $name = $tokens[$i + 1] ?? null;

                if (is_array($name) && $name[0] === T_STRING) {
                    if ($text($tokens[$i + 2] ?? '') !== '(') {
                        /* a property fetch: `$request->Date` */
                        if (strtolower($name[1]) === 'date') {
                            $line = $name[2];
                        }
                    } else {
                        /*
                         * A call: scan its WHOLE argument list, whatever the method is called --
                         * but only to DEPTH 2, which is the second half of the rule-versus-key
                         * discriminator and the half the `=>` test alone did not cover.
                         *
                         * `'from_date' => ['nullable', 'date']` puts the RULE at depth 3 after a
                         * comma, so no `=>` sits before it and the first fix read it as a key:
                         * four more files on the offender list, in `DashboardController::OrderList`
                         * and three `KycVerificationController` handlers, none of which reads a
                         * `Date` request value at all. A request key is written directly in the
                         * array handed to the reader -- `input('Date')` at depth 1,
                         * `only(['Date'])` and `merge(['Date' => $x])` at depth 2 -- while a value
                         * array is deeper by construction. So the two tests together are
                         * structural, and still name no rule.
                         */
                        for ($j = $i + 3, $depth = 1; $j < $count && $depth > 0; $j++) {
                            $t = $text($tokens[$j]);
                            if ($t === '(' || $t === '[') { $depth++; continue; }
                            if ($t === ')' || $t === ']') { $depth--; continue; }
                            if ($depth <= 2 && $isDate($tokens[$j], $tokens[$j - 1] ?? null)) {
                                $line = $tokens[$j][2];
                                break;
                            }
                        }
                    }
                }
            }

            /* `$request['Date']` */
            if ($line === null
                && is_array($token) && $token[0] === T_VARIABLE
                && stripos($token[1], 'request') !== false
                && $text($tokens[$i + 1] ?? '') === '['
                && $isDate($tokens[$i + 2] ?? null, $tokens[$i + 1] ?? null)) {
                $line = $token[2];
            }

            if ($line === null) {
                continue;
            }

            $found[$absolutePath.':'.$line] = [
                'method' => null,
                'text' => $this->statementAround($tokens, $i, $text, 90),
                'statement' => $this->statementAround($tokens, $i, $text, 4000),
            ];
        }

        return $found;
    }

    /**
     * The statement holding token `$at`: back to the nearest `;`, `{` or `}`, forward to the
     * nearest `;`. A multi-line call therefore yields the whole call, which is what makes
     * `CalendarPeriod::pickedDays(...)` visible when the read sits in a nested argument.
     *
     * @param  list<array{0:int,1:string,2:int}|string>  $tokens
     */
    private function statementAround(array $tokens, int $at, callable $text, int $limit): string
    {
        $start = 0;
        for ($i = $at; $i >= 0; $i--) {
            if (in_array($text($tokens[$i]), [';', '{', '}'], true)) { $start = $i + 1; break; }
        }

        $out = '';
        for ($i = $start, $n = count($tokens); $i < $n; $i++) {
            $out .= $text($tokens[$i]);
            if ($text($tokens[$i]) === ';' || strlen($out) > $limit) { break; }
        }

        return trim(preg_replace('/\s+/', ' ', $out) ?? '');
    }
}
