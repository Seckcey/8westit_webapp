<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/patch.php';
enforce_https();
$user = require_login();
$csrf = csrf_token();
$isAdmin = ($user['role'] ?? '') === 'admin';
layout_header('Updates', $user);
?>
<div class="page-head"><h2>Updates</h2></div>
<p class="page-sub">Windows Update health across the fleet, and your rollout plans.</p>
<?php if (!patch_enabled()): ?>
  <div class="alert alert-info">Windows Update management is turned off for this installation. Nothing is scanned or installed while it is off.
    <span class="muted small">Administrator: enable <code>patch.enabled</code> in <code>config.php</code> to use update deployments.</span></div>
<?php endif; ?>

<?php
$compliance = patch_compliance_report();
// Fleet roll-up from the data already loaded above — no new query.
$fReporting = 0; $fCompliant = 0; $fPending = 0; $fCritical = 0; $fReboots = 0;
foreach (($compliance ?: []) as $c) {
    $fReporting += (int)$c['reporting']; $fCompliant += (int)$c['compliant'];
    $fPending   += (int)$c['pending'];   $fCritical  += (int)$c['critical']; $fReboots += (int)$c['reboots'];
}
?>
<section class="card">
  <div class="card-head"><h3>Update status</h3>
    <a class="btn-sm btn-ghost" href="patches_export.php" title="Download this report as a CSV spreadsheet">Export CSV</a>
  </div>
  <p class="muted small">How up to date your computers are, grouped by client and site. A computer counts as up to date once it has checked in and has no updates waiting.
     "App updates" counts non-Microsoft app updates (Chrome, Zoom, etc.).</p>
  <?php if (!$compliance): ?>
    <div class="mp-empty"><span class="mp-empty-ico">🖥️</span>No computers reporting yet.</div>
  <?php else: ?>
    <?php if ($fReporting === 0): ?>
      <div class="mp-panel is-info">
        <div class="mp-panel-title">Waiting for update scans</div>
        <div class="mp-panel-sub">No computers have reported their update status yet.</div>
      </div>
    <?php elseif ($fCritical > 0): ?>
      <div class="mp-panel is-bad">
        <div class="mp-panel-title">Critical updates need attention</div>
        <div class="mp-panel-sub">Some computers have security-critical updates pending — install them soon.</div>
      </div>
    <?php elseif ($fPending > 0): ?>
      <div class="mp-panel is-warn">
        <div class="mp-panel-title">Updates are waiting to install</div>
        <div class="mp-panel-sub">Some computers have updates pending.</div>
      </div>
    <?php elseif ($fReboots > 0): ?>
      <div class="mp-panel is-warn">
        <div class="mp-panel-title">Restarts needed to finish updates</div>
        <div class="mp-panel-sub">Some computers need a restart to complete their updates.</div>
      </div>
    <?php else: ?>
      <div class="mp-panel is-ok">
        <div class="mp-panel-title">All reporting computers are up to date</div>
        <div class="mp-panel-sub"><?= (int)$fCompliant ?> of <?= (int)$fReporting ?> reporting computers.</div>
      </div>
    <?php endif; ?>
    <?php if ($fCritical > 0 || $fPending > 0): ?>
    <div class="mp-next">
      <div class="mp-next-body">
        <span class="mp-next-label">Recommended next step</span>
        <span class="mp-next-text">Create or start a deployment plan to install these updates during your allowed install times.</span>
      </div>
      <a class="btn-sm btn-ghost" href="#deploy-plans">Deployment plans &darr;</a>
    </div>
    <?php endif; ?>
    <table class="grid mini">
      <thead><tr><th>Client / Site</th><th title="Computers in this group">Devices</th><th title="Computers that have checked in">Reporting</th><th title="Computers that are fully up to date">Up&nbsp;to&nbsp;date</th><th title="Average share of updates installed">Avg&nbsp;%</th><th title="Updates waiting to install">Pending</th><th title="Urgent security updates waiting">Critical</th><th title="Computers waiting for a restart">Restarts</th><th title="Non-Microsoft app updates waiting">App&nbsp;updates</th></tr></thead>
      <tbody>
      <?php
      $pct = static function ($v): string { return $v === null ? '—' : rtrim(rtrim(number_format((float)$v, 1), '0'), '.') . '%'; };
      foreach ($compliance as $c): ?>
        <tr>
          <td><b><?= e($c['name']) ?></b></td>
          <td><?= (int)$c['devices'] ?></td>
          <td><?= (int)$c['reporting'] ?></td>
          <td><?= (int)$c['compliant'] ?></td>
          <td><?= e($pct($c['avg_compliance'])) ?></td>
          <td><?= (int)$c['pending'] ?></td>
          <td><?php if ((int)$c['critical'] > 0): ?><span class="tag tag-sev-critical"><?= (int)$c['critical'] ?></span><?php else: ?>0<?php endif; ?></td>
          <td><?= (int)$c['reboots'] ?></td>
          <td><?= (int)$c['app_updates'] ?></td>
        </tr>
        <?php foreach ($c['sites'] as $s): if (count($c['sites']) <= 1 && $s['site'] === '(no site)') continue; ?>
          <tr class="muted small">
            <td style="padding-left:22px"><?= e($s['site']) ?></td>
            <td><?= (int)$s['devices'] ?></td>
            <td><?= (int)$s['reporting'] ?></td>
            <td><?= (int)$s['compliant'] ?></td>
            <td><?= e($pct($s['avg_compliance'])) ?></td>
            <td><?= (int)$s['pending'] ?></td>
            <td><?= (int)$s['critical'] ?></td>
            <td><?= (int)$s['reboots'] ?></td>
            <td><?= (int)$s['app_updates'] ?></td>
          </tr>
        <?php endforeach; ?>
      <?php endforeach; ?>
      </tbody>
    </table>
    <p class="small muted">Devices = computers in the group &middot; Reporting = have checked in &middot; Up to date = nothing waiting to install &middot; Avg % = average share of updates installed &middot; Pending = updates waiting &middot; Critical = urgent security updates waiting &middot; Restarts = waiting on a restart &middot; App updates = non-Microsoft app updates waiting (Chrome, Zoom, etc.).</p>
  <?php endif; ?>
