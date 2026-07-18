# Milepost — EC2 migration inventory (CLOSEOUT)

**Produced 2026-07-17 from measured production facts; closed out on migration completion (2026-07-17).**
Secret-free by construction: no credentials, IP addresses, private keys, tokens, client identities, or agent
identities appear here. Database and account **names are deliberately withheld** — only shapes, counts and
sizes are recorded.

**Migration status: COMPLETE (founder-confirmed 2026-07-17).** Production runs on **AWS EC2 — Ubuntu 24.04
LTS, Apache, PHP, MySQL 8.0.46 — at `https://support.8westit.com`**; there is no cPanel and no LiteSpeed. The
EC2 data volume is mounted beneath `/srv/8west`; MySQL and operational logs use the data-volume design. The
migrated application content derives from accepted production
`28b8d537fa7ef8e2f2a813b980ce34b7cb27bf15`. Mission Control's read-only database connection to the EC2 MySQL
service is operational.

**This closeout does NOT make EC2 an accepted protected-deployment baseline.** That requires a **read-only
post-cutover audit** and a **controlled adoption** (Phase 1E.2, Prompt 2). The sections below are now the
**measured HostGator source facts (historical)** plus their EC2 migration notes; they are preserved as the
record the migration was executed against.

## 0. Verification matrix

The single most load-bearing distinction in this closeout is **what is founder-confirmed vs. what the
read-only EC2 audit must still measure vs. what remains an unresolved secret vs. what is only historical
HostGator fact.** Do not collapse these.

### 0.1 Founder-confirmed EC2 facts (authoritative; the audit re-verifies, it does not discover)

| item | founder-confirmed value |
|---|---|
| platform | AWS EC2, Ubuntu 24.04 LTS, Apache, PHP, MySQL 8.0.46; no cPanel, no LiteSpeed |
| production URL | `https://support.8westit.com` |
| application root | `/srv/8west/apps/milepost/current` |
| Apache DocumentRoot | `/srv/8west/apps/milepost/current/public` (application root + `/public`) |
| external application-log location | `/srv/8west/logs/applications` |
| canonical cron definition | `/etc/cron.d/milepost` (the five canonical scripts) |
| data volume | mounted beneath `/srv/8west`; MySQL + operational logs on the data volume |
| Mission Control read-only DB connection | operational against the EC2 MySQL service |

### 0.2 The read-only EC2 audit MUST measure these (do NOT assume from the above)

| item | why it must be measured on the running EC2 host |
|---|---|
| live DocumentRoot from the SAPI | re-verify `/srv/8west/apps/milepost/current/public` from `$_SERVER['DOCUMENT_ROOT']`, not inferred |
| deployable-tree match to `28b8d537…` | the adopt step requires the live `lib/public/resources/cron` to byte-match the accepted baseline exactly |
| `.user.ini` support under Apache | whether Apache/PHP-FPM honors the per-directory `.user.ini`, and where the effective `error_log` resolves |
| external log routing (web + CLI) | confirm diagnostics land in `/srv/8west/logs/applications`, outside every deployable + web tree; a stray `error_log` inside the tree blocks every deploy |
| ownership / modes | app files owned by the app user; deployable dirs 750/755, files 644/755; deploy state/backups/locks OUTSIDE the app root with restrictive modes |
| deploy state directory | that `/srv/8west/apps/milepost/deploy-state/` exists, is outside the app root, and is writable only by the deploy account |
| cron header vs `/etc/cron.d/milepost` | that the live cron definition matches the canonical five and carries external-log flags (no split-brain) |
| `config.php` presence + mode | present at `<app-root>/config/config.php`, mode 644, never web-served |

### 0.3 Unresolved credential / secret items (do NOT mark resolved without evidence)

