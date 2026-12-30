<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Ampache Watcher</title>
<style>
:root {
  --bg: #f4f5f7; --card: #ffffff; --fg: #1b1f27; --muted: #657084; --line: #e1e4ea;
  --accent: #3461d6; --accent-soft: #e5ecfc; --ok: #1d8a52; --ok-soft: #e1f4ea;
  --warn: #a8650a; --warn-soft: #fbefdc; --bad: #c23b3b; --bad-soft: #fbe5e5; --track: #e8ebf0;
  --mono: ui-monospace, "SF Mono", Menlo, "DejaVu Sans Mono", monospace;
  --sans: system-ui, -apple-system, "Segoe UI", "Noto Sans", sans-serif;
}
@media (prefers-color-scheme: dark) {
  :root {
    --bg: #111419; --card: #1a1e26; --fg: #e4e7ed; --muted: #959eb0; --line: #2a303b;
    --accent: #7c9dff; --accent-soft: #1f2942; --ok: #4cc785; --ok-soft: #15291f;
    --warn: #f0b259; --warn-soft: #2d2415; --bad: #f07a7a; --bad-soft: #301a1c; --track: #262c36;
  }
}
* { box-sizing: border-box; }
body { margin: 0; background: var(--bg); color: var(--fg); font: 15px/1.5 var(--sans); padding: 24px 16px 48px; }
main { max-width: 1100px; margin: 0 auto; display: grid; gap: 16px; grid-template-columns: repeat(12, 1fr); }
header { grid-column: 1 / -1; display: flex; align-items: center; gap: 14px; flex-wrap: wrap; }
h1 { font-size: 22px; margin: 0; font-weight: 650; letter-spacing: -.01em; }
h2 { font-size: 13px; margin: 0 0 12px; font-weight: 600; text-transform: uppercase; letter-spacing: .06em; color: var(--muted); }
.card { background: var(--card); border: 1px solid var(--line); border-radius: 12px; padding: 18px; min-width: 0; }
.span-12 { grid-column: span 12; } .span-8 { grid-column: span 8; } .span-6 { grid-column: span 6; } .span-4 { grid-column: span 4; }
@media (max-width: 860px) { .span-8, .span-6, .span-4 { grid-column: span 12; } }
.pill { display: inline-flex; align-items: center; gap: 8px; padding: 4px 12px; border-radius: 999px; font-weight: 600; font-size: 13px; }
.pill::before { content: ""; width: 8px; height: 8px; border-radius: 50%; background: currentColor; }
.pill.idle { background: var(--ok-soft); color: var(--ok); }
.pill.settling { background: var(--warn-soft); color: var(--warn); }
.pill.scanning, .pill.starting { background: var(--accent-soft); color: var(--accent); }
.pill.scanning::before, .pill.settling::before { animation: pulse 1.2s ease-in-out infinite; }
.pill.stopped, .pill.unknown { background: var(--bad-soft); color: var(--bad); }
@keyframes pulse { 50% { opacity: .25; } }
.sub { color: var(--muted); font-size: 13px; }
.spacer { flex: 1; }
.big { font-size: 26px; font-weight: 650; letter-spacing: -.01em; margin: 0 0 4px; }
.steps { display: flex; gap: 6px; margin: 14px 0; flex-wrap: wrap; }
.step { flex: 1 1 90px; font-size: 12px; color: var(--muted); padding-top: 8px; border-top: 3px solid var(--track); }
.step.done { border-color: var(--ok); color: var(--fg); }
.step.now { border-color: var(--accent); color: var(--accent); font-weight: 600; }
.bar { height: 10px; background: var(--track); border-radius: 999px; overflow: hidden; margin: 10px 0 6px; }
.bar > div { height: 100%; background: var(--accent); border-radius: 999px; transition: width .4s ease; }
.bar.warn > div { background: var(--warn); }
.bar.indet > div { width: 30% !important; animation: slide 1.4s ease-in-out infinite; }
@keyframes slide { from { transform: translateX(-100%); } to { transform: translateX(340%); } }
.row { display: flex; justify-content: space-between; gap: 12px; flex-wrap: wrap; font-size: 13px; color: var(--muted); }
.current { margin-top: 14px; padding: 12px 14px; background: var(--bg); border-radius: 8px; border: 1px solid var(--line); }
.current .name { font-weight: 600; overflow-wrap: anywhere; }
.current .dir { font: 12px var(--mono); color: var(--muted); overflow-wrap: anywhere; }
.tiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap: 10px; }
.tile { background: var(--bg); border-radius: 8px; padding: 12px; }
.tile .v { font-size: 22px; font-weight: 650; font-variant-numeric: tabular-nums; }
.tile .k { font-size: 12px; color: var(--muted); }
.tile.warn .v { color: var(--warn); } .tile.bad .v { color: var(--bad); } .tile.good .v { color: var(--ok); }
table { width: 100%; border-collapse: collapse; font-size: 13px; font-variant-numeric: tabular-nums; }
th, td { text-align: left; padding: 7px 8px; border-bottom: 1px solid var(--line); vertical-align: top; }
th { color: var(--muted); font-weight: 600; font-size: 12px; }
td.num, th.num { text-align: right; }
tr:last-child td { border-bottom: 0; }
.scroll { overflow-x: auto; }
ul.files { list-style: none; margin: 0; padding: 0; font-size: 13px; max-height: 260px; overflow: auto; }
ul.files li { padding: 6px 0; border-bottom: 1px solid var(--line); overflow-wrap: anywhere; }
ul.files li:last-child { border-bottom: 0; }
.tag { display: inline-block; font: 11px var(--mono); padding: 1px 6px; border-radius: 4px; background: var(--accent-soft); color: var(--accent); margin-right: 6px; }
.tag.del { background: var(--bad-soft); color: var(--bad); }
.fmt { display: flex; height: 14px; border-radius: 4px; overflow: hidden; margin: 6px 0 10px; }
.fmt > div { height: 100%; }
.legend { display: flex; gap: 14px; flex-wrap: wrap; font-size: 13px; }
.legend span::before { content: ""; display: inline-block; width: 10px; height: 10px; border-radius: 2px; margin-right: 6px; background: var(--c); }
.spark { display: flex; align-items: flex-end; gap: 3px; height: 54px; margin-bottom: 12px; }
.spark div { flex: 1; background: var(--accent); border-radius: 2px 2px 0 0; min-height: 2px; opacity: .8; }
.spark div.err { background: var(--bad); }
pre.log { margin: 0; font: 12px/1.5 var(--mono); max-height: 320px; overflow: auto; white-space: pre-wrap; overflow-wrap: anywhere; color: var(--muted); }
details summary { cursor: pointer; color: var(--muted); font-size: 13px; margin-top: 8px; }
.empty { color: var(--muted); font-size: 13px; }
.banner { grid-column: 1 / -1; background: var(--bad-soft); color: var(--bad); border-radius: 8px; padding: 10px 14px; font-size: 14px; display: none; }
</style>
</head>
<body>
<main>
  <header>
    <h1>Ampache Watcher</h1>
    <span id="pill" class="pill unknown">Connecting…</span>
    <span class="spacer"></span>
    <span class="sub" id="uptime"></span>
  </header>
  <div class="banner" id="banner"></div>

  <section class="card span-8">
    <h2>Activity</h2>
    <div id="activity"><p class="empty">Loading…</p></div>
  </section>

  <section class="card span-4">
    <h2>Left to sync</h2>
    <div class="tiles" id="synctiles"></div>
    <p class="sub" id="syncnote" style="margin:10px 0 0"></p>
    <details id="synclists"><summary>Show files</summary><ul class="files" id="syncfiles"></ul></details>
  </section>

  <section class="card span-12">
    <h2>Library</h2>
    <div class="tiles" id="libtiles"></div>
    <div class="fmt" id="fmtbar"></div>
    <div class="legend" id="fmtlegend"></div>
  </section>

  <section class="card span-6">
    <h2>Scan history</h2>
    <div class="spark" id="spark" title="Scan duration, oldest to newest"></div>
    <div class="tiles" id="histtiles" style="margin-bottom:12px"></div>
    <div class="scroll"><table id="history"></table></div>
  </section>

  <section class="card span-6">
    <h2>Recently added</h2>
    <ul class="files" id="recent" style="max-height:420px"></ul>
  </section>

  <section class="card span-6">
    <h2>Errors</h2>
    <ul class="files" id="errors"></ul>
  </section>

  <section class="card span-6">
    <h2>Watcher log</h2>
    <pre class="log" id="log"></pre>
  </section>
