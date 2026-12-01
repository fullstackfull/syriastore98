/**
 * THE MERCHANT ADMIN, SWEPT: CONTROL INVENTORY (P2.5-F-04), CAPTURE ASSERTIONS (P2.5-B-02)
 * AND A FOUR-COMBINATION ACCESSIBILITY AND CONTRAST MEASUREMENT, IN ONE PASS.
 * =================================================================================================
 *
 * THREE PHASE 2.5 ROWS WHOSE REMAINING LIMB IS A MEASUREMENT, NOT A DECISION:
 *
 *  P2.5-F-04  "If a phase-wide claim is wanted, produce a control inventory (per surface: controls
 *             before, controls after) rather than inferring it from per-slice reviews." So the
 *             inventory here is a measurement over the RENDERED surfaces. It is not a reading of
 *             the slice reports, and it reports EXACT COUNTS PER SURFACE -- never a percentage,
 *             never a sample presented as a total.
 *
 *  P2.5-B-02  "build a per-capture assertion (route/title/landmark text read out of the page at
 *             capture time and stored beside the PNG)". `capture-assertion.cjs` does the reading;
 *             every PNG this harness writes gets its sidecar in the same step, so a capture and
 *             its assertion cannot come apart.
 *
 *  the cross-phase accessibility obligation: Arabic RTL and English LTR x light and dark, with
 *             `APP_DEBUG` OFF and `.phpdebugbar` excluded BY ANCESTOR.
 *
 * WHAT IS REUSED AND WHAT IS NEW. The compositing `paintedBg` walk, the WCAG `lum`/`ratio` pair,
 * the `visible` predicate and the text/control/icon split are reused IN SUBSTANCE from
 * `docs/development/phase-6/evidence/d25-p0516-shared-chrome-2026-11-30/measure-shared-chrome.cjs`,
 * which took them from `tests/Support/bin/measure-superadmin-premium-live.cjs`, which took them
 * from `census-low-contrast-text.cjs`. A number here is therefore the same KIND of number as one
 * there. CLAUDE.md records why that lineage matters: "a quick colour probe is NOT the instrument.
 * One reported FAIL twice where the real harness read clean, because it measured an anchor's
 * inherited colour on an element that no longer has text, and an un-composited 15% tint."
 *
 * TWO THINGS ARE NEW.
 *
 *  1. THE CONTROL INVENTORY, PER SURFACE, BY IDENTITY AND NOT ONLY BY COUNT. A count that moved
 *     cannot say WHICH control moved, and this project has a measured case of a target-size
 *     mutation surviving because a different component carried the same rule. So every control
 *     gets a stable key (tag + accessible name + the path or form field it acts on) and the whole
 *     sorted key list is written out. A before/after diff can then NAME the control that is gone,
 *     which is what "no merchant capability is lost to a visual change" actually requires.
 *
 *     AND IT COUNTS DOM PRESENCE, NOT ONLY WHAT IS ON SCREEN. The prohibition is "nothing is
 *     removed OR HIDDEN without an accessible way to reach it", and a control inside a closed
 *     dropdown or an unopened modal is present and reachable. Counting only `visible` elements
 *     would read a tidier menu as a lost capability; counting only the DOM would miss a control
 *     that is in the markup and unreachable. Both are reported, separately, for every surface.
 *
 *  2. THE SURFACE LIST IS DISCOVERED BY MEASUREMENT RATHER THAN HAND-PICKED. `--discover` drives
 *     every parameterless GET route as the principal and keeps the ones that LAND ON THEMSELVES,
 *     answer 200, render the admin content landmark and paint text in it. The reason that is not a
 *     convenience: CLAUDE.md records that a screen the principal cannot open answers
 *     `redirect()->back()` with HTTP 200, and that nine routes at once were photographed as the
 *     dashboard while every row reported "ok". A hand-picked list hides that; a discovery pass
 *     reports each exclusion with the reading that caused it.
 *
 * PREMISES, every one fatal to the cell rather than silent:
 *   - the landed path equals the requested one (the redirect-back trap above);
 *   - `data-ss-theme`, the dark host sheet and the dark body background all agree with the pass,
 *     because the admin theme is a SETTING and Playwright's `colorScheme` emulation changes
 *     nothing -- two identical "light" captures would otherwise wear different labels;
 *   - `dir` equals the pass's direction;
 *   - the number of `.phpdebugbar` roots is ZERO. Observed, never assumed: with the bar on, a
 *     harness measures `span.phpdebugbar-badge` at 3.89:1 and the COUNT of phantom findings is
 *     however many badges the bar happens to show -- four on one surface, three on another -- so
 *     the control is the setting and a harness that subtracts a constant is wrong on the next
 *     surface.
 *
 * NEITHER THE 4.5:1 FLOOR NOR THE 44px FLOOR MAY BE RELAXED TO MAKE A RUN PASS.
 *
 * usage:
 *   node measure-merchant-admin-sweep.cjs --discover --routes <file> --out <dir>
 *   node measure-merchant-admin-sweep.cjs --surfaces-file <json> --out <dir>
 *   node measure-merchant-admin-sweep.cjs --surfaces /dashboard,/order --combos dark-ar --out <dir>
 *        [--repo <path>] [--email …] [--no-shots] [--skip-state]
 *
 * `--skip-state` writes no preview state and still claims the combination it was asked for, so
 * every premise must fail and the run must report zero findings. The flag exists so the assertion
 * can be shown to bite; a harness whose dark pass silently measured the light theme reads as a
 * pass, which is a failure mode recorded twice in this repository.
 */
'use strict';

const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const crypto = require('crypto');
const fs = require('fs');
const path = require('path');

const { CAPTURE_ASSERTION_SCAN, writeSidecar } = require('./capture-assertion.cjs');

const argv = process.argv.slice(2);
const arg = (k, d) => { const i = argv.indexOf('--' + k); return i >= 0 ? argv[i + 1] : d; };
const has = (k) => argv.includes('--' + k);

/* Four directories up from docs/development/phase-2.5/tools/ is this file's own repository root.
   NOT a hard-coded path: `shoot-fragments.cjs` carried one and, run from a worktree, opened
   another checkout's fixture -- measured, and recorded in that file. */
