# S1: install funnel telemetry and bootstrap quick fixes

Slice 1 of the [install overhaul](AGENT_INSTALL_OVERHAUL_SLICES.md). Portal only: no agent release,
no migration, no config key, no feature switch. It ships with a normal `deploy.sh` portal deploy and
works at once.

## 1. What it is for

Today the server sees a download click and, sometimes, an enrollment. Roughly one download in five
ends with a device online and we cannot see where the other four stop
([diagnosis 1.5](AGENT_INSTALL_OVERHAUL_DIAGNOSIS.md)). After S1 a technician or admin can open
**Install results** and see, per day and per attempt, how far each install got, the Windows
Installer exit code, how long it took, how fast the download was and which security product was on
the PC. The same funnel receives the MSI path in S5.

## 2. Scope

In:
1. Server-side audit rows for the manifest, artifact and enrollment-check requests.
2. A ticket-authenticated stage beacon, `POST /installer_stage.php`.
3. The bootstrap posts a few stage beacons, on success and on failure.
4. A new page, **Install results** (`install_report.php`), linked from Add a computer.
5. Four bootstrap fixes: progress bar off, TLS 1.2, no redundant hashing, `MSIFASTINSTALL=7`.

Out (do not build):
- Any change under `agent/`, `agent-mac/`, `agent-linux/`, `realtime/`, `relay/`.
- Any change to the `.cmd` first line or the two handoff sources in `installer_delivery.php`
  (`MP_OUTER_POWERSHELL`, `MP_ELEVATED_POWERSHELL`). The unelevated stage keeps its rule: it never
  touches the ticket or the network. Consequence, accepted: a `.cmd` that was never run, a declined
  UAC prompt and a chain blocked before the bootstrap starts all look the same in the funnel
  ("Downloaded, not started").
- Any change to `enroll.php`, to enrollment authority, or to what the manifest and artifact
  endpoints serve or refuse.
- A new table or column.

## 3. Design

### 3.1 Attempt id

One download = one install ticket = one attempt. The attempt id `dl` is

```
dl = first 16 hex characters of HMAC-SHA256(subkey, "milepost:install-funnel:attempt:v1" || raw ticket nonce)
```

where `subkey` is `id_derive_subkey(app_secret)` and the nonce is the ticket's 16 random bytes. It
is not a credential, cannot be turned back into the nonce or the ticket, and is the only thing from
the ticket that is ever stored.

`installer_delivery.php` gains one function that returns the claims of an **authentic** install
ticket without the time checks:

```php
/** Signature and shape checks of id_verify_install_ticket(), without the expiry/skew checks. PURE. */
function id_install_ticket_claims(string $subkey, string $token): ?array   // ['kid'=>int,'iat'=>int,'exp'=>int,'nonce'=>string(raw 16 bytes)]
```

`id_verify_install_ticket()` keeps its signature, behaviour and the source text the guards pin; it
may be rewritten to call the new function, provided every existing test passes unchanged.

### 3.2 Funnel rows

New file `portal/lib/installer_funnel.php`. It is the **only** writer of the four new actions and
the only place that builds their detail string. Rows go to `audit_log` through `mp_audit_write()`
with the explicit tenant of the enrollment key's client (from
`mp_enroll_tenant_gate(tenant_resolve_by('enrollment_key_id', $rowId))`), `user_id` and `agent_id`
null.

Detail grammar: space-separated `key=value`, fixed order, `dl` first, the client name last. Every
value except the client name comes from an allow-list or is a bounded integer; nothing sent by the
endpoint is stored as free text.

