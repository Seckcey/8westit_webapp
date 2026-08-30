# Milepost ID handoff readiness — 2026-08-29

Status: source review only. This standalone main-based repair has not been
merged or deployed, and it does not change production configuration. PR #422
belongs to unrelated active customer-integration work and must not be used as
the release vehicle for this repair.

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

This is a source-first release followed later by one separately approved
production configuration repair. Never place the protected key in Git, a
command line, a log, or a release receipt.

1. After a separate ID deployment approval, deploy ID PR #80 and verify that
   exact release.
2. After a separate Milepost deployment approval, deploy this standalone
   Milepost source repair while
   `suite_sso.authorization_feed_secret` is still absent. Suite admission must
   remain fail-closed before a feed fetch in this safe intermediate state,
   while public local password and break-glass login remain available. This
   step does not change Milepost's configuration.
3. Separately review and approve the protected one-field configuration repair
   and its readiness proof. That later repair path is not part of this source
   pull request and is not authorized by a green source build. Its closed
   runtime projection must contain, immediately
   after `readiness_receipt_sha256`, the exact nonsecret fields
   `readiness_revision`, `readiness_auth_sha256`, and
   `readiness_suite_revocation_sha256` in that order. The independently reviewed
   implementation must be green before the repair controller is installed or
   run.
4. Run the controller in plan mode with the exact final merged Milepost
   revision, the canonical receipt digest through
   `--expected-readiness-receipt-sha256`, and the two exact approved canonical-LF
   source identities:
   - `/srv/8west/apps/milepost/current/lib/auth.php`: 54,160 bytes, SHA-256
     `c858e12663cc646c8f296e465402574fa8928a98bb446883df84f9e56375ed7f`
   - `/srv/8west/apps/milepost/current/lib/suite_revocation.php`: 23,573 bytes,
     SHA-256
     `ace59516b4b10b670308d0d8f16c0c7f3074728809655b3e4da5d82261e65d69`

   The readiness revision, operator revision, and exact live `current.sha` must
   be identical. The readiness source hashes, operator digests, compiled tuple,
   and exact live snapshots must also be identical. The revision is taken from
   the final merged release; do not hardcode a pre-merge or pre-amendment head.
   Confirm the plan is read-only and proposes only
   `suite_sso.authorization_feed_secret`.
5. Only after a separate production/configuration approval, run the
   controller's one-field apply through the protected operator path. Keep
   `token_algorithms => ['RS256']`; never restore HS256 identity acceptance.
6. Start a fresh normal ID session and verify it enters Milepost without the
   local password form. Then verify the safe client and network integration and
   confirm there are no new `suite_authorization_feed_unavailable`, signature,
   role, tenant, product, MFA, or session-version refusals.

The 30-day remembered-browser check belongs to PR #79. Windows Hello,
fingerprint, Face ID, or another passkey one-tap option follows in PR #81,
which is based on PR #79. That later lane remains part of the overall sign-in
goal, but it requires its own coordinated review and approvals and must not be
mixed into this immediate source repair.

Production release proof never normalizes source files. A one-byte change,
CRLF or mixed line endings, swapped files, wrong length, wrong hash, wrong
operator digest, wrong live revision, or wrong readiness receipt is a refusal.
The preserved Windows worktree forms—55,332 bytes / SHA-256
`dc7ba39bbe7a4806a50f889843a1e66baf3fbdce33a26dd65c8ecd0eeb4856cb`
for `auth.php` and 24,144 bytes / SHA-256
`7fd7fc1b9c0376abaf39f05c0955900d8d91620bd40541b7868d183939908d0e`
for `suite_revocation.php`—are valid local provenance inputs only and must be
refused as production identities.

## Rollback boundary

Before the one-field apply, this standalone source repair can be rolled back
without a config rollback because the protected configuration has not changed.
After the apply,
SSO recovery is fix-forward only because the old source cannot read the new
purpose-specific field. If source rollback is unavoidable after that boundary,
restore the exact protected pre-release configuration and source together,
while keeping `token_algorithms => ['RS256']`. That returns Milepost to the
known pre-release baseline: public and local password/break-glass login must
work, but suite SSO is expected to remain unavailable.

The rollback verifier must prove the exact configuration preimage, protected
ownership and mode, RS256-only token policy, and public local-login availability.
It must not require or claim a successful suite admission. Restore SSO only by
fixing forward with the reviewed purpose-specific key and source, followed by a
fresh signed-in browser acceptance. Never synthesize an old-source `sso_secret`,
restore an older whole configuration, enable HS256 token acceptance, or extend
the suite token to make rollback appear successful.
