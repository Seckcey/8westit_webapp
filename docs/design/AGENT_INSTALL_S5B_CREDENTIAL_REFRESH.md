# S5b: refresh the stored enrollment credential over the computer's own sign-in

Date: 2026-12-02. Owner: Fable design-and-review lead. Builder: Astra. Releases: coordinator.
Parent: [S5 spec](AGENT_INSTALL_S5_DIRECT_MSI.md) section 11 and rows 22, 23 and 27;
[slice design](AGENT_INSTALL_OVERHAUL_SLICES.md). Base: `main` 4fa93115 (live).

Review standard: **highest** (enrollment authority). Every threat row in section 8 names its test.
One additive migration (section 4): **Frankie's approval, through the coordinator.**

## 1. What changes

1. A computer that holds an MSI enrollment code and is signed in gets a new code from the portal by
   itself after `app_secret` changes. No reinstall. (Removes S5 row 22 for computers that still have
   their sign-in.)
2. A code that arrives on an enrolled computer, from an installer or from the portal, is **pending**
   until the portal accepts it in a real enrollment. The credential it replaced is kept in the state
   file and put back when the portal refuses the new one. (Removes S5 row 27.)
3. The portal records on each computer which setup link enrolled it last, which kind of credential
   that was (key or code), and a fingerprint of it. A read-only report lists the computers that need
   attention before and after a secret change.
4. Two nits from the S5 review: the rotation decision passes from `enroll.php` to the exchange's
   funnel row through one named function, and the uid is trimmed before the attempt id.

Not changed: who may enroll, every check in `enroll.php`, the token format, the MSI tables, the
`.cmd`. A computer never changes customer through any of this.

## 2. Design in short

- **One acceptance rule.** A credential is accepted when `enroll.php` (directly or through the
  exchange) commits an enrollment with it. Nothing else counts. The refresh adds no second way to
  be accepted and no copy of an enrollment check that grants anything.
- **One record writer.** `enroll.php` writes the per-computer record after its commit. The heartbeat
  only reads it and stamps the offer time.
- **The offer.** A capable agent sends a fingerprint of the credential in its slot with each
  heartbeat. When that fingerprint equals the recorded one, the record says "code", and the code
  the portal would mint today for the recorded link differs from the recorded one, the portal
  returns today's code in the heartbeat answer, at most once an hour per computer.
- **The agent** treats that code exactly like an installer's instruction on an enrolled computer:
  previous credential saved in the state file, new one in the slot, a rotation through the exchange
  within about 15 minutes. Accepted: done, and `enroll.php` records the new fingerprint, so the
  offers stop. Refused: the previous credential goes back.

Two rounds. **Round A is the portal** (migration, record, offer, report, nits). **Round B is the
agent** (pending credential, taking an offer, the heartbeat field). They are independent: round A
changes nothing for any agent that exists today.

## 3. Wire format

Fingerprint of a credential, the same on both sides:
lowercase hex of the first 16 bytes of `SHA-256("milepost/enroll-credential/v1" + 0x00 + <credential in lowercase>)`
(32 characters). It is not a credential and cannot be turned back into one.

**Heartbeat request** (`POST /api/heartbeat.php`, bearer as today), new optional field:

```json
"enroll_refresh": "<32 lowercase hex>"
```

Sent only by an agent with round B, only while it is enrolled, its slot holds a code (not a 64-hex
key) and nothing is pending. Agents 1.24.0 to 1.29.0 never send it.

**Heartbeat answer**, new optional field, only ever present when the request carried a well-formed
`enroll_refresh`:

```json
"enroll_refresh": {"token": "k<id>-<mac>"}
```

Also possible for such a request: the existing `"rotate_token": true` when the computer has no
record yet (section 5.3). No new endpoint, no new header, nothing in a URL.

## 4. Migration (additive; the portal works before and after)

`portal/db/migrations/2026-12-03_agent_enroll_credential.sql`, and the same columns in
`portal/db/schema.sql` (**section 12.5 adds a sixth column, `enroll_cred_auth_hash`; the five below
are the record of round A**):

```sql
-- up
ALTER TABLE agents
  ADD COLUMN enroll_key_id          INT UNSIGNED NULL,
  ADD COLUMN enroll_cred_kind       VARCHAR(8)  CHARACTER SET ascii NULL,
  ADD COLUMN enroll_cred_fp         CHAR(32)    CHARACTER SET ascii NULL,
  ADD COLUMN enroll_cred_at         DATETIME NULL,
  ADD COLUMN enroll_cred_offered_at DATETIME NULL;
-- down (manual, only if the release is abandoned)
-- ALTER TABLE agents DROP COLUMN enroll_key_id, DROP COLUMN enroll_cred_kind,
--   DROP COLUMN enroll_cred_fp, DROP COLUMN enroll_cred_at, DROP COLUMN enroll_cred_offered_at;
```

- Columns on `agents`, not a new table: the row is already read by `authenticate_agent()`
  (`SELECT *`), so the heartbeat needs no extra query; and the columns inherit the row's tenant
  boundary, archive and delete behaviour.
- No foreign key and no index. A deleted setup link must leave the record readable ("link deleted").
- `enroll_cred_kind` is `key` or `token`. All five are NULL for a computer that has not enrolled
  since the migration.
- **Before the migration** every read sees no column (treated as "no record, feature off") and the
  one write fails inside a `try` after the enrollment has committed. Nothing else differs.
- **Code first, then the migration.** Rolling the code back leaves five unused nullable columns.

## 5. Portal (round A)

### 5.1 `portal/lib/enroll_credential.php` (new)

