const { chromium } = require('playwright');
const fs = require('fs');
const AXE = fs.readFileSync(process.env.SS_AXE_PATH, 'utf8');
const B = process.env.SS_SF_BASE;
(async () => {
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, colorScheme: (process.env.CS || 'light') });
  const page = await ctx.newPage();
  for (const slug of process.argv.slice(2)) {
    await page.goto(`${B}/${slug}/home`, { waitUntil: 'domcontentloaded' });
    const href = await page.evaluate(() => { const a = document.querySelector('a[href*="/product/"]'); return a ? a.getAttribute('href') : null; });
    if (!href) { console.log(`  ${slug}: no product link`); continue; }
    const m = String(href).match(/\/product\/([^/?#]+)/);
    await page.goto(`${B}/${slug}/product/${m[1]}`, { waitUntil: 'load' });
    await page.waitForTimeout(700);
    await page.addScriptTag({ content: AXE });
    const r = await page.evaluate(async () => {
      const out = await window.axe.run(document, { runOnly: ['color-contrast'], resultTypes: ['violations'] });
      return out.violations.flatMap((v) => v.nodes.map((n) => ({
        t: n.target.join(' ').slice(0, 90),
        h: n.html.slice(0, 110).replace(/\s+/g, ' '),
        d: n.any && n.any[0] ? n.any[0].data : null,
      })));
    });
    console.log(`\n### ${slug}/product/${m[1]}  -- ${r.length} node(s)`);
    for (const n of r) console.log(`   ${n.t}\n     ${n.h}\n     ${n.d ? n.d.contrastRatio + ':1  ' + n.d.fgColor + ' on ' + n.d.bgColor + '  size=' + n.d.fontSize : ''}`);
  }
  await browser.close();
})();
