# macOS Jamf and remote-access decision

**October 3, 2026 update:** the owner has signed up for Jamf. Its exact product,
subscription capabilities and customer pilot must be confirmed before provider
setup. The default-off Intune implementation remains available for review; the
October 2 direction below does not establish current pilot activation or claim
the new Jamf subscription is integrated. No provider configuration has been changed.

**October 2, 2026 clarification:** Intune is the selected integration path for the
new Apple mobile/customer management slice, following the owner's request to use
his Microsoft business platform if licensed. Intune supports Mac enrollment and
management as well as iPhone/iPad; Jamf is not mandatory. Exact licensing,
customer-specific tenant consent and Apple setup remain unverified. This updates
the provider direction below without replacing the existing Milepost Mac agent,
claiming remote-access acceptance or authorizing a purchase. See
[customer mobile management](CUSTOMER_MOBILE_MANAGEMENT.md). The earlier Jamf
evaluation and Mac privacy findings below remain historical decision evidence.

**Status (2026-08-14): M1 implementation authorized on an isolated development branch; no Jamf purchase,
partner application, customer enrollment, database migration, merge, or production deployment.** It
refines the Mac portion of `MACOS_LINUX_AGENT_GAMEPLAN.md`; the implemented M1 contract is recorded in
`MACOS_REMOTE_READINESS_M1.md`, and every later slice still requires its own branch, worktree, tests, and
approval.

## Decision

1. **Use Jamf Pro as the leading managed-Mac control plane, subject to an MSP quote and a controlled
   trial.** For Milepost's multi-customer model, evaluate Jamf's Service Provider/MSP path rather than an
   ordinary single-customer subscription.
2. **Keep Milepost as the device system of record and operator workflow.** Jamf manages enrollment,
   package/profile delivery, configuration, updates, and managed-state visibility. It does not replace the
   Milepost agent, tenancy boundary, inventory, audit trail, or capability contract.
3. **Keep self-hosted RustDesk as the leading production Remote In transport.** Jamf should deploy and
   configure the vendor-signed RustDesk app and make the remaining Apple consent steps manageable. This
   preserves Milepost's existing operator path and gives the strongest documented opportunity for access
   at the macOS login or lock screen. It must pass a real pilot before selection.
4. **Pilot Jamf Remote Assist beside RustDesk as a comparison and fallback, not as the sole remote path.**
   Jamf Remote Assist cannot start while a Mac is locked, and Jamf's published API documents session
   history/export but no supported endpoint for starting a session.
5. **Use guided RustDesk only for explicitly unmanaged or attended support.** Without device management,
   Milepost cannot guarantee installation, permission persistence, service health, or unattended
   availability.
6. **Do not promise an Apple security bypass.** Jamf reduces deployment, admin-rights, configuration, and
   drift problems. It does not silently grant every privacy permission and does not remove the user's
   Screen Recording decision.

Jamf does not manage Linux. The Linux L1 presence/inventory work remains an independent agent project and
must not wait on this decision.

## Correction to the earlier Mac plan

The historical plan said that an MDM PPPC/TCC profile could pre-grant both Screen Recording and
Accessibility and remove both manual setup steps. That was too broad and is superseded.

M1 corrects the stale pre-grant wording in the Mac agent documentation, comments, and status contract.
Neither the agent nor the portal claims that the Milepost daemon can inspect privacy grants belonging to
RustDesk; a controlled real session remains the evidence boundary before normal launch is enabled.

Apple's current contract is narrower:

- Legacy PPPC cannot grant Screen Capture. It can deny access or allow a standard user to make the choice.
- Legacy PPPC's Accessibility grant is deprecated beginning with macOS 26.2 and removed in macOS 27.
- macOS 27 replaces parts of PPPC with declarative Privacy settings. The current interfaces are pre-release,
  use organization justification, and retain a user-facing consent flow. They are not an evergreen silent
  Screen Recording grant.

The supportable product promise is **managed and guided consent**, with readiness reported honestly and a
remote launch withheld whenever a required fact is missing.

## Current product findings

### Jamf Pro and the MSP model

Jamf Pro currently provides automated enrollment, inventory, smart groups, policies and scripts, app
lifecycle management, patching, remote commands, FileVault workflows, and declarative-management
Blueprints. Jamf also advertises a purpose-built MSP program: Jamf Insights supplies a multi-tenant view,
and the Service Provider plan combines Insights, Jamf Pro, Auto Update, and MSP support.

