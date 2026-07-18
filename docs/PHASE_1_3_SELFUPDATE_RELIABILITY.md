# Phase 1.3 — Self-update reliability (guard extraction + first coverage)

**Scope:** a bounded, buildable, non-gated slice of capability 1.3 ("modular self-updating agent,
secure versioned protocol, health recovery, signed updates"). It hardens the **most
safety-critical agent code** — the anti-brick self-update guards — by making them pure and
unit-tested, with **no runtime behavior change**, no schema, no kill-switch flip, and without
touching the production-signing gate.

## Why this slice

The scout confirmed the agent already has substantial self-update (SHA-256 verified,
version-increase-only, host-pinned, decoupled MSI apply via a one-shot SYSTEM task), self-heal
(stale-binary restart, at-most-once per on-disk version), reconnect/backoff, and WiX service
recovery — but the two structural guards that keep a bad/hostile directive from ever reaching the
download path (**version-increase-only** and **https-on-the-pinned-portal-host**) lived inline in
`Updater.MaybeUpdate` and had **zero tests**. That is exactly the code you must trust before any
"fleet-proven self-update," so it is the highest value-per-risk step.

## What changed

- **New `agent/EightWestAgent/UpdateGuards.cs`** — two pure, side-effect-free predicates:
  - `IsVersionUpgrade(current, target)` — both must parse as `System.Version` and target must be
    **strictly greater**; unparseable either side → `false` (fail closed; blocks downgrade and
    same-version reinstall).
  - `IsAllowedUpdateUrl(url, portalUrl)` — absolute **https** url whose **host equals the portal
    host** (case-insensitive); empty/malformed/off-host/unparseable-portal → `false`.
- **`Updater.cs`** now routes its version and url decisions **through** those guards instead of
  inline checks. Behavior is identical (every previously-skipped case still skips); the SHA-256
  verify, launched-attempt backoff, and escalating verify-failure backoff are unchanged.
- **`agent/EightWestAgent.Tests/Program.cs`** — first unit coverage of the self-update safety
  path: the two guards (upgrade/downgrade/reinstall/unparseable/null; https/http/off-host/malformed/
  case-insensitive host/explicit-:443/empty), the launched-attempt backoff
  (`ShouldSkipUpdateForBackoff`), the **escalating** verify-failure backoff
  (`ShouldSkipUpdateForVerifyBackoff`, incl. the 2^(fails) escalation), and the self-heal
  at-most-once marker (`AlreadySelfHealedFor` / `RecentUpdateAttempt`). These use in-memory
  `AgentState` field-sets (pure reads — no disk I/O), keeping the harness hermetic.
- **`tests/repo/phase1_3_selfupdate_guards.test.js`** — a static wiring guard (runs in the Node
  repo suite, no .NET): pins that the guards stay pure/fail-closed, that `Updater` routes through
  them (the inline checks can't silently return), and that the harness exercises them. The
  *behavioural* proof is CI's "Windows agent build + assertion harness" job.

## Deliberately out of scope (why 1.3 stays PARTIAL)

- **Production Authenticode signing** — GATED (needs a real certificate + Mary/Frankie approval);
  Phase 1C readiness stands, the gate stays CLOSED. Not touched.
- **Hot-loaded module system** — the agent's job types/capabilities are compiled-in; a plugin
  framework is a separate, larger design.
- **Running-version / caps fleet visibility** — `hello.agent_version`/`caps` are sent but only
  logged by the backend; surfacing per-endpoint running version + update health is a good next
  slice (additive; needs a small heartbeat/presence read-side).
- **Fleet-proven self-update success** — needs real endpoints; this slice raises confidence by
  proving the guards, not by running a fleet.

## Version bump

**Deliberately not bumped.** This change is behavior-preserving (a pure extraction + tests, no
functional agent change), so bumping `EightWestAgent.csproj` / `Product.wxs` would ship a
functionally-identical "new version" and cause needless self-update churn if ever rolled out. The
version bumps with the next *functional* agent change, per the CLAUDE.md rule.

## Verification

- Static wiring guard: `tests/repo/phase1_3_selfupdate_guards.test.js` — green in the Node suite.
- Behavioural: the .NET assertion harness (exit 0 = pass) runs in CI's Windows agent job. (This
  host has no .NET SDK; CI is authoritative for the agent build + harness, as documented.)
- Full repository guard suite + PHP lint + hosted CI.
