#!/usr/bin/env node
/* P03-D-03 -- WHY THE ARABIC EYEBROW GOT WIDER WHEN ITS TRACKING WAS REDUCED.
 *
 * The before/after probe measured «الوثائق» at 55.06px with `letter-spacing: 0.04em` and 64.48px
 * with `0.01em`. Less tracking, more width: that cannot be spacing alone (7 glyphs x 0.36px is
 * about 2.5px, and the wrong way round), so something about the SHAPING changes. This probe sweeps
 * the tracking on the real captured page and reports the rendered width at each value, so the
 * claim in the README is a measurement rather than a theory about the engine. */
const fs=require('fs'),os=require('os'),path=require('path'),http=require('http');
const {execFileSync}=require('child_process');
const S=require(require('path').resolve(__dirname, '../../../../../tests/Support/bin/check-storefront-keyboard-live.cjs'));
const REPO=require('path').resolve(__dirname, '../../../../..'), PORT=8998;
const dir=fs.mkdtempSync(path.join(os.tmpdir(),'trk-'));
execFileSync('php',['artisan','test','tests/Feature/Documentation/PlatformDocsKeyboardMeasurementTest.php','--filter','test_every_captured_docs_surface_is_the_surface_and_the_direction_it_claims'],
 {cwd:REPO,stdio:'ignore',env:Object.assign({},process.env,{SS_DOCS_HTML_DIR:dir})});
const server=http.createServer((req,res)=>{const u=decodeURIComponent(req.url.split('?')[0]);
 for(const r of [{p:'/__capture/',d:dir},{p:'/',d:path.join(REPO,'public')}]){ if(!u.startsWith(r.p))continue;
  const f=path.resolve(r.d,u.slice(r.p.length)); if(!f.startsWith(path.resolve(r.d)))break;
  if(fs.existsSync(f)&&fs.statSync(f).isFile()){res.writeHead(200,{'content-type':S.MIME[path.extname(f).toLowerCase()]||'application/octet-stream'});
   if(path.extname(f)==='.html')return res.end(String(fs.readFileSync(f)).split('http://localhost/').join(`http://127.0.0.1:${PORT}/`));
   return res.end(fs.readFileSync(f));}}
 res.writeHead(404);res.end('x');});
(async()=>{
 await new Promise(r=>server.listen(PORT,'127.0.0.1',r));
 const {chromium}=S.playwright(); const b=await chromium.launch();
 const c=await b.newContext({viewport:{width:1440,height:900},colorScheme:'light'});
 const p=await c.newPage();
 await p.goto(`http://127.0.0.1:${PORT}/__capture/docs-index-ar.html`,{waitUntil:'load'});
 const rows = await p.evaluate(`(function(){
   var e = document.querySelector('.ss-ps-eyebrow');
   var probe = document.createElement('span');
   probe.textContent = 'الوثائق';
   probe.style.font = getComputedStyle(e).font;
   probe.style.position = 'absolute';
   probe.style.whiteSpace = 'nowrap';
   document.body.appendChild(probe);
   var out = [];
   ['0','0.01em','0.04em','0.08em','0.5em','2em'].forEach(function(v){
     e.style.letterSpacing = v;
     var cs = getComputedStyle(e);
     var r = e.getBoundingClientRect();
     /* How many glyph runs the engine lays the text out in. A cursive Arabic word is one run; if
        tracking splits it, the count rises. Read from the TEXT NODE, so the padding box cannot
        hide the answer. */
     e.getBoundingClientRect();
     void e.offsetWidth;
     var range = document.createRange();
     range.selectNodeContents(e);
     out.push({ set: v, computed: cs.letterSpacing,
                boxWidth: Math.round(r.width*100)/100,
                textWidth: Math.round(range.getBoundingClientRect().width*100)/100,
                clientRects: range.getClientRects().length,
                /* A CONTROL ELEMENT, freshly created and carrying only the font: if the real
                   element's width will not move and this one's does, the obstacle is the real
                   element's box, not the engine's treatment of the script. */
                probeWidth: (function () {
                    probe.style.letterSpacing = v;
                    return Math.round(probe.getBoundingClientRect().width * 100) / 100;
                })(),
                text: e.textContent.trim() });
   });
   return out;
 })()`);
 console.log('«' + rows[0].text + '» at font-size 12px, on the real Arabic documentation index\n');
 console.log('  set        computed    text width   box width   client rects   bare-span control');
 rows.forEach(r => console.log('  ' + r.set.padEnd(11) + r.computed.padEnd(12)
   + String(r.textWidth).padStart(10) + String(r.boxWidth).padStart(12)
   + String(r.clientRects).padStart(15) + String(r.probeWidth).padStart(20)));
 await b.close(); server.close();
})();
