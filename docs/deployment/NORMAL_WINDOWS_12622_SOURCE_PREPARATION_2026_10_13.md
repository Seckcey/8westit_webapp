# Normal Windows 1.26.22 source preparation — October 13, 2026 Pacific

> The subsequent [normal publication receipt](NORMAL_WINDOWS_12622_RELEASE_2026_10_13.md)
> records actual signing, serving and pending physical acceptance. The local
> source-preparation measurements below remain their original, separate evidence.

This change prepares Agent **1.26.22**, MSI **1.26.22.0** and Companion **0.1.18**.
Executor **0.160.1** and Cua **0.34.0** remain unchanged. This is source preparation;
it does not record signing, publication, installation or device acceptance.

The version patch starts from `4ec770578054a8ff5deddf154585d5f9c7f915b3`, the normal
squash merge of [PR #713](https://github.com/Seckcey/8westit_webapp/pull/713).
It changes the two project versions, the WiX default, the existing Worker fallback,
the native candidate assertion, and literal current-version expectations in nine
repository guard files. The Worker continues to derive its running version from
the executing assembly; the literal is only its metadata-unavailable fallback.
Capability minimum versions, runtime pins, installer close actions, primary-token
behavior, signing guards, private acceptance attestation and fleet policy are unchanged.

## Included native source

Companion includes blue control glow on all monitors. This describes the payload
implemented in #713, including stopped-presentation cleanup; it is not a claim of
human pixel observation or successful physical installation on every monitor.
Stop, Take Control, Ctrl+Alt+F12, lock handling, click-through, focus and capture
behavior remain governed by the existing native implementation and validation.

Compared with the [published 1.26.21 source](NORMAL_WINDOWS_12621_RELEASE_2026_10_11.md)
`ede94f2c7ad10f61eed76e30201e1d8b4f0f0687`, the inherited source history includes
#708 documentation, #709 Companion update preflight/results, #711 primary-token
corrections, #710 fixture/documentation work and #712 portal metadata, followed by
#713 and this version preparation. #712 has no native diff. The full build source
revision includes that history; a native release does not deploy the current-main
portal or real-time backend or activate the #712 portal changes.

## Local validation

The patched working tree based on `4ec77057` passed:

- Agent and assertion-harness Release build: exit 0, zero errors, two CS0618
  warnings from the unchanged `SHA1AuthenticationProvider` calls in
  `SnmpCollector.cs:372` and `SnmpInterfacePolling.cs:151`.
- Native assertion harness: **ALL 931 ASSERTIONS PASSED**, exit 0, including the
  exact candidate-version assertion for 1.26.22.
- Companion Release build: exit 0, zero warnings and zero errors.
- Built assembly/file versions: Agent **1.26.22.0**, Companion **0.1.18.0**.
- Focused Node guards: exit 0 across `sign_release_workflow`, `f6_update_stall`,
  `phase3_patching_safety`, `phase6_1a_av_posture`, `phase6_1b_b4_agent_fixes`,
  `phase6_1c_isolation`, `phase6_1f_bitdefender_deployment`,
  `phase6_r3_capabilities`, `snmp_foundation` and `windows_agent_hotfix`.
- Whitespace validation and exact literal-only source/test diff review.

These local binaries were built before the version commit and carry the base
revision in their informational-version suffix. They are verification outputs,
not the final signing candidate. No UI fixture, signing, publication or physical
device test was run by the version writer.

## Remaining release evidence

Normal PR review, required CI and default-branch CI must establish the integrated
candidate. Before signing, the assigned package verifier must build the exact final
merged/bumped source and run its complete `WestyDesktop.Ui.Tests.exe` against the
full absolute path to the matching `WestyDesktop.exe` on the automatic private
desktop. The latest reviewed #713 harness baseline is **602 assertions**; retain
the complete harness and record the actual final count, source/binary hashes and
cleanup. Earlier 272-assertion results are not final-candidate proof.

Signing/media verification, publication/serving, installation and human acceptance
remain separate evidence. A successful capture-affinity check is not pixel proof.
Use the established protected normal signing and publication/rollback process;
this change adds no publisher, backup mechanism or attestation identity and does
not authorize fleet-wide rollout or unrelated portal, schema or infrastructure work.
