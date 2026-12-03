# S5: direct signed MSI download and enrollment token exchange

Date: 2026-12-02. Owner: Fable design-and-review lead. Builder: Astra. Releases: coordinator.
Parent: [slice design](AGENT_INSTALL_OVERHAUL_SLICES.md) sections 3.1, 3.6 and 4. Agent version
stays **1.29.0** (S5 ships inside the 1.29.0 signing). No migration.

Review standard: **highest** (enrollment authority). Every line of the threat list in section 7
names the test that covers it.

## 1. What changes for a person

- The download link serves the signed MSI itself, named for the customer:
  `Milepost-Acme-Dental-k1z-<26 characters>.msi`. Double-click, one Windows prompt, done.
- The file name carries an enrollment token. The agent reads it, exchanges it with the portal and
  enrolls. The raw enrollment key is never in the file, the registry, the MSI log or the request.
- Mass deployment, either line works:
  - `msiexec /i "Milepost-Acme-Dental-k1z-<mac>.msi" /qn` (the name carries the token)
  - `msiexec /i <any name>.msi /qn ENROLLTOKEN=k1z-<mac>` (the property wins over the name)
- The `.cmd` installer stays for this release behind "Other options". S7 removes it.

## 2. The token

Same class of secret as today's share link: it proves "someone who has the link", nothing more.

| Part | Rule |
|---|---|
| Form | `k<id>-<mac>`, lowercase, 29 to 35 characters |
| `<id>` | `enrollment_keys.id` in base 36, lowercase, no leading zero, 1 to 7 characters, value 1 to 4294967295 |
| `<mac>` | 26 characters of lowercase Crockford base 32 (`0123456789abcdefghjkmnpqrstvwxyz`): the first 130 bits of `HMAC-SHA256(K, "milepost:msi-enroll-token:v1:" + <id in decimal>)` |
| `K` | `HMAC-SHA256(app_secret, "milepost:msi-enroll-token:subkey:v1")`, raw 32 bytes. Refuse to mint or verify when `id_app_secret_ok()` is false |
| Verify | Lowercase the input, match `\Ak([1-9a-z][0-9a-z]{0,6})-([0-9a-hjkmnp-tv-z]{26})\z`, decode the id, reject an id over the range, recompute, compare with `hash_equals` |
| File name | `Milepost-<Slug>-<token>.msi`. Slug is `id_slug(client name)` cut to 40 characters and trimmed of `-`; `Client` when empty |

- The token has no expiry of its own. It stops working when the key row is turned off, expires, is
  deleted, or when `app_secret` rotates. Authority is rechecked on every use.
- The agent cannot verify the MAC and never tries. It finds a candidate by pattern and sends it.
- Agent pattern, on the file's base name, case-insensitive, **last match wins** (the token follows
  the customer name): `(?<![0-9a-z])k([1-9a-z][0-9a-z]{0,6})-([0-9a-hjkmnp-tv-z]{26})(?![0-9a-z])`.
  So `… (1).msi` and `… - Copy.msi` work. The `ENROLLTOKEN` property must match the whole pattern
  after trimming. The agent lowercases what it found.

## 3. MSI (`agent/installer/Product.wxs`)

No custom action and no registry search is added.

- `<Property Id="ENROLLTOKEN" Secure="yes" Hidden="yes" />` (no default value).
- Two values in the existing protected key `HKLM\SOFTWARE\8WestIT\Agent` (SYSTEM and
  Administrators only), in the existing component: `EnrollToken` = `[ENROLLTOKEN]` and
  `InstallSource` = `[OriginalDatabase]`.
- Pins that must move with it, and nothing else in the MSI may differ:
  - `agent/installer/tests/Compare-CoreMsi.ps1` diffs every `Registry` row against 1.28.0: it must
    expect exactly the two new rows.
  - `agent/Test-MilepostMsi.ps1` gains checks for the two rows (key, name, value, component) and for
    `ENROLLTOKEN` being in both `SecureCustomProperties` and `MsiHiddenProperties`.
  - `agent/signing/New-PrivateAcceptanceReceipt.ps1` and `PrivateAcceptancePayload.Tests.ps1`: no new
    table, so the closed table list stays as it is; say so in the report.
  - `agent/signing/private-acceptance-allowlist.json` is the closed record of the private 1.26.18
    signing window and is not changed (S2 to S4 did not change it either).
