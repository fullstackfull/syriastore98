#!/usr/bin/env node
'use strict';
/**
 * `GAP-526` — DOES THE WHATSAPP NOTIFICATION SWITCH ACTUALLY SAVE, IN A REAL BROWSER, AND CAN A
 * MERCHANT READ WHAT IT DEPENDS ON?
 *
 * NO REAL CUSTOMER DATA. The tenant is `database/seed-p2dev.php`; the one notification row this
 * needs is created here and deleted again.
 *
 * WHY A BROWSER AND NOT ONLY THE SUITE. The defect was a CLIENT sending the server a value it could
 * not read: `setting/index.blade.php` sent `$(this).attr('id')` — the prefixed DOM id — where the
 * handler wanted a row id, so every toggle answered HTTP 500 and saved nothing.
 * `WhatsappNotificationToggleTest` derives what the browser sends by reading the driver's source,
 * which is as close as PHP can get. **It cannot run the change event.** Here jQuery's own handler
 * fires on a real click, the real request goes out, and the row is read back out of the database.
 *
 * It also measures what no PHP test can: the instruction's contrast on a settings panel in dark
 * mode (a PAGE, not a dialog, so the design system's dark tokens apply and the host's `!important`
 * paragraph colour is what `.ss-field__hint` is in the override list for), and whether the
 * description the fieldset points at RESOLVES and is rendered rather than merely present.
 *
 * usage: node check-whatsapp-notification-live.cjs [baseUrl]
 *        the instance must be the documented preview on port 8899
 */
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const H = require('./live-harness.cjs');

const BASE = process.argv[2] || 'http://127.0.0.1:8899';
const STORE_ID = 1;
const EMAIL = 'merchant@example.test';
const PASSWORD = 'password';

const tinker = (code) => execFileSync('php', ['artisan', 'tinker', '--execute', code],
    { cwd: H.REPO, encoding: 'utf8' }).trim().split('\n').pop();

const stateOf = (id) => JSON.parse(tinker(
    `echo json_encode(['v' => DB::table('whatsapp_messages')->where('id', ${id})->value('is_active')]);`)).v;