| item | status |
|---|---|
| `service_secret` rotation | **NOT rotated** — blocked on identifying/authorizing the realtime host; the only remotely exploitable class |
| production database credential | **UNRESOLVED — not verified as replaced or rotated.** The strategy is a NEW credential created at EC2 cutover with the exposed HostGator credential **never copied**; replacement is **not confirmed by operator evidence**, and any DB-credential change is Mission Control-coordinated. Consistent with the incident record §6 ("Database credential — NOT ROTATED"); migration completion does not by itself prove the credential was replaced |
| quarantines + rotation snapshot | contain compromised material; **private storage only**, never a public bucket |

### 0.4 Historical HostGator facts (measured; preserved as the migration source, NOT the current target)

The tables in §1–§6 below are the **measured HostGator state as of 2026-07-17**. They are historical: the
HostGator paths (`public_html/8westit/webapp/portal…`, `/home1/qygiabte/…`) are **no longer the production
target**. They remain here as the record the migration was executed from, and as the shapes the EC2 target
reproduces.

### 0.5 Post-cutover operator-confirmed events (2026-07-17)

Two operational events on the live EC2 host are recorded here as **operator-confirmed**. They are secret-free
by construction: no IP addresses, CIDRs, security-group identifiers, certificate material, keys, or tokens
appear. They are **runtime recovery actions on the host, performed outside this repository** — the Phase 1E.2
repository-preparation sprint made no host, DNS, Apache, or security-group change (see
[`../PHASE_1E2_EC2_REBASELINE_AND_DEPLOY_RETARGET.md`](../PHASE_1E2_EC2_REBASELINE_AND_DEPLOY_RETARGET.md) §8).

| # | event | operator-confirmed state |
|---|---|---|
| 1 | `support.8westit.com` HTTPS virtual-host / certificate routing | A missing HTTPS virtual host had caused the wrong certificate/site to be served; the HTTPS virtual-host / certificate routing was **repaired**, and **HTTPS was verified** serving Milepost from EC2. |
| 2 | Temporary broad SSH ingress used for recovery | The temporary broad SSH ingress opened for the recovery was **removed afterward**. |

**Accuracy constraints on these two events — do not overstate them:**

- **The security-group ingress removal is NOT verified by the protected-deployment audit.** That audit does
  not inspect AWS security-group state. Confirming the temporary broad SSH ingress is gone requires a
  **separate read-only AWS console / API verification step** (record its result when performed).
- **These events do NOT constitute or prove the protected-deployment audit or the controlled adoption.** The
  read-only post-cutover audit and the state-only adopt (Phase 1E.2, Prompt 2) are still **not performed**;
  the migrated EC2 tree remains **not** an accepted protected-deployment baseline.
- **Do not claim a deployment-state file does or does not exist on EC2.** Its presence or absence is
  **unverified** until the read-only audit measures it.
- **Migration completion does not by itself prove secret replacement or rotation.** The `service_secret` and
  the production database credential remain **unresolved** (§0.3); nothing here changes that.
- The read-only audit must still **re-verify the live DocumentRoot from the SAPI** (§0.2) after the
  virtual-host repair; the repair affects Apache virtual-host / TLS routing, not the deployable tree.

---

## 1. Application

