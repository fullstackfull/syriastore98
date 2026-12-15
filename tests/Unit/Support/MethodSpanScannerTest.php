<?php

namespace Tests\Unit\Support;

use PHPUnit\Framework\TestCase;
use Tests\Support\ScansPhpMethods;

/**
 * The scanner that lets a census cite a SYMBOL instead of a line must be right before six
 * ratchets are keyed on it.
 * =================================================================================================
 *
 * `methodSpansIn()`, `enclosingMethodAt()` and `siteName()` are what replaces `path:line` in the
 * six line-keyed inventories counted on 2026-12-01. Nothing tested them, and a scanner is the one
 * kind of helper whose defects are invisible downstream: a span that is one line short moves a
 * hit into the neighbouring method and the inventory still reads as a tidy list of symbols, with
 * the wrong symbols in it.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE TWO DIRECTIONS EVERY CONVERSION HAS TO SATISFY, ASSERTED HERE ON THE SCANNER ITSELF
 * -------------------------------------------------------------------------------------------------
 *
 * A line key reddens on an insertion above it and reddens on a change to the thing it names. It is
 * useless in the first direction and useful in the second. A symbol key must therefore be proved
 * BOTH ways, because a key that stops reddening on an insertion AND stops reddening on a real
 * change is strictly worse than the line it replaced:
 *
 *   - `test_a_key_is_unmoved_by_an_insertion_above_it` -- 40 lines of docblock prepended, every
 *     name and statement identical, only the spans shifted. This is the direction the six
 *     inventories failed, SIX times in `EloquentScopeBypassInventoryTest` alone.
 *   - `test_a_key_moves_when_the_statement_it_names_changes` and
 *     `test_a_key_moves_when_the_method_it_names_is_renamed` -- the direction that must survive.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY THE FIXTURES ARE WRITTEN OUTSIDE THE REPOSITORY
 * -------------------------------------------------------------------------------------------------
 *
 * A fixture committed under `app/` would be walked by `applicationFiles()` and so by every census
 * that uses this trait -- a file carrying a deliberate `DB::table()` and a deliberate `truncate()`
 * would be reported as a live site by the very inventories this scanner serves. They are written
 * to the system temp directory, exactly as `StripsSourceCommentsTest` does, which is why the
 * trait resolves an absolute path as given.
 */
class MethodSpanScannerTest extends TestCase
{
    use ScansPhpMethods;

    /** @var list<string> */
    private array $temporary = [];

