<?php

namespace Tests\Unit\Security;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `P4-F117` — AN EXCEPTION'S MESSAGE MUST NOT REACH AN ADMIN-API RESPONSE BODY.
 * =================================================================================================
 *
 * The finding reads: *"Three `api/admin` commerce handlers concatenate `$e->getMessage()` into the
 * JSON response body — confirmed, uncovered, and **20 sites not 3**."* Re-measured here with a
 * tokenizer rather than a grep: **17** such statements in `Api\DashboardController` and
 * `Api\ApiController`, all seventeen in the former. The finding's correction was right in direction
 * and its own figure is not reproduced, which is why this file measures rather than quotes.
 *
 * What leaked: the message of any `\Exception` the handler caught — a driver string naming a table
 * and a column, a constraint name, a file path, an SQL fragment. The caller is any holder of a
 * merchant token, including an unpermissioned staff member whom the handler would otherwise refuse
 * on its own terms, since a 500 arm runs after the gate.
 *
 * -------------------------------------------------------------------------------------------------
 * **THE SAFE SET IS ENUMERATED, NOT THE DANGEROUS ONE** — `CLAUDE.md` §3: a census hunting for
 * something dangerous is always short by the spelling nobody thought of, and a concatenation census
 * keyed on `'literal' . $var` once reported ONE dynamic raw-SQL site where there were fifteen.
 *
 * So the rule here is inverted and structural: **a statement that calls `->getMessage()` is SAFE
 * only if the statement begins with a logging call.** Anything else is a disclosure candidate **by
 * default** — a concatenation, an array value, `sprintf`, `implode`, a bare variable, a helper
 * nobody has written yet. The statement is found by walking the token stream back to the previous
 * `;`, `{` or `}`, so the shape of the expression inside it is irrelevant.
 *
 * **COMMENTS ARE STRIPPED FIRST**, via the tokenizer's own `T_COMMENT`/`T_DOC_COMMENT` — this
 * docblock contains the literal `->getMessage()` four times while explaining the rule, and
 * `CLAUDE.md` records eight occasions on which prose about a thing satisfied or broke the census
 * that measured it. That stripping is **load-bearing here, not defensive**: without it this file
 * would report itself.
 *
 * **ONE CATCH IN THAT FILE ANSWERED A BODY AND RECORDED NOTHING**, and the census below found it —
 * the test-mail send, which told the merchant *"SMTP configuration"* and the operator nothing at
 * all, so a store whose mail never sends was undiagnosable from either side. It now logs. That is
 * the census earning its keep in the direction nobody asked for: the finding was about what leaves,
 * and the gate found something that never arrived.
 *
 * **NOTHING IS LOST TO THE OPERATOR, and that was checked before the change rather than assumed.**
 * All seventeen sites already logged the exception in the same `catch` — measured, 17 of 17 — so
 * the detail is still in `storage/logs` for whoever may read it, and only the untrusted caller
 * stops seeing it. `test_every_catch_that_answers_a_body_still_logs_its_exception` keeps that true:
 * a later change that strips a message from a body WITHOUT logging it would make the endpoint
 * undiagnosable, which is a worse outcome than the leak.
 *
 * **STATUS CODES AND RESPONSE KEYS ARE UNCHANGED.** Each site keeps its `500`, its `status` and its
 * `data.message`; the two that put the raw message in `data.error` keep that key with the generic
 * sentence, because removing a key is a contract change and `ApiResponser::error()`'s own 200/401
 * hazard makes any status movement on this API a user-visible risk — the shipped Flutter app force
 * clears its session on a 401.
 *
 * THE RESIDUAL IS **ZERO** AND THERE IS NO DECLARED EXEMPTION LIST, deliberately: an empty
 * assertion cannot be satisfied by a stale allowance, and the next site somebody adds reds this
 * file instead of shipping.
 */
final class ApiExceptionMessageEchoTest extends TestCase
{
    /** The two admin/storefront API controllers the finding names. */
    private const FILES = [
        'app/Http/Controllers/Api/DashboardController.php',
        'app/Http/Controllers/Api/ApiController.php',
    ];

    /**
     * Every statement in a file that calls `->getMessage()`, with its line and whether it begins
     * with a logging call.
     *
     * @return list<array{line:int, statement:string, logs:bool}>
     */
    private function getMessageStatements(string $relative): array
    {
        $source = (string) file_get_contents(base_path($relative));

        /* Comments out FIRST — see the class docblock; without this the census reads prose. */
        $tokens = array_values(array_filter(
            token_get_all($source),
            static fn ($t) => ! is_array($t) || ! in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)
        ));

        $found = [];
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if (! is_array($token) || $token[0] !== T_STRING || $token[1] !== 'getMessage') {
                continue;
            }

            $previous = $tokens[$i - 1] ?? null;

            if (! is_array($previous)
                || ! in_array($previous[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)) {
                continue;
            }

            /* Walk back to the start of the enclosing statement. */
            $start = 0;
            for ($j = $i - 1; $j >= 0; $j--) {
                $back = $tokens[$j];
                if (! is_array($back) && in_array($back, [';', '{', '}'], true)) {
                    $start = $j + 1;
                    break;
                }
            }

            $statement = '';
            for ($k = $start; $k < $count; $k++) {
                $forward = $tokens[$k];
                $statement .= is_array($forward) ? $forward[1] : $forward;
                if (! is_array($forward) && $forward === ';') {
                    break;
                }
            }

            $statement = trim((string) preg_replace('/\s+/', ' ', $statement));

            $found[] = [
                'line' => (int) $token[2],
                'statement' => $statement,
                'logs' => (bool) preg_match(
                    '#^(\\\\?(Illuminate\\\\Support\\\\Facades\\\\)?Log::|\\\\?logger\s*\()#',
                    $statement
                ),
            ];
        }

