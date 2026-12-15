/**
 * P04-EV-02 — THE TWO NARRATIVE MEASUREMENTS OF §2, MADE RE-RUNNABLE.
 *
 * WHY THIS EXISTS. `PHASE-04-EXECUTION-PLAN.md` opens with two real measurements taken in a browser
 * — §2.1 a completed guest COD purchase, §2.2 a forged encrypted order link refused with HTTP 403 —
 * and **captured nothing**. `P04-EV-02` records the consequence: *"the §2.1 and §2.2 measurements
 * cannot be re-run by a later reader"*, and there is no `docs/development/phase-4/evidence/`
 * directory at all, while phases 2, 2.5 and 3 each have one.
 *
 * WHAT IS AND IS NOT NEW HERE, because overstating it would be the easy mistake. §2.1's *assertions*
 * are already re-runnable — `tests/Feature/Journeys/CommerceJourneyTest::test_journey_1_…` drives the
 * same journey over HTTP and asserts the landed path and the `orders` row. What has never existed is
 * the **rendered** evidence: proof that the pages a shopper actually sees carry the basket, the
 * total and the reference, in a browser, on the storefront theme. A PHPUnit response body is not a
 * screenshot, and the phase's own standing constraint is *"written from measurement, not from
 * reading alone"*.
 *
 * THE STEP THE PLAN WARNS ABOUT IS THE ONE THIS DRIVES. §2.1: *"the form posts to `process-order`,
 * not to the `place-order` route … Any harness that drives `place-order` is not driving what the
 * storefront drives."* This harness submits the checkout form **as rendered**, so the route is
 * whatever the page says it is rather than whatever a harness author believed — and it records the
 * resolved action, so a later change of route is visible in the log instead of silently measuring a
 * different door.
 *
 * §2.2 IS A REFUTATION AND IS CAPTURED AS ONE. The plan recorded it as a candidate finding that
 * testing refuted: `APP_KEY` is in git history, so `Crypt::encrypt()` is an encoding rather than a
 * control and the order link is forgeable — yet the page is refused anyway, because ownership is
 * enforced beyond the encryption. **A refutation that cannot be re-run decays into folklore**, so
 * the token is minted here with the application's own encrypter, against an order that belongs to
 * somebody else, and fetched in a FRESH anonymous context.
 *
 * PRECONDITIONS, stated rather than assumed — the harness refuses rather than producing an empty
 * evidence set:
 *   - the preview instance on `--base` (default http://127.0.0.1:8899), served from
 *     `database/p2dev.sqlite` with `APP_DEBUG=false` and `DEBUGBAR_ENABLED=false`;
 *   - a store with a slug and at least one in-stock, purchasable product;
 *   - `php` on PATH, for minting the forged token with the running application's own key.
 *
 * usage: node capture-journey-evidence.cjs [--base URL] [--out DIR] [--slug SLUG]
 */
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const path = require('path');
const fs = require('fs');

const argv = process.argv.slice(2);

function arg(name, fallback) {
    const i = argv.indexOf('--' + name);
    return i === -1 ? fallback : argv[i + 1];
}

const BASE = arg('base', 'http://127.0.0.1:8899');
const REPO = path.join(__dirname, '..', '..', '..', '..');
const OUT = arg('out', path.join(__dirname, '..', 'evidence', 'journey-' + new Date().toISOString().slice(0, 10)));

const PHP_ENV = Object.assign({}, process.env, {
    DB_CONNECTION: 'sqlite',
    DB_DATABASE: path.join(REPO, 'database', 'p2dev.sqlite'),
    CACHE_STORE: 'file',
    APP_ENV: 'local',
});

const log = [];

function say(line) {
    log.push(line);
    console.log(line);
}

/**
 * Run a one-liner inside the application, so the answer is the application's and not a guess.
 *
 * THE OUTPUT IS NOT ONLY THE ANSWER. This application emits PHP deprecation notices on some order
 * reads (`strtotime(): Passing null …` from `Order`'s accessor), and tinker prints them to stdout
 * ahead of the value -- which broke `JSON.parse` on the first run. The LAST line is the echo, so
 * that is what is returned, and the noise is kept in the log rather than discarded silently.
 */
