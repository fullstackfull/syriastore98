<?php

namespace Tests\Support;

/**
 * WHICH FIRST-PARTY FILES REACH A STORE AT ALL — AS A SAFE SET, NOT AS A LIST OF SPELLINGS.
 * =================================================================================================
 *
 * A census that hunts for something dangerous is always short by the one spelling nobody thought
 * of. CLAUDE.md states the inversion and the measurements behind it: a concatenation census keyed on
 * `'literal' . $var` was blind to `sprintf`, `implode` and a bare variable, and *"reported ONE
 * dynamic raw-SQL site where there are FIFTEEN — after a live cross-tenant injection had already
 * been found among them"*. The rule is *"when a census hunts for something dangerous, enumerate the
 * SAFE SET instead"*.
 *
 * **THE CENSUS THIS REPLACES HAD BOTH FAILURES AT ONCE, AND ONE OF ITS BLIND SPOTS WAS ALREADY
 * OCCUPIED.** `TargetedAnnouncementReachesOneReaderPerClientTest` asked whether any file *"reads the
 * announcement table"* by searching `app/` and `routes/` for the literal
 * `platform_maintenance_announcements` or `PlatformMaintenanceAnnouncement::`. Measured 2026-12-02:
 *
 *   - **`resources/views/` was not scanned, and the banner reader lives there.**
 *     `components/ss/maintenance-notice.blade.php` calls `MaintenanceAnnouncements::live()` inside
 *     `@php`. "A reader can be a view" was not hypothetical in that very feature — it was one of the
 *     three doors the test's own docblock enumerates — and a second Blade file doing the same was
 *     invisible.
 *   - **A reader through the READER CLASS was invisible, which is the shape that leaks.**
 *     `MaintenanceAnnouncements::all()` has no gate of its own, returns drafts, and returns
 *     `audience_type`, `audience_key` and `audience_is_recognised`. One new caller is a `J45` and a
 *     `J47` breach in a single call — and the calling file never names the table or the model, so
 *     nothing saw it. The old census would catch a new QUERY and not a new CALLER, and the caller is
 *     the shape that leaks the audience.
 *   - **The recognition missed call shapes**: `PlatformMaintenanceAnnouncement::class` matched;
 *     `(new PlatformMaintenanceAnnouncement)->newQuery()`, an injected model and a relationship
 *     traversal did not.
 *
 * -------------------------------------------------------------------------------------------------
 * SO THE QUESTION ASKED HERE IS THE INVERSE ONE: **which files mention the store's names at all.**
 *
 * A file is recognised by ANY word-boundary mention of any symbol that names the store — the table,
 * the model, the reader classes — in its CODE, comments stripped. Not by a call shape, so `use`,
 * `new`, a type-hint, a relationship and a static call all count equally and an unthought-of shape
 * is caught by default. Every such file must be DECLARED by its caller, and the comparison runs in
 * both directions: an undeclared file fails, and a declared file that no longer touches the store
 * fails too, so a removed reader cannot leave its licence behind.
 *
 * `touchesFor()` additionally returns the `Class::member` pairs each file names, so a caller can
 * declare WHAT a file may ask as well as THAT it may ask — which is how a new
 * `MaintenanceAnnouncements::all()` inside an already-declared merchant file is caught.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS CANNOT DO, STATED RATHER THAN LEFT TO BE DISCOVERED.
 *
 * Inside an ALREADY-DECLARED file it sees names, not semantics: a declared file that already
 * mentions the model and then adds `(new TheModel)->newQuery()` changes no token and stays green.
 * That axis is closed by a different control rather than by a wider pattern — the caller asserts
 * that every PUBLIC way into the reader class is classified, so a new entry point is red until
 * somebody says whether it filters the audience. The population it leaves to a human is small and
 * bounded: the declared files, all of which are in the diff that declared them.
 *
 * AND A NAME CAN BE WRITTEN SO THAT IT IS NOT A NAME: a new file whose table literal is assembled
 * (`'platform_' . 'maintenance_announcements'`) carries no matching token. That is an evasion rather
 * than an accident -- unlike the three holes this replaced, which were all things somebody wrote in
 * the obvious way and nobody saw -- and it is recorded here because a census that does not say what
 * it cannot see gets quoted as if it saw everything.
 *
 * It also reads only first-party trees. A vendored module reaching the table would not be seen here,
 * and `packages/workdo/` is not editable by this project anyway.
 */
