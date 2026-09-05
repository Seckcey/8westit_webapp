'use strict';

/**
 * Shared helpers for the repo-level guard tests (Phase 1A, test-only).
 *
 * These tests read repository FILES only. They never touch a database, a network,
 * a production system, or Mission Control.
 */

const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');

const REPO_ROOT = path.resolve(__dirname, '..', '..');

/**
 * THE CURRENT ACCEPTED PRODUCTION SHA — the single source of truth for guards that assert what is live
 * RIGHT NOW.
 *
 * WHY THIS EXISTS. Two sprint-era guards each hard-coded the then-current production SHA. Production
 * advanced twice (28b7b8c -> 8888f50 -> 28b8d537) and the constants did not, so the guards began asserting
 * that active documentation must state a SHA that had NOT been production for two releases: they enforced a
 * falsehood and blocked every truthful correction. Duplicating the value is what made that possible.
 *
 * RULES
 *   - Update this ONE constant when a production deployment is accepted, in the same PR that updates the
 *     roadmap and the Phase 1E doc. That coupling is the point: the guard fails until docs and reality agree.
 *   - Use it ONLY for "what is live now" claims. A SHA that records a PAST release is HISTORICAL EVIDENCE —
 *     keep it hard-coded and named for the release it evidences. Never rewrite history to match this value.
 */
const CURRENT_PRODUCTION_SHA = '1b62e3e4bfceeb4fa269274fe3cdc260083de64a';

