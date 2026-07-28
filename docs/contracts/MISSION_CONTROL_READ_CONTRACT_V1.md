# Mission Control → Milepost — Read Contract v1 (Milepost side)

**Status:** **COMPLETE — field map populated 2026-07-28 (§7.3), adapter-evidenced and verified against the live production schema.**
**Produced:** 2026-07-12, Phase 1A. Baseline commit `5a468f5`.

> ## ✅ CONTROLLED DEPENDENCY — RESOLVED (2026-07-28)
>
> The **field map was empty on purpose** at production: populating it would have required either (a)
> inspecting Mission Control — then **forbidden**, or (b) inventing fields — **forbidden**. Nothing here was
> invented, and the 2026-07-12 production of this document remains accurately described by that history.
>
> **Update 2026-07-28:** the do-not-access ban is lifted (founder directive; see `CLAUDE.md`). The field
> map (§7.3) is now populated from Mission Control's own repository evidence — its adapter source, its
> deployed mapping configuration, and its own mapping document — with every consumed column cross-verified
> against the live production `information_schema`. The §7.2 artifacts are supplied, superseded, or shown
> unnecessary as recorded there.

**This is the Milepost side of the boundary.** It records what Milepost offers (proven from Milepost's own
schema and code) and what Mission Control reads (proven from Mission Control's own repository, 2026-07-28).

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

> **Enforcement note (2026-07-28):** the Mission Control read user's grant is database-wide `SELECT`
> (§7.1), so this list is currently enforced by Mission Control's *code*, not by the grant. Table-scoped
> grants are a future hardening option and remain frozen per `CLAUDE.md` until founder-approved.

---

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

> **Resolved 2026-07-28 (adapter evidence — was the §5 open question):** Mission Control attributes devices
> to clients by filtering **`agents.client_id` directly** — no site/group traversal. `agents.client_id` is
> **nullable**; a device with `client_id IS NULL` is therefore **invisible to Mission Control's
> client-scoped reads** — it surfaces nowhere. Site assignment is optional display partitioning only.
> Operational consequence: assigning every device to a client in Milepost is what makes it visible to
> Mission Control at all.

---

## 6. Semantics a consumer must not misread

| Concept | The honest semantics |
|---|---|
| **Archived** | `is_archived = 1`. **Every** Milepost read path filters `is_archived = 0` (verified in 16+ files, e.g. `lib/auth.php:133`, `api/svc/verify_agent.php:29`). A consumer **must** apply the same predicate or it will report devices that 8 West considers gone. **(2026-07-28: verified — Mission Control applies exactly this predicate.)** |
| **Presence** | Eventually consistent; written only by `metrics_snapshot.php`, throttled to ≤ 1/agent/60 s. **Never treat `presence` as real-time truth.** |
| **Liveness** | Prefer `last_seen_at`. It survives a real-time backend outage; `presence` may not. **(2026-07-28: Mission Control consumes both, and its own mapping doc treats `last_seen_at` as the driver — consistent.)** |
| **Timestamps** | UTC, always. |
| **Inventory snapshot** | The `inventory` table holds a per-agent JSON snapshot (`data_json`), refreshed on a cadence — it is a **snapshot, not a live query**, and may be stale or absent for a new agent. |
| **Job status** | `ENUM('queued','running','done','error','expired')`. `expired` means the job was swept, **not** that it failed on the endpoint. **(2026-07-28: Mission Control filters `= 'error'` only — `expired` is not consumed. Correct.)** |
| **Alert status** | `ENUM('open','acked','resolved')`. Mission Control reads **`open` only** — an operator **ack** hides the alert from Mission Control entirely. Recorded semantic: acknowledgement is currently a Milepost-only signal. |
| **Completeness / pagination** | Direct DB reads: the consumer sets its own paging (Mission Control caps each read at 500 rows and flags incompleteness). When the signed summary API is built, pagination and completeness semantics must be defined **in that API**, not improvised by the consumer. |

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

## 7. THE FIELD MAP — completed 2026-07-28

**Completed from Mission Control's own repository evidence**, made readable by the 2026-07-28 ban lift:
`app/Adapters/DatabaseReadMilepostCoreAdapter.php` (the actual reads), `config/services.php` (the deployed,
env-overridable table/column mapping — defaults shown below), and `docs/milepost-real-schema-mapping.md`
(Mission Control's own record, Sprints 1.0.1 + 1.7.1). Every mapped column was cross-verified present in the
live production schema (`information_schema`, 2026-07-28). Nothing below is inferred.

### 7.1 Artifact status (was: not supplied)

| Required artifact | Status |
|---|---|
| **`milepost_schema_only_20260707.sql.sql`** | **SUPERSEDED.** Never found, and no longer needed: consumed columns were verified directly against the live production `information_schema` — stronger evidence than a stale dump. |
| **A sanitized, field-only Mission Control read contract** | **SUPPLIED — from source.** The adapter and deployed mapping config ARE the field list (§7.3). |
| **Sanitized adapter test mappings / summaries** (Mary, Frankie, or Billy) | **NOT NEEDED.** The adapter source was read directly. |
| **The DB grant actually held by the Mission Control read user** | **SUPPLIED (2026-07-28, `SHOW GRANTS`).** User host-pinned to the Mission Control server IP; `USAGE` on `*.*` plus **`SELECT` only** on the Milepost database — **database-wide table scope**. The grant proves read-only at the privilege level (no `INSERT`/`UPDATE`/`DELETE` anywhere). It does not narrow table scope; see the §3 enforcement note. |

### 7.2 The §5 attribution question — resolved

Recorded at §5: client attribution is `agents.client_id` direct; `NULL`-client devices are invisible to
Mission Control; site is display partitioning only.

### 7.3 Field map — POPULATED

Actual adapter reads per the deployed mapping (env-overridable; defaults shown). Columns that exist in
production but are **not** consumed are noted per table.

**`clients`** — full client list.

| Column | Type | Nullable | Used for |
|---|---|---|---|
| `id` | int unsigned | NO | client identity → MC `external_client_key` |
| `name` | varchar(128) | NO | client display name |

*Not consumed:* `notes`, `created_at`. MC's optional `slug` / `support_tier` mappings have no such columns and read as `NULL` by design.

**`sites`** — per-client site list.

| Column | Type | Nullable | Used for |
|---|---|---|---|
| `id` | int unsigned | NO | site identity → MC `external_site_key` |
| `client_id` | int unsigned | NO | client scoping filter |
| `name` | varchar(128) | NO | site display name (endpoint metadata) |

*Not consumed:* `created_at`.

**`agents`** — endpoint inventory; also the enrollments signal source (same table, `enrolled_at` window).

| Column | Type | Nullable | Used for |
|---|---|---|---|
| `id` | int unsigned | NO | join key for `jobs` / `alerts` reads |
| `client_id` | int unsigned | **YES** | client attribution filter (§5) |
| `site_id` | int unsigned | **YES** | site partition filter |
| `agent_uid` | char(36) | NO | endpoint identity → MC `external_endpoint_key` |
| `display_name` | varchar(128) | NO | display name (primary) |
| `hostname` | varchar(128) | NO | display name (fallback) |
| `os_name` | varchar(128) | NO | OS metadata. MC's `endpoint_kind` maps here but is treated as **not reliable role provenance** (`endpoint_kind_reliable` default false — Milepost has no device-role column) |
| `os_version` | varchar(64) | NO | OS metadata |
| `agent_version` | varchar(32) | NO | agent version metadata |
| `enrolled_at` | datetime | NO | new-endpoint signals (≤ `MILEPOST_SYNC_MAX_EVENT_AGE_HOURS`, default 72 h) |
| `last_seen_at` | datetime | YES | liveness/stale interpretation — the authoritative liveness signal (G7) |
| `presence` | enum('online','stale','offline') | NO | status interpretation (G6 eventual-consistency caveat applies; the three-value shape is within MC's assumption) |
| `is_archived` | tinyint(1) | NO | exclusion predicate — MC filters out `is_archived = 1`, matching every Milepost read path |

*Not consumed:* `group_id`, `site` (legacy string), `tags`, `policy_etag`, `auth_token_hash`, `last_user`, `public_ip`, `local_ip`, `target_version`, `rt_*`, `rustdesk_*`, `heartbeat_secs`.

**`jobs`** — failed command/script signals only.

| Column | Type | Nullable | Used for |
|---|---|---|---|
| `id` | int unsigned | NO | signal identity → MC `source_event_key` |
| `agent_id` | int unsigned | NO | join to `agents.id` |
| `status` | enum('queued','running','done','error','expired') | NO | filter: **`= 'error'` only** |
| `job_type` | enum (14 values) | NO | signal title ("‹type› failed on ‹endpoint›") |
| `exit_code` | int | YES | signal detail |
| `output` | mediumtext | YES | sanitized + truncated 240-char summary only; full output is never stored (§3 honored) |
| `created_at` | datetime | NO | mapped, not selected by current adapter queries |
| `picked_at` | datetime | YES | mapped, not selected |
| `finished_at` | datetime | YES | signal timestamp (`occurred_at`) + 72 h window filter |

*Not consumed:* `created_by`, `payload`, `queued_at`, `delivered_via`, `tool_action_id`.

**`alerts`** — open-alert signals only.

| Column | Type | Nullable | Used for |
|---|---|---|---|
| `id` | bigint unsigned | NO | signal identity → MC `source_event_key` |
| `agent_id` | int unsigned | NO | join to `agents.id` |
| `rule_key` | varchar(80) | NO | preserved as `alert_rule` |
| `metric_key` | varchar(40) | NO | preserved as `alert_metric`; canonicalized to `alert_subtype` (offline detection uses the metric only, never titles/messages) |
| `instance` | varchar(64) | NO | preserved as `alert_instance` |
| `severity` | enum('info','warning','critical') | NO | bucketing: `critical` → Critical, `warning` → Needs Attention Today, other → Watch |
| `status` | enum('open','acked','resolved') | NO | filter: **`= 'open'` only** (see §6 alert-status semantic) |
| `message` | varchar(255) | NO | tag-stripped, whitespace-normalized, escaped on render |
| `opened_at` | datetime | NO | signal timing |
| `updated_at` | datetime | NO | ordering (`latest`) |
| `resolved_at` | datetime | YES | signal lifecycle |

*Not consumed:* `compare_op`, `threshold`, `trigger_value`, `last_val`, `acked_at`, `acked_by`.

**`inventory`** — **NOT consumed.** `agent_id`, `data_json`, `updated_at` exist; documented as future read-only enrichment, field selection TBD.

### 7.4 Value semantics Mission Control depends on (meanings Milepost must not change)

| Semantic | Dependency |
|---|---|
| `jobs.status = 'error'` | the only failed-command state Mission Control reads |
| `alerts.status = 'open'` | the only alert state Mission Control reads |
| `alerts.severity` ∈ `critical` / `warning` | drives Mission Control's Critical / Needs Attention buckets |
| `agents.presence` ∈ `online` / `stale` / `offline` | assumed value shape for status interpretation |
| `agents.is_archived = 1` | sole exclusion predicate |
| All timestamps UTC | parsed directly (G4) |
| 72 h default event window | `MILEPOST_SYNC_MAX_EVENT_AGE_HOURS` bounds enrollment + failed-command signals |

---

## 8. Change-safety rule for Milepost engineers (effective immediately)

Because a **live read-only Mission Control connection already exists**, Milepost must treat the following as a
**breaking change to an external consumer**, requiring Mary + Frankie sign-off:

- Renaming, dropping, or retyping any **consumed** column per §7.3: `clients.id`/`name`; `sites.id`/`client_id`/`name`;
  the thirteen consumed `agents` columns; the consumed `jobs` columns; the consumed `alerts` columns.
- Changing the meaning of `is_archived`, `presence`, `last_seen_at`, `jobs.status = 'error'`,
  `alerts.status = 'open'`, or the `alerts.severity` value set (§7.4).
- Changing timestamp semantics (e.g. away from UTC).
- Tightening or loosening the Mission Control read user's grants.
- Granting Mission Control visibility into any §3 never-expose field.

Columns **not** consumed (e.g. `agents.group_id`, `device_groups.*`, `jobs.payload`, `clients.notes`,
`inventory.*`) are safe to change under the ordinary Milepost process — but re-check §7.3 on every schema PR:
this map is only as fresh as its last verification date (2026-07-28).
