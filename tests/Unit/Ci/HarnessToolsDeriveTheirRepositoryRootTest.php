<?php

namespace Tests\Unit\Ci;

use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * `GAP-1433` — NO HARNESS TOOL MAY NAME A CHECKOUT BY ITS ABSOLUTE PATH.
 * =================================================================================================
 *
 * `MerchantScreenAuditIsRunnableFromAWorktreeTest` asserts this property for ONE tool, executably,
 * by driving its preflight. Nobody had asked the same question of the other two hundred. This does.
 *
 * WHY IT MATTERS, measured and not theorised. A tool holding `const REPO = '<one checkout>'` run
 * from a git worktree does not fail: it succeeds against the WRONG TREE. It opens that checkout's
 * dev fixture, executes that checkout's preview-state tool and writes its captures from that
 * checkout's views, while its operator believes they are measuring the branch they are standing in.
 * Two of those tools mutate the shared fixture every other concurrent lane reads. A measurement is
 * only a measurement of the tree it was taken in, and this is the property that makes that true.
 *
 * THE RECOGNITION IS INVERTED, AND THAT IS THE WHOLE DESIGN. The obvious census greps for the one
 * literal somebody already noticed. CLAUDE.md records what that costs five times over: a list of
 * dangerous spellings is always short by the one nobody thought of. Measured here, on the very run
 * that produced this file — grepping the single literal `/home/user/syriastore98` found 81 live
 * sites; enumerating the SAFE set instead found **seven more in four files that the literal grep
 * could not see**, including three Phase 03 probes whose first statement is
 * `require('/home/user/wt/f-return/...')`, a worktree that NO LONGER EXISTS, so each died with
 * MODULE_NOT_FOUND before reaching an assertion. A dead instrument reads, in every report that
 * quotes it, exactly like a live one.
 *
 * So: ANY absolute path under a home-shaped top-level directory is unsafe BY DEFAULT, in any
 * spelling — a quoted literal, a bare shell assignment, a `require()` argument, an `$argv[1] ??`
 * default, a Python `os.path.join` component. The only safe thing is a path DERIVED from the file's
 * own location (`__dirname`, `__DIR__`, `BASH_SOURCE`, `__file__`) or taken from a flag or
 * environment variable at run time. `test_the_recogniser_sees_every_spelling_that_has_escaped_it`
 * drives all five spellings plus five controls over a fixture outside the repository, so the
 * recogniser's own blindness is measured rather than assumed.
 *
 * `/home` ON ITS OWN IS A STOREFRONT ROUTE HERE, not a directory — eight Phase 03 tools list it in
 * a `ROUTES` array — and `getenv('HOME') ?: '/root'` is a legitimate environment fallback, not a
 * checkout. A path therefore counts only with at least one segment BELOW the top-level directory.
 * Both of those were false positives on this census's first pass and are kept as controls.
 *
 * THE DECLARED SET IS FOR PATHS THAT GENUINELY CANNOT BE DERIVED: the Flutter app is a SIBLING
 * repository, so no expression over this repository's own location can find it. Those entries carry
 * a reason and are asserted in BOTH directions — an undeclared path fails, and a declaration that
 * no longer names a live path fails too, because a declaration that outlives its fact is how a
 * grandfather list becomes a licence.
 *
 * This class extends PHPUnit's `TestCase`, not `Tests\TestCase`: it boots no application, opens no
 * database connection and only reads files.
 */
final class HarnessToolsDeriveTheirRepositoryRootTest extends TestCase
{
    use StripsSourceComments;

    /** The trees that hold executable harnesses. */
    private const ROOTS = ['docs/', 'tests/Support/', '.github/scripts/'];

    private const EXTENSIONS = ['.cjs', '.js', '.mjs', '.php', '.sh', '.py'];

    /**
     * Top-level directories under which an absolute path names somebody's checkout rather than a
     * system location. `/tmp`, `/usr`, `/var`, `/etc` and the rest are ordinary and are not listed.
     */
    private const HOME_SHAPED = ['home', 'root', 'Users', 'srv', 'mnt', 'data', 'workspace'];

