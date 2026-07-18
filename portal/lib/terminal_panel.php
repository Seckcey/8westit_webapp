<?php
/**
 * Milepost — Phase 5.2: Live Background Terminal (device Console tab).
 *
 * A sequential command console over the EXISTING job transport — NOT a streamed shell, NOT a second
 * execution engine, and NOT a new source of truth. Every command a technician submits becomes a standard
 * `powershell`/`cmd` row in the `jobs` table (the portal's canonical idempotency source), delivered
 * real-time-first with the same poll fallback the rest of the portal uses, executed by the agent's existing
 * job loop, and read back through the existing agent_jobs.php JSON. Closing the terminal closes the VIEW
 * only: the transport has no remote-cancel, and this UI never pretends otherwise.
 *
 * SAFETY MODEL:
 *   - DEFAULT-OFF release switch: `terminal.enabled` in config.php (terminal_enabled(); missing block/key or
 *     a malformed value = OFF, fail-closed). Flipping it ON is a release and needs Mary + Frankie approval.
 *   - Admin-only, exactly like the existing raw-command form (agent.php queue_job): enforced server-side in
 *     terminal_action.php, not just hidden in the UI.
 *   - Honest lifecycle: states shown come only from real evidence — the job row's status
 *     (queued/running/done/error/expired), the delivery route (realtime/poll), and observed fetch failures
 *     ("connection lost"). Output arrives once, at completion (capped at 1 MB at ingest); the panel refreshes
 *     it by bounded polling and says so — it never claims to stream.
 *   - No secrets in logs: the audit trail records type/route/job id only. mp_terminal_audit_detail() cannot
 *     even receive the command text (see its signature), and nothing here calls error_log().
 *   - Output is rendered with textContent only and clipped client-side (tail) so a chatty agent cannot
 *     exhaust the browser; the full stored output remains available in Recent commands.
 *
 * This file is standalone-loadable (no top-level requires): the rt_* / db() / cfg() / e() helpers are
 * resolved at CALL time by the pages that include it, so the hermetic test can require it (plus bootstrap)
 * in a private fixture.
 */
declare(strict_types=1);

/** Max characters of command text accepted per submission (well under the MEDIUMTEXT payload column). */
if (!defined('MP_TERMINAL_MAX_COMMAND_CHARS')) define('MP_TERMINAL_MAX_COMMAND_CHARS', 16000);

/**
 * Phase 5.2 release switch — DEFAULT OFF. A missing config block/key, or a malformed non-array value,
 * is OFF (fail-closed, like every other advanced-subsystem switch). Flipping it on is a release.
 * $t is injectable for tests; null reads cfg('terminal').
 */
function terminal_enabled(?array $t = null): bool
{
    if ($t === null) {
        $c = cfg('terminal', []);
        $t = is_array($c) ? $c : [];
    }
    return !empty($t['enabled']);
}

/** PURE: validate a terminal submission. Only interactive shells — never restart/message/installer types. */
function mp_terminal_validate(string $type, string $payload): array
{
    if (!in_array($type, ['powershell', 'cmd'], true)) {
        return ['ok' => false, 'error' => 'Pick PowerShell or CMD.'];
    }
    if (trim($payload) === '') {
        return ['ok' => false, 'error' => 'Nothing to run — the command was empty.'];
    }
    if (strlen($payload) > MP_TERMINAL_MAX_COMMAND_CHARS) {
        return ['ok' => false, 'error' => 'Command too long (' . number_format(MP_TERMINAL_MAX_COMMAND_CHARS) . ' character limit).'];
    }
    return ['ok' => true];
}

/**
 * PURE: the audit detail line for a terminal run. BY CONSTRUCTION it cannot contain the command text or any
 * output — the function does not accept them. Never widen this signature.
 */
function mp_terminal_audit_detail(string $type, string $via, int $jobId): string
{
    $type = in_array($type, ['powershell', 'cmd'], true) ? $type : 'powershell';
    $via  = $via === 'realtime' ? 'realtime' : 'poll';
    return 'type=' . $type . ' via=' . $via . ' job=' . $jobId;
}

