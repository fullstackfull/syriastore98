#!/usr/bin/env python3
"""Mutation battery for the P03-MP-01 / GAP-117 merchant visibility panel (lane s-front).

Each entry breaks ONE thing the panel claims and names the case that must redden. Blade files are
restored with their mtime and `view:clear` is run, per CLAUDE.md: compiled Blades are a third cache
and recompile only when the source mtime is NEWER, so a careless restore renders the mutated copy.
"""
import os, subprocess

# `bin` -> `Support` -> `tests` -> the repository root. THIS LINE USED TO BE THE ABSOLUTE
# PATH OF A WORKTREE THAT NO LONGER EXISTS (/home/user/wt/s-front), which made this harness
# unrunnable anywhere -- a dead instrument of the class CLAUDE.md section 3 records for the
# MySQL roster, where four harnesses printed a skip against a running server and a reader
# concluded the container had none. Repaired 2026-12-16; no assertion changed.
ROOT = os.path.abspath(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', '..'))

PANEL = 'tests/Feature/Settings/StorefrontVisibilityPanelTest.php'
CONTENTS = 'tests/Feature/Storefront/StorefrontSitemapContentsTest.php'

MUTATIONS = [
    ('the panel is not included at all', 'resources/views/setting/seo_setting.blade.php',
     "        @include('setting.partials.storefront_visibility')",
     "        {{-- mutated: include removed --}}",
     PANEL, 'sitemap_address'),

    ('the controller stops passing the summary', 'app/Http/Controllers/SettingController.php',
     "                $view = view($views[$tabType], compact('setting', 'timezones', 'plan', 'ssVisibility'));",
     "                $view = view($views[$tabType], compact('setting', 'timezones', 'plan'));",
     PANEL, 'sitemap_address'),

    ('the products predicate loses its store_id', 'app/Support/Storefront/StorefrontSitemapContents.php',
     "        return Product::query()\n            ->disableCache()\n            ->where('store_id', $store->id)",
     "        return Product::query()\n            ->disableCache()",
     PANEL, 'another_merchants_products'),

    ('the products predicate loses its store_id (document side)', 'app/Support/Storefront/StorefrontSitemapContents.php',
     "        return Product::query()\n            ->disableCache()\n            ->where('store_id', $store->id)",
     "        return Product::query()\n            ->disableCache()",
     CONTENTS, 'reach_another_store'),

    ('the indexing verdict is inverted', 'app/Support/Storefront/StorefrontVisibility.php',
     "        return StorefrontSeo::robotsDirectiveFor('landing_page', (bool) $this->store->is_active)\n            === 'index, follow';",
     "        return true;",
     PANEL, 'deactivated_store'),

    ('the language-version check always says yes', 'app/Support/Storefront/StorefrontVisibility.php',
     "        return $this->languageVersions() !== [];",
     "        return true;",
     PANEL, 'not_a_language_tag'),

    ('the counts ignore the cap ordering', 'app/Support/Storefront/StorefrontSitemapContents.php',
     "            $room = max(0, $cap - $used);",
     "            $room = $cap;",
     CONTENTS, 'cap_truncates'),

    ('the counts are what the store HAS rather than what is published',
     'app/Support/Storefront/StorefrontVisibility.php',
     "        return StorefrontSitemapContents::publishedCounts($this->store, $this->cap);",
     "        return StorefrontSitemapContents::availableCounts($this->store);",
     CONTENTS, None),

    # The defect this lane introduced in its own refactor and then found by reading: an arrow
    # function captures by value, so the room left was computed once and the cap became per-kind.
    ('the room left is captured by value (the arrow-function defect)',
     'app/Support/Storefront/StorefrontSitemapContents.php',
     "            $rows = self::take($query, $cap - count($entries), ['id', $slugColumn, 'updated_at']);",
     "            $rows = self::take($query, $cap - count(self::PAGE_ROUTES), ['id', $slugColumn, 'updated_at']);",
     CONTENTS, 'cumulatively'),

    ('one Arabic string is dropped', 'resources/lang/ar.json',
     '"الفهرسة"',
     '"Indexing"',
     PANEL, 'arabic_translation'),

    ('the URL values lose their LTR marking', 'resources/views/setting/partials/storefront_visibility.blade.php',
     'dir="ltr"', 'data-was-ltr="yes"', PANEL, 'arabic_translation'),
]


def run(test, filt):
    cmd = ['php', 'artisan', 'test', test]
    if filt:
        cmd.append('--filter=' + filt)
    r = subprocess.run(cmd, cwd=ROOT, capture_output=True, text=True)
    return r.returncode, r.stdout + r.stderr


caught, survived = [], []
if __name__ == '__main__':
    for name, rel, present, replacement, test, filt in MUTATIONS:
        path = os.path.join(ROOT, rel)
        original = open(path, encoding='utf-8').read()
        stat = os.stat(path)
        n = original.count(present)
        if n < 1:
            print('SKIP      %-60s anchor absent' % name)
            continue
        open(path, 'w', encoding='utf-8').write(original.replace(present, replacement))
        os.utime(path, (stat.st_atime, stat.st_mtime + 1))
        subprocess.run(['php', 'artisan', 'view:clear'], cwd=ROOT, capture_output=True)
        try:
            code, out = run(test, filt)
        finally:
            open(path, 'w', encoding='utf-8').write(original)
            os.utime(path, (stat.st_atime, stat.st_mtime + 2))
            subprocess.run(['php', 'artisan', 'view:clear'], cwd=ROOT, capture_output=True)
        tail = [l for l in out.strip().split('\n') if l.strip().startswith('Tests:')]
        verdict = 'CAUGHT' if code != 0 else 'SURVIVED'
        (caught if code != 0 else survived).append(name)
        print('%-9s %-60s %s' % (verdict, name, tail[-1].strip() if tail else out.strip().split(chr(10))[-1][:50]))

    print()
    print('caught %d, survived %d of %d' % (len(caught), len(survived), len(caught) + len(survived)))
    for s in survived:
        print('  SURVIVOR:', s)