The public business-pricing page is quote-only and offers a 14-day trial. No current public Jamf Pro/MSP
per-device price or minimum commitment was found. Jamf's official Remote Assist launch Q&A says Remote
Assist is included with Jamf Pro without a separate license, but that entitlement must be confirmed in the
current written quote. Jamf Now is not the selected product: it is the small-business MDM tier, while the
required Remote Assist and MSP integration path are Jamf Pro capabilities.

### Jamf Remote Assist

Jamf Remote Assist provides browser-based screen control, terminal access, file transfer, Settings and
reboot commands, and multi-monitor support. Current requirements include macOS 11 or later, Jamf Remote
Assist enabled, push notifications, the Cloud Services connection, outbound TCP 443 to Jamf's Remote Assist
services, appropriate technician privileges, and permission for screenshots/Screen Recording.

Its state behavior is load-bearing for Milepost:

| Mac state | Jamf Remote Assist behavior |
|---|---|
| User logged in and unlocked | Attended; the user must Accept. Decline or no response blocks the session. |
| No user logged in | Unattended is supported with Apple Remote Desktop enabled and local account credentials. |
| User logged in and Mac locked | Session cannot start. |
| FileVault preboot | No third-party agent is available before the encrypted OS is unlocked. |

Jamf's published API exposes Remote Assist history and export operations. It does not currently document a
create/start-session endpoint. A Milepost button that directly starts Jamf Remote Assist is therefore
unproven; the safe first operator handoff would be a link to the appropriate Jamf tenant/console, with no
session secret in the URL.

### Jamf-managed RustDesk

RustDesk's current documentation provides an MDM-oriented Mac service installation, password/click approval
modes, centralized settings, and a setting that permits a permanent password at the login or lock screen in
supported client versions. Its self-hosted design attempts a direct connection and falls back to the
configured relay. This aligns with Milepost's existing RustDesk fields, relay, and Remote In workflow.

The remaining risks are real:

- RustDesk still requires Screen Recording, Accessibility, and sometimes Input Monitoring consent on the
  Mac.
- Milepost must prove the vendor signature, exact bundle identity, service/user-session process, relay host
  and key, credential state, and permission readiness.
- The current `rustdesk://` handoff is not yet proven as a supported, stable integration contract, and the
  portal cannot verify the technician client's relay/key configuration.
- Running the RustDesk control plane remains Milepost's responsibility: patching, relay availability,
  certificates, monitoring, backups, bandwidth, access control, and audit correlation.

These costs are acceptable only if the pilot proves the locked/login-window workflow that Jamf Remote
Assist cannot provide.

## Target architecture

```mermaid
flowchart LR
    P["Milepost portal\ntenancy, device record, readiness, audit"]
    A["Milepost Mac agent\npresence, inventory, readiness"]
    M["Future optional Jamf Pro / MSP tenant\nunlicensed until demand and pilot proof"]
    C["Supported Mac\nMilepost + vendor-signed RustDesk"]
    R["Milepost-controlled RustDesk\nID and relay services"]
    T["Authorized technician client"]
    J["Jamf Remote Assist\npilot comparison / fallback"]

    A -->|"existing HTTPS contract"| P
    M -.->|"future Apple MDM / DDM"| C
    A --- C
    C <-->|"remote session"| R
    R <-->|"remote session"| T
    M -.->|"separate comparison path"| J
    J -.-> C
```

Architecture rules:

- The Milepost Mac agent must remain healthy when Jamf is unavailable. Heartbeat and inventory cannot
  depend on Jamf APIs or Jamf process state.
- No Jamf API client, APNs certificate, MDM token, or partner credential belongs in the Mac agent.
- The first M1 implementation needs no Jamf API integration and no database migration. Its no-customer-data
  lab is manually scoped and deploys only operator-pinned artifacts; Jamf remains a future optional control
  plane after demand justifies a trial or quote. Milepost independently reports local readiness.
- Jamf must never receive the Milepost agent bearer token or RustDesk unattended password. The unattended
  password must never appear in a URL, command argument, policy output, audit detail, log, or support ticket.