/** Superseded accepted-production SHAs, newest first. HISTORICAL EVIDENCE — never "current", never erased. */
const HISTORICAL_PRODUCTION_SHAS = Object.freeze([
  '39b2acadedb0ceecc18f69a57196388edc65e915',  // Installer signing-policy repair (deploy 33945544294); superseded by guided staff experience, deploy 33948178744
  'e58af585f3bdf201526af894c931635abb910b2b',  // Westy diagnostics follow-ups (deploy 33933151592); superseded by installer signing-policy repair, deploy 33945544294
  'fad0212961b96a760e10e07e20239cda49151686',  // Westy diagnostics picker fix release (deployed 2026-09-04, audit 33915021540, deploy 33915094171; superseded 2026-09-05 by the Westy diagnostics follow-ups release, deploy 33933151592)
  '83d10601ef83d65606e70db505bed9e9940faa51',  // Westy troubleshooter release (deployed 2026-09-04, audit 33824950980, deploy 33825039292; superseded same-day by the westy diagnostics picker fix release, deploy 33915094171)
  '2657eff4dc7010164571c02ce3718fb441579d4d',  // lan_deploy verdict release (deployed 2026-09-01, audit 33466331251, deploy 33466422560; superseded by the Westy troubleshooter release 2026-09-04)
  '794ad3cc438382cc3772f69e86cc9735f3317a04',  // PR #434 Bitdefender security slice 3 (superseded by the lan_deploy verdict release 2026-09-01)
  'c1473d41a9eb2da38959b140bbadaaaf5f7aa776',  // PR #412 Westy failure-reporting dark production foundation (superseded by later accepted releases, 2026-08-31)
  'bc0110614605f4f615b44d4061147100f0eccf32',  // PR #410 tenant-wide managed-customer activation (superseded by PR #412 Westy failure-reporting dark production foundation, 2026-08-27)
  'f19b07a0868a9d4bd62f8a386c9e2bca91c067a1',  // PR #406 stable Logbook suite-tenant export contract (superseded by PR #410 tenant-wide managed-customer activation, 2026-08-27)
  '8ac4f65afbc4a0bfbd38b252484d3a25b908a7a8',  // PR #404 default-off managed-customer foundation (superseded by PR #406 stable suite-tenant export contract, 2026-08-27)
  'a598bad9979177c4f7553769c10e314e53c0aab1',  // PR #400 Windows service-monitor containment (superseded by the default-off managed-customer foundation, 2026-08-27)
  'e99f4ea51b735f662af3f6ec719871bd4ad16d53',  // Custom metrics + RS256/JWKS verifier release (superseded by PR #400 Windows service-monitor containment, 2026-08-24)
  '17b8fadf7eb1f468b7e9760aa32a488c36686b3e',  // PR #387 installer transfer-window/private-relay release (superseded by the custom-metrics + RS256 release, 2026-08-23)
  '641dd6b04da9f1f2d143ea844b1c0cdb9512d439',  // Live-only Windows installer/RustDesk recovery line (superseded by PR #387 and the reconciled portal release, 2026-08-21)
  '04f5633af560602e91e826cbf2cf29fb13a2e301',  // SNMP interface-history production closeout (superseded by the live Windows installer/RustDesk hotfix line, 2026-08-21)
  'c6716ea5c4b8907b105325adb30681dfcaa0a7f1',  // SNMP interface-history capability release (superseded by its production-closeout record, 2026-08-16)
  '75861577fd0713cf229b166b07140ec06fbee67a',  // Default-off SNMP LLDP release (superseded by the interface-history/agent 1.21.0 release, 2026-08-16)
  '94669af321fe3bf5f8345034dd7aa280078640fc',  // Default-off SNMP health/alerts/interfaces release (superseded by the LLDP/agent 1.20.0 release, 2026-08-16)
  '252a25d789f1ed3d5de8930b398cde1f7a8a9bfa',  // Client-scoped SNMP setup/presentation + site-lineage hotfix (superseded by the health/alerts/interfaces release, 2026-08-15)
  '6b239f440a9f81ad795c23b0cdec1a017e8e40bd',  // Default-off SNMP foundation PRs #323/#326 (superseded by the client presentation release and hotfix, 2026-08-14)
  '51fbe533dc2eb249bbc3ff87b90647a705f7e19e',  // RustDesk relay lifecycle release PR #324 (superseded by the default-off SNMP foundation release, 2026-08-13)
  '3e2cb75d469a5388b3c96d30ab2fee052d66301b',  // Automated OS and third-party patching PR #322 (superseded by the RustDesk relay lifecycle release PR #324, 2026-08-12)
  'e72cad03df9656903f3bb7998e8f3d914f7c9685',  // Shared Westy layout release PR #320 (superseded by automated patching PR #322, 2026-08-12)
  '55d6575987c6e36871aa7e82bc0709cee709331f',  // Atomic tenant lifecycle/reclaim release (superseded by shared Westy layout release PR #320, 2026-08-12)
  '2d6a5f7ef0c14638686166893c753f5d27428704',  // Tenant containment + cron/metrics isolation (superseded by atomic lifecycle/reclaim PR #314, 2026-08-10)
  '48a691a14581839ffcf05a59a83187b53c28663c',  // Pool-readiness prerequisite + svc-dispatch receipt release (superseded by containment release 2026-08-10)
  '32dd300c38b58c0159f4e4d802932830960b9d98',  // Pool-activation readiness release (superseded by 48a691a after Stage A)
  '90af18f0083855728099b482da1bf34a4d679f93',  // PR #308 T-SR remediation release (superseded by the pool-readiness releases 2026-08-10)
  'dfa18d81a9ecadeeb2e160b4e4c3aa901b6e2458',  // PR #305 Phase 7 T-7 predicate injection (audit 31360238989, deploy 31360347768, 2026-08-10; superseded by the T-SR remediation release the same day)
  // CONSTANT-LAG CORRECTION (2026-08-10). This constant read '1e07075…' until now — the T-7
  // deploy-record commit (ccb5525) updated the roadmap and MISSED this file, which is precisely
  // the drift the constant exists to prevent, and no guard caught it. Established by EVIDENCE, not
  // by document: the read-only production audit 31375061332 reported "state matches
  // expected_current (dfa18d81…)", so dfa18d8 was live and 1e07075 had already been superseded.
  '1e070757b4e4919c084bbd7ec7f160469f0bd6c2',  // PR #302 Phase 7 endgame Slice C: T-6 tenant lifecycle + tenant_settings migration (2026-08-10; superseded by the T-7 release)
  '76eaaac5ebf496c712711fe0a088570ee5e6c291',  // PR #301 Slice B require-chain hotfix (superseded by the T-6 Slice C release 2026-08-10)
  '761ec64fc40d8726285197bc83c08410fbd8cc30',  // PR #300 Phase 7 endgame Slice B: the cron per-tenant loop (superseded ~11 min later by its own hotfix #301, 2026-08-10)
  '1d0e63ed76a1561996080f58d28ed7045463e334',  // PR #299 Phase 7 endgame Slice A: svc_auth query-aware-only verifier (2026-08-10)
  '9ad2561844d2f346a11e42b0b8decee78f106c46',  // PR #294 Phase 7 T-5 tail: query-aware rt_call + svc endpoint retirements (superseded by the endgame Slice A release 2026-08-10)
  '463aee10784bafb5a473b8c1c6425b2ecb2c02dd',  // PR #291 Phase 7 T-5 realtime + svc scoping (superseded by the T-5 tail release 2026-08-09)
  '927d3296d89c2c40dd071d5795299c2773f332ff',  // PR #289 Phase 7 T-4 enrollment/installer scoping (2026-08-09)
  '1ac0920e787d829997b940f6427028c7f4c85b1b',  // PR #287 T-3 follow-up, script_save stamp (2026-08-09)
  'a87a8384b248201c5ff36ec1b037762b9ec4193c',  // PR #285 Phase 7 T-3 auth + claims (2026-08-09)
  'd902a4b1842cb2d54ffb9f25f8ed9641c71f7d36',  // PRs #282+#283 Phase 7 T-2 tenancy schema (2026-08-09; constant lagged 4 releases until the T-5 tail record)
  '85f9b274c612b55411147372a730d0988c77a556',  // PR #280 installer-evidence + WoL verdicts (superseded by the T-2 release 2026-08-09)
  'f9ce4cfa1505db9f10e91736cdfcb467f54d35b7',  // email-login schema/order correction (2026-08-09)
  'e6b4a842ba9532982fe8e7daa4ee8b9137b089ca',  // PR #278 first installer/WoL audit slice (run 31289677639)
  'c555093cdd36137f8ef9d17b262b0d83553422e8',  // PR #277 tenancy binding slice (2026-08-09)
  '43f20abb89f82dad0aca3d75d6262669419df8f3',  // PR #276 LAN fixes + installer drift check + automation findings (2026-08-08)
  'ae9a5c78c7d6b4b5b21fd7b5aff712130e1953f0',  // PR #274 stale slice guards retired + tenancy batch 3 (2026-08-08)
  '66d42c6bf6c4a5d88cab4196d8fbcc54109c4aca',  // PR #272 tenant_prepare + tenancy batch 2 (2026-08-08)
  'd7d564c4e33e931adaffac8e55ee2d3b9e1ec0f2',  // PR #271 tenancy guard blind spots + batch 1 (2026-08-08)
  '4d56a5944b0ea78e71914ce6e80aff0c425b907b',  // PR #268 central-ID logout (2026-08-08)
  '99f317f3096e2fff061b897c5a403f09d564ffae',  // PR #270 tenancy seam, T-1 stage 1 (2026-08-08)
  '1cc9ced618aaf5db1f867c3173250ffdbed1a4d3',  // PR #264 Wake-on-LAN resolution fix + repaired LAN test coverage (deployed 2026-08-08, audit 31263172477, deploy 31263231821)
  '41fef3aee45d3ef5943f327757f8f2d5ab2281f0',  // PR #263 suite-wide MFA authentication evidence (deployed 2026-08-08, runs 31253849934/31253876204 — recorded retroactively 2026-08-08: this deploy was live but never written down, so the repo constant sat two deploys behind reality)
  '587e14e97d33eae4796d51c4df54917a9e3a9c43',  // PR #258 device-page scroll + Westy chat persistence (deployed 2026-08-08, run 31248590067)
  'fa2b6db55db9ec4dbaf53e0a6a7ab515829766c8',  // PRs #259 + #260 Westy schema fix + failure logging (deployed 2026-08-08, run 31245305521)
  '29d5f5eab28c0985318a2c033fd40ad058e09a7e',  // PR #257 avatar CSP fix (deployed 2026-08-07, run 31214975970)
  '8ef68744cc3091fa7a43b9a37e1afac249e65091',  // PR #255 avatar matched on the immutable suite subject (deployed 2026-08-07, run 31154615603)
  'a9020ac7c93bb78ecc7e4c6316b5b103f484dd9a',  // PR #254 app-drawer sidebar + icons (deployed 2026-08-07, run 31147442688)
  '5fbd91c39c20895e454ced6c83a24d8a934861f0',  // 8 West IT 365 app drawer + Phase 6 completion boundary (deployed 2026-08-07, backup 20260807T033342Z)
  '530bfa55f0fc2b73fd8e66c15dddcf56f22c72ba',  // 6.3b compliance packs + client-report range fix (deployed 2026-08-06)
  '68882d837ad83ac648ce716c5201cbf117427695',  // 6.2 slice-a cfg()-arity hotfix (deployed 2026-08-06)
  '01ea3627904ecb6453735730bf493fd246d461b6',  // 6.2 slice a portal+agent surface (deployed 2026-08-06; SUPERSEDED WITHIN MINUTES by the cfg()-arity hotfix 68882d83 — see the incident note in the roadmap)
  'e86351fc262e50be1a6a219314b76013364fc707',  // F6 battery fix + agent_update_stalled (deployed 2026-08-06; audit 31066599055, deploy 31067445517)
  '862a0e77103ff2397e0744a625425cb02feac633',  // 6.1b b4 fix-slice portal side (deployed 2026-08-05; audit 31030608269, deploy 31030801182)
  '604f56a1970d93d8c0dfd0119a20ae2c9e016774',  // 6.1b b1 chain + docs (deployed 2026-08-05 pre-b3-drills; audit 30989320194, deploy 30989450823)
  '0790a7788fbe5dc0ad5250d59959e7daf61317f5',  // suite-SSO portal side full-tree (deployed 2026-08-02, run 30768137552)
  '8a5a4fab73d7404dd9feb50167b376aaf38877e6',  // PR #146 (Phase 4A.7–4A.9 + phase4a8 migration; deployed 2026-07-27)
  '973bc1d799ea365b6b378101d446503bfb40e866',  // PR #145 (suite settings sync — theme + avatar follow the 8 West ID token claims; deployed 2026-07-22, recorded 2026-07-27)
  '2b9a5531c8fcd0fa655ae7abc4f271409ac52ddd',  // PRs #142 + #144 (8 West ID SSO + config fix; deployed 2026-07-22, recorded 2026-07-27)
  'ec861b49e67b4f5515344a9c476dbc56156f882a',  // round-20 (PRs #137–#141 — security batch, LAN discovery + WoL, push-deploy, sticky canary fix)
  'fef19dbf99b32fa60215db64a972e2bdd4dfb853',  // round-19 (PRs #133-#135 — offline-alert window, Mac dashboard, forgot-password)
  'b65eeb3c8d4108cec26de850b1e662757eaa61ee',  // round-18 (PR #131 — Microsoft Graph mail delivery)
  '9ca9124270c74e56393f093c418acd2e46db6d25',  // round-17 (PR #130 — mailer errors carry full SMTP response text)
  'bd8e78f9b61084292657e928744e100226f52b69',  // round-16 (PR #128 — outbound-email verify path, email_test.php)
  'b6e665220c972ac047a3517fa3e6e188349a42b9',  // round-15 (PR #126 — UX sweep: sidebar, library views, sticky actions)
  '817143f559f22d627b7b7a17c6df7cdde46830b1',  // round-14 (PR #117 — macOS double-enroll fix)
  'a8e41d86ca66bd4245e31a1c77a73ffaad005a97',  // round-13 (PR #116 — hosted macOS one-liner, DEFAULT-OFF mac_agent)
  '574c331a923cd3651cbce56f032dda7d35811867',  // round-12 (PR #107 — multi-provider AI Automation Assistant)
  '632aaa7c03fe1b1d2d6cfd83bd776294e2cf53f6',  // round-11 (PR #103 — typed catalog-import errors, sticky import bar)
  'e6a08ee6f07cdb22dda5affb4a40a071443fe4c2',  // round-10 (PR #101 script catalog + PR #100 analytics)
  '8405e8e04249387f2e9ef9d278724b49a4a071cf',  // round-9 (PR #83 — NOC acknowledge + v1.0-proposal refresh; v1.0 acceptance code)
  '301ede2c3bff987d42e56bc52d73d4bda12be371',  // round-8 (PR #81 — Phase 2.3 slices 2–3, DEFAULT-OFF)
  '6af5fa78c18413ecd6eab47bd41183c874d8cb58',  // round-7 batch (PR #77)
  'f0fe9c72a2f92dec8fb66fdde6286e653eab1b54',  // round-6 batch (PRs #69/#71/#72)
  'bbe11e94e0f9eebb1ae8d3124bad2814a1f8474e',  // round-5 batch (PRs #61–#62)
  '0754efea83cea2ef6379ebff66767f9818508cc8',  // round-4 batch (PRs #57–#59)
  'caf7e2690b7997ab533115a14c459364d69301a0',  // round-3 batch (PRs #53–#55)
  '80fd44a734af89aea342e0288ff4ce480dfb6243',  // round-2 batch (PRs #50–#51)
  'bc6ea86676647a8b90ce5821869c77c9a028331d',  // velocity-sprint batch (PRs #43–#48)
  'b0a92ef3ed6aee32b7d364f2a9d07f63b420e62e',  // Phase 1.6.2 release (PR #41)
  'd0055d78fa6ddc289d566c49fa1618efb2278c8f',  // pre-v1.0 polish increment 2 (PR #33)
  '710f8e941fb7eaf6c17462473b5309857994b195',  // Phase 5.3 UI redesign (PR #32)
  'e053b2ffad87b85533d0e98aebc948c2f91b92f6',  // pre-v1.0 feature milestone (PRs #26–#31)
  '28b8d537fa7ef8e2f2a813b980ce34b7cb27bf15',  // EC2 adoption baseline + runtime-consolidation release
  '8888f50278d4a34349461f98b6064630d430965f',  // Phase 4A.4 release
  '28b7b8cdb2ee31ebdc2ace21940aab5fbfbb35d3',  // Phase 4A.3 release
  'f89a31e944fc1a3a58f3990fbef3f2d3da68875b',  // Sprint 2.2 + Phase 4A.2
  'd699c26e3a02fd0698bf45975408a6b2046cb1cf',  // Phase 4A.1
  '596a2906447de0b465c7e665d7930adce124a591',  // first controlled bootstrap
]);

