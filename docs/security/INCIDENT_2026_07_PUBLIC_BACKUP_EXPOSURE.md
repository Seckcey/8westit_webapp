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

### `service_secret` — ✅ ROTATED (2026-07-20)

It is the **only remotely exploitable** class of the three: it is a symmetric shared secret guarding the
portal's `/api/svc/*` endpoints — **including job creation**, i.e. remote command execution — and it is
transmitted on every backend→portal call. There is **no current-plus-previous validation**, so rotation is a
hard cutover requiring **both** sides to change together.

**The blocker cleared, and the rotation was executed and verified on 2026-07-20 (founder-authorized,
Frankie).** The realtime host was identified from the founder's hosting records: the Linode at
`173.255.206.232` (serving `rt.8westit.com` and `relay.8westit.com`), running the `milepost-rt` container
(portal-loopback `127.0.0.1:8090`, secret supplied via `backend/.env`). Mission Control is a **separate**
Linode (`45.33.125.99` / `mc.8westit.com`) and was not involved. Rotation followed the runbook's portal-first
hard cutover: a fresh `openssl rand -hex 32` value was set in the EC2 `config.php` (exposed value dead
portal-side from that instant), then the same value placed in `backend/.env` and the container force-recreated.

**Verified by evidence, not attestation.** The exposed/retired value fingerprints to
`sha256=bdc39a0448a503eaeb7fe0d771f02ab11b19847a8992ff9f564410c3b668b25d` (now dead). Post-rotation the
portal and the running container fingerprint **identically to each other and differently from the retired
value** (in-session verification, 2026-07-20); the container logged **no `401`/auth failures** over a
multi-minute window while making its periodic portal calls; and **live CPU/RAM telemetry resumed** on a device
page — the metrics-snapshot path is HMAC-signed with `service_secret`, so its flow proves the new secret
authenticates end to end. The retired-value fingerprint above is safe to record (the secret was already
public and is now dead); the live value and its fingerprint are **not** committed anywhere.

> **Prior status (pre-2026-07-20), preserved:** this class was **NOT ROTATED**, blocked because the realtime
> host could not yet be authorized for connection (no authorized credential/alias, no host-key trust, and it
> could not be proven **not** to be Mission Control infrastructure from the Milepost side — see
> [`docs/deployment/MILEPOST_RT_DEPLOYMENT_RECORD.md`](../deployment/MILEPOST_RT_DEPLOYMENT_RECORD.md) §0).
> The founders cleared that blocker by identifying the host from hosting records, as recorded above.

### Database credential — ✅ RESOLVED at EC2 cutover (verified 2026-07-20)

**Mitigated, not resolved** on HostGator: the account was **`localhost`-only** with `ALL PRIVILEGES` on **one**
database — no server-wide grant, no `SUPER`/`FILE`, no `GRANT OPTION` — so a holder **cannot authenticate
remotely** without first obtaining code execution on the host.

**Verified resolved on 2026-07-20 by direct inspection of the live EC2 MySQL.** The portal's account
(`…_admin@localhost`) shows `password_last_changed = 2026-07-17 13:20` — set fresh at EC2 cutover, **hours
after** containment (~08:48) and the point at which the exposed copy was last confirmed live. The exposed
password therefore no longer authenticates. **Documented nuance (honest):** the *username* (and the database
name) retain the historical `qygiabte_` account prefix — the **password** is new and was never copied, but
the username half was reused verbatim rather than freshly minted. Harmless (an attacker needs both halves, and
the password differs), recorded rather than smoothed over. No HostGator-era **host** grant survives:
`mysql.user` lists only `localhost` system/portal accounts plus Mission Control's read-only account. See §7.

## 7. Mission Control coordination — still required

Mission Control holds a **live read-only grant** on the Milepost database, which Milepost must preserve
(read-only, frozen). **Account separation is now CONFIRMED from the EC2 side (2026-07-20):** `mysql.user`
(readable on EC2, unlike HostGator) shows `mission_control_readonly@45.33.125.99` — a distinct account, scoped
to Mission Control's own host (`mc.8westit.com`), `password_last_changed 2026-07-18` (its post-cutover
reconnection), fully separate from the portal's `…_admin@localhost`. Any future database credential work must
still be coordinated with Mission Control as a separately authorized project action. Mission Control itself was
**not** accessed at any point.

## 8. Follow-ups

1. ~~**Identify and authorize the realtime host** → unblocks `service_secret` rotation.~~ **DONE 2026-07-20** —
   host identified (Linode `173.255.206.232`), rotation executed and verified (see §6).
2. ~~**EC2 migration** replaces the database credential with a newly created one (never copied).~~ **DONE** —
   fresh password set at cutover 2026-07-17, verified 2026-07-20 (see §6; username-prefix nuance recorded).
3. **Root installer retirement is still incomplete** — access evidence covers too short a window to prove no
   live direct-download dependency, so the public root installers were deliberately left in place.
4. **Consider a deny-by-default rule for the marketing root** rather than an extension allow-list; the root
   cause here was an allow-list that silently did not match an extensionless file.