| Function | Rule |
|---|---|
| `mp_ec_fingerprint(string $credential): string` | Pure. Section 3. |
| `mp_ec_record(PDO $pdo, int $tenantId, int $agentId, string $tokenHash, int $keyId, string $kind, string $fp): void` | One `UPDATE agents SET enroll_key_id, enroll_cred_kind, enroll_cred_fp, enroll_cred_at = UTC_TIMESTAMP(), enroll_cred_offered_at = NULL WHERE id = ? AND tenant_id = ? AND auth_token_hash = ?`, in the tenant scope. The hash condition makes a slower writer lose to a later enrollment. |
| `mp_ec_state(array $agent, mixed $presented, ?string $currentToken): string` | Pure. `off` (the `enroll_cred_kind` key is absent from the row, or `$presented` is not a string of exactly 32 lowercase hex); `unrecorded` (kind is NULL); `other` (kind is not `token`, or `$presented` does not equal `enroll_cred_fp` under `hash_equals`); `current` (`$currentToken` is null, or its fingerprint equals `enroll_cred_fp`); `stale` otherwise. |
| `mp_ec_link_ok(array $agent, ?array $keyRow, int $now): bool` | Pure. True only when the row exists, `id_row_is_valid($keyRow, $now)`, `mp_enroll_tenant_gate($keyRow)` is ok with a tenant equal to the agent's `tenant_id`, and the row's `client_id` equals the agent's `client_id` and both are above zero. |
| `mp_ec_offer(PDO $pdo, array $agent, mixed $presented, string $appSecret, int $now): array` | Returns `['rotate' => bool, 'token' => ?string]`. Steps below. |

`mp_ec_offer` (**steps 3 to 6 below are replaced by the ruling in section 12.1, and the function
takes one more argument, section 12.2; the steps are kept here only as the record of round A**):
1. `$currentToken = mp_et_make($appSecret, (int)$agent['enroll_key_id'])` when the record has a key
   id and `app_secret` is usable, else null. `mp_et_make` stays the only mint (S5 rule).
2. `mp_ec_state`: `unrecorded` returns `rotate = true`; anything but `stale` returns nothing.
3. Read the link through the registered resolver `tenant_resolve_by('enrollment_key_id', id)`;
   `mp_ec_link_ok` must hold, else nothing.
4. Claim the hour: `UPDATE agents SET enroll_cred_offered_at = UTC_TIMESTAMP() WHERE id = ? AND
   tenant_id = ? AND (enroll_cred_offered_at IS NULL OR enroll_cred_offered_at < UTC_TIMESTAMP() -
   INTERVAL 1 HOUR)`. Not exactly one row changed: nothing.
5. Audit `enroll_credential_offered`, detail `key=<id>`, on the computer (tenant and agent id; no
   token, no fingerprint). If the audit write fails: nothing.
6. Return the token.

These checks decide only whether a signed-in computer is **told** a code. They grant nothing: the
code still has to pass `enroll.php` whole. That is why they may be a subset of `enroll.php`'s checks
and must never be used anywhere as a reason to accept an enrollment.

### 5.2 `enroll.php` (two small edits; every check, its order and every answer stay as they are)

- After the commit, next to `mp_enroll_clear_refusal` and for rotations as well, inside its own
  `try`: `mp_ec_record(...)` with `$ek['id']`, kind `token` when `MP_ENROLL_EXCHANGE_INPUT` is
  defined and `key` otherwise, and the fingerprint of the credential that was presented:
  `mp_et_make(app_secret, $ek['id'])` for a token (the MAC verified, so that is the presented
  string) or `strtolower($key)` for a key. A failure is swallowed: stored credentials cannot be
  rolled back by optional storage.
- Right after `$rotation` is decided:
  `if (defined('MP_ENROLL_EXCHANGE_INPUT')) mp_if_exchange_rotation($rotation !== null);`

### 5.3 `heartbeat.php` (one block, next to the `rotate_token` line)

Only when `$in` has the key `enroll_refresh`: call `mp_ec_offer` inside `try`/`catch (Throwable)`;
set `$resp['enroll_refresh'] = ['token' => ...]` when a token came back; set
`$resp['rotate_token'] = true` when `rotate` came back (an enrolled code-holder with no record gets
recorded by one ordinary rotation). A request without the field runs none of this, so no agent
that exists today sees any difference, before or after the migration.

### 5.4 Nits

- `installer_funnel.php`: `mp_if_exchange_rotation(?bool $set = null): ?bool` holds the decision
  (null until `enroll.php` has decided). `mp_if_exchange_after_response` loses its by-reference
  parameter and skips the row only when the holder is `true`. `enroll_exchange.php` no longer
  declares `$rotation`. Behaviour is the same as today in every case, including an early 400.
- `enroll_exchange.php`: the attempt id is computed from `trim((string)$input['agent_uid'])`, the
  same string `enroll.php` validates.

### 5.5 Report: `portal/cron/enroll_credential_report.php` (CLI only, read-only)

Modelled on `cron/agent_update_report.php` (404 outside the CLI; every read bounded by the stored
tenant). Per tenant and customer it prints counts, and one line per computer that is not
`key` or `current`: agent id, host name, agent version, last seen, setup link id, and one state:

| State | Meaning |
|---|---|
| `current` | holds a code that verifies today |
| `key` | holds a key; a secret change does not affect it |
| `needs refresh` | recorded code no longer verifies; link still good; refreshes by itself once the computer runs an agent with round B and checks in |
| `link off` / `link expired` / `link deleted` | cannot renew its sign-in with this link; a refresh never revives a link |
| `other customer` | the computer was moved to another customer after it enrolled; needs a reinstall with the right customer's file to renew |
| `not recorded` | has not enrolled since the migration (a key-holder, unless section 9 says otherwise) |

It prints no token, no key and no fingerprint. Run it before a planned `app_secret` change (every
`current` computer will become `needs refresh`) and after it (the list drains as computers check in).

## 6. Agent (round B; no WiX change, no new registry value)

### 6.1 State file

Two new string fields beside `LastGoodEnrollKey`: `PreviousEnrollKey` and
`PendingEnrollFingerprint` (the section-3 fingerprint of the credential waiting for acceptance).
Nothing is added to the registry, so an uninstall needs no new cleanup.

### 6.2 Taking a new credential on an enrolled computer (installer intake and portal offer alike)

Intake moves to just after the state file is loaded and before the guard. For an **enrolled**
computer whose new credential differs from the slot:

