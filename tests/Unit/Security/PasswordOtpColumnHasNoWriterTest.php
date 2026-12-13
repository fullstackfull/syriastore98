<?php

namespace Tests\Unit\Security;

use PHPUnit\Framework\Attributes\Test;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `P01-SEC-13` — NOTHING MAY WRITE A VALUE INTO `customers.password_otp`, BY ANY DOOR.
 * =================================================================================================
 *
 * THE FINDING, AND WHY IT IS CLOSED WITHOUT THE MIGRATION. `customers.password_otp` is declared
 * `$table->integer('password_otp')->nullable()` and no migration alters it, while the reset flow used
 * to write `Hash::make($otp)` -- a 60-character bcrypt hash -- into it. On MySQL that is a silent
 * truncation to an integer; on the suite's SQLite, type affinity stores it whole, which is how the
 * defect survived. The fix taken was NOT to widen the column: both flows now write `null` and keep
 * their state elsewhere (`CustomerPasswordResetService` in the cache, with
 * `password_otp_datetime` still stamped for the five-minute window). The prepared migration under
 * `database/migrations/_sec13_pending/` stays UNAPPLIED, deliberately, and must not be applied: a
 * column nothing writes needs no widening, and `CustomerPasswordOtpSchema` records what it would do.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS FILE EXISTS BESIDE `CustomerPasswordOtpColumnMigrationTest`, WHICH ALREADY ASKS THE
 * QUESTION FOR ONE DOOR.
 *
 * That test asserts `$customer->password_otp = null;` is still in `CustomerLoginController`'s send
 * handler -- one door, by name. That is the shape `P1-SEC-99` had just cost this project three
 * corrections for: `stores.slug` was guarded writer-by-writer, each correction naming "the" writers,
 * and a FOURTH one was found by a census rather than by any of the three documents that stated the
 * set. A per-door assertion cannot see a door nobody listed. So this asks the inverse, over every
 * first-party and vendored file: **every assignment to this column, whatever its shape and wherever
 * it is, assigns exactly `null`.**
 *
 * THE SAFE SET IS THE VALUE, NOT THE SPELLING OF THE WRITE. A list of dangerous values (`Hash::make`,
 * `rand`, `$otp`) is always short by the one nobody thought of; `null` is the only safe value this
 * column may receive, and anything else is a finding by default.
 *
 * `tests/` IS DELIBERATELY NOT SCANNED: `CredentialSinksTest` force-fills the column with
 * `'OTP-HASH-FIXTURE'` to prove it does not ride `toArray()` (P1-SEC-16), which is a correct fixture
 * and would be a false positive here.
 *
 * COMMENTS ARE STRIPPED FIRST. Five of the files that mention this column explain at length what the
 * code used to write into it -- `CustomerLoginController`'s own note quotes
 * `$customer->password_otp = Hash::make((string) $otp)` while recording that the line was removed --
 * so a census over raw source would be broken by prose about the thing it measures. CLAUDE.md records
 * that trap firing eight times, and this file would be the next.
 */
final class PasswordOtpColumnHasNoWriterTest extends TestCase
{
    use StripsSourceComments;

    private const COLUMN = 'password_otp';

    /** A property assignment: `$x->password_otp = <expression>;` */
    private const PROPERTY_WRITE = '/->\s*password_otp\s*=(?!=)([^;]*);/';

    /** An array key: `'password_otp' => <expression>` in a create/update/fill payload. */
    private const ARRAY_WRITE = '/[\'"]password_otp[\'"]\s*=>\s*([^,\]\)]*)/';

