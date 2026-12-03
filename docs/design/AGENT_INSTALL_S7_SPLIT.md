# Agent install overhaul S7: what can go before rollout (S7a) and what must wait (S7b)

Fable design lead, 2026-12-03. Read from `D:\projects\_worktrees\codex\agent-install-s5b-b`
(4f7381ec plus round B in progress; agent line numbers may move a little when round B lands).
Names: **N** = 1.28.0 (bundled, fetcher; signed, unpublished). **N+1** = 1.29.1 (core, round B;
signed 2026-12-03 from ba9a0a0f, run 47122593476, unpublished). **N+2** = the first agent release after the rollout. Live: portal e359ee6c, 21
computers on 1.27.0 and older, `core_catalog_sha256` and `core_target_version` unset.

## 1. Answer in short

- **S7a is small.** Only one of the listed removals is dead in production today: the legacy
  byte-patch download mode. Everything else on the list is in use by a live agent, by the only
  install path that is live (the `.cmd`), or by the N and N+1 agents that are about to be rolled out.
- **Nothing in S7 forces another agent version or a re-sign before rollout.** No agent-side S7 item
  belongs in 1.29.1. They all go into one later build, N+2, signed once.
- **S7b** is three steps: a portal cleanup after the fleet is on N+1, the agent build N+2, and a
  last portal cleanup after the fleet is on N+2.

## 2. What each thing depends on (verified in code)