</section>

<section class="card" id="deploy-plans">
  <div class="card-head">
    <h3>Deployment plans</h3>
    <?php if ($isAdmin): ?><button class="btn-sm btn-ghost" id="ro-add">+ New plan</button><?php endif; ?>
  </div>
  <p class="muted small">Deployment plans install approved updates in stages — starting with a few test computers, then moving to everyone — during allowed install times.
     A plan moves to the next stage on its own if things look healthy, and stops automatically if too many computers fail. Set each computer's stage under <b>Advanced update settings</b> below.</p>
  <div id="ro-schedule-list"></div>
  <div id="ro-list"><div class="mp-skel"></div></div>

  <?php if ($isAdmin): ?>
  <form id="ro-editor" class="rule-editor" hidden>
    <div class="rule-editor-row">
      <label>Name<input id="ro-name" placeholder="July security updates"></label>
      <label>Applies to
        <select id="ro-scope-type"><option value="global">All devices</option><option value="client">Client</option><option value="site">Site</option><option value="group">Group</option><option value="device">Device</option></select>
      </label>
      <label id="ro-target-wrap" hidden>Target<select id="ro-scope-id"></select></label>
      <label>Install time<select id="ro-window"><option value="">(any allowed install time)</option></select></label>
    </div>
    <div class="rule-editor-row">
      <label>Run<select id="ro-recurrence"><option value="once">One time</option><option value="monthly">Every month</option><option value="weekly">Every week</option><option value="daily">Every day</option></select></label>
      <label id="ro-at-wrap" hidden>At (UTC)<input type="time" id="ro-at" value="03:00"></label>
      <label id="ro-dow-wrap" hidden>Day<select id="ro-dow"><option value="0">Sunday</option><option value="1">Monday</option><option value="2">Tuesday</option><option value="3">Wednesday</option><option value="4">Thursday</option><option value="5">Friday</option><option value="6">Saturday</option></select></label>
      <label id="ro-dom-wrap" hidden>Day of month<input type="number" id="ro-dom" value="1" min="1" max="28"></label>
      <label class="chk"><input type="checkbox" class="ro-ring" value="canary" checked> Test computers</label>
      <label class="chk"><input type="checkbox" class="ro-ring" value="early"> Early group</label>
      <label class="chk"><input type="checkbox" class="ro-ring" value="broad" checked> Everyone</label>
      <label>How long to watch each stage before continuing (minutes)<input type="number" id="ro-advance" value="1440" step="1" style="width:90px"></label>
      <label>Stop the plan if more than <input type="number" id="ro-maxfail" value="20" step="1" style="width:70px">% of computers fail</label>
    </div>
    <p class="muted small">Test computers = a few machines get updates first; Everyone = all remaining computers.</p>
    <div id="ro-window-warn" class="alert alert-info" hidden></div>
    <div class="rule-editor-actions">
      <button type="submit" class="btn-sm btn-primary">Create plan</button>
      <button type="button" class="btn-sm btn-ghost" id="ro-cancel">Cancel</button>
      <span class="muted small" id="ro-msg"></span>
    </div>
  </form>
  <?php endif; ?>