</main>

<script>
const $ = id => document.getElementById(id);
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const base = p => String(p).split(/[\\/]/).pop();             // / or \ (Windows)
const dir = p => String(p).replace(/[\\/][^\\/]*$/, '');
const n = v => Number(v || 0).toLocaleString();
function dur(s) {
  s = Math.max(0, Math.round(s));
  if (s < 60) return s + 's';
  const d = Math.floor(s / 86400), h = Math.floor(s % 86400 / 3600), m = Math.floor(s % 3600 / 60);
  if (d) return d + 'd ' + h + 'h';
  if (h) return h + 'h ' + m + 'm';
  return m + 'm ' + (s % 60) + 's';
}
function ago(t, now) { if (!t) return 'never'; const s = now - t; return s < 5 ? 'just now' : dur(s) + ' ago'; }
function bytes(b) { const u = ['B','KB','MB','GB','TB']; let i = 0; b = Number(b); while (b >= 1024 && i < 4) { b /= 1024; i++; } return b.toFixed(i > 2 ? 1 : 0) + ' ' + u[i]; }
function hours(s) { s = Number(s); const d = Math.floor(s / 86400), h = Math.floor(s % 86400 / 3600); return (d ? d + 'd ' : '') + h + 'h ' + Math.floor(s % 3600 / 60) + 'm'; }
const when = t => t ? new Date(t * 1000).toLocaleString([], {month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit'}) : '—';

const trig = (t, ev) => t === 'startup' ? 'service start' : t === 'sync' ? 'new sync' : t === 'poll' ? 'timed rescan' : t === 'retry' ? 'retry after a failure' : n(ev) + ' change' + (ev == 1 ? '' : 's');
const PHASES = [['prepare', 'Prepare'], ['comparing', 'Compare'], ['catalog', 'Catalog pass'], ['checking', 'Find changes'], ['rereading', 'Re-read changed']];
const LABEL = {idle: 'Idle', settling: 'Changes detected', scanning: 'Scanning', starting: 'Starting', stopped: 'Stopped', unknown: 'Unknown'};
let lastState = null, libTimer = null;

function stepper(phase) {
  const i = PHASES.findIndex(p => p[0] === (phase === 'permissions' || phase === 'refreshing' ? 'prepare' : phase));
  return '<div class="steps">' + PHASES.map((p, j) =>
    `<div class="step ${j < i ? 'done' : j === i ? 'now' : ''}">${p[1]}</div>`).join('') + '</div>';
}
function current(label, path) {
  if (!path) return '';
  return `<div class="current"><div class="sub">${label}</div><div class="name">${esc(base(path))}</div><div class="dir">${esc(dir(path))}</div></div>`;
}
function progress(done, total, startedAt, now, cls = '') {
  const pct = total ? Math.min(100, done / total * 100) : 0;
  let eta = '';
  if (done > 0 && total > done && startedAt) eta = 'about ' + dur((now - startedAt) / done * (total - done)) + ' left';
  return `<div class="bar ${cls}"><div style="width:${pct}%"></div></div>
    <div class="row"><span><b style="color:var(--fg)">${n(done)}</b> of ${n(total)} files · ${n(Math.max(0, total - done))} to go</span><span>${eta}</span></div>`;
}

function renderLive(d) {
  const s = d.status, now = d.now, st = d.state;
  const pill = $('pill');
  pill.className = 'pill ' + (LABEL[st] ? st : 'unknown');
  pill.textContent = LABEL[st] || st;
  $('uptime').textContent = d.alive && s.started ? 'Watcher up ' + dur(now - s.started) + ' · PID ' + s.pid : '';
  const problems = [];
  if (!d.alive) problems.push('The watcher is not running, so library changes are not being picked up.');
  if (!d.db) problems.push('Cannot reach the database, so live counts and library stats are unavailable. Check the db.ini login.');
  $('banner').style.display = problems.length ? 'block' : 'none';
  $('banner').textContent = problems.join(' ');

  let h = '';
  if (st === 'settling') {
    const left = Math.max(0, (s.settle_deadline || now) - now), q = Number(s.quiet || 30);
    h += `<p class="big">Scan in ${left}s</p><p class="sub">Waiting for ${q} seconds without changes. Each new change restarts the countdown.</p>
      <div class="bar warn"><div style="width:${(q - left) / q * 100}%"></div></div>
      <div class="row"><span><b style="color:var(--fg)">${n(s.pending)}</b> change${s.pending == 1 ? '' : 's'} queued</span></div>`;
    h += '<ul class="files" style="margin-top:12px">' + d.pending.slice().reverse().map(e =>
      `<li><span class="tag ${/REMOVE|DELETE|MOVED_FROM/.test(e.event) ? 'del' : ''}">${esc(e.event.replace(/,ISDIR/, ' dir').toLowerCase())}</span>${esc(base(e.path))} <span class="sub">${ago(e.t, now)}</span></li>`).join('') + '</ul>';
  } else if (st === 'scanning') {
    const ph = s.phase;
    h += `<p class="big">${ph === 'rereading' ? 'Re-reading changed files' : ph === 'catalog' ? 'Updating the catalog' : 'Preparing scan'}</p>
      <p class="sub">Started ${ago(s.scan_started, now)} · triggered by ${trig(s.trigger, s.scan_events)}</p>`;
    h += stepper(ph);
    if (ph === 'catalog') {
      const exp = Number(s.add_expected), rm = Number(s.remove_expected);
      if (exp > 0) h += progress(d.catalog_added || 0, exp, s.catalog_started, now);
      else h += `<div class="bar indet"><div></div></div><div class="row"><span>No new files expected${rm ? ' · removing ' + n(rm) + ' deleted' : ''} · cleaning up and gathering art</span></div>`;
      if (exp > 0 && rm > 0) h += `<div class="row"><span>Also removing ${n(rm)} deleted file${rm == 1 ? '' : 's'}</span></div>`;
      h += current('Last file added', d.catalog_current);
    } else if (ph === 'rereading') {
      const total = Number(s.queue_total), done = Number(s.queue_done);
      h += total ? progress(done, total, s.reread_started, now) : '<div class="row"><span>Nothing changed since the last scan.</span></div>';
      h += current('Reading now', total && done < total ? s.current : '');
      if (d.queue_next && d.queue_next.length) h += '<details><summary>Up next</summary><ul class="files">' + d.queue_next.map(f => `<li>${esc(base(f))}</li>`).join('') + '</ul></details>';
    } else {
      h += '<div class="bar indet"><div></div></div><div class="row"><span>' + (ph === 'permissions' ? 'Making sure Ampache can read every file' : ph === 'refreshing' ? 'Asking rclone to re-read the bucket listing' : ph === 'checking' ? 'Looking for edited files' : 'Comparing the Music folder with the library') + '</span></div>';
    }
  } else if (st === 'stopped') {
    h += '<p class="big">Not running</p><p class="sub">Library changes are not being picked up.</p>';
  } else {
    if (Number(s.fail_streak) > 0) h += `<p class="big" style="color:var(--bad)">Last scan failed</p><p class="sub">${n(s.fail_streak)} failed attempt${s.fail_streak == 1 ? '' : 's'} in a row. ${Number(s.retry_at) > now ? 'Trying again in ' + dur(s.retry_at - now) : 'Trying again now'}. The reason is under Errors below.</p>`;
    else h += `<p class="big">All caught up</p><p class="sub">${s.mode === 'marker' ? `Checking for a new sync from the main PC every ${s.poll_interval}s` : s.mode === 'poll' ? `Rescanning ${esc(s.music)} every ${s.poll_interval}s` : `Watching ${esc(s.music || 'Music')} for changes`}.</p>`;
    if (s.last_scan_end) h += `<div class="tiles" style="margin-top:14px">
      <div class="tile"><div class="v">${ago(s.last_scan_end, now)}</div><div class="k">Last scan</div></div>
      <div class="tile"><div class="v">${dur(s.last_scan_secs)}</div><div class="k">Took</div></div>
      <div class="tile good"><div class="v">+${n(s.last_added)}</div><div class="k">Added</div></div>
      <div class="tile"><div class="v">−${n(s.last_removed)}</div><div class="k">Removed</div></div>
      <div class="tile"><div class="v">${n(s.last_reread)}</div><div class="k">Re-read</div></div>
      <div class="tile ${s.last_errors > 0 ? 'bad' : ''}"><div class="v">${n(s.last_errors)}</div><div class="k">Errors</div></div></div>`;
  }
  $('activity').innerHTML = h;

  // refresh the library panel right away when a scan finishes or starts
  if (lastState !== null && lastState !== st) loadLibrary();
  lastState = st;
}

const COLORS = ['#3461d6', '#1d8a52', '#c27c0e', '#9b4dca', '#c23b3b', '#2b9aa8', '#7b8494'];
function renderLibrary(d) {
  const now = Date.now() / 1000, t = d.totals || {}, sy = d.sync;
  const left = sy.not_in_library + sy.missing_from_disk + sy.stale, c0 = v => sy.checked ? n(v) : '—';
  $('synctiles').innerHTML = `
    <div class="tile ${!sy.checked ? '' : left ? 'warn' : 'good'}" style="grid-column:1/-1"><div class="v">${sy.checked ? n(left) : '—'}</div><div class="k">${!sy.checked ? 'folder not checked' : left ? 'files out of sync' : 'everything in sync'}</div></div>
    <div class="tile ${sy.not_in_library ? 'warn' : ''}"><div class="v">${c0(sy.not_in_library)}</div><div class="k">Not in library yet</div></div>
    <div class="tile ${sy.stale ? 'warn' : ''}"><div class="v">${c0(sy.stale)}</div><div class="k">Changed, not re-read</div></div>
    <div class="tile ${sy.missing_from_disk ? 'warn' : ''}"><div class="v">${c0(sy.missing_from_disk)}</div><div class="k">Deleted, still listed</div></div>
    <div class="tile"><div class="v">${c0(sy.disk)}</div><div class="k">Files on disk</div></div>`;
  $('syncnote').textContent = sy.mode === 'off' ? `Folder check is off (AW_DISK_SCAN=off), so only the ${n(sy.library)} library songs are known.`
    : !sy.checked ? 'Sync check unavailable (no database connection).'
    : `Compares the ${n(sy.disk)} music files on disk with the ${n(sy.library)} songs Ampache knows about` + (sy.mode === 'cached' ? ` (folder checked ${ago(sy.walked_at, now)}).` : '.');
  const L = sy.lists, items = [...L.not_in_library.map(f => ['new', f]), ...L.stale.map(f => ['changed', f]), ...L.missing_from_disk.map(f => ['deleted', f])];
  $('synclists').style.display = items.length ? '' : 'none';
  $('syncfiles').innerHTML = items.map(([k, f]) => `<li><span class="tag ${k === 'deleted' ? 'del' : ''}">${k}</span>${esc(base(f))}<div class="sub">${esc(dir(f))}</div></li>`).join('');

  const c = d.catalog || {};
  $('libtiles').innerHTML = `
    <div class="tile"><div class="v">${n(t.songs)}</div><div class="k">Songs</div></div>
    <div class="tile"><div class="v">${n(t.albums)}</div><div class="k">Albums</div></div>
    <div class="tile"><div class="v">${n(t.artists)}</div><div class="k">Artists</div></div>
    <div class="tile"><div class="v">${hours(t.secs || 0)}</div><div class="k">Total playtime</div></div>
    <div class="tile"><div class="v">${bytes(t.bytes || 0)}</div><div class="k">Library size</div></div>
    <div class="tile"><div class="v">${n(t.week)}</div><div class="k">Added in 7 days</div></div>
    <div class="tile"><div class="v">${n(t.month)}</div><div class="k">Added in 30 days</div></div>
    <div class="tile"><div class="v">${ago(Number(c.last_add), now)}</div><div class="k">Catalog last add</div></div>`;
  const fmts = Object.entries(d.formats || {}), tot = fmts.reduce((a, [, v]) => a + v, 0) || 1;
  $('fmtbar').innerHTML = fmts.map(([k, v], i) => `<div title="${k}: ${v}" style="width:${v / tot * 100}%;background:${COLORS[Math.min(i, 6)]}"></div>`).join('');
  $('fmtlegend').innerHTML = fmts.map(([k, v], i) => `<span style="--c:${COLORS[Math.min(i, 6)]}">${esc(k)} · ${n(v)} (${(v / tot * 100).toFixed(0)}%)</span>`).join('');

  const H = d.history || [];
  const maxd = Math.max(1, ...H.map(r => r.end - r.start));
  $('spark').innerHTML = H.slice(0, 30).reverse().map(r => `<div class="${r.errors ? 'err' : ''}" style="height:${(r.end - r.start) / maxd * 100}%" title="${when(r.start)}: ${dur(r.end - r.start)}"></div>`).join('');
  if (H.length) {
    const sum = k => H.reduce((a, r) => a + (Number(r[k]) || 0), 0);
    const avg = H.reduce((a, r) => a + r.end - r.start, 0) / H.length;
    $('histtiles').innerHTML = `
      <div class="tile"><div class="v">${H.length}</div><div class="k">Scans recorded</div></div>
      <div class="tile"><div class="v">${dur(avg)}</div><div class="k">Average scan</div></div>
      <div class="tile"><div class="v">${n(sum('added'))}</div><div class="k">Songs added</div></div>
      <div class="tile"><div class="v">${n(sum('reread'))}</div><div class="k">Files re-read</div></div>`;
  } else $('histtiles').innerHTML = '';
  $('history').innerHTML = H.length ? '<tr><th>When</th><th>Trigger</th><th class="num">Took</th><th class="num">Added</th><th class="num">Removed</th><th class="num">Re-read</th><th class="num">Errors</th></tr>' +
    H.slice(0, 15).map(r => `<tr><td>${when(r.start)}</td><td>${trig(r.trigger, r.events)}</td><td class="num">${dur(r.end - r.start)}</td>
      <td class="num">${n(r.added)}</td><td class="num">${n(r.removed)}</td><td class="num">${n(r.reread)}</td><td class="num" style="${r.errors ? 'color:var(--bad)' : ''}">${n(r.errors)}</td></tr>`).join('')
    : '<tr><td class="empty">No scans recorded yet. History starts with the next scan.</td></tr>';

  $('recent').innerHTML = (d.recent || []).map(r => `<li><b>${esc(r.title || base(r.file))}</b> <span class="sub">${ago(Number(r.added), now)}</span><div class="sub">${esc(r.artist || '')}${r.album ? ' · ' + esc(r.album) : ''}</div></li>`).join('') || '<li class="empty">No songs.</li>';
  $('errors').innerHTML = (d.errors || []).map(e => `<li><span class="sub">${esc(e.when)}</span><div>${esc(e.what === 'catalog' ? 'Catalog pass' : base(e.what))}</div><div class="sub">${esc(e.msg)}</div></li>`).join('') || '<li class="empty">No errors logged.</li>';
  const log = $('log'), atBottom = log.scrollHeight - log.scrollTop - log.clientHeight < 30;
  log.textContent = d.log_readable ? d.log.join('\n') : 'The log file is not readable by the status page.';
  if (atBottom) log.scrollTop = log.scrollHeight;
}

async function get(part) { const r = await fetch('api.php?part=' + part, {cache: 'no-store'}); if (!r.ok) throw new Error(r.status); return r.json(); }
async function loadLive() {
  try { renderLive(await get('live')); }
  catch (e) { $('pill').className = 'pill unknown'; $('pill').textContent = 'Status page offline'; }
  setTimeout(loadLive, 1000);
}
async function loadLibrary() {
  clearTimeout(libTimer);
  try { renderLibrary(await get('library')); } catch (e) {}
  libTimer = setTimeout(loadLibrary, lastState === 'scanning' ? 5000 : 15000);
}
loadLive(); loadLibrary();
</script>
</body>
</html>
