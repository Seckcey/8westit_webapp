<?php
/**
 * Milepost — Phase 5 (Tier B): Technician Workspace layout for the device page.
 *
 * Rendered ONLY when config.php workspace.enabled is true (agent.php picks classic vs. this). It is a
 * PRESENTATION shell over the SAME per-card render closures agent.php already built, and the SAME data
 * and server-side permission gates — no behavior/permission change, only a tabbed arrangement.
 *
 * HARD INVARIANTS (see the Fable review):
 *   - Every tab panel is SERVER-RENDERED and CSS-hidden (`.ws-panel`, shown via `.active`). Panels are
 *     NEVER injected or removed by JS, because app.js's device pollers (.jobs-table, [data-agent-live],
 *     [data-metric-history]) bind once at load and must find their elements even in a hidden tab.
 *   - The page header (with Remote In) sits OUTSIDE the tabs; the flash sits ABOVE the tabs.
 *   - The persistent job/output panel sits OUTSIDE the tab panels so it survives tab switches.
 *   - All JS-built text uses textContent/createElement — never innerHTML with server-derived strings.
 *   - The active tab lives in the URL (?tab=…, strict allowlist) so a reload restores it.
 *
 * Lives in lib/ (like lib/inventory_view.php) so it is not a directly-fetchable template under public/.
 *
 * Phase 1.6 R2: the failed-job status vocabulary comes from the SHARED event model
 * (lib/activity_events.php) — the summary no longer whitelists a source by hand.
 */
declare(strict_types=1);

require_once __DIR__ . '/activity_events.php';
require_once __DIR__ . '/endpoint_view.php';

/**
 * PURE: build the device "work summary" chips shown above the Workspace tabs — what needs attention on
 * THIS device, each chip deep-linking to the tab that handles it. No database, network, filesystem, or
 * logging I/O; every input is injected (the page gathers via its existing reads), so the tests exercise
 * the same code path. Output is whitelisted — label/severity/tab/count only; no alert message bodies, job
 * payload/output, RustDesk fields, tokens, or IPs can leave through it.
 *
 * R2: the page feeds SHARED EVENTS (mp_event_from_alert / mp_event_from_job) — the same events the
 * Timeline renders from the same rows. Only the event 'severity'/'status' fields are read, so legacy
 * rows carrying those two safe fields remain accepted (the hermetic fixtures prove both).
 *
 * @param bool   $online     the existing agent_is_online(_with_presence) verdict.
 * @param array  $openAlerts alert events (mp_event_from_alert) — severity + status are the only fields read.
 * @param ?array $patch      the device's patch_status() row (pending_count/critical_count/reboot_pending), or null.
 * @param bool   $patchOn    whether update reporting is enabled (patch_enabled()).
 * @param array  $recentJobs job events (mp_event_from_job) — status is the only field read.
 * @return array chips: ['key','label','severity'(ok|info|warning|critical),'tab'(?string),'count'(?int)].
 */
