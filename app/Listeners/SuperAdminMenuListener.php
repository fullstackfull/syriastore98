<?php

namespace App\Listeners;

use App\Events\SuperAdminMenuEvent;
use PHPUnit\TextUI\Configuration\Php;

class SuperAdminMenuListener
{

    /**
     * Handle the event.
     */
    public function handle(SuperAdminMenuEvent $event): void
    {
        $module = 'Base';
        $menu = $event->menu;
        $menu->add([
            'title' => __('Dashboard'),
            'icon' => 'home',
            'name' => 'dashboard',
            'parent' => null,
            'order' => 1,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'dashboard',
            'module' => $module,
            'permission' => 'Manage Dashboard'
        ]);
        $menu->add([
            'title' => __('Add-on Manager'),
            'icon' => 'layout-2',
            'name' => 'add-on-manager',
            'parent' => null,
            'order' => 60,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'module.index',
            'module' => $module,
            'permission' => ''
        ]);
        /*
         * ADM-001 / GAP-231 — THE PLATFORM-WIDE INSTRUMENTS, IN THE OPERATOR'S OWN NAVIGATION.
         * =========================================================================================
         *
         * The recovered decision is `لوحة قيادة شاملة للمنصة` — a COMPREHENSIVE platform command
         * dashboard. Whether the dashboard that exists is the one the plan describes is a product
         * judgement and is `GAP-231`'s question for the owner. What is not a judgement is this:
         * *comprehensive* cannot be true of a command surface whose instruments are not on it, and
         * MEASURED, none of them was on it: this listener declared TEN entries -- dashboard,
         * add-on-manager, users, coupons, plan, plan request, email templates, settings, country,
         * currency -- and not one was a `platform/*` screen. The FIVE that already existed
         * (analytics, revenue, resources, documentation, site-content) were reachable only from a
         * link panel inside the dashboard body, which `OperatorDashboardPlatformLinksTest` added
         * precisely because this file "does not belong to that workstream in this phase" and
         * recorded a sidebar entry as a CROSS-AGENT DEPENDENCY. ADM-001 is the requirement it was
         * deferred against, so it is paid here. The sixth, Store 360, is ADM-002 and arrives in the
         * same change -- it is listed below as a child like the others, not counted among the five
         * that were unreachable.
         *
         * A PARENT WITH `'route' => ''` AND A CHILD PER SCREEN, which is `CompanyMenuListener`'s own
         * shape for a group (its `admin_dashboard` entry does exactly this -- cited by name
         * rather than by line, which CLAUDE.md records going stale four times in one task).
         * `menuTree()` turns
         * an entry with children into a `dash-submenu`, and an empty `route` renders `href="#!"`
         * so the parent toggles rather than navigating. `MerchantPageDirectory` skips an entry with
         * no route, so the group header does not become a favouritable "page" either.
         *
         * `'permission' => ''` ON EVERY ONE OF THESE, AND IT IS THE CORRECT GATE RATHER THAN A
         * SHORTCUT. `Menu::permits()` admits an entry when its module is active AND the permission
         * is empty OR `isAbleTo()` answers true. Every screen in this group is gated by IDENTITY —
         * `PlatformOperatorOnly`, a string comparison on `users.type` — and NOT by a permission,
         * for two reasons that both matter here:
         *
         *   1. There is no super-admin bypass in this application's Laratrust setup
         *      (`permissions_as_gates => false`), so `isAbleTo()` REFUSES the platform operator for
         *      any name they have not been granted. A permission name on these entries would
         *      therefore be capable of HIDING a screen the operator may certainly open — the same
         *      defect this group fixes, in a subtler form.
         *   2. A merchant creates their own roles through the product, so "holds permission X" is
         *      substantially self-assignable — the wrong KIND of gate for a screen that reads every
         *      tenant at once.
         *
         * IT IS SAFE BECAUSE THE EVENT IS THE GATE, not the permission: `getMenu()` fires
         * `SuperAdminMenuEvent` only for `type == 'super admin'` and `MerchantPageDirectory` only
         * for `UserPolicy::isOperator()`. `add-on-manager` below already ships this way, and
         * `OperatorPlatformNavigationTest` asserts the consequence in both directions rather than
         * trusting this argument — that none of these routes can appear in a merchant's menu.
         *
         * THE SET IS NOT MAINTAINED BY HAND. `OperatorPlatformNavigationTest` computes it from the
         * booted route table — every GET route carrying `PlatformOperatorOnly` whose uri is
         * `platform/<one segment>` with no parameter — so the NEXT operator screen of that shape
         * reddens that test until it is added here, instead of shipping unreachable as all ten of
         * these did. FOUR MORE WERE ADDED ON 2026-11-27 (NAV-004) and the mechanism is why: the
         * verification queue, the approval queue, the incident log and the operations screen were
         * each built by a different workstream, all four shipped with no navigation entry, and the
         * computed census named all four at once. A COUNT IN THIS PROSE IS NOT MAINTAINED -- the
         * dashboard panel beside it had to correct its own counted noun twice, so it stopped
         * carrying one; the numbers above are historical readings and say the date they were taken.
         */
        $menu->add([
            'title' => __('Across the platform'),
            /*
             * `dashboard`, NOT `layout-dashboard`, AND THE DIFFERENCE IS A VISIBLE HOLE IN THE
             * SIDEBAR. `menu-tree.blade.php` renders `<i class="ti ti-{{ $node['icon'] }}">` for
             * every TOP-LEVEL entry, and the only icon stylesheet `layouts/app.blade.php` loads is
             * `public/assets/fonts/tabler-icons.min.css` -- a pinned build of the webfont that has
             * no `.ti-layout-dashboard` rule at all, so this group header rendered with NO GLYPH
             * while every sibling top-level item had one. Measured by grepping that stylesheet:
             * of the 33 distinct icon names the two host listeners declare, exactly two were
             * absent from it, and both arrived with this group (`layout-dashboard` here,
             * `chart-histogram` on the analytics child below). An icon name is not checkable by
             * eye -- Tabler's own documentation lists both -- so
             * `NavigationIconGlyphsResolveTest::test_every_navigation_icon_names_a_glyph_the_stylesheet_defines`
              * now asks the stylesheet, in both directions.
             */
            'icon' => 'dashboard',
            'name' => 'platform-command',
            'parent' => null,
            'order' => 20,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => '',
            'module' => $module,
            'permission' => ''
        ]);

        /* Store 360 first: it is the only entry in this group that answers "which store", and the
           operator's question usually starts there. ADM-002.

           THE CHILDREN ARE NUMBERED IN TENS from here down (NAV-004). They were 1..6 and four more
           had to be placed INSIDE that run rather than after it -- a work queue below the
           documentation centre is a work queue nobody visits -- so renumbering was the alternative
           to a fractional `order`, which `menuTree()`'s comparator (`$a['order'] - $b['order']`,
           returned to `usort`) would cast to int and read as a tie. Nothing pins these values:
           grepped, no test and no view names one. */
        $menu->add([
            'title' => __('Store 360'),
            'icon' => 'building-store',
            'name' => 'platform-stores',
            'parent' => 'platform-command',
            'order' => 10,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'platform.stores.index',
            'module' => $module,
            'permission' => ''
        ]);

        /*
         * NAV-004 -- THE TWO WORK QUEUES, SECOND AND THIRD, because they are the only entries in
         * this group that can be WAITING FOR THE OPERATOR.
         *
         * Everything else here is something to go and read. These two hold rows that do not move
         * until an operator decides: a merchant cannot trade until their identity papers are
         * reviewed, and a dangerous platform action does not take effect until a second operator
         * approves it. A queue an operator has to remember to visit is a queue that stalls, so
         * they sit directly under "which store" and above the reporting screens.
         *
         * BOTH WERE REACHABLE ONLY BY TYPING THE URI. `kyc.queue` (`platform/verification`) and
         * `platform.approvals.index` were built, gated and tested by two different workstreams,
         * and neither added a navigation entry -- so `OperatorPlatformNavigationTest`, whose
         * subject set is computed from the booted route table, was red on four screens at once.
         */
        /*
         * ADM-001 / OWNER DECISION `J35` (DECIDED 2026-12-06) — THE DECISION QUEUE, FIRST IN THE
         * GROUP AND AHEAD OF STORE 360 AT `order => 10`.
         *
         * The note above Store 360 says the operator's question usually starts with "which store".
         * That is true of an INVESTIGATION and not of a shift: this screen answers "what is
         * waiting for me", and a work queue the operator has to remember to visit is a queue that
         * stalls — the same argument the support-access entry below makes for sitting beside the
         * other two queues. `5` is an integer below 10, which `menuTree()`'s comparator
         * (`$a['order'] - $b['order']` returned to `usort`) orders correctly where a fractional
         * value would be cast to int and read as a tie.
         *
         * `list-check` IS IN THE PINNED WEBFONT — grepped in `public/assets/fonts/tabler-icons.min.css`
         * rather than taken from Tabler's documentation, which lists glyphs this build does not
         * ship: `NavigationIconGlyphsResolveTest` asks the stylesheet, and two icons arrived with
         * this group that it had no rule for.
         */
        $menu->add([
            'title' => __('Decisions waiting for you'),
            'icon' => 'list-check',
            'name' => 'platform-decisions',
            'parent' => 'platform-command',
            'order' => 5,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'platform.decisions.index',
            'module' => $module,
            'permission' => ''
        ]);

        $menu->add([
            'title' => __('Verification queue'),
            'icon' => 'certificate',
            'name' => 'platform-verification',
            'parent' => 'platform-command',
            'order' => 20,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'kyc.queue',
            'module' => $module,
            'permission' => ''
        ]);

        $menu->add([
            'title' => __('Dangerous action approvals'),
            'icon' => 'shield-check',
            'name' => 'platform-approvals',
            'parent' => 'platform-command',
            'order' => 30,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'platform.approvals.index',
            'module' => $module,
            'permission' => ''
        ]);

        /*
         * SUPPORT-004 / SUPPORT-005 — THE THIRD WORK QUEUE, and it sits with the other two for the
         * reason the note above them gives: these are the only entries in this group that can be
         * WAITING FOR THE OPERATOR, and a queue an operator has to remember to visit is a queue
         * that stalls. An emergency request needs other operators' approvals before it does
         * anything, so the people who must act on it are exactly the people reading this sidebar.
         *
         * `35` AND NOT A RENUMBERING. The children are in tens and this belongs between approvals
         * (30) and revenue (40); `menuTree()`'s comparator is `$a['order'] - $b['order']` returned
         * to `usort`, so an INTEGER between them sorts correctly while a fractional order would be
         * cast to int and read as a tie. Nothing pins these values -- grepped; no test and no view
         * names one -- so inserting is cheaper than moving four siblings.
         *
         * `lifebuoy` AND THE ICON NAME WAS CHECKED AGAINST THE STYLESHEET, not against Tabler's
         * documentation. `menu-tree.blade.php` renders `<i class="ti ti-{{ $node['icon'] }}">` and
         * the only icon sheet the layout loads is a pinned build of the webfont, which is missing
         * rules Tabler's own site lists -- two of this group's 33 icon names were absent from it and
         * rendered with NO GLYPH. `NavigationIconGlyphsResolveTest` asks the stylesheet; this
         * name was grepped there first (`.ti-lifebuoy` present, `.ti-user-shield` absent).
         */
        $menu->add([
            'title' => __('Support access'),
            'icon' => 'lifebuoy',
            'name' => 'platform-support-access',
            'parent' => 'platform-command',
            'order' => 35,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'platform.support_access.index',
            'module' => $module,
            'permission' => ''
        ]);

        /*
         * `SUPPORT-004`'s FOURTH CLAUSE — THE SCOPED SUPPORT CONSOLE, BESIDE THE QUEUE THAT GRANTS
         * IT. The queue is where access is asked for and answered; this is where a granted access is
         * USED, and until 2026-12-13 there was nowhere to use a narrow one. A merchant could consent
         * to support seeing their orders and support could do nothing with it, so every real
         * interaction was requested as `full` — the one scope that admits impersonation. Adjacent
         * and in this order on purpose: an operator reading the queue is one click from the thing
         * the queue exists to produce.
         *
         * `37` AND NOT A RENUMBERING, for the reason the note above gives: the comparator is
         * `$a['order'] - $b['order']` returned to `usort`, so an INTEGER between 35 and 40 sorts
         * correctly where a fractional order would be cast to int and read as a tie.
         *
         * `list-search` AND THE NAME WAS CHECKED AGAINST THE STYLESHEET, not against Tabler's
         * documentation: the layout loads one pinned build of the webfont and it is missing rules
         * Tabler's own site lists, so two of this group's names once rendered with NO GLYPH.
         * Grepped in `public/assets/fonts/tabler-icons.min.css` first -- `.ti-list-search` present;
         * `.ti-zoom-scan`, `.ti-binoculars` and `.ti-report-search`, all plausible, are absent.
         *
         * NO PERMISSION NAME, like every sibling, and that IS the correct gate rather than a
         * shortcut: the screen is gated by IDENTITY (`PlatformOperatorOnly`), and `isAbleTo()`
         * refuses the platform operator for any name they have not been granted, so an entry
         * carrying one could HIDE a screen the operator may certainly open.
         */
        $menu->add([
            'title' => __('Support console'),
            'icon' => 'list-search',
            'name' => 'platform-support-console',
            'parent' => 'platform-command',
            'order' => 37,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'platform.support_access_console.index',
            'module' => $module,
            'permission' => ''
        ]);

        /* Revenue and analytics are adjacent ON PURPOSE and in this order: SAAS-007 is the
           separation of platform revenue (what merchants pay Store Syria) from merchant sales
           (what shoppers pay merchants). Naming them one after the other is where an operator
           chooses between them, so the distinction has to be legible at the point of choosing. */
        $menu->add([
            'title' => __('Platform revenue'),
            'icon' => 'receipt',
            'name' => 'platform-revenue',
            'parent' => 'platform-command',
            'order' => 40,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'platform.revenue',
            'module' => $module,
            'permission' => ''
        ]);

        $menu->add([
            'title' => __('Platform analytics'),
            /* `chart-bar`: `chart-histogram` has no rule in the pinned webfont either -- see the
               note on the group header above. Latent rather than visible, because a CHILD entry
               renders no `<i>` in `menu-tree.blade.php`; the value was still wrong, and
               `MerchantPageDirectory` hands this same key to anything that lists a page by icon. */
            'icon' => 'chart-bar',
            'name' => 'platform-analytics',
            'parent' => 'platform-command',
            'order' => 50,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'platform.analytics',
            'module' => $module,
            'permission' => ''
        ]);

        $menu->add([
            'title' => __('Platform resources'),
            'icon' => 'server',
            'name' => 'platform-resources',
            'parent' => 'platform-command',
            'order' => 60,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'platform.resources',
            'module' => $module,
            'permission' => ''
        ]);

        /*
         * NAV-004 -- THE SHARED INFRASTRUCTURE AND ITS HISTORY, directly after the one host's own
         * load, because the three are read together and are one word apart in their labels.
         * "Platform resources" is THIS machine (load, memory, disk); "Platform operations" is the
         * shared database, the queues and which integrations are configured or failing;
         * "Platform incidents" is what went wrong and what was done about it. An operator
         * diagnosing a slow platform wants all three, in that order, and each sentence on the
         * dashboard panel names the word that tells it from its neighbours.
         *
         * `platform.operations` and `platform.incidents.index` shipped with no navigation entry
         * for the same reason as the two queues above: a different workstream built each one.
         *
         * `alert-triangle` ON THE INCIDENT LOG IS THE SUBJECT, NOT A SEVERITY. Nothing on this
         * platform alerts anybody -- the screen itself says so, and a test asserts it -- so the
         * glyph must not be read as "there is something wrong right now". The label carries the
         * meaning; the icon is the category.
         */
        $menu->add([
            'title' => __('Platform operations'),
            'icon' => 'database',
            'name' => 'platform-operations',
            'parent' => 'platform-command',
            'order' => 70,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'platform.operations',
            'module' => $module,
            'permission' => ''
        ]);

        $menu->add([
            'title' => __('Platform incidents'),
            'icon' => 'alert-triangle',
            'name' => 'platform-incidents',
            'parent' => 'platform-command',
            'order' => 80,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'platform.incidents.index',
            'module' => $module,
            'permission' => ''
        ]);

        $menu->add([
            'title' => __('Official website content'),
            'icon' => 'world',
            'name' => 'platform-site-content',
            'parent' => 'platform-command',
            'order' => 90,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'platform.site_content.index',
            'module' => $module,
            'permission' => ''
        ]);

        $menu->add([
            'title' => __('Documentation Center'),
            'icon' => 'book',
            'name' => 'platform-documentation',
            'parent' => 'platform-command',
            'order' => 100,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'platform.documentation.index',
            'module' => $module,
            'permission' => ''
        ]);

        /*
         * PHASE 06 `CTRL-001`/`002`/`003`, AND THIS IS A CROSS-AGENT DEPENDENCY BEING DISCHARGED
         * RATHER THAN A DECISION BEING REVISITED.
         *
         * `ws/p6-ctrl` linked both screens from the operator's dashboard and deliberately added
         * nothing here, recording in `superadmin/dashboard.blade.php` that "THE OPERATOR'S SIDEBAR
         * IS SOMEBODY ELSE'S FILE ... a sidebar entry is recorded as a cross-agent dependency".
         * That was the right call on its own base. It is not sufficient any more:
         * `OperatorPlatformNavigationTest::test_every_platform_wide_operator_screen_is_in_the_operators_navigation`
         * landed since, and it asserts that EVERY platform-wide operator route is named here --
         * "a built screen nobody can find is not delivered" (ADM-001). So the deferral is
         * discharged at the merge, which is where the two halves of it finally meet.
         *
         * `ORDER 110 AND 120, NOT 7 AND 8.` This file's `platform-command` orders are 1..6 on this
         * branch and 10..100 on `int/checkpoint`, where `NAV-004` renumbered them while adding the
         * four screens that were missing for the same reason. 110 and 120 are free in BOTH, so
         * these two entries compose with that change as a union instead of colliding with it --
         * which is the whole lesson of the merge this commit belongs to.
         *
         * `toggle-right` AND `tool`: the subject, not a state. Neither glyph may read as "a
         * feature is on" or "the platform is down right now" -- the label carries the meaning,
         * for the reason `NAV-004` gives about `alert-triangle` on the incident log.
         */
        $menu->add([
            'title' => __('Feature control'),
            'icon' => 'toggle-right',
            'name' => 'platform-feature-control',
            'parent' => 'platform-command',
            'order' => 110,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'platform.feature_control.index',
            'module' => $module,
            'permission' => ''
        ]);

        $menu->add([
            'title' => __('Maintenance announcements'),
            'icon' => 'tool',
            'name' => 'platform-maintenance',
            'parent' => 'platform-command',
            'order' => 120,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'platform.maintenance.index',
            'module' => $module,
            'permission' => ''
        ]);

        /*
         * `J46` -- RELEASE NOTES, AND IT IS THE MECHANISM ABOVE FIRING AGAIN RATHER THAN A NEW
         * DECISION. `platform/release-notes` arrived on 2026-12-02 behind `PlatformOperatorOnly`,
         * of exactly the shape this group's census computes, with no entry here -- so it was
         * reachable only by typing the uri, which is the eleventh instance of the thing NAV-004
         * recorded four of. `OperatorPlatformNavigationTest` named it; nothing in that file
         * changed to make this pass.
         *
         * DIRECTLY AFTER THE MAINTENANCE ANNOUNCEMENTS, because the two are the operator's only
         * entries here that WRITE something every merchant then reads, and they are the pair most
         * easily confused: an announcement is about the platform being WORKED ON, a release note
         * is about the product having CHANGED. Neighbours, so the choice is made at the point of
         * choosing, which is the reason revenue and analytics sit together above.
         *
         * `130` AND NOT A RENUMBERING, for the reason the support-access note gives: `menuTree()`'s
         * comparator is `$a['order'] - $b['order']` returned to `usort`, so an integer appends
         * cleanly while a fractional order would be cast to int and read as a tie.
         *
         * `news` AND THE NAME WAS GREPPED OUT OF THE STYLESHEET, not out of Tabler's
         * documentation: `.ti-news` is present in `public/assets/fonts/tabler-icons.min.css`, the
         * one icon sheet the layout loads, and two of this group's names were absent from that
         * pinned build while Tabler's own site listed both. `NavigationIconGlyphsResolveTest` asks
         * the stylesheet.
         *
         * `__('Release notes')` IS THE SCREEN'S OWN TITLE, already declared in both catalogues
         * (`ملاحظات الإصدار`) by the slice that built it -- so the sidebar and the page a click
         * lands on read the same words in both languages, and `OperatorPlatformGroupLabelsTest`
         * has an Arabic value to find rather than an English key rendering by accident.
         */
        $menu->add([
            'title' => __('Release notes'),
            'icon' => 'news',
            'name' => 'platform-release-notes',
            'parent' => 'platform-command',
            'order' => 130,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'platform.release_notes.index',
            'module' => $module,
            'permission' => ''
        ]);

        /*
         * `P01-LEDGER-SEC-32` (d) — THE HOST-CLAIM RELEASE PATH, owner decision `D4`.
         *
         * THIS ENTRY IS NOT OPTIONAL AND THE TEST THAT SAYS SO IS NOT MINE:
         * `OperatorPlatformNavigationTest::test_every_platform_wide_operator_screen_is_in_the_operators_navigation`
         * asserts that EVERY platform-wide operator route is named in this file — "a built screen
         * nobody can find is not delivered" (`ADM-001`). So adding the route without adding this
         * would have reddened a test in a file the route change does not touch, which is the
         * census-breaks-in-somebody-else's-file shape `CLAUDE.md` records.
         *
         * `ORDER 140`, the next free value after 130 on this branch. `NAV-004` records that these
         * orders were renumbered 1..6 -> 10..100 on another branch precisely so additions compose
         * as a union rather than collide; 140 is free in both.
         *
         * `certificate` IS THE SUBJECT — a claim of ownership — AND NOT A STATE. It must not read
         * as "verified" or "secure": the screen lists claims that have NEVER been proven, and a
         * padlock glyph beside them would assert the opposite of what the rows say. The glyph
         * resolves in the pinned `tabler-icons.min.css` (`NavigationIconGlyphsResolveTest` asks the
         * stylesheet, not Tabler's website, because the two have disagreed).
         *
         * `__('Domain claims')` is the screen's own title and is declared in BOTH catalogues by
         * the slice that built it (`مطالبات النطاقات`), so the sidebar and the page read the same
         * words in Arabic — `OperatorPlatformGroupLabelsTest` needs a real Arabic value rather
         * than an English key rendering by accident.
         */
        $menu->add([
            'title' => __('Domain claims'),
            'icon' => 'certificate',
            'name' => 'platform-host-claims',
            'parent' => 'platform-command',
            'order' => 140,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'platform.host-claims.index',
            'module' => $module,
            'permission' => ''
        ]);

        /*
         * `P01-F7` — THE SECURITY LOG READER.
         *
         * AGAIN NOT OPTIONAL, and again the test is not mine:
         * `OperatorPlatformNavigationTest::test_every_platform_wide_operator_screen_is_in_the_operators_navigation`
         * computes its subject set from the route table — every parameterless `platform/<x>` GET
         * route an anonymous visitor cannot open — so declaring `platform/security-log` without
         * this entry would redden a census in a file the route change does not touch. That is the
         * eleventh-instance mechanism the release-notes note above records, and it is cheaper to
         * discharge it in the same slice than to be named by it.
         *
         * `ORDER 150`, the next free value after 140 here. The renumbering `NAV-004` performed on
         * another branch took these to 10..100, so 150 is free in both and the two compose as a
         * union rather than collide.
         *
         * `shield-lock` IS THE SUBJECT AND NOT A STATE, which is the rule `certificate` above and
         * `alert-triangle` on the incident log were both chosen by: this screen lists lines that
         * may include real refusals and real failures, so a glyph reading "you are secure" would
         * assert the opposite of what the rows can say, and a warning triangle would assert there
         * is something wrong when the usual answer is an empty list. A shield with a lock is the
         * subject — the security log — and the label carries the meaning. Grepped out of
         * `public/assets/fonts/tabler-icons.min.css`, the one icon sheet the layout loads, because
         * `NavigationIconGlyphsResolveTest` asks that pinned build and not Tabler's website: the
         * two have disagreed, and two of this group's names were absent from the build while the
         * site listed them.
         *
         * `__('Security log')` is the screen's own title, declared in BOTH catalogues by this
         * slice (`سجل الأمان`), so the sidebar and the page a click lands on read the same words
         * in Arabic — `OperatorPlatformGroupLabelsTest` needs a real Arabic value rather than an
         * English key rendering by accident.
         */
        $menu->add([
            'title' => __('Security log'),
            'icon' => 'shield-lock',
            'name' => 'platform-security-log',
            'parent' => 'platform-command',
            'order' => 150,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'platform.security-log.index',
            'module' => $module,
            'permission' => ''
        ]);

        /*
         * `IAM-001` — OPERATOR STAFF, LAST IN THE GROUP AND ORDER 160.
         *
         * `OperatorPlatformNavigationTest::test_every_platform_wide_operator_screen_is_in_the_
         * operators_navigation` computes its set from the booted route table — every GET route
         * carrying `PlatformOperatorOnly` whose uri is `platform/<one segment>` with no parameter —
         * so `platform/staff` is in that set and this entry is what keeps it reachable rather than
         * URI-only. Four screens shipped unreachable before that mechanism existed; this one does
         * not.
         *
         * LAST, not first, and that is a reading of what an operator comes here to do: the twelve
         * screens above are the platform's work, and deciding who may see them is a quarterly act.
         * **ORDER 160 AND NOT THE 140 THIS NOTE WAS WRITTEN WITH, renumbered at the merge and
         * recorded here because the collision is the whole reason the value is arbitrary.** Two
         * branches each took "the next free value after 130" and both wrote 140 — `platform-host-claims`
         * above and this entry — which `menuTree()`'s comparator cannot separate at all: a tie
         * returns 0 and `usort` is not stable, so the two would have ordered by whichever the
         * event handler happened to add first and no test asserts that. 160 is the next free value
         * after `platform-security-log` at 150, which keeps the reading below true (this is still
         * last in the group) and keeps all three entries present, which is what the navigation
         * census actually requires. The `order` runs on the group's tens, which `menuTree()`'s comparator
         * (`$a['order'] - $b['order']`, returned to `usort`) can separate — a fractional order
         * would be cast to int and read as a tie.
         *
         * `lock-access` AND THE NAME WAS GREPPED OUT OF THE STYLESHEET, not out of Tabler's
         * documentation: `.ti-lock-access` is present in `public/assets/fonts/tabler-icons.min.css`,
         * the one icon sheet the layout loads, while `users-group`, `user-shield`, `user-cog` and
         * `id-badge-2` are all ABSENT from that pinned build and Tabler's own site lists every one
         * of them. Measured, because an icon name is not checkable by eye;
         * `NavigationIconGlyphsResolveTest` asks the stylesheet.
         *
         * `'permission' => ''` LIKE EVERY SIBLING, and here the reason is the requirement's own:
         * `isAbleTo()` refuses the platform operator for any name they were not granted, so a
         * permission on this entry could HIDE the screen from the only person allowed to open it.
         * The gate is identity — `PlatformOperatorOnly` plus the handler's full-operator test — and
         * `getMenu()` fires `SuperAdminMenuEvent` only for `type == 'super admin'`, so this entry
         * cannot appear in a merchant's menu at all.
         *
         * **A SCOPED OPERATOR SEES THIS ENTRY AND IS REFUSED THE SCREEN, DELIBERATELY RATHER THAN
         * BY OVERSIGHT.** `Menu::permits()` asks about the module and the permission, and neither
         * knows about capabilities; hiding the entry would need a third kind of gate in the menu
         * layer. Being told *"your delegated platform access does not include managing operator
         * staff"* is better for the person than a sidebar that silently differs from a colleague's
         * and leaves them unable to ask for what they cannot see. The refusal names the capability
         * for exactly that reason.
         */
        $menu->add([
            'title' => __('Operator staff'),
            'icon' => 'lock-access',
            'name' => 'platform-staff',
            'parent' => 'platform-command',
            'order' => 160,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'platform.staff.index',
            'module' => $module,
            'permission' => ''
        ]);

        /*
         * `IAM-001` — OPERATOR ACCESS. «صلاحيات دقيقة لموظفي Super Admin.»
         *
         * [p-h-saas integration 2026-12-07] `platform/operator-access` (OperatorAccessController) is
         * a DISTINCT screen from `platform/staff` (OperatorStaffController) above — the merged route
         * table carries both, so the navigation census requires a menu entry for each. ORDER 170,
         * the next free value after `platform-staff` at 160; the p-h-saas branch wrote 140 against
         * its own base, renumbered here at the merge for the same reason host-claims/security-log/
         * staff were renumbered 140/150/160 (a tie in `menuTree()`'s comparator returns 0 and
         * `usort` is not stable).
         *
         * NO `permission` KEY, like every sibling here: the group is gated by `users.type` through
         * `PlatformOperatorOnly`, never by a permission name a merchant could self-assign. The
         * route's own middleware also refuses every RESTRICTED operator — `operator-access` is the
         * one area `OperatorAreas` will not make grantable — so a scoped staff account shown this
         * entry still cannot open it; being told why is better than a silently-differing sidebar.
         *
         * `shield-lock` resolves in the pinned `tabler-icons.min.css` (`.ti-shield-lock`), the one
         * icon sheet the layout loads; `NavigationIconGlyphsResolveTest` asks that build.
         * `__('Operator access')` is the screen's own title, declared in both catalogues
         * (`وصول المشغّلين`), so the sidebar and the page read the same words in both languages.
         */
        $menu->add([
            'title' => __('Operator access'),
            'icon' => 'shield-lock',
            'name' => 'platform-operator-access',
            'parent' => 'platform-command',
            'order' => 170,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'platform.operator-access.index',
            'module' => $module,
            'permission' => ''
        ]);

        $menu->add([
            'title' => __('Users'),
            'icon' => 'user',
            'name' => 'users',
            'parent' => null,
            'order' => 80,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'stores.index',
            'module' => $module,
            'permission' => 'Manage User'
        ]);



        $menu->add([
            'title' => __('Coupons'),
            'icon' => 'gift',
            'name' => 'coupon',
            'parent' => null,
            'order' => 100,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'plan-coupon.index',
            'module' => $module,
            'permission' => 'Manage Coupon'
        ]);

        $menu->add([
            'title' => __('Plan'),
            'icon' => 'trophy',
            'name' => 'plan',
            'parent' => null,
            'order' => 120,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'plan.index',
            'module' => $module,
            'permission' => 'Manage Plan'
        ]);

        $menu->add([
            'title' => __('Plan Request'),
            'icon' => 'arrow-up-right-circle',
            'name' => 'planrequest',
            'parent' => null,
            'order' => 140,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'plan-request.index',
            'module' => $module,
            'permission' => 'Manage Plan Request'
        ]);

        $menu->add([
            'title' => __('Email Templates'),
            'icon' => 'mail',
            'name' => 'email-templates',
            'parent' => null,
            'order' => 160,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'email_template',
            'module' => $module,
            'permission' => 'Manage Email Template'
        ]);
        
        $menu->add([
            'title' => __('Settings'),
            'icon' => 'settings',
            'name' => 'settings',
            'parent' => null,
            'order' => 300,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'setting.index',
            'module' => $module,
            'permission' => 'Manage Setting'
        ]);

        $menu->add([
            'title' => __('Country'),
            'icon' => 'current-location',
            'name' => 'country',
            'parent' => null,
            'order' => 200,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'countries.index',
            'module' => $module,
            'permission' => 'Manage Country'
        ]);
        
        $menu->add([
            'title' => __('Currency'),
            'icon' => 'currency-dollar',
            'name' => 'currency',
            'parent' => null,
            'order' => 210,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'currency.index',
            'module' => $module,
            'permission' => 'Manage currency'
        ]);
    }
}