- Do not place multiple Milepost customers into an unproven flat Jamf tenant. Production must use either a
  customer-owned Jamf connection or a Jamf-approved MSP/service-provider tenant model with independently
  verified customer isolation.
- If a future direct Jamf connector is justified, its credentials are encrypted server-side and tenant
  owned, its first role is read-only inventory/readiness/session-history synchronization, and device mapping
  requires tenant/client ownership plus serial number or hardware UUID. Hostname alone is not identity.

## Controlled pilot

The pilot has two gates. The first is a no-customer-data lab trial. The second is a wider internal dogfood
only after the lab passes.

### Gate 0 - commercial and security answers

Before purchase, obtain a written Jamf MSP/Service Provider quote that answers:

- per-Mac price, fleet minimum, contract term, onboarding cost, and trial-to-paid transition;
- whether standalone Jamf Pro or the full Jamf for Mac bundle is required;
- Remote Assist entitlement for the exact plan;
- per-customer instance/tenant model, Jamf Insights scope, administrator isolation, and API isolation;
- data region, Remote Assist session-data retention, subprocessors, DPA, and audit export;
- supported SSO and technician-role model;
- whether Jamf supports any start-session API or stable per-device console link;
- supported macOS versions and the production timeline for macOS 27 declarative Privacy settings;
- APNs certificate ownership, annual renewal process, and offboarding/export requirements.

Obtain corresponding written RustDesk answers for the supported Milepost launch method, macOS signing and
notarization identity, update/support SLA, audit APIs, web-client licensing, and relay/data path. TeamViewer's
documented integration API is the contingency benchmark only if RustDesk cannot provide a supportable
Milepost handoff.

### Gate 1 - four-lane lab trial

Use at least four controlled test lanes. A smaller hardware pool may rotate roles, but every combination
must be evidenced:

- Apple silicon on a current generally supported macOS release;
- Intel if the intended customer fleet still contains supported Intel Macs;
- administrator and standard-user accounts;
- one Apple Business/Automated Device Enrollment flow and one manual Device Enrollment flow;
- current macOS and N-1; macOS 27 only on separate beta hardware until Apple and Jamf support is final;
- one controlled technician workstation with the exact supported RustDesk/Jamf setup.

Install both Jamf Remote Assist and Jamf-managed RustDesk on the lab Macs. Test:

1. Clean enrollment, package/profile scope, installation, reboot, user switch, upgrade, removal, and
   re-enrollment.
2. Screen Recording, Accessibility, and Input Monitoring flows for admin and standard users; revoke each
   permission and prove the failure is detected and actionable.
3. Attended, logged-in-and-locked, logged-out/login-window, and no-console-user states. Record FileVault
   preboot as an expected unavailable state rather than claiming a bypass.
4. Jamf Remote Assist acceptance, locked-screen refusal, local-credential requirements, audit history, and
   network path.
5. RustDesk service/login agent, vendor signature, relay host/key, permanent-password policy, lock/login
   access, session audit, and technician-side configuration.
6. Network failure and recovery; for pilot diagnostics, use a deterministic reviewed relay path over
   approved encrypted egress rather than allowing an unexplained P2P/relay mix.
7. Secret inspection across browser history, URIs, process lists, Jamf policy output, Milepost audit detail,
   endpoint logs, crash output, and support notes.

### Gate 2 - internal dogfood

After Gate 1 passes, expand to 6-10 internal/controlled Macs for at least one normal support cycle. Do not
enroll customer Macs until pricing, tenancy, legal terms, package signing, and the selected remote transport
all pass their gates.

Record at minimum: successful connection rate by Mac state, median time to first control, failure reason,
permission drift, session start/end/outcome, operator, tenant, device, and rollback result.

## Pass/fail decision rule

Choose **Jamf-managed RustDesk as the primary production Remote In path** only if it consistently passes:

- logged-in locked and logged-out/login-window access on the supported Mac matrix;
- permission persistence and accurate readiness after revocation;
- a secure, vendor-supported launch/handoff from Milepost or an approved temporary console workflow;
- tenant and operator authorization in both Milepost and the remote-service control plane;
- audit correlation without exposing the unattended password;
- signed/notarized identity stability across upgrade and rollback;
- measured relay/data path, recovery, and operational support.

Keep **Jamf Remote Assist as fallback/comparison**, not the sole channel, unless Jamf changes and proves its
locked-Mac and integration limitations. Use **guided unmanaged RustDesk** only for explicitly attended
break/fix support.