| item | measured state | migration note |
|---|---|---|
| **Canonical portal** | `public_html/8westit/webapp/portal`, deployed at `28b8d537…` | The deploy ships only `portal/{lib,public,resources,cron}`. Reproduce that boundary on EC2. |
| **Vhost DocumentRoot** | **`…/webapp/portal/public`** (measured from the live SAPI) | **Load-bearing.** `portal/public/.user.ini` works *only because* DocumentRoot is exactly `portal/public`. If EC2 serves a different root, the PHP-diagnostics fix silently stops applying. |
| **`portal/public/.user.ini`** | tracked; sets `log_errors=On`, `display_errors=Off`, `error_log=<absolute path outside every public tree>` | **Intent must survive the move.** The point is that PHP must never write `error_log` into the deployed tree. On EC2, prefer setting this in the **pool/php.ini** (an EC2-controlled path) rather than relying on a per-directory file — then keep the `.user.ini` as defence in depth. |
| **Compatibility redirect** | `ops/marketing-root-compat/metrics_history.php` — installed at the **marketing root**, not the portal | Migrates with the **marketing site**, not the portal. Never install into `portal/public/`. Bounded procedure in that directory's README. |
| **Canonical installer templates** | `portal/installers/` — `agent-template-full.msi`, `agent-template-lite.msi`, `README.txt` | **Outside DocumentRoot** and must stay outside on EC2 (verified: they return 404 over HTTPS). ~24 MB. |
| **Public root installers** | `8westit/installers/` — 3 MSIs, ~49 MB, publicly served | **UNRESOLVED — do not silently carry forward.** They are *not* byte-duplicates of the canonical templates, and one has no canonical counterpart. Retirement is blocked on access evidence. Decide before cutover. |
| **Cron scripts** | `portal/cron/{metrics_rollup,alerts_dispatch,patch_rollout,script_dispatch,automation_run}.php` | All five run from the canonical portal. Schedules and flags in §5. |
| **PHP** | **8.3.32** | Required extensions all present today: `PDO, pdo_mysql, mbstring, json, openssl, curl, hash, filter, session, date, fileinfo, zip, intl, sodium` (**0 missing**). Pin 8.3.x on EC2. |
| **Web server** | LiteSpeed (LSAPI), runs as the account user | EC2 will differ (nginx/php-fpm or Apache). **Re-verify**: `.user.ini` support, `.htaccess` semantics, and that `lib/`, `config/`, `db/` stay outside DocumentRoot. |
| **Writable paths** | portal tree writable by the app user; `~/php-runtime-logs` **700**, log file **600** | Recreate the external log directory **outside** every web root, same modes. |
| **Ownership / modes** | config.php **644**, owned by the app user; deployed dirs 750/755 | Preserve. Do not widen. |
| **External logging** | web: absolute path via `.user.ini`. **CLI: still RELATIVE** unless `-d error_log=…` is passed | On EC2, set an absolute `error_log` **globally** (php.ini) so CLI and web are covered without per-cron flags. |
| **Deploy receiver** | `~/milepost-deploy/` + `~/milepost-deploy-state/`, **outside `public_html`**, restricted SSH forced command | The boundary must be reproduced: receiver, backups and state **must resolve outside** the web root. |
| **Quarantines** | `~/milepost-quarantine/**` (5 roots, 77 files, mode 700) | **MUST NOT migrate into any public storage.** Contains the exposed archive and retired artifacts. Move only to private storage, or leave behind deliberately. |
| **Rotation snapshot** | `~/milepost-secret-rotation/**` (mode 700) | Contains the **compromised** pre-rotation config. Private storage only; never to a public bucket. |

## 2. Database

| item | measured state |
|---|---|
| engine | **MySQL 8.0.46-37 (Percona)**, InnoDB |
| charset / collation | **`utf8mb4`** / **`utf8mb4_0900_ai_ci`** — single collation across all tables |
| server time zone | **`+00:00`** — the app pins the session to UTC and stores UTC `DATETIME`s |
| `sql_mode` | includes `ONLY_FULL_GROUP_BY, STRICT_TRANS_TABLES, NO_ZERO_IN_DATE, NO_ZERO_DATE, ERROR_FOR_DIVISION_BY_ZERO` |
| tables | **31** |
| approximate size | **~33.3 MB** (19.2 MB data + 14.2 MB index) |
| rows | **~268,600** total |
| views / triggers / routines / events | **0 / 0 / 0 / 0** |
| foreign keys | **39** |

**Row distribution** (schema names, not identities): `agent_metric_samples` ~262,680 dominates; then
`agent_metric_rollup` ~5,104, `audit_log` ~316, `alert_deliveries` ~152, `service_nonces` ~88, `alerts` ~79,
`jobs` ~41, `alert_state` ~38, `enrollment_keys` ~19, `agents` ~7.

