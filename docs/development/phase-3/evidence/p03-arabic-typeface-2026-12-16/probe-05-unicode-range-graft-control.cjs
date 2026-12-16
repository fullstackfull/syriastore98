const { chromium } = require('playwright');
(async () => {
  const b = await chromium.launch();
  const ctx = await b.newContext();
  const p = await ctx.newPage();
  await p.goto('file://' + require('path').join(__dirname, 'probe-05-unicode-range-graft-control.html'), { waitUntil: 'load' });
  await p.waitForTimeout(800);
  const cdp = await ctx.newCDPSession(p);
  await cdp.send('DOM.enable'); await cdp.send('CSS.enable');
  const { root } = await cdp.send('DOM.getDocument', { depth: -1 });
  const stack=[root];
  while (stack.length) {
    const n = stack.pop();
    if (n.children) n.children.forEach(c=>stack.push(c));
    if (n.nodeType!==1) continue;
    const id = (n.attributes||[]).reduce((acc,v,i,arr)=> arr[i]==='id'?arr[i+1]:acc, null);
    if (!id) continue;
    const f = await cdp.send('CSS.getPlatformFontsForNode',{nodeId:n.nodeId});
    console.log(id, '->', (f.fonts||[]).map(x=>`${x.familyName}:${x.glyphCount}`).join(', '));
  }
  await b.close();
})();
