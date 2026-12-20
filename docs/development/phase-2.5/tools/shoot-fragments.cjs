/**
 * CAPTURE AND MEASURE AN HTML FRAGMENT, in the container its parent page injects it into.
 *
 * WHY THESE CANNOT BE DRIVEN AS ROUTES. `/order-preview/{id}`, `/product-preview/{id}`,
 * `/orders/order_view/{id}` and `/user-info/{id}` each answer HTTP 200 with a body that has no
 * `<html dir>` and no theme stylesheet, because they are not pages -- the parent page's
 * JavaScript fetches them and writes them into a side panel or a modal. Driven as routes,
 * `render-matrix.cjs` correctly fails its direction and theme premises on them, and a capture
 * taken anyway is a screenshot of unstyled markup on a white page. That is not what any merchant
 * sees, so it is not evidence about the surface.
 *
 * TWO CONTAINERS, ONE MECHANISM. The design system's panel (`data-ss-panel-open` +
 * `data-ss-panel-url`, loaded by `public/js/store-syria-ds.js:273`) and the Bootstrap modal
 * (`data-ajax-popup`, loaded by `public/js/custom.js:138`) differ only in which element ends up
 * holding the markup, so one harness takes the container as configuration.
 *
 * WHAT IS MEASURED, scoped to the container rather than the page, because the shell around it is
 * already verified and its findings would drown the fragment's own:
 *
 *   contrast   every text node against its composited background, WCAG 1.4.3 floors
 *   overflow   anything past the container's own box -- off-frame in a screenshot by definition
 *   latin      Latin-script words in the Arabic UI, minus merchant data already on the page
 *   nameless   controls with no accessible name
 *
 * PREMISES, because an empty panel photographs as a tidy empty panel:
 *   - the landed path is the requested parent path (a `redirect()->back()` refusal keeps the
 *     previous page's legitimate title -- see PHASE-2.5-DEV-FIXTURE-PERMISSIONS.md)
 *   - a visible trigger exists outside the shell's Quick Add menu
 *   - the container is visible AND holds real text with no loading placeholder left
 *
 * usage:
 *   node shoot-fragments.cjs --out <dir>
 *   node shoot-fragments.cjs --out <dir> --only order-preview
 */
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const fs = require('fs');
const { writeSidecar } = require('./capture-assertion.cjs');
const path = require('path');

const argv = process.argv.slice(2);
const arg = (k, d) => { const i = argv.indexOf('--' + k); return i >= 0 ? argv[i + 1] : d; };

/*
 * THE REPOSITORY ROOT IS A FLAG, AND THAT IS NOT A CONVENIENCE.
 *
 * This read `const REPO = '/home/user/syriastore98'`. Run from a git worktree it therefore opened
 * `/home/user/syriastore98/database/p2dev.sqlite` — ANOTHER CHECKOUT'S fixture — for both the
 * order lookup and every `set-admin-preview-state.php` call. MEASURED on 2026-11-30 from
 * `/home/user/wt/prem`: SQLite created that path as an empty file, `fixtureOrderId()` died with
 * "no such table: orders", and the run continued with `{orderEnc}` unresolved. Had the other
 * checkout held a populated fixture it would have been WORSE than a crash: the preview state
 * would have been written there and this run would have photographed whatever theme the local
 * server happened to be serving, which is the "my dark screenshots were not dark" failure
 * `serve-dev.sh` already records.
 *
 * Four directories up from docs/development/phase-2.5/tools/ is this file's own repository root,
 * which is the right default for a tool that lives inside the tree it measures. Same remedy, and
 * same reason, as `measure-shared-chrome.cjs`.
 */
const REPO = path.resolve(arg('repo', path.join(__dirname, '../../../..')));
const BASE = arg('base', 'http://127.0.0.1:8899');
const EMAIL = arg('email', 'merchant@example.test');
const PASSWORD = arg('password', 'password');
const STORE = arg('store', '1');
const OUT = arg('out', '/tmp/fragments');
const ONLY = arg('only', '').split(',').map(s => s.trim()).filter(Boolean);
const STATE_TOOL = path.join(REPO, 'docs/development/phase-2/tools/set-admin-preview-state.php');

/*
 * COMPUTED ONCE. Each call boots the whole framework, and a full run drives 4 combinations over
 * every surface, so resolving this per navigation would be dozens of boots for one constant.
 *
 * A FAILURE HERE IS NOT FATAL. Only the `{orderEnc}` surfaces need it; the other two dozen do not,
 * and dying at startup would turn "one surface has no fixture order" into "the run produced
 * nothing". It is set to null and the surfaces that need it report a premise failure by name,
 * which is the distinction between a missing surface and a missing harness that this project keeps
 * being bitten by.
 */
let ORDER_ENC = null;

try {
  const plain = fixtureOrderId();

  if (plain && plain !== '0') {
    ORDER_ENC = encryptOrderId(plain);
  }
} catch (e) {
  ORDER_ENC = null;
}

if (ORDER_ENC === null) {
  console.log('NOTE: no fixture order resolved, so the {orderEnc} surfaces will report a premise failure.');
}

/**
 * `{orderEnc}` IN A ROUTE, because three of these surfaces live behind an ENCRYPTED id.
 *
 * `order-view/{id}` and `order-receipt/{id}` both open `Crypt::decrypt($id)`
 * (OrderController.php:819 and :1258), and the list screens link them with
 * `Crypt::encrypt($order->id)` (order/action.blade.php:78, order/view.blade.php:31). A plain
 * integer is NOT a shorter spelling of the same thing: probe-package-c-reachability.cjs measured
 * three such routes answering 200 back on /dashboard from a caught DecryptException and two
 * answering an uncaught 500. Two of the three were surfaces the matrix already records as
 * verified, so the obvious reading was that something had broken. Nothing had -- the probe was
 * asking with a token the application cannot decrypt.
 *
 * The token is generated by booting the real application so the real APP_KEY is used; a
 * hand-built one would not decrypt. CLAUDE.md records that APP_KEY is in git history and
 * unrotated, so this is an ENCODING and not a control -- a recorded security finding, and not
 * this harness's business. What matters here is only that it is the URL FORMAT the screens need.
 */
/*
 * APP_KEY HAS TO BE PASSED IN, AND WITHOUT IT THIS HARNESS FAILS IN A WAY THAT READS AS DATA LOSS.
 *
 * There is no `.env` in this repository (`.env.testing` is tracked and is what the suite uses), so
 * a bare `php -r` that boots the framework throws MissingAppKeyException. MEASURED 2026-12-01: the
 * first unfiltered run died inside `encryptOrderId()`, `ORDER_ENC` fell to null, and the run then
 * printed "no fixture order resolved, so the {orderEnc} surfaces will report a premise failure" --
 * which reads like a fixture with no orders rather than a harness with no key.
 *
 * The key comes from the TRACKED `.env.testing`, whose APP_KEY is an all-zeros placeholder and not
 * a secret. Nothing is written and no file is created. `serve-dev.sh` records the same remedy for
 * the same reason, and this is the second place that needed it.
 */
function appKey() {
  if (process.env.APP_KEY) return process.env.APP_KEY;
  try {
    const line = fs.readFileSync(path.join(REPO, '.env.testing'), 'utf8')
      .split('\n').find(l => l.startsWith('APP_KEY='));
    return line ? line.slice('APP_KEY='.length).trim() : '';
  } catch (e) {
    return '';
  }
}