const REPO = path.resolve(arg('repo', path.join(__dirname, '../../../..')));
const STATE_TOOL = path.join(REPO, 'docs/development/phase-2/tools/set-admin-preview-state.php');
const BASE = arg('base', 'http://127.0.0.1:8899');
const EMAIL = arg('email', 'merchant@example.test');
const PASSWORD = arg('password', 'password');
const STORE = arg('store', '1');
const OUT = arg('out', null);
const SHOTS = !!OUT && !has('no-shots');
const SKIP_STATE = has('skip-state');
const DISCOVER = has('discover');
const LABEL = arg('label', 'after');

const TARGET_FLOOR = 44;                      /* WCAG 2.5.5 / the owner's floor. Not a variable. */
const DARK_BODY_BG = 'rgb(34, 36, 44)';       /* measured: what the host's dark sheet sets. */

const phpEnv = {
  ...process.env,
  APP_ENV: 'local',
  DB_CONNECTION: 'sqlite',
  DB_DATABASE: path.join(REPO, 'database/p2dev.sqlite'),
  CACHE_STORE: 'file',
};

function setState(theme, dir, lang) {
  if (SKIP_STATE) return '(--skip-state: NOTHING WAS WRITTEN; this run is deliberately mislabelled)';
  return execFileSync('php', [STATE_TOOL, STORE, theme, dir, lang, EMAIL],
    { env: phpEnv, encoding: 'utf8' }).trim();
}

const COMBOS = arg('combos', 'light-en,dark-en,light-ar,dark-ar')
  .split(',').map(s => s.trim()).filter(Boolean)
  .map(name => {
    const [theme, lang] = name.split('-');
    return { name, theme, lang, dir: lang === 'ar' ? 'rtl' : 'ltr' };
  });

/* ------------------------------------------------------------------------------------------------
 * The in-page walk.
 * ---------------------------------------------------------------------------------------------- */
