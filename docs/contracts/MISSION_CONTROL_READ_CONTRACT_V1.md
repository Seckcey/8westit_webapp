# Mission Control → Milepost — Read Contract v1 (Milepost side)

**Status:** **STRUCTURE COMPLETE — FIELD MAP BLOCKED.**
**Produced:** 2026-07-12, Phase 1A. Baseline commit `5a468f5`.

> ## ⚠️ CONTROLLED DEPENDENCY — this contract is intentionally incomplete
>
> The **field map is empty on purpose.** It was **not** populated, because populating it would have required
> either (a) inspecting Mission Control — **forbidden**, or (b) inventing fields — **forbidden**.
>
> **No field in this document is invented.** Everything recorded here is what *Milepost* offers, proven from
> Milepost's own schema and code. What Mission Control actually *reads* has not been supplied.
>
> **See §7 for exactly what Frankie must provide to complete this.**
>
> **Update 2026-07-28:** the do-not-access ban is lifted (founder directive; see `CLAUDE.md`). The field
> map may now be completed from Mission Control's actual adapter reads as its own bounded task. The
> 2026-07-12 production of this document remains accurately described above — nothing here was invented.

**This is the Milepost side of the boundary only.** Nothing here describes, inspects, or depends on Mission
Control's internals. Mission Control was **not** accessed to produce this document.

---

## 1. Governing decisions (SUPPLIED EVIDENCE)

From [`../MISSION_CONTROL_MILEPOST_IDENTITY_ARCHITECTURE.md`](../MISSION_CONTROL_MILEPOST_IDENTITY_ARCHITECTURE.md)
(APPROVED, Option C, 2026-07-07, Frankie + Mary):

- **Milepost is the system of record for devices/endpoints.** Mission Control holds only a reference/summary,
  never the authoritative device record.
- **Mission Control is the system of record for business/customer identity.** Customer identity **never** lands
  in Milepost's `users` table.
The authoritative rule:

- Mission Control **currently retains its existing read-only connection to Milepost source data.**
- That connection **must remain operational and read-only.**
- Mission Control must receive **no Milepost write permission.**
- Mission Control must receive **no job-creation, command, remote-action, or autonomous-remediation path.**
- **Do not modify** its database user, grants, connection method, integration path, or the meanings of the
  fields it consumes, during Milepost development.
- **Future API migration is a separate Mission Control project and is not authorized here.**
- **Customers never see raw internals** — no raw logs, KB lists, script bodies, job payloads, or tokens.
  Summaries only.

**Current state (SUPPLIED EVIDENCE, from the founder brief — not inspected, not inferred):** Mission
Control has an **existing, operational, read-only database connection** to Milepost source data. It is
load-bearing and **must keep working.** This document exists to make that coupling *explicit and safe*, and
to define what Milepost may never break underneath it.

> **Do not read this as "the direct-DB coupling is temporary, so it is fine to disturb it."** A versioned,
> HMAC-signed read-only summary API (**§6 item 2** / **§9 Stage 3** of the identity record) is a **proposal
> for a separate
> Mission Control project.** It is **not authorized, not scheduled, and not in scope here**, and no Milepost
> work may assume it, prepare for it by changing the existing connection, or treat the current read-only DB
> access as deprecated. Until that separate project is approved and delivered, **the read-only database
> connection IS the integration**, and preserving it is a hard requirement.

---

## 2. Compatibility guarantees Milepost offers (v1)

These are the promises Milepost makes to any read-only consumer. All are **REPOSITORY-VERIFIED** from schema
and code at `5a468f5`.

| # | Guarantee |
|---|---|
| G1 | **`agents.id` is a stable, immutable identity key.** `INT UNSIGNED AUTO_INCREMENT` primary key. |
| G2 | **`agents.is_archived` is the sole archive flag.** `TINYINT(1) NOT NULL DEFAULT 0`. **There is no `archived_at` column anywhere in Milepost** — do not expect one. |
| G3 | **Archived rows are soft-deleted, never physically removed** by normal operation. A consumer that ignores `is_archived` will see devices the portal itself hides. |
| G4 | **All `DATETIME` columns are UTC.** `db()` pins the MySQL session to `+00:00`. There are no timezone-local columns. |
| G5 | **The hierarchy is Client → Site → Group → Device**, joined by nullable FKs (see §4). |
| G6 | **Presence is written by exactly one endpoint** — `api/svc/metrics_snapshot.php` — and is throttled to at most one write per agent per 60 s. It is **eventually consistent, not instantaneous.** |
| G7 | **`last_seen_at` — not `presence` — is the authoritative liveness signal.** It is maintained by the polling heartbeat and stays correct even when the real-time backend is down. |
| G8 | **`jobs.id` is the canonical, portal-minted job identity.** No other component mints job ids. |

