/**
 * P2.5-B-02 -- WHAT THE PAGE SAID ABOUT ITSELF AT THE MOMENT THE PNG WAS TAKEN.
 * =================================================================================================
 *
 * A screenshot is evidence of CHROME, not of CONTENT. The coverage matrix's gate is file
 * EXISTENCE; `check-distinct-surface-captures.py` adds "no two surfaces share content" and
 * `detect-refusal-toast-captures.py` adds "this is not a picture of a permission toast". Neither
 * can see the third shape, which the engineering closure report names and leaves open: a capture
 * that is neither a duplicate nor a refusal but simply THE WRONG SCREEN -- or the right screen
 * with nothing on it.
 *
 * THE MEASURED FAILURE THIS EXISTS FOR. `resources/views/layouts/app.blade.php` is the WorkDo
 * layout. It contains ZERO `$slot` references and emits content with `@yield('content')`, so the
 * two Breeze views still in the `<x-*-layout>` shape passed their body as `$slot` to a layout that
 * never printed it: PERFECT CHROME AROUND AN EMPTY CONTENT AREA, HTTP 200, in all four
 * combinations, and nobody saw it. A sidecar that reads the landmark's rendered text is exactly
 * what would have caught it, which is why `contentInnerTextLen` is the field that matters here.
 *
 * AND WHY THERE ARE TWO LENGTHS RATHER THAN ONE. `shoot-fragments.cjs`'s own README records the
 * reading: the empty variant panel measured **17,186 characters of `textContent` and an
 * `innerText` of ZERO**, because its content was `META`, `SCRIPT`, `TEMPLATE`, `SCRIPT`, `SCRIPT`.
 * A content check over `textContent` therefore calls a screen that displays nothing populated.
 * Both are carried; `CaptureAssertionVerdict` judges `innerText` and quotes `textContent` in the
 * finding, so a reader can tell "nothing is there" from "something is there and does not render".
 *
 * THE LANDMARK IS THE ADMIN LAYOUT'S OWN CONTENT REGION, MEASURED RATHER THAN GUESSED.
 * `layouts/app.blade.php` opens `<div class="dash-content" id="ss-main" tabindex="-1">` and emits,
 * in order, `.page-header`, `<x-ss.maintenance-notice />` and then `@yield('content')` as a DIRECT
 * child with no wrapper of its own. So the page's own content is the landmark's children minus
 * the header and the notice -- and the header must be excluded, because it renders from
 * `@yield('page-title')` and would make an empty page look populated by its own breadcrumb.
 *
 * usage (from a harness):
 *   const { CAPTURE_ASSERTION_SCAN, writeSidecar } = require('./capture-assertion.cjs');
 *   const observed = await page.evaluate(CAPTURE_ASSERTION_SCAN, { status });
 *   writeSidecar(pngPath, { surface: uri, theme, dir, lang }, observed);
 *
 * The verdict is NOT taken here. `verify-capture-assertions.php` reads the sidecars and
 * `Tests\Support\Evidence\CaptureAssertionVerdict` decides, so the rules live in one place that
 * the unit suite drives without a browser.
 */
'use strict';

const crypto = require('crypto');
const fs = require('fs');
const path = require('path');

/**
 * Run inside the page. Takes `{ status }` because a response code is not observable from the DOM.
 */
const CAPTURE_ASSERTION_SCAN = (cfg) => {
  const squash = (s) => (s || '').replace(/\s+/g, ' ').trim();

  /* In the order the admin layout declares them; the generic landmarks are the fallback for a
     screen outside that layout (guest, installer, a theme layout). */
  const CANDIDATES = ['#ss-main', '.dash-content', 'main', '[role="main"]'];
  let landmark = null;
  let landmarkSelector = null;
  for (const sel of CANDIDATES) {
    const el = document.querySelector(sel);
    if (el) { landmark = el; landmarkSelector = sel; break; }
  }

  /* The page's OWN content: the landmark's children minus the shared header and the platform
     announcement, both of which render from the layout and not from the screen. */
  const SHARED = '.page-header, .ss-maintenance-notice';
  const INERT = 'script, style, template, noscript, link, meta';

  let contentTextLen = 0;
  let contentInnerTextLen = 0;
  let contentHead = '';
  let contentSha = '';

  if (landmark) {
    const own = [...landmark.children].filter(
      (el) => !el.matches(SHARED) && !el.matches(INERT)
    );

    /* `textContent` reads the markup; `innerText` reads what is PAINTED. They disagree by design
       on a container whose children are all inert or all display:none, which is the whole point. */
    const text = squash(own.map((el) => el.textContent || '').join(' '));
    const shown = squash(own.map((el) => el.innerText || '').join(' '));
    contentTextLen = text.length;
    contentInnerTextLen = shown.length;
    contentHead = shown.slice(0, 160);
    contentSha = shown;
  }

  const h1 = document.querySelector('h1.ss-page-title, h1');
  const mainStyle = document.getElementById('main-style-link');

  return {
    route: location.pathname,
    search: location.search || '',
    status: cfg && cfg.status != null ? cfg.status : null,
    title: squash(document.title),
    h1: h1 ? squash(h1.innerText) : '',
    landmarkSelector,
    landmarkFound: !!landmark,
    contentTextLen,
    contentInnerTextLen,
    contentHead,
    /* Hashed in Node, not here: a page's own text is the thing being attested, and carrying it
       whole into a sidecar beside a public evidence directory would put fixture data in it. */
    _contentForSha: contentSha,
    dataSsTheme: document.documentElement.getAttribute('data-ss-theme'),
    htmlDir: document.documentElement.getAttribute('dir'),
    htmlLang: document.documentElement.getAttribute('lang'),
    bodyBg: getComputedStyle(document.body).backgroundColor,
    mainStyleHref: mainStyle ? (mainStyle.getAttribute('href') || '') : null,
    /* BY ANCESTOR. The badge is a descendant of the bar and the bar's own panels carry neither
       class, so counting elements that themselves have the class misses most of it. APP_DEBUG is
       the control; this is the observation that says which setting the run really had. */
    debugbarRoots: document.querySelectorAll('.phpdebugbar, #phpdebugbar').length,
  };
};

/**
 * Write `<capture>.assert.json` beside the PNG.
 *
 * `claimed` is what the HARNESS says this capture is; `observed` is what the PAGE said. Keeping
 * them in separate objects is the point -- a sidecar that only recorded the observation could not
 * disagree with the claim, and the disagreement is the evidence.
 */
function writeSidecar(pngPath, claimed, observed) {
  const o = Object.assign({}, observed);
  const forSha = o._contentForSha || '';
  delete o._contentForSha;
  o.contentSha256 = crypto.createHash('sha256').update(forSha).digest('hex').slice(0, 32);

  const out = {
    capture: path.basename(pngPath),
    capturedAt: new Date().toISOString(),
    claimed,
    observed: o,
  };
  fs.writeFileSync(pngPath + '.assert.json', JSON.stringify(out, null, 2) + '\n');
  return out;
}

module.exports = { CAPTURE_ASSERTION_SCAN, writeSidecar };