| Item | Who still needs it | Evidence |
|---|---|---|
| Legacy byte-patch download | Nobody when `installer_delivery.mode` is `immutable`. `?k=` links already fail there. | `portal/public/download.php:44` (immutable branch taken first), `:177-212` (the legacy branch, the only `substr_replace`); `portal/public/deploy.php:24-28` (raw-key link only when not immutable); default is still legacy: `portal/lib/installer_delivery.php:282`, `portal/config/config.sample.php:85` |
| The `.cmd` (bootstrap) | Every new Windows install today: without a core publication the link serves only the `.cmd`. After core is published it stays as "Other options". S5b section 7 step 4: removed only after round B is the published installer. | `download.php:13-14`, `:89-90` (`f=cmd`), `:166-174`; `deploy.php:203`, `:381`; `portal/lib/installer_delivery.php:902`; `portal/resources/immutable_installer_bootstrap.ps1` |
| Ticket endpoints (`installer_manifest.php`, `installer_artifact.php`) | The `.cmd` **and LAN deploy** (the agent accepts only these two paths). | `agent/EightWestAgent/LanDeployer.cs:90-91`, `:416`, `:758-844`; `portal/lib/lan_deploy.php:150`, `:196-197` |
| Modular cabinets (v1 catalog, layout `modular`) | The update of every live agent from 1.26.19 up to N-1 to N. Also `.cmd` installs with `packages=1`. | `portal/lib/update.php:167`; `portal/lib/windows_package.php:7`, `:49-63`; `portal/public/installer_manifest.php:27`, `:83-102`; agent side `WindowsPackageUpdate.cs:114-116` |
| v1 layout `embedded` | Agents older than 1.26.19 (bridge to N), LAN deploy (manifest without a query), already downloaded old `.cmd` files. | `update.php:167`; `installer_manifest.php:27`; `installer_artifact.php:61-64`; `LanDeployer.cs:469` |
| Thumbprints in the update directive | **N has no other signer check.** N accepts N+1 only by a thumbprint the portal sends. Every agent up to and including 1.29.1 also refuses a directive whose list is empty. | 1.28.0 at bc82f05d: `WindowsPackageUpdate.cs:80-81` and `:303`; today: `WindowsPackageUpdate.cs:81`, `:421`; portal `update.php:173-175`, `windows_package.php:357` |
| Thumbprint fallback in the agent (the "one-release route") | N+1, by Frank's decision of 2026-12-01 (identity pin first, thumbprint as the fallback for one release). It exists only from S6 on, so only N+1 carries it. | `agent/EightWestAgent/PackageSignerPolicy.cs:36-39` (comment: "S7 removes this fallback one release after the first release carrying S6"); not in bc82f05d |
| Thumbprints in portal config | The `.cmd` signer check and both catalog loaders. | `installer_delivery.php:613-678`; `windows_package.php:48`, `:60`, `:238-242` |
| `ENROLLKEY` on the command line | The `.cmd` puts the raw key on the `msiexec` command line. LAN deploy passes it as a WMI property (no command line). The MSI also uses the property inside itself to keep the stored key across an upgrade. | `immutable_installer_bootstrap.ps1:913`; `LanDeployer.cs:569`, `:41-43`; `agent/installer/Product.wxs:77`, `:92-112`, `:150-166`, `:247` |
| LAN deploy over WMI | **Corrected 2026-12-03 (read on production): ON** (`install_cleanup_report.php` prints `lan_deploy_enabled=yes`; the sample config's false is only the default). 0 jobs ever, 2 stored deploy accounts, 18 Windows rows advertise the capability. The null minimum version does not block a job: the check is the advertised capability. Its code needs the ticket endpoints, the v1 embedded package and `ENROLLKEY`. With LAN deploy on, the cleanup report correctly keeps `v1_removable` at `no` (`portal/cron/install_cleanup_report.php:138`). | `portal/config/config.sample.php:611-613`; `portal/lib/capabilities.php:74`, `:295`; `LanDeployer.cs:27-28`, `:1028-1090` |
| Old updater files (`run-update.cmd`, task XML) on disk | Cleanup code in N+1 deletes what an older updater left. Keep it. | `agent/EightWestAgent/PackageCache.cs:81-84` |

Build side: `agent/build-templates.ps1` already builds only the core MSI and the v2 catalog (line 2,
148-185). The signed 1.28.0 is the last v1 package there will ever be, so there is no modular
build code left to remove; only serving code.

## 3. S7a: safe before any rollout

| # | Item | Side | New agent version or re-sign? |
|---|---|---|---|
| A1 | Remove the legacy byte-patch download: the legacy branch of `download.php`, the raw-key link in `deploy.php`, the placeholder function. A portal whose mode is not `immutable` and has no core publication serves no Windows installer and says so. | Portal | No |
| A2 | Read-only report `portal/cron/install_cleanup_report.php`: prints each S7b condition of section 4 as met or not met (version bands, the three config facts by name, `.cmd` downloads in 30 days, LAN deploy switch). | Portal (CLI) | No |
| A3 | Documents: config sample comments, `portal/installers/README.txt`, `CLAUDE.md` rule wording, the slices doc (this split replaces the one S7 row), `docs/contracts` if it names `?k=`. | Docs | No |
| A4 | Prune on the production disk: `.bak` MSIs and package folders that neither pinned catalog names. Keep the live 1.27.0 packages, `agent-template-*.msi` and their pins. | Operations (coordinator) | No |

Why it is safe for every live agent and for the MSI path: A1 touches no update code
(`update.php`, `agent_update.php`, the catalogs) and nothing inside the immutable branch. In
immutable mode a `?k=` request already ends in the generic failure page (`download.php:64-65`),
so the response for it does not change.

**One gate for A1:** production `installer_delivery.mode` must be `immutable`. I inferred it (the
`.cmd` path, the v1 catalog pin and the thumbprints are live, and `installer_manifest.php:47` is
dormant otherwise) and did not read production. The coordinator reads that one named key before
the deploy. If it were `legacy`, A1 would stop every new Windows install.

**Not in S7a, and why:** the update fallback that streams `agent-template-<variant>.msi`
(`update.php:179-205`, `agent_update.php:104-130`). It does not patch bytes, about 30 test files
use it as their fixture, and it is the update path of a portal without a catalog pin. It goes with
the v1 catalog in S7b-3.

**Is S7a worth building? Yes, but only just, and never tied to a rollout step.** It removes the
one code path that changes an installer's bytes and puts a raw key in a URL, which today is one
config value away. It makes the S7b gates a command instead of a judgment. It does not shorten or
unblock the rollout. Build it while waiting for Frank's rollout decision; skip it without regret
if the worktree is needed for something else. Size: about 5 portal files and 6 test files, net
deletion, one new CLI of about 150 lines, one Astra round, review standard Normal.

## 4. S7b: what must wait, and for exactly what

**S7b-1, portal only. Condition: every Windows computer that is not archived reports 1.29.1 or
later, 1.29.1 is the published installer, and 14 days have passed with no `.cmd` download that
Frank wants kept.**

| # | Item | Exact condition | Side |
|---|---|---|---|
| B1 | Remove the `.cmd`: `f=cmd`, "Other options", `id_render_bootstrap_cmd`, the bootstrap script, ticket minting for downloads | Core catalog pinned and one real install from the MSI link done; round B (1.29.1) is that installer (S5b 7.4); help articles no longer name the `.cmd` | Portal |
| B2 | Stop serving `modular` media | No computer below N (they update to N through it: `update.php:167`) and B1 done | Portal |
| B3 | Stop putting `ENROLLKEY=` in anything the portal hands out | Falls out of B1 | Portal |

The ticket endpoints and the v1 `embedded` package stay after S7b-1 because LAN deploy still
reads them (`LanDeployer.cs:90-91`).

**S7b-2, agent build N+2 (one signing). Condition: the fleet is on 1.29.1 and at least one
update performed by a 1.29.1 agent has been seen to work.** That update is the one to N+2 itself,
so N+2 is built without the fallback and N+1 verifies it with the fallback still in hand.

| # | Item | Exact condition | Side |
|---|---|---|---|
| B4 | Remove `SignerRoute.ReleaseThumbprint` and stop requiring a non-empty list in the directive | `signer-check` says Identity for every file of the signed 1.29.1 and of N+2. The portal keeps sending the list (B7). | Agent |
| B5 | `ENROLLKEY` no longer accepted from the command line; the property stays inside the MSI to keep the stored key across upgrades | B1 done; B6 in the same build; the 1.28.0 and 1.29.1 to N+2 upgrade tests keep the stored key | Agent (WiX) |
| B6 | LAN deploy: install with `msiexec /i … /qn ENROLLTOKEN=` instead of the WMI product install; the portal hands the job a token, not a ticket and manifest | Its own design first: how the command is started on the target without WMI (this is what ASR blocks) is not decided anywhere. New capability minimum = N+2. `lan_deploy` is already on in production (corrected 2026-12-03); it stays on and unchanged until then (Frank, 2026-12-03). | Both |

Should any of this go into 1.29.1 so that we sign once? **No.** B4 would ship no fallback at all,
which is not what Frank approved. B5 changes MSI tables in the release that must upgrade the whole
fleet, and round B is ruled to change `Product.wxs` in its version only (12.7.10). B6 is undesigned
and is the highest-risk code in the agent (administrator credentials on the LAN). One N+2 build
carries all three.

**S7b-3, portal only. Condition: every Windows computer that is not archived reports N+2 or
later (or Frank names the stragglers to reinstall), and no portal rollback below the S7b-2 deploy
is wanted.**

| # | Item | Exact condition | Side |
|---|---|---|---|
| B7 | Remove thumbprints from the directive and from config | No agent at or below 1.29.1 (each refuses an empty list: `WindowsPackageUpdate.cs:81`) | Portal |
| B8 | Remove the v1 catalog, `embedded`, the ticket endpoints, the template update fallback and its pins | B6 live in N+2 and no agent below N+2; no computer below 1.26.19 | Portal |
| B9 | Final prune and documents (1.27.0 and 1.28.0 packages, `agent-template-*.msi`, runbooks, help articles) | After B8 | Operations, docs |

A computer that is switched off through all of this comes back on an old agent with no update
path once B8 is done, and needs the MSI run on it. The A2 report lists such computers by band.

## 5. Suggested rollout sequence and gates

Each numbered step needs the one before it. Frank decides steps 3 to 8 (named clients or all).

1. **Round B merges; sign 1.29.1** from the exact main tip. Gates: `signer-check` all Identity;
   Defender scan; signed core MSI under 30,000,000 bytes (expected 29.33 to 29.34 MB).
   The private acceptance lane is dormant (authorization file closed, last run 2026-10-10) and is not a gate.
   The signed 1.29.0 is never published.
2. **Proof before any computer changes.** Gates: the N to N+1 upgrade test green in CI with the
   **signed 1.28.0 to the signed 1.29.1** (`windows-agent.yml` job `signed-predecessor` with the successor inputs)
   (it passed to 1.29.0; it has to be seen once for 1.29.1);
   one upgrade on a real signed-in PC with the Companion running; the module files published and
   compared with an existing published file's owner and modes; S5b round A live and migrated
   (done, e359ee6c) and the credential report run once.
3. **Publish N (1.28.0) for the canary.** v1 packages, `package_catalog_sha256`, the 1.28.0
   certificate in `allowed_thumbprints`, `target_version` 1.28.0, `fleet_wide` false, 8WV-FRANKIE
   opted in. Gates after: it reports `modules_v1`, both modules `ready`, the terminal and the
   Companion work, offers for the other 20 unchanged against the saved offer file.
4. **N to the fleet** (`fleet_wide` true or client by client). Gate to leave: the update report
   shows every online computer on 1.28.0 and no `blocked` in `agents.modules_json`.
5. **Publish the core MSI for new installs.** v2 catalog and core MSI in place, then
   `core_catalog_sha256`. This changes the setup link for everyone to the MSI, with the `.cmd`
   under "Other options". Gate: one real install on a clean PC from the link, enrolled and seen.
6. **N+1 to the canary.** Add the 1.29.1 certificate to `allowed_thumbprints` (N has no other
   signer check), `core_target_version` 1.29.1, `fleet_wide` false with the canary opted in.
   Gates after: sign-in kept, RustDesk and the Companion work, modules still `ready`.
7. **N+1 to the fleet.** From here the portal is never rolled back below f11fd169 (and not below
   e359ee6c if any computer holds a code). No core package with a changed Codex or Cua pin until
   the agent has a plan grace period.
8. **S7b-1**, then **N+2 (S7b-2)** canary and fleet by the same switches, then **S7b-3**.

S7a (if built) is deployed on its own day, before step 3 or between any two steps, never in the
same deploy as a config change of steps 3 to 7.

## 6. Risks

- A1 changes what an unconfigured portal does (no installer instead of a patched one). Lab kits
  and browser tests that leaned on the legacy default have to set immutable mode or a core pin.
  The builder lists every such fixture; none may be weakened.
- If `allowed_thumbprints` lacks the 1.29.1 thumbprint, the portal rejects the core catalog
  (`portal/lib/windows_package.php:238-242`). Both the core update offer and the core setup link disappear.
  Check the offer line and the first canary log.
- Trusted Signing certificates are short-lived, so each signed release has its own thumbprint.
  The list must hold the one for 1.28.0 and the one for 1.29.1 until B7.
- Computers below 1.26.19 take the embedded bridge to N first. If any exist, step 4 takes one
  more update cycle for them. The A2 report counts them.

## 7. New decisions for Frank (nothing already decided is repeated)

1. Whether to build S7a at all (recommended: yes, low priority, about one Astra round).
2. For B6: LAN deploy needs a design for starting the installer on the target without WMI before
   anyone builds it. Is that wanted in N+2, or does LAN deploy wait for a later release? If it
   waits, B5 and B8 wait with it, or LAN deploy is removed instead.
3. At S7b-3: what to do with computers that never came back online (reinstall by name, or archive).
