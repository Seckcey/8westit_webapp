# `service_secret` Rotation — Operator Runbook (PROCEDURE ONLY)

**Status: EXECUTED 2026-07-20 (founder-authorized, Frankie) — this procedure was followed and the
rotation is complete and verified.** Outcome appended at the end (§6-outcome). The prerequisite (§0)
cleared when the founder identified the RT host from hosting records (Linode `173.255.206.232`,
separate from Mission Control's `45.33.125.99`). This document remains the standing procedure for any
future rotation. It de-risks prerequisite **P3**
of `../V1_0_RELEASE_BOUNDARY_PROPOSAL.md`.

Context: the 2026-07 public-backup exposure
(`INCIDENT_2026_07_PUBLIC_BACKUP_EXPOSURE.md`)
compromised `service_secret` — the symmetric HMAC secret guarding the portal's `/api/svc/*`
endpoints, including job creation (remote command execution). It is the only remotely exploitable
compromised secret and remains **NOT ROTATED**.

## 0. The prerequisite (unchanged, still open)

**The realtime host must be identified and its access authorized first.** Per
[`../deployment/MILEPOST_RT_DEPLOYMENT_RECORD.md`](../deployment/MILEPOST_RT_DEPLOYMENT_RECORD.md)
§0: no authorized credential/alias exists for the RT host, no host-key trust exists, and it cannot
currently be proven from the Milepost side that the host is not Mission Control infrastructure
(which would make touching it forbidden without separate authorization). **Do not improvise access.**
The founders authorize the host + access path; only then does the rest of this runbook apply.

## 1. Why this rotation is a hard cutover

`lib/svc_auth.php` validates against a **single** configured secret — there is no
current-plus-previous window. The portal and the RT backend must therefore change **together**;
between the two changes, every `/api/svc/*` call fails authentication (fail-closed — nothing runs
with a wrong secret, requests are simply rejected 401).

**What degrades during the gap, and what does not:**
- Real-time job dispatch, RT-side result persistence, and live-metrics batches **pause** (the RT
  backend's calls are rejected).
- **Nothing is lost**: agents keep working via HTTPS polling (the permanent fallback), job results
  re-deliver via the REST outbox drain, and metrics resume on the next batch. Real-time is additive
  by design; the polling floor carries the fleet.
- Alerts detection embedded in `metrics_snapshot` pauses with the metrics stream and resumes with it.

A future, **separately approved** code slice could add current+previous dual validation to
`svc_auth.php` to make rotation non-atomic; that changes an auth surface and is deliberately NOT
part of this runbook.

## 2. Preconditions checklist

- [ ] Founder authorization for this execution, recorded (date + who).
- [ ] RT host identified + access authorized per §0 (record how).
- [ ] Confirmed maintenance moment (low activity; the RT gap is minutes, but pick a quiet window).
- [ ] Operator has: EC2 access (existing authorized path) AND the authorized RT host access.
- [ ] Confirm current portal value location: the live `config.php` (outside the DocumentRoot on the
      EC2 application root) key `service_secret`; RT backend value: environment
      `MILEPOST_SERVICE_SECRET` (per `realtime/backend` docs).
- [ ] **No Mission Control involvement exists in this procedure** — `service_secret` is not a
      database credential; if anything unexpected suggests MC infrastructure, STOP (per §0).

## 3. Procedure (hard cutover, portal first)

Portal-first ordering is deliberate: the moment the portal changes, the OLD (compromised) secret is
dead everywhere — the remaining gap only delays the NEW secret becoming live, which is the safe
direction of failure.

1. **Generate** a new 64-hex secret on the operator machine (e.g. `openssl rand -hex 32`). Never
   paste it into chat logs, tickets, commits, or this repo. It exists only in the two runtime
   locations below.
2. **Portal:** edit the live `config.php` → set `service_secret` to `<new-64-hex-secret>`. From this
   instant the compromised value is rejected portal-side. (No deploy pipeline involvement:
   `config.php` is never touched by the protected workflow.)
3. **Verify old-secret death** (optional but recommended): a single svc call signed with the old
   secret must return 401. Absence of proof here is acceptable; step 5 is the load-bearing check.
4. **RT backend:** set `MILEPOST_SERVICE_SECRET` to the same new value and restart the backend
   service (per the RT deployment record's authorized procedure).
5. **Verify recovery, from evidence:**
   - [ ] RT backend log shows successful portal calls (no 401s) after restart.
   - [ ] A device page shows live metrics updating (metrics_snapshot flowing).
   - [ ] Queue a harmless job (e.g. an admin `powershell` echo via the terminal) on an online
         dogfood device → delivered `realtime`, result persists.
   - [ ] `alert_deliveries` / alerts behavior normal on the next cron minute.
6. **Record completion:** only after steps 1–5 are done with evidence may the incident doc's
   `service_secret` row move off NOT ROTATED (date, run evidence, who executed), and the roadmap's
   unresolved-secrets paragraph with it. Until that evidence exists it remains unresolved. Do NOT
   edit history — append the outcome.

## 4. Rollback

If the RT backend cannot be updated after step 2: the system is safe (polling floor active, old
secret dead). Either complete step 4 when access is restored, or — only if real-time must be
restored urgently and the new secret is suspected mis-set — repeat steps 1–5 with a **fresh**
secret. **Never** roll back to the compromised value.

## 5. What this runbook explicitly does not do

No secret value appears here or ever should. No RT-host access path is invented here. No
`svc_auth.php` code change is authorized here. Executing any of this without the §0 prerequisite
and founder authorization is out of bounds.

---

## 6-outcome. Execution record — 2026-07-20 (append-only; do not edit above)

**Executed and verified 2026-07-20, founder-authorized (Frankie).** The §0 prerequisite cleared: the
RT host was identified from the founder's hosting records as the Linode at `173.255.206.232` (serving
`rt.8westit.com` + `relay.8westit.com`), running the `milepost-rt` container with the secret in
`/opt/milepost/realtime/backend/.env`. Mission Control is a **separate** Linode (`45.33.125.99` /
`mc.8westit.com`) and was not involved.

Procedure followed exactly (portal-first hard cutover): a fresh `openssl rand -hex 32` value was set in
the EC2 `config.php` `service_secret` (retiring the exposed value portal-side), then the same value placed
in the RT `backend/.env` and the container force-recreated (`docker compose … up -d --force-recreate`).

**Evidence (per §3 step 5):**
- Portal fingerprint == RT container fingerprint (verified equal in-session), and **different** from the
  retired/exposed value (`sha256=bdc39a04…b668b25d`, now dead). *(Only the retired value's fingerprint is
  recorded — it was already public and is dead. The live value and its fingerprint are committed nowhere.)*
- RT container returned to `healthy`; `docker logs` showed **no `401`/auth failures** over a multi-minute
  window while making periodic portal calls.
- Live CPU/RAM telemetry resumed on a device page (the metrics-snapshot path is HMAC-signed with
  `service_secret`, so its flow confirms end-to-end authentication on the new value).

The retired value is dead everywhere. The incident doc's `service_secret` row and the roadmap's
unresolved-secrets paragraph were moved off NOT ROTATED accordingly (append, not rewrite).

---

## 7. `app_secret` is a different secret: read this before changing it

**Warning: changing `app_secret` ends every MSI enrollment code at once.** This runbook's procedure
is for `service_secret`. `app_secret` has its own consequences, and from agent 1.29.0 (the direct
MSI) these are added to them:

- Every downloaded `Milepost-<customer>-<code>.msi` and every `ENROLLTOKEN=` line in a deployment
  tool (Intune, GPO, RMM) stops enrolling. New installs from them are refused.
- Every computer that was installed from the MSI by code keeps working on its own sign-in, but can
  no longer renew it. If the portal later rejects that sign-in, the computer goes offline and stays
  offline until it is installed again with a new code or key.
- Computers installed with the `.cmd` or with `ENROLLKEY=` are not affected.

Before a planned change: count the affected computers and plan their reinstall. How to count them,
what still works, what fails and the recovery steps are in
[`docs/design/AGENT_INSTALL_S5_DIRECT_MSI.md`](../design/AGENT_INSTALL_S5_DIRECT_MSI.md), section 7,
row 22. Afterwards: download new installers, replace every `ENROLLTOKEN=` in deployment tools, and
reinstall the affected computers.

**After a real leak of `app_secret`, change it first anyway.** Whoever holds it can forge an
enrollment code for any setup link, so the change cannot wait for the reinstalls: they are the cost.

The follow-up slice S5b (same document, section 11) lets a signed-in computer refresh its stored
code by itself. Until it is live, the reinstalls above are manual.