    /** @return list<string> every `.php` under `app/` and `packages/workdo/`, relative to the repository root */
    private function files(): array
    {
        $files = [];

        foreach (['app', 'packages/workdo'] as $prefix) {
            $root = base_path($prefix);

            foreach (new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
            ) as $entry) {
                /* `.blade.php` ALSO ENDS IN `.php`, and a template is not PHP source: stripping one
                   leaves nothing, which `StripsSourceComments` refuses outright rather than letting a
                   census read an empty string as "clean" (measured here on
                   packages/workdo/BulkDelete/.../button.blade.php). Templates are excluded by name
                   rather than by catching that refusal, so the refusal keeps meaning what it says. */
                if ($entry->isFile()
                    && $entry->getExtension() === 'php'
                    && ! str_ends_with($entry->getFilename(), '.blade.php')) {
                    $files[] = $prefix . substr($entry->getPathname(), strlen($root));
                }
            }
        }

        sort($files);

        return $files;
    }

    /** @return array<string, list<string>> relative file => the assigned expressions, as written */
    private function writes(): array
    {
        $writes = [];

        foreach ($this->files() as $relative) {
            /* RAW FIRST, STRIPPED SECOND. Reading the raw bytes to decide whether a file is even
               about this column keeps the stripper away from the degenerate files that live in a
               vendored tree -- `BulkDelete/src/routes/api.php` is ENTIRELY a comment, and
               `StripsSourceComments` refuses a file whose stripping removed everything (rightly: a
               census must not read an empty string as "clean"). The raw read can only ADD
               candidates, never hide one, because a file that mentions the column in code mentions
               it in the raw bytes too. */
            if (! str_contains((string) file_get_contents(base_path($relative)), self::COLUMN)) {
                continue;
            }

            $code = $this->sourceWithoutComments($relative);

            foreach ([self::PROPERTY_WRITE, self::ARRAY_WRITE] as $pattern) {
                if (preg_match_all($pattern, $code, $matches) === 0) {
                    continue;
                }

                foreach ($matches[1] as $expression) {
                    $writes[$relative][] = trim($expression);
                }
            }
        }

        return $writes;
    }

    #[Test]
    public function test_the_census_sees_the_writes_it_is_meant_to_judge(): void
    {
        /* PREMISE. A broken regex, a renamed column or a moved handler makes the judgement below
           pass against an empty scan -- the vacuity this project's skill lists as trap 3. */
        $writes = $this->writes();

        $this->assertArrayHasKey('app/Http/Controllers/Customer/Auth/CustomerLoginController.php', $writes,
            'the web OTP send handler no longer writes this column at all, so nothing below is measured');
        $this->assertArrayHasKey('app/Http/Controllers/Api/AuthController.php', $writes,
            'the API reset handlers no longer write this column at all, so nothing below is measured');

        $total = array_sum(array_map('count', $writes));

        $this->assertGreaterThanOrEqual(4, $total,
            "the census found only {$total} assignment(s) to `password_otp`; it used to find five, so "
            . 'either the recognition broke or the handlers changed shape -- read them before relaxing this');
    }

    #[Test]
    public function test_every_writer_of_the_password_otp_column_writes_null(): void
    {
        $offenders = [];

        foreach ($this->writes() as $relative => $expressions) {
            foreach ($expressions as $expression) {
                if (strtolower($expression) === 'null') {
                    continue;
                }

                $offenders[] = $relative . ' -> ' . $expression;
            }
        }

        sort($offenders);

        $this->assertSame([], $offenders, implode("\n", [
            'SOMETHING WRITES A VALUE INTO `customers.password_otp`, WHICH IS AN `integer()` COLUMN.',
            'On MySQL a code or a hash is coerced or truncated there; on the suite\'s SQLite it is',
            'stored whole, so no Feature test will tell you (that divergence is how P01-SEC-13',
            'survived in the first place). And a reset credential in a table column is readable by',
            'every reader of that table, which is the half P1-SEC-16 closed for serialisation only.',
            '',
            'The reset flows keep their state in the cache and stamp `password_otp_datetime` for the',
            'window; write `null` here and put the value where those flows put it. Do NOT apply the',
            'parked migration under database/migrations/_sec13_pending/ to make room for a value --',
            'see App\Support\Database\CustomerPasswordOtpSchema and this file\'s docblock.',
        ]));
    }
}