/**
 * "Active documentation" = docs that state current truth and are therefore binding.
 *
 * docs/archive/** is deliberately EXCLUDED: it is preserved historical material, explicitly
 * marked stale and non-authoritative. Holding it to current-truth rules would be wrong — the
 * whole point of archiving it was to stop it being read as current.
 *
 * Runtime trees (portal/, agent/, realtime/backend/src/) are also excluded: Phase 1A is
 * forbidden to modify them, and several carry stale path comments that must be fixed in a
 * runtime sprint (tracked in docs/PHASE_1A_GAPS_AND_NEXT_SPRINT.md).
 */
const ACTIVE_DOC_ROOTS = [
  'CLAUDE.md',
  'README.md',
  'DEPLOYMENT.md',
  // The repo-root work queue (what is left to build, in order). It is a QUEUE, not a status ledger —
  // status stays in docs/MILEPOST_PRODUCT_ROADMAP.md. Registered here because a tracked, non-archived
  // markdown file that no guard scans fails the coverage self-test in docs_paths.test.js.
  'NEXT.md',
  'docs',
  // Active docs that live outside docs/. Omitting these silently narrowed the guard: it asserted
  // "no active documentation contains a stale path" while never opening these four files.
  // `trackedMarkdown()` + the coverage self-test in docs_paths.test.js now keep this list honest.
  'realtime/PHASE1-SPEC.md',
  'realtime/PROTOCOL.md',
  'realtime/backend/README.md',
  'relay/README.md',
  // Phase 1C signing pipeline guide. It lives under agent/ but is active documentation (it states
  // current signing policy and the CLOSED gate), so it is held to the same current-truth rules.
  'agent/signing/README.md',
  // Phase 7 macOS agent module README — active documentation (states the live install procedure and
  // the slice-7.1 scope), held to the same current-truth rules.
  'agent-mac/README.md',
  // Linux L1 module README — active installation, packaging, service-account, and default-off
  // deployment guidance. It is subject to the same current-truth path and secret guards.
  'agent-linux/README.md',
  // Operational artifacts installed OUTSIDE the portal (marketing-root compatibility files). Their
  // README states a live production installation procedure, so it is active documentation and is held
  // to the same current-truth rules — a stale path there would be copied onto a live server by hand.
  'ops',
  // MC → Milepost DB tunnel as-built record. It states the LIVE production tunnel architecture and the
  // exact deployed unit/paths on the coastline VM — active documentation, same current-truth rules.
  'portal/public/mc-tunnel-kit/README.md',
  // Locally vendored onboarding assets: provenance, versions, checksums, and license pointers.
  'portal/public/assets/img/westy/README.md',
  'portal/public/assets/vendor/driver/README.md',
  // Phase 6.4 vendored xterm.js asset provenance — versions + checksums used by the live terminal page.
  'portal/public/assets/vendor/xterm/README.md',
];
const EXCLUDED_DIRS = new Set(['archive', 'node_modules', '.git']);

