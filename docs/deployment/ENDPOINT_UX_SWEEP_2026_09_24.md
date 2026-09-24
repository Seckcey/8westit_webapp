# Endpoint workspace redesign

Frankie approved the Linux overview and restart-review concept on September 24, then requested the same treatment for the other agent pages. This change covers the Linux, macOS, and Windows endpoint detail pages. Android's separate fleet/enrollment workspace is outside this endpoint-detail change.

## Result

Staff opening a Linux or Mac agent now land directly in one native workspace. Overview answers which device this is, what needs attention, current usage, and what happened recently. Performance, software and updates, services, activity, and device details have dedicated sections. Searchable tables replace raw output where the device response can be interpreted reliably. Full technical output remains available in a disclosure.

Restart, software installation, service changes, scripts, and agent upgrades use a review drawer. It identifies the device, describes the consequence, and retains the exact device-specific confirmation. Westy stays an optional request with an explicit health-sharing choice.

Windows adopts the same open-row layout and attention-first overview. Performance and hardware details move out of Overview. Remote access remains in the header. Existing Tools, Commands, Scripts, Software, and Activity functionality stays available through labeled sections. Keyboard arrows, Home, and End navigate the tabs. All panels remain server-rendered so existing telemetry and job watchers continue to bind.

## Honest data and boundaries

- Linux agent 0.2.2 and earlier returned installed packages for `package_scan`. Those results are labeled software inventory. Version 0.2.3 performs a read-only apt simulation against the device's saved package lists and returns bounded structured candidates. It does not refresh package lists, install software, or use the privileged helper. Failed, truncated, malformed, and incomplete responses cannot become selectable updates.
- Mac update labels and service/process output have separate parsers. FileVault, System Integrity Protection, and firewall readings retain their reported/unknown states and inventory timestamp.
- Missing or stale native health remains unknown. A completed process with a nonzero exit remains failed. Waiting jobs poll only their existing, tenant-scoped status; polling never dispatches or retries a device action.
- Native disk alerts exclude temporary/system filesystems. Default free-space thresholds on persistent native disks are capped at 15% warning and 5% critical of capacity, preserving the existing 20/5 GiB ceilings. Authored thresholds, Windows rules, and alert lifecycle/hysteresis remain authoritative.
- Tenant/customer ownership, role checks, operation receipts, CSRF, device policy, platform capability gates, and release verification remain in the existing server and device paths. No client activation or permission scope is expanded.
- Native views permit same-origin status polling while retaining the sensitive-page prohibition on external scripts and connections. Credential handoff pages keep their default `connect-src 'none'` policy.

## Fidelity review

| Approved direction | Implemented check |
| --- | --- |
| Clear device identity and presence | Name, client breadcrumb, operating system and last-seen text above sections |
| Flat attention rows | Restart, updates and alerts each have a short explanation and a next action |
| Three readable usage meters | Processor, memory and primary disk; unknown readings have no fabricated zero |
| Compact recent activity | Human action names, result, local time and result links |
| Right-side review drawer | Consequence, exact device confirmation, cancel and disabled-until-confirmed action |
| Quiet navy visual treatment | Existing brand/suite navigation preserved; outlined secondary actions and blue primary action |
| Responsive layout | Desktop checked at 1440 and native desktop width; 390px viewport has no page-level horizontal overflow |

The existing Milepost logo, account menu and suite launcher are retained instead of the placeholder identity in the generated concept. The disk meter uses amber rather than implying a critical alert solely from percentage used.

## Validation and release status

The redesign was merged in PR #542 and deployed through the protected production workflow. Live acceptance identified an Ubuntu apt dependency annotation that the 0.2.3 software-check parser rejected safely; the 0.2.4 follow-up accepts that format and retains malformed-output rejection. Its PR records the final deployment and repeat software-check evidence.

- PHP endpoint presentation suite: 25 checks, including old/new package responses, incomplete/failed output, Mac output, escaping, unknown meters and filesystem filtering.
- Native operation contract suite: 80 checks; existing workspace summary suite: 31 checks.
- Alert state machine suite: 31 checks including capacity defaults and authored-policy preservation. Its pre-existing private fixture emits optional missing-module warnings without failing.
- Focused repository checks: 68 passed, with three Linux-only artifact checks skipped on Windows; all five Linux release checks then passed in an isolated Coastline container.
- Linux Go tests and vet passed on Coastline. The full race/package build is required in CI; the reused local release image has no C compiler.
- Browser preview verified desktop/mobile layout, confirmation enablement, section navigation by mouse/keyboard, software filtering, stale readings, Mac security visibility, and no browser errors during those checks. Fixtures are synthetic and cannot dispatch device actions.