| Action | When | Detail |
|---|---|---|
| `agent_download_immutable` (exists) | `download.php` hands out the `.cmd` | unchanged, with ` dl=<id>` appended: `client=<name> variant=<v> dl=<id>`. The row now carries the client's tenant. |
| `installer_manifest` | manifest endpoint answers a request whose ticket is authentic | `dl=<id> result=<ok\|refused> reason=<slug> layout=<embedded\|modular> variant=<lite\|full> client=<name>` |
| `installer_artifact` | artifact endpoint finishes (or abandons) a stream, or refuses an authentic ticket | `dl=<id> result=<ok\|refused> module=<core\|execution\|remote> bytes=<n> sent=<n> aborted=<0\|1> client=<name>` |
| `installer_enrollment_check` | enrollment-check endpoint answers an authentic ticket | `dl=<id> phase=<preflight\|verify> result=<ok\|existing_identity\|unavailable> client=<name>` |
| `installer_stage` | stage beacon accepted | `dl=<id> src=bootstrap stage=<s> status=<s> exit=<n> detail=<slug\|-> ms=<n> dur=<n> bytes=<n> http=<n> os=<n> av=<slug,slug\|-> client=<name>` |

Rules:
- `reason` for a refused manifest is one of `ticket_expired`, `key_inactive`, `customer_guard`,
  `catalog`, `evidence`, `other`. The existing literal reasons written to the server log stay as
  they are; the slug is an extra, fixed classification chosen at each call site.
- **A request whose ticket is not authentic (bad signature, malformed, missing) writes nothing.**
  An authentic but expired ticket is recorded (that is the "ran it after four hours" case).
- A key row that no longer exists, or whose tenant cannot be resolved, writes nothing.
- `sent` and `aborted` come from the stream itself: the artifact endpoint calls
  `ignore_user_abort(true)` before streaming and records the byte count passed and
  `connection_aborted()` afterwards, on both the catalog and the legacy branch.
- **Cap:** at most 60 funnel rows per `dl` in any 7 days (counted with the tenant and time-window
  index, `detail LIKE 'dl=<id> %'`). Past the cap the manifest, artifact and enrollment-check
  endpoints keep serving and simply stop recording; the beacon answers 429.
- **Telemetry never blocks.** Every funnel write is wrapped so that a database error, a missing
  tenant or a cap changes nothing about what the endpoint returns. The enrollment key is never
  released later, and a refusal is never turned into a success, because of telemetry.
- No ticket, nonce, share token, enrollment key, agent uid, hostname or user name is written.
- The four new actions get plain labels in `MP_AUDIT_ACTION_LABELS` (`portal/lib/audit_trail.php`).
- `installer_funnel.php` is added to `RESOLVER_CALLERS` in `tests/repo/tenancy_resolvers.test.js`.
  No endpoint gains a direct `tenant_resolve_by()` call.

### 3.3 Stage beacon

`POST /installer_stage.php`, class `public-special` (registered in
`docs/contracts/CONTROL_PLANE_API_V1.md` and the `KNOWN` list of
`tests/repo/control_plane_contract.test.js`).

- `enforce_https()`. `Authorization: Milepost-Install <ticket>` only, read with
  `id_extract_install_ticket($_SERVER)`; never a query string, form field or cookie.
- Accepts a ticket that is authentic and not older than `exp + 7 days` (constant
  `MP_IF_GRACE_SECS = 604800`). Telemetry is the only thing an expired ticket can do. The key row
  must still exist; it may be inactive or expired.
- Body: JSON object, at most 2,048 bytes, exact types, unknown key refused.

| Key | Required | Rule |
|---|---|---|
| `v` | yes | integer `1` |
| `stage` | yes | one of `bootstrap_start`, `protected_cache`, `security_preflight`, `manifest_request`, `manifest_validation`, `customer_scope`, `artifact_download`, `artifact_verification`, `artifact_size`, `artifact_hash`, `artifact_signature`, `artifact_publisher`, `artifact_signer_pin`, `cache_promotion`, `installer_launch`, `enrollment_verification`, `complete` |
| `status` | yes | `started`, `completed`, `failed`, `restart_required`, `pending` |
| `exit_code` | yes | integer, -2147483648 to 4294967295 |
| `detail` | no | one of the 19 protected-cache step names (`paths_resolution` … `result_log_verification`) or `not_started` |
| `elapsed_ms` | no | integer 0 to 86,400,000 (since the bootstrap started) |
| `duration_ms` | no | integer 0 to 86,400,000 (this stage) |
| `bytes` | no | integer 0 to 2,000,000,000 |
| `http_status` | no | 0, or 100 to 599 |
| `os_build` | no | integer 0 to 999,999 |
| `av` | no | array of at most 8 strings of at most 64 characters |