- Report the signed-size effect. The core MSI must stay under 30,000,000 bytes signed.

## 4. Agent

### 4.1 One credential slot

The registry value `EnrollKey` is the agent's enrollment credential. It holds either a 64-hex key
(`.cmd`, LAN deploy, `ENROLLKEY=`) or a token. Everything that exists for keys then works for
tokens unchanged: `PreserveEnrollKey` keeps it across upgrades, `EnrollKeyGuard` restores it from
state, the stop fingerprint and the retry rules use it as an opaque string.

- `EnrollKeyGuard.IsRealKey` accepts a 64-hex key **or** a token of the exact form in section 2.
- `Enroll()` picks by form: a token goes to `POST /api/enroll_exchange.php` in the field
  `enroll_token`; a key goes to `POST /api/enroll.php` in `enrollment_key`, as today. All other
  fields, the bearer header on rotation, the response handling and the waits are the same code.

### 4.2 Install intake (new, runs once at service start, before the guard)

Reads `EnrollToken`, `InstallSource` and `EnrollKey` from the 64-bit key, then:

1. `EnrollToken` holds a well-formed token: that is the instruction.
2. Otherwise, a token found in the base name of `InstallSource` is the instruction. If the name has
   no token and the path contains `~`, expand it with `GetLongPathName` once and look again.
3. Otherwise there is no instruction.

There is no exception for a key already in the slot. A key the portal has stopped accepting stays
in the slot across upgrades, and running a current named installer must replace it. A file-name
token therefore also wins over `ENROLLKEY=` given in the same command; `ENROLLTOKEN=` is the way
to override a file name.

Writes are plain registry writes in this order, so a failure part-way is finished by the next
start and can never lose the token: `EnrollKey` (when the instruction differs from it), then
`InstallReported` = 0 (when an instruction was taken), then `EnrollToken` and `InstallSource` to
empty. No registry transaction: first enrollment must not depend on the transaction manager. A
read that fails for any reason other than "value not found" stops intake before any write. The
last install instruction wins, exactly as an explicit `ENROLLKEY=` does today. An upgrade by the
updater carries no token (cache path, no property), so it is no instruction.

Intake never logs a value, a token or a path. It logs one of: none, from the property, from the
file name. A failure to read or write the registry is logged by exception type only.

### 4.3 No token and no key