Preview harness: `tools/endpoint-preview/router.php`, only enabled under PHP's development server with `MP_ENDPOINT_PREVIEW=1`. It is outside the production web root. Container tests use an isolated Coastline directory and loopback port; no desktop containers are used.

## Production evidence

- Initial merged source: `08f1a4794d5d6c25775a69c579bdace4cf316191`, [PR #542](https://github.com/Seckcey/8westit_webapp/pull/542).
- Exact-main CI [36062066404](https://github.com/Seckcey/8westit_webapp/actions/runs/36062066404), protected deploy [36062809711](https://github.com/Seckcey/8westit_webapp/actions/runs/36062809711), and post-publication audit [36062927181](https://github.com/Seckcey/8westit_webapp/actions/runs/36062927181) passed.
- `milepost-ec2` release state and signed-in browser both confirmed the new release. PHP's `www-data` identity verified all four Linux/Mac artifact hashes and signatures; native scope remained tenant 1/client 2 and the existing Mac artifacts/trust key were preserved.
- Coastline's signed 0.2.3 update job `6746` completed with exit 0. Host package readback was `0.2.3-1`, and the agent reported successful restart, authentication, rollback-cache commit and helper reload. Read-only health job `6747` completed and rendered uptime, processor load, memory availability and pressure readings.
- Software job `6748` failed safely on apt's trailing `[]` and `[package:architecture ]` dependency annotations. The 0.2.4 regression covers both valid forms plus malformed/trailing content. This follow-up also corrects singular quantities, missing-report wording, Mac-specific health guidance and explicit device identity in action drawers.
- Signed-in Windows agent 4 showed the new overview and sections; installed-software search narrowed 37 entries to the matching Tailscale entry. Existing update and remote-access controls remain available.
- Signed-in Mac agent 9 showed the new workspace, hardware details and remote-access entry. Its installed 0.2.4 Mac agent does not support the newer native operation protocol; unavailable health/actions are labeled accordingly. No Mac software was changed or Mac operation success claimed.
- Chrome Browser runtime supplied DOM, console and screenshot evidence at native 2560×1215, 1440×1000 and 390×844. Direct Browser screenshots were used for the final visual comparison; the CUA screenshot wrapper intermittently omitted the existing logo despite correct DOM/image loading, while direct Chrome capture rendered it correctly. The approved concepts were inspected with `view_image`. The comparison covered identity, navigation, attention rows, meters, recent activity, typography, spacing and the review drawer. Existing branding and measured-data copy are intentional deviations; no material layout mismatch remained.
- Real operating-system package installs, reboots, service changes, scripts, Windows remote sessions and Westy provider calls were not part of acceptance. Restart/confirmation states and unavailable/failure states were exercised in the isolated synthetic preview.

### Completed Linux software-check acceptance

The 0.2.4 correction was merged as `7596156905c6794b11590b55bb6bae57647997ab` in [PR #543](https://github.com/Seckcey/8westit_webapp/pull/543). Exact-main CI [36063928616](https://github.com/Seckcey/8westit_webapp/actions/runs/36063928616), protected deploy [36064744279](https://github.com/Seckcey/8westit_webapp/actions/runs/36064744279), and post-publication audit [36064824015](https://github.com/Seckcey/8westit_webapp/actions/runs/36064824015) passed. Both Linux packages were rebuilt from that exact source; `www-data` verified their hashes/signatures and the unchanged Mac release. The Linux amd64 package SHA-256 is `ed61486ca6d778c5d5bbfdb88285f34f2f5c16e9b208a390b850cfa08e8a7a42`; arm64 is `9350c4e4078071c0d2fc871ef88c3295395532344e1165f8101f78f9b34a7183`.

Coastline update job `6752` completed with exit 0 and the host reported `milepost-agent 0.2.4-1`. Read-only software check `6756` completed and rendered 36 candidate updates with installed and available versions. Selecting `console-setup-linux` opened the correct device/package review with installation disabled until the exact confirmation; the review was canceled and no operating-system software was installed.

Acceptance also caught a same-document navigation issue: after polling marked a selected job complete, its result link pointed to the page's existing fragment and did not fetch the new output. The final UI follow-up uses an explicit, user-triggered reload of the current GET result. An executed JavaScript regression verifies both status updates, no automatic navigation, one reload on selection, stopped polling, and no operation redispatch. Final deployment and live interaction receipts are recorded in that follow-up PR.
