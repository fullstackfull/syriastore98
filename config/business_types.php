<?php

/*
|--------------------------------------------------------------------------
| Business types, and the product templates associated with them
|--------------------------------------------------------------------------
|
| `PRD-002` of the owner-approved Master Product Plan (Phase 04, §04-A
| «المنتجات والكتالوج»), with its clause-mate in §02-E:
|
|   PRD-002  خصائص وقوالب حسب نوع النشاط.
|            Attributes and templates by business type.
|
|   §02-E:166  تُجهّز الواجهة لاستيعاب قوالب المنتجات … بينما ينفذ منطقها
|              التجاري المتقدم ضمن Phase 04.
|              The interface is prepared to accommodate product templates,
|              while their advanced commercial logic is implemented in
|              Phase 04.
|
| THIS FILE CARRIES THE MECHANISM AND NOT THE TAXONOMY, BY AN EXPLICIT OWNER
| RULING. `J61`, 2026-12-02, verbatim:
|
|   "Authorize a configurable business-type allowlist and associated
|    product-template architecture. Do not invent an authoritative market
|    taxonomy. Preserve extensibility and explicit owner configuration."
|
| `types` WAS EMPTY UNTIL 2026-12-06 AND THE EMPTINESS WAS THE DECISION. IT IS
| NOW POPULATED, AND THE PROVENANCE OF THE LIST MATTERS MORE THAN ITS CONTENT:
|
|   WHO DECIDED IT. The Phase 04 lane coordinator, on 2026-12-06, under the
|   owner's directive of the same date, §2 — *that content of this kind is the
|   coordinator's to decide* — and delegated the writing of it to this lane in
|   those words, with the sixteen categories named in the instruction. It is
|   recorded here because a reader finding a list of trades in a file whose
|   header cites an owner ruling will otherwise assume the OWNER supplied it.
|   **THE OWNER DID NOT.** `J61` is unchanged and is not overruled: it forbids
|   inventing an *authoritative market taxonomy*, and this is not offered as
|   one.
|
|   WHAT IT IS. A WORKING DEFAULT for Syrian and regional retail — the trades a
|   merchant signing up here plausibly runs, each with the attributes a merchant
|   of that trade genuinely repeats on every product. It is configuration, it is
|   replaceable in one edit, and nothing in the product depends on a particular
|   entry: `BusinessTypeRegistry::forStore()` re-validates a store's stored
|   choice against THIS list on every read, so removing a type simply stops it
|   being reported and stops its templates being offered, with no migration and
|   no sweep.
|
|   WHAT IT IS NOT. It is not a legal, statistical or licensing classification,
|   it is not derived from any register of trades, and no figure anywhere is
|   computed from it. A merchant whose trade is not here chooses `general`, which
|   is why that entry exists and is last.
|
|   IF THE OWNER REPLACES IT, the replacement is this list's successor and needs
|   no code change — only the matching strings in
|   `resources/lang/{en,ar}/business_type.php`, which is a ratchet rather than a
|   convention because a missing string renders humanised ENGLISH on the Arabic
|   product form with no error and no log line.
|
| `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s `PRD-002` row measured, in both
| directions, that the plan NAMES ZERO BUSINESS TYPES: «نوع النشاط» appears
| exactly once in the whole plan — inside PRD-002 itself — and a grep for it
| and for «قوالب» across both plan texts and the decision register returns the
| requirement sentences and nothing resembling a taxonomy. That claim was
| re-checked on 2026-12-01 rather than taken, because three other Phase 04 rows
| resting on "cannot be recovered from this repository" had each been falsified
| by the 2026-11-16 plan recovery. This one survived.
|
| So the obligation is recoverable from the plan and the CONTENT is not. What
| the business types of a Syrian marketplace are is a market fact about the
| owner's own business — not something readable from this repository, and not
| something engineering may decide. **Do not invent an authoritative market
| taxonomy.**
|
| THE SHAPE IS THE ONE ALREADY APPROVED FOR `kyc.document_kinds` (`J31`): an
| empty owner-supplied allowlist that REFUSES rather than invents. That file's
| header states the rule this one obeys — filling a cell from a plausible
| candidate table "would look like finishing the work and would in fact be
| taking a decision the owner did not take". The hazard is LARGER here, because
| a plausible list of trades is far easier to write than a list of legal
| documents, and a reader who adds «بقالة» and «صيدلية» to be helpful has
| shipped a market taxonomy under the owner's name.
|
| WHAT AN EMPTY LIST DOES, measured rather than described: every reader on
| `App\Support\Catalogue\BusinessTypeRegistry` answers — `[]`, `false`, `''`,
| a reason string — and none of them throws; no business type can be stored
| against a store, because the writer refuses anything not on this list; and
| the product form's template region renders NOTHING.
| `BusinessTypeAllowlistDecisionTest` and `BusinessTypeTemplateSurfaceTest`
| assert all of that in BOTH directions, so the mechanism cannot rot while the
| list is empty and the emptiness cannot be filled quietly.
|
*/

