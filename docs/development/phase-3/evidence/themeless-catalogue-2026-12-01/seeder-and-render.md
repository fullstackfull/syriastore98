# p3fixt-no-theme catalogue — seeder and render readings, 2026-12-01

## The seeder, run twice (idempotent)
```
catalogues:
  store 2   aleppo-soap            3 categories, 2 brands, 8 products (0 new)
  store 4   p3fixt-homs-tech       3 categories, 2 brands, 8 products (0 new)
  store 3   p3fixt-no-theme        3 categories, 2 brands, 8 products (0 new)
  store 5   p3fixt-latakia-green   3 categories, 2 brands, 8 products (0 new)
  store 1   (damascus-textiles   ) can sign in as layla.haddad@example.test
  store 2   (aleppo-soap         ) can sign in as p3-shopper@aleppo-soap.test
  store 3   (p3fixt-no-theme     ) can sign in as p3-shopper@p3fixt-no-theme.test
  store 4   (p3fixt-homs-tech    ) can sign in as p3-shopper@p3fixt-homs-tech.test
  store 5   (p3fixt-latakia-green) can sign in as p3-shopper@p3fixt-latakia-green.test

```

## Product links in the rendered page, per store
```
store                  /home          /product-list
damascus-textiles      32             0
aleppo-soap            8              0
p3fixt-homs-tech       8              0
p3fixt-latakia-green   8              0
p3fixt-no-theme        8              0
```

**`/product-list` reads 0 for EVERY store, including the two that were never empty.** That grid is
fetched over ajax, so the raw document carries no product anchor on any of the five — it is not a
property of this catalogue and not a defect it introduced. The `/home` column is the reading that
discriminates, and `p3fixt-no-theme` now matches its siblings at 8.

**The store id is 3 in this rebuild, not 4.** `PHASE-03-M2-PREMIUM-STOREFRONTS.md` and several
handoff notes call `p3fixt-no-theme` "store id 4", which is the id an earlier run happened to
assign. A fixture rebuilt from `migrate` + `seed-p2dev.php` + this tool assigns 1 damascus-textiles,
2 aleppo-soap, 3 p3fixt-no-theme, 4 p3fixt-homs-tech, 5 p3fixt-latakia-green. **The ids are not
stable across rebuilds**, which is exactly why the committed media tree is keyed by SLUG and staged
at `uploads/<resolved id>/` — and why anything that names this store should name its slug.

**The tiles serve.** `GET /uploads/3/p3fixt/notebook-a5.png` → **200**. The staged destination is
gitignored (`StorefrontFixtureMediaIsNotServedTest` asserts both halves), so the committed source
grew by 13 and the tracked root `uploads/` tree did not: `git ls-files uploads/ | wc -l` = **443**,
unchanged.