    /**
     * Paths that cannot be derived from this repository's own location, with the reason.
     *
     * Every entry here is a SIBLING repository or a sibling worktree. Nothing in this map is a path
     * into THIS repository: such a path is always derivable and is therefore always a defect.
     */
    private const DECLARED = [
        'docs/development/phase-1/tools/integrate-checkpoint.sh' => [
            '/home/user/StoreSyria_app98' => 'the Flutter app is a separate repository',
            '/home/user/wt/int' => 'the integration worktree this script creates for the Laravel side',
            '/home/user/wtf/int' => 'the integration worktree this script creates for the Flutter side',
        ],
        'tests/Support/ApiContract/bin/generate-flutter-order-status-handling.php' => [
            '/home/user/StoreSyria_app98' => 'default for $argv[1]; the Flutter app is a separate repository',
        ],
        'tests/Support/ApiContract/bin/generate-flutter-order-transitions.php' => [
            '/home/user/StoreSyria_app98' => 'default for $argv[1]; the Flutter app is a separate repository',
        ],
        'tests/Support/ApiContract/bin/generate-flutter-response-keys-read.php' => [
            '/home/user/StoreSyria_app98' => 'default for $argv[1]; the Flutter app is a separate repository',
        ],
        'tests/Support/ApiContract/bin/verify-flutter-response-keys-copy.php' => [
            '/home/user/StoreSyria_app98' => 'default for $argv[1]; the Flutter app is a separate repository',
        ],
    ];

    private function repositoryRoot(): string
    {
        return dirname(__DIR__, 3);
    }

    /** @return list<string> every harness file under the declared roots */
    private function harnessFiles(): array
    {
        $root = $this->repositoryRoot();
        $found = [];

        foreach (self::ROOTS as $relative) {
            $dir = $root . '/' . $relative;

            if (! is_dir($dir)) {
                continue;
            }

            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($it as $file) {
                if (! $file->isFile()) {
                    continue;
                }

                foreach (self::EXTENSIONS as $ext) {
                    if (str_ends_with($file->getFilename(), $ext)) {
                        $found[] = substr($file->getPathname(), strlen($root) + 1);
                        break;
                    }
                }
            }
        }

        sort($found);

        return $found;
    }

    /**
     * Every checkout-shaped absolute path in a piece of source.
     *
     * Two recognisers, because a shell assignment carries no quotes: a quoted literal of any kind,
     * and a bare `NAME=/abs/path` at the start of a line. A path needs a segment below its
     * top-level directory to count, which is what keeps the `'/home'` route and the `'/root'`
     * environment fallback out.
     *
     * @return list<string>
     */
    private function checkoutPathsIn(string $code): array
    {
        $tops = implode('|', self::HOME_SHAPED);
        $found = [];

        /*
         * THE DELIMITER IS `~`, NOT `#`, AND THE REASON IS WORTH THE LINE. PHP finds a pattern's
         * closing delimiter by scanning from the END of the string, so the `#` inside the bare
         * assignment's character class became the closer and everything after it became modifiers:
         * `preg_match_all()` returned `false` with "Internal error" and left `$bare` NULL. A census
         * whose recogniser silently returns nothing reads exactly like a clean tree, which is this
         * file's own subject arriving in its own instrument. Measured 2026-12-17; the fixture case
         * below is what caught it.
         */
        preg_match_all('~[\'"](/(?:' . $tops . ')/[^\'"\s]+)~', $code, $quoted);
        preg_match_all('~^\s*[A-Za-z_][A-Za-z0-9_]*=(/(?:' . $tops . ')/[^\s;#]+)~m', $code, $bare);

        foreach (array_merge($quoted[1], $bare[1]) as $path) {
            $found[$path] = true;
        }

        return array_keys($found);
    }

    /** The declared path a found one belongs to, or null. */
    private function declaredPrefixFor(string $file, string $path): ?string
    {
        foreach (self::DECLARED[$file] ?? [] as $declared => $_reason) {
            if ($path === $declared || str_starts_with($path, $declared . '/')) {
                return $declared;
            }
        }

        return null;
    }

    public function test_premise_the_harness_trees_are_where_this_file_says_they_are(): void
    {
        foreach (self::ROOTS as $relative) {
            $this->assertDirectoryExists($this->repositoryRoot() . '/' . $relative);
        }

        $files = $this->harnessFiles();

        /*
         * A FLOOR, not an exact count. The point is that the walk reached a real population: a
         * glob that matched nothing would make every assertion below a free pass, and that is the
         * failure mode of a census rather than of the thing it measures.
         */
        $this->assertGreaterThan(200, count($files), 'the harness walk found almost nothing');
    }