</section>

<details class="mp-adv">
  <summary>Advanced update settings</summary>
<section class="card">
  <div class="card-head">
    <h3>Update rules</h3>
    <?php if ($isAdmin): ?><button class="btn-sm btn-ghost" id="pr-add">+ Add rule</button><?php endif; ?>
  </div>
  <p class="muted small">Set which stage each computer is in, which kinds of updates install automatically, and how restarts are handled.
     More specific settings win (a rule for one computer beats a rule for its whole client). Defaults: stage <b>Everyone</b>, auto-install <b>Security + Critical</b> updates, restart <b>only if needed, during install time</b>.</p>
  <div id="pr-list"><div class="mp-skel"></div></div>

  <?php if ($isAdmin): ?>
  <form id="pr-editor" class="rule-editor" hidden>
    <input type="hidden" id="pr-policy-id" value="">
    <div class="rule-editor-row">
      <label>Name<input id="pr-name" placeholder="optional"></label>
      <label>Applies to
        <select id="pr-scope-type"><option value="global">All devices</option><option value="client">Client</option><option value="site">Site</option><option value="group">Group</option><option value="device">Device</option></select>
      </label>
      <label id="pr-target-wrap" hidden>Target<select id="pr-scope-id"></select></label>
      <label>Stage<select id="pr-ring"><option value="canary">Test computers</option><option value="early">Early group</option><option value="broad">Everyone</option><option value="exclude">Skip</option></select></label>
      <label class="chk"><input type="checkbox" id="pr-enabled" checked> Enabled</label>
    </div>
    <div class="rule-editor-row">
      <label>Which kinds of updates install automatically
        <span style="display:flex;flex-wrap:wrap;gap:8px">
          <?php foreach (['SecurityUpdates'=>'Security','CriticalUpdates'=>'Critical','UpdateRollups'=>'Rollups','Updates'=>'Updates','Drivers'=>'Drivers','FeaturePacks'=>'Feature'] as $k=>$lbl): ?>
            <label class="chk"><input type="checkbox" class="pr-auto" value="<?= e($k) ?>"> <?= e($lbl) ?></label>
          <?php endforeach; ?>
        </span>
      </label>
    </div>
    <div class="rule-editor-row">
      <label>Restart<select id="pr-reboot"><option value="if_required">Restart only if needed (during install time)</option><option value="never">Never restart (just report)</option><option value="force">Restart any time</option></select></label>
      <label>Wait before restart (min)<input type="number" id="pr-grace" value="60" step="1" style="width:80px"></label>
      <label class="chk"><input type="checkbox" id="pr-prompt" checked> Give signed-in users a 5-minute warning</label>
    </div>
    <p class="muted small">Restarts happen during the allowed install time, after the wait period. Checked gives users a
       5-minute Windows warning; unchecked keeps a 30-second safety warning.</p>
    <div class="rule-editor-row">
      <label class="chk"><input type="checkbox" id="pr-winget"> Also update non-Microsoft apps (Chrome, Zoom, etc.) during plans</label>
    </div>
    <div class="rule-editor-actions">
      <button type="submit" class="btn-sm btn-primary">Save policy</button>
      <button type="button" class="btn-sm btn-ghost" id="pr-cancel">Cancel</button>
      <span class="muted small" id="pr-msg"></span>
    </div>
  </form>
  <?php endif; ?>
</section>
</details>

