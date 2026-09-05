# Milepost ID handoff readiness — 2026-08-29

Status: complete. PR #428 merged as
`dafa08808d17b84a366f9e18e940f790bcb35bb4`, and its deployable portal source
is live. Production suite SSO is enabled, the required
`suite_sso.authorization_feed_secret` setting is populated, and the public
Milepost handoff uses `https://id.8westit.com/launch.php?product=milepost`.
No protected value is recorded here.

PR #432 merged as `ae6d6749d0245d79d56c34637182cae830a6205a`
and removed the unused one-shot repair workflows and tooling introduced by
PRs #430 and #431. Those retired packages and artifacts are not part of the
production path and must not be installed or consumed. PR #422 belongs to
unrelated active customer-integration work and was not used as the release
vehicle for this repair.

## Why source and configuration both matter

The accepted RS256-only contraction on 2026-08-24 ended Milepost's use of the
legacy identity-token `sso_secret`. That was correct for identity verification:
the portal accepts RS256 tokens through ID's public keys and must not regain
HS256 identity trust.

The later request-time authorization-feed code also read `sso_secret`, even
though that feed remains HMAC-signed. When that field was absent, fresh suite
admission failed closed as `suite_authorization_feed_unavailable`.
Changing the browser link alone cannot repair that refusal.

This release separates the two purposes:

- `sso_secret` remains the legacy HS256 identity-token setting. RS256-only
  production does not accept it as identity trust.
- `authorization_feed_secret` is required for the signed request-time
  authorization feed. It is never used to verify or mint identity tokens.
- There is no compatibility fallback between the fields. A missing or invalid
  feed key fails closed before a network request.
- Token lifetime, MFA policy, tenant binding, product checks, role checks,
  authorization-feed freshness, and session-version checks are unchanged.

## Completed production state

- Milepost keeps RS256-only identity-token verification.
- The authorization feed uses its separate, purpose-specific setting.
- The central-login link returns through ID's Milepost launch route, so an
  existing ID session can enter Milepost without a second credential prompt.
- Future portal releases use the ordinary Milepost production workflow. No
  retired installer, repair controller, package artifact, or special workflow
  is required.

If this repair ever needs to be changed, keep the source and its one required
setting paired and retain RS256-only identity-token verification. Do not reuse
the retired PR #430/#431 artifacts or restore HS256 identity acceptance.