1. `previous` = the slot when it holds a real credential, else `LastGoodEnrollKey` when that is
   real, else empty. If a pending credential is already in the slot, `PreviousEnrollKey` stays as
   it is (the unaccepted one is never promoted to "previous").
2. Save the state file with `PreviousEnrollKey` and `PendingEnrollFingerprint` set. **If the save
   fails, stop: write nothing to the registry.** The installer's `EnrollToken` and `InstallSource`
   stay for the next start.
3. Then the S5 write order: slot, `InstallReported`, clear the two intake values.
4. Make a rotation due: next attempt = now plus a random part of `FirstRotationSpread`, refusal
   count back to zero.

A computer that is not enrolled takes an instruction exactly as in S5 (nothing is pending: it has
no sign-in to lose and nothing to ask over).

While `PendingEnrollFingerprint` matches the slot, the start-up guard does not save the slot as
last-good. A pending fingerprint that no longer matches the slot is dropped (both fields cleared)
and the guard then runs as today.

### 6.3 Settling

In `Enroll()`, so every caller gets it (start, rotation, 401 recovery, retry loop):

- **Accepted** (a token came back): last-good = the slot (as today); clear both fields.
- **Refused for good** (HTTP 400, 403 or 410, or a 200 without a token) while pending: report the
  exchange result to the install funnel as today; wait for the funnel's queued work, at most
  10 seconds; then, under the same lock `InstallFunnel.ClaimRegistry` takes, write
  `InstallReported` = 63 and put `PreviousEnrollKey` back in the slot; clear both fields; reload
  the credential; do not start the 410 stop for the refused code. With no previous credential there
  is nothing to put back and S5's behaviour stands.
- **Anything else** (429, 5xx, 404, 401, no answer): stay pending, retry on the rotation schedule.
  The computer keeps working on its sign-in the whole time.

### 6.4 Heartbeat

- Request: `enroll_refresh` per section 3.
- Answer: an `enroll_refresh.token` is taken only from an accepted, bearer-authenticated heartbeat
  answer of the configured portal, only when it has the exact token form, the slot holds a code,
  nothing is pending and it differs from the slot. It is then handled by 6.2 with `InstallReported`
  = 63 written first (a refresh is not an install and reports no stages). It is never logged.
- After the portal refuses an offered code, the agent leaves `enroll_refresh` out of its heartbeats
  for 24 hours.

### 6.5 Size and version

Only C# is added; expected effect on the signed core MSI is a few kilobytes against a margin of
672,640 bytes (29,327,360 of 30,000,000). `Compare-CoreMsi.ps1` must show no table difference.
Round B bumps the agent version (csproj and `Product.wxs` together).

## 7. Release order, and 1.29.0