const SCAN = (cfg) => {
  const parse = s => (s.match(/[\d.]+/g) || []).map(Number);

  const paintedBg = (el) => {
    const L = [];
    for (let e = el; e; e = e.parentElement) {
      const c = parse(getComputedStyle(e).backgroundColor);
      if (c.length < 3) continue;
      const a = c[3] === undefined ? 1 : c[3];
      if (a <= 0) continue;
      L.push([c[0], c[1], c[2], a]);
      if (a >= 1) break;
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
  const ratio = (a, b) => {
    const x = lum(a), y = lum(b);
    return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05);
  };

  const clippedAway = cs => cs.clip === 'rect(0px, 0px, 0px, 0px)'
    || /inset\(\s*50%/.test(cs.clipPath || '')
    || (cs.clipPath || '') === 'circle(0px)';

  /*
   * TEXT PUSHED OUT OF ITS OWN BOX IS NOT PAINTED TEXT, AND THIS COST A FALSE FINDING.
   *
   * MEASURED 2026-12-01 on /app-setting in dark mode, before this predicate existed:
   *
   *     TEXT  1.48:1 (needs 4.5)  rgb(0,0,0) on rgb(38,43,51)  button.choices__button
   *           "Remove item"  /  "إزالة العنصر"
   *
   * The element's computed style is `text-indent: -9999px` with a `background-image` data URI:
   * Choices.js's image-replacement idiom, where the word "Remove item" is the accessible name and
   * the glyph is the background. The text is laid out 9999px to the side of a 20x20 box, so no
   * pixel of it is ever composited against that background and the ratio is about nothing.
   *
   * CLAUDE.md's standing rule is that the compositing text-node walk is the instrument and a
   * quick probe is not; the corollary is that the walk has to agree with what is PAINTED. The
   * threshold is the element's own width rather than a constant, so a 2px nudge stays measured
   * and a replacement idiom does not. The glyph itself is a non-text contrast question
   * (WCAG 1.4.11), which the icon walk below asks separately.
   */
  const indentedAway = (el, cs) => {
    const indent = parseFloat(cs.textIndent);
    if (!Number.isFinite(indent) || indent >= 0) return false;
    return Math.abs(indent) >= Math.max(el.getBoundingClientRect().width, 1);
  };

  const signature = (el) => {
    const cls = (el.className || '').toString().trim().replace(/\s+/g, '.');
    return el.tagName.toLowerCase() + (cls ? '.' + cls.slice(0, 60) : '');
  };

  /* BY ANCESTOR, not by the element's own class: the badge is a descendant of the bar and the
     bar's own panels carry neither class. The control is APP_DEBUG=false; this is the second line
     of defence so a debug-on instance cannot quietly inflate the inventory. */
  const inDebugBar = el => !!el.closest('.phpdebugbar, #phpdebugbar, .phpdebugbar-openhandler');

  const visible = (el) => {
    const r = el.getBoundingClientRect();
    if (r.width < 2 || r.height < 2) return false;
    const cs = getComputedStyle(el);
    if (cs.visibility === 'hidden' || cs.display === 'none' || parseFloat(cs.opacity) <= 0.05) return false;
    if (clippedAway(cs)) return false;
    if (indentedAway(el, cs)) return false;
    if (el.closest('.visually-hidden, .sr-only, .ss-visually-hidden')) return false;
    if (inDebugBar(el)) return false;
    return true;
  };

  /* ---------------- contrast: text, controls, icons ---------------- */
  const findings = [];
  const controls = [];
  const icons = [];

  for (const el of document.querySelectorAll('*')) {
    if (inDebugBar(el)) continue;
    const cs = getComputedStyle(el);

    /* A button with a bare text label qualifies for both walks; counting it twice inflates every
       total. The control walk is the better reading of a control, so the text walk yields it. */
    const isControlElement = (/^(button|a|input)$/i.test(el.tagName) || el.getAttribute('role') === 'button')
      && /(^|\s)(btn|ss-btn)(\s|-|$)/.test((el.className || '').toString());

    const ownText = [...el.childNodes].some(n => n.nodeType === 3 && n.textContent.trim());
    if (ownText && !isControlElement && visible(el)) {
      const fg = parse(cs.color).slice(0, 3);
      if (fg.length === 3) {
        const bg = paintedBg(el);
        const size = parseFloat(cs.fontSize);
        const floor = (size >= 24 || (parseInt(cs.fontWeight, 10) >= 700 && size >= 18.66)) ? 3 : 4.5;
        const n = ratio(fg, bg);
        if (n < floor) {
          findings.push({
            kind: 'text',
            fg: `rgb(${fg.join(',')})`, bg: `rgb(${bg.join(',')})`,
            ratio: Number(n.toFixed(2)), floor,
            sig: signature(el),
            sample: el.textContent.trim().replace(/\s+/g, ' ').slice(0, 40),
          });
        }
      }
    }

    if (isControlElement && visible(el)) {
      const label = (el.tagName.toLowerCase() === 'input' ? (el.value || '') : (el.innerText || ''))
        .trim().replace(/\s+/g, ' ');
      const fg = parse(cs.color).slice(0, 3);

      if (label && fg.length === 3) {
        const bg = paintedBg(el);
        const size = parseFloat(cs.fontSize);
        const floor = (size >= 24 || (parseInt(cs.fontWeight, 10) >= 700 && size >= 18.66)) ? 3 : 4.5;
        const n = ratio(fg, bg);
        controls.push({
          sig: signature(el), fg: `rgb(${fg.join(',')})`, bg: `rgb(${bg.join(',')})`,
          ratio: Number(n.toFixed(2)), floor, label: label.slice(0, 40), pass: n >= floor,
        });
      }

      /* An icon-only control has no text node in either walk; the glyph inherits the button's ink
         against the button's fill. Floor 3:1 -- WCAG 1.4.11 non-text, a WEAKER test than the one
         applied to labels. */
      if (!label && fg.length === 3) {
        const glyph = el.querySelector('i[class], svg, span[class*="icon"]');
        if (glyph) {
          const gfg = parse(getComputedStyle(glyph).color).slice(0, 3);
          const use = gfg.length === 3 ? gfg : fg;
          const bg = paintedBg(el);
          const n = ratio(use, bg);
          icons.push({
            sig: signature(el), fg: `rgb(${use.join(',')})`, bg: `rgb(${bg.join(',')})`,
            ratio: Number(n.toFixed(2)), floor: 3,
            label: (el.getAttribute('aria-label') || el.getAttribute('title')
              || el.getAttribute('data-bs-original-title') || '(unnamed)').trim().slice(0, 40),
            pass: n >= 3,
          });
        }
      }
    }
  }

  /* ---------------- the control inventory ----------------
     Two scopes, because they answer different questions. `page` is the screen's own controls --
     what a visual change to that screen could remove. `chrome` is the shared sidebar and topbar,
     identical on every surface, which would swamp a per-surface page count if folded in; a
     navigation entry point disappearing shows up there. */
  const CONTROL_SELECTOR = [
    'a[href]', 'button', 'input:not([type=hidden])', 'select', 'textarea',
    '[role="button"]', '[role="link"]', '[role="tab"]', '[role="switch"]', '[role="menuitem"]',
    '[data-ajax-popup]', '[onclick]',
  ].join(', ');

  const accName = (el) => {
    const aria = (el.getAttribute('aria-label') || '').trim();
    if (aria) return aria;
    const labelledBy = (el.getAttribute('aria-labelledby') || '').trim();
    if (labelledBy) {
      const parts = labelledBy.split(/\s+/)
        .map(id => document.getElementById(id))
        .filter(Boolean)
        .map(n => (n.textContent || '').trim());
      if (parts.join(' ').trim()) return parts.join(' ').trim();
    }
    const title = (el.getAttribute('title') || el.getAttribute('data-bs-original-title') || '').trim();
    if (title) return title;
    const own = (el.textContent || '').replace(/\s+/g, ' ').trim();
    if (own) return own;

    /*
     * A DESCENDANT `img[alt]` NAMES THE CONTROL, AND LEAVING IT OUT REFUTED FIVE FINDINGS AS
     * FALSE. Name-from-content recurses into children, and an `<img>` contributes its `alt`. All
     * five were re-read from the browser's own accessibility tree
     * (`Accessibility.getPartialAXTree` over CDP) on 2026-12-01 and every one was NAMED:
     *
     *     /users      a[href$=avatar-placeholder.svg]  -> "Profile photo of Rami Haddad"
     *     /dashboard  a.user-img                       -> "user-image"
     *     /dashboard  a.rounded-1                      -> "Damask Cotton Scarf"
     *
     * The remaining two of the five (`a.buttons-reset`, `a.buttons-reload`) are named from a
     * descendant `title`, which is why that is read below rather than only the element's own.
     */
    const imgAlt = [...el.querySelectorAll('img[alt]')]
      .map(img => (img.getAttribute('alt') || '').trim())
      .filter(Boolean)
      .join(' ')
      .trim();
    if (imgAlt) return imgAlt;

    /*
     * A DESCENDANT'S OWN NAME CONTRIBUTES TOO, AND `title` ALONE IS NOT ENOUGH -- BOOTSTRAP MOVES
     * IT. Measured 2026-12-01 on /stock-report, reading the accessibility tree and the live
     * attributes in the same pass:
     *
     *     a.buttons-reset   role=link  name="Reset"
     *       child <i class="ti ti-arrow-back-up" data-bs-toggle="tooltip"
     *                title="" data-bs-original-title="Reset" aria-label="Reset">
     *
     * The view's source writes `title="Reset"`; `bootstrap.Tooltip` then EMPTIES `title` and
     * republishes it as `data-bs-original-title` plus `aria-label`. So a walk that reads only
     * `title` sees an empty string and calls a named control nameless -- which is exactly what
     * happened: 16 findings on two shapes, all of them false, after the earlier pass had already
     * refuted five others. Reading what the browser reads is the whole discipline here.
     *
     * `aria-hidden` descendants contribute nothing, which is why the repaired pagination arrows
     * (`<i aria-hidden="true">` + `<span class="ss-visually-hidden">`) name themselves from the
     * span: measured role=link name="Previous" on the same page, in the same run.
     */
    const fromDescendant = [...el.querySelectorAll('*')]
      .filter(n => n.getAttribute('aria-hidden') !== 'true')
      .map(n => (n.getAttribute('aria-label')
        || n.getAttribute('title')
        || n.getAttribute('data-bs-original-title')
        || '').trim())
      .filter(Boolean)
      .join(' ')
      .trim();
    if (fromDescendant) return fromDescendant;

    /*
     * `value` NAMES ONLY A BUTTON-SHAPED INPUT, AND READING IT ON THE REST MASKED A REAL DEFECT.
     * HTML-AAM gives `input[type=button|submit|reset]` its name from `value`; a text or number
     * field does not. MEASURED 2026-12-01: `input.product-qty` on /order/create carries
     * `value="1"` and the browser computes role=spinbutton name="" -- genuinely nameless, and this
     * walk called it named "1". `placeholder` IS a last-resort name source, so it stays.
     */
    const type = (el.getAttribute('type') || '').toLowerCase();
    if (el.tagName === 'INPUT' && ['button', 'submit', 'reset'].includes(type)) {
      const value = (el.getAttribute('value') || '').trim();
      if (value) return value;
    }
    const placeholder = (el.getAttribute('placeholder') || '').trim();
    if (placeholder) return placeholder;

    const icon = el.querySelector('i[class]');
    if (icon) return 'icon:' + (icon.className || '').toString().trim().slice(0, 40);
    return '';
  };

  /* The target of the control: the path it navigates to, the field it edits, or the dialog it
     opens. Two buttons reading "Save" on one screen are different controls, and the key has to
     say so or a diff cannot name what moved. */
  const target = (el) => {
    const href = el.getAttribute('href');
    if (href && href !== '#' && !href.startsWith('javascript')) {
      try { return new URL(href, location.href).pathname; } catch (e) { return href; }
    }
    const popup = el.getAttribute('data-url') || el.getAttribute('data-size');
    if (el.hasAttribute('data-ajax-popup') && popup) {
      try { return 'popup:' + new URL(el.getAttribute('data-url') || '', location.href).pathname; }
      catch (e) { return 'popup'; }
    }
    const nm = el.getAttribute('name') || el.getAttribute('id');
    if (nm) return 'field:' + nm;
    const t = el.getAttribute('data-bs-target') || el.getAttribute('data-bs-toggle');
    if (t) return 'toggle:' + t;
    return (el.getAttribute('type') || el.tagName).toLowerCase();
  };

  const inventory = (rootSel) => {
    const roots = [...document.querySelectorAll(rootSel)];
    if (!roots.length) return { rootFound: false, all: 0, visible: 0, keys: [], byTag: {} };
    const seen = new Set();
    const keys = [];
    const byTag = {};
    let vis = 0;
    for (const root of roots) {
      for (const el of root.querySelectorAll(CONTROL_SELECTOR)) {
        if (inDebugBar(el)) continue;
        /* `[onclick]` and `[role=button]` can land on the same element as `button`; de-duplicate
           by the node, not by the selector that matched it. */
        if (seen.has(el)) continue;
        seen.add(el);
        const tag = el.tagName.toLowerCase() + (el.tagName === 'INPUT' ? ':' + (el.getAttribute('type') || 'text') : '');
        byTag[tag] = (byTag[tag] || 0) + 1;
        keys.push(tag + '|' + accName(el).slice(0, 60) + '|' + target(el));
        if (visible(el)) vis++;
      }
    }
    keys.sort();
    return { rootFound: true, all: seen.size, visible: vis, keys, byTag };
  };

  /* ---------------- target size, over the page's own controls ---------------- */
  const small = [];
  const main = document.querySelector('#ss-main, .dash-content');
  if (main) {
    for (const el of main.querySelectorAll('a[href], button, input:not([type=hidden]), select, [role="button"]')) {
      if (!visible(el)) continue;
      const r = el.getBoundingClientRect();
      if (r.width >= cfg.floor - 0.5 && r.height >= cfg.floor - 0.5) continue;
      small.push({
        sig: signature(el),
        w: Math.round(r.width), h: Math.round(r.height),
        label: accName(el).slice(0, 32),
      });
    }
  }

  /* ---------------- accessible names: a control nobody can announce ---------------- */
  const nameless = [];
  for (const el of document.querySelectorAll('a[href], button, [role="button"], input:not([type=hidden]), select, textarea')) {
    if (inDebugBar(el) || !visible(el)) continue;
    if (accName(el).replace(/^icon:.*/, '') !== '') continue;
    if (el.tagName === 'INPUT' || el.tagName === 'SELECT' || el.tagName === 'TEXTAREA') {
      const id = el.getAttribute('id');
      if (id && document.querySelector(`label[for="${CSS.escape(id)}"]`)) continue;
      if (el.closest('label')) continue;
    }
    nameless.push({ sig: signature(el), target: target(el) });
  }

  return {
    page: inventory('#ss-main, .dash-content'),
    chrome: inventory('.dash-sidebar, .dash-header'),
    findings, controls, icons, small, nameless,
  };
};

/* ---------------------------------------------------------------------------------------------- */

/*
 * SOME GET ROUTES ARE NOT PAGES, AND DRIVING THEM DAMAGES THE RUN THAT DRIVES THEM.
 *
 * This is NOT a tidiness filter and it is not a judgement about scope -- every surface excluded
 * for being the wrong KIND of screen is excluded by MEASUREMENT in the discovery pass and reported
 * with the reading that caused it. This list is only about side effects, and each entry was found
 * by driving the route:
 *
 *   /config-cache   writes a config cache for the whole application. The first discovery pass hit
 *                   it and the dev server then answered HTTP 500 on EVERY route, including /login,
 *                   until it was restarted -- the failure looked like a broken application rather
 *                   than like a route the harness had just called.
 *   /install/*      the installer wizard. It writes .env and runs migrations.
 *   /update/*       the updater. Same.
 *   logout, exit    /logout and /login-with-admin/exit end the session the harness is driving, so
 *                   every route after them is measured as an anonymous visitor.
 *   payment paths   gateway returns, notifies, callbacks and status probes. These are machine
 *                   endpoints that move money state and call out to a gateway; a harness has no
 *                   business driving one, and CLAUDE.md's standing rule is that payment behaviour
 *                   is not engineering's to change.
 *   export/download a file response, not a screen. `page.goto` on one either downloads or hangs.
 *
 * Returns the REASON, so the discovery output can print why rather than silently dropping it.
 */
function denyReason(u) {
  /*
   * `/platform/*` IS TWO OTHER LANES, NOT THE MERCHANT ADMIN, AND THE FIRST PASS KEPT SEVEN OF
   * THEM. `resources/views/platform/layout.blade.php` is the PUBLIC WEBSITE (Phase 03 M5) and its
   * landmark is `<main id="ss-ps-main">`, which the generic `main` fallback in
   * `CAPTURE_ASSERTION_SCAN` matched -- so /platform/contact, /docs, /faq, /features,
   * /getting-started, /legal and /pricing all read as merchant surfaces. The rest
   * (/platform/analytics, /platform/approvals, ...) DO extend `layouts.app`, but as PHASE 06
   * OPERATOR screens. Neither belongs in a merchant-admin inventory, and both have their own
   * workstream. The landmark check below is the general discriminator; this is the lane boundary
   * stated in one place so a reader does not have to infer it from an exclusion count.
   */
  if (/^\/platform(\/|$)/.test(u)) return 'Phase 03 public website / Phase 06 operator -- another lane';
  if (/^\/(install|update)(\/|$)/.test(u)) return 'installer-or-updater (writes .env and migrates)';
  if (u === '/config-cache') return 'caches config for the whole app (measured: broke the dev server)';
  if (/^\/logout|^\/login-with-admin\/exit/.test(u)) return 'ends the harness session';
  if (/(export|downloadable|download)/i.test(u)) return 'file response, not a screen';
  if (/(payment|pay-with|\/pay$|get-[a-z]+-status|call_back|callback|notify|\/cancel$)/i.test(u)) {
    return 'payment gateway endpoint -- moves money state and calls out';
  }
  return null;
}

function readRoutes() {
  const file = arg('routes', null);
  if (file) {
    return fs.readFileSync(file, 'utf8').split('\n').map(s => s.trim()).filter(Boolean);
  }
  const json = execFileSync('php', ['artisan', 'route:list', '--method=GET', '--json'],
    { cwd: REPO, env: phpEnv, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 });
  const rows = JSON.parse(json);
  const out = new Set();
  for (const r of rows) {
    const u = '/' + String(r.uri || '').replace(/^\/+/, '');
    if (u.includes('{')) continue;
    if (/^\/(api|_|sanctum|livewire|telescope|broadcasting)/.test(u)) continue;
    if (denyReason(u)) continue;
    out.add(u);
  }
  return [...out].sort();
}

function surfaces() {
  const file = arg('surfaces-file', null);
  if (file) return JSON.parse(fs.readFileSync(file, 'utf8')).surfaces;
  const list = arg('surfaces', null);
  if (list) return list.split(',').map(s => s.trim()).filter(Boolean);
  return readRoutes();
}

(async () => {
  if (OUT) fs.mkdirSync(OUT, { recursive: true });
  /*
   * `--disable-dev-shm-usage`: MEASURED. The first full discovery pass over 272 routes crashed the
   * renderer on `/landingpage/create` and then reported `page.goto: Page crashed` for EVERY route
   * after it -- 193 of 272 "navigation-error" exclusions that were really one crash, in a run that
   * still exited 0 and wrote a surfaces.json claiming 20 surfaces. That is the harness-lying shape
   * `shoot-fragments.cjs` already has a section about, so the crash is now both made less likely
   * here and RECOVERED FROM AND COUNTED below.
   */
  const browser = await chromium.launch({ args: ['--no-sandbox', '--disable-dev-shm-usage'] });

  const run = { label: LABEL, base: BASE, email: EMAIL, startedAt: new Date().toISOString() };
  const perCell = [];
  const excluded = [];
  const premiseFailures = [];
  const recoveries = [];
  const unsettled = [];
  const contrast = [];
  let measured = 0;

  const combos = DISCOVER ? [{ name: 'light-en', theme: 'light', lang: 'en', dir: 'ltr' }] : COMBOS;
  const list = surfaces();

  for (const combo of combos) {
    const written = setState(combo.theme, combo.dir, combo.lang);
    console.log(`\n=== ${combo.name} (theme=${combo.theme} dir=${combo.dir} lang=${combo.lang}) ===`);
    console.log(`    state: ${written}`);

    /*
     * A FRESH CONTEXT, SIGNED IN, AND REBUILDABLE. `session()` returns the page; the caller uses
     * the returned handle, because after a renderer crash the old one answers "Page crashed" for
     * the rest of the run -- which the first pass reported as 193 ordinary route exclusions.
     */
    let ctx = null;
    let page = null;
    const inFlight = { count: 0 };
    const session = async (abandonOld = false) => {
      /*
       * A CRASHED CONTEXT MUST BE ABANDONED, NOT CLOSED. `ctx.close()` on a context whose renderer
       * has gone throws Playwright's own `Error: Assertion error` from inside the CDP message
       * handler -- synchronously, from `process.processImmediate`, where no `.catch()` on the
       * returned promise can reach it. Measured: the first crash-recovery attempt died exactly
       * there, on `/platform/stores`, having just printed that it was rebuilding. The dead context
       * is left for `browser.close()` to reap.
       */
      if (ctx && !abandonOld) { await ctx.close().catch(() => null); }
      ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
      page = await ctx.newPage();
      /*
       * IN-FLIGHT AJAX IS COUNTED IN NODE, because the settle below cannot be decided from inside
       * the page alone -- see its own comment for the reading that proved it. `xhr` and `fetch`
       * only: a document, stylesheet or image is covered by `load`, and counting them would make
       * the condition unreachable on a page with a lazy image.
       */
      inFlight.count = 0;
      const isAjax = (r) => r.resourceType() === 'xhr' || r.resourceType() === 'fetch';
      page.on('request', (r) => { if (isAjax(r)) inFlight.count++; });
      page.on('requestfinished', (r) => { if (isAjax(r)) inFlight.count--; });
      page.on('requestfailed', (r) => { if (isAjax(r)) inFlight.count--; });
      /* Off-origin assets are BLOCKED, not merely unused: a CDN font or script that half-loads
         changes metrics, and a measurement that depended on it is not safe. */
      await page.route('**/*', (route) => {
        const u = route.request().url();
        if (u.startsWith(BASE) || u.startsWith('data:') || u.startsWith('blob:')) return route.continue();
        return route.abort();
      });
      await page.goto(BASE + '/login', { waitUntil: 'domcontentloaded' });
      await page.fill('input[name="email"]', EMAIL);
      await page.fill('input[name="password"]', PASSWORD);
      await Promise.all([
        page.waitForNavigation({ waitUntil: 'load' }).catch(() => null),
        page.click('button[type="submit"]'),
      ]);
      return page;
    };
    await session();

    for (const uri of list) {
      let resp = null;
      try {
        /*
         * `load`, NOT `networkidle`, AND THE REASON IS MEASURED. A discovery pass over 342 routes
         * with `networkidle` advanced about twenty routes in three minutes: most admin grids are
         * DataTables that poll, so the 500ms-quiet condition is never reached and every such page
         * burns the full navigation timeout before being measured anyway. `load` fires once the
         * stylesheets and scripts are in -- which is what a contrast and layout measurement needs
         * -- and the settle below covers the first paint of a grid's own rows.
         *
         * A page that genuinely never fires `load` is still a finding, not a silent skip: the
         * catch below records `navigation-error` by name.
         */
        resp = await page.goto(BASE + uri, { waitUntil: 'load', timeout: 20000 });
      } catch (e) {
        const msg = String(e.message);
        /*
         * A CRASHED RENDERER IS NOT A ROUTE FINDING, AND THE FIRST PASS FILED 193 OF THEM AS ONE.
         * Rebuild the session and drive the SAME route again; only a second failure is recorded,
         * and every recovery is counted so a reader can see how many cells were taken on a page
         * that had just been rebuilt.
         */
        if (/Page crashed|Target (page|closed)|browser has been closed/i.test(msg)) {
          recoveries.push(`${combo.name} ${uri}: ${msg.split('\n')[0]}`);
          console.log(`  ${uri.padEnd(40)} RENDERER CRASHED -- rebuilding the session and retrying`);
          try {
            await session(true);
            resp = await page.goto(BASE + uri, { waitUntil: 'load', timeout: 20000 });
          } catch (e2) {
            if (DISCOVER) { excluded.push({ uri, why: 'navigation-error', detail: String(e2.message).slice(0, 120) }); }
            else { premiseFailures.push(`${combo.name} ${uri}: navigation error after a session rebuild -- ${String(e2.message).split('\n')[0]}`); }
            continue;
          }
        } else {
          if (DISCOVER) { excluded.push({ uri, why: 'navigation-error', detail: msg.slice(0, 120) }); }
          else { premiseFailures.push(`${combo.name} ${uri}: navigation error -- ${msg.split('\n')[0]}`); }
          continue;
        }
      }
      /*
       * A FLAT SLEEP AFTER `load` IS A RACE, IT FIRED, AND THE OBVIOUS FIX FIRED DIFFERENTLY.
       *
       * This was `waitForTimeout(400)` -- the shape the support lane measured on a sibling
       * harness, where three runs of the SAME engine over `/setting` counted 15, 15 and then 13
       * controls with the verdict stable at 0 findings in every one. A run can examine two fewer
       * controls and still print PASS.
       *
       * MEASURED HERE, THREE IDENTICAL RUNS OVER EIGHT SURFACES (2026-12-01): `/customer` yielded
       * **16, 37, 16** controls. The 21 that came and went are exactly the ajax table's payload --
       * three row checkboxes, three "Select row" checkboxes, three account-status toggles, three
       * delete buttons, three timeline links, three name links, `Previous`/`Next`. Two of three
       * runs measured an empty grid. In a BEFORE/AFTER control inventory that is worse than a
       * wrong number: a surface read unpopulated on one side and populated on the other reports a
       * 21-control capability LOSS that does not exist, or hides a real one behind a spurious gain.
       *
       * THEN THE FIRST REPAIR MADE IT WORSE, AND ONLY RE-MEASURING SAID SO. Waiting until the
       * interactive-element count was "unchanged across two consecutive samples" took `/setting`
       * from a stable 28 to a stable 25, because that condition is satisfied BEFORE THE AJAX
       * STARTS: nothing has arrived, nothing changes between two samples 250ms apart, settled --
       * and it returned sooner than the flat 400ms it replaced. Stability is not the same as
       * completion, and a quiescence test with no floor measures the quiet before the work.
       *
       * SO THE CONDITION IS THREE THINGS, NOT ONE, AND NONE OF THEM IS `networkidle`. The note
       * above is right that `networkidle` is unusable here -- these grids poll, the 500ms-quiet
       * condition is never reached, and a discovery pass advanced about twenty routes in three
       * minutes. Instead:
       *
       *   1. A FLOOR. At least `SETTLE_FLOOR_MS` must pass, so the quiet before the first XHR
       *      cannot be mistaken for the quiet after the last one.
       *   2. NO AJAX IN FLIGHT. Counted in Node from `request`/`requestfinished`/`requestfailed`,
       *      filtered to `xhr` and `fetch`. A polling grid is still satisfiable: polls are
       *      periodic, so zero-in-flight moments exist between them, which is exactly why this
       *      works where `networkidle` cannot.
       *   3. THE MEASURED QUANTITY HAS STOPPED MOVING, over three consecutive samples rather than
       *      two -- the quantity this harness reports is the interactive-element set, so settling
       *      that is the condition that matters, and an ajax table cannot be mid-flight for three.
       *
       * BOUNDED, AND THE BOUND IS REPORTED. A surface still moving at the ceiling is recorded as
       * `unsettled` by name and counted, so a genuine never-settles page is visible in the output
       * instead of quietly becoming a short read again.
       *
       * ONE OF THE THREE IS INERT HERE, AND SAYING SO IS THE POINT. Measured by disabling the
       * in-flight arm alone and re-running the same eight surfaces three times: every count
       * identical, `/customer` stable at 37. **So the floor and the three-sample stability are
       * what fixed this; condition 2 caught nothing.** It is kept rather than deleted because it
       * is the only arm that would see an XHR arriving AFTER three stable samples -- a response
       * slower than 750ms, which none of these eight has and another surface may -- but nobody
       * should believe it is the repair. This project has twice shipped an inert change that read
       * as a finished one, and the defence against that is a measurement, not a preference.
       *
       * WHAT THE FIX IS WORTH, MEASURED ON BOTH SIDES OF THE INVENTORY: eight surfaces x three
       * runs x the after tree and the 2026-11-02 before tree -- 48 readings, every one stable and
       * every one equal to the published `control-inventory-per-surface.md`. The race had NOT
       * corrupted the published figures; nothing had made that so.
       */
      const settle = await (async () => {
        const countControls = () => page.evaluate(() => document.querySelectorAll(
          'a, button, input, select, textarea, [role="button"]'
        ).length);

        const SETTLE_FLOOR_MS = 900;
        const STEP_MS = 250;
        const CEILING_MS = 8000;

        const began = Date.now();
        let recent = [];
        let samples = 0;

        while (Date.now() - began < CEILING_MS) {
          await page.waitForTimeout(STEP_MS);
          const now = await countControls();
          samples++;
          recent.push(now);
          if (recent.length > 3) recent.shift();

          const quiet = inFlight.count <= 0;
          const stopped = recent.length === 3 && recent[0] === recent[1] && recent[1] === recent[2];

          if (Date.now() - began >= SETTLE_FLOOR_MS && quiet && stopped) {
            return { settled: true, controls: now, samples, ms: Date.now() - began };
          }
        }

        return {
          settled: false,
          controls: recent[recent.length - 1],
          samples,
          ms: Date.now() - began,
          inFlight: inFlight.count,
        };
      })();

      if (!settle.settled) {
        unsettled.push(`${combo.name} ${uri}: still moving at the ${settle.ms}ms ceiling `
          + `(${settle.samples} samples, ${settle.controls} interactive elements, `
          + `${settle.inFlight} ajax request(s) in flight)`);
      }

      const status = resp ? resp.status() : 0;
      const landed = new URL(page.url()).pathname;
      const ct = resp ? (resp.headers()['content-type'] || '') : '';

      const assertion = await page.evaluate(CAPTURE_ASSERTION_SCAN, { status });

      if (DISCOVER) {
        /* The exclusion reasons are READINGS, not judgements, and each is reported by name. */
        let why = null;
        if (status !== 200) why = 'http-' + status;
        else if (landed !== uri) why = 'redirected-to-' + landed;
        else if (!/text\/html/.test(ct)) why = 'not-html(' + ct.split(';')[0] + ')';
        else if (!assertion.landmarkFound) why = 'no-admin-landmark';
        /*
         * `#ss-main` IS THE MERCHANT ADMIN LAYOUT'S OWN ID. The scan falls back to `.dash-content`,
         * `main` and `[role=main]` so the module serves screens outside that layout too -- and
         * that fallback is exactly how the public website's `<main id="ss-ps-main">` read as a
         * merchant surface on the first pass. A merchant-admin inventory asks for the admin
         * layout, by name.
         */
        else if (assertion.landmarkSelector !== '#ss-main') why = 'not-the-admin-layout(' + assertion.landmarkSelector + ')';
        else if (assertion.contentInnerTextLen <= 0) why = 'landmark-rendered-no-text';
        if (why) { excluded.push({ uri, why, title: assertion.title }); continue; }
        perCell.push({ uri, title: assertion.title, h1: assertion.h1 });
        console.log(`  KEEP  ${uri.padEnd(40)} "${assertion.title}"`);
        continue;
      }

      /* ---- premises ---- */
      const bad = [];
      if (status !== 200) bad.push(`HTTP ${status}`);
      if (landed !== uri) bad.push(`landed on ${landed}`);
      const wantDark = combo.theme === 'dark';
      if (wantDark) {
        if (assertion.dataSsTheme !== 'dark') bad.push(`data-ss-theme=${assertion.dataSsTheme}`);
        if (assertion.bodyBg !== DARK_BODY_BG) bad.push(`bodyBg=${assertion.bodyBg}`);
        if (!/style-dark\.css/.test(assertion.mainStyleHref || '')) bad.push(`mainStyle=${assertion.mainStyleHref}`);
      } else {
        if (assertion.dataSsTheme === 'dark') bad.push('data-ss-theme=dark on a light pass');
        if (assertion.bodyBg === DARK_BODY_BG) bad.push('dark bodyBg on a light pass');
        if (/style-dark\.css/.test(assertion.mainStyleHref || '')) bad.push('dark sheet on a light pass');
      }
      if (assertion.htmlDir !== combo.dir) bad.push(`dir=${assertion.htmlDir}`);
      if (assertion.debugbarRoots !== 0) bad.push(`APP_DEBUG is ON: ${assertion.debugbarRoots} phpdebugbar root(s)`);
      if (!assertion.landmarkFound) bad.push('no admin content landmark');
      if (assertion.contentInnerTextLen <= 0) {
        bad.push(`empty content landmark (innerText 0, textContent ${assertion.contentTextLen})`);
      }
      if (bad.length) {
        premiseFailures.push(`${combo.name} ${uri}: ${bad.join(' | ')}`);
        console.log(`  ${uri.padEnd(40)} PREMISE FAILED: ${bad.join(' | ')}`);
        continue;
      }

      const a = await page.evaluate(SCAN, { floor: TARGET_FLOOR });
      measured++;

      a.findings.forEach(f => contrast.push({ combo: combo.name, uri, ...f }));
      a.controls.filter(c => !c.pass).forEach(f => contrast.push({ combo: combo.name, uri, kind: 'control', ...f }));
      a.icons.filter(c => !c.pass).forEach(f => contrast.push({ combo: combo.name, uri, kind: 'icon', ...f }));

      const cell = {
        uri, combo: combo.name,
        title: assertion.title, h1: assertion.h1,
        contentInnerTextLen: assertion.contentInnerTextLen,
        contentTextLen: assertion.contentTextLen,
        controls: {
          page: { all: a.page.all, visible: a.page.visible, byTag: a.page.byTag },
          chrome: { all: a.chrome.all, visible: a.chrome.visible },
        },
        controlKeys: a.page.keys,
        chromeKeys: a.chrome.keys,
        textFail: a.findings.length,
        controlFail: a.controls.filter(c => !c.pass).length,
        controlTotal: a.controls.length,
        iconFail: a.icons.filter(c => !c.pass).length,
        iconTotal: a.icons.length,
        smallTargets: a.small,
        nameless: a.nameless,
      };
      perCell.push(cell);

      console.log(`  ${uri.padEnd(40)} controls page=${a.page.all}/${a.page.visible}v chrome=${a.chrome.all} | text-fail=${a.findings.length} ctrl-fail=${cell.controlFail}/${a.controls.length} icon-fail=${cell.iconFail}/${a.icons.length} | small=${a.small.length} nameless=${a.nameless.length}`);
      a.findings.forEach(f => console.log(`        TEXT  ${f.ratio}:1 (needs ${f.floor})  ${f.fg} on ${f.bg}  ${f.sig}  "${f.sample}"`));
      a.controls.filter(c => !c.pass).forEach(f => console.log(`        CTRL  ${f.ratio}:1 (needs ${f.floor})  ${f.fg} on ${f.bg}  ${f.sig}  "${f.label}"`));
      a.icons.filter(c => !c.pass).forEach(f => console.log(`        ICON  ${f.ratio}:1 (needs ${f.floor})  ${f.fg} on ${f.bg}  ${f.sig}  "${f.label}"`));

      if (SHOTS) {
        const safe = uri.replace(/[^a-z0-9]+/gi, '_').replace(/^_|_$/g, '') || 'root';
        const file = path.join(OUT, `${safe}__${combo.name}.png`);
        await page.screenshot({ path: file, fullPage: true });
        /* THE SIDECAR IS WRITTEN IN THE SAME STEP AS THE PNG. A capture and its assertion cannot
           come apart, which is the point of P2.5-B-02: the matrix's gate is file existence, and a
           sidecar written later could be about a different render. */
        writeSidecar(file, { surface: uri, theme: combo.theme, dir: combo.dir, lang: combo.lang }, assertion);
      }
    }
    if (ctx) await ctx.close().catch(() => null);
  }

  if (!SKIP_STATE) setState('light', 'ltr', 'en');

  if (DISCOVER) {
    const byWhy = {};
    excluded.forEach(e => { byWhy[e.why.replace(/-to-.*/, '-to-…')] = (byWhy[e.why.replace(/-to-.*/, '-to-…')] || 0) + 1; });
    console.log('\n================ DISCOVERY ================');
    console.log(`routes probed          ${list.length}`);
    console.log(`merchant page surfaces ${perCell.length}`);
    console.log(`excluded               ${excluded.length}`);
    console.log(`renderer crashes       ${recoveries.length}`);
    recoveries.forEach(r => console.log(`   ~ ${r}`));
    console.log(`unsettled              ${unsettled.length}`);
    unsettled.forEach(u => console.log(`   ~ ${u}`));
    Object.entries(byWhy).sort((a, b) => b[1] - a[1]).forEach(([w, n]) => console.log(`   ${String(n).padStart(4)}  ${w}`));
    if (OUT) {
      fs.writeFileSync(path.join(OUT, 'surfaces.json'),
        JSON.stringify({ probedAt: run.startedAt, email: EMAIL, probed: list.length, surfaces: perCell.map(c => c.uri), titles: perCell, excluded }, null, 2) + '\n');
      console.log(`\nwrote ${path.join(OUT, 'surfaces.json')}`);
    }
    await browser.close();
    process.exit(0);
  }

  /* ---------------- grouped contrast census ---------------- */
  console.log('\n================ GROUPED CENSUS (theme, kind, colour pair) ================\n');
  const groups = new Map();
  for (const f of contrast) {
    const theme = f.combo.startsWith('dark') ? 'DARK ' : 'LIGHT';
    const key = `${theme}|${(f.kind || 'text').toUpperCase()}|${f.fg} on ${f.bg}|${f.ratio}|${f.floor}`;
    if (!groups.has(key)) groups.set(key, { n: 0, surfaces: new Set(), sigs: new Set(), samples: new Set() });
    const g = groups.get(key);
    g.n++; g.surfaces.add(f.uri); g.sigs.add(f.sig);
    if (f.sample || f.label) g.samples.add(f.sample || f.label);
  }
  if (!groups.size) console.log('(none)');
  for (const [key, g] of [...groups.entries()].sort((a, b) => b[1].n - a[1].n)) {
    const [theme, kind, pair, ratio, floor] = key.split('|');
    console.log(`${theme} ${kind.padEnd(7)} ${pair}  ${ratio}:1 (needs ${floor})  x${g.n} on ${g.surfaces.size} surfaces`);
    console.log(`      surfaces: ${[...g.surfaces].slice(0, 14).join(' ')}${g.surfaces.size > 14 ? ' …' : ''}`);
    console.log(`      selectors: ${[...g.sigs].join(' | ')}`);
    console.log(`      e.g.: ${[...g.samples].slice(0, 4).map(s => `"${s}"`).join(' ')}`);
    console.log('');
  }

  /* ---------------- the control inventory, per surface ---------------- */
  console.log('================ CONTROL INVENTORY, PER SURFACE (exact counts) ================\n');
  const bySurface = new Map();
  for (const c of perCell) {
    if (!bySurface.has(c.uri)) bySurface.set(c.uri, {});
    bySurface.get(c.uri)[c.combo] = c;
  }
  console.log('surface'.padEnd(42) + combos.map(c => c.name.padStart(12)).join('') + '   page controls (all / visible), per combination');
  for (const [uri, cells] of bySurface) {
    const cols = combos.map(c => {
      const cell = cells[c.name];
      return (cell ? `${cell.controls.page.all}/${cell.controls.page.visible}` : '-').padStart(12);
    }).join('');
    console.log(uri.padEnd(42) + cols);
  }

  const summary = {
    ...run,
    finishedAt: new Date().toISOString(),
    appDebug: 'off (asserted per cell: debugbarRoots must be 0)',
    combos: combos.map(c => c.name),
    surfacesRequested: list.length,
    cellsMeasured: measured,
    cellsExpected: list.length * combos.length,
    premiseFailures,
    rendererCrashes: recoveries,
    unsettled,
    contrastFindings: contrast,
    contrastGroupCount: groups.size,
    cells: perCell,
  };
  if (OUT) {
    fs.writeFileSync(path.join(OUT, 'measurements.json'), JSON.stringify(summary, null, 2) + '\n');
  }

  console.log('\n================ RESULT ================');
  console.log(`label                   ${LABEL}`);
  console.log(`principal               ${EMAIL}`);
  console.log(`surfaces requested      ${list.length}`);
  console.log(`combinations            ${combos.length} (${combos.map(c => c.name).join(', ')})`);
  console.log(`cells measured          ${measured} of ${list.length * combos.length}`);
  console.log(`renderer crashes        ${recoveries.length} (session rebuilt and the route re-driven)`);
  recoveries.forEach(r => console.log(`   ~ ${r}`));
  /* A surface still changing at the settle ceiling was measured mid-flight, so its control count
     is a reading of an unfinished page. Reported by name rather than absorbed. */
  console.log(`unsettled at the ceiling ${unsettled.length}`);
  unsettled.forEach(u => console.log(`   ~ ${u}`));
  console.log(`premise failures        ${premiseFailures.length}`);
  premiseFailures.forEach(f => console.log(`   ! ${f}`));
  console.log(`contrast findings       ${contrast.length} in ${groups.size} groups`);
  console.log(`small-target findings   ${perCell.reduce((n, c) => n + (c.smallTargets || []).length, 0)}`);
  console.log(`nameless-control findings ${perCell.reduce((n, c) => n + (c.nameless || []).length, 0)}`);
  if (OUT) console.log(`measurements            ${path.join(OUT, 'measurements.json')}`);

  const ok = !premiseFailures.length && !contrast.length;
  console.log(ok ? 'PASS' : `FAIL (${premiseFailures.length} premise, ${contrast.length} contrast)`);
  await browser.close();
  process.exit(ok ? 0 : 1);
})();