- `av` holds the product names Windows Security Center reports. The server maps each to a slug by
  case-insensitive match (`defender`, `bitdefender`, `avast`, `avg`, `norton`, `mcafee`, `sophos`,
  `eset`, `kaspersky`, `trendmicro`, `malwarebytes`, `webroot`, `crowdstrike`, `sentinelone`,
  otherwise `other`), stores the sorted, de-duplicated slugs and discards the names.
- Answers, all `no-store` with an empty body or `{"ok":false}`: `204` accepted, `400` bad body,
  `401` no or unusable ticket (one generic answer), `405` not POST, `429` capped.
- S5 adds a second credential scheme and more stages to this same endpoint; nothing else changes.

### 3.4 Bootstrap beacons

New seam in `immutable_installer_bootstrap.ps1`, mockable and fail-soft:

```powershell
function Send-MpStageBeacon { param($PortalBaseUrl, $Ticket, $Stage, $Status, $ExitCode, $Detail, $DurationMs, $Bytes, $HttpStatus, $OsBuild, $SecurityProducts) }
```

- One `Invoke-RestMethod -Method Post` with `-MaximumRedirection 0 -TimeoutSec 5`, the same
  `Authorization` header as the manifest request, JSON body per 3.3. It **never throws, never
  writes to the host, never changes the exit code** and adds `elapsed_ms` from one stopwatch
  started when the install function is entered.
- It is not called for `administrator_check` or `input_validation` (no trusted URL or ticket yet,
  and a non-elevated run must still never reach the network).

Beacons, at most seven per run:

| # | When | Stage / status | Carries |
|---|---|---|---|
| 1 | After the administrator and input checks, before protected storage | `bootstrap_start` / `started` | `os_build` |
| 2 | Security preflight done | `security_preflight` / `completed` | `av` |
| 3 | The MSI and every cabinet are downloaded | `artifact_download` / `completed` | `bytes` (all files), `duration_ms` |
| 4 | Just before Windows Installer is called | `installer_launch` / `started` | |
| 5 | Windows Installer returned 0 or 3010 | `installer_launch` / `completed` or `restart_required` | `exit_code`, `duration_ms` |
| 6 | End of a successful run | `complete` / `completed`, `restart_required` or `pending` | `exit_code` |
| F | Any failure after beacon 1 | the failing stage / `failed` | `exit_code` (the process exit code the user sees, including 213 and 221 to 239), `detail` (the protected-cache step when the stage is `protected_cache`), `http_status` when the manifest request failed |

- The failure beacon is sent from the direct-run trailer at the bottom of the script (it is the one
  place that knows the final exit code), through a small named function so Pester can test it.
- The ticket is kept for beacons in a variable of its own and cleared in the `finally` block.
  `$env:MP_TICKET` is still cleared where it is cleared today. The ticket is never printed or logged.
- `Write-MpInstallerResult`, its `ValidateSet`, the result-log format and every exit code are
  unchanged.

### 3.5 Bootstrap quick fixes

1. **Progress bar off.** Every web request in the script runs with
   `$ProgressPreference = 'SilentlyContinue'`.
2. **TLS 1.2.** Before the first request: if `[Net.ServicePointManager]::SecurityProtocol` is not
   `SystemDefault` (0) and does not include `Tls12`, add `Tls12`. Never remove a protocol and never
   override `SystemDefault`.
