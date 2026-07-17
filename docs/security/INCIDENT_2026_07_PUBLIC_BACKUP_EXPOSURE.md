# Security incident — public backup archive exposed Milepost secrets (2026-07)

**Status: CONTAINED. Remediation PARTIAL. Two secret classes remain compromised.**

This record contains **no secret values and no secret-derived fingerprints**. Every comparison below is
reported only as SAME / DIFFERENT / NOT DETERMINABLE.

---

## 1. What happened

A `.zip` backup archive sat at the **8 West IT marketing root** and was served to anonymous callers over
HTTPS with **HTTP 200**. Its index contained a Milepost `config/config.php` — i.e. the **production database
credential**, **`app_secret`**, and **`service_secret`**.

A second, smaller archive was also public. It contained marketing assets only — **no** `config.php`.

**Why it was reachable.** The marketing `.htaccess` restricts only a list of known file extensions; the
archive had **no extension**, so no rule matched it. Neighbouring paths were correctly protected
(`/error_log`, `/.htaccess`, `/lib/`, `/config/`, and the MSIs under `/config/` all return **403**), which is
precisely why this one file went unnoticed: everything around it was denied.

## 2. Dates

| event | date (UTC) |
|---|---|
| archive placed at the marketing root (file mtime) | **2026-07-02** |
| exposure contained (moved out of `public_html`) | **2026-07-17 ~08:48** |
| **exposure window** | **~15 days** |
| `app_secret` rotated | **2026-07-17 09:20** |

## 3. Affected secret classes

| class | exposed? | live at containment? |
|---|---|---|
| production database credential | **yes** | **yes** — verified SAME as the live value |
| `app_secret` | **yes** | **yes** at the time — verified SAME, since **rotated** |
| `service_secret` | **yes** | **yes** — verified SAME as the live value |

**Treat all three as compromised.** The exposure is **not** historical: an in-memory comparison confirmed the
archived copy's secrets matched the values that were live in production.

## 4. Containment (complete)

Both archives were **moved intact** — never opened, extracted, read, or printed — into a private
mode-700 quarantine **outside `public_html`**, files mode 600, with bytes, mtimes and SHA-256 preserved and a
verified move-map. **Nothing was deleted.** Both public URLs now return **404** (verified by GET and HEAD). A
search by filename **and** by SHA-256 found **no duplicate copies** elsewhere under `public_html`.

## 5. Evidence review — the exposure cannot be cleared

Aggregate-only review of the window found **no sign of misuse**: the audit log is consistent with normal
operator activity, **jobs are unchanged at 41/41** (the highest-impact surface a `service_secret` holder could
reach is job creation), approvals are **0**, enabled schedules **0**, enabled automations **0**, and no
automation or AI gate was enabled. Two items are for founder confirmation only, both plausibly ordinary work:
one user addition, and twelve enrollment-key/deployment-share creations.

**This is not an all-clear.** Readable access logs cover only **~1.5 of the ~15 exposed days**; roughly 13
days are **unlogged**. Within the logged window, the only requests to the archives were this investigation's
own probes. **Absence of evidence is not evidence of absence.** Separately, `information_schema.create_time`
is *not* usable as evidence of attacker DDL — InnoDB rewrites it on `ALTER`.

## 6. Remediation status

### `app_secret` — ✅ ROTATED (2026-07-17)

Rotation was **atomic and consequence-free** because `app_secret` had **no live consumer**:
`installer_delivery.mode` is absent and therefore resolves to `legacy`, and every consumer gates on
`mode !== 'immutable'` before reading it. Sessions and CSRF do **not** use it — sessions are PHP-native and
CSRF is a per-session random value. So no session, agent, enrollment, deployment-share, job, or approval
needed to remain valid across the change, and none was disturbed.

Exactly **one** configuration value changed: a structural diff showed 40 keys before and after, with
`CHANGED = [app_secret]`, `ADDED = []`, `REMOVED = []`. Old-vs-new = **DIFFERENT**; exposed-copy-vs-current =
**DIFFERENT**. A mode-600 rollback snapshot exists under a mode-700 directory outside `public_html`; it holds
the **compromised** value, so restoring it would reactivate a known-exposed secret and must be reported as
such. **Prefer roll-forward.**

> **If `installer_delivery.mode` is ever set to `immutable`, this analysis changes.** `app_secret` would then
> become live, and any future rotation would invalidate outstanding deployment-share tokens and install
> tickets. Re-assess before flipping that switch.

### `service_secret` — ❌ NOT ROTATED (blocked)

It is the **only remotely exploitable** class of the three: it is a symmetric shared secret guarding the
portal's `/api/svc/*` endpoints — **including job creation**, i.e. remote command execution — and it is
transmitted on every backend→portal call. There is **no current-plus-previous validation**, so rotation is a
hard cutover requiring **both** sides to change together.

**Blocker:** the realtime host cannot be authorized for connection. See
[`docs/deployment/MILEPOST_RT_DEPLOYMENT_RECORD.md`](../deployment/MILEPOST_RT_DEPLOYMENT_RECORD.md) §0 —
no authorized credential/alias exists, no host-key trust exists, and it cannot be proven **not** to be
Mission Control infrastructure from the Milepost side.

### Database credential — ❌ NOT ROTATED (deliberate; replaced at EC2 cutover)

**Mitigated, not resolved.** The account is **`localhost`-only** with `ALL PRIVILEGES` on **one** database —
no server-wide grant, no `SUPER`/`FILE`, no `GRANT OPTION`. A holder therefore **cannot authenticate remotely**
without first obtaining code execution on the host. That materially lowers, but does not eliminate, the risk.

**Strategy: it is not rotated on HostGator. It will be REPLACED by a newly created credential during the EC2
migration, and the exposed credential must NEVER be copied to EC2.** The exposed HostGator account is retired
with the HostGator instance itself.

## 7. Mission Control coordination — still required

Mission Control holds a **live read-only grant** on the Milepost database, which Milepost must preserve
(read-only, frozen). From the Milepost side the account separation is **INDETERMINATE**: only one grantee is
visible and `mysql.user` is unreadable. **Any database credential work — including the EC2 cutover — must be
coordinated with Mission Control as a separately authorized project action.** No Mission Control procedure is
invented here, and Mission Control was **not** accessed at any point in this incident.

## 8. Follow-ups

1. **Identify and authorize the realtime host** → unblocks `service_secret` rotation. *Highest priority: it is
   the only remotely exploitable compromised secret.*
2. **EC2 migration** replaces the database credential with a newly created one (never copied).
3. **Root installer retirement is still incomplete** — access evidence covers too short a window to prove no
   live direct-download dependency, so the public root installers were deliberately left in place.
4. **Consider a deny-by-default rule for the marketing root** rather than an extension allow-list; the root
   cause here was an allow-list that silently did not match an extensionless file.