    public function test_no_harness_tool_names_a_checkout_by_its_absolute_path(): void
    {
        $undeclared = [];

        foreach ($this->harnessFiles() as $file) {
            foreach ($this->checkoutPathsIn($this->sourceWithoutComments($file)) as $path) {
                if ($this->declaredPrefixFor($file, $path) === null) {
                    $undeclared[] = $file . ' -- ' . $path;
                }
            }
        }

        $this->assertSame([], $undeclared, implode("\n", array_merge(
            ['a harness tool names a checkout by an absolute path. Derive it from the file\'s own',
             'location (__dirname / __DIR__ / BASH_SOURCE / __file__), or take it from a flag.',
             'If it genuinely cannot be derived -- a SIBLING repository -- declare it with a reason:'],
            $undeclared
        )));
    }

    public function test_every_declaration_still_names_a_path_that_is_really_there(): void
    {
        foreach (self::DECLARED as $file => $paths) {
            $this->assertFileExists($this->repositoryRoot() . '/' . $file);

            $code = $this->sourceWithoutComments($file);
            $found = $this->checkoutPathsIn($code);

            foreach ($paths as $declared => $reason) {
                $this->assertNotSame('', trim((string) $reason), $file . ' -- ' . $declared . ': no reason given');

                $matched = array_filter(
                    $found,
                    fn (string $p): bool => $p === $declared || str_starts_with($p, $declared . '/')
                );

                $this->assertNotSame(
                    [],
                    $matched,
                    $file . ' no longer names ' . $declared . ' -- delete the declaration rather than keeping it'
                );
            }
        }
    }

    /**
     * THE RECOGNISER'S OWN BLINDNESS, MEASURED.
     *
     * Five spellings that have each escaped an instrument in this repository, and five controls
     * that must NOT be flagged. The fixture is written outside the repository so the census above
     * can never see it — a fixture inside the tree would satisfy the very ratchet it is testing.
     */
    public function test_the_recogniser_sees_every_spelling_that_has_escaped_it(): void
    {
        $escaped = [
            "const REPO = '/home/user/syriastore98';",
            'LARAVEL=/home/user/syriastore98',
            "const S = require('/home/user/wt/f-return/tests/Support/bin/x.cjs');",
            '$repo = $argv[1] ?? "/home/user/StoreSyria_app98";',
            "GOLD = os.path.join('/home/user/StoreSyria_app98', 'test')",
        ];

        foreach ($escaped as $line) {
            $this->assertNotSame(
                [],
                $this->checkoutPathsIn($line),
                'the recogniser is blind to: ' . $line
            );
        }

        $controls = [
            "const ROUTES = ['/home', '/product-list', '/cart', '/login'];",
            "'HOME' => getenv('HOME') ?: '/root',",
            "const OUT = '/tmp/render-matrix';",
            "execFileSync('/usr/bin/php', ['-r', 'x']);",
            "const REPO = require('path').resolve(__dirname, '../../../..');",
        ];

        foreach ($controls as $line) {
            $this->assertSame(
                [],
                $this->checkoutPathsIn($line),
                'the recogniser wrongly flags: ' . $line
            );
        }
    }

    /**
     * THE SAFE EXPRESSION IS ACTUALLY CORRECT, not merely free of the literal.
     *
     * A sweep can remove every literal and leave a derivation that resolves one directory short,
     * which reads clean in any census over source and is wrong in exactly the way the literal was.
     * Every tool under a `<phase>/tools/` directory sits four levels below the root; the three
     * Phase 03 probes repaired with this change sit five. Both depths are checked by resolving them
     * against this file's own measured root.
     */
    public function test_the_derivation_the_tools_use_resolves_to_this_repository(): void
    {
        $root = $this->repositoryRoot();

        $this->assertSame(
            $root,
            realpath($root . '/docs/development/phase-2.5/tools' . '/../../../..'),
            'a tools-directory harness four levels down does not resolve to the repository root'
        );

        $this->assertSame(
            $root,
            realpath($root . '/docs/development/phase-3/evidence/p03-d03-arabic-typography-2026-12-06' . '/../../../../..'),
            'an evidence-directory probe five levels down does not resolve to the repository root'
        );

        $this->assertFileExists(
            $root . '/docs/development/phase-3/evidence/p03-d03-arabic-typography-2026-12-06'
                . '/../../../../../tests/Support/bin/check-storefront-keyboard-live.cjs',
            'the module those probes require does not resolve to a real file'
        );
    }
}
