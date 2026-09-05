# Guided staff experience release — 2026-09-05

The approved Home and Add computer designs are live at [Milepost](https://support.8westit.com).
The release makes daily work easier for 8 West IT staff with little IT experience: four everyday
destinations, clear next steps, a prominent Add client entry, three-step computer setup, readable
status and contained technical details. The existing fleet and advanced controls remain available.

## Approval, identity and release evidence

Frankie approved the concepts and implementation, then explicitly approved merging and deploying
PR #453 at unchanged head `0b5c78b5b464b8edfe62467a4c1231d908bcf883`, with an instruction to
preserve other agents' work. The final merge's `portal` tree was verified identical to that head.

| Evidence | Verified result |
|---|---|
| Implementation | [PR #453](https://github.com/Seckcey/8westit_webapp/pull/453), merged 2026-09-05 05:39:26 UTC |
| Released commit | `1b62e3e4bfceeb4fa269274fe3cdc260083de64a` |
| Previous production | `39b2acadedb0ceecc18f69a57196388edc65e915` |
| Approved-head CI | [33947079671](https://github.com/Seckcey/8westit_webapp/actions/runs/33947079671), passed |
| Exact-main CI | [33947780254](https://github.com/Seckcey/8westit_webapp/actions/runs/33947780254), every required job passed |
| Protected preflight audit | [33948138835](https://github.com/Seckcey/8westit_webapp/actions/runs/33948138835), `AUDIT OK`, no baseline drift |
| Protected deployment | [33948178744](https://github.com/Seckcey/8westit_webapp/actions/runs/33948178744), `DEPLOY OK` at 05:49:29 UTC |
| Protected post-audit | [33948245029](https://github.com/Seckcey/8westit_webapp/actions/runs/33948245029), `AUDIT OK`, zero changes / zero deletions |
| Host and roots | `milepost-ec2`, hostname `ip-172-31-31-195`; app `/srv/8west/apps/milepost/current`; Apache DocumentRoot `/srv/8west/apps/milepost/current/public` |
| Live marker | Canonical `deploy-state/current.sha` equals the released commit; rendered assets use `v=20260905a` |

Deployment used the manual protected workflow with `migration=none`. Thirty application files
changed, none were deleted. The post-audit validated all 279 deployable files against the release.
The receiver created the backup below before applying changes and completed its acceptance,
Apache reload and receipt. Apache and MySQL remained active; no rollback was required.

Backup directory:
`/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260905T054928Z-1b62e3e4bfceeb4fa269274fe3cdc260083de64a.2HauR1`

Receipt: `deploy-receipt.json` inside that backup directory. Preserve this rollback evidence.
The next protected release uses
`expected_current_sha=1b62e3e4bfceeb4fa269274fe3cdc260083de64a` unless a fresh live check
shows a subsequent authorized release. A documentation-only merge does not advance this marker.

## Other work and production state preserved

Before merge, the installer repair task was idle and its completed repair was already included.
The separate SEO redesign was active in its own repository. No competing Milepost deployment was
running. All pre-existing Milepost worktrees were clean and remained at their own heads:

| Worktree | Preserved head |
|---|---|
| `D:\projects\8_west_milepost` | `7e20934323971bbbae42d61934a3ee331f185dbe` |
| `D:\projects\8_west_milepost_installer_repair` | `02c560751974048926a71779ccd8f2f8eb70279d` |
| `D:\projects\8_west_milepost_bitdefender_activation` | `53eabcce134413da96e889adca961c32d80262ef` |
| `D:\projects\8_west_milepost_bitdefender_docs` | `df4ef4e845df0e57e29fffd5baee8e81c168eec4` |
| `D:\projects\8_west_milepost_bitdefender_phase2a` | `457ae08715bfee5ab459858d639b6945b1a336ff` |
| `D:\projects\8_west_milepost_bitdefender_slice3` | `d68b78354bc3902582932ecec4691f601a6c143d` |

Implementation and release documentation used their own `codex/` branches and isolated worktrees.
The unrelated draft SNMP PR #429 was left alone. The protected workflow serialized deployment
and enforced the expected live baseline; no lock, drift or approval gate was bypassed.

Before/after SHA-256 comparisons proved that production `config.php` and both signed installer
templates were unchanged. This preserves the recent certificate-pin repair, Bitdefender settings,
tenancy and automation switches. No credentials, installer tickets or enrollment tokens were
printed or stored in release evidence. No other product was deployed or reconfigured.

## Authenticated production acceptance

Frankie signed in himself and replied **Ready — signed in**. The existing signed-in Codex browser
showed the previous Dashboard before deployment and the new Home afterward. Verification used
ordinary page navigation and read-only UI interactions, with no client creation, new setup link,
installer download, endpoint enrollment, remote command, scan, approval or configuration save.

| Flow | Live result |
|---|---|
| Home | New title, everyday navigation, real client/work summaries and loaded coastal/Westy artwork; no page overflow |
| Clients | Prominent Add client link opens the review form; copy explains that the business belongs to the current organization; Trueskil remains with its connected computer |
| Setup | Selected existing Trueskil through the GET form, reached system selection, then resumed an existing setup; This computer / Another computer instructions work |
| Technical setup details | At 390 × 844 CSS pixels, long commands/links use wrapping within the panel and all Copy buttons stay inside the viewport; no horizontal document overflow |
| Mobile navigation | The menu opens and exposes the everyday destinations |
| Needs attention | Current work and older command history have separate views; Review issue points to the existing device timeline |
| Reports | Search filters to Trueskil and opens the existing executive report successfully |
| Security | Real endpoint list and detail render; pending license authentication and missing incident evidence remain visible; Request Quick Scan remains available under existing gates and was not invoked |
| Alerts / Automatic fixes | Both render at 390px without document overflow; Automatic fixes displays the actual enabled master-switch states |
| Computers | Original fleet view remains available, includes Trueskil, and retains its 20-second automatic status refresh |

Desktop screenshots `live-home.png`, `live-setup.png`, `live-security.png` and the narrow
`live-setup-phone.png` were inspected with `view_image`. They remain in the operator's external
Codex visualization directory, outside the repository and deployable tree. Technical secrets were
kept closed for screenshots. Browser viewport emulation was reset and the tab returned to Home.
Production appearance preferences were not changed; the live walkthrough used the current dark
preference. Both themes, density, high contrast and reduced motion were exercised locally as
recorded in the [design handoff](../design/MILEPOST_GUIDED_EXPERIENCE.md).

## Automated validation and limits

Exact-main CI passed PHP, two-tenant isolation, real-time backend, Westy browser contracts,
ShellCheck, macOS and Linux native/package tests, Windows agent assertions, Authenticode
readiness, and the final CI gate. Repository guards reported **1,415 passed, 23 skipped, zero
failed**. Focused local acceptance included 384 PHP checks, 172 immutable-delivery checks,
29 onboarding browser checks, and the scope-picker script-encoding regression.

This is the bounded presentation release. Setup connection status uses a real manual refresh;
creating a link does not claim that a computer connected. The pre-existing Bitdefender licensing
discrepancy and its separate founder scan acceptance remain in their own workstream. This release
does not claim a new Windows/macOS/Linux installation, a provider action, fleet rollout, or a
product v1.0 declaration. No required deployment or UI acceptance item remains for this slice.