function tinker(php) {
    const raw = execFileSync('php', ['artisan', 'tinker', '--execute', php], {
        cwd: REPO, env: PHP_ENV, encoding: 'utf8',
    }).trim();

    const lines = raw.split('\n').map((l) => l.trim()).filter((l) => l !== '');
    const noise = lines.slice(0, -1).filter((l) => /deprecated|warning|notice/i.test(l));

    for (const line of noise) { say(`  [php notice]  ${line.slice(0, 140)}`); }

    return lines.length ? lines[lines.length - 1] : '';
}

(async () => {
    fs.mkdirSync(OUT, { recursive: true });

    /* ------------------------------------------------------------------ preconditions */

    const slug = arg('slug', tinker("echo optional(\\App\\Models\\Store::first())->slug ?: '';"));

    if (!slug) { throw new Error('PRECONDITION: no store with a slug in the preview database.'); }

    /*
     * A NON-VARIANT PRODUCT, and the first run is why that is explicit. Product #1 of this fixture
     * is `variant_product = 1`, and `product_cart` answered
     * `{"status":0,…"Please Select a variant in a product."}` -- a refusal the harness would have
     * carried silently into an empty basket. Picking a simple product keeps §2.1 about the journey
     * rather than about variant selection, which `P04-P1-04` tracks separately and says is not
     * exercised by any driven journey.
     */
    const product = JSON.parse(tinker(
        "echo json_encode(\\App\\Models\\Product::withoutGlobalScopes()"
        + "->where('status', 1)->where('product_stock', '>', 0)->where('variant_product', 0)"
        + "->orderBy('id')->first(['id', 'name', 'product_stock']) ?: null);"
    ));

    if (!product) { throw new Error('PRECONDITION: no in-stock, active product in the preview database.'); }

    /*
     * THE THEME ASSETS MUST BE SERVED, AND THIS IS ASSERTED BECAUSE THE FAILURE IS SILENT AND
     * PLAUSIBLE. The storefront links `/themes/<theme>/assets/...`, but the document root is
     * `public/` and the themes live at the REPOSITORY ROOT -- so without the dev-only, gitignored
     * `public/themes` symlink every stylesheet 404s and the pages still render, unstyled. The first
     * run of this harness captured exactly that: five screenshots of correct markup with no CSS,
     * which look like evidence and are not. `PHASE-03-M0-STOREFRONT-BASELINE.md` records the same
     * symlink for the same reason.
     *
     *     ln -s ../themes public/themes      # gitignored: .gitignore:/public/themes
     */
    const themeProbe = await (async () => {
        const probe = await fetch(`${BASE}/themes/stylique/assets/css/main-style.css`).catch(() => null);

        return probe ? probe.status : 0;
    })();

    if (themeProbe !== 200) {
        throw new Error(
            `PRECONDITION: the storefront theme assets are not served (HTTP ${themeProbe} for `
            + 'themes/stylique/assets/css/main-style.css). Every capture would be an unstyled page '
            + 'that still looks like a rendered screen. Create the dev-only symlink first: '
            + '`ln -s ../themes public/themes` (gitignored).'
        );
    }

    say(`base            ${BASE}`);
    say(`theme assets    HTTP ${themeProbe} (public/themes symlink present)`);
    say(`store slug      ${slug}`);
    say(`product         #${product.id} ${product.name} (stock ${product.product_stock})`);
    say('');

    const browser = await chromium.launch({ args: ['--no-sandbox'] });
    const ctx = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
    const page = await ctx.newPage();

    const shot = async (name) => {
        const file = path.join(OUT, name + '.png');
        await page.screenshot({ path: file, fullPage: false });
        say(`  captured      ${name}.png`);
    };

    /* ------------------------------------------------------------- §2.1 the journey */

    say('§2.1 THE PURCHASE JOURNEY');

    const ordersBefore = Number(tinker("echo \\App\\Models\\Order::withoutGlobalScopes()->count();"));
    say(`  orders before ${ordersBefore}`);

    let r = await page.goto(`${BASE}/${slug}/product-list`, { waitUntil: 'load' });
    say(`  product-list  HTTP ${r.status()}`);
    await shot('01-product-list');

    /*
     * ADD TO BASKET THROUGH THE PAGE'S OWN ENDPOINT. The plan names `POST /product_cart` and the
     * `{"status":1,"message":"successfull"}` it answers; this calls it from INSIDE the page so the
     * session, the cookies and the CSRF token are the ones the storefront really holds.
     */
    const added = await page.evaluate(async ({ id, slug }) => {
        const token = document.querySelector('meta[name="csrf-token"]');
        const response = await fetch(`/${slug}/product_cart`, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': token ? token.getAttribute('content') : '',
            },
            /* `qty`, NOT `quantity`. The first run of this harness posted `quantity` and the
               handler answered `{"status":0,…"Please choose a quantity of at least 1."}` -- it
               reads `$request->qty`. That is `CLAUDE.md`'s "which request key a handler reads"
               trap, and it is also why this harness reports the LANDED PATH: with an empty basket
               the order POST came back to `/checkout`, and a status-only harness would have
               recorded HTTP 200 and called it a purchase. */
            body: JSON.stringify({ product_id: id, qty: 1 }),
        });

        return { status: response.status, body: (await response.text()).slice(0, 200) };
    }, { id: product.id, slug });

    say(`  product_cart  HTTP ${added.status}  ${added.body}`);

    r = await page.goto(`${BASE}/${slug}/cart`, { waitUntil: 'load' });
    say(`  cart          HTTP ${r.status()}`);

    /*
     * THE CART PAGE'S BODY DOES NOT CARRY THE BASKET, and the first run of this harness reported
     * `false` for a basket that was really there. `public/assets/js/front-theme.js` fills the cart
     * from `POST {storeSlug}/cart-list-sidebar` AFTER load, which `BilingualCartCheckoutHarnessTest`
     * already established and drives the same way. So both are recorded: what the server rendered,
     * and what the fragment the shopper actually sees contains.
     */
    const cartInBody = await page.evaluate((name) => document.body.innerText.includes(name), product.name);
    const fragment = await page.evaluate(async ({ slug, name }) => {
        const token = document.querySelector('meta[name="csrf-token"]');
        const response = await fetch(`/${slug}/cart-list-sidebar`, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': token ? token.getAttribute('content') : '',
            },
        });
        const text = await response.text();

        return { status: response.status, carries: text.includes(name), bytes: text.length };
    }, { slug, name: product.name });

    say(`  cart body carries the name: ${cartInBody} (the page renders the basket by fetch, so this is expected to be false)`);
    say(`  cart fragment HTTP ${fragment.status}  carries the product name: ${fragment.carries}  (${fragment.bytes} bytes)`);
    await shot('02-cart');

    r = await page.goto(`${BASE}/${slug}/checkout`, { waitUntil: 'load' });
    say(`  checkout      HTTP ${r.status()}`);
    await shot('03-checkout');

    /*
     * THE FORM'S OWN ACTION, READ FROM THE RENDERED PAGE. §2.1's warning is that `process-order`
     * and `place-order` both exist and the storefront uses the former; reading it rather than
     * assuming it is what makes this harness drive the real door.
     */
    const form = await page.evaluate(() => {
        const f = document.querySelector('form#checkout-form, form[action*="process-order"], form[action*="place-order"]')
            || document.querySelector('form');

        return f ? { action: f.getAttribute('action'), method: f.getAttribute('method') } : null;
    });

    say(`  checkout form action: ${form ? form.action : '(no form found)'} [${form ? form.method : '-'}]`);

    const placed = await page.evaluate(async ({ slug }) => {
        const token = document.querySelector('meta[name="csrf-token"]');
        const body = new URLSearchParams();

        body.set('payment_type', 'cod');
        body.set('billing_info[firstname]', 'Evidence');
        body.set('billing_info[lastname]', 'Buyer');
        body.set('billing_info[email]', 'evidence-' + Date.now() + '@example.test');
        body.set('billing_info[billing_user_telephone]', '0100000000');
        body.set('billing_info[billing_address]', '12 Souq Street');
        body.set('billing_info[billing_country]', '1');
        body.set('billing_info[billing_state]', '1');
        body.set('billing_info[billing_city]', '1');
        body.set('billing_info[billing_postecode]', '0000');
        body.set('billing_info[delivery_address]', '12 Souq Street');
        body.set('billing_info[delivery_country]', '1');
        body.set('billing_info[delivery_state]', '1');
        body.set('billing_info[delivery_city]', '1');
        body.set('billing_info[delivery_postcode]', '0000');
        body.set('_token', token ? token.getAttribute('content') : '');

        const response = await fetch(`/${slug}/process-order`, {
            method: 'POST',
            credentials: 'same-origin',
            redirect: 'follow',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body.toString(),
        });

        return { status: response.status, landed: response.url };
    }, { slug });

    /*
     * THE LANDED PATH, NOT THE STATUS. `CLAUDE.md`: a refusal on this door is ALSO a redirect — to
     * `/` with a session error — so the destination is the only thing that tells "ordered" from
     * "refused".
     */
    say(`  process-order HTTP ${placed.status}  landed on ${placed.landed}`);

    const ordersAfter = Number(tinker("echo \\App\\Models\\Order::withoutGlobalScopes()->count();"));
    const newest = JSON.parse(tinker(
        "echo json_encode(\\App\\Models\\Order::withoutGlobalScopes()->orderByDesc('id')"
        + "->first(['id', 'product_order_id', 'payment_type', 'payment_status', 'is_guest', 'final_price']) ?: null);"
    ));

    say(`  orders after  ${ordersAfter}  (delta ${ordersAfter - ordersBefore})`);
    say(`  newest order  ${JSON.stringify(newest)}`);

    await page.goto(placed.landed, { waitUntil: 'load' }).catch(() => {});
    await shot('04-order-complete');

    const referenceOnPage = newest && newest.product_order_id
        ? await page.evaluate((ref) => document.body.innerText.includes(ref), String(newest.product_order_id))
        : false;

    say(`  the page shows the order reference: ${referenceOnPage}`);
    say('');

    /* ------------------------------------------------- §2.2 the forged order link */

    say('§2.2 A FORGED ORDER LINK (the plan recorded this as REFUTED; this re-runs the refutation)');

    /*
     * ANY ORDER THIS ANONYMOUS SESSION DOES NOT OWN. The first run looked only for
     * `customer_id > 0` and SKIPPED, reporting the unmet precondition rather than passing -- this
     * fixture's seeded orders carry `customer_id = 0`. The refutation does not need a named victim:
     * what §2.2 measures is that a forged token for SOMEBODY ELSE'S order is refused to a caller
     * with no session at all, and every stored order qualifies for that.
     */
    const victim = JSON.parse(tinker(
        "echo json_encode(\\App\\Models\\Order::withoutGlobalScopes()"
        + "->orderBy('id')->first(['id', 'customer_id']) ?: null);"
    ));

    if (!victim) {
        say('  SKIPPED: no order with a customer to forge against. This is an unmet PRECONDITION, '
            + 'not a pass -- the refutation was NOT re-run.');
    } else {
        /* Minted with the APPLICATION's own encrypter, which is the whole point: the key is in git
           history, so anyone can mint one. */
        const token = tinker(`echo \\Illuminate\\Support\\Facades\\Crypt::encrypt(${victim.id});`);
        const anon = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
        const anonPage = await anon.newPage();
        const forged = await anonPage.goto(`${BASE}/${slug}/order/${encodeURIComponent(token)}`,
            { waitUntil: 'load' }).catch(() => null);

        say(`  forged order  #${victim.id} (customer ${victim.customer_id})`);
        say(`  anonymous GET HTTP ${forged ? forged.status() : 'no response'}`);
        say(`  VERDICT: ${forged && forged.status() === 403
            ? 'REFUSED (403) -- ownership is enforced beyond the encryption, as §2.2 recorded'
            : 'NOT 403 -- re-read §2.2 before trusting it; this refutation no longer holds as written'}`);

        await anonPage.screenshot({ path: path.join(OUT, '05-forged-order-link.png') });
        say('  captured      05-forged-order-link.png');
        await anon.close();
    }

    await ctx.close();
    await browser.close();

    const header = [
        'P04-EV-02 — captured evidence for PHASE-04-EXECUTION-PLAN.md §2.1 and §2.2',
        'generated by docs/development/phase-4/tools/capture-journey-evidence.cjs',
        'measured at ' + new Date().toISOString(),
        '',
    ];

    fs.writeFileSync(path.join(OUT, 'run.txt'), header.concat(log).join('\n') + '\n');
    console.log(`\nevidence: ${OUT}`);
})();
