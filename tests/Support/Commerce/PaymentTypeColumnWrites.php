<?php

namespace Tests\Support\Commerce;

/**
 * Every first-party write of a `payment_type` COLUMN, and whether its value can vary with locale.
 * =================================================================================================
 *
 * WHY THIS IS A SAFE-SET CENSUS AND NOT A SEARCH FOR `__(`. CLAUDE.md: *"when a census hunts for
 * something dangerous, enumerate the safe set instead — a list of dangerous spellings is always
 * short by the one nobody thought of."* A search for `__(` here would miss `trans()`,
 * `trans_choice()`, `Lang::get()`, `sprintf(__('%s'), …)`, a first-party helper that translates
 * internally, and whatever the next locale mechanism is called. So SAFE is enumerated instead:
 *
 *   A value expression is SAFE when it contains no function call at all, or only calls from
 *   {@see self::LOCALE_INDEPENDENT_CALLS} — case folding, whitespace trimming and truncation,
 *   none of which can consult a translator. **Everything else is locale-dependent BY DEFAULT.**
 *
 * The same reasoning bounds the SUBJECT, because a census that flags correct code gets its
 * exemption list grown until it asserts nothing. Two shapes are counted, each of which is
 * unambiguously a column write:
 *
 *   A. `$model->payment_type = EXPR;` — a property write. Measured across `app/`, `routes/`,
 *      `database/` and `config/`: every occurrence of this shape is an Eloquent model instance.
 *   B. `'payment_type' => EXPR` appearing inside the ARGUMENT LIST of a model write call
 *      ({@see self::MODEL_WRITE_CALLS}), found by walking parenthesis depth with PHP's own
 *      tokenizer and remembering the callee at each level.
 *
 * Shape B's bound is what keeps three correct constructs out of the census, every one of which a
 * line-based search flags: a DataTable column title (`'payment_type' => ['title' => __('Payment
 * Type')]`), a validation rule (`'payment_type' => 'required'`), and a log context field
 * (`'payment_type' => strtolower(trim($type))`). None of those is a column.
 *
 * COMMENTS ARE STRIPPED WITH THE TOKENIZER, not a pattern — this file's own prose names the shapes
 * it looks for, which is the census-reads-comments trap in the class that warns about it.
 */
final class PaymentTypeColumnWrites
{
    /**
     * Calls a value expression may contain and still be locale-independent.
     *
     * Each one shapes a string it is given and cannot reach a translator: `strtolower`,
     * `strtoupper`, `ucfirst` and `trim` are PHP string functions, and `clip` is
     * `SubscriptionInvoices`' own truncation to the column width.
     */
    private const LOCALE_INDEPENDENT_CALLS = ['strtolower', 'strtoupper', 'ucfirst', 'trim', 'clip'];

    /** The Eloquent and query-builder methods that persist an array of columns. */
    private const MODEL_WRITE_CALLS = [
        'create', 'insert', 'update', 'fill', 'updateOrCreate', 'firstOrCreate',
        'insertGetId', 'forceFill', 'forceCreate', 'insertOrIgnore',
    ];

    /** The first-party trees a column write can live in. */
    private const ROOTS = ['app', 'routes', 'database', 'config'];

    /**
     * @return list<array{file: string, line: int, shape: string, expression: string}>
     */
    public static function localeDependent(string $basePath): array
    {
        $found = [];

        foreach (self::all($basePath) as $write) {
            if (self::isLocaleDependent($write['expression'])) {
                $found[] = $write;
            }
        }

        return $found;
    }

    /**
     * Every `payment_type` column write, locale-dependent or not.
     *
     * Returned as well as the filtered list so a test can assert the census is not vacuous: a
     * scanner that finds nothing reads exactly like a codebase with nothing to find.
     *
     * @return list<array{file: string, line: int, shape: string, expression: string}>
     */
    public static function all(string $basePath): array
    {
        $writes = [];

        foreach (self::files($basePath) as $file) {
            $raw = (string) file_get_contents($file);

            if (! str_contains($raw, 'payment_type')) {
                continue;
            }

            $relative = str_replace(rtrim($basePath, '/') . '/', '', $file);
            $code = self::codeOnly($raw);

            foreach (self::propertyWrites($code, $relative) as $write) {
                $writes[] = $write;
            }

            foreach (self::arrayWrites($code, $relative) as $write) {
                $writes[] = $write;
            }
        }

        usort($writes, static fn ($a, $b) => [$a['file'], $a['line']] <=> [$b['file'], $b['line']]);

        return $writes;
    }

