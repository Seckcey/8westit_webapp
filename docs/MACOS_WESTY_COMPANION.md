# Westy Companion for Mac 0.1

**Status (2026-10-20): published and bundled with the hosted Mac installer.** The code merged to `main`
as `43b502d` ([PR #728](https://github.com/Seckcey/8westit_webapp/pull/728)). On 2026-10-20 at
02:45:47 UTC the protected Mac release tools published companion 0.1.0, built from `8374880`, ad-hoc
signed (`teamIdentifier: "ad-hoc"`, not Developer ID signed or notarized), together with agent 0.6.0
from the same commit. `installers/mac/westy-companion.zip` (1,474,408 bytes) matches the pin
`mac_agent.companion_sha256 = 40db8fb96fb64da4ca7c78bd0d8c2cd1c040bd50a41d95e45dd17c295d969d00`, and
the release receipt and the replaced files are in
`deploy-state/backups/mac-agent-20261020T024547Z-8374880…`. New installs and reinstalls through the
hosted installer now get the companion. Agent self-updates do not: they replace only the agent binary,
so a Mac that self-updated to 0.6.0 gets the companion only from a reinstall.

First physical Mac: SCOTT's MacBook Pro (Apple Silicon, agent 0.6.0 from the hosted installer). On
2026-10-20 its `/Applications/Westy Companion.app` was identical, file for file, to the published zip,
and the companion was running in two users' login sessions, each connected to the agent's socket.

Westy Companion for Mac is a menu-bar app installed with the Milepost agent. Version 0.1 does two
things: **chat with Westy** (the Safeharbor workspace for this Mac) and **remote support setup**
(RustDesk ID plus the Apple steps the person must complete). It does not see the screen, move the
mouse, type, or run commands. Those Westy computer tools remain Windows-only.

## How it fits together

| Part | Role |
|---|---|
| `/Applications/Westy Companion.app` | Menu-bar app (`com.8westit.westy-companion`, `LSUIElement`), macOS 12+, universal. |
| `/Library/LaunchAgents/com.8westit.westy-companion.plist` | Starts it in each GUI (`Aqua`) login session. The person can quit it; it returns at the next login. |
| Agent 0.6.0 broker, `/var/run/com.8westit.agent/westy.sock` | Root agent's local socket. Mints pairings and reports RustDesk setup facts. |
| `POST /api/desktop_pair.php` | Agent-authenticated pairing (existing `westy-desktop-v1` contract, Mac identity). |
| `POST /api/desktop_native.php` | The companion's presence (`connection`) with its per-pairing capability. |
| Safeharbor `/portal/desktop.php?pair=…` | The chat workspace inside the app window. Sign-in happens in the person's own browser. |

### Pairing and identity

- The companion never holds the agent bearer token. It asks the root agent over the Unix socket.
- The agent reads the caller's identity from the kernel, not from the request: `LOCAL_PEERCRED` (captured
  at connect) gives the UID and `LOCAL_PEERTOKEN` the audit session. Both must name the current console
  user, on connect, after the request arrives, and again before the reply is written.
- The portal records the pairing as `macos-uid-<uid>` / `macos-session-<asid>-uid-<uid>` so it can never
  be read as a Windows SID. Re-pairing from the same login replaces the earlier pairing.
- The companion trusts the socket only when its directory and the socket are root-owned, and checks that
  the listener's own `LOCAL_PEERCRED` is root.
- There is no code-signature check of the companion process (the agent is built without cgo). That is
  acceptable only because a Mac pairing carries no execution authority. Any future Mac computer tool
  must add a signed-peer check first.

### Chat-only on the portal

For a Mac agent, Milepost admits a pairing only for a stable 0.6.0+ build advertising
`macos_westy_companion`, and only these operations: native `connection`, and Safeharbor `bind`, `state`,
`renew`, `stop` and `sign_out`. Every other native operation and every screen, control, shell and terminal action is
refused (`unsupported_platform` or `device_unavailable`), and no task, action or execution row can be
created. Losing eligibility (downgrade, reassignment) ends presence and state too. Safeharbor's Westy
instructions tell the model not to call Windows-only tools on a Mac.

### The chat window

A WKWebView locked to the exact Safeharbor origin from the pairing: no native script bridge, no
downloads, camera or microphone, no subframe or script-opened navigation. A link the person clicks to
another site, including 8 West ID sign-in, opens in their default browser. The Safeharbor session is kept
in the app's own website data so the person stays signed in between launches. Signing out in the window
ends that session and the pairing (Safeharbor's `sign_out`); the window keeps showing Safeharbor's signed-out
page and does not pair again on its own while that page is on screen. Choosing Chat with Westy from the menu
bar, or coming back to the window, pairs again. The Windows companion likewise keeps the page visible after
Sign out, says the person signed out and offers Reconnect Westy.

macOS suspends the page while the window is in the background, so Safeharbor's 30-minute sign-in stops
renewing, and the "Continue in your browser" link a sign-in page creates when it loads is honoured for
only five minutes. From 0.1.1 the companion pairs and reloads automatically only while the window is in
front (on screen with keyboard focus). When the person opens the window or brings it to the front, a
lapsed pairing, or a page still waiting for sign-in whose link is more than five minutes old, is
replaced, so the page they see always carries a live link. A link up to five minutes old is kept, so
someone part-way through signing in is not interrupted.

## Build, sign and bundle

1. **Unsigned build (any Mac with Xcode tools):** `agent-mac/companion/build-app.sh <new-dir>` builds a
   universal app and generates its icon from `agent/WestyDesktop/Branding/westy-1.png`.
2. **Release (any controlled Mac with Xcode tools):** `tools/mac-release/build-companion.sh <commit>
   <new-dir>` builds from the reviewed commit, ad-hoc signs the app like the agent binaries, and writes
   `westy-companion.zip` plus `westy-companion-release.json` (`teamIdentifier: "ad-hoc"`). No Apple
   account is needed. Optionally add `"Developer ID Application: 8 West Ventures, LLC (TEAMID)"
   <notarytool-profile>` to sign with the hardened runtime, notarize and staple; then keep
   `notarization-receipt.private.json` private.
3. **Bundle through the protected Mac release:** build the companion from the same commit as the
   agent, copy `westy-companion.zip` and `westy-companion-release.json` into the signed agent bundle, then
   run the usual `prepare-stage.sh` and `publish-stage.sh`. `validate-bundle.sh` proves the zip's size,
   digest and zip signature against its manifest and commit; `release.php` sets
   `mac_agent.companion_sha256`; the publisher backs up any previous zip and places the new one after
   both binaries and before the config rename. An agent-only bundle leaves the existing pin untouched.
4. **Install:** the hosted installer downloads the zip with the install ticket, verifies the digest,
   bundle identity and version and `codesign --verify --strict --deep` (Gatekeeper approval is reported
   but not required; the release pin is the trust anchor, as for the agent), copies it to
   `/Applications`, installs the LaunchAgent, and starts it for the console user. A companion failure
   never rolls back or blocks the agent.
5. **Manual or MDM:** `sudo agent-mac/companion/install-companion.sh --zip <zip> --sha256 <digest>` runs
   the identical routine.

## Uninstall

`agent-mac/uninstall.sh` stops the companion, removes the LaunchAgent, removes the app only when its
bundle ID matches, and removes the socket directory.

## Not done yet

- Getting the companion onto Macs that self-updated to 0.6.0 (they need a hosted-installer reinstall).
- Verifying on real macOS 12-15 that the socket identity check, sign-in handoff and presence behave as
  the tests expect.