trait ScansDeclaredStoreReaders
{
    use StripsSourceComments;

    /** The first-party trees a reader can live in. `resources/views` is here because one does. */
    protected const READER_TREES = ['app', 'routes', 'resources/views'];

    /**
     * Every file in the trees whose CODE mentions one of the symbols, with what it names.
     *
     * The value is a sorted list of tokens: the bare symbol for ANY mention — which is what makes
     * the recognition shape-independent — plus one `Symbol::member` token for each static member it
     * names. Both, never one or the other: emitting the members alone would let a file that already
     * names a member add a `new`, an `instanceof` or an injected instance without changing a token.
     *
     * THE RAW FILE IS PRE-FILTERED BEFORE THE COMMENTS ARE STRIPPED, and that is safe in the one
     * direction that matters: stripping only ever REMOVES text, so a file whose raw bytes hold no
     * symbol cannot hold one afterwards. It keeps a 1,500-file scan to the dozen files that are
     * actually candidates — and the stripping itself is what stops this census being satisfied by
     * prose about its own subject, which CLAUDE.md records happening eight times in this repository.
     *
     * @param  array<int, string>  $symbols  the names that reach the store
     * @param  array<int, string>|null  $trees
     * @return array<string, list<string>>  relative path => sorted tokens
     */
    protected function touchesFor(array $symbols, ?array $trees = null): array
    {
        $found = [];

        foreach ($trees ?? self::READER_TREES as $tree) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(
                    $this->readerTreeRoot() . '/' . $tree,
                    \FilesystemIterator::SKIP_DOTS
                )
            );

            foreach ($files as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }

                $raw = (string) file_get_contents($file->getPathname());
                $candidate = false;

                foreach ($symbols as $symbol) {
                    if (str_contains($raw, $symbol)) {
                        $candidate = true;

                        break;
                    }
                }

                if (! $candidate) {
                    continue;
                }

                $relative = ltrim(str_replace($this->readerTreeRoot(), '', $file->getPathname()), '/');
                $tokens = $this->tokensIn($this->sourceWithoutComments($relative), $symbols);

                if ($tokens !== []) {
                    $found[$relative] = $tokens;
                }
            }
        }

        ksort($found);

        return $found;
    }

    /**
     * The tokens one file's code carries for these symbols.
     *
     * `\b` AT BOTH ENDS, so `ReleaseNotes` does not match inside `PlatformReleaseNotesController`
     * and `PlatformReleaseNote` does not match inside `PlatformReleaseNotes`. Measured: without the
     * trailing boundary the first draft of this scanner reported `routes/web.php` as a release-notes
     * reader, on two controller class names, which would have put a false row in a safe set — the
     * failure mode that matters most here, because a false row is a licence.
     *
     * @param  array<int, string>  $symbols
     * @return list<string>
     */
    protected function tokensIn(string $code, array $symbols): array
    {
        $tokens = [];

        foreach ($symbols as $symbol) {
            $word = '/\b' . preg_quote($symbol, '/') . '\b/';

            if (preg_match($word, $code) !== 1) {
                continue;
            }

            $tokens[] = $symbol;

            preg_match_all(
                '/\b' . preg_quote($symbol, '/') . '\s*::\s*([A-Za-z_][A-Za-z0-9_]*)/',
                $code,
                $members
            );

            foreach ($members[1] as $member) {
                $tokens[] = $symbol . '::' . $member;
            }
        }

        $tokens = array_values(array_unique($tokens));
        sort($tokens);

        return $tokens;
    }

    /**
     * The repository root, computed rather than resolved through the container.
     *
     * `StripsSourceComments` records why: this kind of helper is used from plain `TestCase` tests as
     * well as booted ones, and `base_path()` fatals in the former — a fatal that hid for weeks
     * because running the whole suite leaves an application bound from an earlier test.
     */
    protected function readerTreeRoot(): string
    {
        return dirname(__DIR__, 2);
    }
}