    public static function isLocaleDependent(string $expression): bool
    {
        $tokens = token_get_all('<?php ' . $expression . ';');

        for ($i = 0, $n = count($tokens); $i < $n; $i++) {
            $token = $tokens[$i];

            if (! is_array($token) || $token[0] !== T_STRING) {
                continue;
            }

            $next = self::nextMeaningful($tokens, $i + 1);

            if (($tokens[$next] ?? null) === '(' && ! in_array($token[1], self::LOCALE_INDEPENDENT_CALLS, true)) {
                return true;
            }
        }

        /*
         * A STATIC CALL IS NOT A `T_STRING` FOLLOWED BY `(` — `Lang::get('x')` puts `::` between
         * them, so the loop above steps over it. Named rather than enumerated: any `::` in a value
         * expression is a class reference, and a class constant is the only shape this codebase
         * uses that is certainly locale-independent.
         */
        return (bool) preg_match('/::\s*\w+\s*\(/', $expression);
    }

    /** @return list<array{file: string, line: int, shape: string, expression: string}> */
    private static function propertyWrites(string $code, string $relative): array
    {
        $writes = [];

        foreach (explode("\n", $code) as $index => $line) {
            if (! preg_match('/->\s*payment_type\s*=\s*([^;]+);/', $line, $matches)) {
                continue;
            }

            $writes[] = [
                'file' => $relative,
                'line' => $index + 1,
                'shape' => 'property',
                'expression' => trim($matches[1]),
            ];
        }

        return $writes;
    }

    /** @return list<array{file: string, line: int, shape: string, expression: string}> */
    private static function arrayWrites(string $code, string $relative): array
    {
        $tokens = token_get_all($code);
        $writes = [];
        $depth = 0;
        $calleeAtDepth = [];

        for ($i = 0, $n = count($tokens); $i < $n; $i++) {
            $token = $tokens[$i];

            if ($token === '(') {
                $depth++;
                $calleeAtDepth[$depth] = self::calleeBefore($tokens, $i);

                continue;
            }

            if ($token === ')') {
                unset($calleeAtDepth[$depth]);
                $depth--;

                continue;
            }

            if (! is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING) {
                continue;
            }

            if (trim($token[1], "'\"") !== 'payment_type') {
                continue;
            }

            $arrow = self::nextMeaningful($tokens, $i + 1);

            if (! (is_array($tokens[$arrow] ?? null) && $tokens[$arrow][0] === T_DOUBLE_ARROW)) {
                continue;
            }

            $inModelWrite = false;

            foreach ($calleeAtDepth as $callee) {
                if ($callee !== null && in_array($callee, self::MODEL_WRITE_CALLS, true)) {
                    $inModelWrite = true;
                }
            }

            if (! $inModelWrite) {
                continue;
            }

            $expression = self::valueExpression($tokens, $arrow + 1);

            if ($expression === '') {
                continue;
            }

            $writes[] = [
                'file' => $relative,
                'line' => $token[2],
                'shape' => 'model write array',
                'expression' => $expression,
            ];
        }

        return $writes;
    }

    /** The value between `=>` and the comma that closes this element at the same depth. */
    private static function valueExpression(array $tokens, int $start): string
    {
        $expression = '';
        $depth = 0;

        for ($i = $start, $n = count($tokens); $i < $n; $i++) {
            $token = $tokens[$i];

            if ($token === '(' || $token === '[') {
                $depth++;
            }

            if ($token === ')' || $token === ']') {
                if ($depth === 0) {
                    break;
                }

                $depth--;
            }

            if ($token === ',' && $depth === 0) {
                break;
            }

            $expression .= is_array($token) ? $token[1] : $token;
        }

        return trim($expression);
    }

    private static function calleeBefore(array $tokens, int $parenthesis): ?string
    {
        for ($i = $parenthesis - 1; $i >= 0; $i--) {
            if (is_array($tokens[$i]) && $tokens[$i][0] === T_WHITESPACE) {
                continue;
            }

            return is_array($tokens[$i]) && $tokens[$i][0] === T_STRING ? $tokens[$i][1] : null;
        }

        return null;
    }

    private static function nextMeaningful(array $tokens, int $from): int
    {
        for ($i = $from, $n = count($tokens); $i < $n; $i++) {
            if (is_array($tokens[$i]) && $tokens[$i][0] === T_WHITESPACE) {
                continue;
            }

            return $i;
        }

        return $from;
    }

    /** @return list<string> */
    private static function files(string $basePath): array
    {
        $files = [];

        foreach (self::ROOTS as $root) {
            $directory = rtrim($basePath, '/') . '/' . $root;

            if (! is_dir($directory)) {
                continue;
            }

            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($iterator as $file) {
                if ($file->isFile() && str_ends_with($file->getFilename(), '.php')) {
                    $files[] = $file->getPathname();
                }
            }
        }

        sort($files);

        return $files;
    }

    /** Newlines preserved, so every reported line number is the one in the real file. */
    private static function codeOnly(string $source): string
    {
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

        return $code;
    }
}
