# Authenticode Certificate — Founder Decision Brief (P1)

**Status: decision brief only. Nothing is purchased, configured, or signed by this document.**
It packages the choice that gates prerequisite **P1** of
[`../V1_0_RELEASE_BOUNDARY_PROPOSAL.md`](../V1_0_RELEASE_BOUNDARY_PROPOSAL.md) — the single
longest-lead item between today's repo and a declarable v1.0. Requirements and definitions live in
[`AUTHENTICODE_WIDER_ROLLOUT_GATE.md`](AUTHENTICODE_WIDER_ROLLOUT_GATE.md) (the gate) and
[`../PHASE_1C_AUTHENTICODE_READINESS.md`](../PHASE_1C_AUTHENTICODE_READINESS.md) (the pipeline that
is already built and CI-proven with a disposable test certificate).

## What's already done vs. what only you can do

- **Done (Phase 1C):** a fail-closed signing pipeline (`agent/signing/`) that signs the exe + MSI,
  enforces SHA-256 digests and RFC 3161 timestamping, refuses unknown artifacts, never re-signs
  RustDesk, and proves in CI that byte-patching breaks a signature. It runs today against an
  ephemeral self-signed certificate — which creates **no public trust**.
- **Only founders can do:** choose and procure the real certificate (a legal-identity purchase),
  and approve the production-signing sprint that wires it in.

> **Legal entity (founder-supplied, 2026-07-19):** the registered legal entity is
> **8 West Ventures, LLC** (California); *8 West IT* is a **DBA** under it. Identity validation
> must be filed under **8 West Ventures, LLC** with its exact registered details — Microsoft
> validates legal entities, not trade names. If the validation flow offers a trade-name/DBA field,
> list "8 West IT"; otherwise the certificate subject (and the publisher end users see in Windows
> install prompts) will read the legal name. **Signing-sprint alignment items:** once the profile
> is issued, copy the ACTUAL certificate subject verbatim into
> `config.sample.php` → `installer_delivery.expected_publisher` (currently `'8 West IT, LLC'`; the
> immutable bootstrap fails closed on a signer-substring mismatch, so this default is load-bearing)
> and into the agent's `<Company>` metadata (`EightWestAgent.csproj`). Do not guess the string.

## The options

| | **Azure Trusted Signing** (recommended) | Classic **OV** code-signing cert | **EV** code-signing cert |
|---|---|---|---|
| Form | Managed cloud signing service; keys live in Azure's HSM; you never hold a file | Certificate on a mandatory hardware token/HSM you manage | Same, with extended vetting |
| Typical cost | ~$10/month (basic tier) | ~$200–450/year + token handling | ~$400–800/year |
| SmartScreen reputation | Strong (Microsoft-operated trust) | Builds slowly with install volume | Fastest to establish |
| Ops burden | Lowest — no token to store, lose, or ceremony around | Highest — physical token custody becomes the trust anchor | High (token custody) |
| CI integration | Clean (signing via service credentials scoped to CI) | Awkward — hardware token and hosted CI conflict; usually means a dedicated signing machine | Same problem as OV |
| Vetting requirement | Microsoft-verified org identity (8 West Ventures, LLC docs) | CA-verified org identity | Stricter CA vetting |

The gate doc already leans this way ("Artifact Signing recommended"): **Azure Trusted Signing** is
the recommendation because it eliminates token custody (the failure mode where the token IS the
company's identity and sits in a drawer), integrates with the existing pipeline's `/sm` store logic
with minimal change, and its monthly cost is trivial against the risk it retires.

## What the decision unlocks, in order

1. Procure (founder action; org-identity verification takes days-to-weeks — this is why P1 is the
   long pole and why deciding **now** matters even mid-sprint-marathon).
2. A **separately approved** production-signing sprint wires the real credential into the Phase 1C
   pipeline (no redesign — the pipeline is built for exactly this).
3. Signed MSI + exe → the enrollment-delivery migration (Phase 1D `immutable` mode, P2) becomes
   flippable, because a signed MSI cannot be byte-patched.
4. Fleet self-update of a signed build on the dogfood machines → P5 evidence (the NOC *Agent
   versions* card is already in production to watch it happen).
5. The wider-rollout gate can open — the first customer-owned endpoint becomes possible.

## The ask

One decision at your convenience: **approve Azure Trusted Signing procurement** (or name a
preferred alternative), and nominate who runs the org-verification steps. Everything downstream is
already staged.
