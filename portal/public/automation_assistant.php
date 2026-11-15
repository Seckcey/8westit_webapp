<?php
/** Automation Assistant — Phase 4, increment 4: AI-Assisted Scripting. Generate / analyze / (admin) save. */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/ai.php';
enforce_https();
$user = require_login();

// Internal-only page (mirrors assistant_action.php). Admin + tech today; future client/customer roles denied.
$role = (string)($user['role'] ?? '');
if (!in_array($role, ['admin', 'tech'], true)) { http_response_code(403); exit('The Script assistant is for internal staff only.'); }

$isAdmin = $role === 'admin';
$csrf    = csrf_token();
$enabled = ai_enabled();
$types   = ai_script_types();

// Provider → Model → Effort picker data. Only providers that actually have a key are offered, so a user
// can never pick an unconfigured provider. Keys are NEVER included — only the non-secret catalog.
$aiCatalog = [];
foreach (ai_provider_catalog() as $pk => $p) {
    if (!ai_provider_ready($pk)) continue;
    $aiCatalog[$pk] = ['label' => $p['label'], 'default_model' => $p['default_model'], 'models' => $p['models']];
}
$aiDefaultSel = ai_resolve_selection([]);
$aiDefaultProvider = isset($aiCatalog[$aiDefaultSel['provider']]) ? $aiDefaultSel['provider'] : (string)array_key_first($aiCatalog);

layout_header('Script assistant', $user);
?>
<?php mp_page_head('Script assistant', ['crumbs' => [['Scripts and fixes', 'automation.php']]]); ?>
<?= mp_tabs('Scripts and fixes', mp_tab_family('scripts', $user), 'automation_assistant.php') ?>

<?php if (!$enabled): ?>
  <div class="alert alert-info">
    The Script assistant is not set up for this Milepost installation.
    <span class="muted small">An administrator can turn it on in the server settings.</span>
  </div>
  <?php if (($user['role'] ?? '') === 'admin'): ?>
  <details class="mp-adv">
    <summary>Technical details: server setting names</summary>
    <p class="muted small">Set <code>ai.enabled</code> and <code>ai.api_key</code> in <code>config.php</code> to turn on AI-assisted scripting.</p>
  </details>
  <?php endif; ?>
  <?php layout_footer(); return; ?>
<?php endif; ?>

<?php
// Phase 4A.8: ai.enabled alone no longer activates the Assistant — its exact current configuration must
// also be approved (version-bound) on the Automation Approvals page. Fail closed: unavailable/unreviewed/
// rejected/stale are all "not approved". The endpoint enforces the same gate server-side; this is the
// honest display of it.
$assistantApproval = ai_assistant_approval_state();
$assistantGate     = ai_assistant_gate((string)$assistantApproval['state']);
if (empty($assistantGate['ok'])):
?>
  <div class="alert">
    <b>Activation pending approval.</b> <?= e((string)$assistantGate['error']) ?>
    <?php if ($isAdmin): ?><span class="muted small">Review and approve it on the <a href="automation_approvals.php">Automation Approvals</a> page. Approving turns nothing else on, and is not a production sign-off.</span><?php endif; ?>
  </div>
  <?php layout_footer(); return; ?>
<?php endif; ?>

<div class="alert alert-info">
  AI requests are sent to your configured provider for processing. Do not paste client secrets, passwords,
  private keys, tokens, or confidential customer data into the Assistant.
</div>

<section class="card">
  <div class="card-head"><h3>AI model</h3></div>
  <p class="muted small">Choose which model answers. Effort trades speed for depth; some models don't expose it.
     This applies to both Generate and Analyze below.</p>
  <div class="rule-editor-row" id="ai-picker">
    <label>Provider<select id="ai-provider"></select></label>
    <label>Model<select id="ai-model"></select></label>
    <label>Effort<select id="ai-effort"></select></label>
  </div>
</section>