A renamed file with no token, run without a property, leaves no credential. The agent cannot report
this to the portal: there is no customer to report to. It logs one clear line ("This installer has
no enrollment token. Download it again from the portal, or run msiexec with ENROLLTOKEN=...") and
keeps the existing no-key wait. The deploy page says not to remove the code from the file name.

### 4.4 Funnel reports (token installs only)

`POST /installer_stage.php`, header `Authorization: Milepost-Enroll-Token <token>`, the S1 body plus
`"agent_uid"`. Best effort, off the main loop, 5-second timeout, no retry, never changes the install.
Each stage is sent once per instruction (a bit mask in the registry value `InstallReported`).

| Stage | Sent when | Status and fields |
|---|---|---|
| `agent_start` | first start after an instruction was taken | `completed`, `os` |
| `enroll_exchange` | the exchange answered, or failed three times | `completed` or `failed`, `http`, `dur`, `detail` = `refused`, `stopped`, `throttled`, `unreachable` or `server` |
| `rustdesk_install` | first RustDesk result | `completed`, `failed` or `pending`, `exit`, `dur` |
| `module_fetch` | both modules ready, or first blocked | `completed`, `failed` or `pending`, `bytes`, `dur`, `detail` = `blocked` when blocked |
| `complete` | first accepted heartbeat after the exchange | `completed`, `ms` |

## 5. Portal

### 5.1 Token functions (in `portal/lib/installer_delivery.php`, as repo rule 6 requires)

`mp_et_subkey`, `mp_et_form_id`, `mp_et_make`, `mp_et_verify` (returns the key row id or null),
`mp_et_filename`, `mp_et_from_authorization` (scheme `Milepost-Enroll-Token`), `mp_et_redact` and
`mp_et_attempt`. All pure. No other file mints, parses or verifies a token.

`mp_et_exchange_input` builds the closed input of 5.2. It reads one row by id through the
registered resolver `enrollment_key_id`, so it lives in `portal/lib/enroll_exchange.php` (new),
which is the only new caller of that resolver.

### 5.2 `POST /api/enroll_exchange.php` (new)

The exchange **is** `enroll.php`. It never has its own copy of a check.

1. `enforce_https`, POST only, `tenant_mode()` usable, `app_secret` usable (else 503, as `enroll.php`).
2. Read a JSON object of at most 4096 bytes. `enroll_token` must be a string of the exact form
   (after lowercasing), else 400 `Invalid enrollment token` with no bookkeeping, as a malformed key
   gets today.
3. Build a **closed** input: `agent_uid`, `hostname`, `os_name`, `os_version`, `agent_version`,
   `enroll_stop`, each with the token (and anything of the token's form) replaced by `[redacted]`.
   Any `enrollment_key` the caller sent is dropped.
4. Set `enrollment_key` in that input: the row's `key_value` when the MAC verifies and the row
   exists; otherwise `HMAC-SHA256(K, "unrecognized:" + token)` in hex, a value nobody can predict or
   plant as a stored key.
5. Hand the input to `enroll.php` and let it run. Until the seam exists the endpoint ends in a
   fixed 400 and never includes `enroll.php`: without the seam `enroll.php` would read the raw body
   again, dropped fields included. The seam line and the include land in one change. The seam:
   `$in = defined('MP_ENROLL_EXCHANGE_INPUT') ? MP_ENROLL_EXCHANGE_INPUT : read_json_body();`
   A constant cannot come from a request and cannot change after it is set.

So a forged, deleted, turned-off or expired token gets exactly the answer, the audit, the
per-address limit and the S6 stop and park rules a bad key gets, and a good one runs the same
transaction: tenant lock, key re-read under lock, expiry, tenant gate, reserved client, customer
guard, existing-computer rules, receipt, customer-enrollment consumption. The response is
`enroll.php`'s response.

When the MAC verified and the customer resolves, the exchange also writes one funnel row after the
response: `installer_enrollment_check phase=exchange result=ok|refused|throttled|unavailable`, from
the HTTP status. It is subject to the caps in 5.3. A request from a computer rotating its own
sign-in (it presents the bearer the portal holds for that computer, checked the same way as in
`enroll.php`) writes no funnel row: it is not an install. A Bearer header that does not verify
changes nothing, so the row is written.

### 5.3 Stage beacon (`installer_stage.php`, `installer_funnel.php`)

- Second accepted credential: `Milepost-Enroll-Token <token>`. The MAC must verify, the key row must
  be active and unexpired, the tenant gate must pass; otherwise 401 and nothing is read or written
  beyond the one row lookup. A bad MAC is refused before any database work.
- Rows use `src=agent`. `src=msi` is dropped from the contract: the MSI has no custom action and
  cannot report. Stages `agent_start`, `enroll_exchange`, `rustdesk_install`, `module_fetch` are
  added; `detail` gains the closed list in 4.4.
- Rows on this path carry `kid=<key row id>` right after `dl=`, so the per-key cap is exact even
  when two keys share a prefix. The key id is not a secret (receipt rows already hold it).
- Attempt id for this path, still 16 hex and never a credential:
  first 6 hex of `HMAC(K, "funnel:key:v1:" + id)` then first 10 hex of
  `HMAC(K, "funnel:device:v1:" + id + ":" + lowercase agent_uid)`. One id per computer and key.
- Caps, counted with the existing `dl=<prefix>%` query: 60 rows per attempt in 7 days (existing);
  2,000 rows per key in 24 hours; 20 per key in 24 hours while the key is not valid (only the
  exchange's own refusal rows can reach that). Over a cap: 429 for a beacon, silence for the
  exchange row. Telemetry never changes an install.
- The install report shows these attempts with their furthest stage and reason. `.cmd` attempts are
  unchanged. Known limit: a download and the computer that later ran it are not joined on this path
  (the file name has no per-download part); downloads are counted per customer and day as today.

### 5.4 Download and deploy page (S5 owns these files now)

S4 publishes the core package beside v1 with `installer_delivery.core_catalog_sha256`. S4 provides,
in `portal/lib/windows_package.php` (S5 calls them and never edits that file):
`mp_wp2_load(string $appRoot, array $deliveryCfg): ?array` (null only when the key is absent; throws
when it is present and anything is wrong) and `mp_wp2_open_core(string $appRoot, array $catalog)`
returning `['handle','bytes','sha256','filename']` for the verified, open MSI (throws on any failure).

- **Key absent:** `download.php` and `deploy.php` behave exactly as today. The new code is not
  entered: the key's presence is tested before anything else.
- **Key present, `download.php?t=<share token>`:** same checks as today (`id_verify_share_token`,
  row valid, customer guard). Then load the catalog and open the core MSI. Any throw gives today's
  generic failure page and **never** another package or the `.cmd`. On success: the bytes from the
  verified handle, `Content-Disposition: attachment; filename="<5.1 name>"`, `Content-Length`,
  `Content-Type: application/octet-stream`, the no-store header set (it includes
  `Referrer-Policy: no-referrer` and `nosniff`), and the audit row
  `agent_download_immutable client=<name> variant=core`. The token is only in that response header,
  never in a URL. At most 6 MSI downloads at once portal-wide and at most 2 for one setup link, so
  one link cannot take every slot; beyond either limit 429 with `Retry-After`, decided before the
  file is opened. The bytes are sent the way `api/agent_module.php` sends them: output buffers
  closed, compression off, fixed chunks, stop when the client is gone.
- **Key present, `download.php?t=<share token>&f=cmd`:** today's `.cmd`, unchanged (v1).
- **Key present in legacy mode:** the link is still a share-token link and serves the MSI. A
  published core package never falls through to the old byte-patched download. The `.cmd` needs
  immutable mode, as it does today.
- **`deploy.php`:** with the key present and the catalog loading cleanly: the MSI button first, the
  two mass-deploy lines, "Do not remove the code at the end of the file name", and the `.cmd` under
  "Other options". If the catalog does not load: today's page plus one line on the Windows view
  that the MSI download is unavailable, and every link on the page asks for the `.cmd`. The token is shown as escaped text only, never in a link.
- `installer_manifest.php`, `installer_artifact.php` and the bootstrap script are not changed: the
  `.cmd` keeps installing 1.28.0 from v1.

## 6. Build order and file ownership

| Round | When | Files |
|---|---|---|
| A (done) | from `origin/main` 284162e3 | token functions, exchange input and endpoint (held at 400), stage beacon and report, `EnrollToken.cs`, `InstallIntake.cs`, `EnrollKeyGuard.cs`, MSI rows and pins, guards |
| A2 | now | review fixes; token functions into `installer_delivery.php`; `download.php` and `deploy.php` against S4's helper contract (tests use stand-ins for the two helpers) |
| B | after S4 and S6 are merged, rebased | the `enroll.php` seam line and the include; `Worker.cs` (intake call, endpoint choice, funnel calls); `InstallFunnel.cs`; the fresh-Windows product test and its workflow job; the HTTP and MySQL exchange tests end to end; the download against S4's real helpers and a real catalog |

Two closed guard lists need an entry: `tests/repo/tenancy_resolvers.test.js`
(`portal/lib/enroll_exchange.php` calls the `enrollment_key_id` resolver) and
`tests/repo/control_plane_contract.test.js` (the public endpoint list gains `enroll_exchange.php`).
`docs/contracts/CONTROL_PLANE_API_V1.md` and the slice design (3.1: `src=msi` dropped, attempt id
for this path; 3.6: the credential slot) are edited in round B, because S6 edits both files.

Off limits until S4 merges: `windows_package.php`, `update.php`, `update_policy.php`,
`agent_update.php`, `agent.php`, `agent_modules.php`, `installer_drift_check.php`,
`cron/agent_update_report.php` and the `agent/installer/tests` files S4 edits. Off limits until S6
merges: `enroll.php`, `enroll_refusals.php`, `Updater.cs`, `Worker.cs`, `ApiClient.cs`,
`AgentState.cs`, `EnrollmentRetry.cs`, `ModuleFetcher.cs`. In `windows-agent.yml` and
`config.sample.php` S5 adds its own separate block only.

## 7. Threat list

P = PHP test without a database, M = MySQL test on the lab, H = HTTP case through `run_page.php`,
A = agent unit test, W = fresh-Windows runner, G = repository guard.

| # | Threat | Defence | Test |
|---|---|---|---|
| 1 | Forged token | 130-bit MAC under a purpose-labelled subkey, constant-time compare | P: every single-character change of a valid token fails; wrong label, wrong secret and a share token or ticket presented as a token fail |
| 2 | Guessing | 2^130 space; a wrong guess is a refused enrollment and counts against the address | H: 11th refused exchange in the window from one address is 429 |
| 3 | Non-canonical or oversized token | exact pattern, no leading zero, id range, length cap, lowercase only after folding | P: leading zero, id over range, 25 and 27 character MACs, `i l o u` in the MAC, embedded NUL and trailing newline all fail |
| 4 | Key turned off | same `bad_key` path as `enroll.php` | H+M: turned-off key gets 403 `Enrollment key not recognized`; with `enroll_stop` it gets 410 and `Retry-After`; no agent row, no token issued |
| 5 | Key expired | same expiry checks, before and under the lock | H+M: expired key gets `Enrollment key has expired`; a key that expires between resolve and lock gets the generic refusal |
| 6 | Key row deleted | unrecognizable stand-in key, same refusal | H+M: deleted row answers byte-for-byte like a bad MAC |
| 7 | Customer guard bypass | exchange runs `mp_cp_enrollment_guard` and consumption inside the same transaction | M: a customer-portal key enrolls once by token; the second exchange is refused; a revoked or expired customer enrollment is refused |
| 8 | Tenant gate bypass | same gate and tenant lock | M: key without a customer, suspended tenant, and tenant suspended between resolve and lock are refused; the device row is created only in the key's tenant |
| 9 | Existing computer moved by token | same customer and tenant mismatch rules | M: a uid enrolled under customer A is refused with customer B's token |
| 10 | Replay | an exchange is an enrollment; replay re-runs it under the same reattach rules | M: the same token and uid twice reattaches (new bearer, one agent row); a captured request cannot yield a second computer without a new uid, and a new uid is what the link already allows |
| 11 | Locking out another customer | the address limit counts refusals only; an accepted token is never refused for the address window; refusal rows are per uid | H+M: after 10 refused exchanges from one address, a valid token from that address still enrolls; a flood naming a victim's uid with bad tokens does not stop the victim's valid exchange |
| 12 | Beacon abuse | MAC and a valid key before any write; caps per attempt and per key; rows land only in the key's own tenant | P+M: bad MAC is 401 with no query; the 61st row for an attempt and the 2,001st for a key are refused; another key's cap is unaffected |
| 13 | Raw key exposure | the key value never leaves the server and is never in the MSI, registry or request | G: `enroll_exchange.php` never echoes the input; W: the installed registry, the MSI log and the captured request contain no 64-hex key |
| 14 | Token in the MSI log | **Accepted and bounded, not defended.** `ENROLLTOKEN` is hidden, which masks the command line and the property dump. Windows Installer still writes the value once when it writes the registry (`Executing op: RegAddValue(Name=EnrollToken,Value=<token>,)`), and a named file puts the token in the log's path lines. A log exists only when someone asks for one (`/l*v`) or a Windows Installer logging policy is on; who can read it is decided by where the log is written and that folder's permissions. Bounds: the setup link can be turned off or expired, every exchange is rate-limited and audited, and the customer guard is unchanged. The raw enrollment key is never in the log of a token install. An install with `ENROLLKEY=` has always written its key on the same kind of line (W: report-only line); that is an existing issue outside S5, for S7 | W: in a verbose log of an install with `ENROLLTOKEN=` the token is on exactly that one registry-write line, the command line and the property dump are masked, and any other line holding the token fails the test; the raw key is in no log of a token install, by file name or by property; every other 64-hex value in the log is identified as a known public digest |
| 15 | Token in the registry | protected key; `EnrollToken` and `InstallSource` are emptied at first start, after the slot is written; the credential slot is readable only by SYSTEM and Administrators. Windows Installer's own source list keeps the file name: accepted and stated | W: after first start both values are empty and a standard user cannot read the key; A: intake empties both on every path, and a failure at any step is finished by a second run without losing the token |
| 16 | Token in referrer, URL or access log | the token is only in a response header, a POST body or an `Authorization` header; pages send `Referrer-Policy: no-referrer` | G: no token-bearing value is placed in a URL or query string; H: the exchange refuses GET; the download response carries the no-store header set |
| 17 | Token in audit rows or refusal rows | rows hold the attempt id and key id only; device text fields are redacted before they reach `enroll.php` | M: a hostname and OS name that contain the token are stored as `[redacted]` in `audit_log` and `enroll_refusals` |
| 18 | Renamed or tokenless file | no credential, no enrollment, a clear local log line; nothing is sent | A: a named installer replaces a stopped key left in the slot; names with no token, a broken token, two tokens (last wins), `(1)` and `- Copy` suffixes, upper case, a short `~1` path; W: a tokenless install stays unenrolled and sends no exchange |
| 19 | `ENROLLTOKEN` on the command line | masked on the command line and in the property dump of the MSI log, while the registry-write line of a verbose log shows it (row 14); visible to process listings and deployment tools: accepted, and the help text says to prefer the named file | W: test 14; docs |
| 20 | Body smuggling into `enroll.php` | closed input, caller's `enrollment_key` dropped, size cap, object only | P: extra fields are gone; a body with both a token and a key uses the token's row; an array body and a 4097-byte body are refused |
| 21 | Direct use of the seam | the constant is defined only by `enroll_exchange.php` | G: `MP_ENROLL_EXCHANGE_INPUT` is defined in exactly one file; H: `enroll.php` called directly ignores an `enroll_token` field |
| 22 | Secret rotation | **S5 limit.** [S5b](AGENT_INSTALL_S5B_CREDENTIAL_REFRESH.md) supplies a replacement for a recorded code when the computer still has its sign-in, a usable setup link and a round-B agent, and its last enrollment was recorded before the configured UTC cutoff. The token key is derived from `app_secret`, so changing `app_secret` ends every token at once. **Affected:** computers installed from the MSI by token, which keep that token in the credential slot; and every downloaded named MSI and every `ENROLLTOKEN=` line held in a deployment tool. Computers installed by `.cmd` or `ENROLLKEY=` hold a key and are not affected. **Still works:** an affected computer stays online on its own sign-in (its bearer): check-ins, jobs and updates. **Fails:** its sign-in rotation is refused from then on (the token no longer verifies, and S6 records a rotation refusal); old installer files and `ENROLLTOKEN=` lines are refused like a forged token. **When it shows:** nothing is visible at the change. A computer shows it only when the portal rejects its bearer (401): it cannot enroll again, S6 stops it with 410, and it stays offline, asking again every 3 days, until it is reinstalled. New installs from old files fail at once and show as refused in the install report. **Finding them (read-only):** in S5 the portal keeps no per-computer record of which kind of credential a computer holds. The count is the number of different attempt ids (`dl=`) on `audit_log` rows with action `installer_enrollment_check` whose detail has `phase=exchange` and `result=ok`, per customer; one attempt id is one setup link on one computer, and `audit_log` is not pruned. It is an estimate, not a list. It counts too many: a parked answer, and a computer later reinstalled with a key. It also misses a computer that was already enrolled when it took a token, because that computer's exchanges are rotations of its own sign-in and write no install row. On one computer an administrator can tell by the form of the `EnrollKey` value (a token starts with `k` and contains a dash; a key is 64 hex characters) without copying it. **Recovery (staff):** download new installers and replace every `ENROLLTOKEN=` in deployment tools; on each affected computer, uninstall and then install with a new credential (the newly downloaded named MSI, `ENROLLTOKEN=<new code>`, or `ENROLLKEY=<key>`); this can be done while it is still online. Running the new file over an installed agent of the same build changes nothing (W: report-only observation, no registry write), and an install without a credential puts the old code back from the state file. The computer keeps its row, because an uninstall leaves the state file (by the installer's authoring; not shown on the runner). **After a real leak of `app_secret` the change still comes first:** whoever holds it can forge a token for any setup link, so the reinstalls are the cost | P: a token minted under one secret fails under another; the rest is a stated limit |
| 23 | Rollback to 1.28.0 with a token in the slot | **Stated limit.** Hard to reach: the MSI refuses to install over a newer version, so neither `msiexec` nor the updater can downgrade in place, and the `.cmd` always passes `ENROLLKEY=`. It needs an uninstall of 1.29.0 that leaves the `EnrollKey` value behind, then a 1.28.0 MSI run with no `ENROLLKEY=`. If it happens: the 1.28.0 agent leaves the value alone, stays online on its bearer, and its token rotation is refused with 400 and backs off from 1 hour to 24 hours. If the portal later rejects that bearer (401), the agent goes offline and posts the token as a key every 2 minutes; `enroll.php` answers 400 before any bookkeeping, so nothing is audited and S6's stop and park do not apply. **Recovery (staff):** install 1.29.0 or later from a named MSI, or with `ENROLLTOKEN=<code>` or `ENROLLKEY=<key>`; over 1.28.0 that is an upgrade, so the new credential is taken. An installer of the build that is already installed changes nothing (W: report-only observation); uninstall first in that case. An install without a credential does not fix it | stated limit; A: `IsRealKey` accepts only the exact token form |
| 24 | Download used to tie up the portal | share token, row and customer guard before any catalog work; 6 downloads at once and 2 per setup link, 429 beyond; the slot is released when the client goes away. Stated limit: a download has no overall deadline, so three setup links read very slowly can hold all six places; only the MSI download then answers 429 and the `.cmd` still works | P: the 7th concurrent download and the 3rd for one link are 429 before the file is opened; another link still downloads while one link holds its 2; a bad share token never reaches the catalog |
| 25 | Broken core publication | any helper failure is the generic refusal; never another package, never the `.cmd` | P: with the key present, each helper throwing gives the generic failure; with the key absent the response equals today's |
| 26 | Header injection through the customer name | the name part is `[A-Za-z0-9-]` only, 40 characters at most | P: names with quotes, CR, LF, slashes and non-ASCII give a safe file name |
| 27 | An installer for another customer run on an enrolled computer | **S5 limit.** The [S5b round-B agent](AGENT_INSTALL_S5B_CREDENTIAL_REFRESH.md#6-agent-round-b-no-wix-change-no-new-registry-value) keeps the previous credential until the portal accepts the replacement. Reach: an installer of the build that is already installed changes nothing (W: same ProductCode, component `cmpRegConfig` action Null, no `EnrollToken` or `InstallSource` write). It takes an installer from a different build that is named for another customer (or `ENROLLTOKEN=` for another customer), run by an administrator as an upgrade or after an uninstall. Intake then stores that token and the start-up guard saves it as last-good, so the computer's own credential is gone from both places. The portal still decides everything: the computer stays with its owner on its bearer and is never moved (rows 8 and 9), and the other customer's token is refused for it. But its sign-in rotation is refused from then on, and after a bearer loss it stays offline until it is reinstalled. The `.cmd` path stops this earlier with its ownership preflight; the MSI path has no such check in S5. **Recovery (staff):** install again with the right customer's credential: an upgrade to a newer build from the right named MSI, or with `ENROLLTOKEN=` or `ENROLLKEY=`; on the same build, uninstall first. The computer keeps its row (as in row 22) | stated limit; W: report-only same-build observation; M and H: rows 8 and 9 |

Accepted and bounded, per the slice design: the token is in the file name, the Downloads folder,
browser history, the MSI log's path lines and Windows Installer's source list. The bounds are that
the key can be turned off or expired, every exchange is audited and rate-limited, and the customer
guard is unchanged.

## 8. Acceptance

1. A fresh Windows runner installs `Milepost-<slug>-<token>.msi` by double-click equivalent
   (`msiexec /i` with no property) and the agent enrolls through the exchange; the same with a
   neutral name and `ENROLLTOKEN=`; the same with the name `… (1).msi`.
2. Every row of section 7 has its test, and the tests pass on the lab (P, M, H), in CI (A, G, W).
3. `.cmd` install, LAN deploy with `ENROLLKEY=`, and the 1.28.0 to 1.29.0 upgrade tests still pass.
4. Signed core MSI under 30,000,000 bytes, with the size change reported.
5. No migration. `enroll.php` differs from S6's version by the one seam line.

## 9. Open decisions (coordinator)

1. **The seam line in `enroll.php`** lands in round B after S6. Until then the exchange is proven
   only below the HTTP layer.
2. **No download-to-computer join** in the funnel for the MSI path. A per-download tag in the file
   name would give it; left out to keep the name and the token simple.
3. **Rollback limit** in row 23.
4. **Windows Installer's source list** keeps the file name readable by local users (row 15).
5. **Changing `app_secret` ends every token** (row 22): accepted as a stated limit for S5. S5b
   (section 11) removes it and lands before S7 removes the `.cmd`.
6. **Another customer's installer on an enrolled computer** (row 27): accepted as a stated limit for
   S5. The fix (keeping the previous credential until the portal accepts the new one) is part of S5b.

## 10. Help articles that change

Install steps (MSI instead of `.cmd`), the mass-deploy page (both `msiexec` lines, Intune and GPO
notes), the install report (new stages), the AV exclusions page (no bootstrap script on this path),
and "the link stopped working" (turning a key off stops the MSI too). The mass-deploy page also
says: prefer the named file over `ENROLLTOKEN=`; do not keep verbose Windows Installer logs of an
`ENROLLTOKEN=` install; and if a log, command line or file name holding the code was shared, turn
the setup link off or let it expire.

"Just run the installer again" needs its own line in the install and troubleshooting articles:
running the same installer over an installed agent changes nothing. It does not repair, re-enroll
or replace the stored code (shown on the runner: Windows Installer writes no registry value). To
give a computer a new code, uninstall first and then install the newly downloaded file; the
computer keeps its place in the portal. An installer of a newer version does replace the stored
code, so staff must use the right customer's file for an upgrade by hand (row 27). A computer never
changes customer by installing another customer's file: the portal refuses it.

## 11. S5b (follow-up slice, open): refresh the stored credential over the computer's own sign-in

Round A records each accepted credential and adds the heartbeat field and the operator report.
Frank approves the five-column migration through the coordinator before any core MSI rollout.
Round B adds pending credentials and automatic refresh on the computer. [Implementation and release order](AGENT_INSTALL_S5B_CREDENTIAL_REFRESH.md)

**Problem.** An MSI-installed computer keeps an enrollment token in its credential slot, and that
token is only as good as two things outside the computer: `app_secret` (row 22) and the setup link
behind it. When either changes, the computer keeps working on its bearer but can no longer rotate
it, and after a bearer loss it needs a reinstall. A key-installed computer has the second
dependency only. S7 removes the `.cmd`, after which every new Windows computer holds a token, so
S5b lands before S7.

**Shape.** A computer that is signed in (valid bearer) asks the portal, on an existing check-in or
one small authenticated call, whether the credential it holds is still usable. The portal answers
from its own records. When the credential is stale only because the secret changed, the portal
returns a new token for the same setup link, and the agent stores it through the same intake write
order as an installer's instruction. S5b also brings what S5 left out (row 27): the previous
credential is kept until the portal accepts the new one, and put back when the portal refuses it.
It is kept in the state file beside the last-good copy, not in a registry value, so an uninstall
needs no new cleanup; and the install-report claim for a refused code is settled before the old
one is restored. The
portal also records, per computer, which setup link enrolled it and which kind of credential it
holds, so staff get an exact read-only list of computers that need attention before and after a
secret change. Recording that needs a migration (Frankie's approval).

**Security rules it must keep.**
1. Only the computer's own valid bearer can ask, and the answer is bound to that computer's row,
   tenant and customer. Never for an archived or blocked computer, an inactive tenant, or across
   customers; the customer guard and the tenant gate hold.
2. A refresh never revives a setup link that was turned off, expired or deleted, and never widens
   what the computer could do before. The portal decides from the setup link it recorded for that
   computer, not from an id the computer sends.
3. It gives no enrollment authority: enrolling stays entirely in `enroll.php` (and the exchange in
   front of it). A refresh only replaces what is stored on a computer that is already enrolled.
4. The raw key never leaves the server. The token never appears in a URL, a log, an audit row or a
   refusal row. Refreshes are rate-limited, audited (computer and setup link ids only) and safe to
   repeat.
5. The agent takes a refresh only from an authenticated answer of its configured portal, never
   from a refused or unauthenticated one, never logs it, and never loses a working credential for
   one the portal has not accepted.
6. With `app_secret` leaked, the order stays: change the secret first. S5b then repairs every
   computer that still has its bearer; only a computer that loses its bearer before it refreshes
   needs a reinstall.
