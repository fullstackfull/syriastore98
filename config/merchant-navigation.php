<?php

/*
|--------------------------------------------------------------------------
| Merchant sidebar navigation zones (P2-01-11)
|--------------------------------------------------------------------------
|
| Groups the 21 top-level sidebar entries by the merchant's JOB rather than by
| module name, per docs/development/phase-2/design/P2-DESIGN-FOUNDATION.md §3d.
|
| THIS FILE GRANTS NOTHING. It only decides where an item is DRAWN. Whether an
| item exists at all is still decided upstream by App\Classes\Menu::add(), which
| applies the module-entitlement check and the Laratrust permission check before
| anything reaches menuTree(). Adding a name here cannot make a hidden item
| appear; removing one cannot hide an item the gates allowed -- it only moves it
| to the catch-all zone. Keep it that way: no permission name, no module name,
| and no store id belongs in this file.
|
| ORDERING. Zones are drawn in the 'order' below, and items keep their own
| 'order' WITHIN a zone, so the sequence a merchant already knows is preserved
| inside each group. The zone order is explicit rather than derived from the
| items' own order values: deriving it would put Storefront and Admin ahead of
| Sell, because `themecustomize` (21) and `staff` (80) sort before `orders`
| (160), and the daily job would end up below the settings.
|
| UNKNOWN NAMES GO TO 'other', NEVER MISSING. There are 70 WorkDo modules and
| each may register its own top-level entry; the map below covers the 28 that
| CompanyMenuListener registers. Anything else -- another module, a future
| entry, a typo in this file -- falls into the 'other' zone and still renders.
| An item must never disappear because a config file did not mention it.
|
| THAT FIGURE READ 27 UNTIL 2026-12-13, when KYC-001 / GAP-379 added
| `storeverification` -- the merchant's own verification screen, which had no
| entry point at all -- and it is placed in 'administration' rather than left
| to 'other'. The figure moved by one because a capability arrived, which is
| this sentence working rather than rotting.
|
| THAT FIGURE READ 21 UNTIL 2026-12-02 AND WAS WRONG BY TWO, which is the one
| way this file can be stale without anything breaking: 'other' renders an
| unmapped entry, so a capability that arrives after the map is drawn under
| "More" and nothing says so. MKT-004's Customer Segments and MKT-007's
| Recovery Queue -- two shipped Phase 05 marketing capabilities -- sat there.
| tests/Unit/Navigation/MenuZoneCoverageTest now asserts the registry against
| this map in BOTH directions, and asserts this very number, so the next
| capability fails a test instead of landing quietly in "More".
|
| KILL SWITCH. Set 'zones_enabled' to false and generateMenu() emits exactly
| the flat list it emitted before this change, with no headings. That is also
| how tests/Support/Security/bin/verify-menu-render-parity.php keeps meaning
| something: it pins menuTree() and partision/menu-tree.blade.php, which this
| feature does not touch.
*/

return [

    'zones_enabled' => true,

    /*
     | Drawn above every zone, with no heading of its own. The dashboard is not
     | a category of work; it is where the merchant lands.
     */
    'ungrouped' => ['admin_dashboard'],

    'zones' => [
        'sell' => [
            'title' => 'Sell',
            'order' => 10,
            'items' => ['orders', 'pos', 'customers', 'finance'],
        ],
        'catalogue' => [
            'title' => 'Catalogue',
            'order' => 20,
            'items' => ['products', 'shipping', 'delivery_syria', 'deliveryboy'],
        ],
        /*
         | MKT-001(f). Customer Segments (MKT-004) and the Recovery Queue
         | (MKT-007) join the marketing section, which is what the requirement
         | asks for: "an independent marketing section, linked to analytics".
         | Both are MKT decision ids, so the owner's own taxonomy puts them
         | here rather than beside Customers.
         |
         | THE ALTERNATIVE READING IS RECORDED BECAUSE IT IS A REAL ONE, and
         | nobody should have to re-derive it: CompanyMenuListener registers
         | both at order 181 and 182, "an additive sibling" immediately beneath
         | Customers (order 180), which would put them in 'sell'. That
         | adjacency is ALREADY LOST with zones on -- both were in "More", two
         | zones below Customers -- so neither placement preserves it and the
         | choice is between two readings, not between changing and not
         | changing. Within this zone they sort by their own order, so they are
         | drawn above Reports (200) and Marketing (220).
         */
        'grow' => [
            'title' => 'Grow',
            'order' => 30,
            'items' => ['marketing', 'reports', 'customer_segments', 'recovery_queue'],
        ],
        'storefront' => [
            'title' => 'Storefront',
            'order' => 40,
            /*
         | `domainverification` JOINS THE STOREFRONT ZONE, directly after `storesetting`,
         | because it is the same task seen from the other side: `storesetting` is where a
         | merchant saves a custom domain and this is where they are told which DNS record
         | to publish before it can be switched on (`P01-LEDGER-SEC-32` (c), owner decision
         | `D-07`). A merchant refused the switch-on with a message about a TXT record has
         | to find the record NEXT TO the screen that refused them, not under "More".
         */
        'items' => ['themecustomize', 'cms', 'storesetting', 'domainverification', 'mobilescreensetting'],
        ],
        'channels' => [
            'title' => 'Channels',
            'order' => 50,
            'items' => ['WooCommerce', 'shopify'],
        ],
        'administration' => [
            'title' => 'Administration',
            'order' => 60,
            /*
             | `storeverification` (`KYC-001` / `GAP-379`) is placed HERE and not under
             | `storefront` beside `domainverification`, and the two really are different jobs:
             | domain verification proves a claim about the store's public HOST, which is a
             | storefront task, while this one is the merchant's standing with Store Syria — it
             | sits beside `subscription` and `plan` for the same reason they do, and
             | `KycWithdrawalRestriction` makes it a precondition of taking money out rather than
             | of publishing a page.
             */
            'items' => ['staff', 'settings', 'subscription', 'plan', 'storeverification', 'support_ticket.index', 'support_queue.index', 'support_team.index'],
        ],
        /*
         | The catch-all. It carries no 'items' because membership is "everything
         | the map above did not claim", and it sorts last so a module's own
         | entry never pushes the merchant's daily work down the page.
         */
        'other' => [
            'title' => 'More',
            'order' => 900,
            'items' => [],
        ],
    ],
];
