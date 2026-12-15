<?php

namespace Tests\Support\Ui;

/**
 * WHICH STYLESHEETS THE MERCHANT ADMIN ACTUALLY LOADS, AND THEREFORE WHICH CLASSES ARE REAL.
 * =================================================================================================
 *
 * ONE DECISION POINT, DELIBERATELY. Two view tests needed the same question answered — "is this
 * Bootstrap 3/4 class name dead?" — and a rule expressed in two places, each covering for the
 * other, is the shape a sibling lane measured a surviving mutation on. So the census lives here and
 * both callers ask it.
 *
 * AND IT HAD TO BE THE LOADED SET RATHER THAN A SHEET SOMEBODY NAMED. The first version of this
 * question was asked of `public/assets/css/style.css` alone, which answered "`text-right` has zero
 * declarations" — true, and narrower than the claim it was supporting. Asked of every `.css` file
 * under `public/`, the same class answers ONE declaration, in
 * `public/assets/css/app.css`. That file is linked by NO view in the tree, so the class really is
 * dead in the shipped admin — but the two answers look identical in a test report and only one of
 * them is the question. The same hazard as the Tailwind build CLAUDE.md records: installed, never
 * loaded.
 *
 * THE SHEET LIST IS DERIVED FROM THE LAYOUT, NOT WRITTEN DOWN HERE. A list of filenames in a test
 * goes stale the first time the layout adds a sheet, and it would go stale SILENTLY — the census
 * would keep answering about yesterday's sheets. `sheets()` reads every `asset('…css')` out of
 * `resources/views/layouts/app.blade.php` and resolves it under `public/`, so a sheet added to the
 * layout joins the census with no edit here, and a sheet removed leaves it.
 */
trait LoadedAdminStylesheets
{
    private const ADMIN_LAYOUT = 'resources/views/layouts/app.blade.php';

    /**
     * `tests/Support/Ui` is three levels below the repository root, and the first draft of this
     * method said two — which resolved to `tests/`, found no layout, and would have made every
     * census answer "this class is dead" for every class. Nothing caught it because nothing used
     * the trait yet, so each caller asserts the premise (`loadedAdminStylesheets()` is non-empty
     * and contains the main sheet) before it trusts an answer.
     */
    private function repositoryRoot(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * Absolute paths of the stylesheets the admin layout links, in no particular order.
     *
     * @return list<string>
     */
    protected function loadedAdminStylesheets(): array
    {
        $layout = (string) file_get_contents($this->repositoryRoot() . '/' . self::ADMIN_LAYOUT);

        preg_match_all('/asset\(\s*[\'"]([^\'"]+\.css)[\'"]/', $layout, $m);

        $paths = [];
        foreach (array_unique($m[1]) as $href) {
            /* The layout writes some of these with a leading slash and one with a `public/`
               prefix, so both are normalised rather than assumed away. */
            $rel = ltrim($href, '/');
            $rel = str_starts_with($rel, 'public/') ? substr($rel, strlen('public/')) : $rel;

            $full = $this->repositoryRoot() . '/public/' . $rel;

            if (is_file($full)) {
                $paths[$full] = true;
            }
        }

        return array_keys($paths);
    }

    /**
     * The loaded stylesheets that declare `.$class` as a selector, as repository-relative paths.
     *
     * The pattern requires a selector boundary after the name, so `.pr-4` does not match `.pr-40`
     * and `.text-left` does not match `.text-left-something`. Comments are stripped first, because
     * a stylesheet in this repository records its own history in prose and several of those notes
     * quote the class they replaced — the census-reads-comments trap, in the file whose job is to
     * answer whether a class exists.
     *
     * @return list<string>
     */
    protected function loadedSheetsDeclaring(string $class): array
    {
        $found = [];

        foreach ($this->loadedAdminStylesheets() as $path) {
            $css = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents($path));

            if (preg_match('/\.' . preg_quote($class, '/') . '(?=[\s,:{.>+~\[]|$)/m', $css) === 1) {
                $found[] = str_replace($this->repositoryRoot() . '/', '', $path);
            }
        }

        sort($found);

        return $found;
    }
}