function encryptOrderId(plainId) {
  const php = `
    require '${REPO}/vendor/autoload.php';
    $app = require_once '${REPO}/bootstrap/app.php';
    $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
    echo Illuminate\\Support\\Facades\\Crypt::encrypt(${JSON.stringify(String(plainId))});
  `;
  return execFileSync('php', ['-r', php], {
    encoding: 'utf8',
    env: Object.assign({}, process.env, {
      DB_CONNECTION: 'sqlite',
      DB_DATABASE: path.join(REPO, 'database/p2dev.sqlite'),
      CACHE_STORE: 'file',
      SESSION_DRIVER: 'file',
      APP_KEY: appKey(),
    }),
  }).trim();
}

/** The lowest order id in the fixture store -- the one the notes above were seeded onto. */
function fixtureOrderId() {
  const php = `
    $pdo = new PDO('sqlite:' . ${JSON.stringify(REPO + '/database/p2dev.sqlite')});
    echo (int) $pdo->query('SELECT MIN(id) FROM orders WHERE store_id = ' . (int) ${JSON.stringify(STORE)})->fetchColumn();
  `;
  return execFileSync('php', ['-r', php], { encoding: 'utf8' }).trim();
}

/**
 * Each entry is one matrix row.
 *
 *   route      the PARENT page, which is what gets navigated to
 *   trigger    the control that loads the fragment
 *   container  where the markup lands, and what gets captured
 */