(async () => {
    const r = H.reporter();

    /* ONE ROW, CREATED HERE AND REMOVED AT THE END. `seed-p2dev.php` creates none, and without one
       the panel renders an empty fieldset -- which would make every assertion below vacuous rather
       than failing, so the premise is explicit. Through Eloquent: `WhatsappMessage` is `Cachable`. */
    const created = JSON.parse(tinker(
        `$owner = DB::table('stores')->where('id', ${STORE_ID})->value('created_by');`
        + ` $m = new App\\Models\\WhatsappMessage();`
        + ` $m->forceFill(['name' => 'Order Placed', 'from' => 'order', 'user_id' => $owner,`
        + ` 'is_active' => 0, 'store_id' => ${STORE_ID}, 'created_by' => $owner])->save();`
        + ` (new App\\Models\\WhatsappMessage)->flushCache(); Cache::flush();`
        + ` echo json_encode(['id' => (int) $m->id, 'user' => (int) $owner]);`));

    r.check('premise · a notification row exists for store ' + STORE_ID,
        Number(created.id) > 0, 'could not create one', 'row ' + created.id);

    const browser = await chromium.launch({ args: ['--no-sandbox'] });

    try {
        for (const leg of H.LEGS) {
            H.applyLeg(leg, STORE_ID, EMAIL);

            /* Back to OFF before each leg, so "it saved" is a change this leg made. */
            tinker(`$m = App\\Models\\WhatsappMessage::withoutGlobalScopes()->find(${created.id});`
                + ` $m->is_active = 0; $m->save();`
                + ` (new App\\Models\\WhatsappMessage)->flushCache(); Cache::flush();`);

            const context = await browser.newContext({ viewport: { width: 1280, height: 950 } });
            const page = await context.newPage();
            page.on('pageerror', (e) => console.log('  (page error) ' + e.message.slice(0, 140)));

            await H.signIn(page, BASE, EMAIL, PASSWORD);
            await H.verifyLeg(page, leg, r.check);

            const open = await H.openPage(page, BASE, '/setting',
                '#pills-whatsapp_notify-tab', `${leg.id} · settings`, r.check);

            if (!open) { await context.close(); continue; }

            /* THE TAB IS OPENED THE WAY A MERCHANT OPENS IT: the panel is fetched by the page's own
               POST to /setting-form, so injecting the HTML would reproduce the markup and not the
               request, and the request is half of what is under test. */
            const requests = [];
            page.on('request', (req) => {
                if (req.url().includes('update-whatsapp-notification')) { requests.push(req.url()); }
            });

            await page.click('#pills-whatsapp_notify-tab');

            let panelOpen = true;
            try {
                await page.waitForSelector('#whatsapp_notify-group-help', { timeout: 20000 });
            } catch (e) {
                panelOpen = false;
            }

            r.check(`${leg.id} · the WhatsApp panel loaded and carries its instruction`, panelOpen,
                'no #whatsapp_notify-group-help after 20s -- the tab did not load, or the group '
                + 'carries no instruction');

            if (!panelOpen) { await context.close(); continue; }

            r.check(`${leg.id} · the debugbar is not in the page`,
                (await page.$('.phpdebugbar')) === null,
                'APP_DEBUG/DEBUGBAR_ENABLED must be off, or the contrast walk measures its badges');

            const g = await page.evaluate(() => {
                const hint = document.getElementById('whatsapp_notify-group-help');
                const fs = hint ? hint.closest('fieldset') : null;
                const sw = document.querySelector('.whatsapp-notification');

                return {
                    describedBy: fs ? fs.getAttribute('aria-describedby') : null,
                    hintIds: document.querySelectorAll('[id="whatsapp_notify-group-help"]').length,
                    hintVisible: hint ? !!hint.offsetParent : false,
                    hintText: hint ? (hint.textContent || '').trim() : null,
                    legend: fs && fs.querySelector('legend')
                        ? (fs.querySelector('legend').textContent || '').trim() : null,
                    switchInFieldset: !!(fs && sw && fs.contains(sw)),
                    domId: sw ? sw.id : null,
                    rowId: sw ? sw.getAttribute('data-notification-id') : null,
                    checked: sw ? sw.checked : null,
                };
            });

            r.check(`${leg.id} · the instruction is bound to the fieldset the switches are in`,
                g.describedBy === 'whatsapp_notify-group-help' && g.switchInFieldset,
                `describedby=${g.describedBy} switch inside=${g.switchInFieldset}`);

            r.check(`${leg.id} · the description resolves, is unique and is rendered`,
                g.hintIds === 1 && g.hintVisible,
                `ids=${g.hintIds} rendered=${g.hintVisible}`);

            r.check(`${leg.id} · the legend and the description are in ${leg.lang}`,
                g.legend !== null && g.hintText !== null
                && (leg.lang === 'ar') === /[؀-ۿ]/.test(g.legend)
                && (leg.lang === 'ar') === /[؀-ۿ]/.test(g.hintText),
                `legend=${JSON.stringify(g.legend)} hint=${JSON.stringify((g.hintText || '').slice(0, 60))}`,
                JSON.stringify((g.hintText || '').slice(0, 44)));

            /* THE DEFECT ITSELF: the DOM id is prefixed, the row id is not, and the toggle must
               send the SECOND. Both read off the live element. */
            r.check(`${leg.id} · the switch carries a row id distinct from its DOM id`,
                g.rowId !== null && g.domId !== null && g.rowId !== g.domId
                && String(g.rowId) === String(created.id),
                `domId=${g.domId} rowId=${g.rowId} expected=${created.id}`,
                `domId=${g.domId} rowId=${g.rowId}`);

            r.check(`${leg.id} · the switch starts OFF, so a save is observable`,
                g.checked === false, `checked=${g.checked}`);

            for (const [what, selector] of [
                ['description', '#whatsapp_notify-group-help'],
                /* SCOPED TO THE FIELDSET THAT OWNS THE HINT, not to the tab pane: the pane
                   holds other legends and `#eco-whatsapp_notify legend` matched none at all on this
                   instance -- measured as "not in the page", which is a harness miss, not a defect. */
                ['legend', 'fieldset[aria-describedby="whatsapp_notify-group-help"] legend'],
            ]) {
                const probe = await page.evaluate(H.CONTRAST_PROBE, selector);

                r.check(`${leg.id} · the ${what} is readable (AA 4.5:1)`,
                    !probe.missing && probe.ratio >= 4.5,
                    probe.missing ? 'not in the page' : `${probe.ratio}:1 on ${probe.bg}`,
                    `${probe.ratio}:1 on ${probe.bg}`);
            }

            // =====================================================================================
            //  THE ROUND TRIP — jQuery's own change handler, the real request, the real row
            // =====================================================================================
            /*
             * THE LABEL IS WHAT A MERCHANT CLICKS, and it is also the only thing Playwright WILL
             * click: `x-ss.switch` draws a track and the real `<input class="ss-switch__input">` is
             * visually hidden, so clicking the input times out on invisibility -- measured, 30s.
             * `label.ss-switch` wraps the input, so this is both faithful and clickable.
             */
            const toggleLabel = page.locator('label.ss-switch:has(.whatsapp-notification)').first();

            r.check(`${leg.id} · the switch is reachable by its label, the way a merchant clicks it`,
                await toggleLabel.count() > 0,
                'no label.ss-switch wraps the .whatsapp-notification input');

            await toggleLabel.click();
            await page.waitForTimeout(1600);

            r.check(`${leg.id} · the click really sent a toggle request`,
                requests.length > 0, 'no request to update-whatsapp-notification was made');

            r.check(`${leg.id} · and it sent the ROW id, not the DOM id`,
                requests.length > 0
                && requests[0].includes('notification_id=' + created.id)
                && ! requests[0].includes('whatsapp-notify-'),
                'sent: ' + (requests[0] || '(none)'),
                'notification_id=' + created.id);

            r.check(`${leg.id} · the row is now ON in the database`,
                Number(stateOf(created.id)) === 1,
                'is_active = ' + String(stateOf(created.id)) + ' -- the toggle did not save');

            /* AND OFF AGAIN, so "it writes 1 unconditionally" cannot satisfy the case above. */
            await toggleLabel.click();
            await page.waitForTimeout(1600);

            r.check(`${leg.id} · and it turns back OFF`,
                Number(stateOf(created.id)) === 0,
                'is_active = ' + String(stateOf(created.id)) + ' after a second click');

            /* The merchant is told, rather than left guessing — the toast the page shows. */
            const toast = await page.evaluate(
                () => document.body.innerText.includes('successfully')
                    || !!document.querySelector('.notifier-container, .toast, #toast-container'));

            r.check(`${leg.id} · the merchant gets feedback on the toggle`, toast === true,
                'no success toast and no toast container after a successful toggle');

            await context.close();
        }
    } finally {
        await browser.close();
        /* The fixture row removed, so `inventory-product-fields.cjs` and the settings harnesses see
           the tree they expect. */
        tinker(`App\\Models\\WhatsappMessage::withoutGlobalScopes()->whereKey(${created.id})->delete();`
            + ` (new App\\Models\\WhatsappMessage)->flushCache(); Cache::flush();`);
    }

    console.log('\ncases: ' + r.cases + '   failures: ' + r.failures.length);
    for (const f of r.failures) { console.log('  - ' + f); }
    process.exit(r.failures.length ? 2 : 0);
})().catch((e) => { console.error('HARNESS FAILED', e && e.stack ? e.stack : e); process.exit(1); });