---

## 3. Fields Mission Control must NEVER read or expose to customers

Derived from the identity record §7 and the stopping-point record §4.3. This list **is** authoritative.

| Never expose | Where it lives |
|---|---|
| Agent bearer token hashes | `agents.auth_token_hash` |
| Enrollment keys | `enrollment_keys.key_value` |
| Service secret, `app_secret`, RustDesk relay key, AI API key, SMTP credentials | `config.php` (gitignored; never in the DB) |
| RustDesk device passwords | `agents` RustDesk credential columns |
| Script bodies | `scripts.body` |
| Job payloads and raw command output | `jobs.payload`, `jobs.output` |
| Quick-Action command templates | `tool_actions.payload_tmpl` |
| Raw KB/update lists | `agent_patch_status`, `agent_app_updates` |
| Internal staff accounts and password hashes | `users` |
| Policy internals, thresholds, patch rollout state | `policies.doc_json`, `patch_rollouts`, … |

## 4. Fields Mission Control must NEVER write

**All of them. Mission Control's access is read-only, full stop.** Specifically, writing any of the following
would corrupt Milepost's correctness model:

| Never write | Why |
|---|---|
| `jobs.*` | Would break the canonical-`job_id` idempotency model and could cause double execution on an endpoint. |
| `agents.presence`, `agents.last_seen_at` | Owned exclusively by `metrics_snapshot.php` / the heartbeat. |
| `agents.is_archived` | Archive is an operator decision made in Milepost. |
| `agents.auth_token_hash` | Would revoke or hijack an agent's identity. |
| `policies.*`, `policy_assignments.*` | Would change device behavior — i.e. actuate endpoints indirectly. |
| Anything at all | Per the hard rule: **no Mission Control writes to Milepost.** |

---

## 5. Identity and join keys (REPOSITORY-VERIFIED)

Exact columns a read-only consumer needs. Types from `portal/db/schema.sql` and
`portal/db/migrations/2026-06-30_phase1_realtime.sql`.

| Relationship | Child column | Type / nullability | Parent | FK name |
|---|---|---|---|---|
| Site → Client | `sites.client_id` | `INT UNSIGNED NOT NULL` | `clients.id` | `fk_sites_client` (ON DELETE CASCADE) |
| Group → Client | `device_groups.client_id` | `INT UNSIGNED NOT NULL` | `clients.id` | `fk_group_client` |
| Group → Site | `device_groups.site_id` | `INT UNSIGNED **NULL**` | `sites.id` | `fk_group_site` (ON DELETE SET NULL) |
| Group → Group | `device_groups.parent_id` | `INT UNSIGNED **NULL**` | `device_groups.id` | — |
| Device → Site | `agents.site_id` | `INT UNSIGNED **NULL**` | `sites.id` | `fk_agents_site` |
| Device → Group | `agents.group_id` | `INT UNSIGNED **NULL**` | `device_groups.id` | `fk_agents_group` |

**Nullability is load-bearing.** A device may have **no** site and **no** group. A consumer that inner-joins
`agents → sites → clients` will **silently drop** unassigned devices. Use `LEFT JOIN`, and decide explicitly
how to present a device with no client.

> **The client (customer business) linkage for an unassigned device is therefore not derivable from
> `agents` alone.** How Mission Control is expected to attribute such a device to a Business is **UNKNOWN**
> and is part of the missing contract (§7).

---

## 6. Semantics a consumer must not misread

| Concept | The honest semantics |
|---|---|
| **Archived** | `is_archived = 1`. **Every** Milepost read path filters `is_archived = 0` (verified in 16+ files, e.g. `lib/auth.php:133`, `api/svc/verify_agent.php:29`). A consumer **must** apply the same predicate or it will report devices that 8 West considers gone. |
| **Presence** | Eventually consistent; written only by `metrics_snapshot.php`, throttled to ≤ 1/agent/60 s. **Never treat `presence` as real-time truth.** |
| **Liveness** | Prefer `last_seen_at`. It survives a real-time backend outage; `presence` may not. |
| **Timestamps** | UTC, always. |
| **Inventory snapshot** | The `inventory` table holds a per-agent JSON snapshot (`data_json`), refreshed on a cadence — it is a **snapshot, not a live query**, and may be stale or absent for a new agent. |
| **Job status** | `ENUM('queued','running','done','error','expired')`. `expired` means the job was swept, **not** that it failed on the endpoint. |
| **Completeness / pagination** | **UNKNOWN — no read API exists yet.** For direct DB reads, the consumer sets its own paging. When the signed summary API is built, pagination and completeness semantics must be defined **in that API**, not improvised by the consumer. |

