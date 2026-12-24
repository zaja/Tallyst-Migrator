<?php
/**
 * console.php — visual export console (Phase 1).
 *
 * Wires up the endpoints: run.php (status/start/slice/logs), validate.php,
 * build.php, download.php. The heartbeat loop lives in JS; pausing = breaking
 * the loop (state survives in SQLite, "Resume" continues from the cursor).
 * One click runs all of it: export, then package, then the files to download.
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use XFFM\Security;

(new Security())->enforcePage();

$e = static fn($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Tallyst &middot; XF &rarr; Flarum Export console</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet">
<style>
  :root{
    color-scheme:dark;
    --bg:#080a0e; --bg-grad:#0b1f14;
    --surface:#11161d; --surface-2:#161c25; --surface-3:#1b232e;
    --border:#232c38; --border-soft:#1a212b;
    --text:#e9eef4; --muted:#92a0b0; --muted-2:#6b7785;
    --accent:#3fb950; --accent-2:#2ea043; --accent-deep:#196c2e;
    --accent-glow:rgba(63,185,80,.16);
    --blue:#6cb6ff; --amber:#e3b341; --red:#f85149; --green:#56d364;
    --radius:14px; --radius-sm:9px;
    --shadow:0 1px 0 rgba(255,255,255,.03) inset, 0 1px 2px rgba(0,0,0,.5), 0 12px 32px -16px rgba(0,0,0,.7);
    --mono:'JetBrains Mono',ui-monospace,Menlo,Consolas,monospace;
  }
  *{box-sizing:border-box}
  html,body{margin:0}
  body{
    font:14px/1.55 'Inter',system-ui,-apple-system,Segoe UI,Roboto,sans-serif;
    color:var(--text);
    background:
      radial-gradient(1200px 600px at 80% -10%, var(--bg-grad) 0%, transparent 55%),
      radial-gradient(900px 500px at -10% 0%, #0c1722 0%, transparent 50%),
      var(--bg);
    background-attachment:fixed;
    padding:26px 22px 60px;
    -webkit-font-smoothing:antialiased;
  }
  .wrap{max-width:1080px;margin:0 auto}
  .num{font-variant-numeric:tabular-nums;font-feature-settings:"tnum"}

  /* ---------- Header ---------- */
  .topbar{display:flex;align-items:center;gap:14px;margin-bottom:22px}
  .logo{
    width:42px;height:42px;border-radius:11px;flex:0 0 auto;display:grid;place-items:center;
    background:linear-gradient(145deg,var(--accent) 0%,var(--accent-deep) 100%);
    box-shadow:0 6px 18px -6px var(--accent-glow),0 0 0 1px rgba(63,185,80,.35) inset;
    color:#04130a;
  }
  .logo svg{width:24px;height:24px;stroke:#04130a}
  .brand h1{font-size:18px;font-weight:700;margin:0;letter-spacing:-.2px;color:#fff;display:flex;align-items:center;gap:9px}
  .brand .name{color:#3ad07a;font-weight:800}
  .brand .flow{color:var(--muted-2);font-weight:500}
  .brand .sub{margin:2px 0 0;color:var(--muted);font-size:12.5px;display:flex;align-items:center;gap:8px}
  .spacer{flex:1}
  .chip{
    display:inline-flex;align-items:center;gap:6px;font-size:11.5px;font-weight:600;
    padding:5px 11px;border-radius:999px;border:1px solid var(--border);background:var(--surface);
  }
  .chip svg{width:13px;height:13px}
  .chip.ro{color:var(--amber);border-color:rgba(227,179,65,.3);background:rgba(227,179,65,.08)}
  .chip.ver{color:var(--muted);font-family:var(--mono);font-size:11px}
  .statuspill{display:inline-flex;align-items:center;gap:8px;font-size:12.5px;color:var(--muted)}
  #status-dot{width:9px;height:9px;border-radius:50%;background:var(--muted-2);box-shadow:0 0 0 3px rgba(110,119,133,.12)}
  #status-dot.run{background:var(--accent);box-shadow:0 0 0 3px var(--accent-glow);animation:pulse 1.2s infinite}
  #status-dot.done{background:var(--green);box-shadow:0 0 0 3px rgba(86,211,100,.18)}
  #status-dot.err{background:var(--red);box-shadow:0 0 0 3px rgba(248,81,73,.18)}
  @keyframes pulse{50%{opacity:.35}}

  /* ---------- Cards ---------- */
  .card{
    background:linear-gradient(180deg,var(--surface-2) 0%,var(--surface) 100%);
    border:1px solid var(--border);border-radius:var(--radius);
    padding:18px 20px;margin-bottom:16px;box-shadow:var(--shadow);
  }
  .card-h{display:flex;align-items:center;gap:9px;margin:0 0 14px}
  .card-h svg{width:15px;height:15px;stroke:var(--accent);opacity:.9}
  .card-h h2{font-size:11.5px;font-weight:700;margin:0;color:var(--muted);text-transform:uppercase;letter-spacing:.7px}
  .card-h .hint{margin-left:auto;font-size:11.5px;color:var(--muted-2)}

  /* ---------- Steps ---------- */
  .main{padding:24px}
  .steps{list-style:none;display:flex;gap:10px;margin:0 0 24px;padding:0}
  .steps li{flex:1;display:flex;align-items:center;gap:11px;padding:12px 14px;border:1px solid var(--border);
    border-radius:var(--radius-sm);background:var(--surface);color:var(--muted)}
  .steps .n{width:28px;height:28px;flex:0 0 auto;display:grid;place-items:center;border-radius:50%;
    border:2px solid #435062;font-weight:700;font-size:13px}
  .steps b{display:block;font-size:14px;font-weight:600}
  .steps small{display:block;font-size:12px}
  .steps li.now{border-color:var(--accent);background:rgba(63,185,80,.09);color:var(--text)}
  .steps li.now .n{border-color:var(--accent);background:var(--accent);color:#04130a}
  .steps li.ok{color:var(--text)}
  .steps li.ok .n{border-color:var(--green);color:var(--green)}
  .now-h{margin:0 0 6px;font-size:22px;line-height:1.3;font-weight:700;color:#fff}
  .now-p{margin:0 0 18px;max-width:68ch;font-size:15px;color:#b4bfcc}
  .main.ready{border-color:var(--green);box-shadow:0 0 0 1px var(--green),var(--shadow)}
  .main.ready .now-h{color:var(--green)}
  .main.error .now-p{color:#ffb3ae}
  .main .overall{margin-bottom:18px}
  .actions{display:flex;flex-wrap:wrap;gap:10px}
  .actions button{font-size:15px;padding:12px 20px}
  .files{margin-top:20px}
  .next{margin-top:22px;padding:18px 20px;border:1px solid var(--border);border-radius:var(--radius-sm);background:var(--bg)}
  .next h3{margin:0 0 10px;font-size:16px;color:#fff}
  .next ol{margin:0;padding-left:22px}
  .next li{margin-bottom:10px;line-height:1.6}
  .next p{margin:4px 0 0;color:#b4bfcc}
  .next a{color:var(--blue)}
  .next code,.next pre{font-family:var(--mono);font-size:13px;color:var(--green)}
  .next pre{margin:6px 0;padding:9px 12px;border-radius:8px;background:var(--surface-3);overflow-x:auto;user-select:all}
  details.card>summary{cursor:pointer;font-weight:600;color:var(--muted)}
  details.card[open]>summary{margin-bottom:14px}
  .tool{display:flex;align-items:center;gap:16px;padding:12px 0;border-top:1px solid var(--border-soft)}
  .tool p{margin:0;flex:1;color:var(--muted)}
  .tool button{flex:0 0 auto;min-width:190px}
  [hidden]{display:none!important}
  :focus-visible{outline:2px solid var(--blue);outline-offset:2px}
  button{
    font:600 13px 'Inter',sans-serif;display:inline-flex;align-items:center;gap:7px;
    border:1px solid var(--border);background:var(--surface-3);color:var(--text);
    padding:9px 15px;border-radius:var(--radius-sm);cursor:pointer;
    transition:background .14s,border-color .14s,transform .06s,box-shadow .14s;
  }
  button svg{width:15px;height:15px}
  button:hover:not(:disabled){background:#222b37;border-color:#3a4655}
  button:active:not(:disabled){transform:translateY(1px)}
  button:disabled{opacity:.4;cursor:not-allowed}
  button.primary{
    background:linear-gradient(180deg,var(--accent) 0%,var(--accent-2) 100%);
    border-color:rgba(63,185,80,.5);color:#04130a;box-shadow:0 4px 14px -6px var(--accent-glow);
  }
  button.primary:hover:not(:disabled){background:linear-gradient(180deg,#4ac75c,#33ad49);border-color:rgba(63,185,80,.7)}
  button.danger{background:rgba(248,81,73,.1);border-color:rgba(248,81,73,.35);color:#ffb3ae}
  button.danger:hover:not(:disabled){background:rgba(248,81,73,.18)}
  button.warn{background:rgba(227,179,65,.1);border-color:rgba(227,179,65,.35);color:#f1d089}
  button.warn:hover:not(:disabled){background:rgba(227,179,65,.18)}

  /* ---------- Overall progress ---------- */
  .overall{display:flex;align-items:center;gap:16px}
  .bigbar{flex:1;height:14px;background:var(--bg);border:1px solid var(--border);border-radius:999px;overflow:hidden;position:relative}
  .bigbar>i{display:block;height:100%;width:0;border-radius:999px;
    background:linear-gradient(90deg,var(--accent-2),var(--accent));transition:width .4s ease}
  .bigbar.run>i{background-image:linear-gradient(90deg,var(--accent-2),var(--accent));position:relative;overflow:hidden}
  .bigbar.run>i::after{content:"";position:absolute;inset:0;
    background:linear-gradient(90deg,transparent,rgba(255,255,255,.28),transparent);
    transform:translateX(-100%);animation:shimmer 1.4s infinite}
  @keyframes shimmer{100%{transform:translateX(100%)}}
  .ovtext{font-family:var(--mono);font-size:12.5px;min-width:240px;text-align:right;color:var(--muted)}
  .ovtext b{color:var(--text);font-weight:500}

  /* ---------- Phases table ---------- */
  table{width:100%;border-collapse:collapse}
  th{color:var(--muted-2);font-weight:600;font-size:10.5px;text-transform:uppercase;letter-spacing:.5px;
     text-align:left;padding:0 10px 9px}
  td{padding:9px 10px;border-top:1px solid var(--border-soft);font-size:13px;vertical-align:middle}
  tr:hover td{background:rgba(255,255,255,.015)}
  .phase-name{display:flex;align-items:center;gap:9px;font-weight:500}
  .phase-ic{width:26px;height:26px;border-radius:7px;display:grid;place-items:center;flex:0 0 auto;
    background:var(--surface-3);border:1px solid var(--border)}
  .phase-ic svg{width:14px;height:14px;stroke:var(--muted)}
  tr.is-running .phase-ic{background:var(--accent-glow);border-color:rgba(63,185,80,.4)}
  tr.is-running .phase-ic svg{stroke:var(--accent)}
  tr.is-done .phase-ic svg{stroke:var(--green)}
  .badge{display:inline-flex;align-items:center;gap:5px;font-size:11px;font-weight:600;padding:3px 9px;border-radius:999px}
  .badge::before{content:"";width:6px;height:6px;border-radius:50%}
  .b-done{background:rgba(86,211,100,.13);color:var(--green)} .b-done::before{background:var(--green)}
  .b-running{background:rgba(227,179,65,.13);color:var(--amber)} .b-running::before{background:var(--amber);animation:pulse 1.2s infinite}
  .b-pending{background:var(--surface-3);color:var(--muted-2)} .b-pending::before{background:var(--muted-2)}
  .pbar{display:flex;align-items:center;gap:9px}
  .bar{height:6px;flex:1;min-width:90px;background:var(--bg);border-radius:999px;overflow:hidden}
  .bar>i{display:block;height:100%;width:0;border-radius:999px;background:var(--accent);transition:width .4s}
  .bar.done>i{background:var(--green)}
  .pct{font-family:var(--mono);font-size:11px;color:var(--muted-2);min-width:34px;text-align:right}

  /* ---------- Integrity ---------- */
  .int-row td{font-size:12.5px}
  .int-badge{display:inline-flex;align-items:center;font-size:10.5px;font-weight:700;letter-spacing:.4px;
    padding:3px 8px;border-radius:6px;text-transform:uppercase}
  .int-ok{background:rgba(86,211,100,.12);color:var(--green)}
  .int-warn{background:rgba(227,179,65,.12);color:var(--amber)}
  .int-error{background:rgba(248,81,73,.13);color:#ff9b95}
  .int-info{background:rgba(108,182,255,.12);color:var(--blue)}

  /* ---------- Blobs ---------- */
  .blob{display:flex;justify-content:space-between;align-items:center;padding:11px 0;border-top:1px solid var(--border-soft)}
  .blob:first-child{border-top:0}
  .blob .bname{display:flex;align-items:center;gap:9px;font-family:var(--mono);font-size:12.5px}
  .blob .bname svg{width:15px;height:15px;stroke:var(--muted)}
  a.dl{display:inline-flex;align-items:center;gap:6px;color:var(--text);text-decoration:none;font-weight:600;font-size:12.5px;
    background:var(--surface-3);border:1px solid #3a4655;padding:7px 13px;border-radius:8px}
  a.dl svg{width:14px;height:14px}
  a.dl:hover{background:#222b37;border-color:var(--accent)}

  /* ---------- Log ---------- */
  .log{background:#05080c;border:1px solid var(--border);border-radius:10px;padding:12px 14px;height:200px;
    overflow:auto;font:12px/1.6 var(--mono);color:var(--muted);white-space:pre-wrap;scroll-behavior:smooth}
  .log .lt{color:var(--muted-2)} .log .ll{font-weight:600}
  .log .lv-info .ll{color:var(--blue)} .log .lv-error .ll{color:var(--red)}
  .log .lv-warn .ll{color:var(--amber)} .log .lv-success .ll{color:var(--green)}
  .log .lc{color:var(--muted-2)}
  .muted{color:var(--muted-2)}

  @media(prefers-reduced-motion:reduce){*,*::after,*::before{animation:none!important;transition:none!important}}
  @media(max-width:680px){
    .steps{flex-direction:column}
    .main .overall,.tool{flex-direction:column;align-items:stretch}
    .main .ovtext{text-align:left}
    body{padding:16px 12px 40px}
    .ovtext{min-width:0}
    .topbar{flex-wrap:wrap}
    #phases td:nth-child(n+4),th:nth-child(n+4){display:none}
    .bar{min-width:50px}
  }
</style>
</head>
<body>
<!-- inline SVG sprite (lucide-style) -->
<svg width="0" height="0" style="position:absolute" aria-hidden="true"><defs>
  <g id="ic-leaf" fill="none" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 20A7 7 0 0 1 9.8 6.1C15.5 5 17 4.48 19 2c1 2 2 4.18 2 8 0 5.5-4.78 10-10 10Z"/><path d="M2 21c0-3 1.85-5.36 5.08-6"/></g>
</defs></svg>

<div class="wrap">
  <div class="topbar">
    <div class="logo"><svg viewBox="0 0 24 24"><use href="#ic-leaf"/></svg></div>
    <div class="brand">
      <h1><span class="name">Tallyst</span> XenForo <span class="flow">&rarr;</span> Flarum <span class="flow">&middot;</span> Export</h1>
      <p class="sub"><span class="statuspill"><span id="status-dot"></span><span id="status-text">Ready</span></span></p>
    </div>
    <div class="spacer"></div>
    <span class="chip ro"><i data-lucide="shield-check"></i>READ-ONLY</span>
    <span class="chip ver">v<?= $e(XFFM_VERSION) ?></span>
  </div>

  <div class="card main" id="main">
    <ol class="steps">
      <li id="s1"><span class="n">1</span><span><b>Export</b><small>Read the forum</small></span></li>
      <li id="s2"><span class="n">2</span><span><b>Package</b><small>Pack everything into files</small></span></li>
      <li id="s3"><span class="n">3</span><span><b>Download</b><small>Take the files to Flarum</small></span></li>
    </ol>
    <div aria-live="polite">
      <h2 class="now-h" id="now-h">Loading…</h2>
      <p class="now-p" id="now-p"></p>
    </div>
    <div class="overall" id="progress" hidden>
      <div class="bigbar" id="bar-wrap"><i id="bar"></i></div>
      <div class="ovtext" id="bar-text"></div>
    </div>
    <div class="actions">
      <button class="primary" id="btn-main" hidden></button>
      <button class="warn" id="btn-pause" hidden>Pause</button>
    </div>
    <div class="next" id="next" hidden>
      <h3>What to do next, on the Flarum server</h3>
      <ol>
        <li>Copy the <code>_importer</code> folder into the Flarum folder and run there:
          <pre>php _importer/run.php status</pre>
          This creates the <code>flarum_import</code> folder and shows where it is.</li>
        <li>Upload <b>all</b> the downloaded files to <code>flarum_import/incoming/</code></li>
        <li>Start the import:
          <pre>php _importer/run.php all</pre></li>
      </ol>
      <p>Turn on the Flarum extensions you need <b>before</b> the import: see
        <a href="https://github.com/zaja/Tallyst-Migrator#1-prepare-flarum" target="_blank" rel="noopener noreferrer">the guide</a>, step 1.</p>
    </div>
    <div class="files" id="files" hidden></div>
  </div>

  <div class="card">
    <div class="card-h"><i data-lucide="list-checks"></i><h2>Export phases</h2><span class="hint" id="phase-hint"></span></div>
    <table>
      <thead><tr><th>Phase</th><th>Status</th><th style="width:190px">Progress</th><th class="num">Processed / Total</th><th class="num">Exported</th></tr></thead>
      <tbody id="phases"><tr><td colspan="5" class="muted">Loading…</td></tr></tbody>
    </table>
  </div>

  <div class="card" id="integrity-card" style="display:none">
    <div class="card-h"><i data-lucide="clipboard-check"></i><h2>Integrity report</h2><span class="hint" id="int-hint"></span></div>
    <table><tbody id="integrity"></tbody></table>
  </div>

  <details class="card" id="older" hidden>
    <summary>Older packages</summary>
    <div id="older-files"></div>
  </details>

  <details class="card">
    <summary>More tools</summary>
    <div class="tool"><p>Look for problems in the forum data, such as attachments with a missing file. Changes nothing.</p>
      <button id="btn-validate">Check the data</button></div>
    <div class="tool"><p>Export everything again, for example after new posts. Finished packages are kept.</p>
      <button id="btn-again">Export again</button></div>
    <div class="tool"><p>Delete everything the exporter created, <b>including finished packages</b>. The forum is not touched.</p>
      <button class="danger" id="btn-reset">Delete everything</button></div>
  </details>

  <div class="card">
    <div class="card-h"><i data-lucide="terminal"></i><h2>Live log</h2></div>
    <div class="log" id="log"></div>
  </div>
</div>

<script src="https://unpkg.com/lucide@latest/dist/umd/lucide.min.js"></script>
<script>
// label + lucide icon per phase
const PHASE_META = {
  groups:{l:'Groups',i:'shield'}, users:{l:'Users',i:'users'},
  avatars:{l:'Avatars',i:'image'}, nodes:{l:'Forums (nodes)',i:'folder-tree'},
  node_access:{l:'Forum access',i:'lock'}, pages:{l:'Pages',i:'file-text'},
  threads:{l:'Threads',i:'messages-square'},
  posts:{l:'Posts',i:'message-square'}, attachments:{l:'Attachments (meta)',i:'paperclip'},
  conversations:{l:'PM conversations',i:'mail'}, conversation_messages:{l:'PM messages',i:'mail-open'},
  conversation_recipients:{l:'PM recipients',i:'users-round'},
  reaction_types:{l:'Reaction types',i:'sparkles'}, reactions:{l:'Reactions',i:'heart'},
  stage_avatars:{l:'Avatar files (bundle)',i:'link'}, stage_attachments:{l:'Attachment files (bundle)',i:'hard-drive-download'}
};
// What the page is doing. work: '' | 'export' | 'package' | 'other'
let work='', pausing=false, error='';
// What exists on the server
let tasks=[], sets=[], build={done:0,total:0};
let rate={t:0,p:0};

const icons = ()=>{ try{ window.lucide && lucide.createIcons(); }catch(e){} };
function api(endpoint, params={}) {
  const q = new URLSearchParams(params);
  return fetch(endpoint+'?'+q.toString()).then(async r=>{
    const text = await r.text();
    try{ return JSON.parse(text); }catch(e){}
    // Not our answer: an expired login, or a check/timeout page from Cloudflare or a similar service
    if(r.status===403 || r.status===429 || r.status===503) throw new Error('Access check needed: reload this page, then continue');
    if(r.status===504 || r.status===524) throw new Error('The server took too long: wait a minute, reload this page, then continue');
    throw new Error('Unexpected answer from the server (HTTP '+r.status+')');
  });
}
const fmt = n => Number(n||0).toLocaleString('en-US');
function human(b){const u=['B','KB','MB','GB'];let i=0,f=b;while(f>=1024&&i<3){f/=1024;i++;}return f.toFixed(1)+' '+u[i];}
function esc(s){return String(s).replace(/[&<>"]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));}
const $ = id => document.getElementById(id);
function setStatus(txt, cls){ $('status-text').textContent=txt; $('status-dot').className=cls||''; }

function renderTasks(list){
  tasks=list;
  const tb=$('phases'); tb.innerHTML='';
  let doneCount=0;
  tasks.forEach(t=>{
    const meta = PHASE_META[t.task] || {l:t.task,i:'circle'};
    const frac = t.status==='done' ? 1 : (t.total>0 ? Math.min(1, t.processed/t.total) : 0);
    const pct = Math.round(frac*100);
    if(t.status==='done') doneCount++;
    const rowCls = t.status==='done'?'is-done':(t.status==='running'?'is-running':'');
    const badge = t.status==='done'?'<span class="badge b-done">done</span>'
      : t.status==='running'?'<span class="badge b-running">in progress</span>'
      : '<span class="badge b-pending">pending</span>';
    tb.insertAdjacentHTML('beforeend',
      `<tr class="${rowCls}">
         <td><span class="phase-name"><span class="phase-ic"><i data-lucide="${meta.i}"></i></span>${esc(meta.l)}</span></td>
         <td>${badge}</td>
         <td><div class="pbar"><div class="bar ${t.status==='done'?'done':''}"><i style="width:${pct}%"></i></div><span class="pct">${pct}%</span></div></td>
         <td class="num">${fmt(t.processed)} / ${fmt(t.total)}</td>
         <td class="num">${fmt(t.exported)}</td>
       </tr>`);
  });
  $('phase-hint').textContent = doneCount+' / '+tasks.length+' phases done';
  render();
}

function renderLogs(logs){
  const el=document.getElementById('log');
  el.innerHTML = logs.slice().reverse().map(l=>{
    const d=new Date(l.ts*1000).toLocaleTimeString('en-US');
    const lv = 'lv-'+esc(l.level);
    return `<span class="${lv}"><span class="lt">[${d}]</span> <span class="ll">${esc(l.level.toUpperCase())}</span> <span class="lc">${esc(l.channel)}:</span> ${esc(l.message)}</span>`;
  }).join('\n');
  el.scrollTop=el.scrollHeight;
}
async function refreshLogs(){ try{const r=await api('run.php',{action:'logs'}); if(r.ok) renderLogs(r.logs);}catch(e){} }
async function refresh(){
  const [st, dl, bu] = await Promise.all([api('run.php',{action:'status'}), api('download.php'), api('build.php',{action:'status'})]);
  must(st); must(dl); must(bu);
  sets = (dl.sets||[]).filter(s=>s.has_manifest);
  build = bu;
  renderTasks(st.tasks);
}

const exported = ()=> tasks.length>0 && tasks.every(t=>t.status==='done');
const started  = ()=> tasks.some(t=>t.status!=='pending');
// The package made from the current export; older ones do not count
function readySet(){
  if(!exported() || build.total>0) return null;
  const finished = Math.max(...tasks.map(t=>t.updated_at||0));
  return sets[0] && sets[0].mtime>=finished ? sets[0] : null;
}

function fileRows(s){
  const row=(name,info)=>`<div class="blob">
      <span class="bname"><i data-lucide="package"></i>${esc(name)} <span class="muted">${info}</span></span>
      <a class="dl" href="download.php?set=${encodeURIComponent(s.name)}&file=${encodeURIComponent(name)}"><i data-lucide="download"></i>Download</a>
    </div>`;
  return row('export_manifest.json','· list of files')+s.volumes.map(v=>row(v.name,'· '+human(v.bytes))).join('');
}

// Draws the main panel. The single place that decides what the user sees next.
function render(){
  const set = readySet();
  let step, title, text, main='', pct=null, info='', state='';

  if(work==='package' || (!work && exported() && !set)){
    step=2;
    pct = build.total ? Math.round(build.done/build.total*100) : 0;
    info = build.total ? `<b>${pct}%</b> · ${build.done} of ${build.total} files` : 'Preparing…';
    if(work){
      title='Step 2 of 3: creating the package';
      text='Everything is being packed into files you can download. Keep this page open. Large files take a while.';
    } else {
      title='Not finished yet: the package is missing';
      text='The forum has been read, but there is nothing to download until the package is created.';
      main = build.done ? 'Continue creating the package' : 'Create the package';
      if(!build.total) pct=null;
    }
  } else if(set){
    step=3; state='ready';
    title='✓ Done. Your package is ready to download';
    text=`${set.volume_count+1} files, ${human(set.bytes)}. The import needs every one of them.`;
    main='Download all files';
  } else {
    step=1;
    const sum=tasks.reduce((a,t)=>a+(t.status==='done'?1:(t.total>0?Math.min(1,t.processed/t.total):0)),0);
    pct = tasks.length ? Math.floor(sum/tasks.length*100) : 0;
    info=`<b>${pct}%</b> · ${tasks.filter(t=>t.status==='done').length} of ${tasks.length} phases${eta(pct)}`;
    if(work==='export'){
      title='Step 1 of 3: reading the forum';
      text='Keep this page open. The package is created automatically afterwards.';
    } else if(started()){
      title='Paused'; text='Nothing is lost. Continue where you left off.'; main='Resume';
    } else {
      title='Export your forum'; pct=null; main='Start export';
      text='One click reads the forum and creates a package for Flarum. Nothing on the forum is changed.';
    }
  }
  if(error){ state='error'; title='Stopped'; text=error; }
  if(pausing){ text='Pausing after the current part…'; }

  [1,2,3].forEach(n=>{
    const done = n<step, li=$('s'+n);
    li.className = done?'ok':(n===step?'now':'');
    li.querySelector('.n').textContent = done?'✓':n;
    n===step ? li.setAttribute('aria-current','step') : li.removeAttribute('aria-current');
  });
  $('main').className='card main '+state;
  if($('now-h').textContent!==title) $('now-h').textContent=title;
  if($('now-p').textContent!==text) $('now-p').textContent=text;
  $('progress').hidden = pct===null;
  if(pct!==null){ $('bar').style.width=pct+'%'; $('bar-text').innerHTML=info; $('bar-wrap').classList.toggle('run',!!work); }
  $('btn-main').hidden = !main || !!work; $('btn-main').textContent=main;
  $('btn-pause').hidden = !['export','package'].includes(work); $('btn-pause').disabled=pausing;
  ['btn-validate','btn-again','btn-reset'].forEach(id=>$(id).disabled=!!work);
  $('files').hidden = $('next').hidden = !set || !!work;
  const files = set ? fileRows(set) : '';
  if($('files').dataset.set !== (set?set.name:'')){ $('files').innerHTML=files; $('files').dataset.set=set?set.name:''; }
  const old = sets.filter(s=>s!==set);
  $('older').hidden = !old.length;
  $('older-files').innerHTML = old.map(s=>`<p><b>${esc(s.name)}</b> <span class="muted">· ${human(s.bytes)}</span></p>${fileRows(s)}`).join('');

  if(!work) setStatus(error?'Stopped':(set?'Ready to download':(started()?'Not finished':'Ready to start')), error?'err':(set?'done':''));
  else setStatus(work==='other'?'Working…':title,'run');
  document.title = (work && pct!==null ? pct+'% · ' : (set?'✓ Ready · ':''))+'Tallyst Exporter';
  icons();
}

function eta(pct){
  const now=Date.now()/1000;
  if(work!=='export'){ rate={t:0,p:0}; return ''; }
  if(!rate.t){ rate={t:now,p:pct}; return ''; }
  if(pct<=rate.p) return '';
  const min=Math.ceil((100-pct)*(now-rate.t)/(pct-rate.p)/60);
  return ' · about '+min+' min left';
}

// Runs one piece of work with the buttons locked and errors shown.
async function run(kind, fn){
  if(work) return;
  work=kind; pausing=false; error=''; render();
  try{ await fn(); }
  catch(e){ error=e.message; }
  work=''; pausing=false;
  try{ await refresh(); }catch(e){ error=error||e.message; render(); }
  refreshLogs();
}
function must(r){ if(!r.ok) throw new Error(r.error||'Unknown error'); return r; }

async function doExport(){
  while(!pausing){
    const r=must(await api('run.php',{action:'slice'}));
    renderTasks(r.tasks); refreshLogs();
    if(r.all_done) return doPackage();
  }
}
async function doPackage(){
  work='package'; render();
  if(pausing) return;
  build=must(await api('build.php',{action:'plan'})); render();
  while(!pausing){
    const r=must(await api('build.php',{action:'slice'}));
    if(r.all_done) return;
    build={done:r.done,total:r.total}; render(); refreshLogs();
  }
}
async function startOver(){
  must(await api('run.php',{action:'start'}));
  build={done:0,total:0};
  await refresh();
  await doExport();
}
// The browser may ask once whether this page can download several files
async function downloadAll(){
  for(const a of $('files').querySelectorAll('a.dl')){ a.click(); await new Promise(r=>setTimeout(r,1500)); }
}

$('btn-main').onclick = ()=>{
  if(readySet()) return downloadAll();
  if(exported()) return run('package', doPackage);
  if(started())  return run('export', doExport);
  run('export', startOver);
};
$('btn-pause').onclick = ()=>{ pausing=true; render(); };
$('btn-again').onclick = ()=>{
  if(confirm('Export everything again?\n\nFinished packages are kept. An unfinished export is discarded.')) run('export', startOver);
};
$('btn-reset').onclick = ()=>{
  if(confirm('Delete everything the exporter created, INCLUDING finished packages?\n\nThe forum is not touched. This cannot be undone.'))
    run('other', async()=>{ must(await api('run.php',{action:'reset'})); });
};
$('btn-validate').onclick = ()=> run('other', async()=>{
  const r=await api('validate.php');
  if(!r.checks) throw new Error(r.error||'The check failed');
  $('integrity-card').style.display='block';
  $('integrity').innerHTML = r.checks.map(c=>`<tr class="int-row"><td style="width:78px"><span class="int-badge int-${esc(c.status)}">${esc(c.status)}</span></td>
     <td>${esc(c.label)}</td><td class="num" style="width:90px">${fmt(c.count)}</td><td class="muted">${esc(c.detail)}</td></tr>`).join('');
  const n=st=>r.checks.filter(c=>c.status===st).length;
  $('int-hint').textContent = n('error')||n('warn') ? n('error')+' errors, '+n('warn')+' warnings' : 'No problems found';
  $('integrity-card').scrollIntoView({block:'nearest'});
});
// Leaving would stop the work (it can be resumed)
window.addEventListener('beforeunload', e=>{ if(work==='export'||work==='package') e.preventDefault(); });

// Init
refresh().catch(e=>{ error=e.message; render(); });
refreshLogs();
setInterval(()=>{ if(work) refreshLogs(); }, 4000);
</script>
</body>
</html>
