#!/usr/bin/env python3
"""
Render graph.json into a SELF-CONTAINED, OFFLINE graph.html.

Hard requirements, each the reason for a choice below:
  * ZERO external references. No CDN, no font host, no analytics, no remote image. The file must
    render with the machine's network cable pulled, because it is committed to a private repository
    and a viewer that phones out would make opening the artifact an egress event.
  * The graph data is INLINED as a JSON island, so there is no fetch() and no file:// XHR problem.
  * Plain SVG and hand-written JS -- no d3, no cytoscape. Those would have to be vendored in, and a
    vendored minified library inside a committed artifact is exactly the kind of unreadable blob a
    reviewer cannot audit.
  * Coordinates come from graph.json's deterministic layout, so the picture is stable between runs.
"""

import html
import json
import os
import sys

ROOT = os.path.abspath(sys.argv[1] if len(sys.argv) > 1 else '.')
OUT = os.path.join(ROOT, 'docs/architecture/graphify-out')

with open(os.path.join(OUT, 'graph.json'), encoding='utf-8') as fh:
    G = json.load(fh)

meta, nodes, edges = G['meta'], G['nodes'], G['edges']

PALETTE = {
    'route': '#f0883e', 'controller': '#58a6ff', 'model': '#3fb950', 'service': '#bc8cff',
    'support': '#a5d6ff', 'middleware': '#e3b341', 'policy': '#ff7b72', 'payment': '#ffa657',
    'provider': '#79c0ff', 'console': '#8b949e', 'observer': '#56d4dd', 'listener': '#56d4dd',
    'event': '#56d4dd', 'notification': '#d2a8ff', 'mail': '#d2a8ff', 'request': '#7ee787',
    'rule': '#7ee787', 'scope': '#ff7b72', 'other': '#6e7681', 'external_base': '#484f58',
    'masterplan_doc': '#f778ba',
}

EDGE_COLOR = {
    'uses': '#30363d', 'routes_to': '#8b5cf6', 'has_middleware': '#9e6a03',
    'extends': '#1f6feb', 'implements': '#238636', 'relationship': '#2ea043',
    'policy_for': '#da3633',
}

data = json.dumps({'meta': meta, 'nodes': nodes, 'edges': edges},
                  separators=(',', ':'), ensure_ascii=False)

cats = sorted(meta['counts']['by_category'].items(), key=lambda kv: -kv[1])
etypes = sorted(meta['counts']['by_edge_type'].items(), key=lambda kv: -kv[1])

legend_cat = ''.join(
    '<label class="chip"><input type="checkbox" data-cat="%s" checked>'
    '<span class="sw" style="background:%s"></span>%s <b>%d</b></label>'
    % (html.escape(c), PALETTE.get(c, '#6e7681'), html.escape(c), n) for c, n in cats)

legend_edge = ''.join(
    '<label class="chip"><input type="checkbox" data-etype="%s" checked>'
    '<span class="sw" style="background:%s"></span>%s <b>%d</b></label>'
    % (html.escape(t), EDGE_COLOR.get(t, '#30363d'), html.escape(t), n) for t, n in etypes)

