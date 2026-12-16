/* How many DISTINCT computed font-family stacks exist on a storefront page?
 * Decides whether appending to one declaration can reach every element. */
const { chromium } = require('playwright');
const B = process.env.SS_SF_BASE || 'http://127.0.0.1:8319';
const SURFACES = [
  ['stylique','damascus-textiles'], ['techzonix','p3fixt-homs-tech'], ['greentic','p3fixt-latakia-green'],
];
(async () => {
  const browser = await chromium.launch();
  for (const [theme, slug] of SURFACES) {
    for (const locale of ['ar']) {
      const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
      const page = await ctx.newPage();
      await page.goto(`${B}/change-language-store/${locale}`, { waitUntil: 'domcontentloaded' }).catch(()=>{});
      for (const route of ['/home','/product-list']) {
        await page.goto(`${B}/${slug}${route}`, { waitUntil: 'load', timeout: 30000 }).catch(()=>{});
        await page.waitForTimeout(900);
        const out = await page.evaluate(() => {
          const AR = /[؀-ۿ]/;
          const stacks = {}, arabicStacks = {};
          document.querySelectorAll('body *').forEach((el) => {
            const tag = el.tagName.toLowerCase();
            if (['script','style','svg','path','noscript'].includes(tag)) return;
            const ff = getComputedStyle(el).fontFamily;
            stacks[ff] = (stacks[ff]||0)+1;
            const direct = [...el.childNodes].filter(n=>n.nodeType===3 && AR.test(n.nodeValue||''));
            if (direct.length) arabicStacks[ff] = (arabicStacks[ff]||0)+1;
          });
          return { stacks, arabicStacks };
        });
        console.log(`\n${theme} ${route} (${locale}) -- distinct stacks on elements: ${Object.keys(out.stacks).length}`);
        Object.entries(out.stacks).sort((a,b)=>b[1]-a[1]).slice(0,8)
          .forEach(([k,v]) => console.log(`   ${String(v).padStart(4)}  ${k}`));
        console.log(`   -- stacks carrying ARABIC text: ${Object.keys(out.arabicStacks).length}`);
        Object.entries(out.arabicStacks).sort((a,b)=>b[1]-a[1])
          .forEach(([k,v]) => console.log(`   AR ${String(v).padStart(3)}  ${k}`));
      }
      await ctx.close();
    }
  }
  await browser.close();
})();