3. **No redundant hashing.** Each downloaded file is SHA-256 hashed exactly twice: once to accept
   the download, once immediately before Windows Installer is called (the existing
   `Assert-MpCachedInstallerReady` / pre-launch `Assert-MpPackageFiles`). The hashes inside cache
   promotion (`Publish-MpVerifiedInstaller`, and both calls inside `Publish-MpVerifiedPackage`) go;
   promotion keeps its path, regular-file, ACL and size checks and the package seal check. This is
   a deliberate choice of "twice" over the diagnosis's "once": the check next to the launch is the
   one that defends against a change after verification, and it stays.
4. **`MSIFASTINSTALL=7`** is added to the property string passed to `MsiInstallProduct`.

### 3.6 Install results page

`portal/public/install_report.php`, class `session-page` (`require_login()`), GET only, tenant
scoped: every query carries `tenant_id = tenant_require()`. Registered in `mp_screens()` as a child
of `deploy.php` with search words, and in the control-plane contract. Server-rendered, no new
JavaScript, values escaped with `e()`.

- `?days=` is 7, 14 (default), 30 or 90; anything else is 14. `?show=failed` filters the attempts.
- **Summary line:** downloads, started, finished, and "finished out of started" as a percentage,
  for the period.
- **By day** (newest first, UTC day, labelled as such): Downloads · Started · Got instructions ·
  Installer downloaded · Installed · Failed · New Windows computers. The first six count distinct
  attempts by the day of the event; "New Windows computers" counts that tenant's `enroll` rows with
  an agent whose OS is Windows.
- **Attempts** (latest 100 in the period): downloaded at · client · result · where it stopped ·
  exit code · total time · download speed · security software · Windows build. Result is one of:
  *Installed*, *Installed, restart needed*, *Installed, check-in not confirmed*, *Failed*,
  *Stopped* (started, no final beacon), *Downloaded, not started*. Stages are shown in plain words
  (the mapping lives next to the query in `installer_funnel.php`), with the raw stage name as a
  `title`.
- Empty state: one sentence saying results appear after the next download.
- Add a computer (`deploy.php`): the sentence that says failures before first contact "are visible
  only on the computer" is replaced with a true one and a link to Install results. No new `require`
  in `deploy.php`, no second stacked table, `aria-live` or `layout_header`.
- If a stylesheet changes, bump `MP_ASSET_VER`.

## 4. Threats and how each is closed

| Threat | Closed by |
|---|---|
| Ticket, key or token ends up in an audit row | Only `dl` (one-way) is stored; the builder takes typed fields, not strings from the request; test scans every row written for the ticket, the nonce and the key |
| Endpoint-controlled text stored or shown | Allow-lists and bounded integers only; AV names are mapped to slugs and discarded; the page escapes everything |
| Audit table flooded | Authentic ticket required; 60 rows per attempt; a forged or missing ticket writes nothing |
| Expired ticket gains authority | Grace applies to the beacon only; the manifest, artifact and enrollment check keep `id_verify_install_ticket()` |
| Telemetry breaks installs | Every write is fail-soft on the server; the beacon is fail-soft and 5 s bounded on the PC |
| Cross-tenant read | Rows carry the client's tenant; the page filters on `tenant_require()`; isolation test |
| Unelevated or pre-validation network call | No beacon before the administrator and input checks; handoff sources untouched |

## 5. Acceptance criteria

1. A full bootstrap run against a test portal leaves, for one `dl`: one download row, one
   `installer_manifest result=ok`, one `installer_artifact result=ok` per file with
   `sent = bytes` and `aborted=0`, and beacons 1 to 6 in order. The page shows the attempt as
   *Installed* with a time and a speed.
2. A failed run (each of: protected-cache step failure, manifest 401, hash mismatch, Windows
   Installer 1603) leaves a `failed` beacon with the stage, the user-visible exit code and, where it
   applies, the cache step or HTTP status. The page shows *Failed* and where.