/** Every active-documentation markdown file, as { relPath, text }. */
function activeDocs() {
  const out = [];

  const walk = (abs, rel) => {
    for (const entry of fs.readdirSync(abs, { withFileTypes: true })) {
      if (entry.isDirectory()) {
        if (EXCLUDED_DIRS.has(entry.name)) continue;
        walk(path.join(abs, entry.name), `${rel}/${entry.name}`);
      } else if (entry.name.endsWith('.md')) {
        const p = path.join(abs, entry.name);
        out.push({
          relPath: `${rel}/${entry.name}`.replace(/^\/+/, ''),
          text: fs.readFileSync(p, 'utf8'),
        });
      }
    }
  };

  for (const root of ACTIVE_DOC_ROOTS) {
    const abs = path.join(REPO_ROOT, root);
    if (!fs.existsSync(abs)) continue;
    if (fs.statSync(abs).isDirectory()) walk(abs, root);
    else out.push({ relPath: root, text: fs.readFileSync(abs, 'utf8') });
  }

  return out;
}

/**
 * Every git-tracked markdown file that is NOT archived — the set the doc guards ought to cover.
 * Used by the coverage self-test so a new doc directory cannot silently escape the guards.
 * Returns null when git is unavailable (caller self-skips).
 */
function trackedMarkdown() {
  let out;
  try {
    out = execFileSync('git', ['ls-files', '*.md'], { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (_) {
    return null;
  }
  return out
    .split(/\r?\n/)
    .map((s) => s.trim())
    .filter(Boolean)
    .filter((p) => !p.startsWith('docs/archive/'));
}

/**
 * Serialize tests that share the checkout `portal/config/config.php` SENTINEL path.
 *
 * node:test runs each guard FILE in its own child process, and two guard files
 * (phase4a2_containment, phase4_readiness_audit) both write/remove a sentinel config.php at the
 * same path to prove their PHP suites never touch it. Unserialized, one file's cleanup can vanish
 * the sentinel mid-assertion in the other — an intermittent, innocent-PR-reddening race (observed
 * twice on 2026-07-19). The lock lives in the OS tmpdir (never inside the checkout), uses mkdir as
 * the atomic primitive, and steals locks older than 3 minutes so a killed process cannot wedge the
 * suite. Synchronous on purpose — the sentinel test bodies are synchronous.
 */
function withCheckoutConfigLock(fn) {
  const os = require('node:os');
  const crypto = require('node:crypto');
  const key = crypto.createHash('sha256').update(REPO_ROOT).digest('hex').slice(0, 12);
  const lockDir = path.join(os.tmpdir(), `mp-sentinel-lock-${key}`);
  const STALE_MS = 180000;
  const deadline = Date.now() + STALE_MS;
  for (;;) {
    try { fs.mkdirSync(lockDir); break; } catch (e) {
      if (e.code !== 'EEXIST') throw e;
      try {
        if (Date.now() - fs.statSync(lockDir).mtimeMs > STALE_MS) {
          try { fs.rmdirSync(lockDir); } catch (_) { /* raced another stealer */ }
          continue;
        }
      } catch (_) { continue; /* lock vanished between mkdir and stat — retry immediately */ }
      if (Date.now() > deadline) throw new Error('checkout-config sentinel lock: timed out waiting for the other guard file');
      Atomics.wait(new Int32Array(new SharedArrayBuffer(4)), 0, 0, 100 + (process.pid % 97));
    }
  }
  try { return fn(); } finally { try { fs.rmdirSync(lockDir); } catch (_) { /* already stolen as stale */ } }
}

/** Iterate a document's lines as { n, line }, skipping any line carrying `marker`. */
function lines(text, marker) {
  return text
    .split(/\r?\n/)
    .map((line, i) => ({ n: i + 1, line }))
    .filter(({ line }) => !(marker && line.includes(marker)));
}

/**
 * Thrown when the change set cannot be determined and the guard must FAIL rather than skip.
 * The security guards use this to fail closed in CI.
 */
class ChangeSetError extends Error {}

/**
 * Default git runner. Returns { ok, out } so a genuine command FAILURE (non-zero exit / spawn error) is
 * distinguishable from a command that SUCCEEDED with empty output (a valid "nothing changed"). Injectable
 * so the fail-closed behaviour can be unit-tested without a real git.
 */
function defaultRunGit(args) {
  try {
    return { ok: true, out: execFileSync('git', args, { cwd: REPO_ROOT, encoding: 'utf8' }) };
  } catch (_) {
    return { ok: false, out: '' };
  }
}

/** A full 40-char hex commit SHA. */
const SHA_RE = /^[0-9a-f]{40}$/i;
const ZERO_SHA = '0000000000000000000000000000000000000000';

/**
 * Read and parse the GitHub event payload. GitHub writes the event JSON to GITHUB_EVENT_PATH on every run.
 * Throws (caught by the caller and turned into a fail-closed error) if the path is unset, the file is
 * unreadable, or the JSON is malformed. Injectable for the self-tests.
 */
function defaultReadEvent(env) {
  const p = env.GITHUB_EVENT_PATH;
  if (!p) throw new Error('GITHUB_EVENT_PATH is not set');
  return JSON.parse(fs.readFileSync(p, 'utf8'));
}

/**
 * The set of files that make up this run's change set: the committed diff against the correct base, plus
 * staged / untracked / unstaged-tracked (all empty after a clean CI checkout, kept for local runs). This
 * is what the secret and prohibited-artifact guards scan, so its integrity is a security property.
 *
 * EVENT-AWARE BASE (M1). The base a change set is measured against depends on the EVENT, not on a fixed
 * ref. The old merge-base-with-main approach was correct for pull_request but VACUOUS on push-to-main:
 * after a push, origin/main already points at HEAD, so `merge-base HEAD origin/main` collapses to HEAD and
 * `HEAD...HEAD` finds nothing — a secret introduced by a merge or direct push would sail through a green
 * push run. So in CI we read the exact base from GitHub's event payload:
 *
 *   - pull_request     → event.pull_request.base.sha, diffed DIRECTLY against HEAD (the checkout is the
 *                        merge ref, so base→HEAD is exactly the PR's changes).
 *   - push             → event.before (the prior tip), diffed directly against HEAD — captures every
 *                        commit in a multi-commit push. NOT origin/main, which may already equal HEAD.
 *   - workflow_dispatch→ no change range exists; fall back to the branch-relative merge base. An empty
 *                        committed set on a manual main run is acceptable (nothing new is being evaluated).
 *
 * FAIL-CLOSED IN CI (F3, still). Any unreadable/malformed event, any missing/malformed/zero/unresolvable
 * base SHA, or any failed git command THROWS in CI — never null, never an empty list, never a silent
 * fallback from a malformed event base to origin/main. Locally (not CI), a genuinely unavailable git
 * returns null so a developer can skip.
 *
 * SAFETY. Every SHA/ref is validated (40-hex) and passed as an execFile ARGUMENT — never concatenated into
 * a shell string — and each event base is verified to resolve to a real commit before it is used. No fetch
 * or network call is made here; providing enough history (fetch-depth: 0) is the workflow's job.
 *
 * `runGit` / `env` / `readEvent` are injectable purely for the self-tests.
 */
function computeChangedFiles(runGit = defaultRunGit, env = process.env, readEvent = defaultReadEvent) {
  const ci = env.GITHUB_ACTIONS === 'true';
  const failClosed = (msg) => { if (ci) throw new ChangeSetError(msg); return null; };

  // Is git usable at all? This fails only when git is missing or we are not inside a work tree.
  if (!runGit(['rev-parse', '--git-dir']).ok) {
    return failClosed('git is not available in CI — the change-set security guards must not silently skip');
  }

  const eventName = ci ? (env.GITHUB_EVENT_NAME || '') : '';
  let base = null;
  let exactBase = false; // an exact event base uses a DIRECT base→HEAD diff; a merge base uses three-dot.

  if (eventName === 'pull_request' || eventName === 'push') {
    // Read the exact base from the event payload. A read/parse failure is fatal in CI.
    let event;
    try {
      event = readEvent(env);
    } catch (e) {
      return failClosed(`could not read the ${eventName} event payload (GITHUB_EVENT_PATH): ${e.message}`);
    }
    if (!event || typeof event !== 'object') {
      return failClosed(`the ${eventName} event payload was empty or not an object`);
    }

    let sha;
    if (eventName === 'pull_request') {
      sha = event.pull_request && event.pull_request.base && event.pull_request.base.sha;
    } else {
      sha = event.before;
      if (sha === ZERO_SHA) {
        return failClosed('push event.before is the all-zero SHA (branch creation): no prior tip to scope the change set against');
      }
    }
    if (!SHA_RE.test(String(sha == null ? '' : sha))) {
      return failClosed(`the ${eventName} event base SHA is missing or malformed: ${JSON.stringify(sha)}`);
    }
    // Verify the base resolves to a commit in THIS checkout (fetch-depth must be deep enough).
    if (!runGit(['rev-parse', '--verify', '--quiet', `${sha}^{commit}`]).ok) {
      return failClosed(`the ${eventName} event base ${sha} does not resolve to a commit in the checkout (fetch-depth too shallow?)`);
    }
    base = sha;
    exactBase = true;
  } else {
    // workflow_dispatch in CI, or any local run: branch-relative merge base.
    const candidates = [];
    const baseRef = (env.GITHUB_BASE_REF || '').trim();
    if (baseRef) candidates.push(`origin/${baseRef}`, baseRef);
    candidates.push('origin/main', 'main');
    for (const ref of candidates) {
      const mb = runGit(['merge-base', 'HEAD', ref]); // ref is an argv element, never shell-interpolated
      if (mb.ok && mb.out.trim()) { base = mb.out.trim(); break; }
    }
    if (!base) {
      return failClosed(
        'Could not resolve a base commit to diff against (tried: ' + candidates.join(', ') + '). The secret ' +
        'and prohibited-artifact guards must FAIL CLOSED, not skip. Ensure the workflow checks out enough ' +
        'history (fetch-depth: 0) and that the base branch is present.'
      );
    }
  }

  // Committed diff: an exact event base is compared DIRECTLY (git diff base HEAD), so a base that equals a
  // merge-base cannot collapse the range to nothing; a merge base keeps the three-dot form.
  const committedArgs = exactBase
    ? ['diff', '--name-only', base, 'HEAD']
    : ['diff', '--name-only', `${base}...HEAD`];

  // In CI a failure of ANY category is fatal: an unknown category must never silently become empty.
  const categories = {
    committed: committedArgs,
    staged: ['diff', '--name-only', '--cached'],
    untracked: ['ls-files', '--others', '--exclude-standard'],
    unstaged: ['diff', '--name-only'],
  };
  const parts = [];
  for (const [label, args] of Object.entries(categories)) {
    const r = runGit(args);
    if (!r.ok) {
      return failClosed(`the '${label}' git command failed in CI; refusing to report a possibly-empty change set`);
    }
    parts.push(r.out);
  }

  return [...new Set(parts.join('\n').split(/\r?\n/).map((s) => s.trim()).filter(Boolean))];
}

/**
 * Files changed on this run relative to the correct event base. Returns null only when git is genuinely
 * unavailable AND we are not in CI (the caller may then skip). In CI it never returns null — it throws.
 */
function changedFiles() {
  return computeChangedFiles();
}

module.exports = {
  REPO_ROOT, activeDocs, trackedMarkdown, lines,
  changedFiles, computeChangedFiles, ChangeSetError, defaultReadEvent,
  CURRENT_PRODUCTION_SHA, HISTORICAL_PRODUCTION_SHAS,
  withCheckoutConfigLock,
};