        return $found;
    }

    #[Test]
    public function test_premise_the_census_really_reads_these_controllers(): void
    {
        $total = 0;

        foreach (self::FILES as $file) {
            $this->assertFileExists(base_path($file));
            $total += count($this->getMessageStatements($file));
        }

        $this->assertGreaterThan(20, $total,
            'only ' . $total . ' `->getMessage()` statements were found across the two API '
            . 'controllers, so "none of them answers a body" would be a statement about the walk '
            . 'rather than about the code. The logging sites alone number more than this.');
    }

    #[Test]
    public function test_no_admin_api_handler_puts_an_exception_message_in_a_response_body(): void
    {
        $disclosures = [];

        foreach (self::FILES as $file) {
            foreach ($this->getMessageStatements($file) as $statement) {
                if ($statement['logs']) {
                    continue;
                }

                $disclosures[] = sprintf('%s:%d  %s',
                    basename($file), $statement['line'], substr($statement['statement'], 0, 140));
            }
        }

        $this->assertSame([], $disclosures, sprintf(
            "These statements call `->getMessage()` and do NOT begin with a logging call, so an "
            . "exception's message can reach an API caller — a driver string naming a table and a "
            . "column, a constraint name, a file path, an SQL fragment, to any merchant-token "
            . "holder:\n  %s\n\nLog the exception and answer the caller a sentence that names no "
            . "internals. Keep the status code and every response key exactly as they are: the "
            . "shipped Flutter app force-clears its session on a 401, and `ApiResponser::error()` "
            . "answers 200 by default, so a status change here is user-visible. There is no "
            . "exemption list on purpose.",
            implode("\n  ", $disclosures)));
    }

    /**
     * AND THE DETAIL MUST STILL BE RECORDED SOMEWHERE. Stripping a message from a body without
     * logging it makes the endpoint undiagnosable, which is a worse outcome than the leak and the
     * easy way to satisfy the case above by accident.
     *
     * Measured structurally: every `catch` block in these files that answers a response must
     * contain a logging call. The block is found by brace matching from the `catch`'s own `{`.
     */
    #[Test]
    public function test_every_catch_that_answers_a_body_still_logs_its_exception(): void
    {
        $silent = [];

        foreach (self::FILES as $file) {
            $source = (string) file_get_contents(base_path($file));
            $tokens = array_values(array_filter(
                token_get_all($source),
                static fn ($t) => ! is_array($t) || ! in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)
            ));

            $count = count($tokens);

            for ($i = 0; $i < $count; $i++) {
                $token = $tokens[$i];

                if (! is_array($token) || $token[0] !== T_CATCH) {
                    continue;
                }

                $line = (int) $token[2];

                /* Find the block's opening brace, then its matching close. */
                $open = null;
                for ($j = $i; $j < $count; $j++) {
                    if (! is_array($tokens[$j]) && $tokens[$j] === '{') {
                        $open = $j;
                        break;
                    }
                }

                if ($open === null) {
                    continue;
                }

                $depth = 0;
                $body = '';
                for ($k = $open; $k < $count; $k++) {
                    $forward = $tokens[$k];
                    $text = is_array($forward) ? $forward[1] : $forward;
                    $body .= $text;

                    if (! is_array($forward) && $forward === '{') {
                        $depth++;
                    } elseif (! is_array($forward) && $forward === '}') {
                        $depth--;
                        if ($depth === 0) {
                            break;
                        }
                    }
                }

                $answers = str_contains($body, 'response()->json')
                    || preg_match('#\$this->(error|success)\s*\(#', $body) === 1;

                if (! $answers) {
                    continue;
                }

                /*
                 * A VALIDATION CATCH IS EXEMPT, and the exemption is structural rather than a
                 * name on a list: what it catches is `ValidationException`, whose whole purpose
                 * is to hand the CALLER their own field errors. A validation failure is the
                 * caller's input, not a server fault, and logging every one of them would fill
                 * the log with noise that hides the faults this gate exists to keep visible.
                 *
                 * THIS WAS MEASURED, NOT ASSUMED. The first version of this case had no
                 * exemption and reported ELEVEN sites; ten of them are
                 * `catch (\Illuminate\Validation\ValidationException $e)` arms answering
                 * `$e->errors()`, and the eleventh was a real gap (the test-mail send, which
                 * now logs). A rule that called those ten defects would have taught the next
                 * reader to add ten useless log lines.
                 *
                 * The exemption cannot be abused to hide a server fault: it is keyed on the
                 * caught TYPE, so a `catch (\Exception)` renamed to look like one would not
                 * match, and a genuine `ValidationException` arm cannot reach a driver string
                 * or an SQL fragment in the first place.
                 */
                $catchHead = '';
                for ($h = $i; $h <= $open; $h++) {
                    $forward = $tokens[$h];
                    $catchHead .= is_array($forward) ? $forward[1] : $forward;
                }

                if (str_contains($catchHead, 'ValidationException')) {
                    continue;
                }

                if (preg_match('#(Log::|logger\s*\(|report\s*\()#', $body) !== 1) {
                    $silent[] = basename($file) . ':' . $line;
                }
            }
        }

        $this->assertSame([], $silent, sprintf(
            "These `catch` blocks answer an API response and record NOTHING, so the failure is "
            . "invisible to the operator as well as to the caller:\n  %s\n\nAdd a `Log::error` "
            . "carrying the exception. The point of P4-F117's fix is to move the detail from the "
            . "body to the log, not to delete it.",
            implode("\n  ", $silent)));
    }
}