**Migration implications**

- **No views/triggers/routines/events** ⇒ a plain logical dump is sufficient; no `SUPER`/`log_bin_trust_function_creators` dance.
- **39 FK constraints** ⇒ restore with FK checks deferred, or dump with consistent ordering. Milepost's own
  rule already applies: **FK constraint names must be unique per database** (MySQL 8 enforces it).
- **Target must be MySQL 8.0.x.** MariaDB is **not** acceptable — the codebase is explicitly MySQL-8-only
  (`ADD COLUMN IF NOT EXISTS` is MariaDB-only and fails live), and reserved-word behaviour differs.
- Match `utf8mb4_0900_ai_ci` exactly — it is a **MySQL 8** collation with no MariaDB equivalent.
- Set the EC2 server (or session) time zone to **UTC**; the app assumes it.
- **Size is trivial (~33 MB)** — dump/restore is minutes, not a streaming-replication project. Telemetry is
  ~98% of the rows and is *prunable*: `metrics_rollup` retention means a cutover could ship a smaller raw tier.

### New EC2 database account — requirements

**The exposed HostGator credential must NEVER be copied to EC2.** It is compromised (see the incident
record). Create a **new** account at cutover with the **same privilege shape**, measured as:

| property | current shape (to reproduce, not to copy) |
|---|---|
| privileges | **`ALL PRIVILEGES` on exactly ONE database** |
| server-wide grant (`*.*`) | **no** (only the mandatory `USAGE` placeholder) |
| admin privileges (`SUPER`/`FILE`/`PROCESS`/`RELOAD`) | **no** |
| `WITH GRANT OPTION` | **no** |
| host scope | **`localhost`-only** |

**Recommendation:** EC2 is an opportunity to *narrow* this. `ALL PRIVILEGES` includes DDL the running app
does not need — migrations are applied by a separate protected mechanism. Consider an application account
with DML only (`SELECT, INSERT, UPDATE, DELETE`) plus a distinct migration account holding DDL. If the
database is a separate instance (e.g. RDS), `localhost`-only is impossible; replace that control with a
**security group restricted to the app host** and TLS — do not silently drop the constraint.

## 3. Realtime