1. Round A merges; deploy the code; apply the migration (Frankie's approval); run the report once.
2. **Only then** may any core MSI reach a computer, 1.29.0 included. Every code enrollment from
   then on is recorded. This is the one hard ordering rule: a code enrollment that happens before
   the migration is not recorded and cannot be recorded later without a successful rotation.
3. Round B ships in the next signed agent version.
4. S7 removes the `.cmd` only after round B is the published installer.
5. A planned `app_secret` change waits until the report shows the code-holders on a round-B agent.

**Does round B have to be in the first core release that is rolled out? No. Recommendation: do not
re-sign for it; 1.29.0 may roll out as signed once step 1 is done.** Reasons:
- A 1.29.0 computer stranded by a secret change stays online on its sign-in, takes the round-B
  update like any update, and then refreshes by itself, because the portal has had its record since
  the day it enrolled. Only a computer that loses its sign-in in between needs a reinstall, which
  is today's accepted limit and needs a secret change to happen first.
- Row 27 with 1.29.0 needs an administrator to run another customer's 1.29.0 file on a computer
  that runs an older agent. From the first round-B build on, it is closed for every computer no
  matter what it ran before, because intake belongs to the build being installed.
- A re-sign costs a new version, new AV submissions and a new size measurement for no change in
  what a customer sees.
- If round B is merged before Frankie approves the fleet rollout anyway, sign that build and roll
  it out instead of 1.29.0: one fleet update instead of two. That is a rollout decision (his).

## 8. Threat list

P = PHP test without a database, M = MySQL test on the lab, H = HTTP case through `run_page.php`,
A = agent unit test, W = Windows runner, G = repository guard. Rows 1 to 10 are round A.

| # | Threat | Defence | Test |
|---|---|---|---|
| 1 | A code is handed to a computer of another customer or tenant | the answer is bound to the authenticated row; the link's tenant and customer must equal the computer's; the key id comes from the portal's record, never from the request | M: a record pointing at another tenant's link, at another customer's link, and a computer with no customer all get no offer; P: `mp_ec_link_ok` for each |
| 2 | A turned-off, expired or deleted link is revived | `id_row_is_valid` and the resolver on every offer | M: each of the three gets no offer and no audit row; a customer-portal link (turned off when used) gets none |
| 3 | A stolen sign-in is used to obtain a setup code | the request must carry the fingerprint of the credential the portal recorded; a sign-in alone is not enough. **The bound first written here was not acceptable after a leak of `app_secret`; section 12.2 replaces it** (offers go only to records older than an operator-set cutoff, and none when no cutoff is set). What remains accepted: whoever holds the sign-in and the old code of a computer recorded before the cutoff gets the new code for the same link; once an hour, audited, and the link can be turned off | M: section 12.4; and M: `enroll_refresh` of `1`, a wrong fingerprint, upper-case hex, an array and 31 or 33 characters get no offer; P: `mp_ec_state` |
| 4 | A computer that enrolled with a key is given a code | offers only for kind `token` | M+P: kind `key` gets none, whatever it presents |
| 5 | Offer flood | one atomic claim per computer per hour before the audit row and the answer | M: the second request inside the hour gets no field and writes no row; two concurrent requests yield one offer |
| 6 | Code in a log, audit row or URL | only in the JSON answer of a bearer-authenticated POST; the audit detail is `key=<id>` | G: the audit detail is built from integers only and no new code path puts a token in a URL, a header or a log call; M: no `audit_log` row contains the token or a fingerprint |
| 7 | The refresh harms a check-in | the block runs only when the field is present and inside `try`; before the migration the row has no such key | H: bodies shaped like 1.24.0, 1.28.0 and 1.29.0 get byte-identical answers with and without the migration; M: with the columns dropped, a request with the field gets the same answer as one without; a thrown error inside the block leaves the status and the other fields unchanged |
| 8 | The record is used as authority, or a wrong record does harm | the record is only an address for an offer; every offer re-reads the link; enrolling stays entirely in `enroll.php`. A write that fails after the commit leaves the record one enrollment behind; the fingerprint then does not match and nothing is offered; the next accepted enrollment corrects it | M: enrollment by key and by code writes the right id, kind and fingerprint; a key enrollment after a code flips the kind; with the columns dropped both enroll with the same answer; G: `mp_ec_` functions are called only from `enroll.php`, `heartbeat.php` and the report |
| 9 | A computer changes customer | nothing in S5b writes `client_id`; S5 rows 8 and 9 hold | M: the S5 tests for rows 8 and 9 pass unchanged; an offer never changes `client_id` or `tenant_id` |
| 10 | Nits change behaviour | same outcomes, explicit hand-over | H+M: the existing exchange tests pass unchanged; a rotation writes no funnel row and an install writes one; a uid with spaces around it gives the attempt id of the trimmed uid; G: `enroll_exchange.php` has no `$rotation` and `mp_if_exchange_rotation` is set only in `enroll.php` |
| 11 | Another customer's installer costs an enrolled computer its credential (S5 row 27) | pending until accepted; previous credential in the state file; put back on refusal | A: named installer for another customer on an enrolled computer, refused with 403: slot and last-good equal the original; the same after an unelevated upgrade left the placeholder; a second instruction while one is pending keeps the original as previous; W: the 1.29.0 to round-B upgrade with another customer's file ends with the original credential and the computer still checking in |
| 12 | A credential is lost by a failure part-way | state file saved before the slot; a failed save stops intake; a pending fingerprint that does not match the slot is dropped | A: a failure injected at each write is finished or undone by the next start with the previous credential intact |
| 13 | Putting the old credential back races the install report | wait for the funnel (bounded), then restore under the claim's lock, `InstallReported` = 63 | A: a claim that runs after the restore sends nothing; the refusal report queued before the restore is sent; the restore happens even when the funnel never finishes |
| 14 | A forged or stale offer replaces a good credential | only from an accepted, authenticated heartbeat answer; exact form; never over a key; never while pending; then the same pending rule as row 11 | A: an offer on a 401, in an answer without `ok`, with a wrong form, over a key, or while pending is ignored; an accepted offer that the exchange refuses is undone and silences the field for 24 hours |
| 15 | A refresh is reported as an install | `InstallReported` = 63 before the slot is written | A: no stage is sent for an offered code; M: the exchange is a rotation and writes no funnel row |
| 16 | Something new survives an uninstall | no registry value is added; the two fields live in the state file, which already holds the sign-in | G: no new value name is written under the agent's key; W: `Compare-CoreMsi.ps1` shows no table difference |
| 17 | Old agents | they send no field and receive none | row 7; W: the existing 1.28.0 to 1.29.0 and `.cmd` tests pass unchanged |

## 9. Failure and rollback

| Situation | What happens |
|---|---|
| Code deployed, migration not yet applied | no record, no offer; enrollment and check-in exactly as today |
| Portal code rolled back after the migration | five unused columns; agents with round B send a field the old code ignores |
| Record write fails after an enrollment | enrollment stands; record is one behind; no offer until the next accepted enrollment |
| Link is turned off between the offer and the exchange | exchange refused; agent puts the old code back; no more offers (the link is not valid) |
| An offered code is refused for a reason only `enroll.php` checks | old code back; the agent is quiet for 24 hours; at most one offer an hour before that; the refusal shows on the computer's page as a refused rotation |
| A computer loses its sign-in before it refreshes | stays offline until reinstalled: the limit that remains from S5 row 22, now only for this case |
| `app_secret` leaked | change it first, as today, and do **not** move the refresh cutoff in that edit (section 12.2). No computer recorded at or after the cutoff is offered a code until the operator has reviewed the computers enrolled since the leak, archived the ones that are not the customer's, and then moved the cutoff |
| A core MSI enrolled computers by code before the migration | they show as `not recorded`; with round B they send the field, get `rotate_token`, and a successful rotation records them. If the secret changed in between they need a reinstall |
| Round B agent against a portal without round A | the field is ignored; nothing changes |

## 10. Not provable before release

- A real `app_secret` change on production. The lab proves it with two test secrets and synthetic
  computers; the first real change is watched with the report.
- The unelevated-upgrade placeholder path on a hosted Windows runner (the runner is elevated). It is
  covered by agent unit tests only.
- The signed size of the round-B MSI, until it is signed.
- That no code enrollment happened on production before the migration: checked at step 1 of
  section 7 by counting `installer_enrollment_check` rows with `phase=exchange` and `result=ok`.

## 11. Documents that change

Round A: `docs/contracts/CONTROL_PLANE_API_V1.md` (the heartbeat field, both directions),
`docs/security/SERVICE_SECRET_ROTATION_RUNBOOK.md` section 7 (the report; what refreshes by itself
and what still needs a reinstall), the slice design (S5b in the slice map and its migration gate in
section 6), S5 spec rows 22 and 27 and section 11 (a pointer here). Round B: the help article "the
link stopped working" and "just run the installer again" (another customer's file on an enrolled
computer now changes nothing).

## 12. Rulings after round A (Fable lead, 2026-12-02)

Round A stopped before the hourly claim (section 5.1 steps 4 to 6) because the computer's row is
read at authentication and can change before the claim. The builder was right to stop. These
rulings replace the text they name. Where they disagree with an earlier section, they win.

### 12.1 The offer is decided on locked rows, in one transaction

The row read at authentication is only a cheap filter. It never decides an offer. The rule:

1. **Filter (no database).** On the authenticated row: `mp_ec_state` as in 5.1. `unrecorded`
   returns `rotate = true` (it tells a computer nothing and grants nothing). Anything but `stale`
   returns nothing. No usable cutoff (12.2) returns nothing.
2. **Own transaction.** If `$pdo->inTransaction()`, return nothing: the offer never joins a
   transaction it does not own, because the code may leave only after its own commit.
3. `mp_active_tenant_write($pdo, (int)$agent['tenant_id'], ...)`: the tenant's registry row
   `FOR UPDATE`, status `active`. This is the first lock of enrollment, of suspend and close, and
   of the heartbeat's own write.
4. **Lock the link** named by the authenticated row's `enroll_key_id` (K), through
   `tenant_prepare`, with inner joins so a link without a customer or in another tenant is no row:
   `SELECT k.id, k.client_id, k.is_active, k.expires_at, c.tenant_id AS client_tenant_id,
   c.name AS client_name, c.notes AS client_notes, t.status AS tenant_status FROM enrollment_keys k
   JOIN clients c ON c.id = k.client_id JOIN tenants t ON t.id = c.tenant_id
   WHERE k.id = ? AND c.tenant_id = ? FOR UPDATE`. Not exactly one row: nothing.
5. **Lock the computer:** `SELECT id, tenant_id, client_id, enroll_key_id, enroll_cred_kind,
   enroll_cred_fp, enroll_cred_at FROM agents WHERE id = ? AND tenant_id = ? AND is_archived = 0
   AND auth_token_hash = ? FOR UPDATE` with the id, tenant and bearer hash of the authenticated
   row. No row: nothing.
6. **Decide on the two locked rows only:**
   - the locked `enroll_key_id` equals K;
   - `mp_ec_state(<locked computer>, $presented, mp_et_make($appSecret, K))` is `stale`;
   - `mp_ec_link_ok(<locked computer>, <locked link>, $now)`;
   - the link's customer is not a reserved one (`mp_house_reclaim_client_row_reserved`, as in
     `enroll.php`);
   - the locked `enroll_cred_at` is not NULL and is earlier than the cutoff (12.2).
7. **Claim**, with every fact repeated in the statement so it is safe by itself:
   `UPDATE agents SET enroll_cred_offered_at = UTC_TIMESTAMP() WHERE id = ? AND tenant_id = ?
   AND is_archived = 0 AND auth_token_hash = ? AND client_id = ? AND enroll_key_id = ?
   AND enroll_cred_kind = 'token' AND enroll_cred_fp = ? AND enroll_cred_at < ?
   AND (enroll_cred_offered_at IS NULL OR enroll_cred_offered_at < UTC_TIMESTAMP() - INTERVAL 1 HOUR)`.
   The customer is the locked link's `client_id`. Not exactly one row changed: nothing.
8. **Audit in the same transaction:** `mp_audit_write($pdo, $tenantId, null, $agentId,
   'enroll_credential_offered', 'key=' . $keyId, null, true)`. A failure rolls the claim back.
9. **Commit.** The code is `mp_et_make($appSecret, K)` and is returned only after
   `mp_active_tenant_write` has returned normally. Anything thrown anywhere: nothing, nothing
   written, and the check-in is not harmed (5.3).

Lock order is tenant, link (with its customer), computer: the order `enroll.php` uses, and the
heartbeat's own write takes tenant then computer. No path takes them the other way round.

What this closes, each with a two-connection test (12.4): the computer is moved to another
customer, archived, or given a new sign-in (another enrollment or a revocation) after
authentication; its record is replaced by another enrollment; the link is turned off, expires, is
deleted, loses its customer or is moved to another customer; the tenant stops being active; two
requests race for the hour. In each, the change either commits first and the offer finds it on the
locked rows, or it waits for the offer's commit.

