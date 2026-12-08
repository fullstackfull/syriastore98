<?php

/*
|--------------------------------------------------------------------------
| Shopper search synonyms — «مرادفات»
|--------------------------------------------------------------------------
|
| `CUST-003` of the owner-approved Master Product Plan (Phase 03, §03-B):
|
|   CUST-003  بحث ذكي ومرادفات وفلاتر ديناميكية.
|             Smart search, SYNONYMS and dynamic filters.
|
| Two of the three clauses were already built — the orthographic Arabic fold
| (`App\Support\Search\ArabicSearchText` / `ProductNameIndex`) and the dynamic
| facet panel (`App\Support\Storefront\ProductFacets`). This file is the third,
| «مرادفات»: a CURATED synonym dictionary, so that a shopper typing one word
| also reaches a product named only by a different word for the same thing —
| «تلفاز» and «تلفزيون», `tv` and `television`, «جوال» and «هاتف» — which the
| orthographic fold alone cannot unify because they are DIFFERENT WORDS, not
| different spellings of one word.
|
| -------------------------------------------------------------------------------------------------
| THIS IS A REPLACEABLE WORKING DEFAULT, NOT AN AUTHORITATIVE LEXICON.
| -------------------------------------------------------------------------------------------------
|
| Owner decision `J38` («بحث ذكي ومرادفات وفلاتر ديناميكية») left the synonym
| clause as a product question — *should «مرادفات» be read as a curated synonym
| list, and if so whose list?* — and `ArabicSearchText`'s docblock records it as
| explicitly NOT engineering's to pick. The owner has since DELEGATED the
| previously-reserved product/engineering decisions to engineering, with the
| standing instruction to ship *a replaceable working default* rather than
| invent an authoritative taxonomy — exactly as was done for business types
| (`J61`, `config/business_types.php`) and KYC document kinds (`J31`).
|
|   WHAT THIS IS. A SMALL STARTER set of the synonym pairs and spelling variants
|   a Syrian/regional shopper most plausibly types for common retail goods. It
|   is configuration, it is replaceable in one edit, and nothing in the product
|   depends on a particular entry: the search simply gains matches it would not
|   otherwise make, and a search for an unlisted word behaves EXACTLY as it does
|   today (no expansion). Removing or replacing a group changes nothing but which
|   extra rows a search finds — no migration, no backfill, no sweep.
|
|   WHAT THIS IS NOT. It is not a thesaurus, a stemmer, a transliterator or a
|   fuzzy matcher — each of those can be wrong in ways a shopper cannot see, and
|   `ArabicSearchText`'s docblock records why they are deliberately absent. It is
|   not a market taxonomy and no figure anywhere is computed from it. It is not
|   shown on any screen: a shopper never reads these words, so — unlike business
|   types — there is NO `resources/lang/{en,ar}/` file and none is needed. A
|   synonym is a search key, not a label.
|
|   IF THE OWNER REPLACES IT, the replacement needs no code change — only this
|   file. `App\Support\Search\SynonymRegistry` re-reads it, validates every
|   group, and expands a query term against whatever groups are present (or none).
|
| -------------------------------------------------------------------------------------------------
| HOW A GROUP WORKS
| -------------------------------------------------------------------------------------------------
|
| Each group is a LIST of two or more terms that all mean the same thing. The
| relationship is symmetric and transitive WITHIN a group: a search for any
| member also matches products named by any other member. A group of fewer than
| two usable members expresses no synonym relationship and is dropped by the
| registry. Mixing Arabic and English in one group is intended — «جوال» and
| `mobile` are the same product, and a bilingual catalogue carries both.
|
| Matching is on the query term AS A WHOLE, folded through the same
| `ArabicSearchText::fold()` the rest of search uses (so «جوّال» with a shadda,
| or `TV` in capitals, still expands). A term's own spelling is never a
| requirement — the fold makes the lookup orthography-independent. Per-token
| expansion of a multi-word query is a deliberate NON-goal of this default and
| is recorded as a lead in `SynonymRegistry`, not built, because it would make
| expansion far harder for a shopper to predict.
|
| THE GROUPS BELOW ARE A STARTER SET. Add, remove or rewrite freely.
|
*/

return [

    'groups' => [

        /* Mobile phones — جوال / موبايل / هاتف / تلفون, and the English set. */
        ['mobile', 'mobile phone', 'cellphone', 'smartphone', 'جوال', 'موبايل', 'هاتف', 'تلفون'],

        /* Television — تلفاز / تلفزيون. */
        ['tv', 'television', 'تلفاز', 'تلفزيون'],

        /* Laptop computer. */
        ['laptop', 'notebook', 'لابتوب'],

        /* Refrigerator — ثلاجة / براد (both are used; براد is the Levantine word). */
        ['fridge', 'refrigerator', 'ثلاجة', 'براد'],

        /* Air conditioner — مكيف / مكيّف and the English spellings. */
        ['air conditioner', 'air conditioning', 'مكيف', 'مكيّف'],

        /* Trousers — بنطال / بنطلون (spelling/lexical variants of one garment). */
        ['trousers', 'pants', 'بنطال', 'بنطلون'],

        /* Trainers / sneakers — كوتشي / سنيكرز / حذاء رياضي. */
        ['sneakers', 'trainers', 'كوتشي', 'سنيكرز'],

        /* Sofa / couch — كنبة / كنباية / أريكة. */
        ['sofa', 'couch', 'كنبة', 'كنباية', 'أريكة'],

        /* Perfume — عطر / بارفان. */
        ['perfume', 'fragrance', 'عطر', 'بارفان'],

        /* Car — سيارة / عربية (Egyptian/Levantine colloquial). */
        ['car', 'سيارة', 'عربية'],

        /* Watch — ساعة / ساعة يد. */
        ['watch', 'wristwatch', 'ساعة يد'],
    ],

];
