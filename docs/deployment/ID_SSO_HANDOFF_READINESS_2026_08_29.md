# Milepost ID handoff readiness — 2026-08-29

## Why source and configuration both matter

The accepted RS256-only contraction on 2026-08-24 removed Milepost's legacy
identity-token `sso_secret`. That was correct for identity verification: the
portal accepts RS256 tokens through ID's public keys and must not regain HS256
identity trust.

The later request-time authorization-feed code also read `sso_secret`, even
though that feed remains HMAC-signed. With the intentionally removed field,
fresh suite admission failed closed as `suite_authorization_feed_unavailable`.
Changing the browser link alone cannot repair that refusal.

This release separates the two purposes:

- `sso_secret` remains the legacy HS256 identity-token setting and stays absent
  in an RS256-only production configuration.
- `authorization_feed_secret` is required for the signed request-time
  authorization feed. It is never used to verify or mint identity tokens.
- There is no compatibility fallback between the fields. A missing or invalid
  feed key fails closed before a network request.
- Token lifetime, MFA policy, tenant binding, product checks, role checks,
  authorization-feed freshness, and session-version checks are unchanged.

## Required release order

This remains a separately approved production configuration change plus source
deployment. Never place the protected key in Git, a command line, a log, or a
release receipt.

1. Through the protected operator mechanism, add
   `suite_sso.authorization_feed_secret` to Milepost's server-only config. Use
   the issuer's existing authorization-feed HMAC key. Keep
   `token_algorithms => ['RS256']` and do not restore HS256 identity acceptance.
2. Preserve the protected pre-change configuration backup and its ownership and
   mode. Do not expose or copy the key into the checkout.
3. Deploy the reviewed source only after the config key is present. The old
   source ignores the new purpose-specific field, so this config-first step does
   not broaden identity trust.
4. Verify a fresh ID session enters Milepost without the local password form,
   including one browser restored by the 30-day remembered-sign-in path.
5. Verify the safe client and network-integration returns, and confirm there are
   no new `suite_authorization_feed_unavailable`, signature, role, tenant,
   product, MFA, or session-version refusals.

## Rollback boundary

SSO recovery is fix-forward only because the old source cannot read the new
purpose-specific field. If source rollback is unavoidable, restore the exact
protected pre-release configuration and source together, while keeping
`token_algorithms => ['RS256']`. That returns Milepost to the known pre-release
baseline: public and local password/break-glass login must work, but suite SSO is
expected to remain unavailable.

The rollback verifier must prove the exact configuration preimage, protected
ownership and mode, RS256-only token policy, and public local-login availability.
It must not require or claim a successful suite admission. Restore SSO only by
fixing forward with the reviewed purpose-specific key and source, followed by a
fresh signed-in browser acceptance. Never synthesize an old-source `sso_secret`,
restore an older whole configuration, enable HS256 token acceptance, or extend
the suite token to make rollback appear successful.