What a transaction cannot do, stated plainly: a change that commits **after** the offer's commit
comes after the offer. A computer moved one second later holds a code for the customer it was in
when the code was given. That is the state of every computer that is moved after enrolling by code
(the report's `other customer`), not a new one, and three things hold in it: the code is for the
customer the computer was in, never one it was not in; `enroll.php` refuses that computer with
that code (`customer_mismatch`), so the computer does not change customer; and the offer wrote
nothing but its own time stamp. Nothing in S5b writes `client_id` or `tenant_id`.

A failed audit now leaves **no** claim (round A's test expected the hour to stay claimed). No code
leaves without its audit row and no hour is spent without a code.

### 12.2 Row 3: what a thief gets, and the cutoff

The exchange accepts a code from anyone, for any new computer, while its link is active: a code
**is** the link. So "told the new code" means "can add computers to that customer until the link
is turned off". Checked against that:

| Who | Gets from the refresh |
|---|---|
| The old `app_secret` only | Nothing. An offer needs a computer's sign-in, and sign-ins are random, not derived from the secret. |
| An old code only (a leaked installer, an `ENROLLTOKEN=` line) | Nothing. After the change the code is dead and the refresh needs a sign-in. |
| A sign-in only | Nothing but `rotate_token` on an unrecorded computer. The fingerprint is 128 bits of a code it does not have. |
| A sign-in and the old code (or just the fingerprint) of that computer: in practice an administrator of the computer | The new code for the same link, same customer. This is what the computer itself will hold in its registry after a refresh, so it is not more than the design already gives that machine. Remedy as today: archive the computer and turn the link off. **Accepted.** |
| The old `app_secret` and any sign-in of a code-enrolled computer | The fingerprint adds nothing here: with the secret it is computable for every link id. **This was the hole.** Before the change, the holder of a leaked secret can enroll one computer of his own into every active link (one POST each). Each of those has a real sign-in and a recorded code. Under the spec as first written, each would have been handed the new code within the hour after the change, and the change would not have ended his ability to add computers. **Not accepted.** |
| Anyone | Never a code for another customer or tenant, never a key, never a sign-in, never a revived link. |

**Design change: a cutoff, closed by default.** New optional config key
`enroll_refresh_recorded_before`: a UTC time, `'YYYY-MM-DD HH:MM:SS'`. An offer is made only to a
computer whose record (`enroll_cred_at`) is **earlier** than it. Missing, empty, not exactly that
form, not a real date, or later than now: no offers at all. `rotate_token` for an unrecorded
computer does not depend on it.

- `mp_ec_cutoff(mixed $configured, int $now): ?string` (pure): the normalized value, or null.
- `mp_ec_offer(PDO $pdo, array $agent, mixed $presented, string $appSecret, int $now, mixed $recordedBefore): array`;
  `heartbeat.php` passes `cfg('enroll_refresh_recorded_before', null)`.
- `enroll_cred_at` is set by the portal on every accepted enrollment, so a computer enrolled,
  re-attached or taken over during an exposure always falls after a cutoff that is not later than
  the start of the exposure.
- **Planned change** (no leak): in the same edit that changes `app_secret`, set the cutoff to the
  time of the change. Every computer recorded before it refreshes by itself.
- **Leak:** change `app_secret` and leave the cutoff alone. A cutoff left from the last planned
  change is never later than the day the leaked secret came into use, so it is already safe.
  Then run the report, review every computer listed as `refresh held` (recorded at or after the
  cutoff), archive the ones that are not the customer's (an archived computer has no sign-in),
  turn off links that were abused, and only then move the cutoff forward. Until then those
  computers keep working on their sign-ins.
- Report: a new state `refresh held` for a computer that would be `needs refresh` but is recorded
  at or after the cutoff, or when no usable cutoff is set. It prints the cutoff in a header line.
- This adds one config key, against the round A brief's "no new config key". It is deliberate.
  It is not a feature switch for customers: with no secret change pending there is nothing to
  offer, and a forgotten cutoff costs nothing but a delay.

### 12.3 Smaller rulings

- **The heartbeat answer is not `no-store` today** (`json_out` sends the security headers and the
  content type only; `heartbeat.php` sets no cache header). When, and only when, the answer carries
  `enroll_refresh.token`, the block sends `id_no_store_headers()` first. No other answer changes.
  The row 6 guard allows exactly that one `header(` call in the block.
- **Report order:** kind `key` is reported as `key` before any link check. The report is about a
  secret change, which does not touch a key-holder; round A listed a key-holder whose link was
  deleted as needing attention.
- `mp_ec_record`, the two `enroll.php` edits, the nits, the migration and the manifest line (a
  declaration of an on-demand script in an inventory that is not a crontab, required by
  `tests/repo/cron_heartbeat.test.js`; it schedules nothing) are accepted as built.

### 12.4 Tests the rulings add (all M, two real connections unless marked)

One harness: the child takes the authenticated row as it was **before** the change; the parent
makes the change in an open transaction; the child is observed waiting on the lock the change
holds; the parent commits; the child must return nothing, write no audit row and leave
`enroll_cred_offered_at` as it was. One positive control with no change must return the code.

Changes: customer moved; archived; sign-in replaced by an enrollment; sign-in replaced directly;
record replaced (another enrollment by code and by key); link turned off; link expired; link
deleted; link's customer changed; link's customer removed; tenant not active; the hour claimed by
another request (one winner, one audit row). Also: an exchange and an offer for the same computer
run at once and neither ends in a deadlock error; a failed audit leaves no claim; an offer inside
a caller's open transaction returns nothing.

Cutoff (P for `mp_ec_cutoff`, M for the rest): no key, empty, wrong form, impossible date, future
time: no offer and no audit; record exactly at the cutoff: none; one second earlier: offered;
`rotate_token` for an unrecorded computer with no cutoff set; a computer enrolled with a code of
the old secret after the cutoff is not offered after the change (the leak case, end to end);
report states with and without a cutoff. H: the answer with a code carries the no-store headers
and an answer without one carries exactly the headers it had.

### 12.5 Ruling on F2 after round A2: a record belongs to one sign-in (Fable lead, 2026-12-02)

**The finding is real.** `enroll.php` writes the new sign-in at line 241 inside the transaction that
commits at line 279. The record is written afterwards (lines 292 to 298) and a failure is swallowed.
When that write fails, the computer has a new sign-in and the record of an earlier one, with the
earlier time. `script_run_reset_token` (`lib/script_run_controls.php:416`) also replaces a sign-in
and writes no record. So two sentences above are wrong and are withdrawn:

- 12.2: "`enroll_cred_at` is set by the portal on every accepted enrollment". It is set on every
  accepted enrollment **whose record write succeeds**.
- Row 8 and section 9: "the fingerprint then does not match and nothing is offered". That holds
  only when the re-enrollment used another credential. A rotation, and a take-over with a code for
  the same link, present the same code, so the old fingerprint still matches.

What it allowed: a computer taken over during an exposure, whose record write failed, kept a
record time from before the exposure. The report listed it as `needs refresh`, not `refresh held`,
and it would have been handed the new code as soon as a usable cutoff covered that old time.

**Ruling: the record names the sign-in it was written for, and counts only for that sign-in.**

- One more column in the same migration (six in all, still additive, still nothing applied
  anywhere but the lab): `enroll_cred_auth_hash CHAR(64) CHARACTER SET ascii NULL`, after
  `enroll_cred_fp` in the `ALTER`, the manual down and `schema.sql`.
- `mp_ec_record` sets it to the `$tokenHash` it already receives and already requires in its
  `WHERE`. Its signature and the two `enroll.php` edits do not change. **Enrollment does not change
  and gains no way to fail.**
- A record is **bound** when `enroll_cred_auth_hash` equals the row's `auth_token_hash`. A record
  that is not bound is treated exactly like no record:
  - `mp_ec_state`: `off` (either `enroll_cred_kind` or `enroll_cred_auth_hash` is absent from the
    row, or the presented value is malformed); then `unrecorded` (kind is NULL, **or the record is
    not bound**; compared with `hash_equals`, and a row without a string `auth_token_hash` is not
    bound); then `other`, `current`, `stale` as before.
  - So an unbound record gets no offer and gets `rotate_token`, like a computer that has never
    been recorded. One ordinary rotation with a code that still verifies writes a bound record
    with the time of that rotation. If the secret has already changed, the computer is in the
    state section 9 already describes for `not recorded`.
  - 12.1 step 5 also reads `auth_token_hash` and `enroll_cred_auth_hash` under the lock; step 6
    decides on that locked row (a `stale` state now implies bound); step 7 adds
    `AND enroll_cred_auth_hash = ?` with the bearer hash, so the claim is still safe by itself.
  - Report: an unbound record is `not recorded`, checked before `key`. Neither hash is printed.
- **Why this is enough.** A record bound to sign-in H is written only by the enrollment that
  issued H, after that enrollment committed. So its `enroll_cred_at` is never earlier than the
  moment H was issued. An offer needs the current sign-in to be the bound one and the record time
  to be earlier than the cutoff; therefore the sign-in that receives a code was issued before the
  cutoff. This holds for every writer of `auth_token_hash`, today's and any added later, without
  any of them knowing about the record.
- **Rejected.** Writing the record inside the enrollment transaction: it must tolerate the missing
  columns before the migration, and an error swallowed inside a transaction is not safe (a deadlock
  error rolls the whole transaction back while the code carries on); enrollment would start to
  depend on optional storage. Using the time of the `enrollment_receipt` audit row: it makes audit
  retention part of a security decision and does not cover a sign-in replaced without an enrollment.
- **Cost, accepted.** A computer whose record write failed is not refreshed until it has rotated
  once. A round-B agent is asked to on every check-in, so this heals by itself while the code
  verifies. An agent without round B stays `not recorded` until it is updated; the report shows it
  before a planned change.

Tests this adds (M unless marked): the record write fails on a re-enrollment with the **same code**
(once as a rotation with the bearer, once as a take-over without it) of a computer recorded before
the cutoff; after the secret change its check-in with the right fingerprint gets no code, no audit
row, an unchanged `enroll_cred_offered_at` and `rotate_token`, and the report says `not recorded`;
a sign-in replaced directly, then a check-in **with the new sign-in**: the same; two connections:
the record is bound to another sign-in while the offer waits on the computer; P: `mp_ec_state` for
bound, unbound, NULL and absent; G: six columns, and the claim statement carries the binding.

### 12.6 Smaller rulings after round A2

- **No lock for a computer its own row already rules out.** Before 12.1 step 2, the authenticated
  row also refuses when its `enroll_cred_at` is NULL or not earlier than the cutoff, and when its
  `enroll_cred_offered_at` is inside the last hour by `$now`. These only refuse; the locked rows
  and the claim still decide every offer. Reason: during a leak review every held computer would
  otherwise lock its link and customer rows on every check-in, and those are the rows a real
  enrollment for that customer needs.
- **Report:** a computer whose link's customer is a reserved one is `link off`, not
  `needs refresh`; the offer refuses it (12.1 step 6) and the report must not promise a refresh.
- **Accepted as built:** the link's expiry is judged at the time of the request, so a link that
  expires during a lock wait can still be told its code; `enroll.php` refuses that code. The
  no-store headers are proven by the repository guard only, because the CLI harness shows no wire
  headers. The new columns sit after `auth_token_hash` in `schema.sql` and at the end of a
  migrated table; nothing reads `agents` by position.

### 12.7 Round B rulings (Fable lead, 2026-12-03)

Made before the agent half is built, after reading the agent code at e359ee6c (round A, live and
migrated). Where they disagree with section 6, section 7 or rows 11 to 17, they win.

**12.7.1 Version: round B is agent 1.29.1 (MSI 1.29.1.0).** A signed 1.29.0 from 4fa93115 exists,
is not published and is on no computer. Round B is signed and rolled out instead of it and does
not reuse its number: two different signed files with one version cannot be told apart by the
updater (it offers nothing to a computer that already reports the target version), by Windows
Installer (the same version is not an upgrade), or by the report an operator reads before a secret
change, and the runbook already uses "1.29.0" to mean "not round B". A patch number is enough:
Windows Installer compares three fields, and every floor in the portal (`MP_WP_CORE_CLIENT`
1.29.0, the capability minimums) stays true. The updater tests build their own N+1 and N+2 from
the csproj version, and the predecessor tests pin 1.28.0; none pins 1.29.0 as a target. The
signed 1.29.0 is never published. For the release session, not the builder: the private signing
candidate pins in `agent/signing` (`Test-PrivateAcceptanceCandidate.ps1`, its test and README)
name 1.29.0 and one commit, and move with the new candidate; `core_target_version` becomes 1.29.1.

**12.7.2 Pending is for any computer that has a real earlier credential, enrolled or not.**
Section 6.2 limited it to an enrolled computer. A computer that has lost its sign-in (the 401
path, or a sign-in replaced on the portal) and is restarted in that state is "not enrolled", and
under 6.2 another customer's installer would have replaced its only working credential for good.
The condition is now: the new credential differs from the slot and `previous` (6.2 step 1) is a
real credential. A first installation has no earlier credential and stays exactly S5. A computer
without a sign-in enrolls at once as today; no rotation is waited for.

**12.7.3 Intake order and its cost.** Today intake runs before the configuration and the state
file are loaded. It moves to after `AgentState.Load()`; the configuration is loaded once more
after it. The cost is one more read of the agent's registry key per service start. Intake for a
state that cannot be saved returns `deferred`, writes nothing to the registry and is tried again
on the next pass of the start loop or the next service start. The existing two-argument
`InstallIntake.Apply` keeps today's behaviour so the S5 tests hold unchanged.

**12.7.4 The write order for a new credential (installer or offer).**
1. In memory: `PreviousEnrollKey` (unless the slot already holds a pending credential),
   `PendingEnrollFingerprint`, `TokenRotationNextAttemptUtc` = now plus a random part of
   `FirstRotationSpread`, `TokenRotationRefusals` = 0, and `EnrollStopUntilUtc` and
   `EnrollStopFingerprint` cleared. The stop belongs to the credential being replaced. Left in
   place, the existing code that expires a stop would also erase the rotation time just set, and
   every computer of a site would exchange in the same minute.
2. `Save()`. If it throws: put the fields back in memory and stop. Nothing is in the registry.
3. Registry, under the install funnel's lock: for an offer `InstallReported` = 63 first; then the
   slot; for an installer then `InstallReported` = 0 and the two intake values cleared (S5 order).
4. If the registry write of an offer fails, the two new fields are cleared and saved again, and
   the offer is forgotten. The portal offers again after its hour.

A stop at any point leaves either the new credential pending with the original as previous, or
the original in the slot and a pending record that no longer matches it, which 12.7.8 drops.
Accepted and stated: `state.json.bak` is one save behind. If the primary file is unreadable at
the next start **and** the stop came between steps 2 and 3 of an installer intake, the backup has
no pending record and the start-up guard saves the new credential as last-good, which is S5's
behaviour. That needs two independent faults in one window of a few milliseconds. A downgrade to
an agent before round B ignores the two fields.

**12.7.5 The heartbeat field and an offer.**
- Only the main `Heartbeat()` sends `enroll_refresh` and reads the answer field. The immediate
  check-in after a remote-access repair (`PushHeartbeatQuiet`) does neither: an offer it received
  would be thrown away and the portal would have spent that computer's hour.
- Sent when: enrolled, the slot is a code, nothing is pending, and the quiet time of 12.7.7 is
  not running. A stop for the slot's code does **not** silence it: that is the computer the
  refresh exists for.
- Taken when, in addition to 6.4: this request carried the field; the offered code is in exact
  lowercase form; and it names the **same setup link** as the slot (the text before the first
  `-` is identical). The portal only ever offers the recorded link's code, so anything else is
  not an offer the agent asked for.
- Taking an offer is 12.7.4 with `InstallReported` = 63. It is logged as one sentence without the
  code or a fingerprint.

**12.7.6 Settling.** Decided on the credential that was actually sent: pending means its
fingerprint equals `PendingEnrollFingerprint` at that moment.
- Accepted: last-good = the slot; both fields cleared in memory **before** the save that stores
  the new sign-in, so one write carries both.
- Refused for good (400, 403, 410, 200 without a token): the funnel report as today; wait for the
  funnel's queued work, at most 10 seconds; under the funnel's lock write `InstallReported` = 63
  and then the slot = `PreviousEnrollKey`; clear both fields and save (a failed save is healed by
  12.7.8); use the restored credential from now on and clear the enrollment back-off, so a
  computer without a sign-in tries its own credential next. **`SetEnrollmentWait` is not called
  for this refusal:** no 410 stop and no back-off is recorded against a credential the computer
  no longer holds. The rotation schedule's own bookkeeping after a failed rotation is unchanged
  (the next portal-asked rotation waits about an hour).
- A registry failure during the restore is treated like "anything else": still pending, tried
  again on the schedule.
- A pending record without a real `PreviousEnrollKey` (a hand-edited or downgraded state file):
  on refusal the fields are cleared and S5's behaviour stands.

**12.7.7 Quiet time.** After any pending credential is refused for good, installer or offer, the
agent leaves `enroll_refresh` out for 24 hours. It is kept in memory on the monotonic clock, not
in the state file: a restart ends it early, and the cost of that is bounded by the portal's own
limit of one offer per computer per hour. No third state field.

**12.7.8 A stale pending record.** `PendingEnrollFingerprint` that does not equal the fingerprint
of the slot is cleared together with `PreviousEnrollKey`, at start (after intake, before the
guard) and at the top of `Enroll()`. While the record matches, the start-up guard is not applied.
If an installer run without elevation overwrote a pending slot with the placeholder, the record is
dropped and the guard restores last-good, which is the original, because a pending credential is
never saved as last-good.

**12.7.9 Rotation.** A pending credential makes a rotation due at the stored time, as if the
portal had asked. `RotationDue` keeps its signature.

**12.7.10 Size.** Round B adds one small C# file and edits five; no reference, resource, package
or MSI file is added, and `Product.wxs` changes in its version only. The service executable grows
by about 10 to 20 KB of IL, a few KB once compressed; an MSI grows in steps of 4,096 bytes
(29,327,360 is 7,160 of them). Expected signed size: **29,331,456 to 29,343,744 bytes**, a margin
of more than 650,000 under 30,000,000. Still measured, not assumed: the builder reports both
executable sizes; the `direct-msi-product` job and `Test-MilepostMsi.ps1` refuse 30,000,000 or
more on every build; the release interlock refuses it for the signed file. A test-signed core MSI
in CI above 29,400,000 is a finding to explain before signing.

**12.7.11 Compatibility. No portal change is needed.**
- Round B against the live round A portal: a computer with a code and no record gets
  `rotate_token` on its check-ins until one ordinary rotation records it (section 9). Production
  has no computer holding a code today, so there is no burst at rollout; the fleet holds 64-hex
  keys and never sends the field. With `enroll_refresh_recorded_before` unset no code is offered.
- Round B against a portal without round A, or before the migration: the field is ignored.
- Agents up to 1.29.0 against the portal: unchanged; they send no field and get none.
- An exchange of an offered or pending code by a signed-in computer is a rotation to the portal:
  it writes no install funnel row, and the agent sends no stage for an offered code.

**12.7.12 Tests: row 11 and row 16 on Windows.** Row 11's Windows test ("the 1.29.0 to round-B
upgrade with another customer's file") is replaced. It needed a second product version on the
runner and 1.29.0 will not exist on any computer. The intake decision is proven by agent unit
tests against the real `InstallIntake` and `Worker` code with a fault injected at every write.
The Windows runner proves the part unit tests cannot: on an installed service, under SYSTEM and
the real registry, an offered code that the portal refuses is put back, check-ins continue and
the field goes quiet (a new `refresh` phase in the direct MSI job). Installer intake and offers
share the pending and restore code. Row 16 is proven by the existing `Compare-CoreMsi.ps1` run
in the core MSI job and by a repository guard; no new Windows test.

**12.7.13 Documents.** The two help articles of section 11 are not in this repository. Round B
changes the control-plane contract, the secret rotation runbook (section 7) and the slice design.
