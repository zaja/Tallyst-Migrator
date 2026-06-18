<?php
/**
 * console.php — visual export console (Phase 1).
 *
 * Wires up the endpoints: run.php (status/start/slice/logs), validate.php,
 * build.php, download.php. The heartbeat loop lives in JS; pausing = breaking
 * the loop (state survives in SQLite, "Resume" continues from the cursor).
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use XFFM\Security;

(new Security())->enforce();

$token = (new Security())->token();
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

  /* ---------- Toolbar ---------- */
  .toolbar{display:flex;flex-wrap:wrap;align-items:center;gap:8px}
  .tgroup{display:flex;gap:8px}
  .tdiv{width:1px;align-self:stretch;background:var(--border);margin:2px 6px}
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
  .ovtext b{color:var(--text);font-weight:600}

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
  a.dl{display:inline-flex;align-items:center;gap:6px;color:#04130a;text-decoration:none;font-weight:600;font-size:12.5px;
    background:linear-gradient(180deg,var(--accent),var(--accent-2));padding:7px 13px;border-radius:8px}
  a.dl svg{width:14px;height:14px;stroke:#04130a}
  a.dl:hover{background:linear-gradient(180deg,#4ac75c,#33ad49)}

  /* ---------- Log ---------- */
  .log{background:#05080c;border:1px solid var(--border);border-radius:10px;padding:12px 14px;height:200px;
    overflow:auto;font:12px/1.6 var(--mono);color:var(--muted);white-space:pre-wrap;scroll-behavior:smooth}
  .log .lt{color:var(--muted-2)} .log .ll{font-weight:600}
  .log .lv-info .ll{color:var(--blue)} .log .lv-error .ll{color:var(--red)}
  .log .lv-warn .ll{color:var(--amber)} .log .lv-success .ll{color:var(--green)}
  .log .lc{color:var(--muted-2)}
  .muted{color:var(--muted-2)}

  @media(max-width:680px){
    body{padding:16px 12px 40px}
    .ovtext{min-width:0}
    .topbar{flex-wrap:wrap}
    th:nth-child(4),td:nth-child(4){display:none}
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

  <div class="card">
    <div class="toolbar">
      <div class="tgroup">
        <button class="primary" id="btn-start"><i data-lucide="play"></i>Start export</button>
        <button id="btn-toggle"><i data-lucide="step-forward"></i>Resume</button>
      </div>
      <div class="tdiv"></div>
      <div class="tgroup">
        <button id="btn-validate"><i data-lucide="shield-check"></i>Check integrity</button>
        <button id="btn-build"><i data-lucide="package"></i>Build set (volumes)</button>
      </div>
      <div class="spacer"></div>
      <button class="danger" id="btn-reset"><i data-lucide="rotate-ccw"></i>Reset</button>
    </div>
  </div>

  <div class="card" id="sets-card">
    <div class="card-h"><i data-lucide="boxes"></i><h2>Export sets (download)</h2><span class="hint">scp/rsync the whole set folder to the Flarum server</span></div>
    <div id="build-progress" style="display:none;margin-bottom:14px">
      <div class="overall">
        <div class="bigbar run" id="build-wrap"><i id="build-bar"></i></div>
        <div class="ovtext" id="build-text">&mdash;</div>
      </div>
    </div>
    <div id="blobs"><span class="muted">No export sets yet. Click "Build set".</span></div>
  </div>

  <div class="card">
    <div class="card-h"><i data-lucide="activity"></i><h2>Overall progress</h2></div>
    <div class="overall">
      <div class="bigbar" id="ov-wrap"><i id="ov-bar"></i></div>
      <div class="ovtext" id="ov-text">&mdash;</div>
    </div>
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

  <div class="card">
    <div class="card-h"><i data-lucide="terminal"></i><h2>Live log</h2></div>
    <div class="log" id="log"></div>
  </div>
</div>

<script src="https://unpkg.com/lucide@latest/dist/umd/lucide.min.js"></script>
<script>
const TOKEN = <?= json_encode($token) ?>;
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
let running=false, paused=false, busy=false, allDone=false;
let rate={t:0,p:0};

const icons = ()=>{ try{ window.lucide && lucide.createIcons(); }catch(e){} };
function api(endpoint, params={}) {
  const q = new URLSearchParams({token:TOKEN, ...params});
  return fetch(endpoint+'?'+q.toString()).then(r=>r.json());
}
const fmt = n => Number(n||0).toLocaleString('en-US');
function human(b){const u=['B','KB','MB','GB'];let i=0,f=b;while(f>=1024&&i<3){f/=1024;i++;}return f.toFixed(1)+' '+u[i];}
function esc(s){return String(s).replace(/[&<>"]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));}
function setStatus(txt, mode){ // mode: true/false (legacy) or 'run'|'done'|'err'|''
  document.getElementById('status-text').textContent=txt;
  let cls = mode===true?'run':(mode===false?'':mode||'');
  document.getElementById('status-dot').className = cls;
}

function renderTasks(tasks){
  const tb=document.getElementById('phases'); tb.innerHTML='';
  let totDone=0, doneCount=0, fracSum=0;
  tasks.forEach(t=>{
    const meta = PHASE_META[t.task] || {l:t.task,i:'circle'};
    const frac = t.status==='done' ? 1 : (t.total>0 ? Math.min(1, t.processed/t.total) : 0);
    const pct = Math.round(frac*100);
    totDone += t.processed; fracSum += frac;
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
  document.getElementById('phase-hint').textContent = doneCount+' / '+tasks.length+' phases done';
  allDone = tasks.length>0 && doneCount===tasks.length;
  // Overall: average of per-phase fractions (stable; phase totals are unknown until the phase starts).
  const pct = tasks.length ? Math.min(100, Math.round(fracSum/tasks.length*100)) : 0;
  document.getElementById('ov-bar').style.width = pct+'%';
  let eta='';
  const now=Date.now()/1000;
  if(running && rate.t>0 && pct>rate.p){
    const dp=(pct-rate.p)/(now-rate.t);            // %/s
    if(dp>0){ eta=' · ETA '+Math.max(0,Math.round((100-pct)/dp))+'s'; }
  }
  if(!running || pct>rate.p) rate={t:now,p:pct};
  document.getElementById('ov-text').innerHTML = `<b>${pct}%</b> · ${doneCount}/${tasks.length} phases · ${fmt(totDone)} rows${eta}`;
  // Refresh the idle button state (e.g. "Resume" grayed when all phases are done).
  // During the export, setRunningUI owns the toggle, so we leave it alone to avoid flicker.
  if(!running) applyUi(); else icons();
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
async function refreshStatus(){ const r=await api('run.php',{action:'status'}); if(r.ok) renderTasks(r.tasks); }
async function refreshBlobs(){
  const r=await api('download.php'); const el=document.getElementById('blobs');
  if(!r.ok||!r.sets||!r.sets.length){ el.innerHTML='<span class="muted">No export sets yet. Click "Build set".</span>'; return; }
  el.innerHTML = r.sets.map(s=>{
    const link=(f)=>`download.php?token=${encodeURIComponent(TOKEN)}&set=${encodeURIComponent(s.name)}&file=${encodeURIComponent(f)}`;
    const man=`<div class="blob">
        <span class="bname"><i data-lucide="file-json"></i>export_manifest.json <span class="muted">· TOC + sha256</span></span>
        <a class="dl" href="${link('export_manifest.json')}"><i data-lucide="download"></i>Download</a>
      </div>`;
    const vols=s.volumes.map(v=>`<div class="blob">
        <span class="bname"><i data-lucide="package"></i>${esc(v.name)} <span class="muted">· ${human(v.bytes)}${v.kind?(' · '+esc(v.kind)):''}</span></span>
        <a class="dl" href="${link(v.name)}"><i data-lucide="download"></i>Download</a>
      </div>`).join('');
    return `<div style="margin-bottom:14px">
       <div style="font-family:var(--mono);font-size:12.5px;color:var(--text);margin-bottom:6px">
         <i data-lucide="boxes"></i> ${esc(s.name)} <span class="muted">· ${human(s.bytes)} · ${s.volume_count} vol.</span></div>
       ${man}${vols}
     </div>`;
  }).join('');
  icons();
}

// Single source of truth for the buttons. States:
//   running  — export in progress (toggle = Pause, everything else locked)
//   busy     — blocking action (build / integrity / reset): EVERYTHING locked
//   allDone  — all phases done: nothing to "Resume" (toggle grayed)
function applyUi(){
  const t=document.getElementById('btn-toggle');
  const others=['btn-start','btn-validate','btn-build','btn-reset'];
  document.getElementById('ov-wrap').classList.toggle('run', running);
  if(running){
    t.innerHTML='<i data-lucide="pause"></i>Pause';
    t.className='warn'; t.disabled=false;                       // pause is always available
    others.forEach(id=>document.getElementById(id).disabled=true);
  } else {
    t.innerHTML='<i data-lucide="step-forward"></i>Resume';
    t.className=''; t.disabled = busy || allDone;               // grayed while busy or all done
    others.forEach(id=>document.getElementById(id).disabled=busy);
  }
  icons();
}
function setRunningUI(on){
  running=on;
  applyUi();
  setStatus(on?'Export in progress…':'Paused / ready', on?'run':'');
}
function setBusy(on){ busy=on; applyUi(); }

async function loop(){
  setRunningUI(true); paused=false; rate={t:0,p:0};
  while(running && !paused){
    let r;
    try{ r=await api('run.php',{action:'slice'}); }
    catch(e){ setStatus('Slice error — paused', 'err'); break; }
    if(r.ok){ renderTasks(r.tasks); refreshLogs();
      if(r.all_done){ setRunningUI(false); setStatus('Export complete ✓', 'done'); refreshLogs(); return; } }
  }
  setRunningUI(false);
  refreshLogs();
}

document.getElementById('btn-start').onclick = async ()=>{
  if(busy || running) return;
  if(!confirm('Start a FRESH export? The existing output (current) and build/ will be reset.')) return;
  setBusy(true); setStatus('Resetting…', 'run');
  try{ await api('run.php',{action:'start'}); await refreshStatus(); }
  finally{ busy=false; }   // don't raise idle UI — loop() takes over immediately (running)
  loop();
};
document.getElementById('btn-toggle').onclick = ()=>{
  if(busy || allDone) return;            // grayed: blocking action or nothing to resume
  if(running){ paused=true; setStatus('Pausing after the current slice…', 'run'); }
  else { loop(); }
};
document.getElementById('btn-reset').onclick = async ()=>{
  if(busy || running) return;
  if(!confirm('Full RESET — irreversibly deletes:\n• export state + current output (*.jsonl + files/)\n• build/ (unfinished set)\n• ALL built sets (blobs) available for download\n\nContinue?')) return;
  setBusy(true); setStatus('Resetting…', 'run');
  let purged=0;
  try{
    const r=await api('run.php',{action:'reset'});
    purged=(r&&r.purged_sets)||0;
    await refreshStatus(); await refreshBlobs(); refreshLogs();
  }
  finally{ setBusy(false); }
  setStatus(purged?('Reset done · deleted '+purged+' '+(purged===1?'set':'sets')):'Reset done', '');
};
document.getElementById('btn-validate').onclick = async ()=>{
  if(busy || running) return;
  setBusy(true); setStatus('Checking integrity… (~10s)', 'run');
  try{
    const r=await api('validate.php');
    const card=document.getElementById('integrity-card'), tb=document.getElementById('integrity');
    card.style.display='block';
    tb.innerHTML = r.checks.map(c=>`<tr class="int-row"><td style="width:78px"><span class="int-badge int-${esc(c.status)}">${esc(c.status)}</span></td>
       <td>${esc(c.label)}</td><td class="num" style="width:90px">${fmt(c.count)}</td><td class="muted">${esc(c.detail)}</td></tr>`).join('');
    const warns = r.checks.filter(c=>c.status==='warn').length, errs = r.checks.filter(c=>c.status==='error').length;
    document.getElementById('int-hint').textContent = errs?`${errs} errors, ${warns} warnings`:(warns?`${warns} warnings`:'clean');
    setStatus(r.ok?(r.has_warnings?'Integrity: warnings':'Integrity: clean'):'Integrity: ERRORS', r.ok?(r.has_warnings?'':'done'):'err');
  }catch(e){ setStatus('Integrity: CHECK FAILED', 'err'); }
  finally{ setBusy(false); }
};
document.getElementById('btn-build').onclick = async ()=>{
  if(busy || running) return;
  setBusy(true);   // locks ALL buttons (incl. "Resume" -> grayed) while building
  const bp=document.getElementById('build-progress'),
        bbar=document.getElementById('build-bar'),
        btext=document.getElementById('build-text');
  bp.style.display='block'; bbar.style.width='0%';
  btext.innerHTML='Preparing volume plan…';
  setStatus('Building export set…', 'run');
  try{
    const p=await api('build.php',{action:'plan'});
    let total = (p.ok && p.total) ? p.total : 0;
    if(total) btext.innerHTML='<b>0%</b> · 0/'+total+' volumes';
    while(true){
      const r=await api('build.php',{action:'slice'});
      if(!r.ok){ setStatus('Build error', 'err'); btext.textContent='Build error'; break; }
      refreshLogs();
      total = r.total || total;
      if(r.all_done){
        const s=r.set;
        bbar.style.width='100%';
        btext.innerHTML='<b>Done ✓</b> · '+s.volume_count+' volumes · '+s.total_bytes_human;
        setStatus('Export set complete ✓ '+s.total_bytes_human+' · '+s.volume_count+' vol.', 'done');
        await refreshBlobs();
        setTimeout(()=>{ bp.style.display='none'; }, 6000);
        break;
      }
      const pct = total ? Math.round(r.done/total*100) : 0;
      bbar.style.width = pct+'%';
      btext.innerHTML='<b>'+pct+'%</b> · volume '+r.done+'/'+total+' ('+esc(r.current.name)+')';
      setStatus('Building volume '+r.done+'/'+total+'…', 'run');
    }
  }catch(e){ setStatus('Error building set', 'err'); document.getElementById('build-text').textContent='Build error'; }
  finally{ setBusy(false); }   // unlock buttons (respects running/allDone)
  icons();
};

// Init
icons();
refreshStatus(); refreshLogs(); refreshBlobs();
setInterval(()=>{ if(running) refreshLogs(); }, 4000);
</script>
</body>
</html>