function mp_workspace_summary(bool $online, array $openAlerts, ?array $patch, bool $patchOn, array $recentJobs): array
{
    $chips = [];
    $chips[] = ['key' => 'status', 'label' => $online ? 'Online' : 'Offline',
                'severity' => $online ? 'ok' : 'warning', 'tab' => null, 'count' => null];

    // Open/acked alerts → the Timeline tab (where the device's alert events are shown).
    $n = 0; $worst = 'info';
    foreach ($openAlerts as $al) {
        $st = (string)($al['status'] ?? 'open');
        if ($st === 'resolved') continue;
        $n++;
        $sev = (string)($al['severity'] ?? 'warning');
        if ($sev === 'critical') $worst = 'critical';
        elseif ($sev === 'warning' && $worst !== 'critical') $worst = 'warning';
    }
    if ($n > 0) {
        $chips[] = ['key' => 'alerts', 'label' => $n . ' open alert' . ($n === 1 ? '' : 's'),
                    'severity' => $worst === 'info' ? 'warning' : $worst, 'tab' => 'timeline', 'count' => $n];
    }

    // Updates → the Software tab. Mirrors render_agent_patch_state()'s established language.
    if ($patch !== null) {
        $pending  = (int)($patch['pending_count'] ?? 0);
        $critical = (int)($patch['critical_count'] ?? 0);
        $reboot   = (int)($patch['reboot_pending'] ?? 0);
        if ($critical > 0)      { $chips[] = ['key' => 'updates', 'label' => $critical . ' critical update' . ($critical === 1 ? '' : 's'), 'severity' => 'critical', 'tab' => 'software', 'count' => $critical]; }
        elseif ($pending > 0)   { $chips[] = ['key' => 'updates', 'label' => $pending . ' update' . ($pending === 1 ? '' : 's') . ' pending', 'severity' => 'warning', 'tab' => 'software', 'count' => $pending]; }
        elseif ($reboot === 1)  { $chips[] = ['key' => 'updates', 'label' => 'Restart needed to finish updates', 'severity' => 'warning', 'tab' => 'software', 'count' => null]; }
        else                    { $chips[] = ['key' => 'updates', 'label' => 'Updates: up to date', 'severity' => 'ok', 'tab' => 'software', 'count' => 0]; }
    } elseif ($patchOn) {
        $chips[] = ['key' => 'updates', 'label' => 'No update scan yet', 'severity' => 'info', 'tab' => 'software', 'count' => null];
    }

    // Recently failed jobs (within the injected recent rows) → the Console tab.
    $failed = 0;
    foreach ($recentJobs as $j) {
        if (in_array((string)($j['status'] ?? ''), MP_EVENT_JOB_FAILED, true)) $failed++;   // shared event-model vocabulary
    }
    if ($failed > 0) {
        $chips[] = ['key' => 'jobs', 'label' => $failed . ' failed job' . ($failed === 1 ? '' : 's') . ' recently',
                    'severity' => 'warning', 'tab' => 'console', 'count' => $failed];
    }

    // Honest quiet state: "found" (within what was read), never a health verdict — a failed read
    // upstream yields empty inputs, which this cannot distinguish from a genuinely quiet device.
    // Only warning/critical chips are ATTENTION; ok/info chips (up-to-date, no-scan-yet) are not.
    $attention = false;
    foreach ($chips as $c) {
        if ($c['key'] !== 'status' && in_array($c['severity'], ['warning', 'critical'], true)) { $attention = true; break; }
    }
    if (!$attention) {
        $chips[] = ['key' => 'quiet', 'label' => 'No open alerts or failed jobs found', 'severity' => 'info', 'tab' => null, 'count' => null];
    }
    return $chips;
}

/** Render the work-summary chips (server-rendered, above the tabs; links reuse the ?tab= allowlist). */
function mp_render_workspace_summary(int $agentId, array $chips): void
{
    $cls = ['critical' => 'tag tag-sev-critical', 'warning' => 'tag tag-sev-warning',
            'info' => 'tag tag-sev-info', 'ok' => 'tag tag-st-resolved'];
    ?><div class="stat-pills ws-summary" aria-label="Open work on this device"><?php
    foreach ($chips as $c) {
        $klass = $cls[$c['severity']] ?? 'tag';
        $label = (string)$c['label'];
        if (!empty($c['tab'])) {
            ?><a class="<?= e($klass) ?>" href="agent.php?id=<?= $agentId ?>&amp;tab=<?= e((string)$c['tab']) ?>"><?= e($label) ?></a><?php
        } else {
            ?><span class="<?= e($klass) ?>"><?= e($label) ?></span><?php
        }
        echo ' ';
    }
    ?></div><?php
}