| item | state |
|---|---|
| verified host | **NOT VERIFIED.** `rt.8westit.com` measured as: one public A record, **Linode**, TLS `CN=rt.8westit.com` (Let's Encrypt, valid to 2026-10-04), edge reports `openresty`, **distinct from HostGator**. Runtime/checkout/service-manager remain **UNKNOWN** — see the RT deployment record §0. |
| migrates with the portal? | **NO — it is separate infrastructure today** (different provider, different host). Migrating the portal to EC2 does **not** move it. Whether it *should* move is an open decision. |
| database use | **none.** The RT backend declares **no DB driver and imports none**; it persists only via the portal's signed `/api/svc/metrics_snapshot.php`. Nothing to migrate database-wise. |
| connectivity | portal → RT over **HTTPS**; agents → RT over **WSS**. EC2 egress must reach it; agents must keep reaching it. |
| `service_secret` storage | portal: `config.php`. RT: environment variable (`MILEPOST_SERVICE_SECRET`, 64-hex, validated at startup, redacted in its logger). **Symmetric; no current+previous validation.** |
| health checks | portal `rt_call()` returns null when disabled/unconfigured — real-time is **purely additive** and degrades to HTTPS polling. `metrics_snapshot.php` is RT's **only** persistence path, so a mismatch window loses RT-path metrics. |
| cutover implication | **`service_secret` rotation is a prerequisite, and it is BLOCKED** (host not authorized). If the portal's `base_url` changes at cutover, the RT side's portal URL must change **with** it — a second coordinated edit on a host we cannot currently reach. **Resolve the RT host before EC2 cutover, not during it.** |

## 4. Networking

| item | requirement |
|---|---|
| public ports | **443** (portal HTTPS). **80** only to redirect to HTTPS (`force_https` is on). |
| database | **MUST NOT be publicly reachable.** Today it is `localhost`-only. On EC2: private subnet / security group scoped to the app host; never 0.0.0.0/0 on 3306. |
| portal → realtime | outbound **HTTPS** to the RT endpoint. |
| agents → realtime | inbound **WSS** at the RT endpoint (unchanged by the portal move). |
| agents → portal | inbound **HTTPS** to the portal endpoint. |
| **Mission Control** | **Separately coordinated requirement.** MC holds a **live read-only grant** on the Milepost database, which must remain operational and read-only. Milepost cannot see MC's account (one grantee visible; `mysql.user` unreadable) — separation is **INDETERMINATE** from this side. **Any EC2 database cutover breaks MC's connection unless coordinated first.** This is a Mission Control project action; no procedure is invented here, and MC must not be accessed from Milepost. |
| DNS | `support.8westit.com` (portal) **has cut over to EC2** and serves Milepost over HTTPS (the HTTPS virtual-host/certificate routing was repaired and HTTPS verified — see §0.5). `8westit.com`/blog (marketing) cutover status is tracked separately; `rt.8westit.com` **must not** change. Any **further** DNS change (e.g. the marketing site, or a database endpoint) stays authorization-gated, and any database endpoint change is **Mission Control-coordinated**. |

## 5. Operational

**Cron cutover.** Five Milepost crons, all canonical, each carrying explicit external-logging flags:

| script | schedule | notes |
|---|---|---|
| `metrics_rollup.php` | `*/15` | no redirect ⇒ output reaches `MAILTO` |
| `alerts_dispatch.php` | `*/23` | appends to a log, then `>/dev/null 2>&1` (so the log stays empty — a known red herring) |
| `patch_rollout.php` | `*/15` | `>/dev/null 2>&1` |
| `script_dispatch.php` | `*/17` | no redirect |
| `automation_run.php` | `*/24` | no redirect |

`MAILTO` is set. On EC2, prefer a **global absolute `error_log`** so the per-cron `-d` flags become
redundant; keep the schedules and redirections identical unless deliberately changed. **A cron header comment
is an instruction an operator copies** — that is how the split-brain happened; keep them canonical
(`tests/repo/core_cron_canonicalization.test.js` enforces it).

**Logs.** Web + CLI diagnostics must land **outside every deployable and public tree** (today
`~/php-runtime-logs`, dir 700 / file 600). This is not cosmetic: a stray `error_log` inside the deployed tree
**blocks every protected deployment** in both audit and deploy mode.

**Backups.** Logical DB dump (small, no routines/triggers) + the portal tree + `config.php` (secret —
private storage, mode 600, never a public bucket). **Never place a backup inside a web root** — that is the
root cause of the 2026-07 incident.

**TLS.** Let's Encrypt today. On EC2: ACM+ALB or certbot. Preserve `force_https`.

**Monitoring.** Reproduce: deployment audit (drift gate), external PHP log, telemetry freshness
(`agent_metric_samples` newest), and the invariants below.

**Rollback.** Keep HostGator serving until EC2 is accepted; DNS TTL low before cutover; do not decommission
until §6 conditions are met.

## 6. Final HostGator decommission conditions

Decommission only when **all** hold:

1. EC2 portal accepted and serving with a **new** database credential — the exposed one **never copied**;
2. Mission Control's read-only access re-established against the new database and **confirmed by MC**;
3. `service_secret` rotated (requires the RT host to be identified and authorized);
4. root installer question resolved (retired or deliberately carried forward);
5. all quarantines and the rotation snapshot relocated to **private** storage or deliberately destroyed with
   founder sign-off — they contain compromised material and must never land in public storage;
6. agents confirmed reporting to the EC2 portal;
7. a rollback window has elapsed with no regression.
