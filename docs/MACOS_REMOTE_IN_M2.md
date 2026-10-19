# macOS Remote In M2 — managed password, attended connections, 30-day verification

**Status (2026-10-19): merged to `main` as `43b502d`
([PR #728](https://github.com/Seckcey/8westit_webapp/pull/728)) after green CI; the portal side is live at
`241f569`, and Mac agent 0.6.0 is published through the hosted installer by
[`tools/mac-release/`](../tools/mac-release/) (not Apple-signed or notarized). The self-update list offers
0.6.0, and the pilot Mac (device 21) updated itself to 0.6.0 on 2026-10-19. Westy Companion is not
published, device 9 (agent 0.2.4) needs a local reinstall, and the M2 flows are not yet verified on a
physical Mac.** No database migration is added. Frankie approved 0.6.0 for all clients on 2026-10-18.

M2 builds on the [M1 readiness contract](MACOS_REMOTE_READINESS_M1.md). M1's boundary is unchanged:
the agent reports enum-only facts, the portal derives the decision at the point of use, and Milepost
never claims to read Apple's privacy grants.

## Founder decisions (Frankie, 2026-10-18)

| Question | Decision |
|---|---|
| Remote tool for Macs | Finish RustDesk; no second remote-access product. |
| Unattended password | The agent sets it automatically. |
| Verification lifetime | A successful unattended test stays valid until the Mac's remote setup changes, for up to 30 days. |
| Westy on Macs | Westy Companion for Mac 0.1: chat and remote support setup, bundled with the agent ([design](MACOS_WESTY_COMPANION.md)). |

## What changes

Three capabilities are added to the registry, each authorized only for a stable `0.6.0`+ Mac build
(`mp_agent_supports_capability`): `macos_rustdesk_managed_credential`, `macos_rustdesk_attended` and
`macos_westy_companion`. An older Mac keeps the M1 behavior exactly.

### Managed unattended password

1. The agent generates a random 32-character password (no ambiguous characters) and applies it with
   RustDesk 1.4.8's own root-only `--password` command in the console user's RustDesk service. RustDesk
   accepts that command only from root and only for the installed `/Applications/RustDesk.app`.
2. **Accepted exposure.** For the moment that command runs, the password is in its command line, which
   root and endpoint-security tools that record process arguments can see. The Windows agent has the same
   property. Frankie accepted this on 2026-10-18.
3. The agent never writes the password to state, status or logs. It keeps only a non-reversible
   fingerprint, and offers the password once in the authenticated heartbeat's existing `rustdesk_pass`
   field, beside a same-heartbeat `agent_managed` readiness fact, until the portal echoes
   `rustdesk_credential.digest` (SHA-256 over a fixed context and the stored value). A mismatched digest
   makes the agent rotate rather than repeat.
4. The portal accepts the value only from a managed-credential Mac whose same heartbeat reports
   `agent_managed`, stores it in `agents.rustdesk_pass` exactly as it does for Windows, and records
   `remote_credential_rotated` (`provider=rustdesk mode=unattended_user source=agent`).
5. A failed apply retries at most every ten minutes and never restarts RustDesk. An admin can reset the
   managed password from the Remote In page (`remote_credential_reset`); the agent then sets a new one.
   For a managed Mac the manual "record the password" form is refused: nothing is stored.

### Attended Remote In

RustDesk's default approval mode lets the person at the Mac accept a connection with a click. The agent
now reports `configuration.approval` (`click_allowed`, `password_only`, `unknown`) and
`configuration.permanent_password` (`allowed`, `disabled`, `unknown`). When the current setup facts pass
and click approval is allowed, the device page offers **Connect (attended)** to admins and technicians:
the RustDesk ID and a `rustdesk://` link, with no stored password and no prior test receipt. The person
must click **Accept** on the Mac. Each start is audited as `remote_open`
(`provider=rustdesk mode=attended_user source=operator`).

### Unattended verification lifetime

The readiness generation binds the artifact, relay, RustDesk ID, credential fingerprint, approval mode,
verification method and agent token. A successful operator test receipt is valid until that generation
changes, for at most 30 days (`MP_REMOTE_RECEIPT_TTL_SECONDS`). Set
`remote_access.mac_verification_max_age_hours` (1-720) in `config.php` to shorten it; 24 restores M1's
one day. An unattended connection still requires a matching successful receipt.

### Plain setup messages

When provisioning or the managed password fails, the device page shows a fixed, plain-language fix
step for each known code (for example *RustDesk is not running in the signed-in user's session — sign in
to the Mac and leave RustDesk open*). Codes come from closed allowlists; no endpoint text is displayed.

## Operator runbook

1. **Release 0.6.0.** Build, sign, notarize and stage the agent with the existing protected Mac release
   tools. Upgrading a Mac keeps its UUID and bearer state.
2. **Attended help (no setup).** On the device page choose **Connect (attended)**, open the RustDesk link
   in the technician's RustDesk viewer (with the 8 West relay profile imported), and ask the person to
   click **Accept**.
3. **Unattended.** After the agent reports the managed password applied, run one controlled unattended
   session and record its result on the Remote In page. The Mac stays enabled until its setup changes or
   30 days pass.
4. **Apple permissions.** The person at the Mac (or an MDM profile) must allow RustDesk in Privacy &
   Security for Screen Recording and Accessibility. Westy Companion's *Remote support setup* window opens
   those panes and shows the RustDesk ID. With Jamf, a PPPC profile can pre-approve Accessibility for
   RustDesk's bundle ID and code requirement; Apple does not allow MDM to grant Screen Recording silently,
   only to let a standard user approve it.

## Not done yet

- Physical-Mac lab evidence (Apple silicon and Intel, current and previous macOS, user switching, lock,
  logout, reboot, permission revocation and network failure) for the managed password and attended flow.
- Publishing Westy Companion, and reinstalling device 9 (agent 0.2.4) locally.
- RustDesk 1.4.8 behavior is taken from its source; it must be confirmed on a real Mac before rollout.