HTML = """<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Store Syria &mdash; First-Party Architecture Graph</title>
<style>
  :root{--bg:#0e1117;--panel:#161b22;--panel2:#1c232c;--line:#2b3440;--fg:#e6edf3;
        --muted:#8b949e;--accent:#58a6ff}
  *{box-sizing:border-box}
  html,body{margin:0;height:100%;background:var(--bg);color:var(--fg);
        font:13px/1.45 ui-sans-serif,system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}
  #wrap{display:flex;height:100%}
  #side{width:330px;flex:0 0 330px;background:var(--panel);border-right:1px solid var(--line);
        overflow:auto;padding:14px}
  #main{flex:1;position:relative;overflow:hidden}
  h1{font-size:15px;margin:0 0 4px}
  h2{font-size:12px;text-transform:uppercase;letter-spacing:.07em;color:var(--muted);
     margin:16px 0 7px;font-weight:600}
  .meta{color:var(--muted);font-size:11px;margin:0 0 8px;word-break:break-word}
  .meta b{color:var(--fg);font-weight:600}
  input[type=search]{width:100%;padding:7px 9px;background:var(--panel2);color:var(--fg);
     border:1px solid var(--line);border-radius:6px;font:inherit}
  .chip{display:flex;align-items:center;gap:6px;padding:2px 0;cursor:pointer;color:var(--fg)}
  .chip b{margin-left:auto;color:var(--muted);font-weight:600}
  .sw{width:10px;height:10px;border-radius:2px;flex:0 0 10px}
  .btn{display:inline-block;padding:5px 9px;background:var(--panel2);border:1px solid var(--line);
       border-radius:6px;color:var(--fg);cursor:pointer;margin:2px 3px 2px 0;font-size:12px}
  .btn:hover{border-color:var(--accent)}
  svg{width:100%;height:100%;display:block;cursor:grab}
  svg.drag{cursor:grabbing}
  #tip{position:absolute;pointer-events:none;background:#0b0f14ee;border:1px solid var(--line);
       border-radius:6px;padding:7px 9px;font-size:12px;max-width:430px;display:none;z-index:9}
  #tip .k{color:var(--muted)}
  #sel{margin-top:10px;font-size:12px;border-top:1px solid var(--line);padding-top:10px}
  #sel .row{display:flex;gap:6px;padding:1px 0}
  #sel .row span:first-child{color:var(--muted);flex:0 0 86px}
  #sel code{background:var(--panel2);padding:1px 4px;border-radius:4px;word-break:break-all}
  .fin{color:#ffa657}
  #hits{color:var(--muted);font-size:11px;margin-top:5px}
  a{color:var(--accent)}
</style>
</head>
<body>
<div id="wrap">
  <div id="side">
    <h1>Store Syria &mdash; architecture graph</h1>
    <p class="meta">
      <b>__NODES__</b> nodes &middot; <b>__EDGES__</b> edges<br>
      commit <b>__COMMIT__</b><br>
      branch <b>__BRANCH__</b><br>
      generated <b>__GEN__</b><br>
      <b>__FIN__</b> nodes on a money path
    </p>
    <p class="meta">First-party only. No vendor, no WorkDo modules, no uploads, no secrets.
      Repo-relative paths. This file makes <b>no network request</b>.</p>

    <h2>Find</h2>
    <input type="search" id="q" placeholder="class, route, file&hellip;" autocomplete="off">
    <div id="hits"></div>
    <div>
      <span class="btn" id="reset">Reset view</span>
      <span class="btn" id="fin">Money paths only</span>
      <span class="btn" id="all">Show all</span>
    </div>

    <h2>Node kinds</h2>
    __LEGEND_CAT__
    <h2>Edge types</h2>
    __LEGEND_EDGE__
    <div id="sel"><span class="meta">Click a node for details.</span></div>
  </div>
  <div id="main">
    <svg id="svg"><g id="vp">
      <g id="ge" stroke-linecap="round"></g>
      <g id="gn"></g>
      <g id="gl"></g>
    </g></svg>
    <div id="tip"></div>
  </div>
</div>
<script id="graph-data" type="application/json">__DATA__</script>
<script>
(function(){
  "use strict";
  var G = JSON.parse(document.getElementById('graph-data').textContent);
  var PAL = __PALETTE__, EC = __EDGECOLOR__;
  var svg=document.getElementById('svg'), vp=document.getElementById('vp'),
      ge=document.getElementById('ge'), gn=document.getElementById('gn'),
      gl=document.getElementById('gl'), tip=document.getElementById('tip');
  var byId={}; G.nodes.forEach(function(n){byId[n.id]=n;});
  var hiddenCat={}, hiddenEt={}, finOnly=false, query='';

  function visibleNode(n){
    if(hiddenCat[n.category]) return false;
    if(finOnly && !n.financial) return false;
    if(query){
      var t=(n.id+' '+(n.label||'')+' '+(n.file||'')+' '+(n.route_name||'')).toLowerCase();
      if(t.indexOf(query)<0) return false;
    }
    return true;
  }

  function render(){
    var vis={}, nshown=0;
    G.nodes.forEach(function(n){ if(visibleNode(n)){ vis[n.id]=1; nshown++; } });
    var ef=[];
    G.edges.forEach(function(e){
      if(hiddenEt[e.type]) return;
      if(!vis[e.source]||!vis[e.target]) return;
      ef.push(e);
    });
    var pe=[];
    ef.forEach(function(e){
      var a=byId[e.source], b=byId[e.target];
      pe.push('<line x1="'+a.x+'" y1="'+a.y+'" x2="'+b.x+'" y2="'+b.y+'" stroke="'+
              (EC[e.type]||'#30363d')+'" stroke-width="0.7" stroke-opacity="0.55"/>');
    });
    ge.innerHTML=pe.join('');
    var pn=[], pl=[];
    G.nodes.forEach(function(n){
      if(!vis[n.id]) return;
      var r=Math.min(11,2.4+Math.sqrt(n.degree||0)*0.95);
      pn.push('<circle cx="'+n.x+'" cy="'+n.y+'" r="'+r.toFixed(2)+'" fill="'+
        (PAL[n.category]||'#6e7681')+'" stroke="#0e1117" stroke-width="0.5" data-id="'+
        esc(n.id)+'"/>');
      if((n.degree||0)>=26 || (query && nshown<=70)){
        pl.push('<text x="'+(n.x+r+2.5)+'" y="'+(n.y+3)+'" font-size="7.5" fill="#8b949e">'+
          esc(n.label||'')+'</text>');
      }
    });
    gn.innerHTML=pn.join(''); gl.innerHTML=pl.join('');
    document.getElementById('hits').textContent=nshown+' of '+G.nodes.length+
      ' nodes, '+ef.length+' of '+G.edges.length+' edges shown';
  }

  function esc(s){ return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;')
    .replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }

  // pan + zoom
  var k=1, tx=0, ty=0, dragging=false, sx=0, sy=0;
  function apply(){ vp.setAttribute('transform','translate('+tx+','+ty+') scale('+k+')'); }
  function fit(){
    var xs=G.nodes.map(function(n){return n.x;}), ys=G.nodes.map(function(n){return n.y;});
    var x0=Math.min.apply(null,xs), x1=Math.max.apply(null,xs);
    var y0=Math.min.apply(null,ys), y1=Math.max.apply(null,ys);
    var r=svg.getBoundingClientRect();
    k=Math.min(r.width/((x1-x0)||1), r.height/((y1-y0)||1))*0.9;
    tx=-x0*k+(r.width-(x1-x0)*k)/2; ty=-y0*k+(r.height-(y1-y0)*k)/2; apply();
  }
  svg.addEventListener('mousedown',function(e){dragging=true;sx=e.clientX-tx;sy=e.clientY-ty;
    svg.classList.add('drag');});
  window.addEventListener('mouseup',function(){dragging=false;svg.classList.remove('drag');});
  window.addEventListener('mousemove',function(e){
    if(dragging){tx=e.clientX-sx;ty=e.clientY-sy;apply();}
  });
  svg.addEventListener('wheel',function(e){
    e.preventDefault();
    var r=svg.getBoundingClientRect(), mx=e.clientX-r.left, my=e.clientY-r.top;
    var f=e.deltaY<0?1.12:1/1.12, nk=Math.max(0.05,Math.min(14,k*f));
    tx=mx-(mx-tx)*(nk/k); ty=my-(my-ty)*(nk/k); k=nk; apply();
  },{passive:false});

  // hover + select
  gn.addEventListener('mousemove',function(e){
    var id=e.target.getAttribute && e.target.getAttribute('data-id');
    if(!id){tip.style.display='none';return;}
    var n=byId[id];
    tip.innerHTML='<b>'+esc(n.label||n.id)+'</b><br><span class="k">'+esc(n.category)+
      ' &middot; '+esc(n.kind)+' &middot; degree '+(n.degree||0)+'</span>'+
      (n.file?'<br><span class="k">'+esc(n.file)+'</span>':'')+
      (n.financial?'<br><span class="fin">on a money path</span>':'');
    var r=svg.getBoundingClientRect();
    tip.style.display='block';
    tip.style.left=Math.min(e.clientX-r.left+12,r.width-440)+'px';
    tip.style.top=(e.clientY-r.top+12)+'px';
  });
  gn.addEventListener('mouseleave',function(){tip.style.display='none';});
  gn.addEventListener('click',function(e){
    var id=e.target.getAttribute && e.target.getAttribute('data-id');
    if(!id) return;
    var n=byId[id], out=[], inn=[];
    G.edges.forEach(function(ed){
      if(ed.source===id) out.push(ed.type+' \\u2192 '+(byId[ed.target].label||ed.target));
      if(ed.target===id) inn.push((byId[ed.source].label||ed.source)+' \\u2192 '+ed.type);
    });
    function row(a,b){return '<div class="row"><span>'+a+'</span><span>'+b+'</span></div>';}
    document.getElementById('sel').innerHTML=
      '<div><b>'+esc(n.label||n.id)+'</b></div>'+
      row('id','<code>'+esc(n.id)+'</code>')+
      row('kind',esc(n.kind)+' / '+esc(n.category))+
      (n.file?row('file','<code>'+esc(n.file)+'</code>'):'')+
      (n.verb?row('route',esc(n.verb)+' '+esc(n.uri||'')):'')+
      (n.route_name?row('name','<code>'+esc(n.route_name)+'</code>'):'')+
      (typeof n.cached!=='undefined'?row('cached',n.cached?'yes (Cachable)':'no'):'')+
      row('money',n.financial?'<span class="fin">yes</span>':'no')+
      row('degree',String(n.degree||0))+
      (out.length?'<div style="margin-top:6px"><span class="k">outgoing</span><br>'+
        out.slice(0,24).map(esc).join('<br>')+(out.length>24?'<br>&hellip;+'+(out.length-24):'')+'</div>':'')+
      (inn.length?'<div style="margin-top:6px"><span class="k">incoming</span><br>'+
        inn.slice(0,24).map(esc).join('<br>')+(inn.length>24?'<br>&hellip;+'+(inn.length-24):'')+'</div>':'');
  });

  document.getElementById('q').addEventListener('input',function(e){
    query=e.target.value.trim().toLowerCase(); render();
  });
  Array.prototype.forEach.call(document.querySelectorAll('[data-cat]'),function(cb){
    cb.addEventListener('change',function(){ hiddenCat[cb.getAttribute('data-cat')]=!cb.checked; render(); });
  });
  Array.prototype.forEach.call(document.querySelectorAll('[data-etype]'),function(cb){
    cb.addEventListener('change',function(){ hiddenEt[cb.getAttribute('data-etype')]=!cb.checked; render(); });
  });
  document.getElementById('reset').addEventListener('click',fit);
  document.getElementById('fin').addEventListener('click',function(){finOnly=true;render();});
  document.getElementById('all').addEventListener('click',function(){
    finOnly=false; hiddenCat={}; hiddenEt={}; query='';
    document.getElementById('q').value='';
    Array.prototype.forEach.call(document.querySelectorAll('#side input[type=checkbox]'),
      function(c){c.checked=true;});
    render();
  });

  render(); fit();
})();
</script>
</body>
</html>
"""

HTML = (HTML
        .replace('__NODES__', str(meta['counts']['nodes']))
        .replace('__EDGES__', str(meta['counts']['edges']))
        .replace('__COMMIT__', html.escape(meta['source_commit'][:9]))
        .replace('__BRANCH__', html.escape(meta.get('source_branch', '')))
        .replace('__GEN__', html.escape(meta['generated']))
        .replace('__FIN__', str(meta['counts'].get('financial_nodes', 0)))
        .replace('__LEGEND_CAT__', legend_cat)
        .replace('__LEGEND_EDGE__', legend_edge)
        .replace('__PALETTE__', json.dumps(PALETTE))
        .replace('__EDGECOLOR__', json.dumps(EDGE_COLOR))
        .replace('__DATA__', data.replace('</', '<\\/')))

with open(os.path.join(OUT, 'graph.html'), 'w', encoding='utf-8') as fh:
    fh.write(HTML)

print('graph.html written: %d bytes' % len(HTML.encode('utf-8')))