const SURFACES = [
  {
    slug: 'order-preview-panel',
    route: '/order',
    trigger: '[data-ss-panel-url*="order-preview"]',
    container: '#ss-order-preview-panel',
  },
  {
    slug: 'product-preview-panel',
    route: '/product',
    trigger: '[data-ss-panel-url*="product-preview"]',
    container: '#ss-product-preview-panel',
  },
  {
    slug: 'order-view-modal',
    route: '/order',
    trigger: 'button[data-url*="order_view"], a[data-url*="order_view"]',
    container: '#commanModel',
  },

  // ---- P2.5-WEB-SWEEP follow-up: the fragments the 2026-11-10 route sweep identified ---------
  //
  // Each of these scored EXACTLY 1/4 when driven as a URL, always `en-ltr-light`, which is the
  // fingerprint of a document fragment rather than a partial failure: the response carries no
  // `<html>` element, so `dir` reads null (null !== 'rtl' fails both Arabic rows) and no dark
  // stylesheet is linked (fails both dark rows), leaving the one combination that asks for
  // neither to pass by coincidence. They are captured here, in place, inside the page that
  // actually asks for them.
  //
  // THE CHART BODIES LOAD THEMSELVES. `fetchData(...)` runs on document-ready
  // (sale_by_category.blade.php:159, sale_by_brand.blade.php:175) and replaces `.chart_data`.
  // There is no trigger to click and no table to wait for.
  {
    slug: 'category-sales-body',
    route: '/category-order-sale-reports',
    container: '.chart_data',
    waitForRows: false,
  },
  {
    slug: 'brand-sales-body',
    route: '/Brand-order-sale-reports',
    container: '.chart_data',
    waitForRows: false,
  },
  /*
   * P2.5-REPORT-BODIES (2026-12-17): the last three PENDING report fragments.
   *
   * These were BLOCKED, then PENDING, for the same reason for five weeks: the 2026-11-10 sweep
   * got HTTP 500 from all three because ReportController built its buckets out of MySQL-only
   * date functions against the SQLite dev fixture. The controller was rewritten to portable
   * builder calls on 2026-12-01, so the host page's document-ready fetch now succeeds and the
   * fragment really lands in `.chart_data`. Measured here before these targets were written,
   * with the fixture signed in: one `.chart_data` per page, 1169px wide, 942-1217px tall,
   * carrying 2 / 2 / 1 captioned tables and 1160 / 2631 / 2587 characters of text.
   *
   * They are clipped rather than claimed off a whole-page shot because that is the standard the
   * sibling fragment rows already meet -- `brand-sales-body` and `category-sales-body` directly
   * above -- and a page screenshot is evidence for the host, not for the fragment. The 2026-11-10
   * captures of these same three HOST pages are already claimed by their own page rows, and they
   * show the page with an EMPTY body, because the fetch behind it was answering 500.
   */
  {
    slug: 'customer-report-body',
    route: '/reports',
    container: '.chart_data',
    waitForRows: false,
  },
  {
    slug: 'sales-report-body',
    route: '/order-reports',
    container: '.chart_data',
    waitForRows: false,
  },
  {
    slug: 'sales-report-bar-body',
    route: '/order-reports-data',
    container: '.chart_data',
    waitForRows: false,
  },
  /*
   * THE PRODUCT SALES BODY, which completes inventory row 245 ("Category / Product sales bodies").
   *
   * That row names two routes, `category-order-reports` and `product-order-reports`, and only the
   * first was being captured -- by `category-sales-body` above, because
   * `/category-order-sale-reports` is the page whose document-ready `fetchData()` asks for it.
   * The product half has its own host page, `/product-order-sale-reports`
   * (routes/web.php:1120 -> ReportController::OrderSaleProductReport, which renders
   * `reports.sale_by_product`), and it self-loads the same way: `fetchData(...)` at
   * sale_by_product.blade.php:164 replaces `.chart_data` with `data.html` from
   * `/product-order-reports`.
   *
   * The row was nearly classified OUT OF SCOPE on the grounds that both handlers
   * `return response()->json($return)` and never a view. THAT READING WAS WRONG, and checking it
   * is what caught it: `$return['html']` is assigned from
   * `view('reports.order_product_chart', ...)->render()` (ReportController.php:1822, and :2294 for
   * the category side), so the JSON *carries* the rendered fragment and `.chart_data` puts it on
   * screen. A handler that returns JSON is not the same claim as a surface that has no markup.
   */
  {
    slug: 'product-sales-body',
    route: '/product-order-sale-reports',
    container: '.chart_data',
    waitForRows: false,
  },

  // THE STOCK ROW PAYLOADS are three DataTables inside one 3-tab shell
  // (reports/stock_report.blade.php:160-235). Each tab's table fetches its own route
  // (stockReport.lowStock / .outOfStock / .mostStocked at :265, :325, :388), so the fragment is
  // the table body and the trigger is the pill that reveals it. Low-stock is the default tab;
  // its pill is clicked anyway so all three are driven the same way.
  {
    slug: 'stock-low-rows',
    route: '/stock-reports',
    trigger: 'a[data-bs-target="#pills-low-stock"]',
    container: '#low-stock-table',
  },
  {
    slug: 'stock-out-rows',
    route: '/stock-reports',
    trigger: 'a[data-bs-target="#pills-out-of-stock"]',
    container: '#out-of-stock-table',
  },
  {
    slug: 'stock-most-rows',
    route: '/stock-reports',
    trigger: 'a[data-bs-target="#pills-most-stocked"]',
    container: '#most-stocked-table',
  },

  // ---- P2.5-P1 (2026-11-10): components that render on load, clipped to their own box -------
  //
  // Each of these is a COMPONENT row in the inventory, not a page, so a capture of the host
  // screen would be evidence for the host and not for the component. The harness clips the
  // container's own bounding box, which is what makes these claimable separately.

  // The DataTable component itself. `/product` is the richest host (11 columns) and carries the
  // toolbar, the column chooser, the density control, the sticky trailing action column and the
  // info/pagination line -- all of which are the component, not the page.
  { slug: 'x-datatable', route: '/product', container: '.card.ss-dt-card' },

  // The product list's filter bar, server-rendered on load.
  {
    slug: 'product-filter-bar',
    route: '/product',
    container: 'form[data-ss-product-filters]',
    waitForRows: false,
  },
  // ...and the same bar with filters APPLIED, which is a materially different picture: the
  // filter-summary receipt renders at the top, the selects carry their values, and the Clear
  // control appears. One state proves only that state.
  {
    slug: 'product-filter-bar-applied',
    route: '/product?ss_status=1&ss_stock=low&ss_apply=1',
    container: 'form[data-ss-product-filters]',
    waitForRows: false,
  },

  // The order filter bar, and its saved-views strip. The query string is load-bearing twice:
  // it makes the current-filter set non-empty, so the save box and Clear link render, and it
  // makes the filter-summary receipt render inside the bar.
  {
    slug: 'order-filter-bar',
    route: '/order?ss_status=1&ss_apply=1',
    container: 'form[data-ss-order-filters]',
    waitForRows: false,
  },
  {
    slug: 'order-saved-views',
    route: '/order?ss_status=1&ss_apply=1',
    container: '.ss-filterbar__saved',
    waitForRows: false,
  },

  // The customer list's status cell -- a switch plus a badge. Dark-mode switch contrast is the
  // known risk on this shape (the bottom-sheet switches measured 1.09:1 for exactly this reason),
  // so it is clipped as its own surface rather than read off the row capture.
  {
    slug: 'customer-status-toggle',
    route: '/customer',
    // Resolved by what the cell CONTAINS AND ITS STATE, not by its position.
    //
    // Two earlier selectors failed for two different reasons and both were informative.
    // `td:nth-last-child(2)` picked a neighbouring column -- 5 characters of text and no
    // control. Adding `tr:first-child` then found nothing at all, because the first row in this
    // fixture is a GUEST: customer/status.blade.php renders the switch only when the viewer has
    // `Status Customer` AND `regiester_date` is not null, and a guest gets a read-only badge
    // instead. The fixture holds 4 customers, 3 registered (one of them status=0) and 1 guest.
    //
    // So the three arms are selected by state, which is also the only way to be sure which
    // picture is which: a switch has no text, so ON and OFF are the same string.
    container: '#customer-table td:has(.page-checkbox:checked)',
  },
  {
    slug: 'customer-status-toggle-off',
    route: '/customer',
    container: '#customer-table td:has(.page-checkbox:not(:checked))',
  },
  {
    slug: 'customer-status-guest',
    route: '/customer',
    container: '#customer-table td:has(.ss-badge__dot)',
    // "Guest" is five characters and a badge is a <span>, not a control, so this arm meets
    // neither the 20-character floor nor the control test. The floor is declared here rather
    // than widened globally: a surface that knows it is a word-long badge can say so, and every
    // other surface keeps the stricter default.
    minText: 3,
  },

  // The variant delete confirmation. The saved-variant panel fetches itself on document-ready
  // (product/edit.blade.php:857), so the trigger exists without any fixture work. The dialog is
  // captured OPEN and never confirmed -- confirming would really delete the variant.
  // ---- P2.5 CLOSURE WAVE (2026-11-10): the last inventory rows that needed a harness ---------
  //
  // Each of these was PENDING for a MECHANICAL reason, not a design one: the surface had no
  // selector, no data, or no reachable URL. Those are the "evidence or capture gaps" this wave
  // was authorised to resolve, and each is named below with the gap it had.

  /*
   * THE FLASH-SALE STATUS CELL. Gap: no selector -- `text-center` is shared across columns and
   * DataTables adds no per-column class, so there was nothing to clip to. FlashSaleDataTable.php
   * now carries `ss-flashsale-status-cell` as a styling-free capture hook.
   *
   * The cell was ALSO repaired in this wave: the switch had no accessible name, and it rendered a
   * live switch for viewers `FlashSaleController::updateStatus` answers 403 (anyone without
   * `Edit Flash Sale`, AND the platform operator, whom that gate refuses by name). The fixture
   * merchant HOLDS `Edit Flash Sale`, so these captures show the switch limb; the badge limb is
   * covered by the unit test rather than a picture, because granting the fixture less in order to
   * photograph it would change every other capture in the run.
   */
  {
    slug: 'flash-sale-status-cell',
    route: '/flash-sale',
    container: 'td.ss-flashsale-status-cell',
  },

  /*
   * THE ORDER NOTE AUTHOR. Gap: NO DATA. All 56 `order_notes` rows in the fixture carried
   * `created_by = NULL`, and `order/partials/note-author.blade.php` renders an author if and only
   * if one was recorded -- so the partial rendered nothing on every row and there was no screen.
   * `seed-dev-closure-rows.php` now seeds three authored notes covering the partial's three
   * non-empty outcomes (named tenant author, withheld operator author, absent author), which sit
   * in the timeline beside the unauthored system notes.
   *
   * The container is the Order Notes card body (order/view.blade.php:604-608), so the clip is the
   * timeline rather than the whole detail page -- the inventory tracks this as a partial.
   */
  {
    slug: 'order-note-author',
    route: '/order-view/{orderEnc}',
    container: '.ss-card__body',
    waitForRows: false,
  },

  /*
   * THE THREE FINANCE MODALS. Gap: the matrix rows name POST routes
   * (`finance.add.balance`, `finance.deduct.balance`, `finance.withdrawal.request`), which is why
   * they read as uncapturable -- but the MODALS are plain Bootstrap dialogs already in the DOM of
   * `/finance` (finance/index.blade.php:485, :516, :550), opened by buttons at :59, :66 and :73.
   * No AJAX, no URL: a click is the whole mechanism.
   *
   * They need the six finance permissions, which `grant-dev-finance-permissions.php` grants to the
   * fixture merchant; without them the page refuses and `redirect()->back()` photographs the
   * previous screen, which is the trap PHASE-2.5-DEV-FIXTURE-PERMISSIONS.md records.
   */
  {
    slug: 'finance-add-balance-modal',
    route: '/finance',
    trigger: '[data-bs-target="#addBalanceModal"]',
    container: '#addBalanceModal .modal-dialog',
    waitForRows: false,
  },
  {
    slug: 'finance-deduct-balance-modal',
    route: '/finance',
    trigger: '[data-bs-target="#deductBalanceModal"]',
    container: '#deductBalanceModal .modal-dialog',
    waitForRows: false,
  },
  {
    slug: 'finance-withdrawal-request-modal',
    route: '/finance',
    trigger: '[data-bs-target="#withdrawalModal"]',
    container: '#withdrawalModal .modal-dialog',
    waitForRows: false,
  },

  /*
   * THE INLINE ORDER PAYMENT-STATUS CONTROL. Gap: it is a `<form>` in a table cell with no id and
   * no distinguishing class, so it needed naming by its ACTION
   * (finance/index.blade.php:445, gated on `Edit Finance Payment Status` at :444).
   */
  /*
   * `#orders-tab` MUST BE OPENED FIRST, and not opening it is how this surface produced four
   * blank 16x16 tiles that the matrix accepted as evidence.
   *
   * /finance has TWO tables. The transactions one is in `#transactions`, shown by default; the
   * order-financials one -- the only place this form renders -- is in the `#orders` tab-pane
   * (finance/index.blade.php:402), reached by the pill at :203. Unopened, the pane is `.fade` with
   * no `show`, so the form exists in the DOM with a 0x0 rect and `offsetParent === false`.
   *
   * A `steps` entry rather than a `trigger` because the pill is a Bootstrap pill, driven by a
   * click, and `steps` re-queries after it settles.
   */
  {
    slug: 'finance-payment-status-inline',
    route: '/finance',
    steps: ['#orders-tab'],
    container: 'form[action*="order-financial"]',
    waitForRows: false,
  },

  /*
   * THE WITHDRAWAL ROW ACTIONS, approve / pay / reject. The reject arm opens a per-row modal
   * (`#rejectWithdrawalModal{id}`, finance/withdrawals.blade.php:179 and :213), so the trigger is
   * matched on the id PREFIX rather than a fixed id -- a fixed one would break the moment the
   * fixture's withdrawal id changed, and read as "surface missing".
   */
  {
    slug: 'finance-withdrawal-actions',
    route: '/finance/withdrawals',
    container: 'table tbody tr:first-child',
  },
  {
    slug: 'finance-withdrawal-reject-modal',
    route: '/finance/withdrawals',
    trigger: '[data-bs-target^="#rejectWithdrawalModal"]',
    container: '.modal.fade.show .modal-dialog',
  },

  /*
   * THE VARIANT PANELS, all three arms. `attribute_combinations_data.blade.php:398` records that
   * `$('.attribute_combination').html(data)` is the single injection point for all THREE routes,
   * so the container is the same for each and only the arm differs:
   *
   *   saved variants   `/product/{id}/edit` fetches `products.attribute_combination_data` on load
   *   rebuild          changing an attribute on that page PUTs `products.attribute_combination_edit`
   *   create side      `/product/create` POSTs `products.attribute_combination` once an attribute
   *                    is chosen
   *
   * Product 1 already carries 8 `product_variants` rows across 2 attributes, which is why the
   * saved-variant arm needs no trigger -- the same fixture the already-captured
   * `variant-delete-dialog` surface uses.
   */
  {
    slug: 'variant-panels-saved',
    route: '/product/1/edit',
    container: '.attribute_combination',
  },
  /*
   * THE REBUILD ARM -- ONE STEP, and the two-step version is why it photographed an empty panel.
   *
   * Re-firing `change` on `#enable_product_variant` looked harmless, since the box is already
   * checked for a product that has variants. It is not: that handler (edit.blade.php:1037) OPENS
   * with `$('.attribute_combination').hide()` and then calls `attribute_option_data()`, so the
   * panel was torn down and rebuilt from the OPTIONS endpoint rather than the combination one. The
   * container measured 0 characters -- which the harness correctly reported as "fragment never
   * arrived", and which would have read as a broken surface rather than a broken journey.
   *
   * The only step needed is the per-attribute `enable_variation_<id>` box (:670). Its handler is
   * bound on document-ready at :1066, inside the `enable_product_variant` check that is already
   * true, and `change` on it calls `update_attribute()` -> PUT `products.attribute_combination_edit`
   * -> `$('.attribute_combination').html(data)`. Nothing else has to be touched.
   */
  {
    slug: 'variant-panels-rebuild',
    route: '/product/1/edit',
    steps: ['.input-options[class*="enable_variation_"]'],
    container: '.attribute_combination',
  },

  /*
   * THE CREATE ARM, which is the longest journey of the three because nothing is chosen yet:
   * enable variants, pick an attribute (`#attribute_id`, create.blade.php:483 -- its change
   * handler at :836 loads the options), then check the variation box the response renders, whose
   * handler at :905 POSTs `products.attribute_combination`.
   */
  {
    slug: 'variant-panels-create',
    route: '/product/create',
    /*
     * FOUR STEPS, and the fourth was found by reading why the third did nothing.
     *
     * With steps 1, 2 and 4 the container stayed at 0 characters. `update_attribute()` on the
     * create side (create.blade.php:875) OPENS with its own guard:
     *
     *     var variant_val = $('.attribute option:selected').toArray().map(i => i.text).join();
     *     if (variant_val == '') { return; }
     *
     * `.attribute` is not `#attribute_id`. `#attribute_id` chooses WHICH ATTRIBUTE to vary by
     * (Size); `.attribute` chooses WHICH VALUES of it to sell (S, M, L), and it is rendered by
     * step 2's response. With no values chosen the function returns before making the request --
     * so there was no POST, no response and nothing to photograph, and the harness correctly
     * reported "fragment never arrived" for a journey that had never asked.
     *
     * That guard is also WHY the create arm cannot photograph the empty state the other two arms
     * now show: the request is never sent, so the view never runs. The empty state is reached on
     * this page only after values are chosen and then removed, which is a different surface.
     */
    steps: [
      '#enable_product_variant',
      '#attribute_id',
      '.attribute',
      '.input-options[class*="enable_variation_"]',
    ],
    container: '#attribute_combination',
    waitForRows: false,
  },

  {
    slug: 'variant-delete-dialog',
    route: '/product/1/edit',
    trigger: 'a.delete-option-comment',
    container: '#ss-variant-delete-dialog',
    waitForRows: false,
  },
];