3. An expired ticket: the manifest answers the same 401 as today and records
   `result=refused reason=ticket_expired`; the bootstrap's failure beacon is accepted.
4. A forged or missing ticket leaves no row anywhere. The same holds for a ticket in the query string.
5. With `audit_log` writes failing, the manifest, artifact and enrollment check answer exactly as
   they do today.
6. No audit row written by any path contains the ticket, its nonce, the enrollment key or the share
   token.
7. Tenant A never sees tenant B's attempts or counts.
8. The bootstrap's behaviour, messages, result log and exit codes are unchanged apart from 3.4 and
   3.5; every existing Pester, PHP and repository test passes, edited only where this spec changes
   the pinned behaviour (and each such edit is listed in the report).
9. Hash count: embedded layout 2, modular Lite 4, modular Full 6. The property string contains
   `MSIFASTINSTALL=7`. Downloads run with the progress bar off. TLS 1.2 is added only when missing.
10. A `.cmd` downloaded before the deploy still installs (it sends no beacons; the server rows are
    still written).

## 6. Tests

| Test | Where it runs | Covers |
|---|---|---|
| `portal/tests/installer_funnel_test.php` (new, no database; add to the `php` job list in `ci.yml`) | CI `php` | attempt id (stable, 16 hex, differs per nonce, not a substring of the nonce or ticket); `id_install_ticket_claims` (authentic expired accepted; forged, malformed, wrong purpose refused); `id_verify_install_ticket` unchanged; body parser accept/refuse table for every key and bound; detail builder; AV slug map |
| `portal/tests/installer_funnel_mysql_test.php` (new; add to the `mysql` job list) | CI `mysql`, lab | real HTTP against `php -S`: beacon 204/400/401/405/429 and the stored row; grace window edges; rows from manifest (ok, each refusal class, forged = none), artifact (`sent`, `aborted`), enrollment check; tenant stamped on every row including the download row; cap; fail-soft with a broken audit table; secret scan over all rows; report query isolation between two tenants; page needs a login and renders the six results |
| `portal/tests/ImmutableInstallerBootstrap.Tests.ps1` (extended) | `windows-agent.yml` Pester on `windows-2022` | beacon order on success for embedded and modular; failure beacon per failing stage with the mapped exit code and detail; no beacon for the two pre-validation stages; a throwing beacon changes nothing; output never contains the ticket; progress preference seen inside the mocked download; TLS rule (three starting values); hash counts; `MSIFASTINSTALL=7`; `-MaximumRedirection 0` on the beacon |
| `tests/repo/install_funnel.test.js` (new) | CI `guards` | `installer_stage.php`: `enforce_https`, header-only ticket, no `$_GET`/`$_REQUEST`/`$_COOKIE`; the four new action names are written only by `installer_funnel.php`; the handoff sources contain no web request and no beacon; `install_report.php` calls `require_login()` and filters on `tenant_require()` |
| Existing suites | CI | `immutable_delivery_test.php`, `installer_enrollment_mysql_test.php`, `setup_link_page.test.js`, `immutable_enrollment_delivery.test.js`, `windows_agent_hotfix.test.js`, `control_plane_contract.test.js`, `tenancy_resolvers.test.js`, `navigation_map.test.js`, `guided_computer_setup.test.js`, fixtures of `setup_links_admin_only_test.php` and `setup_status_test.php` |
| Product check (lead) | lab stack | drive a synthetic install with `curl` against a throwaway portal + MySQL, open Install results as two tenants, read the page |

## 7. Release notes for the coordinator

- Portal deploy only (`deploy.sh`), no migration, no config change, launch enabled.
- After the deploy: download one installer from Add a computer, run it on a test PC, and confirm the
  attempt appears on Install results. The page is the production check for this slice.
- Rollback: `deploy.sh --rollback`. Rows already written are harmless audit rows.
- Help articles to update: add "Install results" (staff); the "Add a computer" article's line
  about failures being visible only on the computer.