<script>
(function () {
  const CSRF = <?= json_encode($csrf) ?>, ADMIN = <?= $isAdmin ? 'true' : 'false' ?>;
  let data = { rollouts: [], schedules: [], rules: [], scopes: {}, windows: [] };
  const $ = (id) => document.getElementById(id);
  const el = (t, c, x) => { const n = document.createElement(t); if (c) n.className = c; if (x !== undefined && x !== null) n.textContent = x; return n; };
  const btn = (l, c, f) => { const b = el('button', c, l); b.type = 'button'; b.addEventListener('click', f); return b; };

  async function post(p) { p.csrf = CSRF; const r = await fetch('patches_action.php', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams(p) }); return r.json().catch(() => ({ ok: false })); }
  async function load() {
    try { const r = await fetch('patches_data.php', { headers: { 'Accept': 'application/json' } }); if (!r.ok) return; data = await r.json(); renderSchedules(); renderRollouts(); renderRules(); fillScopeSelects(); } catch (e) {}
  }

  const RO_STATUS_TAG = { running: 'tag-sev-info', paused: 'tag-st-acked', halted: 'tag-sev-critical', completed: 'tag-st-resolved', draft: 'tag-st-acked' };
  // Display-only labels — the underlying stage/reboot/classification values sent to the server are unchanged.
  const STAGE = { canary: 'Test computers', early: 'Early group', broad: 'Everyone', exclude: 'Skip' };
  const stageLbl = (s) => STAGE[s] || s || '—';
  const REBOOT = { if_required: 'Restart only if needed', never: 'Never restart', force: 'Restart any time' };
  const DOW = ['Sun','Mon','Tue','Wed','Thu','Fri','Sat'];
  const CLS = { SecurityUpdates: 'Security', CriticalUpdates: 'Critical', UpdateRollups: 'Rollups', Updates: 'Updates', Drivers: 'Drivers', FeaturePacks: 'Feature' };
  function renderRollouts() {
    const w = $('ro-list'); w.textContent = '';
    if (!data.rollouts.length) {
      const em = el('div', 'mp-empty');
      em.appendChild(el('span', 'mp-empty-ico', '\u{1F4E6}'));
      em.appendChild(el('b', null, 'No deployment plans yet.'));
      em.appendChild(el('span', 'muted small', ADMIN ? ' Use "+ New plan" above to install updates in stages.' : ' An administrator can create one to install updates in stages.'));
      w.appendChild(em); return;
    }
    const tb = el('table', 'grid mini'), th = el('thead'), htr = el('tr');
    ['Plan', 'Applies to', 'Stage', 'Status', 'Progress', ''].forEach(h => htr.appendChild(el('th', null, h)));
    th.appendChild(htr); tb.appendChild(th);
    const body = el('tbody');
    for (const ro of data.rollouts) {
      const tr = el('tr');
      tr.appendChild(el('td', null, ro.name));
      tr.appendChild(el('td', 'muted', ro.scope_label));
      tr.appendChild(el('td', 'muted', stageLbl(ro.current_ring) + ' / ' + (ro.ring_order || []).map(stageLbl).join(' → ')));
      const gate = ro.health_gate || {};
      const st = el('td'); st.appendChild(el('span', 'tag ' + (gate.held ? 'tag-st-acked' : (RO_STATUS_TAG[ro.status] || 'tag-st-acked')), gate.held ? 'Held for health' : ro.status)); tr.appendChild(st);
      const p = ro.progress || {};
      const inprog = (p.pending || 0) + (p.installing || 0) + (p.installed || 0);
      const progTd = el('td', 'muted small', `${p.verified || 0} verified · ${p.failed || 0} failed · ${inprog} in progress · of ${ro.total}`);
      if (gate.held) {
        progTd.appendChild(el('div', 'muted small', 'Last recorded health-gate decision'));
        progTd.appendChild(el('div', null, gate.reason));
        const age = gate.age_seconds == null ? 'Age unknown' : `Observed for ${Math.floor(gate.age_seconds / 60)} min`;
        progTd.appendChild(el('div', 'muted small', `${age} · first observed ${gate.started_at || 'unknown'} UTC`));
        progTd.appendChild(el('div', 'muted small', gate.action));
        const alerts = el('a', null, 'Review alerts'); alerts.href = 'alerts.php'; progTd.appendChild(alerts);
      } else if (gate.state === 'unavailable') {
        progTd.appendChild(el('div', 'muted small', 'Health-gate history unavailable; current hold state is unknown.'));
      } else if (gate.state === 'not_recorded') {
        progTd.appendChild(el('div', 'muted small', 'No health-gate observations recorded; any earlier hold start is unknown.'));
      }
      if ((gate.history || []).length) {
        const history = el('details'), summary = el('summary', null, 'Health-gate history (latest 20 records)');
        history.appendChild(summary);
        for (const event of gate.history) {
          history.appendChild(el('div', 'muted small', `${event.observed_at} UTC · ${stageLbl(event.ring)} · ${event.state === 'held' ? 'Hold observed' : 'Hold released'} · ${event.reason} · first observed ${event.started_at} UTC`));
        }
        progTd.appendChild(history);
      }
      // Explain why a running rollout may not be progressing: it only installs inside a maintenance window.
      if (ro.status === 'running' && !gate.held) {
        let note = '';
        if (!ro.window_resolvable)   note = 'No matching maintenance window is available';
        else if (!ro.window_active)  note = 'Waiting for maintenance window';
        if (note) progTd.appendChild(el('div', 'muted small', note));
      }
      tr.appendChild(progTd);
      const act = el('td');
      if (ADMIN) {
        if (ro.status === 'draft' || ro.status === 'paused') act.appendChild(btn('Start', 'btn-sm btn-primary', () => post({ action: 'rollout_status', id: ro.id, to: 'running' }).then(load)));
        if (ro.status === 'running') act.appendChild(btn('Pause', 'btn-sm btn-ghost', () => post({ action: 'rollout_status', id: ro.id, to: 'paused' }).then(load)));
        if (ro.status === 'running' || ro.status === 'paused') act.appendChild(btn('Stop', 'btn-sm btn-ghost', () => { if (confirm('Stop this plan?')) post({ action: 'rollout_status', id: ro.id, to: 'halted' }).then(load); }));
        if (['halted', 'paused', 'completed'].indexOf(ro.status) !== -1 && ((p.verified || 0) + (p.installed || 0) + (p.failed || 0)) > 0) {
          act.appendChild(btn('Roll back stage', 'btn-sm btn-ghost', () => { if (confirm('Undo the updates Milepost installed for this stage? Best-effort — some updates can\'t be removed — and it may require restarts.')) post({ action: 'rollout_rollback', id: ro.id }).then(r => { alert(r && r.ok ? (r.targets + ' computer(s) queued to roll back.') : ((r && r.error) || 'Roll back failed.')); load(); }); }));
        }
        act.appendChild(btn('Delete', 'btn-sm btn-danger', () => { if (confirm('Delete this plan?')) post({ action: 'rollout_delete', id: ro.id }).then(load); }));
      }
      tr.appendChild(act); body.appendChild(tr);
    }
    tb.appendChild(body); w.appendChild(tb);
  }

  function renderSchedules() {
    const w = $('ro-schedule-list'); if (!w) return; w.textContent = '';
    if (!(data.schedules || []).length) return;
    w.appendChild(el('h4', null, 'Recurring plans'));
    const tb = el('table', 'grid mini'), th = el('thead'), hr = el('tr');
    ['Plan', 'Applies to', 'Schedule (UTC)', 'Last run', 'On', ''].forEach(x => hr.appendChild(el('th', null, x)));
    th.appendChild(hr); tb.appendChild(th); const body = el('tbody');
    for (const s of data.schedules) {
      const tr = el('tr');
      tr.appendChild(el('td', null, s.name)); tr.appendChild(el('td', 'muted', s.scope_label));
      const cadence = s.recurrence === 'daily' ? `daily at ${s.at_time}`
        : s.recurrence === 'weekly' ? `weekly ${DOW[s.dow] || '?'} at ${s.at_time}`
        : `monthly day ${s.dom} at ${s.at_time}`;
      tr.appendChild(el('td', 'muted', cadence));
      tr.appendChild(el('td', 'muted small', s.last_run_at || 'Never'));
      tr.appendChild(el('td', null, s.is_enabled ? 'yes' : 'no'));
      const act = el('td');
      if (ADMIN) {
        act.appendChild(btn(s.is_enabled ? 'Turn off' : 'Turn on', s.is_enabled ? 'btn-sm btn-ghost' : 'btn-sm btn-primary',
          () => post({ action: 'schedule_toggle', id: s.id, enabled: s.is_enabled ? 0 : 1 }).then(load)));
        act.appendChild(btn('Delete', 'btn-sm btn-danger', () => { if (confirm('Delete this recurring plan? Existing run history stays.')) post({ action: 'schedule_delete', id: s.id }).then(load); }));
      }
      tr.appendChild(act); body.appendChild(tr);
    }
    tb.appendChild(body); w.appendChild(tb);
  }

  function renderRules() {
    const w = $('pr-list'); w.textContent = '';
    if (!data.rules.length) {
      const em = el('div', 'mp-empty');
      em.appendChild(el('span', 'mp-empty-ico', '⚙️'));
      em.appendChild(el('b', null, 'No custom rules yet.'));
      em.appendChild(el('span', 'muted small', ' Built-in defaults apply: stage Everyone, auto-install Security + Critical updates.'));
      w.appendChild(em); return;
    }
    const tb = el('table', 'grid mini'), th = el('thead'), htr = el('tr');
    ['Rule', 'Applies to', 'Stage', 'Installs automatically', 'Restart', 'On', ''].forEach(h => htr.appendChild(el('th', null, h)));
    th.appendChild(htr); tb.appendChild(th);
    const body = el('tbody');
    for (const r of data.rules) {
      const ps = r.patch_settings || {};
      const tr = el('tr');
      tr.appendChild(el('td', null, r.name));
      tr.appendChild(el('td', 'muted', r.scope_label));
      tr.appendChild(el('td', null, stageLbl(ps.ring || 'broad')));
      tr.appendChild(el('td', 'muted small', (((ps.auto_approve || []).map(a => CLS[a] || a).join(', ')) || '—') + (ps.winget && ps.winget.auto_upgrade ? ' + non-Microsoft apps' : '')));
      tr.appendChild(el('td', 'muted small', REBOOT[(ps.reboot && ps.reboot.policy) || 'if_required'] || 'Restart only if needed'));
      tr.appendChild(el('td', null, r.is_enabled ? 'yes' : 'no'));
      const act = el('td');
      if (ADMIN) {
        act.appendChild(btn('Edit', 'btn-sm btn-ghost', () => openRule(r)));
        act.appendChild(btn('Delete', 'btn-sm btn-danger', () => { if (confirm('Delete this patch rule?')) post({ action: 'prule_delete', policy_id: r.policy_id }).then(load); }));
      }
      tr.appendChild(act); body.appendChild(tr);
    }
    tb.appendChild(body); w.appendChild(tb);
  }

  function optionsFor(type) { return { client: data.scopes.clients, site: data.scopes.sites, group: data.scopes.groups, device: data.scopes.agents }[type] || []; }
  function fillScopeSelects() {
    if (!ADMIN) return;
    const ws = $('ro-window'); if (ws) { ws.length = 1; for (const w of (data.windows || [])) { const o = el('option', null, w.name); o.value = w.id; ws.appendChild(o); } }
    updateRoWindowWarn();
  }
  // A rollout only installs inside a maintenance window. If "(any active window)" is chosen and no
  // enabled window exists at all, the rollout can never start — warn up front.
  function updateRoWindowWarn() {
    const warn = $('ro-window-warn'); if (!warn) return;
    if ($('ro-window').value === '' && !data.windows_any_enabled) {
      warn.textContent = 'This plan only installs during an allowed install time (a maintenance window) — none exist yet, so it will never start. ';
      const a = document.createElement('a'); a.href = 'alerts.php'; a.textContent = 'Create one on the Alerts page';
      warn.appendChild(a);
      warn.hidden = false;
    } else {
      warn.hidden = true;
    }
  }
  function updateRoRecurrence() {
    const rec = $('ro-recurrence').value;
    $('ro-at-wrap').hidden = rec === 'once';
    $('ro-dow-wrap').hidden = rec !== 'weekly';
    $('ro-dom-wrap').hidden = rec !== 'monthly';
  }
  function fillTarget(typeSel, wrapId, idSel) {
    const type = $(typeSel).value, wrap = $(wrapId), sel = $(idSel);
    if (type === 'global') { wrap.hidden = true; return; }
    wrap.hidden = false; sel.textContent = '';
    for (const o of optionsFor(type)) { const opt = el('option', null, o.name); opt.value = o.id; sel.appendChild(opt); }
  }

  function openRule(r) {
    $('pr-editor').hidden = false; $('pr-msg').textContent = '';
    $('pr-policy-id').value = r ? r.policy_id : '';
    $('pr-name').value = r ? r.name : '';
    $('pr-scope-type').value = r ? r.scope_type : 'global';
    $('pr-enabled').checked = r ? !!r.is_enabled : true;
    const ps = (r && r.patch_settings) || {};
    $('pr-ring').value = ps.ring || 'broad';
    const auto = ps.auto_approve || (r ? [] : ['SecurityUpdates', 'CriticalUpdates']);
    document.querySelectorAll('.pr-auto').forEach(c => { c.checked = auto.indexOf(c.value) !== -1; });
    $('pr-reboot').value = (ps.reboot && ps.reboot.policy) || 'if_required';
    $('pr-grace').value = (ps.reboot && ps.reboot.grace_min != null) ? ps.reboot.grace_min : 60;
    $('pr-prompt').checked = ps.reboot ? !!ps.reboot.prompt_user : true;
    $('pr-winget').checked = !!(ps.winget && ps.winget.auto_upgrade);
    fillTarget('pr-scope-type', 'pr-target-wrap', 'pr-scope-id');
    if (r && r.scope_id) $('pr-scope-id').value = r.scope_id;
    $('pr-editor').scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  }

  if (ADMIN) {
    $('ro-add').addEventListener('click', () => { $('ro-editor').hidden = false; $('ro-msg').textContent = ''; fillTarget('ro-scope-type', 'ro-target-wrap', 'ro-scope-id'); updateRoWindowWarn(); updateRoRecurrence(); });
    $('ro-cancel').addEventListener('click', () => { $('ro-editor').hidden = true; });
    $('ro-scope-type').addEventListener('change', () => fillTarget('ro-scope-type', 'ro-target-wrap', 'ro-scope-id'));
    $('ro-window').addEventListener('change', updateRoWindowWarn);
    $('ro-recurrence').addEventListener('change', updateRoRecurrence);
    $('ro-editor').addEventListener('submit', async (e) => {
      e.preventDefault();
      const rings = Array.from(document.querySelectorAll('.ro-ring')).filter(c => c.checked).map(c => c.value);
      const recurrence = $('ro-recurrence').value;
      const p = { action: recurrence === 'once' ? 'rollout_create' : 'schedule_create', name: $('ro-name').value, scope_type: $('ro-scope-type').value, window_id: $('ro-window').value, ring_order: rings.join(','), advance_after_min: $('ro-advance').value, max_failure_pct: $('ro-maxfail').value };
      if (recurrence !== 'once') { p.recurrence = recurrence; p.at_time = $('ro-at').value; p.dow = $('ro-dow').value; p.dom = $('ro-dom').value; }
      if (p.scope_type !== 'global') p.scope_id = $('ro-scope-id').value || '';
      const res = await post(p);
      if (res && res.ok) { $('ro-editor').hidden = true; if (window.mpToast) window.mpToast(recurrence === 'once' ? 'Plan created' : 'Recurring plan saved off — turn it on when ready'); load(); } else { $('ro-msg').textContent = (res && res.error) || 'Failed.'; }
    });
    $('pr-add').addEventListener('click', () => openRule(null));
    $('pr-cancel').addEventListener('click', () => { $('pr-editor').hidden = true; });
    $('pr-scope-type').addEventListener('change', () => fillTarget('pr-scope-type', 'pr-target-wrap', 'pr-scope-id'));
    $('pr-editor').addEventListener('submit', async (e) => {
      e.preventDefault();
      const p = { action: 'prule_save', policy_id: $('pr-policy-id').value || '', name: $('pr-name').value, scope_type: $('pr-scope-type').value, ring: $('pr-ring').value, reboot_policy: $('pr-reboot').value, grace_min: $('pr-grace').value, is_enabled: $('pr-enabled').checked ? 1 : 0, prompt_user: $('pr-prompt').checked ? 1 : 0, winget_auto_upgrade: $('pr-winget').checked ? 1 : 0 };
      if (p.scope_type !== 'global') p.scope_id = $('pr-scope-id').value || '';
      const auto = Array.from(document.querySelectorAll('.pr-auto')).filter(c => c.checked).map(c => c.value);
      const body = new URLSearchParams(p); auto.forEach(a => body.append('auto_approve[]', a)); body.append('csrf', CSRF);
      const res = await fetch('patches_action.php', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body }).then(r => r.json()).catch(() => ({ ok: false }));
      if (res && res.ok) { $('pr-editor').hidden = true; if (window.mpToast) window.mpToast('Rule saved'); load(); } else { $('pr-msg').textContent = (res && res.error) || 'Failed.'; }
    });
  }

  load();
  setInterval(load, 30000);
})();
</script>
<?php layout_footer();
