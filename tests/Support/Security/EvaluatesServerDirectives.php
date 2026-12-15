<?php

namespace Tests\Support\Security;

/**
 * APPLY THE COMMITTED WEB-SERVER DIRECTIVES THE WAY THE TWO SERVERS DO, so a test can ask
 * "would this path be refused?" without a web server in the process.
 *
 * WHY A SHARED TRAIT AND NOT A THIRD COPY. Three test files now need this question answered
 * (the armed-directive ratchet, the identity-document access proof, and the older conf-level
 * test that predates the owner's arming decision). A copy per file is a copy that drifts: the
 * one that matters here is the `/storage/` NEGATIVE control, because uploads are served as
 * `/storage/uploads/<file>` through the `public/storage` symlink and a deny on `/storage/`
 * wholesale would break every product image. A single evaluator means the negative control is
 * modelled once.
 *
 * THIS IS A MODEL, NOT A MEASUREMENT, and that is stated so the two are never confused. The
 * real servers are driven against a throwaway document root by
 * `tests/Support/Security/bin/verify-document-root-deny-rules.sh`, which is where the
 * executed evidence lives. This trait is what keeps the committed directives from silently
 * changing between those runs.
 *
 * THE SEMANTICS MODELLED, each one the reason a naive string search gets the wrong answer:
 *
 *   - `<FilesMatch "re">` tests the BASENAME, never the path, so `^/storage/...` can never be
 *     written as a FilesMatch and a dump called `x.sql` is caught wherever it sits.
 *   - `RedirectMatch 404 "re"` tests the URL PATH, which is why the directory rules are
 *     RedirectMatch: `<Directory>` is illegal in `.htaccess`.
 *   - nginx `location ~ re` is case-sensitive and `location ~* re` is not; either answering
 *     `return 404` is a refusal.
 *   - A COMMENT IS NOT A DIRECTIVE. Every reader here drops `#` lines first. This project has
 *     been bitten eight times by a census that matched its own explanatory prose, and both
 *     committed files carry long prose that names the very directives being searched for.
 *
 * ONE LIMIT OF THE APACHE MODEL, STATED SO NOBODY READS PAST IT. Real Apache evaluates
 * `<FilesMatch>` against the FINAL filename of the request, after the rewrite — so for a
 * route-shaped URL that does not exist on disk it tests `index.php`, not the URL's last segment.
 * `apacheRefuses()` has no filesystem to consult, so it tests the URL's basename and therefore
 * OVER-predicts refusal for a route whose last segment happens to end in a denied extension.
 * Measured on real Apache 2.4.58: `/shop/x/product/travel.log` is SERVED (200). nginx, whose
 * regex location matches the URI itself, refuses the same URL — the divergence is recorded in
 * `bin/verify-document-root-deny-rules.sh`. Use that script for anything in that shape; this
 * trait is sound for the paths the rules exist to refuse, every one of which is a real file.
 */
trait EvaluatesServerDirectives
{
    /** Non-comment, non-blank, trimmed lines — the file's actual directives. */
    protected function activeDirectiveLines(string $body): array
    {
        $out = [];

        foreach (explode("\n", $body) as $line) {
            if (preg_match('/^\s*#/', $line)) {
                continue;
            }

            $trimmed = trim($line);

            if ($trimmed === '') {
                continue;
            }

            $out[] = $trimmed;
        }

        return $out;
    }

    /** Would these Apache directives refuse this URL path? */
    protected function apacheRefuses(string $path, string $body): bool
    {
        $active = implode("\n", $this->activeDirectiveLines($body));
        $basename = basename($path);

        preg_match_all('/<FilesMatch\s+"([^"]+)"\s*>/', $active, $m);

        foreach ($m[1] as $pattern) {
            if (@preg_match('#' . $pattern . '#', $basename) === 1) {
                return true;
            }
        }

        preg_match_all('/^\s*RedirectMatch\s+404\s+"([^"]+)"/m', $active, $m);

        foreach ($m[1] as $pattern) {
            if (@preg_match('#' . $pattern . '#', $path) === 1) {
                return true;
            }
        }

        // The stock <Files .env> block, an exact basename.
        if (preg_match('/<Files\s+(\S+?)\s*>/', $active, $m) && $basename === trim($m[1], '"\'')) {
            return true;
        }

        return false;
    }

    /** Would these nginx directives refuse this URL path? */
    protected function nginxRefuses(string $path, string $body): bool
    {
        $active = implode("\n", $this->activeDirectiveLines($body));

        if (preg_match_all('/^\s*location\s+(~\*?)\s+(\S+)\s*\{([^}]*)\}/m', $active, $m, PREG_SET_ORDER) === 0) {
            return false;
        }

        foreach ($m as $location) {
            [, $operator, $pattern, $block] = $location;

            if (! str_contains($block, 'return 404') && ! str_contains($block, 'deny all')) {
                continue;
            }

            $modifiers = $operator === '~*' ? 'i' : '';

            if (@preg_match('#' . $pattern . '#' . $modifiers, $path) === 1) {
                return true;
            }
        }

        return false;
    }
}
