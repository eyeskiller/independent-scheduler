<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Independent Scheduler</title>
    <style>
        :root {
            --bg: #f4f7fb; --panel:#ffffff; --ink:#182230; --muted:#5f6f82; --line:#dbe5f0;
            --ok:#1f9d63; --warn:#d38a00; --bad:#d9534f; --accent:#2463eb; --accent2:#0f766e;
            --chip:#eef4ff;
        }
        * { box-sizing: border-box; }
        body { margin:0; font-family: Inter, ui-sans-serif, system-ui, -apple-system, sans-serif; background:linear-gradient(180deg,#eef4fb 0%, #f8fafc 100%); color:var(--ink); }
        header { padding:20px 24px; border-bottom:1px solid var(--line); background:rgba(255,255,255,0.9); position:sticky; top:0; backdrop-filter: blur(6px); z-index:2; }
        h1 { margin:0; font-size:22px; }
        .sub { color:var(--muted); font-size:13px; margin-top:4px; }
        .wrap { padding:20px 24px 40px; max-width: 1600px; margin:0 auto; }
        .grid { display:grid; gap:16px; }
        .nodes { grid-template-columns: repeat(3, minmax(0,1fr)); }
        .panel { background:var(--panel); border:1px solid var(--line); border-radius:12px; padding:16px; box-shadow:0 1px 2px rgba(0,0,0,0.03); }
        .panel h2 { margin:0 0 12px 0; font-size:15px; }
        .node-card .head { display:flex; justify-content:space-between; align-items:center; margin-bottom:10px; }
        .node-id { font-weight:700; font-size:16px; }
        .badge { padding:4px 10px; border-radius:999px; font-size:12px; font-weight:600; text-transform:capitalize; }
        .b-online { background:#e8f7ef; color:#167a4d; }
        .b-stale { background:#fff7e6; color:#a96500; }
        .b-offline { background:#fdebec; color:#c0392b; }
        .meta { display:grid; grid-template-columns: 1fr 1fr; gap:8px 12px; font-size:13px; }
        .meta .k { color:var(--muted); }
        .meta .v { font-weight:600; }
        .stats { display:flex; gap:10px; margin-top:12px; flex-wrap:wrap; }
        .stat { background:#f7f9fc; border:1px solid #edf1f5; border-radius:8px; padding:8px 10px; min-width:80px; }
        .stat .n { font-size:18px; font-weight:700; }
        .stat .l { font-size:11px; color:var(--muted); }
        .two { grid-template-columns: 1.4fr 1fr; margin-top:16px; }
        table { width:100%; border-collapse: collapse; font-size:13px; }
        th, td { padding:8px 10px; border-bottom:1px solid #edf1f5; text-align:left; vertical-align:top; }
        th { color:var(--muted); font-weight:600; font-size:12px; }
        .mono { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size:12px; }
        .status { padding:3px 8px; border-radius:999px; font-size:11px; font-weight:700; display:inline-block; white-space:nowrap; }
        .s-success { background:#e8f7ef; color:#167a4d; }
        .s-failed { background:#fdebec; color:#c0392b; }
        .s-running { background:#e8f1ff; color:#2457d6; }
        .s-skipped_slot, .s-skipped_overlap, .s-skipped_disabled { background:#fff7e6; color:#a96500; }
        .feed { max-height: 420px; overflow:auto; font-size:12px; }
        .feed-row { display:grid; grid-template-columns: 170px 90px 180px 1fr; gap:8px; padding:7px 0; border-bottom:1px dashed #edf1f5; align-items:start; }
        .feed-row .type { font-weight:600; }
        .node-pill { display:inline-block; padding:2px 8px; border-radius:999px; background:var(--chip); color:#244c8f; font-weight:600; font-size:11px; }
        .filters { display:flex; gap:8px; flex-wrap:wrap; margin-bottom:10px; }
        .filters select, .filters input { padding:7px 9px; border:1px solid var(--line); border-radius:8px; font-size:12px; background:#fff; }
        .filters button { padding:7px 12px; border:1px solid var(--accent); background:var(--accent); color:white; border-radius:8px; font-size:12px; cursor:pointer; }
        .muted { color:var(--muted); }
        .locks { display:grid; grid-template-columns: 1fr 1fr; gap:16px; margin-top:16px; }
        .lock-key { word-break: break-all; }
        .clickable { cursor:pointer; }
        .clickable:hover { background:#f8fbff; }
        .detail { margin-top:16px; display:none; }
        .detail pre { background:#f7f9fc; padding:10px; border-radius:8px; overflow:auto; font-size:12px; }
        .footer { margin-top:10px; color:var(--muted); font-size:12px; }
        @media (max-width: 1100px) { .nodes, .two, .locks { grid-template-columns: 1fr; } .feed-row { grid-template-columns: 150px 70px 140px 1fr; } }
    </style>
</head>
<body>
<header>
    <h1>Independent Scheduler</h1>
    <div class="sub">3 independent Laravel scheduler nodes + Redis distributed mutex + PostgreSQL observability. This page is served by node <span class="node-pill">{{ $nodeId }}</span>. Auto-refresh every 2s.</div>
</header>
<div class="wrap">
    <div class="grid nodes" id="nodes"></div>

    <div class="grid two">
        <div class="panel">
            <h2>Execution timeline (latest events)</h2>
            <div class="feed" id="feed"></div>
        </div>
        <div class="panel">
            <h2>Task overview</h2>
            <div style="overflow:auto;">
                <table>
                    <thead><tr><th>Task</th><th>Cron</th><th>TZ</th><th>Enabled</th><th>Last status</th><th>Last node</th><th>Next (UTC)</th></tr></thead>
                    <tbody id="tasks"></tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="panel" style="margin-top:16px;">
        <h2>Execution history</h2>
        <div class="filters">
            <select id="f-node"><option value="">All nodes</option></select>
            <select id="f-task"><option value="">All tasks</option></select>
            <select id="f-status">
                <option value="">All statuses</option>
                <option>running</option><option>success</option><option>failed</option>
                <option>skipped_slot</option><option>skipped_overlap</option><option>skipped_disabled</option>
            </select>
            <button id="f-apply">Apply</button>
            <span class="muted" id="last-updated"></span>
        </div>
        <div style="overflow:auto;">
            <table>
                <thead><tr><th>Run</th><th>Task</th><th>Node</th><th>Slot (UTC)</th><th>Started</th><th>Finished</th><th>Duration</th><th>Status</th></tr></thead>
                <tbody id="runs"></tbody>
            </table>
        </div>
        <div class="detail panel" id="run-detail">
            <h2>Run detail</h2>
            <div id="run-detail-meta" class="muted"></div>
            <pre id="run-detail-events"></pre>
        </div>
    </div>

    <div class="locks">
        <div class="panel">
            <h2>Active overlap locks</h2>
            <div style="overflow:auto;"><table>
                <thead><tr><th>Key</th><th>Owner node</th><th>TTL (s)</th><th>Expires at</th></tr></thead>
                <tbody id="locks-overlap"></tbody>
            </table></div>
        </div>
        <div class="panel">
            <h2>Active execution slot locks</h2>
            <div style="overflow:auto;"><table>
                <thead><tr><th>Key</th><th>Owner node</th><th>TTL (s)</th><th>Expires at</th></tr></thead>
                <tbody id="locks-slot"></tbody>
            </table></div>
        </div>
    </div>

    <div class="footer">Ownership tokens are never shown. Lock ownership is derived from the non-secret node prefix embedded in the token. Data comes from real scheduler nodes and PostgreSQL/Redis.</div>
</div>

<script>
const esc = (s) => String(s ?? '').replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;').replaceAll('"','&quot;');
const fmt = (s) => s ? String(s).replace('T',' ').replace('Z','Z').replace('.000000','') : '<span class="muted">-</span>';
const statusBadge = (s) => `<span class="status s-${esc(s)}">${esc(s)}</span>`;

async function load() {
    const params = new URLSearchParams();
    const node = document.getElementById('f-node').value;
    const task = document.getElementById('f-task').value;
    const st = document.getElementById('f-status').value;
    if (node) params.set('node', node);
    if (task) params.set('task', task);
    if (st) params.set('status', st);
    const res = await fetch('/dashboard/data?' + params.toString(), {headers: {'Accept': 'application/json'}});
    const d = await res.json();
    render(d);
}

function render(d) {
    document.getElementById('last-updated').textContent = 'Updated ' + (d.generated_at || '');

    // nodes
    const nodesEl = document.getElementById('nodes');
    nodesEl.innerHTML = d.nodes.map(n => `
        <div class="panel node-card">
            <div class="head">
                <div class="node-id">${esc(n.node_id)}</div>
                <span class="badge b-${esc(n.status)}">${esc(n.status)}</span>
            </div>
            <div class="meta">
                <div class="k">Last heartbeat</div><div class="v mono">${fmt(n.last_heartbeat_at)}</div>
                <div class="k">Last scheduler tick</div><div class="v mono">${fmt(n.last_scheduler_tick_at)}</div>
                <div class="k">Heartbeat age</div><div class="v">${n.heartbeat_age_seconds ?? '-'}s</div>
                <div class="k">Host / version</div><div class="v">${esc(n.hostname || '-') } / ${esc(n.app_version || '-')}</div>
            </div>
            <div class="stats">
                <div class="stat"><div class="n">${n.processed}</div><div class="l">Processed</div></div>
                <div class="stat"><div class="n" style="color:var(--ok)">${n.successful}</div><div class="l">Success</div></div>
                <div class="stat"><div class="n" style="color:var(--bad)">${n.failed}</div><div class="l">Failed</div></div>
                <div class="stat"><div class="n" style="color:var(--accent)">${n.running}</div><div class="l">Running now</div></div>
            </div>
        </div>`).join('');

    // filters
    const nodeSel = document.getElementById('f-node');
    const taskSel = document.getElementById('f-task');
    const keepNode = nodeSel.value; const keepTask = taskSel.value;
    nodeSel.innerHTML = '<option value="">All nodes</option>' + d.nodes.map(n=>`<option value="${esc(n.node_id)}">${esc(n.node_id)}</option>`).join('');
    taskSel.innerHTML = '<option value="">All tasks</option>' + d.tasks.map(t=>`<option value="${esc(t.id)}">${esc(t.id)}</option>`).join('');
    nodeSel.value = keepNode; taskSel.value = keepTask;

    // feed
    document.getElementById('feed').innerHTML = d.events.map(e => `
        <div class="feed-row">
            <div class="mono muted">${fmt(e.occurred_at)}</div>
            <div><span class="node-pill">${esc(e.node_id)}</span></div>
            <div class="type">${esc(e.event_type)}</div>
            <div class="muted">${esc(e.task_id || '')} ${e.run_id ? `<span class="mono">run:${esc(String(e.run_id).slice(0,18))}…</span>` : ''} ${e.metadata?.reason ? `· ${esc(e.metadata.reason)}` : ''} ${e.metadata?.message ? `· ${esc(e.metadata.message)}` : ''}</div>
        </div>`).join('');

    // tasks
    document.getElementById('tasks').innerHTML = d.tasks.map(t => `
        <tr>
            <td><div class="mono">${esc(t.id)}</div><div class="muted" style="font-size:11px">${esc(t.job_class.split('\\\\').pop())}</div></td>
            <td class="mono">${esc(t.cron_expression)}</td>
            <td>${esc(t.timezone)}</td>
            <td>${t.enabled ? 'yes' : 'no'}</td>
            <td>${t.last_status ? statusBadge(t.last_status) : '<span class="muted">-</span>'}</td>
            <td>${t.last_node ? `<span class="node-pill">${esc(t.last_node)}</span>` : '<span class="muted">-</span>'}</td>
            <td class="mono muted">${fmt(t.next_execution)}</td>
        </tr>`).join('');

    // runs
    document.getElementById('runs').innerHTML = d.runs.map(r => `
        <tr class="clickable" data-run-id="${esc(r.run_id)}">
            <td class="mono" title="${esc(r.run_id)}">${esc(r.run_id.slice(0,28))}…</td>
            <td class="mono">${esc(r.task_id)}</td>
            <td><span class="node-pill">${esc(r.node_id)}</span></td>
            <td class="mono">${esc(r.scheduled_slot)}</td>
            <td class="mono muted">${fmt(r.started_at)}</td>
            <td class="mono muted">${fmt(r.finished_at)}</td>
            <td>${r.duration_ms ?? '-'}</td>
            <td>${statusBadge(r.status)}</td>
        </tr>`).join('');

    // locks
    const lockRows = (items) => items.length ? items.map(l => `
        <tr><td class="mono lock-key">${esc(l.key)}</td><td><span class="node-pill">${esc(l.owner_node)}</span></td><td>${esc(l.ttl_seconds_remaining)}</td><td class="mono muted">${fmt(l.expires_at)}</td></tr>
    `).join('') : '<tr><td colspan="4" class="muted">No active locks</td></tr>';
    document.getElementById('locks-overlap').innerHTML = lockRows(d.locks.overlap || []);
    document.getElementById('locks-slot').innerHTML = lockRows(d.locks.slot || []);
}

async function showRun(runId) {
    const res = await fetch('/dashboard/runs/' + encodeURIComponent(runId));
    const d = await res.json();
    const box = document.getElementById('run-detail');
    box.style.display = 'block';
    document.getElementById('run-detail-meta').textContent = `${d.run.run_id} | ${d.run.task_id} | ${d.run.node_id} | ${d.run.status}`;
    document.getElementById('run-detail-events').textContent = JSON.stringify(d.events, null, 2);
    box.scrollIntoView({behavior:'smooth', block:'nearest'});
}

document.getElementById('f-apply').addEventListener('click', load);
document.getElementById('runs').addEventListener('click', (e) => {
    const row = e.target.closest('tr[data-run-id]');
    if (row) showRun(row.dataset.runId);
});
load();
setInterval(load, 2000);
</script>
</body>
</html>
