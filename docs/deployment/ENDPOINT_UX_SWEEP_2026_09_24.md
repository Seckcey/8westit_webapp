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

Implementation and isolated preview checks are complete; production release evidence will be appended after the protected deployment and signed artifact publication.

- PHP endpoint presentation suite: 23 checks, including old/new package responses, incomplete/failed output, Mac output, escaping, unknown meters and filesystem filtering.
- Native operation contract suite: 80 checks; existing workspace summary suite: 31 checks.
- Alert state machine suite: 31 checks including capacity defaults and authored-policy preservation. Its pre-existing private fixture emits optional missing-module warnings without failing.
- Focused repository checks: 68 passed, with three Linux-only artifact checks skipped on Windows; all five Linux release checks then passed in an isolated Coastline container.
- Linux Go tests and vet passed on Coastline. The full race/package build is required in CI; the reused local release image has no C compiler.
- Browser preview verified desktop/mobile layout, confirmation enablement, section navigation by mouse/keyboard, software filtering, stale readings, Mac security visibility, and no browser errors during those checks. Fixtures are synthetic and cannot dispatch device actions.

Preview harness: `tools/endpoint-preview/router.php`, only enabled under PHP's development server with `MP_ENDPOINT_PREVIEW=1`. It is outside the production web root. Container tests use an isolated Coastline directory and loopback port; no desktop containers are used.