### 6.1 Authenticated operator source-navigation contract

Milepost provides one stable, human-operator destination relative to the configured portal public URL:

`client.php?id=<positive-client-id>`

This is not a data API and does not replace or modify the existing read-only database integration described
above. It is an authenticated navigation target for an existing Milepost operator session. The route:

- accepts exactly one canonical positive integer client ID;
- binds that ID in the client and agent queries;
- renders only that client's non-archived agents and their existing site groups;
- derives all real-time and patch lookups only from the already isolated agent set;
- reuses Milepost's existing online, update-state, detail, and Remote In rules;
- returns the same neutral not-found page for missing, malformed, zero, negative, unknown, or deleted IDs;
- retains the requested destination through login only as the exact same-origin relative route; and
- provides an explicit return to the full Milepost dashboard.

Mission Control may open this operator route only after resolving its own trusted external-client mapping.
No Mission Control value other than that validated positive integer belongs in the URL. This contract grants
no Milepost API token, SSO identity, write permission, command path, or autonomous remediation capability.

---

## 7. THE CONTROLLED DEPENDENCY — what is missing and who must supply it

**The field map below is empty. It will stay empty until the artifacts are supplied.** Phase 1A will not fill
it by inspecting Mission Control (forbidden) or by guessing (forbidden).

### 7.1 Not supplied / not found

| Required artifact | Status |
|---|---|
| **`milepost_schema_only_20260707.sql.sql`** | **NOT FOUND.** Searched the entire `Businesses` directory tree on this workstation. It does not exist here. |
| **A sanitized, field-only Mission Control read contract** — the exact tables/columns Mission Control's read-only connection actually selects | **NOT SUPPLIED.** |
| **Sanitized adapter test mappings / summaries** (Mary, Frankie, or Billy) | **NOT SUPPLIED.** |
| **The DB grant actually held by the Mission Control read user** (privilege list + table scope, no credentials) | **NOT SUPPLIED.** Without it, Milepost cannot know which schema changes are safe. |

### 7.2 Exactly what Frankie must provide

1. **`milepost_schema_only_20260707.sql.sql`** — placed somewhere readable (schema only; it must contain **no
   data rows** and no credentials).
2. **A field-only list** of what Mission Control reads, in this shape — no values, no connection strings:
   ```
   table            column              used_for
   ---------------  ------------------  ------------------------------------
   agents           id                  device identity / join key
   agents           …                   …
   ```
3. **The read user's grants**, e.g. the sanitized output of `SHOW GRANTS FOR '<mc_read_user>'@'<host>';` with
   the username/host redacted — I need the **privilege list and table scope**, nothing else.
4. **A decision** on the §5 open question: how a device with `site_id IS NULL` / `group_id IS NULL` is
   attributed to a Mission Control Business.

### 7.3 Field map — TO BE COMPLETED (deliberately empty)

| Table | Column | Type | Nullable | Read by MC? | Used for | Notes |
|---|---|---|---|---|---|---|
| *(blocked — awaiting §7.2 artifacts)* | | | | | | |

**No rows will be added to this table from inference.**

---

## 8. Change-safety rule for Milepost engineers (effective immediately)

Because a **live read-only Mission Control connection already exists**, Milepost must treat the following as a
**breaking change to an external consumer**, requiring Mary + Frankie sign-off:

- Renaming or dropping any column in `agents`, `clients`, `sites`, `device_groups`, or `inventory`.
- Changing the meaning of `is_archived`, `presence`, `last_seen_at`, or any `jobs.status` enum value.
- Changing timestamp semantics (e.g. away from UTC).
- Tightening or loosening the Mission Control read user's grants.

**Until the field map in §7.3 is supplied, Milepost cannot know which columns are safe to change.** That is
itself a live risk, and it is the single strongest reason to complete this contract before any further schema
work.