function render_agent_workspace(array $ctx): void
{
    $id        = (int)$ctx['id'];
    $isAdmin   = (bool)$ctx['isAdmin'];
    $toolsOn   = (bool)$ctx['toolsOn'];
    $csrf      = (string)$ctx['csrf'];
    $active    = (string)$ctx['activeTab'];
    $C         = $ctx;   // the render closures

    // Actions/Console/Software/Scripts are Windows-execution surfaces and are not rendered for
    // macOS, Linux, or unknown devices. agent.php's POST allowlist is the authoritative boundary;
    // its tab allowlist is narrowed to match, so ?tab= cannot resurrect a panel.
    $windowsSurface = !empty($ctx['windowsSurface']);

    // Tab definitions (order = display order). Keys MUST match the agent.php allowlist.
    $tabs = $windowsSurface
        ? [
            'overview' => 'Overview',
            'performance' => 'Performance',
            'software' => 'Software & updates',
            'actions'  => 'Tools',
            'console'  => 'Commands',
            'scripts'  => 'Scripts',
            'timeline' => 'Activity',
            'details' => 'Device details',
        ]
        : ['overview' => 'Overview', 'timeline' => 'Timeline'];
    if (!isset($tabs[$active])) $active = 'overview';

    // ── Page header (outside tabs) — reuses the exact page-head closure (Remote In stays here). ──
    echo '<div class="ep-workspace ep-windows" data-ep-workspace data-agent-id="' . $id . '">';
    $C['pagehead']();
    // ── Flash (above tabs) — reuses the exact flash closure. ──
    $C['flash']();
    // ── Phase 5.1: device work summary (what needs attention here, deep-linked to the right tab). ──
    ?>
<div class="ws" data-ws>
  <div class="ws-tabs" role="tablist" aria-label="Device sections">
    <?php foreach ($tabs as $key => $label): $on = ($key === $active); ?>
      <button type="button" class="ws-tab<?= $on ? ' active' : '' ?>" role="tab"
              id="ws-tab-<?= $key ?>" data-ws-tab="<?= $key ?>"
              tabindex="<?= $on ? '0' : '-1' ?>" aria-selected="<?= $on ? 'true' : 'false' ?>" aria-controls="ws-panel-<?= $key ?>"><?= e($label) ?></button>
    <?php endforeach; ?>
  </div>

  <?php // ── OVERVIEW ── ?>
  <div class="ws-panel<?= $active === 'overview' ? ' active' : '' ?>" id="ws-panel-overview"
       role="tabpanel" aria-labelledby="ws-tab-overview" data-ws-panel="overview">
    <section class="ep-section"><h2>Needs attention</h2><div class="ep-attention">
    <?php foreach (($ctx['summary'] ?? []) as $item):
        if (in_array($item['key'], ['status','quiet'], true)) continue;
        if (($item['severity'] ?? '') === 'ok') continue;
        $detail = ['alerts'=>'Review the readings and rules behind these monitoring alerts.', 'updates'=>'Check the update list before choosing what to install.', 'jobs'=>'Review the result before retrying an action.'][$item['key']] ?? '';
        $label = ['alerts'=>'View alerts','updates'=>'Review updates','jobs'=>'View results'][$item['key']] ?? 'View details';
        mp_endpoint_attention($item['key']==='updates'?'updates':($item['key']==='alerts'?'alerts':'warning'),$item['label'],$detail,$label,'agent.php?id='.$id.'&tab='.$item['tab']);
    endforeach; ?>
    <?php foreach (($ctx['summary'] ?? []) as $item) if ($item['key']==='quiet'): ?><p class="ep-quiet"><?= mp_endpoint_icon('check') ?><?= e($item['label']) ?></p><?php endif; ?>
    </div></section>
    <?php $C['live'](); ?>
    <?php if ($windowsSurface): ?><section class="ep-section"><div class="ep-section-head"><h2>Recent activity</h2><a href="agent.php?id=<?= $id ?>&amp;tab=timeline" data-ep-tab="timeline">View all activity</a></div>
      <div class="ep-table-scroll"><table class="ep-table"><thead><tr><th scope="col">Action</th><th scope="col">Result</th><th scope="col">Requested</th></tr></thead><tbody>
      <?php foreach (($ctx['recentJobs']??[]) as $job): $state=mp_endpoint_status($job); ?><tr><td><a href="agent.php?id=<?= $id ?>&amp;tab=console" data-ep-tab="console"><?= e(mp_job_type_label((string)($job['job_type']??''))) ?></a></td><td><span class="ep-status ep-status-<?= e($state[1]) ?>"><?= e($state[0]) ?></span></td><td><?= mp_endpoint_time($job['created_at']??null) ?></td></tr><?php endforeach; ?>
      <?php if (empty($ctx['recentJobs'])): ?><tr><td colspan="3" class="ep-muted">No checks or actions have been requested for this device yet.</td></tr><?php endif; ?>
      </tbody></table></div></section>
    <?php else: $C['system'](); $C['inventory'](); $C['archive'](); endif; ?>
  </div>

  <?php if ($windowsSurface): // Windows-only panels ?>
  <div class="ws-panel<?= $active === 'performance' ? ' active' : '' ?>" id="ws-panel-performance" role="tabpanel" aria-labelledby="ws-tab-performance" data-ws-panel="performance">
    <?php $C['perf'](); ?>
  </div>
  <div class="ws-panel<?= $active === 'details' ? ' active' : '' ?>" id="ws-panel-details" role="tabpanel" aria-labelledby="ws-tab-details" data-ws-panel="details">
    <?php $C['system'](); $C['inventory'](); ?><details class="ep-disclosure"><summary>Remove this device</summary><?php $C['archive'](); ?></details>
  </div>
  <?php // ── ACTIONS (Governed Quick Actions; same tools.enabled behavior) ── ?>
  <div class="ws-panel<?= $active === 'actions' ? ' active' : '' ?>" id="ws-panel-actions"
       role="tabpanel" aria-labelledby="ws-tab-actions" data-ws-panel="actions">
    <?php if ($toolsOn): $C['quickactions'](); else: ?>
      <section class="card"><h3>Quick actions</h3>
        <p class="muted small">Device tools have not been enabled for this workspace. Contact your Milepost administrator to set them up.</p>
      </section>
    <?php endif; ?>
    <?php // Bitdefender deployment (Phase 2D): its own gates, independent of tools.enabled. ?>
    <?php if (isset($C['bitdefender'])) $C['bitdefender'](); ?>
  </div>

  <?php // ── CONSOLE (raw command form is admin-only inside runcmd; techs see only Recent commands) ── ?>
  <div class="ws-panel<?= $active === 'console' ? ' active' : '' ?>" id="ws-panel-console"
       role="tabpanel" aria-labelledby="ws-tab-console" data-ws-panel="console">
    <?php $C['runcmd'](); ?>
    <?php if (!$isAdmin): ?>
      <section class="card"><h3>Run a command</h3>
        <p class="muted small">An administrator is needed to run a command. Available checks and repairs are in <b>Tools</b>.</p>
      </section>
    <?php endif; ?>
    <?php // Phase 5.2: Live Terminal card — present only when terminal.enabled (DEFAULT OFF) and admin.
    if (!empty($C['terminal']) && is_callable($C['terminal'])) { $C['terminal'](); } ?>
    <?php $C['recent'](); ?>
  </div>

  <?php // ── SOFTWARE (Patch status + Third-party apps; render_inventory stays on Overview) ── ?>
  <div class="ws-panel<?= $active === 'software' ? ' active' : '' ?>" id="ws-panel-software"
       role="tabpanel" aria-labelledby="ws-tab-software" data-ws-panel="software">
    <?php $C['patch'](); $C['winget'](); if (isset($C['softwareInventory'])) $C['softwareInventory'](); ?>
    <?php // Phase 6.2a: "Security posture" evidence section — DEFAULT-OFF (vuln.enabled); the
    // closure itself gates on cfg() and renders nothing while off. ?>
    <?php if (!empty($C['vuln']) && is_callable($C['vuln'])) { $C['vuln'](); } ?>
  </div>

  <?php // ── SCRIPTS (saved-script run is admin-only; techs see a notice) ── ?>
  <div class="ws-panel<?= $active === 'scripts' ? ' active' : '' ?>" id="ws-panel-scripts"
       role="tabpanel" aria-labelledby="ws-tab-scripts" data-ws-panel="scripts">
    <?php if ($isAdmin): $C['runscript'](); else: ?>
      <section class="card"><h3>Run saved script</h3>
        <p class="muted small">Running saved scripts on a device is admin-only.
          View the library under <a href="automation.php">Automation</a>.</p>
      </section>
    <?php endif; ?>
  </div>
  <?php endif; /* Windows-only panels */ ?>

  <?php // ── TIMELINE (read-only feed from agent_timeline.php; lazy-loads on first activation) ── ?>
  <div class="ws-panel<?= $active === 'timeline' ? ' active' : '' ?>" id="ws-panel-timeline"
       role="tabpanel" aria-labelledby="ws-tab-timeline" data-ws-panel="timeline">
    <section class="card">
      <div class="card-head"><h3>Activity</h3>
        <button type="button" class="btn-sm btn-ghost" data-tl-refresh>Refresh</button></div>
      <p class="muted small">Checks, updates, alerts, repairs, and administrator actions for this device.</p>
      <div class="ws-timeline" data-timeline="<?= $id ?>">
        <ol class="ws-tl-list" data-tl-list></ol>
        <p class="muted small" data-tl-status>Loading…</p>
        <div class="ws-tl-foot"><button type="button" class="btn-sm btn-ghost" data-tl-more hidden>Load more</button></div>
      </div>
    </section>
  </div>
</div>

<?php // ── Persistent job/output panel (OUTSIDE the tab panels; survives tab switches) ── ?>
<section class="card qa-panel" id="qa-output-card" hidden>
  <div class="card-head">
    <h3 id="qa-out-title">Live output</h3>
    <button type="button" class="btn-sm btn-ghost" id="qa-panel-hide">Hide</button>
  </div>
  <pre id="qa-output" class="mp-code"></pre>
</section>
<footer class="ep-footer"><span>Milepost agent <?= e((string)($ctx['agentVersion']??'—')) ?></span><span>Choose a section above to inspect or manage this device.</span></footer>
</div>
<script src="assets/js/endpoint.js?v=<?= MP_ASSET_VER ?>" defer></script>

<script>
/* Phase 5 Tier B — Technician Workspace controller (vanilla JS; textContent/createElement only). */
(function () {
  'use strict';
  var AGENT = <?= (int)$id ?>;
  var CSRF  = <?= json_encode($csrf) ?>;
  var TABS  = ['overview','actions','console','software','scripts','timeline','performance','details'];

  function el(tag, cls, txt) { var n = document.createElement(tag); if (cls) n.className = cls;
    if (txt !== undefined && txt !== null) n.textContent = txt; return n; }

  /* ── Tabs: switch active panel + button, persist to URL (?tab=…) so reload restores it. ── */
  var wrap = document.querySelector('[data-ws]');
  var tabBtns = wrap ? wrap.querySelectorAll('[data-ws-tab]') : [];
  var panels  = wrap ? wrap.querySelectorAll('[data-ws-panel]') : [];
  function activate(key, push) {
    if (TABS.indexOf(key) === -1) key = 'overview';
    for (var i = 0; i < tabBtns.length; i++) {
      var on = tabBtns[i].getAttribute('data-ws-tab') === key;
      tabBtns[i].classList.toggle('active', on);
      tabBtns[i].setAttribute('aria-selected', on ? 'true' : 'false');
      tabBtns[i].tabIndex = on ? 0 : -1;
    }
    for (var j = 0; j < panels.length; j++) {
      panels[j].classList.toggle('active', panels[j].getAttribute('data-ws-panel') === key);
    }
    if (push) {
      try { var u = new URL(window.location.href); u.searchParams.set('id', AGENT); u.searchParams.set('tab', key);
            window.history.replaceState(null, '', u.toString()); } catch (e) {}
    }
    if (key === 'timeline') timelineInit();
  }
  for (var t = 0; t < tabBtns.length; t++) {
    tabBtns[t].addEventListener('click', function (ev) { activate(ev.currentTarget.getAttribute('data-ws-tab'), true); });
    tabBtns[t].addEventListener('keydown', function (ev) {
      var index = Array.prototype.indexOf.call(tabBtns, ev.currentTarget), next = index;
      if (ev.key === 'ArrowRight') next = (index + 1) % tabBtns.length;
      else if (ev.key === 'ArrowLeft') next = (index + tabBtns.length - 1) % tabBtns.length;
      else if (ev.key === 'Home') next = 0;
      else if (ev.key === 'End') next = tabBtns.length - 1;
      else return;
      ev.preventDefault(); tabBtns[next].focus(); activate(tabBtns[next].getAttribute('data-ws-tab'), true);
    });
  }
  document.querySelectorAll('[data-ep-tab]').forEach(function(link) { link.addEventListener('click', function(ev) { ev.preventDefault(); activate(link.dataset.epTab,true); }); });

  /* Inject a hidden {tab} into every agent.php POST form so the PRG redirect returns to this tab.
     (Quick Actions use tools_action.php via fetch and are unaffected; archive redirects to index.php
     and ignores tab.) Keeps the frozen card closures untouched. */
  for (var p = 0; p < panels.length; p++) {
    var pk = panels[p].getAttribute('data-ws-panel');
    var forms = panels[p].querySelectorAll('form');
    for (var f = 0; f < forms.length; f++) {
      if (forms[f].querySelector('input[name="tab"]')) continue;
      var hid = document.createElement('input'); hid.type = 'hidden'; hid.name = 'tab'; hid.value = pk;
      forms[f].appendChild(hid);
    }
  }

  /* ── Persistent job/output panel (shared by Quick Actions + Timeline "view output"). ── */
  var outCard = document.getElementById('qa-output-card');
  var outPre  = document.getElementById('qa-output');
  var outTitle= document.getElementById('qa-out-title');
  var hideBtn = document.getElementById('qa-panel-hide');
  var activeJob = null, timer = null, attempts = 0;
  var POLL_MAX = 80;            // hard cap: stop polling a stuck/queued job (~ a few minutes)
  if (hideBtn) hideBtn.addEventListener('click', function () { if (outCard) outCard.hidden = true;
    if (timer) { clearTimeout(timer); timer = null; } activeJob = null; });
  // Renders into the panel. Deliberately does NOT scroll — see revealOutput().
  function showOutput(title, text, isErr) {
    if (!outCard) return;
    outCard.hidden = false;
    outTitle.textContent = title || 'Live output';
    outPre.textContent = text;
    outPre.className = 'mp-code' + (isErr ? ' qa-err' : '');
  }
  // Scrolling the page belongs ONLY to a click the operator just made. showOutput() runs on every poll
  // tick, and watchLatest() auto-opens an already-running job on page load — so scrolling inside
  // showOutput() dragged the page to the output card on arrival and then again every 1.5–6s for the
  // whole life of that job, fighting anyone trying to read the rest of the device page. `reveal` is
  // therefore opt-in per call site: true for a Quick Action / Timeline click, false for the page-load
  // auto-resume. Never scroll from a poll update.
  function revealOutput() { try { if (outCard) outCard.scrollIntoView({ block: 'nearest' }); } catch (e) {} }
  function watch(jobId, title, reveal) { activeJob = jobId; attempts = 0; if (timer) clearTimeout(timer);
    showOutput(title, 'Running…', false); if (reveal) revealOutput(); pollJob(title); }
  function pollJob(title) {
    var jobId = activeJob;   // the job this poll belongs to; guards a late response after Hide / a job switch
    if (!jobId) return;
    attempts++;
    fetch('agent_jobs.php?id=' + AGENT + '&job=' + jobId, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (activeJob !== jobId) return;   // Hidden, or the user switched watched jobs mid-flight — drop this response.
        if (d.ok && d.job) {
          var j = d.job;
          showOutput(title || j.action_name || j.job_type, j.output || (j.running ? 'Running…' : '(no output)'), j.status === 'error');
          if (j.running) {
            if (attempts >= POLL_MAX) { showOutput(title || j.job_type,
              (j.output ? j.output + '\n\n' : '') + '… still running — reopen this device later to see the result.', false);
              activeJob = null; return; }
            var delay = Math.min(1500 + attempts * 250, 6000);   // backoff so a queued/offline job never hammers
            timer = setTimeout(function () { pollJob(title); }, delay); return;
          }
        }
        activeJob = null;
      })
      .catch(function () {
        if (activeJob !== jobId) return;   // stale poll for a hidden/replaced job — leave the current watch alone
        if (attempts < POLL_MAX) { timer = setTimeout(function () { pollJob(title); }, 3000); }
        else activeJob = null;
      });
  }

  /* ── Governed Quick Actions (Actions tab) — same contract as classic; only present when tools on. ── */
  var qaWrap = document.getElementById('qa-actions');
  var RISK = { read: 'tag-sev-info', standard: 'tag-sev-info', elevated: 'tag-sev-warning', destructive: 'tag-sev-critical' };
  function loadCatalog() {
    if (!qaWrap) return;
    fetch('tools_data.php', { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        qaWrap.textContent = '';
        if (!d.ok || !d.enabled || !(d.actions || []).length) {
          qaWrap.appendChild(el('p', 'muted small', d.enabled === false ? 'Quick Actions are turned off.' : 'No quick actions available for your role.'));
          return;
        }
        for (var i = 0; i < d.actions.length; i++) qaWrap.appendChild(actionRow(d.actions[i]));
      }).catch(function () { qaWrap.textContent = 'Tools could not be loaded. Refresh this page to try again.'; });
  }
  function actionRow(a) {
    var wrapEl = el('details', 'qa-item'), head = el('summary', 'qa-head');
    var btn = el('button', 'btn-sm ' + (a.tier === 'read' ? 'btn-ghost' : 'btn-primary'), a.display_name);
    btn.type = 'button';
    var inputs = {}, pbox = el('div', 'qa-params');
    (a.params || []).forEach(function (pm) {
      var lab = el('label', 'qa-param', pm.label + ' '), inp;
      if (pm.enum) { inp = el('select'); pm.enum.forEach(function (o) { var op = el('option', null, o); op.value = o; inp.appendChild(op); }); }
      else { inp = el('input'); inp.type = (pm.type === 'integer' || pm.type === 'number') ? 'number' : 'text'; }
      lab.appendChild(inp); pbox.appendChild(lab); inputs[pm.name] = inp;
    });
    btn.addEventListener('click', function () { runAction(a, inputs, btn); });
    head.appendChild(el('strong', null, a.display_name));
    head.appendChild(el('span', 'tag ' + (RISK[a.tier] || 'tag-sev-info'), {read:'Checks only',standard:'Changes this device',elevated:'Administrator action',destructive:'May interrupt work'}[a.tier] || 'Review before running'));
    if (a.description) head.appendChild(el('span', 'muted small', a.description));
    wrapEl.appendChild(head);
    if ((a.params || []).length) wrapEl.appendChild(pbox);
    btn.textContent = a.tier === 'read' ? 'Run check' : 'Run reviewed action';
    wrapEl.appendChild(btn);
    return wrapEl;
  }
  function runAction(a, inputs, btn) {
    if (a.requires_confirm && !confirm('Run "' + a.display_name + '" on this device now?')) return;
    var params = {}; for (var k in inputs) params[k] = inputs[k].value;
    btn.disabled = true; showOutput(a.display_name, 'Sending…', false); revealOutput();
    fetch('tools_action.php', {
      method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, credentials: 'same-origin',
      body: new URLSearchParams({ csrf: CSRF, action: 'run', action_id: a.id, agent_id: AGENT,
        confirm: a.requires_confirm ? '1' : '0', params: JSON.stringify(params) })
    }).then(function (r) { return r.json(); })
      .then(function (d) { btn.disabled = false;
        if (d && d.ok) watch(d.job_id, a.display_name, true);   // operator clicked Run — bring it into view
        else showOutput(a.display_name, (d && d.error) ? d.error : 'Action failed.', true); })
      .catch(function () { btn.disabled = false; showOutput(a.display_name, 'Network error.', true); });
  }
  function watchLatest() {
    fetch('agent_jobs.php?id=' + AGENT, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (d.ok && (d.jobs || []).length) {
          var j = d.jobs[0];
          // Phase 5.2: when the Live Terminal card is present it OWNS powershell/cmd jobs — don't also
          // auto-open the shared Quick-Actions output panel for the same job (avoids two watchers/displays).
          var termOwns = document.getElementById('term-card') && (j.job_type === 'powershell' || j.job_type === 'cmd');
          // Page-load auto-resume: show the running job, but NEVER move the page under the operator.
          if (j.running && !termOwns) watch(j.id, j.action_name || j.job_type, false);
        }
      })
      .catch(function () {});
  }
  loadCatalog();
  watchLatest();

  /* ── Timeline (read-only; lazy-loads on first activation; cursor pagination). ── */
  var tlBox = document.querySelector('[data-timeline]');
  var tlList = tlBox ? tlBox.querySelector('[data-tl-list]') : null;
  var tlStatus = tlBox ? tlBox.querySelector('[data-tl-status]') : null;
  var tlMore = tlBox ? tlBox.querySelector('[data-tl-more]') : null;
  var tlRefreshBtn = document.querySelector('[data-tl-refresh]');
  var tlNext = null, tlLoading = false, tlInited = false;
  var ICON = { job: '⚙', action: '⚡', alert: '⚠', automation: '🩹', update: '⬆', remote: '🖥',
               enroll: '＋', archive: '🗄', denied: '⛔', audit: '•' };
  var SEV = { critical: 'tag-sev-critical', warning: 'tag-sev-warning', ok: 'tag-done', info: 'tag-sev-info' };
  function humanAge(sec) { sec = Math.max(0, Math.floor(sec));
    if (sec < 60) return sec + 's ago'; if (sec < 3600) return Math.floor(sec / 60) + 'm ago';
    if (sec < 86400) return Math.floor(sec / 3600) + 'h ago'; return Math.floor(sec / 86400) + 'd ago'; }
  function tlRow(ev) {
    var li = el('li', 'ws-tl-item');
    var ic = el('span', 'ws-tl-icon', ICON[ev.icon] || ICON[ev.source] || '•'); li.appendChild(ic);
    var body = el('div', 'ws-tl-body');
    var line = el('div', 'ws-tl-title');
    line.appendChild(el('span', 'ws-tl-name', ev.title || ''));
    if (ev.severity && SEV[ev.severity]) line.appendChild(el('span', 'tag ' + SEV[ev.severity], ev.status || ev.severity));
    body.appendChild(line);
    if (ev.detail) body.appendChild(el('div', 'ws-tl-detail muted small', ev.detail));
    var meta = el('div', 'ws-tl-meta muted small');
    var when = ev.epoch ? humanAge(Math.floor(Date.now() / 1000) - ev.epoch) : (ev.ts || '');
    meta.appendChild(el('span', null, when));
    if (ev.actor) { meta.appendChild(el('span', 'ws-tl-dot', '·')); meta.appendChild(el('span', null, ev.actor)); }
    if (ev.job_id) {
      meta.appendChild(el('span', 'ws-tl-dot', '·'));
      var vb = el('button', 'ws-tl-link', 'view output'); vb.type = 'button';
      (function (jid, ttl) { vb.addEventListener('click', function () { watch(jid, ttl, true); }); })(ev.job_id, ev.title);
      meta.appendChild(vb);
    }
    body.appendChild(meta);
    li.appendChild(body);
    return li;
  }
  function timelineLoad(reset) {
    if (!tlBox || tlLoading) return;
    tlLoading = true;
    if (tlStatus) tlStatus.textContent = 'Loading…';
    var url = 'agent_timeline.php?id=' + AGENT + (!reset && tlNext ? '&before=' + encodeURIComponent(tlNext) : '');
    fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        tlLoading = false;
        if (!d || !d.ok) { if (tlStatus) tlStatus.textContent = 'Could not load activity.'; return; }
        if (reset) tlList.textContent = '';
        (d.events || []).forEach(function (ev) { tlList.appendChild(tlRow(ev)); });
        tlNext = d.next_before || null;
        if (tlMore) tlMore.hidden = !d.has_more;
        if (tlStatus) tlStatus.textContent = tlList.children.length ? '' : 'No recent activity for this device.';
      })
      .catch(function () { tlLoading = false; if (tlStatus) tlStatus.textContent = 'Could not load activity.'; });
  }
  function timelineInit() { if (tlInited) return; tlInited = true; timelineLoad(true); }
  if (tlMore) tlMore.addEventListener('click', function () { timelineLoad(false); });
  if (tlRefreshBtn) tlRefreshBtn.addEventListener('click', function () { tlNext = null; timelineLoad(true); });

  // If the workspace loads directly on the Timeline tab (?tab=timeline), fetch immediately.
  var initActive = wrap ? (wrap.querySelector('.ws-tab.active') || {}) : {};
  if (initActive.getAttribute && initActive.getAttribute('data-ws-tab') === 'timeline') timelineInit();
})();
</script>
<?php
}