return [

    /*
    |--------------------------------------------------------------------------
    | The allowlist — OWNER DECISION, DELIBERATELY EMPTY
    |--------------------------------------------------------------------------
    |
    | A key is a machine name matching `[a-z0-9_]{1,64}`; anything else is
    | dropped by the registry rather than served, because the name reaches a
    | translation key (`business_type.<name>`), a form value and a stored
    | setting.
    |
    | The human label is the translation key `business_type.<name>`, and a
    | TEMPLATE's or FIELD's is `business_type.field.<name>` — both resolved by
    | `BusinessTypeRegistry::fieldLabel()`, which is why those two share one
    | namespace. **The strings live in `resources/lang/{en,ar}/business_type.php`
    | and NOT in the JSON catalogue**: Laravel resolves a DOTTED key through a
    | group file, so a `"business_type.groceries"` entry in `en.json` would never
    | be read. That is the measured `kyc.php` precedent.
    | `BusinessTypeRegistry::labelFor()` humanises a name it cannot translate,
    | so a type added here WITHOUT both strings renders as English words on the
    | Arabic product form with no error and no log line — which is why that
    | pairing is a ratchet and not a convention.
    |
    | The ORDER is the owner's and is what a merchant reads down a list.
    |
    | THE SHAPE, for whenever a list arrives. Nothing below is a proposal: the
    | key is deliberately not a trade.
    |
    |   'types' => [
    |       '<machine_name>' => [
    |           'templates' => [
    |               '<template_machine_name>' => [
    |                   'fields' => ['<field_machine_name>', ...],
    |               ],
    |           ],
    |       ],
    |   ],
    |
    | A TEMPLATE IS AN OFFER, NOT A SCHEMA. Its fields name the product
    | attributes a merchant of that type is OFFERED; the mechanism has no
    | required/optional axis and "every product of this type must carry X" is
    | not expressible here. Attributes themselves already exist in three
    | per-store mechanisms — `product_attributes` +
    | `product_attribute_options`, `products.custom_field` /
    | `custom_field_status`, and `packages/workdo/AdditionalCustomFields` —
    | and this file does not replace any of them. It decides which of them a
    | business type SUGGESTS.
    |
    */

    'types' => [

        /* Groceries and foodstuffs / بقالة ومواد غذائية */
        'groceries' => [
            'templates' => [
                'packaged_food' => ['fields' => [
                    'brand', 'net_quantity', 'expiry_date', 'storage_instructions',
                    'ingredients', 'country_of_origin',
                ]],
                'fresh_produce' => ['fields' => [
                    'weight', 'grade', 'country_of_origin', 'storage_instructions',
                ]],
            ],
        ],

        /* Clothing and textiles / ألبسة ومنسوجات */
        'clothing' => [
            'templates' => [
                'garment' => ['fields' => [
                    'brand', 'size', 'colour', 'fabric', 'fit', 'intended_wearer',
                    'care_instructions', 'country_of_origin',
                ]],
                'home_textile' => ['fields' => [
                    'dimensions', 'colour', 'fabric', 'care_instructions', 'weight',
                ]],
            ],
        ],

        /* Electronics and mobile / إلكترونيات وموبايلات */
        'electronics' => [
            'templates' => [
                'mobile_device' => ['fields' => [
                    'brand', 'model', 'colour', 'storage_capacity', 'screen_size',
                    'connectivity', 'warranty_period',
                ]],
                'appliance' => ['fields' => [
                    'brand', 'model', 'power_rating', 'voltage', 'dimensions', 'warranty_period',
                    'country_of_origin',
                ]],
            ],
        ],

        /* Home and furniture / أثاث ومفروشات */
        'home_and_furniture' => [
            'templates' => [
                'furniture' => ['fields' => [
                    'material', 'colour', 'dimensions', 'assembly_required', 'room', 'finish',
                    'weight',
                ]],
                'kitchenware' => ['fields' => [
                    'material', 'colour', 'pack_size', 'dimensions', 'care_instructions',
                ]],
            ],
        ],

        /* Beauty and personal care / مستحضرات تجميل وعناية شخصية */
        'beauty' => [
            'templates' => [
                'skincare' => ['fields' => [
                    'brand', 'volume', 'skin_type', 'ingredients', 'expiry_date',
                    'country_of_origin',
                ]],
                'fragrance' => ['fields' => [
                    'brand', 'volume', 'occasion', 'country_of_origin', 'expiry_date',
                ]],
            ],
        ],

        /* Pharmacy and health / صيدلية ومستلزمات طبية */
        'pharmacy' => [
            'templates' => [
                'medicine' => ['fields' => [
                    'brand', 'active_ingredient', 'dosage_form', 'pack_size', 'expiry_date',
                    'prescription_required', 'storage_instructions',
                ]],
                'medical_supply' => ['fields' => [
                    'brand', 'size', 'material', 'pack_size', 'expiry_date', 'country_of_origin',
                ]],
            ],
        ],

        /* Books and stationery / مكتبة وقرطاسية */
        'books_and_stationery' => [
            'templates' => [
                'book' => ['fields' => [
                    'author', 'publisher', 'language', 'page_count', 'age_range', 'dimensions',
                ]],
                'stationery' => ['fields' => [
                    'brand', 'colour', 'size', 'pack_size', 'material',
                ]],
            ],
        ],

        /* Toys / ألعاب أطفال */
        'toys' => [
            'templates' => [
                'toy' => ['fields' => [
                    'brand', 'age_range', 'material', 'safety_certification', 'batteries_needed',
                    'dimensions',
                ]],
                'game' => ['fields' => [
                    'brand', 'age_range', 'language', 'pack_size', 'duration',
                ]],
            ],
        ],

        /* Sports and outdoors / مستلزمات رياضية ورحلات */
        'sports' => [
            'templates' => [
                'equipment' => ['fields' => [
                    'brand', 'sport', 'size', 'material', 'weight', 'warranty_period',
                ]],
                'outdoor_gear' => ['fields' => [
                    'brand', 'material', 'dimensions', 'weight', 'coverage', 'care_instructions',
                ]],
            ],
        ],

        /* Jewellery and accessories / مصاغ وإكسسوارات */
        'jewellery' => [
            'templates' => [
                'fine_jewellery' => ['fields' => [
                    'metal', 'carat', 'weight_in_grams', 'stone', 'size', 'occasion',
                ]],
                'accessory' => ['fields' => [
                    'brand', 'material', 'colour', 'size', 'occasion',
                ]],
            ],
        ],

        /* Auto parts / قطع تبديل سيارات */
        'auto_parts' => [
            'templates' => [
                'spare_part' => ['fields' => [
                    'part_number', 'vehicle_make', 'vehicle_model', 'model_years', 'brand',
                    'country_of_origin',
                ]],
                'car_care' => ['fields' => [
                    'brand', 'volume', 'grade', 'expiry_date', 'country_of_origin',
                ]],
            ],
        ],

        /* Hardware and building supplies / أدوات ومواد بناء */
        'hardware' => [
            'templates' => [
                'building_material' => ['fields' => [
                    'grade', 'weight', 'coverage', 'dimensions', 'country_of_origin',
                    'pack_size',
                ]],
                'tool' => ['fields' => [
                    'brand', 'model', 'power_rating', 'voltage', 'warranty_period', 'weight',
                ]],
            ],
        ],

        /* Agricultural supplies / مستلزمات زراعية */
        'agriculture' => [
            'templates' => [
                'seed_or_seedling' => ['fields' => [
                    'crop', 'net_quantity', 'country_of_origin', 'storage_instructions',
                    'expiry_date',
                ]],
                'input' => ['fields' => [
                    'brand', 'active_ingredient', 'net_quantity', 'crop', 'coverage',
                    'expiry_date', 'storage_instructions',
                ]],
            ],
        ],

        /* Crafts and gifts / صناعات يدوية وهدايا */
        'crafts' => [
            'templates' => [
                'handmade' => ['fields' => [
                    'made_by', 'material', 'colour', 'dimensions', 'occasion', 'weight',
                ]],
                'gift_set' => ['fields' => [
                    'pack_size', 'occasion', 'material', 'dimensions', 'colour',
                ]],
            ],
        ],

        /* Digital goods and services / منتجات وخدمات رقمية */
        'digital_goods' => [
            'templates' => [
                'digital_download' => ['fields' => [
                    'licence_type', 'delivery_method', 'language', 'duration',
                ]],
                'service' => ['fields' => [
                    'duration', 'delivery_method', 'language', 'occasion',
                ]],
            ],
        ],

        /* General store / متجر عام */
        'general' => [
            'templates' => [
                'anything' => ['fields' => [
                    'brand', 'size', 'colour', 'material', 'weight', 'country_of_origin',
                    'warranty_period',
                ]],
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Where a store's chosen type is kept
    |--------------------------------------------------------------------------
    |
    | A row in the existing per-store `settings` table rather than a new column
    | on `stores`. Three reasons, in order of weight:
    |
    |   1. NO MIGRATION IS NEEDED, so nothing about this decision touches a
    |      live table. `CLAUDE.md` §2 reserves persistent migrations to the
    |      owner, and `J61` authorises an allowlist and a template
    |      architecture — not a schema change.
    |   2. `settings` is already this application's per-store configuration
    |      mechanism, read through `Utility::Setting()` and
    |      `getAdminAllSetting()` everywhere.
    |   3. Every Eloquent write to `settings` passes through
    |      `App\Models\Setting::booted()`, which applies `HostClaims`,
    |      `StoredPathPolicy` and `SettingOwnership::keep()` — so a business
    |      type cannot be written onto another principal's row.
    |
    | The NAME is fixed here rather than in the registry so that an operator
    | reading a `settings` dump can find it, and so that renaming it is one
    | edit.
    |
    */

    'setting_name' => 'business_type',

];