/**
 * Mint one terminal command as a standard job — real-time-first with poll fallback. This mirrors the
 * authoritative queue_job pattern in agent.php (and tools.php tool_invoke): mint the row pre-claimed
 * (status='running', delivered_via='realtime') so the poller can't double-grab it, push over the RT channel,
 * and on non-delivery demote it back to the polling queue. The `AND status='running'` guard on the demotion
 * is load-bearing: a job that completed between dispatch and fallback must never be reverted (it would run
 * twice). Third inline copy of this pattern (agent.php, tools.php, here) — factoring a shared helper is
 * tracked follow-up work, deliberately not done in this sprint to keep the two live paths untouched.
 */
function mp_terminal_enqueue(int $agentId, int $userId, string $type, string $payload): array
{
    $delivered = false;
    $via = 'poll';
    $jobId = 0;
    if (rt_enabled() && rt_agent_online($agentId)) {
        $ins = db()->prepare(
            'INSERT INTO jobs (agent_id, created_by, job_type, payload, status, queued_at, picked_at, delivered_via)
             VALUES (?,?,?,?,\'running\',NOW(),NOW(),\'realtime\')'
        );
        $ins->execute([$agentId, $userId, $type, $payload]);
        $jobId = (int)db()->lastInsertId();

        $res = rt_dispatch_command($agentId, $jobId, $type, $payload);
        if (!empty($res['delivered'])) {
            $delivered = true;
            $via = 'realtime';
        } else {
            // Backend up but the agent socket dropped: demote to polling. Guarded so a completed job is never reverted.
            db()->prepare(
                'UPDATE jobs SET status=\'queued\', picked_at=NULL, delivered_via=\'poll\'
                  WHERE id=? AND status=\'running\''
            )->execute([$jobId]);
            $delivered = true;
            $via = 'poll';
        }
    }
    if (!$delivered) {
        $ins = db()->prepare('INSERT INTO jobs (agent_id, created_by, job_type, payload) VALUES (?,?,?,?)');
        $ins->execute([$agentId, $userId, $type, $payload]);
        $jobId = (int)db()->lastInsertId();
    }
    return ['job_id' => $jobId, 'via' => $via];
}

/**
 * Render the Live Terminal card (device Console tab, Workspace mode). Server-rendered shell; the session
 * area is revealed by an EXPLICIT "Start terminal" click — nothing polls until then, and Close stops all
 * timers. The page passes: id, csrf, online (bool), heartbeat (secs), device (safe display name).
 */
function render_terminal_panel(array $ctx): void
{
    $id        = (int)$ctx['id'];
    $csrf      = (string)$ctx['csrf'];
    $online    = !empty($ctx['online']);
    $heartbeat = max(30, (int)($ctx['heartbeat'] ?? 60));
    $device    = (string)($ctx['device'] ?? '');
    ?>
<section class="card" id="term-card">
  <div class="card-head">
    <h3>Live terminal</h3>
    <button type="button" class="btn-sm btn-primary" id="term-start">Start terminal</button>
  </div>
  <p class="muted small">
    Runs commands on <b><?= e($device) ?></b> through the standard job queue and refreshes the result every
    few seconds — an honest background terminal, not a streamed shell.
    <span class="dot <?= $online ? 'dot-on' : 'dot-off' ?>"></span><?= $online ? 'Online now.' : 'Offline — a command will queue and run when the device next checks in (about every ' . (int)$heartbeat . 's).' ?>
  </p>
  <div id="term-session" hidden>
    <div class="term-out" id="term-out" aria-live="polite" aria-label="Terminal output"></div>
    <div class="term-row">
      <select id="term-shell" aria-label="Shell">
        <option value="powershell">PS&gt;</option>
        <option value="cmd">CMD&gt;</option>
      </select>
      <input type="text" id="term-input" class="term-input" autocomplete="off" spellcheck="false"
             placeholder="Type a command — Enter to run, ↑/↓ for history" aria-label="Command">
      <button type="button" class="btn-sm btn-primary" id="term-run">Run</button>
      <button type="button" class="btn-sm btn-ghost" id="term-close">Close</button>
    </div>
    <p class="muted small" id="term-status"></p>
    <p class="muted small">Closing stops this view only — a queued or running command still runs on the
      device; the transport has no remote cancel. Earlier results stay in Recent commands below.</p>
  </div>
</section>
<script>
/* Phase 5.2 — Live Terminal controller (vanilla JS; textContent/createElement only; fetches ONLY
   terminal_action.php + agent_jobs.php). Nothing polls until the technician clicks Start. */
(function () {
  'use strict';
  var AGENT = <?= (int)$id ?>;
  var CSRF = <?= json_encode($csrf) ?>;
  var HEARTBEAT = <?= (int)$heartbeat ?>;
  var POLL_MAX = 80;            // same bound as the workspace job watcher
  var OUT_CLIP = 100000;        // rendered-output tail per command (full output stays in Recent commands)
  var MAX_BLOCKS = 30;          // rendered command blocks kept in the DOM
  var RESTORE_N = 8;            // prior commands restored on start/reload

  var card = document.getElementById('term-card');
  if (!card) return;
  var startBtn = document.getElementById('term-start');
  var session = document.getElementById('term-session');
  var out = document.getElementById('term-out');
  var shell = document.getElementById('term-shell');
  var input = document.getElementById('term-input');
  var runBtn = document.getElementById('term-run');
  var closeBtn = document.getElementById('term-close');
  var statusLine = document.getElementById('term-status');

  var started = false, busy = false, timer = null, attempts = 0, watchedJob = null;
  var gen = 0;                 // session generation — every start()/close() bumps it so an in-flight
                              // response from a prior (closed) session can never mutate a reopened one.
  var HIST_MAX = 200;         // bound the in-memory ↑/↓ history so a long session can't grow unbounded
  var hist = [], histIdx = -1;

  function el(tag, cls, txt) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (txt !== undefined && txt !== null) n.textContent = txt;
    return n;
  }
  function setStatus(msg) { if (statusLine) statusLine.textContent = msg || ''; }
  function setBusy(b) {
    busy = b;
    input.disabled = b; runBtn.disabled = b; shell.disabled = b;
    if (!b) { try { input.focus(); } catch (e) {} }
  }
  function clipText(s) {
    s = String(s == null ? '' : s);
    if (s.length > OUT_CLIP) {
      return '…[view truncated — the full output is in Recent commands]\n' + s.slice(-OUT_CLIP);
    }
    return s;
  }
  function promptFor(type) { return type === 'cmd' ? 'CMD>' : 'PS>'; }
  function statusTag(status, running) {
    var known = { queued: 1, running: 1, done: 1, error: 1, expired: 1 };
    var cls = known[status] ? ('tag tag-' + status) : 'tag';
    return el('span', cls, running ? (status === 'queued' ? 'queued' : 'running') : status);
  }

  /** Append one command block. spec: {type, cmd|null, at, status, running, output, exit} */
  function addBlock(spec) {
    while (out.children.length >= MAX_BLOCKS) out.removeChild(out.firstChild);
    var b = el('div', 'term-block');
    var head = el('div', 'term-meta');
    head.appendChild(el('span', 'term-prompt', promptFor(spec.type)));
    head.appendChild(el('span', 'term-cmd', spec.cmd !== null ? spec.cmd : '(earlier command — result below)'));
    b.appendChild(head);
    var meta = el('div', 'term-meta muted small');
    meta.appendChild(el('span', null, spec.at || ''));
    var tag = statusTag(spec.status, !!spec.running);
    meta.appendChild(el('span', null, ' '));
    meta.appendChild(tag);
    var exitSpan = el('span', 'muted small', spec.exit !== null && spec.exit !== undefined ? (' exit ' + spec.exit) : '');
    meta.appendChild(exitSpan);
    b.appendChild(meta);
    var pre = el('pre', 'term-text', spec.output ? clipText(spec.output) : (spec.running ? '' : '(no output)'));
    b.appendChild(pre);
    out.appendChild(b);
    out.scrollTop = out.scrollHeight;
    return { root: b, tag: tag, pre: pre, exitSpan: exitSpan, meta: meta };
  }
  function finishBlock(block, j) {
    var done = statusTag(j.status, false);
    block.tag.replaceWith(done);
    block.tag = done;
    block.pre.textContent = clipText(j.output || '') || '(no output)';
    block.exitSpan.textContent = (j.exit_code !== null && j.exit_code !== undefined) ? (' exit ' + j.exit_code) : '';
    out.scrollTop = out.scrollHeight;
  }

  function stopTimer() { if (timer) { clearTimeout(timer); timer = null; } }

  /** Bounded result polling for one job (the workspace watcher's cadence: 1.5s → 6s backoff, hard cap). */
  function poll(jobId, block, g) {
    watchedJob = jobId;
    attempts++;
    fetch('agent_jobs.php?id=' + AGENT + '&job=' + jobId, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (watchedJob !== jobId || !started || g !== gen) return;   // closed/superseded/stale — drop it
        if (!d || !d.ok || !d.job) {
          setStatus('This device is no longer available (removed or archived).');
          setBusy(false);
          return;
        }
        var j = d.job;
        if (j.running) {
          var fresh = statusTag(j.status, true);
          block.tag.replaceWith(fresh); block.tag = fresh;
          if (attempts >= POLL_MAX) {
            setStatus('Still running — this view stopped checking. The result will appear in Recent commands.');
            setBusy(false);
            return;
          }
          setStatus(j.status === 'queued'
            ? ('Queued — the device runs it at its next check-in (about every ' + HEARTBEAT + 's).')
            : 'Running — checking for the result every few seconds…');
          timer = setTimeout(function () { poll(jobId, block, g); }, Math.min(1500 + attempts * 250, 6000));
          return;
        }
        finishBlock(block, j);
        setStatus(j.status === 'expired'
          ? 'Expired — the device started it but never reported a result (15-minute limit).'
          : '');
        setBusy(false);
      })
      .catch(function () {
        if (watchedJob !== jobId || !started || g !== gen) return;
        if (attempts < POLL_MAX) {
          setStatus('Connection lost — retrying…');
          timer = setTimeout(function () { poll(jobId, block, g); }, 3000);
        } else {
          setStatus('Disconnected — reload the page to resume. Completed output stays in Recent commands.');
          setBusy(false);
        }
      });
  }

  function submit() {
    if (busy || !started) return;
    var cmd = input.value;
    if (!cmd || !cmd.trim()) return;
    var type = shell.value === 'cmd' ? 'cmd' : 'powershell';
    var myGen = gen;            // bind this submit to the current session
    setBusy(true);
    setStatus('Sending…');
    var block = addBlock({ type: type, cmd: cmd, at: new Date().toUTCString().slice(17, 25) + ' UTC', status: 'queued', running: true, output: '', exit: null });
    fetch('terminal_action.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      credentials: 'same-origin',
      body: new URLSearchParams({ csrf: CSRF, agent_id: String(AGENT), job_type: type, payload: cmd })
    })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!started || myGen !== gen) return;   // a Close (and possible reopen) happened mid-flight — drop it
        if (!d || !d.ok) {
          block.pre.textContent = (d && d.error) ? d.error : 'Failed to submit.';
          var failTag = statusTag('error', false);
          block.tag.replaceWith(failTag); block.tag = failTag;
          setStatus('');
          setBusy(false);
          return;
        }
        hist.push(cmd);
        if (hist.length > HIST_MAX) hist.splice(0, hist.length - HIST_MAX);
        histIdx = hist.length;
        input.value = '';
        attempts = 0;
        setStatus(d.via === 'realtime' ? 'Delivered in real time — running now.' : ('Queued — runs at the next device check-in (about every ' + HEARTBEAT + 's).'));
        poll(d.job_id, block, myGen);
      })
      .catch(function () {
        // Non-JSON (e.g. an expired-session CSRF page) or network failure — honest, no guess.
        if (!started || myGen !== gen) return;
        block.pre.textContent = 'Failed to submit — the session may have expired. Reload the page and try again.';
        var failTag = statusTag('error', false);
        block.tag.replaceWith(failTag); block.tag = failTag;
        setStatus('');
        setBusy(false);
      });
  }

  /** Restore recent command context (this device's powershell/cmd jobs) so reload/return keeps history. */
  function restore() {
    var myGen = gen;
    fetch('agent_jobs.php?id=' + AGENT, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!started || myGen !== gen) return;
        if (!d || !d.ok || !d.jobs) { setStatus('Could not load earlier commands — starting fresh.'); return; }
        var cmds = [];
        for (var i = 0; i < d.jobs.length; i++) {
          var j = d.jobs[i];
          if (j.job_type === 'powershell' || j.job_type === 'cmd') cmds.push(j);
        }
        cmds = cmds.slice(0, RESTORE_N).reverse();   // oldest first
        // Restored rows are a point-in-time snapshot. Only the NEWEST still-running one becomes
        // live-watched (the single-flight design); the others show their last-known status without
        // claiming to be live — so no block can sit on a stale 'running' that never updates.
        var lastRunIdx = -1;
        for (var m = 0; m < cmds.length; m++) { if (cmds[m].running) lastRunIdx = m; }
        for (var k = 0; k < cmds.length; k++) {
          var jb = cmds[k];
          var live = (k === lastRunIdx) && !busy;
          var blk = addBlock({
            type: jb.job_type, cmd: null, at: (jb.created_at || '') + ' UTC',
            status: jb.status, running: live && !!jb.running,
            output: jb.output || '', exit: jb.exit_code
          });
          if (jb.running && !live) {
            blk.meta.appendChild(el('span', 'muted small', ' · restored — see Recent commands for live status'));
          } else if (live && jb.running) {
            setBusy(true); attempts = 0; poll(jb.id, blk, myGen);
          }
        }
        if (!cmds.length) setStatus('No earlier terminal commands on this device.');
        else if (lastRunIdx >= 0) setStatus('Restored recent commands — tracking the latest running one.');
      })
      .catch(function () { if (started && myGen === gen) setStatus('Could not load earlier commands — starting fresh.'); });
  }

  function start() {
    gen++;                      // new session generation
    started = true;
    startBtn.hidden = true;
    session.hidden = false;
    out.textContent = '';
    hist = []; histIdx = -1;
    setStatus('');
    restore();
    try { input.focus(); } catch (e) {}
  }
  function close() {
    gen++;                      // invalidate any in-flight response from this session
    started = false;
    stopTimer();
    watchedJob = null;
    setBusy(false);
    session.hidden = true;
    startBtn.hidden = false;
  }

  startBtn.addEventListener('click', start);
  closeBtn.addEventListener('click', close);
  runBtn.addEventListener('click', submit);
  input.addEventListener('keydown', function (ev) {
    if (ev.key === 'Enter') { ev.preventDefault(); submit(); return; }
    if (ev.key === 'ArrowUp') {
      if (hist.length && histIdx > 0) { histIdx--; input.value = hist[histIdx]; ev.preventDefault(); }
      else if (hist.length && histIdx === -1) { histIdx = hist.length - 1; input.value = hist[histIdx]; ev.preventDefault(); }
    }
    if (ev.key === 'ArrowDown') {
      if (hist.length && histIdx >= 0 && histIdx < hist.length - 1) { histIdx++; input.value = hist[histIdx]; ev.preventDefault(); }
      else if (histIdx === hist.length - 1) { histIdx = hist.length; input.value = ''; ev.preventDefault(); }
    }
  });
})();
</script>
<?php
}