const COMBOS = [
  { lang: 'en', dir: 'ltr', theme: 'light' },
  { lang: 'en', dir: 'ltr', theme: 'dark' },
  { lang: 'ar', dir: 'rtl', theme: 'light' },
  { lang: 'ar', dir: 'rtl', theme: 'dark' },
];

function setState(theme, dir, lang) {
  execFileSync('php', [STATE_TOOL, STORE, theme, dir, lang, EMAIL], {
    cwd: path.dirname(STATE_TOOL),
    env: {
      ...process.env,
      DB_CONNECTION: process.env.DB_CONNECTION || 'sqlite',
      DB_DATABASE: process.env.DB_DATABASE || path.join(REPO, 'database/p2dev.sqlite'),
      CACHE_STORE: process.env.CACHE_STORE || 'file',
      APP_KEY: appKey(),
    },
    stdio: ['ignore', 'pipe', 'pipe'],
  });
}

const LATIN_OK = ['id', 'url', 'sku', 'csv', 'pdf', 'png', 'jpg', 'qr', 'api', 'cod', 'vat',
  'n', 'a', 'mb', 'kb', 'utc', 'sar', 'usd', 'syp'];

const MEASURE = (args) => {
  const root = document.querySelector(args.container);
  if (!root) return { ok: false, why: 'container ' + args.container + ' is not in the DOM' };

  const cs0 = getComputedStyle(root);
  if (cs0.display === 'none' || cs0.visibility === 'hidden') {
    return { ok: false, why: 'container is present but not displayed' };
  }

  const text = (root.innerText || '').trim();
  // The DS panel writes `<p class="ss-panel__loading">` while the fetch is in flight, and the
  // modal writes a spinner. Either means the fragment has not arrived.
  if (root.querySelector('.ss-panel__loading, .ss-skeleton')) {
    return { ok: false, why: 'container still shows its loading placeholder' };
  }
  // ARRIVED = 20 characters of text OR a visible control. The same widening as the arrival wait
  // above, and for the same reason: a status cell is a switch and a badge, so counting its
  // characters measures nothing about whether it rendered. A container that is genuinely empty
  // still has neither, and still fails here.
  const minText = typeof args.minText === 'number' ? args.minText : 20;

  if (text.length < minText) {
    const controls = [...root.querySelectorAll(
      'input, button, select, textarea, a[href], [role="switch"]',
    )].filter((c) => {
      const ccs = getComputedStyle(c);
      return ccs.display !== 'none' && ccs.visibility !== 'hidden' && !!c.offsetParent;
    });

    if (controls.length === 0) {
      return {
        ok: false,
        why: 'container holds ' + text.length + ' chars of text (floor ' + minText
          + ') and no visible control (fragment never arrived)',
      };
    }
  }

  const parse = s => (s.match(/[\d.]+/g) || []).map(Number);
  const paintedBg = (el) => {
    const L = [];
    for (let e = el; e; e = e.parentElement) {
      const c = parse(getComputedStyle(e).backgroundColor); if (c.length < 3) continue;
      const a = c[3] === undefined ? 1 : c[3]; if (a <= 0) continue;
      L.push([c[0], c[1], c[2], a]); if (a >= 1) break;
    }
    if (!L.length) return [255, 255, 255];
    let out = L[L.length - 1][3] >= 1 ? L[L.length - 1].slice(0, 3) : [255, 255, 255];
    for (let i = L.length - 1; i >= 0; i--) {
      const [r, g, b, a] = L[i];
      if (a >= 1) { out = [r, g, b]; continue; }
      out = [r * a + out[0] * (1 - a), g * a + out[1] * (1 - a), b * a + out[2] * (1 - a)];
    }
    return out.map(Math.round);
  };
  const lum = c => {
    const f = v => { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); };
    return 0.2126 * f(c[0]) + 0.7152 * f(c[1]) + 0.0722 * f(c[2]);
  };
  const ratio = (a, b) => { const x = lum(a), y = lum(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };
  const clippedAway = (cs) => cs.clip === 'rect(0px, 0px, 0px, 0px)'
    || /inset\(\s*50%/.test(cs.clipPath || '') || (cs.clipPath || '') === 'circle(0px)';
  const hidden = (el) => {
    for (let e = el; e && e !== document.body; e = e.parentElement) {
      const cs = getComputedStyle(e);
      if (cs.display === 'none' || cs.visibility === 'hidden' || parseFloat(cs.opacity) <= 0.05) return true;
    }
    return false;
  };

  const findings = [];

  for (const el of root.querySelectorAll('*')) {
    if (![...el.childNodes].some(n => n.nodeType === 3 && n.textContent.trim())) continue;
    if (el.closest('.visually-hidden, .sr-only, .ss-visually-hidden')) continue;
    const r = el.getBoundingClientRect();
    if (r.width < 2 || r.height < 2) continue;
    const cs = getComputedStyle(el);
    if (hidden(el) || clippedAway(cs)) continue;
    const fg = parse(cs.color).slice(0, 3); if (fg.length < 3) continue;
    const size = parseFloat(cs.fontSize);
    const floor = (size >= 24 || (parseInt(cs.fontWeight, 10) >= 700 && size >= 18.66)) ? 3 : 4.5;
    const n = Number(ratio(fg, paintedBg(el)).toFixed(2));
    if (n >= floor) continue;
    findings.push({
      kind: 'contrast',
      detail: n + ':1 needs ' + floor + '  ' + el.tagName.toLowerCase()
        + '.' + (el.className || '').toString().trim().slice(0, 26).replace(/ +/g, '.')
        + '  "' + el.textContent.trim().replace(/\s+/g, ' ').slice(0, 26) + '"',
    });
  }

  const rr = root.getBoundingClientRect();
  for (const el of root.querySelectorAll('*')) {
    if (hidden(el)) continue;
    const r = el.getBoundingClientRect();
    if (r.width < 2) continue;
    const over = Math.round(Math.max(r.right - rr.right, rr.left - r.left));

    // CONTENT THAT SCROLLS IS NOT CONTENT THAT IS LOST, and this check must tell them apart.
    //
    // The DataTable component is a horizontally scrollable card with a pinned trailing Action
    // column: the rows are deliberately wider than the viewport and slide UNDER the pinned
    // column, which is the design, not a defect. Measured on `/product` (11 columns): every
    // `tr` reported 43px past the container in LTR and 38px in RTL, 56 findings from one
    // surface, all of them correct arithmetic about an intended layout.
    //
    // This is a NARROWING of what counts as a finding, not a relaxation of the floor: the
    // question the check exists to answer is "is this off-frame and unreachable", and in a
    // scrollable box it is reachable. A container that does NOT scroll in that axis still
    // reports at 4px exactly as before. Left unfixed, 56 false findings per run is how a real
    // one stops being read.
    const scrolls = (() => {
      for (let n = el; n && n !== document.documentElement; n = n.parentElement) {
        const cs = getComputedStyle(n);
        const ox = cs.overflowX;
        if ((ox === 'auto' || ox === 'scroll') && n.scrollWidth > n.clientWidth + 4) return true;
        if (n === root) break;
      }
      return false;
    })();

    if (over > 4 && !scrolls) {
      findings.push({
        kind: 'overflow',
        detail: over + 'px past the container  ' + el.tagName.toLowerCase()
          + '.' + (el.className || '').toString().trim().slice(0, 26).replace(/ +/g, '.'),
      });
    }
  }

  for (const el of root.querySelectorAll('a, button, input, select, textarea')) {
    if (hidden(el)) continue;
    const type = (el.getAttribute('type') || '').toLowerCase();
    if (type === 'hidden') continue;
    const valueIsName = ['submit', 'button', 'reset'].includes(type);
    const id = el.id;
    const named = (el.getAttribute('aria-label') || '').trim()
      || (el.getAttribute('aria-labelledby') || '').trim()
      || (el.getAttribute('title') || '').trim()
      || (el.getAttribute('placeholder') || '').trim()
      || (valueIsName ? (el.getAttribute('value') || '').trim() : '')
      || (['A', 'BUTTON'].includes(el.tagName) ? (el.textContent || '').trim() : '')
      || (id ? ((document.querySelector('label[for="' + CSS.escape(id) + '"]') || {}).textContent || '').trim() : '')
      || ((el.closest('label') || {}).textContent || '').trim();
    if (named) continue;
    findings.push({
      kind: 'nameless',
      detail: el.tagName.toLowerCase() + (type ? '[' + type + ']' : '')
        + (el.getAttribute('name') ? '[name=' + el.getAttribute('name') + ']' : ''),
    });
  }

  if (args.lang === 'ar') {
    const ok = new Set(args.latinOk);
    // Merchant data already on the parent page is not an untranslated string -- the rule
    // shoot-row-actions.cjs and shoot-modals.cjs both needed, for the same reason.
    const pageText = (document.body.innerText || '').toLowerCase();
    const seen = new Set();
    const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
    for (let n = walker.nextNode(); n; n = walker.nextNode()) {
      const raw = (n.textContent || '').trim();
      if (!raw) continue;
      const el = n.parentElement;
      if (!el || hidden(el)) continue;
      if (el.closest('.visually-hidden, .sr-only, .ss-visually-hidden, code, pre, script, style, option')) continue;
      if (el.closest('input, textarea, select, .choices__item, .select2-selection')) continue;
      const bad = (raw.match(/[A-Za-z][A-Za-z'.-]+/g) || [])
        .filter(w => !w.toLowerCase().split(/[^a-z]+/).filter(Boolean).every(part => ok.has(part)))
        // A word that also appears on the parent page is the merchant's own data.
        .filter(w => pageText.split(w.toLowerCase()).length - 1 <= 1);
      if (!bad.length) continue;
      const key = bad.join(' ').slice(0, 36);
      if (seen.has(key)) continue;
      seen.add(key);
      findings.push({ kind: 'latin', detail: '"' + bad.slice(0, 5).join(' ') + '" in "' + raw.replace(/\s+/g, ' ').slice(0, 44) + '"' });
    }
  }

  /*
   * A CONTAINER WITH NO SIZE IS NOT EVIDENCE, EVEN WHEN THE SCREENSHOT SUCCEEDS.
   *
   * This is the hole left by the earlier repair one layer up. That one caught a screenshot
   * Playwright REFUSES -- a clip outside the viewport -- and it works. It does nothing about a clip
   * that is merely tiny, because a 16x16 clip is perfectly valid and `page.screenshot` returns
   * happily.
   *
   * MEASURED, and found by an audit of this wave's own report rather than by this harness:
   * `finance-payment-status-inline` wrote four PNGs of 16x16 pixels and 109-112 bytes -- blank
   * white tiles -- and the matrix accepted the row as REDESIGNED AND VERIFIED on them. The cause:
   * `form[action*="order-financial"]` lives in the `#orders` tab-pane of /finance, which is
   * `.fade` and not shown, so `getBoundingClientRect()` was `0x0` with `offsetParent === false`
   * while the same run measured `chars: 206` from `textContent`. Large text, zero rendered size --
   * exactly the signature this wave repaired in the variant panel, reproduced in the harness's own
   * output.
   *
   * 24x24 is the floor. It is below any real fragment on these screens (the smallest legitimately
   * claimed container, the flash-sale status cell, measures far more) and above the degenerate
   * case, so it separates "rendered small" from "did not render" without a judgement call. The
   * `+ 16` padding above means a genuinely zero-size rect arrives here as exactly 16.
   *
   * It fails LOUDLY rather than writing a smaller picture: the premise message carries the measured
   * rect, which is what points at the hidden-ancestor cause instead of leaving someone to wonder
   * why the image is blank.
   */
  const FLOOR = 24;

  const box = {
    x: Math.max(0, rr.x - 8), y: Math.max(0, rr.y - 8),
    width: Math.min(rr.width + 16, window.innerWidth),
    height: Math.min(rr.height + 16, window.innerHeight),
  };

  if (box.width < FLOOR || box.height < FLOOR) {
    return {
      ok: false,
      why: 'the container has no rendered size, so a capture of it would be a blank tile: '
        + 'rect ' + Math.round(rr.width) + 'x' + Math.round(rr.height)
        + ', box ' + Math.round(box.width) + 'x' + Math.round(box.height)
        + ' (floor ' + FLOOR + '), offsetParent=' + !!root.offsetParent
        + ', text=' + text.length + ' chars'
        + ' -- a hidden ancestor (an unopened tab or collapse) is the usual cause',
    };
  }

  return {
    ok: true,
    chars: text.length,
    findings,
    box,
    /*
     * WHAT THE FRAGMENT SAID ABOUT ITSELF, for the P2.5-B-02 sidecar. A clipped screenshot is
     * even weaker evidence than a full-page one: it is a picture of a rectangle, and nothing in
     * the file says which rectangle of which page it was. This is read in the SAME evaluate() as
     * the box the screenshot is clipped to, so the two cannot describe different renders.
     *
     * BOTH LENGTHS, as `shoot-fragments.cjs`'s own evidence README records: the empty variant
     * panel measured 17,186 characters of `textContent` against an `innerText` of ZERO, its
     * children being META, SCRIPT, TEMPLATE, SCRIPT, SCRIPT. A content check over `textContent`
     * calls that panel populated.
     */
    assertion: {
      route: location.pathname,
      search: location.search,
      title: document.title,
      status: args.status,
      /* `landmarkSelector` / `landmarkFound` ARE THE COMPARATOR'S NAMES, not this harness's. A
         fragment's landmark IS its container, and naming it `containerFound` made every one of
         the 106 sidecars read as `incomplete-sidecar: no reading for observed.landmarkFound` --
         measured, and the right outcome: one comparator, one vocabulary. */
      landmarkSelector: args.container,
      landmarkFound: true,
      contentTextLen: (root.textContent || '').trim().length,
      contentInnerTextLen: (root.innerText || '').trim().length,
      contentHead: (root.innerText || '').replace(/[\n\t ]+/g, ' ').trim().slice(0, 140),
      /*
       * VISIBLE CONTROLS, because A STATUS CELL IS A SWITCH AND A BADGE. This harness's own
       * arrival test already says so in terms -- "counting its characters measures nothing about
       * whether it rendered" -- and it treats a visible control as arrival. MEASURED 2026-12-01:
       * `customer-status-toggle` and `customer-status-toggle-off` capture at `chars=0` in all four
       * combinations, legitimately, and the comparator's page-shaped `empty-content` rule refused
       * all eight. The comparator now applies the SAME widening for a fragment that carries this
       * reading, and a container with neither text nor a control still fails.
       */
      visibleControls: [...root.querySelectorAll(
        'input, button, select, textarea, a[href], [role="switch"]',
      )].filter((c) => {
        const ccs = getComputedStyle(c);
        return ccs.display !== 'none' && ccs.visibility !== 'hidden' && !!c.offsetParent;
      }).length,
      dataSsTheme: document.documentElement.getAttribute('data-ss-theme'),
      htmlDir: document.documentElement.getAttribute('dir'),
      htmlLang: document.documentElement.getAttribute('lang'),
      bodyBg: getComputedStyle(document.body).backgroundColor,
      debugbarRoots: document.querySelectorAll('.phpdebugbar, #phpdebugbar').length,
      _contentForSha: (root.innerText || '').trim(),
    },
  };
};

(async () => {
  fs.mkdirSync(OUT, { recursive: true });
  const browser = await chromium.launch({ args: ['--no-sandbox'] });
  const all = [];
  const perSurface = new Map();

  for (const combo of COMBOS) {
    setState(combo.theme, combo.dir, combo.lang);
    const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, deviceScaleFactor: 1 });
    const page = await ctx.newPage();

    await page.goto(BASE + '/login', { waitUntil: 'domcontentloaded' });
    await page.fill('input[name="email"]', EMAIL);
    await page.fill('input[name="password"]', PASSWORD);
    await Promise.all([
      page.waitForLoadState('domcontentloaded'),
      page.click('button[type="submit"], input[type="submit"]'),
    ]);
    if (/\/login\b/.test(page.url())) {
      console.log('PREMISE FAILED: not signed in as ' + EMAIL);
      process.exitCode = 1;
      await browser.close();
      return;
    }

    for (const s of SURFACES) {
      if (ONLY.length && !ONLY.some(o => s.slug.includes(o))) continue;
      const label = combo.lang + '-' + combo.dir + '-' + combo.theme;
      const note = (kind, detail) => all.push({ slug: s.slug, combo: label, kind, detail });

      if (s.route.includes('{orderEnc}') && ORDER_ENC === null) {
        note('premise', 'this surface needs an encrypted order id and none was resolved');
        continue;
      }

      const route = s.route.includes('{orderEnc}')
        ? s.route.replace('{orderEnc}', encodeURIComponent(ORDER_ENC))
        : s.route;

      /* THE RESPONSE STATUS IS KEPT, because the P2.5-B-02 sidecar's comparator requires it and
         refuses an incomplete sidecar rather than passing one -- "checked nothing is never a
         pass". `page.goto` returns null for a same-document navigation, so 0 is recorded as "not
         read" and the comparator reports it rather than inventing a 200. */
      const navResponse = await page.goto(BASE + route, { waitUntil: 'domcontentloaded' })
        .catch(() => null);
      const navStatus = navResponse ? navResponse.status() : 0;

      const landed = (() => { try { return new URL(page.url()).pathname; } catch (e) { return page.url(); } })();

      // COMPARE PATHS, NOT THE WHOLE ROUTE STRING. Several surfaces need a query string to exist
      // at all -- the order and product filter bars only render their summary receipt, their
      // Clear control and their save box when a filter is actually applied. `page.url()` gives a
      // pathname with no query, so comparing it against a route that carries one reported
      // "landed on /order, asked for /order?ss_status=1&ss_apply=1" for a page that had loaded
      // perfectly. The premise this check exists for is "did a redirect take us somewhere else",
      // and that is a question about the path.
      const wantPath = route.split('?')[0].split('#')[0];

      if (landed.replace(/\/+$/, '') !== wantPath.replace(/\/+$/, '')) {
        note('premise', 'landed on ' + landed + ', asked for ' + wantPath);
        continue;
      }

      // The list is a DataTable: wait for a real row before looking for a row trigger.
      // SKIPPED for a surface that declares `waitForRows: false`. The chart bodies live on pages
      // that have no table at all, and this wait is a 15-SECOND timeout there -- harmless, but it
      // doubles the run, and a swallowed timeout reads like a working wait to the next person.
      if (s.waitForRows !== false) {
        await page.waitForFunction(() => {
          const rows = [...document.querySelectorAll('table tbody tr')];
          return rows.length > 0 && rows.some(r => !r.querySelector('.ss-dt-empty') && r.querySelectorAll('td').length > 1);
        }, null, { timeout: 15000 }).catch(() => {});
      }

      // A TRIGGER IS OPTIONAL, because not every fragment waits to be asked for.
      //
      // `reports/sale_by_category.blade.php:159` and `sale_by_brand.blade.php:175` both call
      // `fetchData(...)` inside `$(document).ready`, so the chart body is fetched and injected
      // into `.chart_data` without anybody clicking anything. Requiring a trigger reported those
      // two as "no visible trigger", which is true and says nothing about the fragment. A surface
      // with no `trigger` goes straight to the container wait.
      /*
       * `steps`: A JOURNEY, NOT A CLICK -- and the variant panels need one.
       *
       * The create and rebuild arms of the variant panel are not behind a control; they are behind
       * a SEQUENCE. product/create.blade.php:919-936 and product/edit.blade.php:1077-1090 both
       * reach `update_attribute()` only after:
       *
       *     1. `#enable_product_variant` is checked, which reveals the attribute picker
       *     2. an attribute is chosen, which loads its options
       *     3. `.enable_variation_<id>` is checked, which is the handler that finally calls it
       *
       * A single `trigger` reported "no visible trigger (0 matched)" for every selector tried,
       * because at page load step 3's control DOES NOT EXIST -- it is rendered by step 2's
       * response. That reads as "this page has no such control" when the truth is "not yet", which
       * is the same mistake the `waitForSelector` note below this records for the saved-variant
       * panel, one step further along.
       *
       * Each step is re-queried AFTER the previous one settles, for that reason. A CHECKBOX is
       * checked rather than clicked, and a `change` event is dispatched: these handlers are bound
       * with `$(document).on('change', ...)`, and a `.click()` on an already-checked box would
       * turn the feature OFF -- which photographs as "the panel is missing".
       *
       * A step that matches nothing is NOT silently skipped. It reports which step failed, so a
       * broken journey is distinguishable from a missing surface.
       */
      if (Array.isArray(s.steps)) {
        let failed = null;

        for (const [i, step] of s.steps.entries()) {
          await page.waitForSelector(step, { timeout: 10000, state: 'attached' }).catch(() => {});

          const acted = await page.evaluate((sel) => {
            /*
             * VISIBILITY IS THE WRONG TEST FOR A FORM CONTROL THAT IS DRIVEN BY EVENT.
             *
             * `#attribute_id` (create.blade.php:483) is wrapped by Choices, which sets
             * `display: none` on the NATIVE select and renders its own widget beside it -- so
             * `offsetParent` is null and the step reported "the journey stopped at step 2". The
             * native element is still the one the application listens to:
             * `$(document).on('change', '#attribute_id', ...)` at :836. Same for a checkbox, which
             * the theme routinely hides behind a styled label.
             *
             * So a checkbox, a radio and a select are accepted whether or not they are painted,
             * because what this code does to them is dispatch an event, not click a pixel.
             * Anything else still has to be visible -- a real click on an invisible element would
             * be reaching past the interface rather than using it.
             */
            const drivenByEvent = (e) =>
              e.type === 'checkbox' || e.type === 'radio' || e.tagName === 'SELECT';

            const visible = [...document.querySelectorAll(sel)].filter(
              (e) => !!e.offsetParent || drivenByEvent(e),
            );

            if (!visible.length) return false;

            const el = visible[0];

            if (el.type === 'checkbox' || el.type === 'radio') {
              if (!el.checked) {
                el.checked = true;
                el.dispatchEvent(new Event('change', { bubbles: true }));
              } else {
                // ALREADY ON. Re-firing `change` is what makes the handler run again, and is the
                // whole point for the rebuild arm: the panel is already there and we want it
                // rebuilt. Un-checking and re-checking would tear it down first.
                el.dispatchEvent(new Event('change', { bubbles: true }));
              }
              return true;
            }

            if (el.tagName === 'SELECT') {
              const pick = [...el.options].find((o) => o.value && !o.disabled);

              if (pick) {
                el.value = pick.value;
                el.dispatchEvent(new Event('change', { bubbles: true }));
                return true;
              }

              /*
               * A CHOICES-WRAPPED SELECT HAS NO OPTIONS LEFT IN IT, and that is not an empty
               * picker.
               *
               * MEASURED on `/product/create`: `#attribute_id` reports `options.length === 0`
               * while its `.choices` wrapper holds two real items, `data-value="2"` (Colour) and
               * `data-value="1"` (Size). Choices MOVES the options out of the native element into
               * its own markup, so reading `el.options` says the merchant has nothing to choose
               * from when in fact the page offers two things. The step reported "the journey
               * stopped at step 2" four times for a picker that was working.
               *
               * The value is copied back into the native select and `change` is dispatched there,
               * because the native select is what the APPLICATION listens to:
               * `$(document).on('change', '#attribute_id', ...)` (create.blade.php:836), and its
               * handler reads `$("#attribute_id option:selected")`. Driving Choices' own widget
               * would mean clicking through a dropdown whose items are rendered hidden, and would
               * still end at this same event. This is the shortest path that goes through the
               * application's real code rather than around it.
               */
              const wrapper = el.closest('.choices')
                || (el.parentElement && el.parentElement.querySelector('.choices'));

              if (!wrapper) return false;

              const item = [...wrapper.querySelectorAll('[data-value]')]
                .find((e) => e.getAttribute('data-value') && !e.classList.contains('is-selected'));

              if (!item) return false;

              const value = item.getAttribute('data-value');
              const option = document.createElement('option');
              option.value = value;
              option.text = (item.textContent || value).trim();
              option.selected = true;
              el.appendChild(option);
              el.dispatchEvent(new Event('change', { bubbles: true }));
              return true;
            }

            el.click();
            return true;
          }, step).catch(() => false);

          if (!acted) { failed = 'step ' + (i + 1) + ' of ' + s.steps.length + ' (' + step + ')'; break; }

          await page.waitForTimeout(900);
        }

        if (failed) {
          note('premise', 'the journey stopped at ' + failed);
          continue;
        }
      }

      if (s.trigger) {
        // WAIT FOR THE TRIGGER, because some of them are injected rather than served.
        //
        // The saved-variant panel fetches itself on document-ready
        // (product/edit.blade.php:857) and injects attribute_combinations_data into
        // `.attribute_combination`, so `a.delete-option-comment` does not exist in the served
        // HTML. Searching immediately reported "0 matched", which reads as "this page has no
        // such control" when the truth was "not yet". A surface with `waitForRows: false` skips
        // the row wait, so there was nothing else slowing the harness down either.
        await page.waitForSelector(s.trigger, { timeout: 15000, state: 'attached' })
          .catch(() => {});

        const handles = await page.$$(s.trigger);
        let trigger = null;
        for (const h of handles) {
          const usable = await h.evaluate(
            (e) => !!e.offsetParent && !e.closest('.dropdown-menu, nav, header, .ss-topbar'),
          ).catch(() => false);
          if (usable) { trigger = h; break; }
        }

        if (!trigger) {
          note('premise', 'no visible trigger outside a menu matching ' + s.trigger
            + ' (' + handles.length + ' matched)');
          continue;
        }

        await trigger.click({ timeout: 5000 }).catch(() => {});
      }

      await page.waitForFunction((a) => {
        const el = document.querySelector(a.container);
        if (!el) return false;
        const cs = getComputedStyle(el);
        if (cs.display === 'none' || cs.visibility === 'hidden') return false;
        if (el.querySelector('.ss-panel__loading, .ss-skeleton')) return false;
        if (parseFloat(cs.opacity) < 0.99) return false;

        // ARRIVED = 20 characters of text OR a visible control.
        //
        // The customer list's status cell is a switch and a badge: it reported "container holds
        // 5 chars of text (fragment never arrived)" while being fully rendered, because a toggle
        // has no text to count. Judging a control-only container by its character count is the
        // same mistake the modal harness made when it defined "loaded" as 20 characters and so
        // rejected every small form.
        //
        // This is a widening of what counts as ARRIVED, not of what counts as correct: a
        // container that is empty still has neither text nor a control and still fails.
        const floor = typeof a.minText === 'number' ? a.minText : 20;

        if ((el.innerText || '').trim().length >= floor) return true;

        return [...el.querySelectorAll('input, button, select, textarea, a[href], [role="switch"]')]
          .some((c) => {
            const ccs = getComputedStyle(c);
            return ccs.display !== 'none' && ccs.visibility !== 'hidden' && !!c.offsetParent;
          });
      }, { container: s.container, minText: s.minText }, { timeout: 15000 }).catch(() => {});

      // One frame after any transition, so the measured box is the painted box.
      await page.waitForTimeout(200);

      /*
       * SCROLL TO IT FIRST, because the clip is viewport-relative and some of these are not.
       *
       * MEASURE builds its box from `getBoundingClientRect()`, which is relative to the CURRENT
       * SCROLL POSITION, and `page.screenshot({ clip })` without `fullPage` clips the viewport.
       * The variant panel sits ~2,025px down a long product form, so its box came back at
       * `y: 2025` against a 900px viewport and Playwright refused the clip: "Clipped area is
       * either empty or outside the resulting image". Every surface captured so far happened to
       * be above the fold, which is why this never showed up before.
       *
       * Scrolling rather than switching to `fullPage` is the better answer for two reasons: the
       * box stays small (a full-page screenshot of this form is several thousand pixels tall, and
       * the clip would then be measured against a different coordinate space), and it is what a
       * merchant does to reach the panel -- lazy content and sticky chrome behave as they really
       * behave.
       */
      await page.evaluate((sel) => {
        const el = document.querySelector(sel);
        if (el && el.scrollIntoView) el.scrollIntoView({ block: 'center', inline: 'nearest' });
      }, s.container).catch(() => {});

      await page.waitForTimeout(300);

      const m = await page.evaluate(MEASURE, {
        status: navStatus,
        container: s.container,
        lang: combo.lang,
        latinOk: LATIN_OK,
        minText: s.minText,
      })
        .catch(e => ({ ok: false, why: String(e).slice(0, 120) }));

      if (!m.ok) { note('premise', m.why); continue; }

      /*
       * A FAILED SCREENSHOT USED TO BE SILENT, AND THE SURFACE WAS STILL COUNTED.
       *
       * This was `page.screenshot({...}).catch(() => {})`, and the tally below ran regardless. So
       * a clip Playwright refuses -- a box of zero width or height, or one outside the viewport --
       * produced "FRAGMENTS CAPTURED: 3" with `combos=4` beside each name and NOT ONE FILE on
       * disk. MEASURED: the three variant-panel surfaces reported four combinations each across
       * several runs, and `find evidence -name '*variant-panels*'` returned 0. Discovered only
       * when the matrix generator's own file check was about to be pointed at them.
       *
       * That is the worst shape a harness can fail in: it reports evidence it did not produce, and
       * the report is what a reviewer reads. The error is now recorded as a premise finding and the
       * combination is NOT counted, so the summary line and the directory agree.
       */
      const shotPath = path.join(
        OUT, s.slug + '__' + combo.lang + '_' + combo.dir + '_' + combo.theme + '.png',
      );

      const shotError = await page.screenshot({ path: shotPath, clip: m.box })
        .then(() => null)
        .catch((e) => String(e.message || e).split('\n')[0].slice(0, 140));

      if (shotError) {
        note('premise', 'the screenshot was refused, so there is no evidence for this combination: '
          + shotError + '  (clip ' + JSON.stringify(m.box) + ')');
        continue;
      }

      /* THE SIDECAR IS WRITTEN IN THE SAME STEP AS THE PNG, so a capture and its assertion
         cannot come apart -- the whole point of P2.5-B-02. The clipped PNG on its own is a
         picture of a rectangle with nothing in the file saying which rectangle of which page.
         `verify-capture-assertions.php` is the gate over the result, and it exits 2 when a
         directory holds sidecars for SOME captures and not others. */
      writeSidecar(
        shotPath,
        {
          surface: s.slug,
          /* THE HOST ROUTE, named separately because a fragment's `surface` is a SLUG. Without it
             the comparator compared `x-datatable` against `/product` and all 106 captures read
             `wrong-route` -- it was right to complain, and comparing the wrong two things. The
             path only, since several surfaces need a query string to exist at all. */
          route: route.split('?')[0].split('#')[0],
          container: s.container,
          theme: combo.theme,
          dir: combo.dir,
          lang: combo.lang,
        },
        m.assertion,
      );

      for (const f of m.findings) note(f.kind, f.detail);

      if (!perSurface.has(s.slug)) perSurface.set(s.slug, { combos: 0, chars: 0 });
      const t = perSurface.get(s.slug);
      t.combos += 1;
      t.chars = m.chars;
    }

    await ctx.close();
  }

  await browser.close();

  console.log('\nFRAGMENTS CAPTURED: ' + perSurface.size + ' of ' + (ONLY.length ? '(filtered)' : SURFACES.length));
  for (const [slug, t] of [...perSurface.entries()].sort()) {
    console.log('  ' + (t.combos === 4 ? ' ' : '!') + ' ' + slug.padEnd(26) + ' combos=' + t.combos + '  chars=' + t.chars);
  }

  const byKind = {};
  for (const f of all) byKind[f.kind] = (byKind[f.kind] || 0) + 1;
  console.log('\nFINDINGS: ' + all.length + '  ' + JSON.stringify(byKind));

  const groups = {};
  for (const f of all) { const k = f.kind + ' | ' + f.detail; (groups[k] = groups[k] || []).push(f.slug + '/' + f.combo); }
  for (const [k, where] of Object.entries(groups).sort((a, b) => b[1].length - a[1].length)) {
    console.log('\n' + k);
    console.log('   x' + where.length + '  ' + where.slice(0, 5).join(', ') + (where.length > 5 ? ', ...' : ''));
  }

  fs.writeFileSync(path.join(OUT, 'measurements.json'), JSON.stringify({ findings: all, surfaces: [...perSurface.entries()] }, null, 2));
})();
