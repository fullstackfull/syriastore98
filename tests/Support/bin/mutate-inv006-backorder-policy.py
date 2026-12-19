#!/usr/bin/env python3
"""INV-006 mutation roster: each mutation must redden a named case.

Every guard in the backorder-policy slice is broken once, in isolation, and the case that is
supposed to notice is run. A mutation that SURVIVES means the test passes for a reason other than
the one it states -- which CLAUDE.md records as the failure mode that actually bites here, and which
a green first run cannot distinguish from a correct one.

Blade mutations restore the file's mtime and clear the compiled view cache both ways: Blade
recompiles only when the source is NEWER, so a naive copy-back renders the mutant and reverses the
result.
"""
import io, os, subprocess, sys, shutil

# `bin` -> `Support` -> `tests` -> the repository root. THIS LINE USED TO BE THE ABSOLUTE
# PATH OF A WORKTREE THAT NO LONGER EXISTS (/home/user/wt/b-entitle), which made this harness
# unrunnable anywhere -- a dead instrument of the class CLAUDE.md section 3 records for the
# MySQL roster, where four harnesses printed a skip against a running server and a reader
# concluded the container had none. Repaired 2026-12-16; no assertion changed.
ROOT = os.path.abspath(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', '..'))

SCREEN = 'tests/Feature/Commerce/BackorderPolicyScreenTest.php'
UNIT = 'tests/Unit/Commerce/Inv006StoreBackorderDefaultTest.php'
SERVICE = 'app/Services/Commerce/BackorderPromises.php'
CONTROLLER = 'app/Http/Controllers/BackorderPolicyController.php'

MUTANTS = [
 ("the store predicate on the promised product's ownership",
  SERVICE,
  "        return $row->store_id === null || (int) $row->store_id !== $storeId\n            ? self::FOREIGN_PRODUCT\n            : '';",
  "        return '';",
  SCREEN,
  'another_stores_product_cannot_be_promised_a_date'),

 ("the write permission on the default door",
  CONTROLLER,
  "    public function storeDefault(Request $request): RedirectResponse\n    {\n        [$refusal, $storeId] = $this->gate('Edit Products');",
  "    public function storeDefault(Request $request): RedirectResponse\n    {\n        [$refusal, $storeId] = $this->gate('Manage Products');",
  SCREEN,
  'setting_the_default_requires_the_write_permission'),

 ("the early return that keeps an absent document absent",
  SERVICE,
  "            if (! array_key_exists((string) $product, $promised)) {",
  "            if (false) {",
  SCREEN,
  'removing_a_promise_that_is_not_there_writes_nothing'),

 ("the permissive-words predicate on the list (a legacy NULL is not a permission)",
  CONTROLLER,
  "            ->whereIn('products.stock_order_status', [BackorderPolicy::NOTIFY_CUSTOMER, BackorderPolicy::ALLOW])",
  "            ->where('products.stock_order_status', '!=', BackorderPolicy::NOT_ALLOW)",
  SCREEN,
  'only_products_that_already_allow_backorders_are_listed'),

 ("the round-trip comparison that refuses 31 February",
  SERVICE,
  "        return $parsed !== false && $parsed->format('Y-m-d') === $raw ? $parsed : null;",
  "        return $parsed !== false ? $parsed : null;",
  SCREEN,
  'a_date_is_refused_when_it_has_passed_or_is_absurd_or_is_not_a_real_day'),

 ("the horizon that refuses a mistyped century",
  SERVICE,
  "        if ($parsed > self::today()->modify('+' . self::HORIZON_DAYS . ' days')) {\n            return self::TOO_FAR_AHEAD;\n        }",
  "        if (false) {\n            return self::TOO_FAR_AHEAD;\n        }",
  SCREEN,
  'a_date_is_refused_when_it_has_passed_or_is_absurd_or_is_not_a_real_day'),

 ("midnight, so that a promise for today is not already past",
  SERVICE,
  "        return new DateTimeImmutable(now()->format('Y-m-d') . ' 00:00:00');",
  "        return new DateTimeImmutable(now()->format('Y-m-d H:i:s'));",
  SCREEN,
  'today_is_a_legitimate_promise'),

 ("the strict floor behind an unstated store default",
  SERVICE,
  "        return is_string($stored) && in_array($stored, BackorderPolicy::CHOICES, true)\n            ? $stored\n            : BackorderPolicy::NOT_ALLOW;",
  "        return is_string($stored) && in_array($stored, BackorderPolicy::CHOICES, true)\n            ? $stored\n            : BackorderPolicy::ALLOW;",
  SCREEN,
  'the_screen_renders_and_starts_at_the_strict_default'),

 ("the stale-promise drop on read",
  SERVICE,
  "            if ($parsed === null || $parsed < $today) {\n                continue;\n            }",
  "            if ($parsed === null) {\n                continue;\n            }",
  SCREEN,
  'a_date_that_has_passed_stops_being_answered_without_a_sweep'),

 ("the per-store key of the policy document",
  SERVICE,
  "        $stored = Setting::query()\n            ->where('store_id', $store)\n            ->where('name', self::SETTING_NAME)\n            ->value('value');",
  "        $stored = Setting::query()\n            ->where('name', self::SETTING_NAME)\n            ->value('value');",
  SCREEN,
  'the_default_is_this_stores_and_not_another_stores'),

 ("the store default's place between the posted word and the floor",
  'app/Support/Commerce/BackorderPolicy.php',
  "        return self::recognised($posted)\n            ?? self::recognised($storeDefault)\n            ?? self::NOT_ALLOW;",
  "        return self::recognised($posted)\n            ?? self::NOT_ALLOW;",
  UNIT,
  'the_stores_default_is_taken_when_nobody_posted_a_choice'),

 ("the create writer that asks for the store default",
  'app/Http/Controllers/ProductController.php',
  "                            $Product->stock_order_status = \\App\\Support\\Commerce\\BackorderPolicy::forCreateInStore(",
  "                            $Product->stock_order_status = \\App\\Support\\Commerce\\BackorderPolicy::forCreate(",
  UNIT,
  'no_create_writer_still_resolves_without_the_stores_default'),

 ("the way in from the stock screen",
  'resources/views/inventory/index.blade.php',
  "            <a class=\"ss-link\" href=\"{{ route('backorder-policy.index') }}\">{{ __('Backorder policy') }}</a>",
  "            <span class=\"ss-link\">{{ __('Backorder policy') }}</span>",
  SCREEN,
  'the_stock_screen_links_to_the_policy_screen'),

 ("the promised date on the stock screen",
  'resources/views/inventory/index.blade.php',
  "                                        @if (isset($promises[$product->id]))",
  "                                        @if (false)",
  SCREEN,
  'a_merchant_promises_a_date_and_reads_it_back_on_the_stock_screen'),
]


def run(test, filt):
    r = subprocess.run(['php', 'artisan', 'test', test, '--filter=' + filt],
                       cwd=ROOT, capture_output=True, text=True)
    return r.returncode, r.stdout[-700:]


fails = []
if __name__ == '__main__':
    for name, path, old, new, test, filt in MUTANTS:
        full = os.path.join(ROOT, path)
        src = io.open(full, encoding='utf-8').read()
        if src.count(old) != 1:
            print('SKIP  (anchor %d hits) %s' % (src.count(old), name)); fails.append(name); continue
        io.open(full + '.bak', 'w', encoding='utf-8').write(src)
        st = os.stat(full)
        io.open(full, 'w', encoding='utf-8').write(src.replace(old, new))
        os.utime(full, (st.st_atime, st.st_mtime + 2))
        subprocess.run(['php', 'artisan', 'view:clear'], cwd=ROOT, capture_output=True)
        code, out = run(test, filt)
        shutil.move(full + '.bak', full)
        os.utime(full, (st.st_atime, st.st_mtime))
        subprocess.run(['php', 'artisan', 'view:clear'], cwd=ROOT, capture_output=True)
        if code == 0:
            print('SURVIVED  %s  -> %s' % (name, filt)); fails.append(name)
            print(out)
        else:
            print('CAUGHT    %s' % name)

    print()
    print('roster: %d mutations, %d caught, %d survived' % (len(MUTANTS), len(MUTANTS) - len(fails), len(fails)))
    sys.exit(1 if fails else 0)
