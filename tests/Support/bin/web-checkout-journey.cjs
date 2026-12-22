/**
 * TWO SHOPPERS BUY FROM THE WEB CHECKOUT IN A REAL BROWSER.
 *
 * The delivery methods on that page exist only after its own JavaScript has asked for them, so no
 * test that posts the form can see a page that never offers one. Started by
 * `run-customer-app-journey.php`, which makes the shop and checks the orders left behind.
 * `CheckoutScriptSelectorsResolveTest` holds the source to what is measured here.
 */
const { chromium } = require('playwright');

const shop = `${process.env.JOURNEY_URL}/journey`;
const shots = process.env.JOURNEY_SHOTS;
let failed = 0;
const check = (what, ok, found = '') => {
  failed += ok ? 0 : 1;
  console.log(`${ok ? '[ok]' : '[FAIL]'} ${what}${ok ? '' : `: ${JSON.stringify(found)}`}`);
};

async function visit(browser, path) {
  const context = await browser.newContext({ viewport: { width: 1280, height: 1400 } });
  await context.route((url) => url.hostname !== '127.0.0.1', (route) => route.abort());
  const page = await context.newPage();
  page.errors = [];
  page.on('response', (r) => r.status() >= 500 && page.errors.push(`${r.status()} ${r.url()}`));
  await page.goto(shop + path, { waitUntil: 'load' });
  return page;
}

const post = (page, path, body) => page.evaluate(async ([url, data]) => {
  const token = document.querySelector('meta[name="csrf-token"]').content;
  const answer = await fetch(url, {
    method: 'POST', body: new URLSearchParams(data),
    headers: { 'X-CSRF-TOKEN': token, 'X-Requested-With': 'XMLHttpRequest' },
  });
  return answer.status;
}, [shop + path, body]);

const methods = (page) => page.$$eval('#shipping_location_content input', (all) => all.map((i) => ({
  name: i.parentElement.innerText.trim(), checked: i.checked })));
const total = async (page) => parseFloat((await page.locator('.final_amount_currency').first().innerText()).replace(/[^\d.]/g, ''));
const settled = async (page) => {
  await page.waitForTimeout(1500);
  await page.waitForLoadState('networkidle');
};

/** Until the list is there and its first charge has been read; the failure is reported, not thrown. */
const listed = (page) => page.waitForSelector('#shipping_location_content input', { timeout: 15000 })
  .then(() => settled(page), () => {});

async function order(page) {
  await page.locator('.place_order_submit').first().click();
  await page.waitForURL((url) => !url.pathname.endsWith('/checkout'), { timeout: 30000 }).catch(() => {});
  return page.url();
}

(async () => {
  const browser = await chromium.launch();

  // A shopper with a saved address, who changes nothing on the page.
  let page = await visit(browser, '/login');
  await page.fill('form input[name="email"]', process.env.JOURNEY_EMAIL);
  await page.fill('form input[name="password"]', process.env.JOURNEY_PASSWORD);
  await Promise.all([page.waitForNavigation(), page.locator('form input[name="password"]').press('Enter')]);
  check('the book is in the basket', await post(page, '/product_cart', { product_id: process.env.JOURNEY_PRODUCT, variant_id: 0, qty: 1 }) === 200);
  await page.goto(`${shop}/checkout`, { waitUntil: 'load' });
  await listed(page);
  let offered = await methods(page);
  check('a saved address brings its two delivery methods', offered.length === 2 && offered[0].checked, offered);
  check('the total carries the first one (30 + 10 % + 15)', await total(page) === 48, await total(page));

  await page.locator('#shipping_location_content input').nth(1).check();
  await settled(page);
  check('the other method changes the total (30 + 10 % + 5)', await total(page) === 38, await total(page));

  await page.evaluate(() => get_cartlist());
  await settled(page);
  await listed(page);
  offered = await methods(page);
  check('a redrawn summary keeps the methods and the choice', offered.length === 2 && offered[1].checked, offered);
  check('and the total', await total(page) === 38, await total(page));

  await page.fill('.coupon_code', 'WEB');
  await page.locator('.apply_coupon').click();
  await settled(page);
  await settled(page);
  offered = await methods(page);
  check('so does a coupon', offered.length === 2 && offered[1].checked, offered);
  if (shots) await page.screenshot({ path: `${shots}/web-signed-in.png`, fullPage: true });
  let at = await order(page);
  check('the signed-in order is placed', /order-complete|complete/.test(at), at + ' ' + await page.locator('body').innerText().then((t) => t.slice(0, 300)));
  check('no request failed', page.errors.length === 0, page.errors);

  // A guest who types an address, then places the order.
  page = await visit(browser, '/login');
  await post(page, '/product_cart', { product_id: process.env.JOURNEY_PRODUCT, variant_id: 0, qty: 1 });
  await page.goto(`${shop}/checkout`, { waitUntil: 'load' });
  await settled(page);
  const fields = { firstname: 'ليلى', lastname: 'حداد', email: 'guest@example.test', billing_user_telephone: '0999' };
  for (const [name, value] of Object.entries(fields)) await page.fill(`[name="billing_info[${name}]"]`, value);
  await page.fill('#billing_address', 'شارع بغداد');
  const pick = async (id) => {
    await page.waitForFunction((s) => document.querySelectorAll(`${s} option`).length > 1, id);
    await page.evaluate((s) => $(s).val($(`${s} option`).last().val()).trigger('change'), id);
    await settled(page);
  };
  await pick('#billing_country_id');
  await pick('#billing_state_id');
  await listed(page);
  offered = await methods(page);
  check('a typed address brings them too', offered.length === 2 && offered[0].checked, offered);
  if (shots) await page.screenshot({ path: `${shots}/web-guest.png`, fullPage: true });
  at = await order(page);
  check('the guest order is placed', /complete/.test(at), at);
  check('no request failed', page.errors.length === 0, page.errors);

  await browser.close();
  process.exit(failed ? 1 : 0);
})().catch((error) => {
  console.log(`[FAIL] ${error.message}`);
  process.exit(1);
});