    protected function tearDown(): void
    {
        foreach ($this->temporary as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        parent::tearDown();
    }

    private function fixture(string $contents): string
    {
        $path = sys_get_temp_dir() . '/mss-' . getmypid() . '-' . uniqid() . '.php';
        file_put_contents($path, $contents);
        $this->temporary[] = $path;

        return $path;
    }

    /**
     * The shape the six inventories actually meet: two raw queries in one method, one in another,
     * a property between them, a `}` on a line of its own, and a one-line method.
     */
    private function subject(string $prologue = '', string $secondStatement = "DB::table('states')->get();"): string
    {
        return <<<PHP
        <?php

        namespace Fixture;

        {$prologue}class Subject
        {
            public const THINGS = ['a', 'b'];

            private array \$held = [];

            public static function city_insert()
            {
                City::truncate();

                DB::table('cities')->insert([]);
            }

            /** A docblock INSIDE the class, between two methods. */
            public function state_insert(): void
            {
                {$secondStatement}
            }

            public function oneLiner(): int { return 1; }

            public function closureHolder(): void
            {
                \$f = function () {
                    DB::table('inside_a_closure')->get();
                };

                \$f();
            }
        }
        PHP;
    }

    /** @return array<string, array{from: int, to: int}> */
    private function spansByName(string $path): array
    {
        $out = [];

        foreach ($this->methodSpansIn($path) as $span) {
            $out[$span['name']] = ['from' => $span['from'], 'to' => $span['to']];
        }

        return $out;
    }

    /**
     * THE DEFECT THE CONVERSION FOUND, AND IT WAS IN THE PRE-EXISTING SCANNER.
     *
     * `"a{$x}b"` tokenises as `T_CURLY_OPEN` -- an ARRAY token whose text is `{` -- followed by
     * the variable and then a PLAIN `}` string token. The brace walk counted `{` only when the
     * token WAS the string `'{'`, so the opener was invisible while its closer was not: depth went
     * straight to zero and the method was reported as ENDING INSIDE A STRING LITERAL. Everything
     * after that point in the file was then windowed from the wrong place, because the outer loop
     * resumes at the reported end.
     *
     * `${x}` has the same shape (`T_DOLLAR_OPEN_CURLY_BRACES`), and so does interpolation inside a
     * double-quoted heredoc.
     *
     * HOW IT WAS FOUND, which is the part worth keeping: not by reading the loop. Converting
     * `SecurityLogInventoryTest` to symbol keys meant resolving 358 log calls to their methods,
     * and SEVEN came back as file-scope code in files that are all classes -- the manual-order total
     * mismatch in `OrderController::store()` among them. A log line cannot be at file scope in a
     * controller, so the scanner was wrong, and the seven were the visible tail of it.
     *
     * THE PRE-EXISTING `methodsIn()` HAD IT TOO, and two censuses have been using it
     * (`DowngradeActorCensusTest`, `DisablePathActorCensusTest`). Its own docblock states the
     * stakes exactly: "a scanner whose windows are wrong is wrong in both directions at once" --
     * over-reporting is harmless and the same mis-windowing equally MISSES a real site by cutting
     * a method in half. That was written about a regex that split on `\n    public function `, as
     * the argument for using the tokeniser instead. The tokeniser was right; the brace walk over
     * its output was not.
     */
    public function test_interpolation_braces_do_not_end_a_method_early(): void
    {
        $path = $this->fixture(<<<'PHP'
        <?php

        class Interpolates
        {
            public function first(string $name): void
            {
                \Log::warning("a {$name} b");

                \Log::warning('the line that used to fall outside this method');
            }

            public function second(): void
            {
                \Log::warning('and this one was windowed from the wrong place');
            }
        }
        PHP);

        $lines = file($path) ?: [];
        $resolved = [];

        foreach ($lines as $index => $line) {
            if (str_contains($line, 'Log::warning')) {
                $resolved[trim($line)] = $this->enclosingMethodAt($path, $index + 1);
            }
        }

        $this->assertSame([
            '\Log::warning("a {$name} b");' => 'first',
            "\\Log::warning('the line that used to fall outside this method');" => 'first',
            "\\Log::warning('and this one was windowed from the wrong place');" => 'second',
        ], $resolved, 'A `{` inside a double-quoted string is T_CURLY_OPEN, an ARRAY token, while '
            . 'its closing `}` is a plain string token. Counting only the plain `{` closes the '
            . 'method at the interpolation and mis-windows everything after it.');
    }

    public function test_a_dollar_brace_variable_does_not_end_a_method_early(): void
    {
        $path = $this->fixture(<<<'PHP'
        <?php

        class DollarBraces
        {
            public function only(): string
            {
                $name = 'x';
                $greeting = "hello ${name}";

                return $greeting . 'tail';
            }
        }
        PHP);

        $spans = $this->spansByName($path);

        $this->assertSame(
            'return $greeting . \'tail\';',
            trim((file($path) ?: [])[$spans['only']['to'] - 2] ?? ''),
            'premise: the fixture\'s last statement is where this test thinks it is'
        );
        $this->assertStringEndsWith(
            '}',
            trim((file($path) ?: [])[$spans['only']['to'] - 1] ?? ''),
            '`${name}` is T_DOLLAR_OPEN_CURLY_BRACES with a plain closing `}`, the same shape as '
            . 'T_CURLY_OPEN, so it must not close the method either.'
        );
    }

    public function test_a_span_runs_from_the_declaration_to_the_closing_brace(): void
    {
        $path = $this->fixture($this->subject());
        $lines = explode("\n", (string) file_get_contents($path));
        $spans = $this->spansByName($path);

        $this->assertSame(
            ['city_insert', 'state_insert', 'oneLiner', 'closureHolder'],
            array_keys($spans),
            'A closure has no name token before its `(` and must not be reported as a method; '
            . 'attributing one to the enclosing method is what the body text already does.'
        );

        foreach ($spans as $name => $span) {
            $this->assertStringContainsString(
                'function ' . $name,
                $lines[$span['from'] - 1] ?? '',
                "{$name}'s span must START on its declaration line, not on its brace."
            );
            // ENDS WITH `}`, not IS `}` -- my first version of this assertion demanded the
            // latter and failed on `oneLiner()`, whose closing brace shares its declaration
            // line. The scanner was right and the assertion was wrong, which is worth leaving
            // recorded: a one-line method is the shape that catches an off-by-one in a newline
            // count, and it is also the shape that catches an over-strict reading of one.
            $this->assertStringEndsWith(
                '}',
                trim($lines[$span['to'] - 1] ?? ''),
                "{$name}'s span must END on the line carrying its closing brace."
            );
        }
    }

    public function test_a_one_line_method_has_a_span_of_one_line(): void
    {
        $spans = $this->spansByName($this->fixture($this->subject()));

        // The off-by-one a newline COUNT is prone to, in the one shape where it is visible.
        $this->assertSame(
            $spans['oneLiner']['from'],
            $spans['oneLiner']['to'],
            'A method whose body is on its declaration line spans exactly one line.'
        );
    }

    public function test_a_line_between_two_methods_belongs_to_neither(): void
    {
        $path = $this->fixture($this->subject());
        $spans = $this->spansByName($path);

        // The class docblock sits between city_insert's `}` and state_insert's declaration.
        $between = $spans['city_insert']['to'] + 1;

        $this->assertLessThan(
            $spans['state_insert']['from'],
            $between,
            'premise: the fixture really does have a line between the two methods'
        );
        $this->assertNull(
            $this->enclosingMethodAt($path, $between),
            'A line outside every method must resolve to null rather than to the nearest one; '
            . 'returning the nearest is how a hit gets attributed to a method that does not '
            . 'contain it, and the inventory still reads as a tidy list of symbols.'
        );
    }

    public function test_a_statement_inside_a_closure_is_attributed_to_the_enclosing_method(): void
    {
        $path = $this->fixture($this->subject());
        $lines = explode("\n", (string) file_get_contents($path));

        $at = 0;

        foreach ($lines as $index => $line) {
            if (str_contains($line, 'inside_a_closure')) {
                $at = $index + 1;
            }
        }

        $this->assertNotSame(0, $at, 'premise: the closure statement is in the fixture');
        $this->assertSame(
            'closureHolder',
            $this->enclosingMethodAt($path, $at),
            'A raw query written inside a closure is still written inside the method that holds '
            . 'the closure, and that is the symbol a reader needs.'
        );
    }

    /** @return list<string> every raw-query site in the fixture, named the way a census names it */
    private function sites(string $path): array
    {
        $named = [];
        $lines = file($path) ?: [];

        foreach ($lines as $index => $line) {
            if (preg_match('/DB::table\s*\(|::\s*truncate\s*\(/', $line)) {
                $named[] = $this->siteName($path, $index + 1, $line);
            }
        }

        return $named;
    }

    public function test_a_site_is_named_by_its_method_and_its_statement(): void
    {
        $path = $this->fixture($this->subject());
        $sites = $this->sites($path);

        $this->assertSame([
            $path . '::city_insert() -> City::truncate();',
            $path . "::city_insert() -> DB::table('cities')->insert([]);",
            $path . "::state_insert() -> DB::table('states')->get();",
            $path . "::closureHolder() -> DB::table('inside_a_closure')->get();",
        ], $sites, 'Two sites in one method must stay two distinct keys. Keying on the method '
            . 'alone would collapse them and quietly loosen the claim to "this method contains at '
            . 'least one", which is the one way a key conversion can lose precision.');
    }

    public function test_a_key_is_unmoved_by_an_insertion_above_it(): void
    {
        $before = $this->fixture($this->subject());

        // Forty lines of docblock above the class -- the exact shape of every one of the six
        // re-pointing notes in EloquentScopeBypassInventoryTest ("+56, +58, +2, +22, +24, +56").
        $prologue = "/**\n" . str_repeat(" * A docblock about something else entirely.\n", 38) . " */\n";
        $after = $this->fixture($this->subject($prologue));

        $this->assertNotSame(
            $this->spansByName($before),
            $this->spansByName($after),
            'premise: the insertion really did move every line in the file. Without this the next '
            . 'assertion passes for a fixture that was never changed.'
        );

        $this->assertSame(
            array_map(fn (string $s) => substr($s, strlen($before)), $this->sites($before)),
            array_map(fn (string $s) => substr($s, strlen($after)), $this->sites($after)),
            'THE WHOLE POINT. Forty lines were inserted above every site and not one key may '
            . 'change. This is the direction `path:line` fails, and it failed in CI six times in '
            . 'one inventory, each time on a construct that had moved and not changed.'
        );
    }

    public function test_a_key_moves_when_the_statement_it_names_changes(): void
    {
        $before = $this->fixture($this->subject());
        $after = $this->fixture($this->subject('', "DB::table('states')->where('store_id', 1)->get();"));

        $strip = fn (string $root) => fn (string $s) => substr($s, strlen($root));

        $this->assertNotSame(
            array_map($strip($before), $this->sites($before)),
            array_map($strip($after), $this->sites($after)),
            'A symbol key that cannot see a predicate being ADDED to the query it names is worse '
            . 'than the line it replaced. The whole value of this inventory is that the statement '
            . 'is part of the key.'
        );
    }

    public function test_a_key_moves_when_the_method_it_names_is_renamed(): void
    {
        $before = $this->fixture($this->subject());

        $renamed = str_replace('function state_insert', 'function province_insert', $this->subject());
        $this->assertStringContainsString('province_insert', $renamed, 'premise: the rename applied');

        $after = $this->fixture($renamed);
        $strip = fn (string $root) => fn (string $s) => substr($s, strlen($root));

        $this->assertNotSame(
            array_map($strip($before), $this->sites($before)),
            array_map($strip($after), $this->sites($after)),
            'A method rename is a real change to where a finding lives and must reach the '
            . 'inventory, exactly as a moved line used to.'
        );
    }

    public function test_a_site_outside_every_method_is_named_rather_than_dropped(): void
    {
        // app/Helper/helper.php is procedural and is one of the files ResidualTenancyExposureTest
        // scans, so file-scope code is a real case rather than a hypothetical one.
        $path = $this->fixture(<<<'PHP'
        <?php

        DB::table('at_file_scope')->get();

        function helper_thing(): void
        {
            DB::table('in_a_function')->get();
        }
        PHP);

        $this->assertSame([
            $path . "::(file scope) -> DB::table('at_file_scope')->get();",
            $path . "::helper_thing() -> DB::table('in_a_function')->get();",
        ], $this->sites($path), 'A site outside every method must still be named. Dropping it '
            . 'would make a census silently stop counting a real file.');
    }
}