<section class="card">
  <div class="card-head"><h3>Generate a script</h3></div>
  <p class="muted small">Describe the goal in plain English. The Assistant returns a reviewed script with a
     risk level, warnings, rollback, and a test plan. <b>Nothing runs automatically.</b>
     Only <b>PowerShell</b> and <b>CMD</b> scripts can be run on a device; other types are saved to the library for reference.</p>
  <form id="gen-form" class="rule-editor" autocomplete="off">
    <div class="rule-editor-row">
      <label>Script type
        <select id="gen-platform">
          <?php foreach ($types as $t): ?>
            <option value="<?= e($t['key']) ?>"><?= e($t['label']) ?><?= $t['runnable'] ? '' : ' (reference only)' ?></option>
          <?php endforeach; ?>
        </select>
      </label>
    </div>
    <label>Goal
      <textarea id="gen-goal" rows="3" placeholder="e.g. Find and clear the Windows Update download cache, then report freed space."></textarea>
    </label>
    <label>Context / environment <span class="opt">(optional)</span>
      <textarea id="gen-context" rows="2" placeholder="e.g. Windows 11 workstations; run as SYSTEM; no reboot."></textarea>
    </label>
    <label>Constraints <span class="opt">(optional)</span>
      <textarea id="gen-constraints" rows="2" placeholder="e.g. Read-only where possible; log actions; do not touch drivers."></textarea>
    </label>
    <div class="rule-editor-actions">
      <button type="submit" class="btn-sm btn-primary" id="gen-btn">Generate</button>
      <span class="muted small" id="gen-msg"></span>
    </div>
  </form>
</section>

