/* Did this slice's new landmark introduce a best-practice finding the four-rule sweep cannot see?
   Runs the WHOLE best-practice tag on a page set covering all three themes. Diagnostic, narrow. */
const { chromium } = require('playwright');
const fs = require('fs');
const AXE = fs.readFileSync(process.env.SS_AXE_PATH, 'utf8');
const B = process.env.SS_SF_BASE;
const URLS = process.argv.slice(2);
(async () => {
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
  const page = await ctx.newPage();
  const tally = {};
  let loads = 0;
  for (const u of URLS) {
    const res = await page.goto(B + u, { waitUntil: 'load', timeout: 30000 }).catch(() => null);
    if (!res || res.status() >= 400) { console.log(`  !! ${u}: ${res ? res.status() : 'nav failed'}`); continue; }
    loads++;
    await page.waitForTimeout(600);
    await page.addScriptTag({ content: AXE });
    const v = await page.evaluate(async () => {
      const r = await window.axe.run(document, {
        runOnly: { type: 'tag', values: ['best-practice'] }, resultTypes: ['violations'],
      });
      return r.violations.map((x) => ({ id: x.id, n: x.nodes.length,
        first: (x.nodes[0] ? x.nodes[0].html : '').slice(0, 100).replace(/\s+/g, ' ') }));
    });
    for (const x of v) {
      tally[x.id] = tally[x.id] || { n: 0, where: [], first: x.first };
      tally[x.id].n += x.n; tally[x.id].where.push(u);
    }
  }
  await browser.close();
  console.log(`\n  ${loads} load(s), axe tag best-practice, ALL rules in it`);
  const ids = Object.keys(tally).sort();
  if (!ids.length) { console.log('    no best-practice violations on any of them'); return; }
  for (const id of ids) {
    console.log(`    ${id.padEnd(34)} ${String(tally[id].n).padStart(4)} node(s)  ${tally[id].where.length} page(s)`);
    console.log(`        e.g. ${tally[id].first}`);
  }
})();