If RustDesk remote transport passes but the Milepost launch contract fails, use the supported RustDesk web
console temporarily and evaluate TeamViewer's documented remote-access API before building around an
undocumented URI. If RustDesk fails locked/login-window reliability, do not ship unattended Mac support.

## Implementation sequence

Only M1 is authorized for branch-local implementation. Later items remain planning only.

1. **M1 - Remote readiness and safe launch (locally replayed; validation in progress).** Keep the existing
   agent/API/storage shape. Add structured, bounded local readiness; centrally compute portal readiness;
   block launch and credential display until required facts and a matching controlled-session receipt
   pass. M1 adds no Jamf credentials, Jamf API dependency, or schema migration.
2. **M2 - Fleet-grade package.** Ship the Milepost daemon and signed login helper in a Developer ID-signed,
   notarized package. Generate OS-appropriate Jamf templates from the exact shipped Milepost and RustDesk
   identities. Keep RustDesk's vendor signature intact.
3. **J1 - Optional Jamf read connector.** Only after purchase and tenant-model proof, use a separate
   tenant-owned integration to synchronize a narrow allowlist of inventory, management state, profile state,
   and Remote Assist history. It remains read-only first.
4. **J2 - Remote provider UI.** Only after a supported launch mechanism is acceptance-proven, let Milepost
   select a tested provider and record the operator/reason/outcome. No embedded provider credentials.
5. **L1 - Linux presence/inventory.** Continue on its own branch and worktree from the then-current main.
   Jamf is not a Linux dependency and Mac remote work must not broaden Linux capabilities.

The platform foundation merged through PR #338 at `7e3c5b6`. The original M1 worktree was checkpointed at
`802f73b` and remains frozen; only that M1 delta was replayed onto the fresh
`codex/macos-remote-readiness-m1` branch rooted at the merged foundation. The replay preserves the later
SNMP exact-device pilot/window, polling, credential-test, interface, and LLDP behavior plus the Graph mail
configuration. It is still local and must pass the Mac and current SNMP gates before publication. Never
reuse an SNMP working directory for M1.

## Sources checked on 2026-08-14

- [Apple PPPC services](https://developer.apple.com/documentation/devicemanagement/privacypreferencespolicycontrol/services-data.dictionary)
- [Apple PPPC authorization values](https://developer.apple.com/documentation/devicemanagement/privacypreferencespolicycontrol/services-data.dictionary/identity)
- [Apple declarative per-app privacy settings](https://developer.apple.com/documentation/devicemanagement/appsettingsappdictionaryobject)
- [Apple enrollment methods](https://support.apple.com/guide/deployment/enrollment-methods-for-apple-devices-dep08f54fcf6/web)
- [Apple Business automated deployment](https://support.apple.com/guide/deployment/deploy-devices-apple-school-manager-business-depd3a5dd518/web)
- [Jamf Pro](https://www.jamf.com/products/jamf-pro/)
- [Jamf business pricing and trial](https://www.jamf.com/pricing/)
- [Jamf MSP program](https://www.jamf.com/partners/managed-service-providers/)
- [Jamf Remote Assist enablement](https://learn.jamf.com/r/en-US/jamf-pro-documentation-current/Enabling_Jamf_Remote_Assist)
- [Jamf Remote Assist session behavior](https://learn.jamf.com/r/en-US/jamf-pro-documentation-current/Starting_a_Jamf_Remote_Assist_Session)
- [Jamf Remote Assist inclusion](https://www.jamf.com/blog/meet-jamf-remote-assist/)
- [Jamf Remote Assist API surface](https://developer.jamf.com/jamf-pro/docs/privileges-and-deprecations)
- [RustDesk Mac permissions](https://rustdesk.com/docs/en/client/mac/)
- [RustDesk macOS MDM service setup](https://github.com/rustdesk/rustdesk/wiki/macOS-Auto%E2%80%90Start-Service-Setup-%28for-Remote---MDM-Deployment%29)
- [RustDesk advanced security settings](https://rustdesk.com/docs/en/self-host/client-configuration/advanced-settings/)
- [RustDesk self-host architecture](https://rustdesk.com/docs/en/self-host/)
- [RustDesk current pricing](https://rustdesk.com/pricing/)