<section class="card">
  <div class="card-head"><h3>Analyze an existing script</h3></div>
  <p class="muted small">Paste a script to get a plain-English explanation, flagged risky commands, required
     permissions, and safer suggestions. The Assistant never runs or deploys what you paste.</p>
  <form id="an-form" class="rule-editor" autocomplete="off">
    <div class="rule-editor-row">
      <label>Script type <span class="opt">(optional)</span>
        <select id="an-platform">
          <?php foreach ($types as $t): ?>
            <option value="<?= e($t['key']) ?>"><?= e($t['label']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
    </div>
    <label>Script
      <textarea id="an-script" rows="8" placeholder="Paste the script here…"></textarea>
    </label>
    <div class="rule-editor-actions">
      <button type="submit" class="btn-sm btn-primary" id="an-btn">Analyze</button>
      <span class="muted small" id="an-msg"></span>
    </div>
  </form>
</section>

<section class="card" id="review-card" hidden>
  <div class="card-head"><h3>Review</h3></div>
  <div id="review-body"></div>
</section>

<p class="muted small">AI Review Board: future feature — for now, a human reviews and approves before anything runs.</p>

<script>
(function () {
  const CSRF  = <?= json_encode($csrf) ?>;
  const ADMIN = <?= $isAdmin ? 'true' : 'false' ?>;
  // key -> runnable (only powershell/cmd can be dispatched to a device)
  const RUNNABLE = <?= json_encode(array_column($types, 'runnable', 'key')) ?>;
  // Provider → Model → Effort catalog (configured providers only; NO keys — non-secret catalog).
  const CATALOG      = <?= json_encode($aiCatalog) ?>;
  const DEF_PROVIDER = <?= json_encode($aiDefaultProvider) ?>;

  const $ = (id) => document.getElementById(id);
  const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text !== undefined && text !== null) n.textContent = text; return n; };

  // Map a low/medium/high risk to the existing alert severity badge styles.
  const RISK_BADGE = { low: 'tag-sev-info', medium: 'tag-sev-warning', high: 'tag-sev-critical' };

  async function post(params) {
    params.csrf = CSRF;
    const r = await fetch('assistant_action.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: new URLSearchParams(params),
    });
    return r.json().catch(() => ({ ok: false, error: 'The server returned an unexpected response.' }));
  }

  function listBlock(title, items) {
    const wrap = el('div', 'mp-rev-block');
    wrap.appendChild(el('h4', 'muted small', title));
    if (!items || !items.length) { wrap.appendChild(el('p', 'muted small', '—')); return wrap; }
    const ul = el('ul');
    for (const it of items) ul.appendChild(el('li', null, String(it)));
    wrap.appendChild(ul);
    return wrap;
  }

  // Shared state so Save (admin) can re-send the right body/platform/risk.
  let lastSave = null;   // { source, platform, language, body, risk_level, name }

  function showReview(nodeBuilder) {
    const body = $('review-body');
    body.textContent = '';
    nodeBuilder(body);
    $('review-card').hidden = false;
    $('review-card').scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  function stubBanner(review) {
    if (!review || !review._stub) return null;
    return el('div', 'alert', 'STUB — this is canned test output, not from a real AI provider.');
  }

  function saveRow(defaultName) {
    // Admin-only Save-to-library control, built into the review.
    if (!ADMIN) return el('p', 'muted small', 'Saving to the script library is an admin action.');
    const wrap = el('div', 'rule-editor-actions');
    const btn = el('button', 'btn-sm btn-primary', 'Save to script library');
    const msg = el('span', 'muted small', '');
    btn.type = 'button';
    btn.addEventListener('click', async () => {
      if (!lastSave) return;
      // Asked in the shared in-page dialog (assets/js/confirm.js): the typed name on a yes, false otherwise.
      const name = await window.mpConfirm({ title: 'Save to the script library?', body: 'It is saved to the library for review.',
        field: { label: 'Name', value: defaultName || '' }, ok: 'Save script', opener: btn });
      if (name === false) return;
      if (!name.trim()) { msg.textContent = 'A name is required.'; return; }
      btn.disabled = true; msg.textContent = 'Saving…';
      const res = await post(Object.assign({ action: 'save', name: name.trim() }, lastSave));
      btn.disabled = false;
      msg.textContent = res && res.ok ? 'Saved to the library (pending review).' : (res && res.error ? res.error : 'Save failed.');
    });
    wrap.appendChild(btn); wrap.appendChild(msg);
    return wrap;
  }

  function renderGenerated(review, platformKey) {
    lastSave = {
      source: 'generated',
      platform: platformKey,
      language: RUNNABLE[platformKey] ? platformKey : 'powershell',
      body: String(review.script || ''),
      risk_level: String(review.risk_level || ''),
      description: String(review.title || ''),
    };
    showReview((body) => {
      const b = stubBanner(review); if (b) body.appendChild(b);
      const head = el('div', 'mp-rev-head');
      head.appendChild(el('h3', null, String(review.title || 'Generated script')));
      const risk = String(review.risk_level || 'medium');
      head.appendChild(el('span', 'tag ' + (RISK_BADGE[risk] || 'tag-sev-warning'), 'risk: ' + risk));
      head.appendChild(el('span', 'tag', review.platform || platformKey));
      body.appendChild(head);

      if (review.safety_warnings && review.safety_warnings.length) {
        const warn = el('div', 'alert');
        warn.appendChild(el('b', null, 'Safety warnings'));
        const ul = el('ul'); for (const w of review.safety_warnings) ul.appendChild(el('li', null, String(w)));
        warn.appendChild(ul); body.appendChild(warn);
      }

      body.appendChild(el('p', null, String(review.summary || '')));

      const codeWrap = el('div', 'mp-rev-block');
      const codeHead = el('div', 'rule-editor-actions');
      codeHead.appendChild(el('h4', 'muted small', 'Script'));
      const copyBtn = el('button', 'btn-sm btn-ghost', 'Copy'); copyBtn.type = 'button';
      // Copy reflects any admin edits (lastSave.body tracks the textarea below).
      copyBtn.addEventListener('click', () => { navigator.clipboard && navigator.clipboard.writeText(String(lastSave.body || '')); copyBtn.textContent = 'Copied'; setTimeout(() => copyBtn.textContent = 'Copy', 1200); });
      codeHead.appendChild(copyBtn);
      codeWrap.appendChild(codeHead);
      if (ADMIN) {
        // Editable before saving: what you leave in the box is exactly what Save stores.
        const ta = el('textarea', 'mp-code'); ta.value = String(review.script || ''); ta.rows = 16; ta.spellcheck = false;
        ta.setAttribute('aria-label', 'Generated script (editable)');
        ta.addEventListener('input', () => { lastSave.body = ta.value; });
        codeWrap.appendChild(ta);
        codeWrap.appendChild(el('p', 'muted small', 'You can edit the script above before saving — your edits are what get saved.'));
      } else {
        const pre = el('pre', 'mp-code'); pre.appendChild(el('code', null, String(review.script || '')));
        codeWrap.appendChild(pre);
      }
      body.appendChild(codeWrap);

      body.appendChild(listBlock('What it does (step by step)', review.explanation));
      body.appendChild(listBlock('Required permissions', review.required_permissions));
      body.appendChild(listBlock('Assumptions', review.assumptions));
      body.appendChild(listBlock('Prerequisites', review.prerequisites));
      body.appendChild(listBlock('Rollback steps', review.rollback_steps));
      body.appendChild(listBlock('Test plan', review.test_plan));
      body.appendChild(el('p', 'muted small', 'Suggested approval before running: ' + String(review.suggested_approval_level || '—')));
      if (!RUNNABLE[platformKey]) body.appendChild(el('p', 'muted small', 'This type is not runnable by the Milepost agent — it saves to the library for reference only.'));
      body.appendChild(saveRow(review.title));
    });
  }

  function renderAnalyzed(review, script, platformKey) {
    // Save-to-library for an analysis stores the pasted script (user-authored, not AI-generated).
    lastSave = {
      source: 'analyzed',
      platform: platformKey,
      language: RUNNABLE[platformKey] ? platformKey : 'powershell',
      body: String(script || ''),
      risk_level: String(review.risk_level || ''),
      description: 'Analyzed script',
    };
    showReview((body) => {
      const b = stubBanner(review); if (b) body.appendChild(b);
      const head = el('div', 'mp-rev-head');
      head.appendChild(el('h3', null, 'Script analysis'));
      const risk = String(review.risk_level || 'medium');
      head.appendChild(el('span', 'tag ' + (RISK_BADGE[risk] || 'tag-sev-warning'), 'risk: ' + risk));
      body.appendChild(head);
      body.appendChild(el('p', null, String(review.summary || '')));
      body.appendChild(listBlock('What it does', review.explanation));
      body.appendChild(listBlock('Risky commands', review.risky_commands));
      body.appendChild(listBlock('Required permissions', review.required_permissions));
      body.appendChild(listBlock('Suggested improvements', review.suggested_improvements));
      body.appendChild(saveRow('Analyzed script'));
    });
  }

  // ── Provider → Model → Effort picker (cascading; validated again server-side) ──
  function fillSelect(sel, options, selected) {
    sel.textContent = '';
    for (const o of options) { const n = el('option'); n.value = o.value; n.textContent = o.label; sel.appendChild(n); }
    if (selected !== undefined && selected !== null) sel.value = selected;
  }
  function refreshEfforts() {
    const p = CATALOG[$('ai-provider').value]; if (!p) return;
    const m = p.models.find((x) => x.id === $('ai-model').value) || p.models[0];
    const efforts = (m && m.efforts) || [];
    const es = $('ai-effort');
    if (!efforts.length) { fillSelect(es, [{ value: '', label: '— (model default)' }], ''); es.disabled = true; return; }
    es.disabled = false;
    fillSelect(es, efforts.map((x) => ({ value: x, label: x })), efforts.indexOf('medium') >= 0 ? 'medium' : efforts[0]);
  }
  function refreshModels() {
    const p = CATALOG[$('ai-provider').value]; if (!p) return;
    fillSelect($('ai-model'), p.models.map((m) => ({ value: m.id, label: m.label })), p.default_model);
    refreshEfforts();
  }
  function selection() {
    return { provider: $('ai-provider').value, model: $('ai-model').value, effort: $('ai-effort').value };
  }
  (function initPicker() {
    fillSelect($('ai-provider'), Object.keys(CATALOG).map((k) => ({ value: k, label: CATALOG[k].label })), DEF_PROVIDER);
    $('ai-provider').addEventListener('change', refreshModels);
    $('ai-model').addEventListener('change', refreshEfforts);
    refreshModels();
  })();

  $('gen-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    const goal = $('gen-goal').value.trim();
    if (!goal) { $('gen-msg').textContent = 'Describe what the script should do.'; return; }
    const platform = $('gen-platform').value;
    $('gen-btn').disabled = true; $('gen-msg').textContent = 'Generating… this can take a moment.';
    const res = await post(Object.assign({ action: 'generate', goal, platform, context: $('gen-context').value, constraints: $('gen-constraints').value }, selection()));
    $('gen-btn').disabled = false;
    if (res && res.ok) { $('gen-msg').textContent = ''; renderGenerated(res.review, platform); }
    else { $('gen-msg').textContent = (res && res.error) ? res.error : 'Generation failed.'; }
  });

  $('an-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    const script = $('an-script').value;
    if (!script.trim()) { $('an-msg').textContent = 'Paste a script to analyze.'; return; }
    const platform = $('an-platform').value;
    $('an-btn').disabled = true; $('an-msg').textContent = 'Analyzing…';
    const res = await post(Object.assign({ action: 'analyze', script, platform }, selection()));
    $('an-btn').disabled = false;
    if (res && res.ok) { $('an-msg').textContent = ''; renderAnalyzed(res.review, script, platform); }
    else { $('an-msg').textContent = (res && res.error) ? res.error : 'Analysis failed.'; }
  });
})();
</script>
<?php layout_footer();
