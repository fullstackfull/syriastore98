const fs=require('fs'),os=require('os'),path=require('path'),http=require('http');
const {execFileSync}=require('child_process');
const S=require(require('path').resolve(__dirname, '../../../../../tests/Support/bin/check-storefront-keyboard-live.cjs'));
const REPO=require('path').resolve(__dirname, '../../../../..'), PORT=8997;
const dir=fs.mkdtempSync(path.join(os.tmpdir(),'typ-'));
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
 for (const cap of ['docs-index-ar','docs-index-en','docs-article-ar','docs-article-en']) {
  const c=await b.newContext({viewport:{width:1440,height:900},colorScheme:'light'});
  const p=await c.newPage();
  await p.goto(`http://127.0.0.1:${PORT}/__capture/${cap}.html`,{waitUntil:'load'});
  const out = await p.evaluate(`(function(){
    var sels = ['.ss-ps-eyebrow','.ss-ps-toc__title','.ss-ps-pager__label'];
    var rows = [];
    sels.forEach(function(sel){
      document.querySelectorAll(sel).forEach(function(e){
        var cs = getComputedStyle(e);
        var t = e.textContent.trim();
        rows.push({sel: sel, text: t.slice(0,40),
          letterSpacing: cs.letterSpacing, fontSize: cs.fontSize,
          textTransform: cs.textTransform,
          upperChangesText: t !== t.toUpperCase(),
          width: Math.round(e.getBoundingClientRect().width*100)/100});
      });
    });
    return rows;
  })()`);
  console.log('===', cap);
  out.forEach(r=>console.log('  ', JSON.stringify(r)));
  await c.close();
 }
 await b.close(); server.close();
})();
