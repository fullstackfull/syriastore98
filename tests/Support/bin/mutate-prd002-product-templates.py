#!/usr/bin/env python3
"""PRD-002 mutation roster: each mutation must redden a named case."""
import io, os, subprocess, sys, shutil

# `bin` -> `Support` -> `tests` -> the repository root. THIS LINE USED TO BE THE ABSOLUTE
# PATH OF A WORKTREE THAT NO LONGER EXISTS (/home/user/wt/b-entitle), which made this harness
# unrunnable anywhere -- a dead instrument of the class CLAUDE.md section 3 records for the
# MySQL roster, where four harnesses printed a skip against a running server and a reader
# concluded the container had none. Repaired 2026-12-16; no assertion changed.
ROOT = os.path.abspath(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', '..'))

MUTANTS = [
 ("the store predicate on a template's catalogue references",
  'app/Services/Catalogue/ProductTemplates.php',
  "                if ($row->store_id === null || (int) $row->store_id !== $storeId) {\n                    return self::FOREIGN_ROW;\n                }",
  "                if (false) {\n                    return self::FOREIGN_ROW;\n                }",
  'tests/Feature/Catalogue/ProductTemplateScreenTest.php',
  'another_stores_category_cannot_be_put_on_a_template'),

 ("the remove door's write permission",
  'app/Http/Controllers/ProductTemplateController.php',
  "    public function destroy($key): RedirectResponse\n    {\n        [$refusal, $storeId] = $this->gate('Edit Products');",
  "    public function destroy($key): RedirectResponse\n    {\n        [$refusal, $storeId] = $this->gate('Manage Products');",
  'tests/Feature/Catalogue/ProductTemplateScreenTest.php',
  'removing_a_template_requires_the_write_permission'),

 ("the early return that keeps an absent document absent",
  'app/Services/Catalogue/ProductTemplates.php',
  "        if (! array_key_exists($key, $document)) {\n            return '';\n        }\n\n        unset($document[$key]);",
  "        unset($document[$key]);",
  'tests/Feature/Catalogue/ProductTemplateScreenTest.php',
  'removing_a_template_that_is_not_there_is_not_an_error'),

 ("the entry point on the product list",
  'resources/views/product/index.blade.php',
  "        <a href=\"{{ route('product-template.index') }}\" class=\"btn btn-sm btn-primary\"",
  "        <a href=\"{{ route('product.index') }}\" class=\"btn btn-sm btn-primary\"",
  'tests/Feature/Catalogue/ProductTemplateScreenTest.php',
  'the_product_list_links_to_the_template_screen'),

 ("the strict copy of a posted default (a helpful controller)",
  'app/Http/Controllers/ProductTemplateController.php',
  "        foreach (ProductTemplate::SINGLE_IDS as $field) {\n            if ($request->has($field) && $request->input($field) !== '' && $request->input($field) !== null) {\n                $definition[$field] = $request->input($field);\n            }\n        }",
  "        foreach (ProductTemplate::SINGLE_IDS as $field) {\n            $value = $request->input($field);\n            $definition[$field] = ($value === '' || $value === null) ? 1 : $value;\n        }",
  'tests/Feature/Catalogue/ProductTemplateScreenTest.php',
  'a_merchant_saves_a_template_and_it_is_in_their_own_document'),

 ("the absent-versus-stated-false distinction in the parser",
  'app/Support/Catalogue/ProductTemplate.php',
  "            if (! array_key_exists($field, $raw)) {\n                continue;\n            }\n\n            $flag = self::flag($raw[$field]);",
  "            if (empty($raw[$field])) {\n                continue;\n            }\n\n            $flag = self::flag($raw[$field]);",
  'tests/Unit/Catalogue/ProductTemplateTest.php',
  'an_absent_default_and_a_stated_false_are_different'),

 ("the create form's template prefill",
  'resources/views/product/create.blade.php',
  "                                @selected(array_key_exists('category_id', $ssTpl) && (int) $ssTpl['category_id'] === (int) $category['id'])>{!! $category['name'] !!}</option>",
  "                                >{!! $category['name'] !!}</option>",
  'tests/Feature/Catalogue/ProductTemplateScreenTest.php',
  'the_create_form_opens_filled_in_from_the_template'),

 ("the per-store key of the template document",
  'app/Services/Catalogue/ProductTemplates.php',
  "        $stored = Setting::query()\n            ->where('store_id', $store)\n            ->where('name', self::SETTING_NAME)\n            ->value('value');",
  "        $stored = Setting::query()\n            ->where('name', self::SETTING_NAME)\n            ->value('value');",
  'tests/Feature/Catalogue/ProductTemplateScreenTest.php',
  'one_stores_templates_are_invisible_and_unremovable_to_another'),
]

def run(test, filt):
    r = subprocess.run(['php','artisan','test',test,'--filter='+filt],
                       cwd=ROOT, capture_output=True, text=True)
    return r.returncode, r.stdout[-700:]

fails = []
if __name__ == '__main__':
    for name, path, old, new, test, filt in MUTANTS:
        full = os.path.join(ROOT, path)
        src = io.open(full, encoding='utf-8').read()
        if src.count(old) != 1:
            print('SKIP  (anchor %d hits) %s' % (src.count(old), name)); fails.append(name); continue
        io.open(full+'.bak','w',encoding='utf-8').write(src)
        st = os.stat(full)
        io.open(full,'w',encoding='utf-8').write(src.replace(old,new))
        os.utime(full, (st.st_atime, st.st_mtime + 2))
        subprocess.run(['php','artisan','view:clear'], cwd=ROOT, capture_output=True)
        code, out = run(test, filt)
        shutil.move(full+'.bak', full)
        os.utime(full, (st.st_atime, st.st_mtime))
        subprocess.run(['php','artisan','view:clear'], cwd=ROOT, capture_output=True)
        if code == 0:
            print('SURVIVED  %s  -> %s' % (name, filt)); fails.append(name)
            print(out)
        else:
            print('CAUGHT    %s' % name)

    print()
    print('roster: %d mutations, %d caught, %d survived' % (len(MUTANTS), len(MUTANTS)-len(fails), len(fails)))
    sys.exit(1 if fails else 0)
